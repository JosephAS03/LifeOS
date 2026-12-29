use crate::{
    db::{self, Db},
    delivery,
    discord::Bot,
    setting, tasks,
    updates::Updates,
};
use anyhow::{Context, Result};
use argon2::{password_hash::SaltString, Argon2, PasswordHash, PasswordHasher, PasswordVerifier};
use axum::{
    body::Bytes,
    extract::{Path, Query, Request, State},
    http::{header, HeaderMap, StatusCode},
    middleware::{self, Next},
    response::{Html, IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use hmac::{Hmac, Mac};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::Sha256;
use std::{
    collections::HashMap,
    sync::{Arc, Mutex},
};

#[derive(Clone)]
pub struct App {
    pub simplefin: Option<crate::simplefin::SimpleFin>,
    pub db: Db,
    pub bot: Bot,
    pub voice: Option<delivery::VoiceMonkey>,
    pub updates: Updates,
    pub setup_code: Option<String>,
    pub preview: bool,
    pub auth_lock: Arc<tokio::sync::Mutex<()>>,
    pub sessions: Arc<Mutex<HashMap<String, i64>>>,
    pub secure: bool,
    pub http: reqwest::Client,
}

struct Failure(StatusCode, String);
impl From<anyhow::Error> for Failure {
    fn from(e: anyhow::Error) -> Self {
        if e.is::<rusqlite::Error>() {
            eprintln!("[database] {e}");
            Self(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Could not save or load LifeOS data.".into(),
            )
        } else {
            Self(StatusCode::BAD_REQUEST, e.to_string())
        }
    }
}
impl IntoResponse for Failure {
    fn into_response(self) -> Response {
        (self.0, Json(json!({"error":self.1}))).into_response()
    }
}
type Api = Result<Json<Value>, Failure>;
fn denied() -> Failure {
    Failure(StatusCode::UNAUTHORIZED, "Sign in to continue.".into())
}
fn session(h: &HeaderMap) -> &str {
    h.get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.split(';').find_map(|v| v.trim().strip_prefix("lifeos=")))
        .unwrap_or("")
}
async fn guard(State(app): State<App>, req: Request, next: Next) -> Response {
    let h = req.headers();
    if h.get("x-lifeos").and_then(|x| x.to_str().ok()) != Some("console") {
        return StatusCode::FORBIDDEN.into_response();
    }
    if req.uri().path() != "/api/login" {
        let valid = app
            .sessions
            .lock()
            .unwrap()
            .get(session(h))
            .is_some_and(|expiry| *expiry > db::now());
        if !valid {
            return denied().into_response();
        }
    }
    next.run(req).await
}
async fn login(
    State(app): State<App>,
    Json(data): Json<Value>,
) -> Result<impl IntoResponse, Failure> {
    let _guard = app.auth_lock.try_lock().map_err(|_| {
        Failure(
            StatusCode::TOO_MANY_REQUESTS,
            "Please try again shortly.".into(),
        )
    })?;
    let hash = app.db.run(password_hash).await?;
    let first = hash.is_none();
    let password = data["password"].as_str().unwrap_or_default().to_owned();
    let valid = tokio::task::spawn_blocking(move || match hash {
        Some(hash) => PasswordHash::new(&hash).is_ok_and(|h| {
            Argon2::default()
                .verify_password(password.as_bytes(), &h)
                .is_ok()
        }),
        None => password == "password",
    })
    .await
    .context("Sign in unavailable")?;
    if data["username"] != "admin" || !valid {
        tokio::time::sleep(std::time::Duration::from_secs(1)).await;
        return Err(Failure(
            StatusCode::UNAUTHORIZED,
            "Incorrect username or password.".into(),
        ));
    }
    if first {
        let Some(new) = data["new_password"].as_str() else {
            return Ok((
                HeaderMap::new(),
                Json(json!({"change":true,"code":app.setup_code.is_some()})),
            ));
        };
        if app
            .setup_code
            .as_ref()
            .is_some_and(|code| data["code"] != *code)
        {
            tokio::time::sleep(std::time::Duration::from_secs(1)).await;
            return Err(Failure(
                StatusCode::FORBIDDEN,
                "Check the setup code in your server console.".into(),
            ));
        }
        if new.trim().chars().count() < 12 || new.len() > 512 {
            return Err(Failure(
                StatusCode::BAD_REQUEST,
                "Choose a password of at least 12 characters.".into(),
            ));
        }
        let new = new.to_owned();
        let salt = SaltString::encode_b64(&rand::random::<[u8; 16]>()).unwrap();
        let hash = tokio::task::spawn_blocking(move || {
            Argon2::default()
                .hash_password(new.as_bytes(), &salt)
                .map(|h| h.to_string())
                .ok()
        })
        .await
        .context("Setup unavailable")?
        .context("Could not secure password")?;
        app.db
            .run(move |c| {
                c.execute("INSERT INTO settings VALUES ('admin_hash',?)", [hash])?;
                Ok(())
            })
            .await?;
    }
    app.db
        .run(|c| delivery::set(c, "login", &delivery::today()))
        .await?;
    let token = hex::encode(rand::random::<[u8; 32]>());
    let mut sessions = app.sessions.lock().unwrap();
    sessions.retain(|_, expiry| *expiry > db::now());
    sessions.insert(token.clone(), db::now() + 43200);
    let secure = if app.secure { "; Secure" } else { "" };
    let cookie =
        format!("lifeos={token}; Path=/; Max-Age=43200; HttpOnly; SameSite=Strict{secure}");
    let mut headers = HeaderMap::new();
    headers.insert(header::SET_COOKIE, cookie.parse().unwrap());
    Ok((headers, Json(json!({"ok":true}))))
}
pub fn password_hash(c: &rusqlite::Connection) -> Result<Option<String>> {
    use rusqlite::OptionalExtension;
    Ok(c.query_row(
        "SELECT value FROM settings WHERE key='admin_hash'",
        [],
        |r| r.get(0),
    )
    .optional()?)
}
async fn logout(State(app): State<App>, h: HeaderMap) -> impl IntoResponse {
    app.sessions.lock().unwrap().remove(session(&h));
    (
        [(
            header::SET_COOKIE,
            "lifeos=; Path=/; Max-Age=0; HttpOnly; SameSite=Strict",
        )],
        Json(json!({"ok":true})),
    )
}
#[derive(Deserialize)]
struct View {
    manage: Option<bool>,
}
async fn state(State(app): State<App>, Query(view): Query<View>) -> Api {
    let tz = app.db.1;
    let mut data = app
        .db
        .run(move |c| db::snapshot(c, tz, view.manage.unwrap_or(false)))
        .await?;
    data["github"] = json!(app.updates.status().await);
    data["discord"] = json!(app.bot.status.read().await.as_str());
    data["voice_monkey"] = json!(app.voice.is_some());
    data["preview"] = json!(app.preview);
    data["simplefin"] = json!(app.simplefin.is_some());
    if let Some(fin) = &app.simplefin {
        data["finance_sync"] = fin.status().await;
    }
    Ok(Json(data))
}
async fn test_integration(State(app): State<App>, Path(service): Path<String>) -> Api {
    if app.preview {
        return Err(Failure(
            StatusCode::FORBIDDEN,
            "Live tests are disabled in preview.".into(),
        ));
    }
    // Never accept destinations, text, or credentials from the browser.
    let message = match service.as_str() {
        "discord" => {
            if !app.bot.enabled() {
                return Err(Failure(
                    StatusCode::CONFLICT,
                    "Set DISCORD_TOKEN and a numeric DISCORD_USER_ID, then restart LifeOS.".into(),
                ));
            }
            app.bot
                .dm("LifeOS test: Discord direct messages are working.")
                .await
                .map_err(|e| Failure(StatusCode::BAD_GATEWAY, e.to_string()))?;
            "Test DM sent."
        }
        "voice-monkey" => {
            let voice = app.voice.as_ref().ok_or_else(|| {
                Failure(
                    StatusCode::CONFLICT,
                    "Set VOICE_MONKEY_TOKEN and VOICE_MONKEY_DEVICE, then restart LifeOS.".into(),
                )
            })?;
            voice
                .announce(&app.http, "This is a test announcement from Life OS.")
                .await
                .map_err(|e| Failure(StatusCode::BAD_GATEWAY, e.to_string()))?;
            "Voice Monkey accepted the test announcement."
        }
        _ => {
            return Err(Failure(
                StatusCode::NOT_FOUND,
                "Unknown integration.".into(),
            ))
        }
    };
    Ok(Json(json!({"message":message})))
}
async fn update(State(app): State<App>) -> Api {
    // The check must finish even if the browser disconnects.
    let check = tokio::spawn(async move { app.updates.check().await });
    Ok(Json(json!(check
        .await
        .context("Update check interrupted")?)))
}
#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct InstallRequest {
    version: String,
    confirm: bool,
}
async fn install(State(app): State<App>, Json(input): Json<InstallRequest>) -> Api {
    if app.preview || !input.confirm {
        return Err(Failure(
            StatusCode::FORBIDDEN,
            "Installation requires confirmation on the live server.".into(),
        ));
    }
    // Finish activation even if the client disconnects. Axum drains the reply before exec.
    tokio::spawn(async move {
        app.updates.install(&input.version).await?;
        app.updates.restart.notify_one();
        Ok::<_, anyhow::Error>(())
    })
    .await
    .context("Update interrupted.")??;
    Ok(Json(json!({"restarting":true})))
}
async fn edit(
    State(app): State<App>,
    Path((kind, action)): Path<(String, String)>,
    Json(input): Json<tasks::Edit>,
) -> Api {
    if !matches!(kind.as_str(), "tasks" | "rules") {
        return Err(Failure(StatusCode::NOT_FOUND, "Unknown collection".into()));
    }
    let tz = app.db.1;
    let result = app
        .db
        .run(move |c| {
            let r = tasks::edit(c, kind == "rules", &action, input)?;
            if kind == "rules" {
                tasks::generate(c, db::now(), tz)?;
            }
            Ok(r)
        })
        .await?;
    Ok(Json(result))
}
async fn record(State(app): State<App>, Path(kind): Path<String>, Json(input): Json<Value>) -> Api {
    let tz = app.db.1;
    Ok(Json(
        app.db
            .run(move |c| db::record(c, &kind, &input, tz))
            .await?,
    ))
}
async fn sync(State(app): State<App>) -> Api {
    let fin = app.simplefin.context("SimpleFIN is not configured")?;
    // Completing a one-time claim must not depend on the browser staying connected.
    Ok(Json(
        tokio::spawn(async move { fin.sync(&app.db, &app.http).await })
            .await
            .context("SimpleFIN sync interrupted")??,
    ))
}

