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
    extract::{DefaultBodyLimit, FromRequest, Path, Query, Request, State},
    http::{header, HeaderMap, StatusCode},
    middleware::{self, Next},
    response::{Html, IntoResponse, Response},
    routing::{get, post},
    Extension, Json, Router,
};
use hmac::{Hmac, Mac};
use rusqlite::{params, OptionalExtension};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::sync::Arc;

#[derive(Clone)]
pub struct App {
    pub google: Option<crate::google::Google>,
    pub simplefin: Option<crate::simplefin::SimpleFin>,
    pub db: Db,
    pub bot: Bot,
    pub voice: Option<delivery::VoiceMonkey>,
    pub updates: Updates,
    pub setup_code: Option<String>,
    pub preview: bool,
    pub auth_lock: Arc<tokio::sync::Mutex<()>>,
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
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Role {
    Admin,
    User,
}
#[derive(Clone, Copy)]
struct Linked(bool);
pub(crate) fn session_digest(token: &str) -> String {
    hex::encode(Sha256::digest(token.as_bytes()))
}
fn end_user_sessions(c: &rusqlite::Connection) -> Result<()> {
    c.execute("DELETE FROM sessions WHERE admin=0", [])?;
    c.execute("UPDATE sessions SET linked=0 WHERE linked=1", [])?;
    Ok(())
}

// Switching rotates the cookie but does not extend the original lifetime.
async fn issue_session(
    app: &App,
    h: &HeaderMap,
    role: Role,
    linked: bool,
    rotate: bool,
) -> Result<(HeaderMap, Json<Value>), Failure> {
    let old = session_digest(session(h));
    let token = hex::encode(rand::random::<[u8; 32]>());
    let hash = session_digest(&token);
    let expires = app
        .db
        .run(move |c| {
            c.execute("DELETE FROM sessions WHERE expires<=unixepoch()", [])?;
            let expires = if rotate {
                c.query_row("SELECT expires FROM sessions WHERE digest=?", [&old], |r| {
                    r.get::<_, i64>(0)
                })
                .optional()?
                .context("Session expired")?
            } else {
                db::now() + 30 * 86400
            };
            c.execute("DELETE FROM sessions WHERE digest=?", [old])?;
            c.execute(
                "INSERT INTO sessions VALUES(?,?,?,?)",
                params![hash, role == Role::Admin, linked, expires],
            )?;
            delivery::set(c, "login", &delivery::today())?;
            Ok(expires)
        })
        .await?;
    let secure = if app.secure { "; Secure" } else { "" };
    let cookie = format!(
        "lifeos={token}; Path=/; Max-Age={}; HttpOnly; SameSite=Strict{secure}",
        expires - db::now()
    );
    let mut headers = HeaderMap::new();
    headers.insert(header::SET_COOKIE, cookie.parse().unwrap());
    Ok((headers, Json(json!({"ok":true}))))
}
async fn accounts(
    State(app): State<App>,
    Extension(role): Extension<Role>,
    headers: HeaderMap,
    Json(input): Json<Value>,
) -> Result<impl IntoResponse, Failure> {
    let _lock = app.auth_lock.lock().await;
    let digest = session_digest(session(&headers));
    let linked = app
        .db
        .run(move |c| {
            Ok(c.query_row(
                "SELECT linked FROM sessions WHERE digest=? AND expires>unixepoch()",
                [digest],
                |r| r.get::<_, bool>(0),
            )
            .optional()?)
        })
        .await?
        .ok_or_else(denied)?;
    let (next, link) = match input["action"].as_str() {
        Some("link") if role == Role::Admin => {
            let hash = app
                .db
                .run(user_hash)
                .await?
                .context("Set up the User account first.")?;
            let password = input["password"].as_str().unwrap_or_default().to_owned();
            if !tokio::task::spawn_blocking(move || {
                PasswordHash::new(&hash).is_ok_and(|h| {
                    Argon2::default()
                        .verify_password(password.as_bytes(), &h)
                        .is_ok()
                })
            })
            .await
            .context("Verification failed")?
            {
                tokio::time::sleep(std::time::Duration::from_secs(1)).await;
                return Err(Failure(
                    StatusCode::FORBIDDEN,
                    "Incorrect User password.".into(),
                ));
            }
            (Role::User, true)
        }
        Some("switch") if linked => (
            if role == Role::Admin {
                Role::User
            } else {
                Role::Admin
            },
            true,
        ),
        Some("unlink") if linked => (role, false),
        _ => {
            return Err(Failure(
                StatusCode::FORBIDDEN,
                "This account is not linked on this device.".into(),
            ))
        }
    };
    issue_session(&app, &headers, next, link, true).await
}
async fn guard(State(app): State<App>, mut req: Request, next: Next) -> Response {
    let h = req.headers();
    if h.get("x-lifeos").and_then(|x| x.to_str().ok()) != Some("console") {
        return StatusCode::FORBIDDEN.into_response();
    }
    if req.uri().path() != "/api/login" {
        let digest = session_digest(session(h));
        let (role, linked) = match app
            .db
            .run(move |c| {
                Ok(c.query_row(
                    "SELECT admin,linked FROM sessions WHERE digest=? AND expires>unixepoch()",
                    [digest],
                    |r| {
                        Ok((
                            if r.get::<_, bool>(0)? {
                                Role::Admin
                            } else {
                                Role::User
                            },
                            r.get::<_, bool>(1)?,
                        ))
                    },
                )
                .optional()?)
            })
            .await
        {
            Ok(Some(s)) => s,
            Ok(None) => return denied().into_response(),
            Err(e) => return Failure::from(e).into_response(),
        };
        req.extensions_mut().insert(Linked(linked));
        if role == Role::User
            && !matches!(
                req.uri().path(),
                "/api/state"
                    | "/api/accounts"
                    | "/api/spaces"
                    | "/api/tasks/assign"
                    | "/api/calendar/range"
                    | "/api/logout"
                    | "/api/tasks/create"
                    | "/api/tasks/complete"
                    | "/api/tasks/reopen"
                    | "/api/calendar/month"
                    | "/api/calendar/save"
                    | "/api/calendar/remove"
                    | "/api/calendar/google"
                    | "/api/reminders"
                    | "/api/cancel"
                    | "/api/health"
                    | "/api/mood"
                    | "/api/finance"
                    | "/api/finance/sync"
            )
        {
            return Failure(
                StatusCode::FORBIDDEN,
                "Administrator access required.".into(),
            )
            .into_response();
        }
        req.extensions_mut().insert(role);
    }
    next.run(req).await
}
async fn hash_password(new: &str) -> Result<String, Failure> {
    if new.trim().chars().count() < 12 || new.len() > 512 {
        return Err(Failure(
            StatusCode::BAD_REQUEST,
            "Choose a password of at least 12 characters.".into(),
        ));
    }
    let new = new.to_owned();
    let salt = SaltString::encode_b64(&rand::random::<[u8; 16]>()).unwrap();
    Ok(tokio::task::spawn_blocking(move || {
        Argon2::default()
            .hash_password(new.as_bytes(), &salt)
            .map(|h| h.to_string())
            .ok()
    })
    .await
    .context("Setup unavailable")?
    .context("Could not secure password")?)
}
async fn user_code(State(app): State<App>) -> Api {
    let _guard = app.auth_lock.lock().await;
    let code = hex::encode(rand::random::<[u8; 12]>());
    let digest = hex::encode(Sha256::digest(code.as_bytes()));
    app.db
        .run(move |c| {
            anyhow::ensure!(
                user_hash(c)?.is_none(),
                "The user account is already active."
            );
            delivery::set(c, "user_setup", &digest)?;
            delivery::set(c, "user_setup_until", &(db::now() + 900).to_string())
        })
        .await?;
    Ok(Json(json!({"code":code})))
}
async fn set_user(State(app): State<App>, Json(input): Json<Value>) -> Api {
    let _guard = app.auth_lock.lock().await;
    let hash = hash_password(input["password"].as_str().unwrap_or_default()).await?;
    app.db
        .run(move |c| {
            anyhow::ensure!(
                user_hash(c)?.is_some(),
                "Finish user setup before resetting the password."
            );
            delivery::set(c, "user_hash", &hash)?;
            end_user_sessions(c)
        })
        .await?;
    Ok(Json(json!({"ok":true})))
}
async fn login(
    State(app): State<App>,
    headers: HeaderMap,
    Json(data): Json<Value>,
) -> Result<impl IntoResponse, Failure> {
    let _guard = app.auth_lock.try_lock().map_err(|_| {
        Failure(
            StatusCode::TOO_MANY_REQUESTS,
            "Please try again shortly.".into(),
        )
    })?;
    let username = data["username"]
        .as_str()
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();
    let role = if username == "admin" {
        Role::Admin
    } else {
        Role::User
    };
    let (hash, expected) = app
        .db
        .run(move |c| {
            if role == Role::Admin {
                Ok((password_hash(c)?, "admin".to_string()))
            } else {
                Ok((
                    user_hash(c)?,
                    delivery::get(c, "user_username")?.unwrap_or_else(|| "User".to_owned()),
                ))
            }
        })
        .await?;
    let first = hash.is_none();
    let password = data["password"].as_str().unwrap_or_default().to_owned();
    let valid = tokio::task::spawn_blocking(move || match hash {
        Some(hash) => PasswordHash::new(&hash).is_ok_and(|h| {
            Argon2::default()
                .verify_password(password.as_bytes(), &h)
                .is_ok()
        }),
        None => {
            password
                == if role == Role::Admin {
                    "password"
                } else {
                    "user"
                }
        }
    })
    .await
    .context("Sign in unavailable")?;
    if !username.eq_ignore_ascii_case(&expected) || !valid {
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
                Json(
                    json!({"change":true,"profile":role==Role::User,"code":role==Role::User || app.setup_code.is_some()}),
                ),
            ));
        };
        let profile = if role == Role::User {
            // Public bootstrap credentials can open the form but must never grant workspace access.
            let code = data["code"].as_str().unwrap_or_default().trim();
            let digest = hex::encode(Sha256::digest(code.as_bytes()));
            let valid_code = app
                .db
                .run(move |c| {
                    Ok(delivery::get(c, "user_setup")? == Some(digest)
                        && delivery::get(c, "user_setup_until")?
                            .and_then(|s| s.parse::<i64>().ok())
                            .is_some_and(|end| end > db::now()))
                })
                .await?;
            if !valid_code {
                tokio::time::sleep(std::time::Duration::from_secs(1)).await;
                return Err(Failure(
                    StatusCode::FORBIDDEN,
                    "Generate a fresh setup code in the admin System page.".into(),
                ));
            }
            let name = db::text(data["name"].as_str().unwrap_or_default(), 80)?;
            let username = db::text(data["new_username"].as_str().unwrap_or_default(), 64)?;
            if username.eq_ignore_ascii_case("admin")
                || !username
                    .bytes()
                    .all(|b| b.is_ascii_alphanumeric() || b"._-".contains(&b))
            {
                return Err(Failure(StatusCode::BAD_REQUEST,"Choose a username other than admin using letters, numbers, dots, underscores or hyphens.".into()));
            }
            Some((name, username))
        } else {
            None
        };
        if role == Role::Admin
            && app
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
        let hash = hash_password(new).await?;
        app.db
            .run(move |c| {
                if let Some((name, username)) = profile {
                    c.execute("INSERT INTO settings VALUES ('user_hash',?)", [hash])?;
                    delivery::set(c, "user_name", &name)?;
                    delivery::set(c, "user_username", &username)?;
                    c.execute(
                        "DELETE FROM settings WHERE key IN ('user_setup','user_setup_until')",
                        [],
                    )?;
                } else {
                    c.execute("INSERT INTO settings VALUES ('admin_hash',?)", [hash])?;
                }
                Ok(())
            })
            .await?;
    }
    issue_session(&app, &headers, role, false, false).await
}
fn user_hash(c: &rusqlite::Connection) -> Result<Option<String>> {
    delivery::get(c, "user_hash")
}
pub fn password_hash(c: &rusqlite::Connection) -> Result<Option<String>> {
    delivery::get(c, "admin_hash")
}
async fn logout(State(app): State<App>, h: HeaderMap) -> Result<impl IntoResponse, Failure> {
    let digest = session_digest(session(&h));
    app.db
        .run(move |c| {
            c.execute("DELETE FROM sessions WHERE digest=?", [digest])?;
            Ok(())
        })
        .await?;
    Ok((
        [(
            header::SET_COOKIE,
            "lifeos=; Path=/; Max-Age=0; HttpOnly; SameSite=Strict",
        )],
        Json(json!({"ok":true})),
    ))
}
#[derive(Deserialize)]
struct View {
    spaces: Option<bool>,
    manage: Option<bool>,
    task_summary: Option<bool>,
    from: Option<chrono::NaiveDate>,
    to: Option<chrono::NaiveDate>,
    balances: Option<bool>,
    overrides: Option<bool>,
}
async fn state(
    State(app): State<App>,
    Extension(role): Extension<Role>,
    Extension(Linked(linked)): Extension<Linked>,
    Query(view): Query<View>,
) -> Api {
    let tz = app.db.1;
    let admin = role == Role::Admin;
    if !admin && (view.manage == Some(true) || view.overrides == Some(true)) {
        return Err(Failure(
            StatusCode::FORBIDDEN,
            "Administrator access required.".into(),
        ));
    }
    let mut data = app
        .db
        .run(move |c| {
            let mut data = db::snapshot(c, tz, view.manage.unwrap_or(false))?;
            data["linked"]=json!(linked);
            data["posts"]=crate::spaces::posts(c,view.spaces.unwrap_or(false))?;
            data["role"] = json!(if admin { "admin" } else { "user" });
            data["user_name"] = json!(delivery::get(c, "user_name")?);
            data["user_username"] = json!(delivery::get(c, "user_username")?);
            if admin {
                data["user_sessions"]=json!(c.query_row("SELECT count(*) FROM sessions WHERE (admin=0 OR linked=1) AND expires>unixepoch()",[],|r|r.get::<_,i64>(0))?);
                data["user_configured"] = json!(user_hash(c)?.is_some());
                data["apple_enabled"] = json!(delivery::get(c, "apple_key")?.is_some());
            } else {
                data["rules"] = json!([]);
            }
            data["apple_last"] =
                json!(delivery::get(c, "apple_last")?.and_then(|s| s.parse::<i64>().ok()));
            data["apple_count"] =
                json!(delivery::get(c, "apple_count")?.and_then(|s| s.parse::<i64>().ok()));
            data["google_connected"] = json!(delivery::get(c, "google_refresh")?.is_some());
            if view.task_summary.unwrap_or(false) {
                let today = db::day(tz);
                data["task_summary"] =
                    tasks::summary(c, view.from.unwrap_or(today), view.to.unwrap_or(today), tz)?;
            }
            if view.balances.unwrap_or(false) {
                data["balances"] = crate::simplefin::balances(c)?;
            }
            if view.overrides.unwrap_or(false) {
                data["overrides"] = tasks::overrides(c, db::day(tz), tz)?;
            }
            Ok(data)
        })
        .await?;
    if admin {
        data["google_configured"] = json!(app.google.is_some());
        data["github"] = json!(app.updates.status().await);
        data["discord"] = json!(app.bot.status.read().await.as_str());
        data["voice_monkey"] = json!(app.voice.is_some());
    }
    if app.google.is_none() {
        data["google_connected"] = json!(false);
    }
    data["preview"] = json!(app.preview);
    data["simplefin"] = json!(app.simplefin.is_some());
    if let Some(fin) = &app.simplefin {
        data["finance_sync"] = fin.status().await;
    }
    Ok(Json(data))
}
async fn space_action(
    State(app): State<App>,
    Extension(role): Extension<Role>,
    Json(input): Json<Value>,
) -> Api {
    if input["action"] == "restore" && role != Role::Admin {
        return Err(Failure(
            StatusCode::FORBIDDEN,
            "Only Admin can reactivate archives.".into(),
        ));
    }
    Ok(Json(
        app.db.run(move |c| crate::spaces::edit(c, &input)).await?,
    ))
}
async fn override_today(State(app): State<App>, Json(input): Json<tasks::Override>) -> Api {
    let tz = app.db.1;
    Ok(Json(
        app.db
            .run(move |c| tasks::set_override(c, tz, input))
            .await?,
    ))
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
    Extension(role): Extension<Role>,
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
            if role == Role::User {
                anyhow::ensure!(input.titles.len() <= 1, "Add one task at a time");
                if action != "create" {
                    for id in &input.ids {
                        anyhow::ensure!(
                            c.query_row(
                                "SELECT EXISTS(SELECT 1 FROM checklist WHERE id=?)",
                                [id],
                                |r| r.get::<_, bool>(0)
                            )?,
                            "Task is no longer visible"
                        );
                    }
                }
            }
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

async fn sign_out_user(State(app): State<App>) -> Api {
    let _lock = app.auth_lock.lock().await;
    app.db.run(end_user_sessions).await?;
    Ok(Json(json!({"ok":true})))
}
async fn apple_key(State(app): State<App>, Json(input): Json<Value>) -> Api {
    if app.preview {
        return Err(Failure(
            StatusCode::FORBIDDEN,
            "Device imports are disabled in preview.".into(),
        ));
    }
    let token = match input["action"].as_str() {
        Some("generate") => Some(hex::encode(rand::random::<[u8; 32]>())),
        Some("revoke") => None,
        _ => {
            return Err(Failure(
                StatusCode::BAD_REQUEST,
                "Invalid token action".into(),
            ))
        }
    };
    let hashed = token
        .as_ref()
        .map(|t| hex::encode(Sha256::digest(t.as_bytes())));
    app.db
        .run(move |c| {
            if let Some(hash) = hashed {
                delivery::set(c, "apple_key", &hash)?;
            } else {
                c.execute("DELETE FROM settings WHERE key='apple_key'", [])?;
            }
            Ok(())
        })
        .await?;
    Ok(Json(json!({"token":token})))
}
const APPLE_UPLOAD_MIB: usize = 32;
async fn apple_import(State(app): State<App>, req: Request) -> Api {
    if app.preview {
        return Err(denied());
    }
    let token = req
        .headers()
        .get(header::AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.strip_prefix("Bearer "))
        .filter(|s| s.len() == 64)
        .ok_or_else(denied)?;
    let hash = hex::encode(Sha256::digest(token.as_bytes()));
    // Authenticate before buffering large exports, then recheck before committing
    // in case an admin replaced or revoked the token during the upload.
    let expected = app.db.run(|c| delivery::get(c, "apple_key")).await?;
    if expected.as_ref() != Some(&hash) {
        return Err(denied());
    }
    let body = Bytes::from_request(req, &()).await.map_err(|err| {
        if err.status() == StatusCode::PAYLOAD_TOO_LARGE {
            Failure(err.status(), format!(
                "Apple Health upload exceeds {APPLE_UPLOAD_MIB} MiB. Enable Batch Requests or shorten the date range in Health Auto Export."
            ))
        } else {
            Failure(err.status(), "Could not read the Apple Health upload. Try again.".into())
        }
    })?;
    let tz = app.db.1;
    let batch = tokio::task::spawn_blocking(move || crate::health::parse(&body, tz))
        .await
        .context("Could not process Apple Health upload.")??;
    let result = app
        .db
        .run(move |c| {
            if delivery::get(c, "apple_key")?.as_deref() != Some(hash.as_str()) {
                return Ok(None);
            }
            Ok(Some(batch.save(c)?))
        })
        .await?;
    Ok(Json(result.ok_or_else(denied)?))
}
async fn google_auth(
    State(app): State<App>,
    Path(action): Path<String>,
    h: HeaderMap,
    Json(input): Json<Value>,
) -> Api {
    let g = app
        .google
        .context("Configure the Google Calendar client in .env first.")?;
    Ok(Json(match action.as_str() {
        "connect" => g.start(session(&h)).await?,
        "finish" => g.finish(&app.db, &app.http, session(&h), &input).await?,
        "disconnect" => g.disconnect(&app.db).await?,
        _ => {
            return Err(Failure(
                StatusCode::NOT_FOUND,
                "Unknown Google action.".into(),
            ))
        }
    }))
}
async fn calendar_month(State(app): State<App>, Json(input): Json<Value>) -> Api {
    let tz = app.db.1;
    let bounds = crate::calendar::range(&input, tz)?;
    let summary = input["summary"] == true;
    let (mut items, connected, counts) = app
        .db
        .run(move |c| {
            Ok((
                crate::calendar::month(c, bounds, tz)?,
                delivery::get(c, "google_refresh")?.is_some(),
                if summary {
                    crate::calendar::task_counts(c, bounds)?
                } else {
                    Value::Null
                },
            ))
        })
        .await?;
    let mut warning = None;
    if let Some(g) = app.google.filter(|_| connected) {
        match g.events(&app.db, &app.http, bounds).await {
            Ok(remote) => items.extend(remote),
            Err(e) => warning = Some(e.to_string()),
        }
    }
    items.sort_by_key(|v| v["due"].as_i64());
    if summary {
        return Ok(Json(
            json!({"rows":crate::calendar::summarize(&items,&counts,bounds),"warning":warning}),
        ));
    }
    Ok(Json(
        json!({"items":items,"warning":warning,"bounds":bounds}),
    ))
}
async fn local_event(State(app): State<App>, Json(input): Json<crate::calendar::Event>) -> Api {
    let tz = app.db.1;
    Ok(Json(app.db.run(move |c| input.save(c, tz)).await?))
}
async fn remove_event(State(app): State<App>, Json(input): Json<Value>) -> Api {
    let id = input["id"].as_i64().context("Invalid event")?;
    app.db
        .run(move |c| {
            anyhow::ensure!(
                c.execute("DELETE FROM events WHERE id=?", [id])? == 1,
                "Event not found"
            );
            Ok(())
        })
        .await?;
    Ok(Json(json!({"ok":true})))
}
async fn google_event(State(app): State<App>, Json(input): Json<crate::calendar::Event>) -> Api {
    let g = app.google.context("Google Calendar is not configured.")?;
    Ok(Json(g.save(&app.db, &app.http, input).await?))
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
        .route("/api/accounts", post(accounts))
        .route("/api/spaces", post(space_action))
        .route("/api/calendar/range", post(calendar_month))
        .route("/api/admin/user", post(set_user))
        .route("/api/admin/user/setup", post(user_code))
        .route("/api/admin/sessions/end", post(sign_out_user))
        .route("/api/admin/health/key", post(apple_key))
        .route("/api/admin/google/{action}", post(google_auth))
        .route("/api/calendar/month", post(calendar_month))
        .route("/api/calendar/save", post(local_event))
        .route("/api/calendar/remove", post(remove_event))
        .route("/api/calendar/google", post(google_event))
        .route("/api/logout", post(logout))
        .route("/api/state", get(state))
        .route("/api/tasks/override", post(override_today))
        .route("/api/updates/check", post(update))
        .route("/api/updates/install", post(install))
        .route("/api/integrations/{service}/test", post(test_integration))
        .route("/api/finance/sync", post(sync))
        .route("/api/{kind}/{action}", post(edit))
        .route("/api/{domain}", post(record))
        .route_layer(middleware::from_fn_with_state(app.clone(), guard));
    Router::new().merge(api)
        .route("/health/import",post(bridge))
        .route("/health/auto-export",post(apple_import).layer(DefaultBodyLimit::max(APPLE_UPLOAD_MIB * 1024 * 1024)))
        .route("/oauth/google/callback",get(||async{Html(include_str!("../web/index.html"))}))
        .route("/healthz",get(||async{"ok"}))
        .route("/version",get(||async{env!("CARGO_PKG_VERSION")}))
        .route("/",get(||async{Html(include_str!("../web/index.html"))}))
        .route("/lake.jpg",get(||async{([(header::CONTENT_TYPE,"image/jpeg")],include_bytes!("../web/lake.jpg").as_slice())}))
        .route("/app.js",get(||async{([(header::CONTENT_TYPE,"text/javascript; charset=utf-8")],include_str!("../web/app.js"))}))
        .route("/calendar.js",get(||async{([(header::CONTENT_TYPE,"text/javascript; charset=utf-8")],include_str!("../web/calendar.js"))}))
        .route("/spaces.js",get(||async{([(header::CONTENT_TYPE,"text/javascript; charset=utf-8")],include_str!("../web/spaces.js"))}))
        .route("/app.css",get(||async{([(header::CONTENT_TYPE,"text/css")],include_str!("../web/app.css"))}))
        .route("/icons.svg",get(||async{([(header::CONTENT_TYPE,"image/svg+xml")],include_str!("../web/icons.svg"))}))
        .layer(middleware::from_fn(|req:Request,next:Next|async move{
            let mut res=next.run(req).await;
            res.headers_mut().insert(header::CACHE_CONTROL,"no-store".parse().unwrap());
            res.headers_mut().insert(header::REFERRER_POLICY,"no-referrer".parse().unwrap());
            res.headers_mut().insert(header::CONTENT_SECURITY_POLICY,"default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'".parse().unwrap());
            res.headers_mut().insert(header::X_CONTENT_TYPE_OPTIONS,"nosniff".parse().unwrap());
            res
        })).with_state(app)
}
