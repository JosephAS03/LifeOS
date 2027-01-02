use crate::tasks;
use anyhow::{bail, ensure, Context, Result};
use chrono::{DateTime, NaiveDate, NaiveDateTime, TimeZone, Utc};
use chrono_tz::Tz;
use rusqlite::{params, Connection, Params};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::sync::{Arc, Mutex};

#[derive(Clone)]
pub struct Db(Arc<Mutex<Connection>>, pub Tz);

impl Db {
    pub fn open(path: &str, tz: Tz) -> Result<Self> {
        let c = Connection::open(path)?;
        c.execute_batch(include_str!("schema.sql"))?;
        if !c.column_exists(None, "reminders", "frequency")? {
            c.execute_batch(
                "BEGIN;
                ALTER TABLE reminders ADD COLUMN frequency TEXT;
                ALTER TABLE reminders ADD COLUMN every INTEGER NOT NULL DEFAULT 1;
                COMMIT;",
            )?;
        }
        for table in ["tasks", "rules", "events", "reminders"] {
            if !c.column_exists(None, table, "space_id")? {
                c.execute_batch(&format!(
                    "ALTER TABLE {table} ADD COLUMN space_id INTEGER REFERENCES spaces(id)"
                ))?;
            }
        }
        // A repeating reminder advances in place; retain its previous occurrence for reports.
        c.execute_batch("CREATE TABLE IF NOT EXISTS reminder_history(
            id INTEGER NOT NULL, due INTEGER NOT NULL, message TEXT NOT NULL, space_id INTEGER REFERENCES spaces(id),
            PRIMARY KEY(id,due));
            CREATE TRIGGER IF NOT EXISTS archive_reminder BEFORE UPDATE OF due ON reminders
            WHEN OLD.frequency IS NOT NULL AND OLD.due<NEW.due AND OLD.sent!=0
            BEGIN
                INSERT OR IGNORE INTO reminder_history VALUES(OLD.id,OLD.due,OLD.message,OLD.space_id);
            END;")?;
        Ok(Self(Arc::new(Mutex::new(c)), tz))
    }
    pub async fn run<T: Send + 'static>(
        &self,
        f: impl FnOnce(&Connection) -> Result<T> + Send + 'static,
    ) -> Result<T> {
        let db = self.clone();
        tokio::task::spawn_blocking(move || {
            let mut c =
                db.0.lock()
                    .map_err(|_| anyhow::anyhow!("Database lock unavailable"))?;
            let tx = c.transaction()?;
            let out = f(&tx)?;
            tx.commit()?;
            Ok(out)
        })
        .await?
    }
}

pub fn rows(c: &Connection, sql: &str, args: impl Params) -> Result<Value> {
    let mut s = c.prepare(sql)?;
    let results = s
        .query_map(args, |r| r.get(0))?
        .collect::<rusqlite::Result<Vec<Value>>>()?;
    Ok(Value::Array(results))
}

pub fn text(s: &str, len: usize) -> Result<String> {
    ensure!(
        !s.trim().is_empty() && s.chars().count() <= len,
        "Enter between 1 and {len} characters"
    );
    Ok(s.trim().to_owned())
}

pub fn log(c: &Connection, domain: &str, title: &str, note: &str, at: Option<i64>) -> Result<()> {
    c.execute(
        "INSERT INTO log(domain,title,note,at) VALUES(?,?,?,coalesce(?,unixepoch()))",
        params![domain, title, note, at],
    )?;
    Ok(())
}

