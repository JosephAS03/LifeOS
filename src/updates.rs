use crate::db::now;
use anyhow::{ensure, Context, Result};
use reqwest::{header, Client, StatusCode};
use semver::Version;
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::{
    io::{Cursor, Read},
    path::Path,
    sync::Arc,
    time::Duration,
};
use tempfile::NamedTempFile;
use tokio::sync::{Mutex, RwLock};

pub const PERIOD: Duration = Duration::from_secs(300);
const VERSION: &str = env!("CARGO_PKG_VERSION");
pub const REPO: &str = "JosephAS03/LifeOS";
const MAX_ARCHIVE: u64 = 48 * 1024 * 1024;
const MAX_BINARY: u64 = 96 * 1024 * 1024;

#[derive(Clone, Serialize)]
pub struct Status {
    pub repo: String,
    pub installed: &'static str,
    pub latest: Option<String>,
    pub available: bool,
    pub checked: Option<i64>,
    pub error: Option<String>,
    pub checking: bool,
    pub installing: bool,
    pub install_blocked: Option<String>,
    pub package_ready: bool,
    #[serde(skip)]
    asset: Option<Asset>,
}
#[derive(Deserialize)]
struct Release {
    tag_name: String,
    #[serde(default)]
    assets: Vec<Asset>,
    #[serde(default)]
    draft: bool,
    #[serde(default)]
    prerelease: bool,
}

#[derive(Clone, Deserialize, PartialEq)]
struct Asset {
    id: u64,
    name: String,
    size: u64,
    digest: Option<String>,
}

impl Asset {
    fn eligible(&self) -> bool {
        self.name == "lifeos-wispbyte.zip"
            && (1..=MAX_ARCHIVE).contains(&self.size)
            && self
                .digest
                .as_deref()
                .and_then(|s| s.strip_prefix("sha256:"))
                .is_some_and(|hash| hash.len() == 64 && hash.bytes().all(|b| b.is_ascii_hexdigit()))
    }
}

