use crate::db::now;
use anyhow::{ensure, Context, Result};
use reqwest::{header, Client, StatusCode};
use semver::Version;
use serde::{Deserialize, Serialize};
use std::{sync::Arc, time::Duration};
use tokio::sync::{Mutex, RwLock};

pub const PERIOD: Duration = Duration::from_secs(300);
const VERSION: &str = env!("CARGO_PKG_VERSION");

#[derive(Clone, Serialize)]
pub struct Status {
    pub repo: String,
    pub installed: &'static str,
    pub latest: Option<String>,
    pub available: bool,
    pub checked: Option<i64>,
    pub error: Option<String>,
    pub checking: bool,
}
#[derive(Deserialize)]
struct Release {
    tag_name: String,
}

#[derive(Clone)]
pub struct Updates {
    state: Arc<RwLock<Status>>,
    etag: Arc<Mutex<Option<String>>>,
    endpoint: String,
    token: Option<String>,
    http: Client,
}
impl Updates {
    pub fn new(http: Client, repo: String, token: Option<String>) -> Result<Self> {
        let valid = |part: &str| {
            !part.is_empty()
                && part != "."
                && part != ".."
                && part
                    .bytes()
                    .all(|b| b.is_ascii_alphanumeric() || b"-._".contains(&b))
        };
        ensure!(
            repo.split_once('/')
                .is_some_and(|(a, b)| valid(a) && valid(b)),
            "LIFE_OS_REPO must be owner/repo"
        );
        let endpoint = format!("https://api.github.com/repos/{repo}/releases/latest");
        Ok(Self {
            endpoint,
            http,
            token,
            etag: Default::default(),
            state: Arc::new(RwLock::new(Status {
                repo,
                installed: VERSION,
                latest: None,
                available: false,
                checked: None,
                error: None,
                checking: false,
            })),
        })
    }
    pub async fn status(&self) -> Status {
        self.state.read().await.clone()
    }
    async fn fetch(&self, etag: &Option<String>) -> Result<Option<(Version, Option<String>)>> {
        let mut req = self
            .http
            .get(&self.endpoint)
            .header(header::ACCEPT, "application/vnd.github+json");
        if let Some(t) = &self.token {
            req = req.bearer_auth(t)
        }
        if let Some(tag) = etag {
            req = req.header(header::IF_NONE_MATCH, tag)
        }
        let res = req.send().await.context("Cannot reach GitHub")?;
        match res.status() {
            StatusCode::NOT_MODIFIED => return Ok(None),
            StatusCode::NOT_FOUND => {
                anyhow::bail!("No published release found. Check repository access.")
            }
            status if !status.is_success() => anyhow::bail!("GitHub returned {status}"),
            _ => {}
        }
        let new_tag = res
            .headers()
            .get(header::ETAG)
            .and_then(|v| v.to_str().ok())
            .map(str::to_owned);
        let release = res
            .json::<Release>()
            .await
            .context("Invalid GitHub release")?;
        let version = Version::parse(release.tag_name.trim_start_matches('v'))
            .context("Expected a v1.2.3 release tag")?;
        Ok(Some((version, new_tag)))
    }
    pub async fn check(&self) -> Status {
        let Ok(mut tag) = self.etag.try_lock() else {
            return self.status().await;
        };
        self.state.write().await.checking = true;
        let result = self.fetch(&tag).await;
        let mut s = self.state.write().await;
        s.checked = Some(now());
        s.checking = false;
        s.error = None;
        match result {
            Ok(Some((latest, new_tag))) => {
                s.available = latest
                    .cmp_precedence(&Version::parse(VERSION).unwrap())
                    .is_gt();
                s.latest = Some(latest.to_string());
                *tag = new_tag;
            }
            Ok(None) => {}
            Err(e) => {
                eprintln!("[updates] {e}");
                s.error = Some(e.to_string());
            }
        }
        s.clone()
    }
    pub async fn schedule(self) {
        let mut timer = tokio::time::interval(PERIOD);
        timer.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Skip);
        loop {
            timer.tick().await;
            self.check().await;
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[tokio::test]
    async fn release_cache_and_failures() {
        use axum::{http::HeaderMap, routing::get, Router};
        assert_eq!(PERIOD.as_secs(), 300);
        let server = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = server.local_addr().unwrap();
        let app = Router::new().route(
            "/",
            get(|h: HeaderMap| async move {
                if h.contains_key(header::IF_NONE_MATCH) {
                    (StatusCode::NOT_MODIFIED, [(header::ETAG, "v2")], "")
                } else {
                    (
                        StatusCode::OK,
                        [(header::ETAG, "v2")],
                        r#"{"tag_name":"v2.10.0"}"#,
                    )
                }
            }),
        );
        tokio::spawn(async move { axum::serve(server, app).await.unwrap() });
        let mut g = Updates::new(Client::new(), "owner/repo".to_owned(), None).unwrap();
        g.endpoint = format!("http://{addr}");
        assert!(g.check().await.available);
        assert_eq!(g.check().await.latest.as_deref(), Some("2.10.0"));
        g.endpoint.push_str("/missing");
        let s = g.check().await;
        assert!(s.error.is_some() && s.available);
    }
}
