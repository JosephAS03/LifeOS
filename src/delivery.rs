use crate::{db::Db, discord::Bot, setting};
use anyhow::Result;
use chrono::{Timelike, Utc};
use chrono_tz::America::New_York;
use reqwest::Client;
use rusqlite::{params, Connection, OptionalExtension};
use serde_json::json;

fn get(c: &Connection, key: &str) -> Result<Option<String>> {
    Ok(
        c.query_row("SELECT value FROM settings WHERE key=?", [key], |r| {
            r.get(0)
        })
        .optional()?,
    )
}
pub fn set(c: &Connection, key: &str, value: &str) -> Result<()> {
    c.execute("INSERT OR REPLACE INTO settings VALUES(?,?)", [key, value])?;
    Ok(())
}
pub fn today() -> String {
    Utc::now().with_timezone(&New_York).date_naive().to_string()
}

pub async fn dispatch(db: &Db, bot: &Bot, http: &Client) -> Result<()> {
    let voice = setting("VOICE_MONKEY_TOKEN").zip(setting("VOICE_MONKEY_DEVICE"));
    let mask = i64::from(bot.enabled()) + 2 * i64::from(voice.is_some());
    if mask == 0 {
        return Ok(());
    }
    let alerts=db.run(move |c|{
        let mut q=c.prepare("SELECT id,'Task #'||id||' due: '||title,notified,1,due FROM checklist
            WHERE due<=unixepoch() AND completed=0 AND notified & ?1 != ?1
            UNION ALL SELECT id,message,sent,0,due FROM reminders WHERE due<=unixepoch() AND sent & ?1 != ?1
            ORDER BY 5 LIMIT 30")?;
        let records=q.query_map([mask],|r|Ok((r.get::<_,i64>(0)?,r.get::<_,String>(1)?,r.get::<_,i64>(2)?,r.get::<_,bool>(3)?,r.get::<_,i64>(4)?)))?
            .collect::<rusqlite::Result<Vec<_>>>()?;
        Ok(records)
    }).await?;
    for (id, message, done, task, due) in alerts {
        for channel in [1, 2] {
            if done & channel != 0 || mask & channel == 0 {
                continue;
            }
            let ok = if channel == 1 {
                bot.dm(&message).await.is_ok()
            } else if let Some((token, device)) = &voice {
                http.post("https://api-v3.voicemonkey.io/announce")
                    .json(&json!({"token":token,"device":device,"speech":message}))
                    .send()
                    .await
                    .is_ok_and(|r| r.status().is_success())
            } else {
                false
            };
            if !ok {
                eprintln!("[alerts] delivery failed for #{id}, channel {channel}");
                continue;
            }
            db.run(move |c| {
                c.execute(
                    if task {
                        "UPDATE tasks SET notified=notified | ? WHERE id=? AND due=?"
                    } else {
                        "UPDATE reminders SET sent=sent | ? WHERE id=? AND due=?"
                    },
                    params![channel, id, due],
                )?;
                Ok(())
            })
            .await?;
        }
    }
    let local = Utc::now().with_timezone(&New_York);
    if bot.enabled() && (local.hour(), local.minute()) >= (21, 30) {
        let needed = db
            .run(|c| Ok(get(c, "login")? != Some(today()) && get(c, "checkin")? != Some(today())))
            .await?;
        if needed
            && bot
                .dm("LifeOS check-in: you have not signed in today by 9:30 PM Eastern.")
                .await
                .is_ok()
        {
            db.run(|c| set(c, "checkin", &today())).await?;
        }
    }
    Ok(())
}
