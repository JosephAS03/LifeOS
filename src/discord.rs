use crate::{
    db::{self, Db},
    setting,
    tasks::{self, Edit},
};
use anyhow::{bail, ensure, Context, Result};
use chrono::{Duration, TimeZone};
use chrono_tz::Tz;
use reqwest::Client;
use rusqlite::Connection;
use serde_json::{json, Value};
use std::sync::Arc;
use tokio::sync::RwLock;
use twilight_gateway::{Event, EventTypeFlags, Intents, Shard, ShardId, StreamExt};

const API: &str = "https://discord.com/api/v10";
const COMMANDS: &str = include_str!("commands.json");

#[derive(Clone)]
pub struct Bot {
    token: String,
    owner: String,
    guild: Option<String>,
    http: Client,
    endpoint: String,
    pub status: Arc<RwLock<String>>,
}

impl Bot {
    pub fn new(http: Client, preview: bool) -> Self {
        let token = if preview {
            String::new()
        } else {
            setting("DISCORD_TOKEN").unwrap_or_default()
        };
        let owner = setting("DISCORD_USER_ID").unwrap_or_default();
        let guild = setting("DISCORD_GUILD_ID");
        let status = if token.is_empty() {
            "Not configured"
        } else if owner.parse::<u64>().unwrap_or(0) == 0 {
            "Set DISCORD_USER_ID"
        } else if guild
            .as_ref()
            .is_some_and(|s| s.parse::<u64>().unwrap_or(0) == 0)
        {
            "Invalid guild ID"
        } else {
            "Connecting"
        };
        Self {
            token,
            owner,
            guild,
            http,
            endpoint: API.into(),
            status: Arc::new(RwLock::new(status.into())),
        }
    }
    pub fn enabled(&self) -> bool {
        !self.token.is_empty() && self.owner.parse::<u64>().unwrap_or(0) > 0
    }
    #[cfg(test)]
    pub fn mock(http: Client, endpoint: String) -> Self {
        Self {
            token: "test".into(),
            owner: "999".into(),
            guild: None,
            http,
            endpoint,
            status: Default::default(),
        }
    }
    async fn post(&self, path: &str, payload: Value) -> Result<reqwest::Response> {
        let res = self
            .http
            .post(format!("{}{path}", self.endpoint))
            .header("Authorization", format!("Bot {}", self.token))
            .json(&payload)
            .send()
            .await
            .map_err(|_| anyhow::anyhow!("Discord unreachable"))?;
        match res.status().as_u16() {
            401 => bail!("Discord rejected the bot token. Check DISCORD_TOKEN."),
            403 => bail!("Discord denied access. Check the bot permissions and DM settings."),
            429 => bail!("Discord rate limit reached. Try again later."),
            _ => ensure!(res.status().is_success(), "Discord HTTP {}", res.status()),
        }
        Ok(res)
    }
    async fn register(&self, id: String) -> Result<()> {
        if let Some(client) = setting("DISCORD_CLIENT_ID") {
            ensure!(client == id, "Discord client ID mismatch");
        }
        let scope = self
            .guild
            .as_ref()
            .map(|g| format!("/guilds/{g}"))
            .unwrap_or_default();
        // Upsert by command name rather than deleting unrelated commands on this application.
        for def in serde_json::from_str::<Vec<Value>>(COMMANDS)? {
            self.post(&format!("/applications/{id}{scope}/commands"), def)
                .await?;
        }
        Ok(())
    }
    pub async fn gateway(self, db: Db) {
        if self.status.read().await.as_str() != "Connecting" {
            return;
        }
        let mut registered = false;
        loop {
            let mut shard = Shard::new(
                ShardId::ONE,
                self.token.clone(),
                Intents::GUILDS | Intents::DIRECT_MESSAGES,
            );
            while let Some(event) = shard.next_event(EventTypeFlags::all()).await {
                match event {
                    Ok(Event::Ready(ready)) => {
                        *self.status.write().await = "Connected".into();
                        println!("[discord] connected");
                        if !registered {
                            registered = true;
                            let bot = self.clone();
                            tokio::spawn(async move {
                                if let Err(e) = bot.register(ready.application.id.to_string()).await
                                {
                                    eprintln!("[discord] command registration: {e}");
                                    *bot.status.write().await = "Check registration".into();
                                }
                            });
                        }
                    }
                    Ok(Event::InteractionCreate(i)) => {
                        if let Ok(payload) = serde_json::to_value(i.0) {
                            let (bot, db) = (self.clone(), db.clone());
                            tokio::spawn(async move {
                                if let Err(e) = bot.respond(db, payload).await {
                                    eprintln!("[discord] {e}");
                                }
                            });
                        }
                    }
                    Ok(Event::Resumed) => *self.status.write().await = "Connected".into(),
                    Ok(Event::GatewayClose(_)) | Err(_) => {
                        *self.status.write().await = "Reconnecting".into()
                    }
                    _ => {}
                }
            }
            *self.status.write().await = "Disconnected".into();
            tokio::time::sleep(std::time::Duration::from_secs(60)).await;
        }
    }
    async fn respond(&self, db: Db, i: Value) -> Result<()> {
        if i["type"] != 2 {
            return Ok(());
        }
        let author = i["member"]["user"]["id"]
            .as_str()
            .or_else(|| i["user"]["id"].as_str());
        let reply = if author != Some(&self.owner)
            || self
                .guild
                .as_ref()
                .is_some_and(|g| i["guild_id"].as_str().is_some_and(|id| id != g))
        {
            "This is a private LifeOS console.".into()
        } else {
            let data = i["data"].clone();
            let tz = db.1;
            db.run(move |c| command(c, tz, &data))
                .await
                .unwrap_or_else(|e| format!("LifeOS: {e}"))
        };
        self.post(&format!("/interactions/{}/{}/callback",i["id"].as_str().context("Missing interaction")?,
            i["token"].as_str().context("Missing response token")?),
            json!({"type":4,"data":{"content":clip(&reply),"flags":64,"allowed_mentions":{"parse":[]}}})).await?;
        Ok(())
    }
    pub async fn dm(&self, message: &str) -> Result<()> {
        let channel: Value = self
            .post("/users/@me/channels", json!({"recipient_id":self.owner}))
            .await?
            .json()
            .await
            .context("Invalid Discord DM channel response.")?;
        let id = channel["id"].as_str().context("Missing DM channel")?;
        self.post(
            &format!("/channels/{id}/messages"),
            json!({"content":clip(message),"allowed_mentions":{"parse":[]}}),
        )
        .await?;
        Ok(())
    }
}

