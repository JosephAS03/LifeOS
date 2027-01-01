use crate::{db::Db, discord::Bot, setting};
use anyhow::{ensure, Context, Result};
use chrono::{Timelike, Utc};
use chrono_tz::America::New_York;
use reqwest::Client;
use rusqlite::{params, Connection, OptionalExtension};
use serde_json::{json, Value};

#[derive(Clone)]
pub struct VoiceMonkey {
    token: String,
    device: String,
    endpoint: String,
}

impl VoiceMonkey {
    pub fn configured() -> Option<Self> {
        Some(Self {
            token: setting("VOICE_MONKEY_TOKEN")?,
            device: setting("VOICE_MONKEY_DEVICE")?,
            endpoint: "https://api-v3.voicemonkey.io/announce".into(),
        })
    }

    #[cfg(test)]
    pub fn mock(endpoint: String) -> Self {
        Self {
            token: "fake-secret".into(),
            device: "speaker".into(),
            endpoint,
        }
    }

    pub async fn announce(&self, http: &Client, message: &str) -> Result<()> {
        let response = http
            .post(&self.endpoint)
            .json(&json!({"token":self.token,"device":self.device,"speech":message}))
            .send()
            .await
            .context("Could not reach Voice Monkey.")?;
        ensure!(
            response.status().is_success(),
            "Voice Monkey returned HTTP {}. Check the v3 token and device ID.",
            response.status().as_u16()
        );
        let result: Value = response
            .json()
            .await
            .context("Invalid Voice Monkey response.")?;
        ensure!(
            result["success"] == true,
            "Voice Monkey did not confirm the announcement. Check the v3 token and device ID."
        );
        Ok(())
    }
}