#[derive(Clone)]
pub struct Updates {
    state: Arc<RwLock<Status>>,
    etag: Arc<Mutex<Option<String>>>,
    endpoint: String,
    token: Option<String>,
    http: Client,
    pub restart: Arc<tokio::sync::Notify>,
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
        let install_blocked = if !cfg!(all(target_os = "linux", target_arch = "x86_64")) {
            Some("Installation requires Linux x86-64.".into())
        } else if repo != REPO {
            Some("Install is restricted to the official LifeOS repository.".into())
        } else {
            None
        };
        Ok(Self {
            restart: Default::default(),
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
                installing: false,
                install_blocked,
                package_ready: false,
                asset: None,
            })),
        })
    }
    pub async fn status(&self) -> Status {
        self.state.read().await.clone()
    }
    async fn fetch(
        &self,
        etag: &Option<String>,
    ) -> Result<Option<(Version, Option<Asset>, Option<String>)>> {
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
        ensure!(
            !release.draft && !release.prerelease && version.pre.is_empty(),
            "Expected a stable release."
        );
        let asset = release.assets.into_iter().find(Asset::eligible);
        Ok(Some((version, asset, new_tag)))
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
            Ok(Some((latest, asset, new_tag))) => {
                s.available = latest
                    .cmp_precedence(&Version::parse(VERSION).unwrap())
                    .is_gt();
                s.latest = Some(latest.to_string());
                s.package_ready = asset.is_some();
                s.asset = asset;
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
    pub async fn install(&self, expected: &str) -> Result<()> {
        let _guard = self
            .etag
            .try_lock()
            .context("An update check or installation is in progress.")?;
        let approved = {
            let mut s = self.state.write().await;
            ensure!(
                !s.installing
                    && s.available
                    && s.latest.as_deref() == Some(expected)
                    && s.error.is_none()
                    && s.install_blocked.is_none()
                    && s.repo == REPO,
                "No matching update is ready. Check for updates again."
            );
            let asset = s
                .asset
                .clone()
                .context("No verified Linux package for this release.")?;
            s.installing = true;
            asset
        };
        let result = self.prepare(expected, approved).await;
        if result.is_err() {
            self.state.write().await.installing = false;
        }
        result
    }

    async fn prepare(&self, expected: &str, approved: Asset) -> Result<()> {
        // Recheck the exact asset the administrator confirmed; never accept a URL from the client.
        let (latest, asset, _) = self.fetch(&None).await?.context("No release returned.")?;
        ensure!(
            latest.to_string() == expected
                && asset.as_ref() == Some(&approved)
                && latest.cmp_precedence(&Version::parse(VERSION)?).is_gt(),
            "The release changed. Check for updates again."
        );
        let url = format!(
            "https://api.github.com/repos/{REPO}/releases/assets/{}",
            approved.id
        );
        let mut req = self
            .http
            .get(url)
            .header(header::ACCEPT, "application/octet-stream")
            .timeout(Duration::from_secs(90));
        if let Some(token) = &self.token {
            req = req.bearer_auth(token);
        }
        let mut res = req
            .send()
            .await
            .context("Could not fetch the release from GitHub.")?;
        if res.status().is_redirection() {
            let target = res
                .headers()
                .get(header::LOCATION)
                .and_then(|v| v.to_str().ok())
                .and_then(|s| reqwest::Url::parse(s).ok())
                .context("Invalid GitHub download redirect.")?;
            ensure!(
                target.scheme() == "https"
                    && target.port().is_none()
                    && target.username().is_empty()
                    && target.password().is_none()
                    && matches!(
                        target.host_str(),
                        Some(
                            "release-assets.githubusercontent.com"
                                | "objects.githubusercontent.com"
                        )
                    ),
                "Untrusted GitHub asset location."
            );
            // A signed asset URL never receives the repository token.
            res = self
                .http
                .get(target)
                .timeout(Duration::from_secs(90))
                .send()
                .await
                .context("Could not download the GitHub package.")?;
        }
        ensure!(
            res.status() == StatusCode::OK,
            "GitHub download failed (HTTP {}).",
            res.status().as_u16()
        );
        let mut bytes = Vec::with_capacity(approved.size as usize);
        while let Some(chunk) = res.chunk().await.context("Release download interrupted.")? {
            ensure!(
                bytes.len() + chunk.len() <= approved.size as usize,
                "Unexpected release size."
            );
            bytes.extend_from_slice(&chunk);
        }
        let version = expected.to_owned();
        tokio::task::spawn_blocking(move || {
            let exe = std::env::current_exe()?;
            let package = extract(
                &approved,
                bytes,
                exe.parent().context("Missing install directory.")?,
            )?;
            activate(package, &exe, &version)
        })
        .await
        .context("Installation interrupted.")?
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

fn extract(asset: &Asset, bytes: Vec<u8>, dir: &Path) -> Result<tempfile::TempPath> {
    ensure!(
        asset.eligible() && bytes.len() == asset.size as usize,
        "Invalid release size."
    );
    let digest = format!("sha256:{}", hex::encode(Sha256::digest(&bytes)));
    ensure!(
        asset.digest.as_ref() == Some(&digest),
        "Update checksum mismatch."
    );
    let mut archive = zip::ZipArchive::new(Cursor::new(bytes)).context("Invalid release ZIP.")?;
    let mut entry = archive
        .by_name("lifeos")
        .context("No lifeos executable in this release.")?;
    ensure!(
        entry.is_file() && !entry.is_symlink() && (1..=MAX_BINARY).contains(&entry.size()),
        "Invalid release executable."
    );
    let mut staged =
        NamedTempFile::new_in(dir).context("Cannot write to the install directory.")?;
    let size = std::io::copy(&mut entry.by_ref().take(MAX_BINARY + 1), &mut staged)?;
    ensure!(size == entry.size(), "Unexpected executable size.");
    staged.as_file().sync_all()?;
    Ok(staged.into_temp_path())
}

#[cfg(target_os = "linux")]
fn activate(staged: tempfile::TempPath, exe: &Path, version: &str) -> Result<()> {
    use std::fs;
    use std::os::unix::fs::PermissionsExt;
    fs::set_permissions(&staged, fs::Permissions::from_mode(0o700))?;
    let output = std::process::Command::new(&staged)
        .arg("--version")
        .env_clear()
        .output()
        .context("Cannot run the downloaded Linux executable.")?;
    ensure!(
        output.status.success() && output.stdout == format!("LifeOS {version}\n").as_bytes(),
        "Downloaded executable version does not match the release."
    );
    let dir = exe.parent().context("Missing executable directory.")?;
    let backup = NamedTempFile::new_in(dir)?;
    fs::copy(exe, backup.path()).context("Failed to back up the current executable.")?;
    backup.as_file().sync_all()?;
    backup
        .persist(dir.join("lifeos.previous"))
        .context("Cannot save the rollback executable.")?;
    staged
        .persist(exe)
        .context("Could not replace the executable.")?;
    Ok(())
}

#[cfg(not(target_os = "linux"))]
fn activate(_: tempfile::TempPath, _: &Path, _: &str) -> Result<()> {
    anyhow::bail!("In-app updates require Linux x86-64.")
}

#[cfg(test)]
mod tests {
    use super::*;
    fn archive() -> (Asset, Vec<u8>) {
        use std::io::Write;
        let mut zip = zip::ZipWriter::new(Cursor::new(Vec::new()));
        let opts = zip::write::SimpleFileOptions::default();
        zip.start_file(".env", opts).unwrap();
        zip.write_all(b"ignored").unwrap();
        zip.start_file("lifeos", opts).unwrap();
        zip.write_all(b"test binary").unwrap();
        let bytes = zip.finish().unwrap().into_inner();
        let asset = Asset {
            id: 1,
            name: "lifeos-wispbyte.zip".into(),
            size: bytes.len() as u64,
            digest: Some(format!("sha256:{}", hex::encode(Sha256::digest(&bytes)))),
        };
        (asset, bytes)
    }
    #[test]
    fn verifies_package_and_only_extracts_binary() {
        let dir = tempfile::tempdir().unwrap();
        let (mut asset, mut bytes) = archive();
        let file = extract(&asset, bytes.clone(), dir.path()).unwrap();
        assert_eq!(std::fs::read(file).unwrap(), b"test binary");
        assert!(!dir.path().join(".env").exists());
        bytes[1] ^= 1;
        assert!(extract(&asset, bytes.clone(), dir.path()).is_err());
        asset.digest = None;
        assert!(!asset.eligible());
        assert!(extract(&asset, bytes, dir.path()).is_err());
    }
    #[cfg(target_os = "linux")]
    #[test]
    fn replacement_preserves_the_old_binary_and_rejects_wrong_versions() {
        let dir = tempfile::tempdir().unwrap();
        let exe = dir.path().join("lifeos-live");
        std::fs::write(&exe, b"previous").unwrap();
        let candidate = || {
            let file = NamedTempFile::new_in(dir.path()).unwrap();
            std::fs::write(file.path(), b"#!/bin/sh\necho 'LifeOS 2.0.0'\n").unwrap();
            file.into_temp_path()
        };
        assert!(activate(candidate(), &exe, "2.0.1").is_err());
        assert_eq!(std::fs::read(&exe).unwrap(), b"previous");
        activate(candidate(), &exe, "2.0.0").unwrap();
        assert_eq!(
            std::fs::read(dir.path().join("lifeos.previous")).unwrap(),
            b"previous"
        );
        assert!(std::fs::read_to_string(exe).unwrap().contains("2.0.0"));
    }
    #[tokio::test]
    async fn refuses_an_asset_changed_after_confirmation() {
        use axum::{routing::get, Json, Router};
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let app = Router::new().route(
            "/",
            get(|| async {
                Json(serde_json::json!({
                    "tag_name":"v2.0.0","assets":[{"id":2,"name":"lifeos-wispbyte.zip","size":10,
                    "digest":format!("sha256:{}","a".repeat(64))}]
                }))
            }),
        );
        tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
        let mut updates = Updates::new(Client::new(), REPO.into(), None).unwrap();
        updates.endpoint = format!("http://{addr}");
        assert!(updates.check().await.package_ready);
        {
            let mut state = updates.state.write().await;
            state.install_blocked = None;
            state.asset = Some(archive().0);
        }
        assert!(updates.install("2.0.1").await.is_err());
        assert!(updates
            .install("2.0.0")
            .await
            .unwrap_err()
            .to_string()
            .contains("changed"));
        assert!(!updates.status().await.installing);
    }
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