fn clip(s: &str) -> String {
    s.chars().take(1000).collect()
}
fn date(at: i64, tz: Tz) -> String {
    tz.timestamp_opt(at, 0)
        .single()
        .map(|d| d.format("%Y-%m-%d %H:%M %Z").to_string())
        .unwrap_or_default()
}
fn health(c: &Connection, day: chrono::NaiveDate, tz: Tz) -> Result<String> {
    let s = db::summary(c, day, tz)?;
    let val = |k: &str| {
        s[k].as_f64()
            .map(|v| v.to_string())
            .unwrap_or_else(|| "n/a".into())
    };
    Ok(format!(
        "Health for {day}\nSteps: {}\nSleep hours: {}\nAverage heart rate: {}\nResting heart rate: {}\nWeight: {}",
        val("steps"),
        val("sleep"),
        val("pulse"),
        val("resting_pulse"),
        val("weight")
    ))
}

pub(crate) fn command(c: &Connection, tz: Tz, data: &Value) -> Result<String> {
    let mut options = json!({});
    for o in data["options"].as_array().into_iter().flatten() {
        if let Some(name) = o["name"].as_str() {
            options[name] = o["value"].clone();
        }
    }
    let s = |key: &str| options[key].as_str().unwrap_or_default();
    let number = |key: &str| options[key].as_i64().context("Enter a number");
    let id = || number("id");
    let today = db::day(tz);
    match data["name"].as_str().unwrap_or_default() {
        "today" => {
            let mut q=c.prepare("SELECT id,title,due FROM checklist WHERE completed=0 AND (due IS NULL OR due<=unixepoch()+86400) ORDER BY due IS NULL,due LIMIT 10")?;
            let mut lines = q
                .query_map([], |r| {
                    Ok(format!(
                        "#{} {} {}",
                        r.get::<_, i64>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, Option<i64>>(2)?
                            .map(|at| date(at, tz))
                            .unwrap_or_default()
                    ))
                })?
                .collect::<rusqlite::Result<Vec<_>>>()?;
            if lines.is_empty() {
                lines.push("No tasks due.".into());
            }
            lines.push(health(c, today, tz)?);
            Ok(lines.join("\n"))
        }
        "moment" => {
            let items = db::timeline(
                c,
                db::timestamp(s("at"))?,
                number("radius_minutes").unwrap_or(60).clamp(1, 525600) * 60,
                10,
            )?;
            let lines = items
                .as_array()
                .unwrap()
                .iter()
                .map(|i| {
                    format!(
                        "[{}] {} at {}",
                        i["domain"].as_str().unwrap_or_default(),
                        i["title"].as_str().unwrap_or_default(),
                        date(i["at"].as_i64().unwrap_or(0), tz)
                    )
                })
                .collect::<Vec<_>>();
            Ok(if lines.is_empty() {
                "No nearby timeline items.".into()
            } else {
                lines.join("\n")
            })
        }
        "mood" => {
            db::record(c, "mood", &options, tz)?;
            Ok(format!("Mood logged: {}", s("category")))
        }
        "task-add" => {
            let result = tasks::edit(
                c,
                false,
                "create",
                Edit {
                    titles: vec![s("title").into()],
                    due: options["due_at"].as_str().map(db::timestamp).transpose()?,
                    decay: options["decay_after_hours"].as_f64(),
                    category: options["category"].as_str().map(str::to_owned),
                    ..Default::default()
                },
            )?;
            Ok(format!(
                "Created task #{}: {}",
                result["ids"][0],
                s("title")
            ))
        }
        "task-done" => {
            tasks::edit(
                c,
                false,
                "complete",
                Edit {
                    ids: vec![id()?],
                    ..Default::default()
                },
            )?;
            Ok(format!("Completed task #{}", id()?))
        }
        "task-snooze" => {
            let mins = number("minutes")?;
            ensure!((1..=525600).contains(&mins), "Invalid minutes");
            let due = db::now() + mins * 60;
            tasks::edit(
                c,
                false,
                "snooze",
                Edit {
                    ids: vec![id()?],
                    due: Some(due),
                    ..Default::default()
                },
            )?;
            Ok(format!("Snoozed task #{} to {}", id()?, date(due, tz)))
        }
        "health-summary" => health(
            c,
            options["date"]
                .as_str()
                .map(str::parse)
                .transpose()?
                .unwrap_or(today),
            tz,
        ),
        "finance-recent" => {
            let items = db::finance(
                c,
                today - Duration::days(number("days").unwrap_or(30).clamp(1, 3650)),
            )?;
            let lines = items
                .as_array()
                .unwrap()
                .iter()
                .take(10)
                .map(|i| {
                    format!(
                        "{} {} {:.2}",
                        i["date"].as_str().unwrap_or_default(),
                        i["name"].as_str().unwrap_or_default(),
                        i["amount"].as_f64().unwrap_or_default()
                    )
                })
                .collect::<Vec<_>>();
            Ok(if lines.is_empty() {
                "No recent transactions.".into()
            } else {
                lines.join("\n")
            })
        }
        "message-me" => {
            let due = options["send_at"]
                .as_str()
                .map(db::timestamp)
                .transpose()?
                .unwrap_or_else(db::now);
            let r = db::record(
                c,
                "reminders",
                &json!({"message":s("message"),"due":due,"frequency":options.get("frequency"),"every":options.get("every")}),
                tz,
            )?;
            Ok(format!("Scheduled message #{}.", r["id"]))
        }
        _ => bail!("Unknown command"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use axum::{routing::post, Json, Router};
    #[tokio::test]
    async fn private_commands_and_dm_delivery() -> Result<()> {
        let (tx, mut rx) = tokio::sync::mpsc::unbounded_channel();
        let router = Router::new().route(
            "/{*path}",
            post(
                move |uri: axum::http::Uri, Json(data): Json<Value>| async move {
                    tx.send((uri.to_string(), data)).unwrap();
                    Json(json!({"id":"123"}))
                },
            ),
        );
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
        let endpoint = format!("http://{}", listener.local_addr()?);
        tokio::spawn(async move { axum::serve(listener, router).await.unwrap() });
        let bot = Bot::mock(Client::new(), endpoint);
        let db = Db::open(":memory:", chrono_tz::UTC)?;
        let mut event = json!({"user":{"id":"888"},"id":"1","token":"mock","type":2,
            "data":{"name":"task-add","options":[{"name":"title","value":"Test"}]}});
        bot.respond(db.clone(), event.clone()).await?;
        let (_, reply) = rx.try_recv()?;
        assert_eq!(reply["data"]["flags"], 64);
        assert!(reply["data"]["content"]
            .as_str()
            .unwrap()
            .contains("private"));
        event["user"]["id"] = json!("999");
        bot.respond(db.clone(), event).await?;
        assert_eq!(rx.try_recv()?.1["data"]["content"], "Created task #1: Test");
        bot.dm("Test message").await?;
        assert_eq!(rx.try_recv()?.1["recipient_id"], "999");
        let (path, payload) = rx.try_recv()?;
        assert_eq!(path, "/channels/123/messages");
        assert_eq!(payload["content"], "Test message");
        Ok(())
    }
}
