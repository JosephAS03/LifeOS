use crate::{
    calendar::{self, Event},
    db::{self, Db},
    delivery, setting,
};
use anyhow::{ensure, Context, Result};
use base64::{engine::general_purpose::URL_SAFE_NO_PAD as B64, Engine};
use chrono::{DateTime, NaiveDate};
use chrono_tz::Tz;
use reqwest::{Client, Url};
use ring::aead::{Aad, LessSafeKey, Nonce, UnboundKey, AES_256_GCM};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::sync::Arc;
use tokio::sync::Mutex;

const SCOPE: &str = "https://www.googleapis.com/auth/calendar.events.owned";
const CALLBACK: &str = "/oauth/google/callback";
struct Pending {
    state: String,
    session: String,
    verifier: String,
    until: i64,
}
#[derive(Default)]
struct Auth {
    pending: Option<Pending>,
    access: Option<(String, i64)>,
}

#[derive(Clone)]
pub struct Google {
    id: String,
    secret: String,
    redirect: String,
    token_url: String,
    events_url: String,
    auth: Arc<Mutex<Auth>>,
}

impl Google {
    pub fn configured() -> Option<Self> {
        let redirect = setting("GOOGLE_REDIRECT_URI")?;
        let url = Url::parse(&redirect).ok()?;
        if url.scheme() != "https"
            || url.path() != CALLBACK
            || url.query().is_some()
            || url.fragment().is_some()
            || !url.username().is_empty()
            || url.password().is_some()
        {
            return None;
        }
        Some(Self {
            id: setting("GOOGLE_CLIENT_ID")?,
            secret: setting("GOOGLE_CLIENT_SECRET")?,
            redirect,
            token_url: "https://oauth2.googleapis.com/token".into(),
            events_url: "https://www.googleapis.com/calendar/v3/calendars/primary/events".into(),
            auth: Default::default(),
        })
    }
    pub async fn start(&self, session: &str) -> Result<Value> {
        let state = hex::encode(rand::random::<[u8; 32]>());
        let verifier = B64.encode(rand::random::<[u8; 32]>());
        let mut url = Url::parse("https://accounts.google.com/o/oauth2/v2/auth")?;
        url.query_pairs_mut().extend_pairs([
            ("response_type", "code"),
            ("client_id", &self.id),
            ("redirect_uri", &self.redirect),
            ("scope", SCOPE),
            ("state", &state),
            ("access_type", "offline"),
            ("prompt", "consent"),
            ("code_challenge_method", "S256"),
            (
                "code_challenge",
                &B64.encode(Sha256::digest(verifier.as_bytes())),
            ),
        ]);
        self.auth.lock().await.pending = Some(Pending {
            state,
            session: session.to_owned(),
            verifier,
            until: db::now() + 600,
        });
        Ok(json!({"url":url.as_str()}))
    }
    fn key(&self) -> LessSafeKey {
        LessSafeKey::new(
            UnboundKey::new(&AES_256_GCM, &Sha256::digest(self.secret.as_bytes())).unwrap(),
        )
    }
    async fn token(&self, http: &Client, fields: &[(&str, &str)]) -> Result<Value> {
        let mut form = vec![
            ("client_id", self.id.as_str()),
            ("client_secret", self.secret.as_str()),
        ];
        form.extend_from_slice(fields);
        let res = http
            .post(&self.token_url)
            .form(&form)
            .send()
            .await
            .context("Google is unreachable.")?;
        ensure!(
            res.status().is_success(),
            "Google authorization failed. Reconnect in System."
        );
        let info = res
            .json::<Value>()
            .await
            .context("Invalid Google authorization response.")?;
        ensure!(
            info["access_token"].is_string(),
            "Google did not grant access."
        );
        Ok(info)
    }
    pub async fn finish(
        &self,
        db: &Db,
        http: &Client,
        session: &str,
        input: &Value,
    ) -> Result<Value> {
        let mut auth = self.auth.lock().await;
        let pending = auth
            .pending
            .as_ref()
            .context("Start a new Google connection.")?;
        ensure!(
            pending.session == session
                && pending.until > db::now()
                && input["state"] == pending.state,
            "Invalid or expired Google connection."
        );
        let pending = auth.pending.take().unwrap();
        let info = self
            .token(
                http,
                &[
                    ("grant_type", "authorization_code"),
                    (
                        "code",
                        input["code"]
                            .as_str()
                            .context("Missing authorization code")?,
                    ),
                    ("redirect_uri", &self.redirect),
                    ("code_verifier", &pending.verifier),
                ],
            )
            .await?;
        ensure!(
            info["scope"]
                .as_str()
                .is_some_and(|s| s.split_whitespace().any(|v| v == SCOPE)),
            "Google Calendar permission was not granted."
        );
        let mut bytes = info["refresh_token"]
            .as_str()
            .context("Google did not grant offline access.")?
            .as_bytes()
            .to_vec();
        let nonce = rand::random::<[u8; 12]>();
        self.key()
            .seal_in_place_append_tag(
                Nonce::assume_unique_for_key(nonce),
                Aad::from(self.id.as_bytes()),
                &mut bytes,
            )
            .map_err(|_| anyhow::anyhow!("Could not secure Google credential"))?;
        let value = B64.encode([nonce.as_slice(), &bytes].concat());
        db.run(move |c| delivery::set(c, "google_refresh", &value))
            .await?;
        auth.access = None;
        Ok(json!({"ok":true}))
    }
    pub async fn disconnect(&self, db: &Db) -> Result<Value> {
        let mut auth = self.auth.lock().await;
        *auth = Auth::default();
        db.run(|c| {
            c.execute("DELETE FROM settings WHERE key='google_refresh'", [])?;
            Ok(())
        })
        .await?;
        Ok(json!({"ok":true}))
    }
    async fn access(&self, db: &Db, http: &Client) -> Result<String> {
        let mut auth = self.auth.lock().await;
        if let Some((access, expires)) = &auth.access {
            if *expires > db::now() + 60 {
                return Ok(access.clone());
            }
        }
        let saved = db
            .run(|c| delivery::get(c, "google_refresh"))
            .await?
            .context("Google Calendar is disconnected.")?;
        let mut bytes = B64.decode(saved).context("Reconnect Google Calendar.")?;
        ensure!(bytes.len() > 12, "Reconnect Google Calendar.");
        let (nonce, ct) = bytes.split_at_mut(12);
        let plain = self
            .key()
            .open_in_place(
                Nonce::try_assume_unique_for_key(nonce).unwrap(),
                Aad::from(self.id.as_bytes()),
                ct,
            )
            .map_err(|_| anyhow::anyhow!("Reconnect Google Calendar."))?;
        let refresh = std::str::from_utf8(plain).context("Invalid Google credential.")?;
        let info = self
            .token(
                http,
                &[("grant_type", "refresh_token"), ("refresh_token", refresh)],
            )
            .await?;
        let access = info["access_token"].as_str().unwrap().to_owned();
        auth.access = Some((
            access.clone(),
            db::now() + info["expires_in"].as_i64().unwrap_or(300).clamp(0, 3600),
        ));
        Ok(access)
    }
    pub async fn events(&self, db: &Db, http: &Client, bounds: [i64; 2]) -> Result<Vec<Value>> {
        let access = self.access(db, http).await?;
        let mut result = vec![];
        let mut page = None::<String>;
        for _ in 0..25 {
            let mut req = http.get(&self.events_url).bearer_auth(&access).query(&[
                ("timeMin", calendar::iso(bounds[0])),
                ("timeMax", calendar::iso(bounds[1])),
                ("singleEvents", "true".into()),
                ("timeZone", db.1.name().into()),
                ("maxResults", "1000".into()),
                (
                    "fields",
                    "nextPageToken,items(id,etag,status,eventType,summary,location,start,end)"
                        .into(),
                ),
            ]);
            if let Some(ref token) = page {
                req = req.query(&[("pageToken", token)]);
            }
            let res = req
                .send()
                .await
                .context("Google Calendar is unreachable.")?;
            ensure!(
                res.status().is_success(),
                "Google Calendar sync failed. Check the connection in System."
            );
            let data = res
                .json::<Value>()
                .await
                .context("Invalid Google response.")?;
            for item in data["items"].as_array().into_iter().flatten() {
                if item["status"] != "cancelled" {
                    if let Some(v) = normalize(item, db.1) {
                        result.push(v);
                    }
                }
            }
            page = data["nextPageToken"].as_str().map(String::from);
            if page.is_none() {
                return db
                    .run(move |c| {
                        use rusqlite::OptionalExtension;
                        let mut q =
                            c.prepare("SELECT space_id FROM google_spaces WHERE event=?")?;
                        for event in &mut result {
                            let id = event["id"].as_str().unwrap();
                            event["space_id"] =
                                json!(q.query_row([id], |r| r.get::<_, i64>(0)).optional()?);
                        }
                        Ok(result)
                    })
                    .await;
            }
        }
        anyhow::bail!("Google Calendar returned too many pages.")
    }
    pub async fn save(&self, db: &Db, http: &Client, event: Event) -> Result<Value> {
        let [start, end] = event.times(db.1)?;
        let assignment = event.space_id;
        let space = db
            .run(move |c| crate::spaces::target(c, assignment))
            .await?;
        let existing = event.id.clone();
        let point = |ts| {
            if event.all_day {
                json!({"date":DateTime::from_timestamp(ts,0).unwrap().with_timezone(&db.1).date_naive()})
            } else {
                json!({"dateTime":calendar::iso(ts),"timeZone":db.1.name()})
            }
        };
        let body = json!({"summary":event.title.trim(),"location":event.location.trim(),"start":point(start),"end":point(end)});
        let req = if let Some(id) = event.id {
            ensure!(
                !id.is_empty()
                    && id.len() <= 1024
                    && id
                        .bytes()
                        .all(|b| b.is_ascii_alphanumeric() || b"_-".contains(&b)),
                "Invalid Google event ID."
            );
            let tag = event.etag.context("Refresh the event first.")?;
            ensure!(
                tag.starts_with('"') && tag.ends_with('"') && !tag.contains(','),
                "Invalid event version."
            );
            http.patch(format!("{}/{id}", self.events_url))
                .header("If-Match", tag)
        } else {
            http.post(&self.events_url)
        };
        let res = req
            .bearer_auth(self.access(db, http).await?)
            .json(&body)
            .send()
            .await
            .context("Could not confirm the save. Refresh before retrying.")?;
        ensure!(
            res.status() != 412,
            "This event changed on Google. Refresh the calendar before editing."
        );
        ensure!(
            res.status().is_success(),
            "Google could not save this event. Check access and refresh."
        );
        // Keep LifeOS project names and organization metadata off Google.
        if assignment.is_some() {
            let id = if let Some(id) = existing {
                id
            } else {
                res.json::<Value>()
                    .await
                    .context("Saved on Google. Refresh to assign a project.")?["id"]
                    .as_str()
                    .context("Saved on Google. Refresh to assign a project.")?
                    .to_owned()
            };
            db.run(move |c| {
                if let Some(space) = space {
                    c.execute(
                        "INSERT OR REPLACE INTO google_spaces VALUES(?,?)",
                        rusqlite::params![id, space],
                    )?;
                } else {
                    c.execute("DELETE FROM google_spaces WHERE event=?", [id])?;
                }
                Ok(())
            })
            .await?;
        }
        Ok(json!({"ok":true}))
    }
}