pub fn now() -> i64 {
    Utc::now().timestamp()
}
pub fn timestamp(s: &str) -> Result<i64> {
    if let Ok(dt) = DateTime::parse_from_rfc3339(s) {
        return Ok(dt.timestamp());
    }
    Ok(NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S")
        .context("Use an ISO timestamp with timezone")?
        .and_utc()
        .timestamp())
}
pub fn day(tz: Tz) -> NaiveDate {
    Utc::now().with_timezone(&tz).date_naive()
}
pub fn date_bounds(start: NaiveDate, end: NaiveDate, tz: Tz) -> Result<[i64; 2]> {
    let midnight = |d: NaiveDate| {
        tz.from_local_datetime(&d.and_hms_opt(0, 0, 0).unwrap())
            .earliest()
            .context("Invalid day")
            .map(|t| t.timestamp())
    };
    Ok([
        midnight(start)?,
        midnight(end.succ_opt().context("Invalid date")?)?,
    ])
}
pub fn summary(c: &Connection, date: NaiveDate, tz: Tz) -> Result<Value> {
    let [from, to] = date_bounds(date, date, tz)?;
    Ok(c.query_row("SELECT json_object('steps',coalesce(sum(value) FILTER(WHERE metric='step_count'),0),
        'sleep',round(coalesce(sum(value) FILTER(WHERE metric IN ('sleep_hours','sleep_interval')),0),2),
        'pulse',round(avg(value) FILTER(WHERE metric='heart_rate'),1),
        'resting_pulse',round(avg(value) FILTER(WHERE metric='resting_heart_rate'),1),
        'weight',(SELECT value FROM health WHERE metric='weight' AND at>=?1 AND at<?2 ORDER BY at DESC,id DESC LIMIT 1))
        FROM health WHERE at>=?1 AND at<?2",[from,to],|r|r.get(0))?)
}
pub fn timeline(c: &Connection, at: i64, radius: i64, limit: i64) -> Result<Value> {
    rows(
        c,
        "SELECT json_object('id',id,'domain',domain,'title',title,'note',note,'at',at)
        FROM log WHERE at BETWEEN ? AND ? ORDER BY at DESC,id DESC LIMIT ?",
        [at - radius, at + radius, limit],
    )
}
pub fn finance(c: &Connection, from: NaiveDate) -> Result<Value> {
    rows(
        c,
        "SELECT json_object('id',id,'name',name,'amount',amount,'date',date,'account',account)
        FROM finance WHERE date>=? ORDER BY date DESC,id DESC LIMIT 1000",
        [from.to_string()],
    )
}
pub fn snapshot(c: &Connection, tz: Tz, managed: bool) -> Result<Value> {
    let today = day(tz);
    let data = json!({
        "spaces":crate::spaces::list(c)?,
        "tasks":tasks::list(c,managed)?,
        "rules":tasks::rules(c)?,
        "summary":summary(c,today,tz)?,
        "health":rows(c,"SELECT json_object('id',id,'metric',metric,'value',value,'unit',unit,'at',at) FROM health ORDER BY at DESC,id DESC LIMIT 200",[])?,
        "finance":finance(c,NaiveDate::MIN)?,
        "moods":rows(c,"SELECT json_object('id',id,'title',title,'note',note,'at',at) FROM log WHERE domain='Mood' ORDER BY at DESC,id DESC LIMIT 100",[])?,
        "timeline":timeline(c,now(),100*365*86400,250)?,
        "reminders":rows(c,"SELECT json_object('id',id,'message',message,'due',due,'sent',sent,
            'frequency',frequency,'every',every,'space_id',space_id) FROM reminders
            ORDER BY (frequency IS NULL AND sent!=0),due LIMIT 200",[])?,
        "today":today,"zone":tz.name(),"server_ms":Utc::now().timestamp_millis()
    });
    Ok(data)
}

pub fn record(c: &Connection, domain: &str, p: &Value, tz: Tz) -> Result<Value> {
    let s = |k: &str| p[k].as_str().unwrap_or_default();
    match domain {
        "mood" => log(
            c,
            "Mood",
            &text(s("category"), 64)?,
            s("note"),
            p["at"].as_i64(),
        )?,
        "health" => {
            let metric = text(s("type"), 64)?;
            let at = p["at"]
                .as_i64()
                .or_else(|| {
                    s("start_at")
                        .parse::<DateTime<Utc>>()
                        .ok()
                        .map(|t| t.timestamp())
                })
                .unwrap_or_else(now);
            let value = if metric == "sleep_interval" {
                (timestamp(s("end_at"))? - at) as f64 / 3600.
            } else {
                p["value"]
                    .as_f64()
                    .or_else(|| s("value").parse().ok())
                    .context("Enter a measurement")?
            };
            ensure!(value.is_finite() && value >= 0., "Invalid measurement");
            if c.execute("INSERT INTO health(metric,value,unit,at,source_id) VALUES(?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING",
                params![metric,value,s("unit"),at,p["key"].as_str()])?>0{
                log(c,"Health",&metric,&format!("{} {}",value,s("unit")),Some(at))?;
            }else{return Ok(json!({"inserted":0}))}
        }
        "finance" => {
            let date = s("date").parse::<NaiveDate>().context("Invalid date")?;
            let amount = p["amount"].as_f64().context("Invalid amount")?;
            let name = text(s("name"), 240)?;
            if c.execute("INSERT INTO finance(name,amount,date,account,source_id) VALUES(?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING",
                params![name,amount,date.to_string(),s("account"),p["key"].as_str()])?>0{
                log(c,"Finance",&name,&format!("{amount:.2}"),date.and_hms_opt(12,0,0).and_then(|d|d.and_local_timezone(tz).earliest()).map(|t|t.timestamp()))?;
            }else{return Ok(json!({"inserted":0}))}
        }
        "reminders" => {
            let message = text(s("message"), 1500)?;
            let due = p["due"].as_i64().unwrap_or_else(now);
            ensure!((0..=32503680000).contains(&due), "Invalid reminder date");
            let frequency = p["frequency"]
                .as_str()
                .filter(|s| !s.is_empty() && *s != "once");
            let every = if p["every"].is_null() {
                1
            } else {
                p["every"].as_u64().context("Invalid interval")?
            };
            ensure!((1..=365).contains(&every), "Interval must be 1 to 365");
            if let Some(f) = frequency {
                tasks::advance(due, f, every as u32, tz)?;
            }
            let space = crate::spaces::target(c, p["space_id"].as_i64())?;
            c.execute(
                "INSERT INTO reminders(message,due,frequency,every,space_id) VALUES(?,?,?,?,?)",
                params![message, due, frequency, every, space],
            )?;
            let id = c.last_insert_rowid();
            log(c, "Reminders", &message, "Scheduled", None)?;
            return Ok(json!({"id":id}));
        }
        "cancel" => {
            c.execute(
                "DELETE FROM reminders WHERE id=? AND (sent=0 OR frequency IS NOT NULL)",
                [p["id"].as_i64().context("Invalid reminder")?],
            )?;
        }
        _ => bail!("Unknown record type"),
    }
    Ok(json!({"inserted":1}))
}

pub fn bridge_import(c: &Connection, body: &Value, tz: Tz) -> Result<Value> {
    let mut count = 0;
    for row in body["records"].as_array().context("Missing records")? {
        let mut r = row.clone();
        r["at"] = json!(timestamp(
            row["start_at"].as_str().context("Missing start_at")?
        )?);
        let id = row["source_id"]
            .as_str()
            .map(str::to_owned)
            .unwrap_or_else(|| hex::encode(Sha256::digest(row.to_string())));
        r["key"] = json!(format!("{}:{}", body["source"], id));
        count += record(c, "health", &r, tz)?["inserted"]
            .as_u64()
            .unwrap_or(0);
    }
    Ok(json!({"inserted":count}))
}