pub fn get(c: &Connection, key: &str) -> Result<Option<String>> {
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

// The low two notified bits track due alerts; the next pair track final alerts.
const FINAL_WINDOW: i64 = 15 * 60;

async fn deliver(
    channel: i64,
    bot: &Bot,
    http: &Client,
    voice: Option<&VoiceMonkey>,
    message: &str,
) -> bool {
    if channel == 1 {
        bot.dm(message).await.is_ok()
    } else if let Some(voice) = voice {
        voice.announce(http, message).await.is_ok()
    } else {
        false
    }
}

async fn final_reminders(
    db: &Db,
    bot: &Bot,
    http: &Client,
    voice: Option<&VoiceMonkey>,
    mask: i64,
) -> Result<()> {
    for channel in [1_i64, 2] {
        if mask & channel == 0 {
            continue;
        }
        let bit = channel << 2;
        let deadlines = db
            .run(move |c| {
                let mut q = c.prepare(
                    "SELECT DISTINCT expires FROM checklist
                WHERE completed=0 AND expires<=unixepoch()+? AND notified & ?=0 ORDER BY expires",
                )?;
                let rows = q.query_map([FINAL_WINDOW, bit], |r| r.get::<_, i64>(0))?;
                Ok(rows.collect::<rusqlite::Result<Vec<_>>>()?)
            })
            .await?;
        for expires in deadlines {
            // Recheck after any preceding network requests, including delivery to the other channel.
            let tasks = db
                .run(move |c| {
                    let mut q = c.prepare(
                        "SELECT id,title FROM checklist
                    WHERE completed=0 AND expires=? AND notified & ?=0 ORDER BY category,id",
                    )?;
                    let rows = q.query_map([expires, bit], |r| {
                        Ok((r.get::<_, i64>(0)?, r.get::<_, String>(1)?))
                    })?;
                    Ok(rows.collect::<rusqlite::Result<Vec<_>>>()?)
                })
                .await?;
            let left = expires - crate::db::now();
            if tasks.is_empty() || !(1..=FINAL_WINDOW).contains(&left) {
                continue;
            }
            let minutes = (left + 59) / 60;
            let mut message = format!(
                "Final reminder. {} left before expiry: ",
                if minutes == 1 {
                    "1 minute".to_owned()
                } else {
                    format!("{minutes} minutes")
                }
            );
            for (i, (_, title)) in tasks.iter().enumerate() {
                if i > 0 && message.len() + title.len() > 900 {
                    message.push_str(&format!(", and {} more tasks", tasks.len() - i));
                    break;
                }
                if i > 0 {
                    message.push_str(", ");
                }
                message.push_str(title);
            }
            if !deliver(channel, bot, http, voice, &message).await {
                eprintln!("[alerts] final reminder failed for channel {channel}");
                continue;
            }
            db.run(move |c| {
                let mut update = c.prepare(
                    "UPDATE tasks SET notified=notified | ? WHERE id=?
                    AND id IN (SELECT id FROM task_windows WHERE id=? AND expires=?)",
                )?;
                for (id, _) in tasks {
                    update.execute([bit, id, id, expires])?;
                }
                Ok(())
            })
            .await?;
        }
    }
    Ok(())
}

pub async fn dispatch(
    db: &Db,
    bot: &Bot,
    http: &Client,
    voice: Option<&VoiceMonkey>,
) -> Result<()> {
    let mask = i64::from(bot.enabled()) + 2 * i64::from(voice.is_some());
    if mask == 0 {
        return Ok(());
    }
    final_reminders(db, bot, http, voice, mask).await?;
    let tz = db.1;
    let alerts=db.run(move |c|{
        // If one destination was down for an entire interval, do not block the next occurrence.
        let mut schedules=c.prepare("SELECT id,due,frequency,every,sent FROM reminders
            WHERE frequency IS NOT NULL AND sent!=0 AND due<=unixepoch()")?;
        let rows=schedules.query_map([],|r|Ok((r.get::<_,i64>(0)?,r.get::<_,i64>(1)?,
            r.get::<_,String>(2)?,r.get::<_,u32>(3)?,r.get::<_,i64>(4)?)))?
            .collect::<rusqlite::Result<Vec<_>>>()?;
        for (id,due,f,n,sent) in rows {
            let next=crate::tasks::advance(due,&f,n,tz)?;
            if next<=crate::db::now() || sent & mask == mask {
                c.execute("UPDATE reminders SET due=?,sent=0 WHERE id=?",[next,id])?;
            }
        }
        let mut q=c.prepare("SELECT id,'Task #'||id||' due: '||title,notified,1,due FROM checklist
            WHERE due<=unixepoch() AND completed=0 AND notified & ?1 != ?1
            AND (expires IS NULL OR expires>unixepoch()+?2)
            UNION ALL SELECT id,message,sent,0,due FROM reminders WHERE due<=unixepoch() AND sent & ?1 != ?1
            ORDER BY 5 LIMIT 30")?;
        let records=q.query_map([mask,FINAL_WINDOW],|r|Ok((r.get::<_,i64>(0)?,r.get::<_,String>(1)?,r.get::<_,i64>(2)?,r.get::<_,bool>(3)?,r.get::<_,i64>(4)?)))?
            .collect::<rusqlite::Result<Vec<_>>>()?;
        Ok(records)
    }).await?;
    for (id, message, done, task, due) in alerts {
        for channel in [1, 2] {
            if done & channel != 0 || mask & channel == 0 {
                continue;
            }
            let current = db
                .run(move |c| {
                    Ok(c.query_row(if task {
                    "SELECT EXISTS(SELECT 1 FROM checklist WHERE id=? AND due=? AND completed=0)"
                }else{
                    "SELECT EXISTS(SELECT 1 FROM reminders WHERE id=? AND due=?)"
                },[id,due],|r|r.get::<_,bool>(0))?)
                })
                .await?;
            if !current {
                break;
            }
            if !deliver(channel, bot, http, voice, &message).await {
                eprintln!("[alerts] delivery failed for #{id}, channel {channel}");
                continue;
            }
            db.run(move |c| {
                if task {
                    c.execute(
                        "UPDATE tasks SET notified=notified | ? WHERE id=? AND due=?",
                        params![channel, id, due],
                    )?;
                } else {
                    c.execute(
                        "UPDATE reminders SET sent=sent | ? WHERE id=? AND due=?",
                        params![channel, id, due],
                    )?;
                    let repeat = c
                        .query_row(
                            "SELECT frequency,every FROM reminders
                        WHERE id=? AND due=? AND frequency IS NOT NULL AND sent & ?3 = ?3",
                            [id, due, mask],
                            |r| Ok((r.get::<_, String>(0)?, r.get::<_, u32>(1)?)),
                        )
                        .optional()?;
                    if let Some((frequency, every)) = repeat {
                        // Advance from the scheduled time, not the delivery time. Skip missed repeats.
                        let now = crate::db::now();
                        let mut next = crate::tasks::advance(due, &frequency, every, tz)?;
                        while next <= now {
                            next = crate::tasks::advance(next, &frequency, every, tz)?;
                        }
                        c.execute("UPDATE reminders SET sent=0,due=? WHERE id=?", [next, id])?;
                    }
                }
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