fn normalize(item: &Value, tz: Tz) -> Option<Value> {
    let time = |p: &Value| -> Option<i64> {
        if let Some(s) = p["dateTime"].as_str() {
            return DateTime::parse_from_rfc3339(s).ok().map(|t| t.timestamp());
        }
        let d = p["date"].as_str()?.parse::<NaiveDate>().ok()?;
        Some(db::date_bounds(d, d, tz).ok()?[0])
    };
    Some(
        json!({"kind":"google","id":item["id"].as_str()?,"etag":item["etag"],
        "title":item["summary"].as_str().unwrap_or("Busy"),"location":item["location"],
        "due":time(&item["start"])?,"finish":time(&item["end"])?,"all_day":item["start"]["date"].is_string(),
        "readonly":item["eventType"].as_str().is_some_and(|t|t!="default")}),
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use axum::{
        extract::Query,
        http::{HeaderMap, StatusCode},
        routing::{get, patch, post},
        Json, Router,
    };

    #[tokio::test]
    async fn oauth_and_events_roundtrip() -> Result<()> {
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
        let origin = format!("http://{}", listener.local_addr()?);
        let server=Router::new()
            .route("/token",post(||async{Json(json!({"access_token":"fake","scope":SCOPE,"refresh_token":"local-refresh","expires_in":3600}))}))
            .route("/events",get(|headers:HeaderMap,Query(query):Query<std::collections::HashMap<String,String>>|async move{
                assert_eq!(headers["authorization"],"Bearer fake");
                assert_eq!(query["singleEvents"],"true");
                if query.contains_key("pageToken"){
                    Json(json!({"items":[{"id":"b","start":{"dateTime":"2026-05-02T10:00:00+02:00"},"end":{"dateTime":"2026-05-02T11:00:00+02:00"}}]}))
                }else{
                    Json(json!({"nextPageToken":"next","items":[{"id":"a","start":{"date":"2026-05-01"},"end":{"date":"2026-05-02"}},{"id":"ignored","status":"cancelled"}]}))
                }
            }).post(|Json(body):Json<Value>|async move{
                assert_eq!(body["start"]["date"],"2026-05-03");
                assert_eq!(body["end"]["date"],"2026-05-04");
                assert!(body.get("space_id").is_none());
                Json(json!({"id":"a"}))
            }))
            .route("/events/abc",patch(|h:HeaderMap|async move{
                if h["if-match"]=="\"old\"" {StatusCode::PRECONDITION_FAILED}else{StatusCode::OK}
            }));
        tokio::spawn(async move { axum::serve(listener, server).await.unwrap() });
        let db = Db::open(":memory:", chrono_tz::UTC)?;
        let http = Client::new();
        let g = Google {
            id: "id".into(),
            secret: "local".into(),
            redirect: "https://example.org/oauth/google/callback".into(),
            token_url: format!("{origin}/token"),
            events_url: format!("{origin}/events"),
            auth: Default::default(),
        };
        let url = g.start("owner").await?;
        let state = Url::parse(url["url"].as_str().unwrap())?
            .query_pairs()
            .find(|(k, _)| k == "state")
            .unwrap()
            .1
            .to_string();
        let grant = json!({"state":state,"code":"test"});
        assert!(g.finish(&db, &http, "other", &grant).await.is_err());
        g.finish(&db, &http, "owner", &grant).await?;
        assert!(g.finish(&db, &http, "owner", &grant).await.is_err());
        let stored = db
            .run(|c| delivery::get(c, "google_refresh"))
            .await?
            .unwrap();
        assert!(!stored.contains("local-refresh"));
        let results = g
            .events(&db, &http, calendar::bounds("2026-05-01".parse()?, db.1)?)
            .await?;
        assert_eq!(results.len(), 2);
        assert_eq!(results[0]["all_day"], true);
        assert_eq!(results[1]["all_day"], false);
        db.run(|c| {
            crate::spaces::edit(
                c,
                &json!({"action":"save","name":"Local","kind":"project","color":"#11AA33"}),
            )
        })
        .await?;
        let mut event = json!({"title":"Example","all_day":true,"start":"2026-05-03","finish":"2026-05-03","space_id":1});
        g.save(&db, &http, serde_json::from_value(event.clone())?)
            .await?;
        let results = g
            .events(&db, &http, calendar::bounds("2026-05-01".parse()?, db.1)?)
            .await?;
        assert_eq!(results[0]["space_id"], 1);
        assert!(results[1]["space_id"].is_null());
        event["id"] = json!("abc");
        event["etag"] = json!("\"old\"");
        assert!(g
            .save(&db, &http, serde_json::from_value(event.clone())?)
            .await
            .is_err());
        event["etag"] = json!("\"new\"");
        g.save(&db, &http, serde_json::from_value(event)?).await?;
        g.disconnect(&db).await?;
        assert!(g.access(&db, &http).await.is_err());
        Ok(())
    }
}