async fn bridge(State(app): State<App>, h: HeaderMap, body: Bytes) -> Api {
    let secret = setting("HEALTH_BRIDGE_SECRET")
        .filter(|_| !app.preview)
        .ok_or_else(denied)?;
    let field = |key: &str| {
        h.get(key)
            .and_then(|v| v.to_str().ok())
            .filter(|s| !s.is_empty())
            .ok_or_else(denied)
    };
    let ts = field("x-lifeos-timestamp")?;
    let nonce = field("x-lifeos-nonce")?.to_owned();
    let signature = hex::decode(field("x-lifeos-signature")?).map_err(|_| denied())?;
    let time = db::timestamp(ts).map_err(|_| denied())?;
    if db::now().abs_diff(time) > 300 {
        return Err(denied());
    }
    let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes()).map_err(|_| denied())?;
    mac.update(format!("{ts}.{nonce}.POST./health/import.").as_bytes());
    mac.update(&body);
    mac.verify_slice(&signature).map_err(|_| denied())?;
    let input: Value = serde_json::from_slice(&body).context("Invalid body")?;
    let tz = app.db.1;
    Ok(Json(
        app.db
            .run(move |c| {
                c.execute("DELETE FROM nonces WHERE expires<unixepoch()", [])?;
                anyhow::ensure!(
                    c.execute(
                        "INSERT OR IGNORE INTO nonces VALUES(?,?)",
                        rusqlite::params![nonce, time + 300]
                    )? > 0,
                    "Repeated request"
                );
                db::bridge_import(c, &input, tz)
            })
            .await?,
    ))
}
pub fn router(app: App) -> Router {
    let api = Router::new()
        .route("/api/login", post(login))
        .route("/api/logout", post(logout))
        .route("/api/state", get(state))
        .route("/api/updates/check", post(update))
        .route("/api/updates/install", post(install))
        .route("/api/integrations/{service}/test", post(test_integration))
        .route("/api/finance/sync", post(sync))
        .route("/api/{kind}/{action}", post(edit))
        .route("/api/{domain}", post(record))
        .route_layer(middleware::from_fn_with_state(app.clone(), guard));
    Router::new().merge(api)
        .route("/health/import",post(bridge))
        .route("/healthz",get(||async{"ok"}))
        .route("/version",get(||async{env!("CARGO_PKG_VERSION")}))
        .route("/",get(||async{Html(include_str!("../web/index.html"))}))
        .route("/lake.jpg",get(||async{([(header::CONTENT_TYPE,"image/jpeg")],include_bytes!("../web/lake.jpg").as_slice())}))
        .route("/app.js",get(||async{([(header::CONTENT_TYPE,"text/javascript; charset=utf-8")],include_str!("../web/app.js"))}))
        .route("/app.css",get(||async{([(header::CONTENT_TYPE,"text/css")],include_str!("../web/app.css"))}))
        .route("/icons.svg",get(||async{([(header::CONTENT_TYPE,"image/svg+xml")],include_str!("../web/icons.svg"))}))
        .layer(middleware::from_fn(|req:Request,next:Next|async move{
            let mut res=next.run(req).await;
            res.headers_mut().insert(header::CACHE_CONTROL,"no-store".parse().unwrap());
            res.headers_mut().insert(header::CONTENT_SECURITY_POLICY,"default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'".parse().unwrap());
            res.headers_mut().insert(header::X_CONTENT_TYPE_OPTIONS,"nosniff".parse().unwrap());
            res
        })).with_state(app)
}
