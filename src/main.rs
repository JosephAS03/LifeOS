mod calendar;
mod db;
mod delivery;
mod discord;
mod google;
mod health;
mod import;
mod simplefin;
mod tasks;
#[cfg(test)]
mod tests;
mod updates;
mod web;

use anyhow::{Context, Result};
use std::{env, path::Path, time::Duration};

fn setting(name: &str) -> Option<String> {
    env::var(name)
        .ok()
        .map(|s| s.trim().to_owned())
        .filter(|s| !s.is_empty())
}

#[tokio::main]
async fn main() -> Result<()> {
    let args = env::args().skip(1).collect::<Vec<_>>();
    if args == ["--version"] {
        println!("LifeOS {}", env!("CARGO_PKG_VERSION"));
        return Ok(());
    }
    let preview = args.first().is_some_and(|s| s == "--preview");
    if !preview {
        dotenvy::dotenv().ok();
    }
    let tz = setting("LIFE_OS_TIMEZONE")
        .unwrap_or_else(|| "America/New_York".into())
        .parse()
        .context("Invalid LIFE_OS_TIMEZONE")?;
    let path = if preview {
        "data/preview.sqlite".into()
    } else {
        setting("LIFE_OS_DB").unwrap_or_else(|| "data/lifeos.sqlite".into())
    };
    if let Some(parent) = Path::new(&path).parent() {
        std::fs::create_dir_all(parent)?;
    }
    let db = db::Db::open(&path, tz)?;
    if let [command, dir, user] = args.as_slice() {
        if command == "import" {
            let (dir, user) = (dir.clone(), user.clone());
            let count = db
                .run(move |c| import::migrate(c, Path::new(&dir), &user))
                .await?;
            println!("Processed {count} rows");
            return Ok(());
        }
    }
    anyhow::ensure!(
        args.is_empty() || (preview && args.len() == 1),
        "Usage: lifeos [import CSV_DIRECTORY USER_ID | --preview]"
    );
    let allocation = setting("SERVER_PORT").or_else(|| setting("PORT"));
    let host = if preview {
        "127.0.0.1".into()
    } else {
        setting("LIFE_OS_HOST").unwrap_or_else(|| {
            if allocation.is_some() {
                "0.0.0.0".into()
            } else {
                "127.0.0.1".into()
            }
        })
    };
    let port = if preview {
        setting("LIFE_OS_PREVIEW_PORT")
    } else {
        allocation
    }
    .unwrap_or_else(|| "8080".into())
    .parse::<u16>()?;
    let listener = tokio::net::TcpListener::bind((host.as_str(), port)).await?;
    println!(
        "LifeOS {} listening on {}",
        env!("CARGO_PKG_VERSION"),
        listener.local_addr()?
    );
    let public = !listener.local_addr()?.ip().is_loopback();
    let setup_code = if public && db.run(web::password_hash).await?.is_none() {
        let code = hex::encode(rand::random::<[u8; 12]>());
        println!("First sign-in code (private): {code}");
        Some(code)
    } else {
        None
    };
    let http = reqwest::Client::builder()
        .user_agent(concat!("LifeOS/", env!("CARGO_PKG_VERSION")))
        .timeout(Duration::from_secs(15))
        .redirect(reqwest::redirect::Policy::none())
        .build()?;
    let bot = discord::Bot::new(http.clone(), preview);
    let voice = if preview {
        None
    } else {
        delivery::VoiceMonkey::configured()
    };
    let updates = updates::Updates::new(
        http.clone(),
        setting("LIFE_OS_REPO").unwrap_or_else(|| updates::REPO.into()),
        if preview {
            None
        } else {
            setting("GITHUB_TOKEN")
        },
    )?;
    let app = web::App {
        google: if preview {
            None
        } else {
            google::Google::configured()
        },
        simplefin: if preview {
            None
        } else {
            simplefin::SimpleFin::configured()
        },
        db: db.clone(),
        bot: bot.clone(),
        voice: voice.clone(),
        updates: updates.clone(),
        setup_code,
        preview,
        sessions: Default::default(),
        auth_lock: Default::default(),
        secure: public && setting("LIFE_OS_ALLOW_HTTP").as_deref() != Some("1"),
        http: http.clone(),
    };
    let restart = updates.restart.clone();
    tokio::spawn(updates.schedule());
    if !preview {
        tokio::spawn(bot.clone().gateway(db.clone()));
        let (db, http) = (db.clone(), http.clone());
        tokio::spawn(async move {
            loop {
                if let Err(e) = delivery::dispatch(&db, &bot, &http, voice.as_ref()).await {
                    eprintln!("[alerts] {e}")
                }
                tokio::time::sleep(Duration::from_secs(15)).await;
            }
        });
        if let Some(simplefin) = app.simplefin.clone() {
            let (db, http) = (app.db.clone(), app.http.clone());
            tokio::spawn(async move {
                loop {
                    if simplefin.sync(&db, &http).await.is_err() {
                        eprintln!("[finance] sync failed");
                    }
                    tokio::time::sleep(Duration::from_secs(23 * 3600)).await;
                }
            });
        }
    }
    tokio::spawn(async move {
        loop {
            if let Err(e) = db.run(move |c| tasks::generate(c, db::now(), tz)).await {
                eprintln!("[tasks] {e}")
            }
            tokio::time::sleep(Duration::from_secs(30)).await;
        }
    });
    // Resolve the original filename before Linux marks the old inode as deleted.
    #[cfg(target_os = "linux")]
    let exe = env::current_exe()?;
    axum::serve(listener, web::router(app))
        .with_graceful_shutdown(async move { restart.notified().await })
        .await?;
    #[cfg(target_os = "linux")]
    {
        use std::os::unix::process::CommandExt;
        let failure = std::process::Command::new(&exe).args(&args).exec();
        eprintln!("[updates] Restart failed: {failure}. Restoring previous executable.");
        std::fs::rename(exe.with_file_name("lifeos.previous"), &exe)?;
        return Err(std::process::Command::new(exe).args(&args).exec().into());
    }
    #[cfg(not(target_os = "linux"))]
    Ok(())
}
