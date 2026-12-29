use crate::{
    db::{self, Db},
    setting,
};
use anyhow::{ensure, Context, Result};
use chrono::DateTime;
use rusqlite::{params, Connection};
use serde_json::{json, Value};
use std::{collections::HashMap, path::Path};

pub async fn sync(db: &Db, http: &reqwest::Client) -> Result<Value> {
    let access = setting("SIMPLEFIN_ACCESS_URL").context("SimpleFIN is not configured")?;
    let mut url = reqwest::Url::parse(&format!("{}/accounts", access.trim_end_matches('/')))
        .context("Invalid SimpleFIN URL")?;
    ensure!(
        url.scheme() == "https" && url.password().is_some(),
        "Expected a SimpleFIN access URL"
    );
    url.query_pairs_mut()
        .append_pair("start-date", &(db::now() - 90 * 86400).to_string());
    let response = http
        .get(url)
        .send()
        .await
        .ok()
        .filter(|r| r.status().is_success())
        .context("SimpleFIN sync failed")?;
    let body = response
        .json::<Value>()
        .await
        .ok()
        .context("Unexpected SimpleFIN response")?;
    let tz = db.1;
    db.run(move|c|{
        let mut inserted=0;
        for a in body["accounts"].as_array().context("No accounts returned")?{
            for t in a["transactions"].as_array().into_iter().flatten(){
                if t["pending"]==true{continue}
                let date=DateTime::from_timestamp(t["posted"].as_i64().context("Missing posting time")?,0).context("Invalid posting time")?.with_timezone(&tz).date_naive();
                let amount=t["amount"].as_str().context("Missing amount")?.parse::<f64>()?;
                let row=json!({"name":t["description"],"date":date,"amount":amount,"account":a["name"],
                    "key":format!("{}:{}",a["id"].as_str().context("Missing account ID")?,t["id"].as_str().context("Missing transaction ID")?)});
                inserted+=db::record(c,"finance",&row,tz)?["inserted"].as_u64().unwrap_or_default();
            }
        }
        Ok(json!({"inserted":inserted}))
    }).await
}

pub fn migrate(c: &Connection, dir: &Path, owner: &str) -> Result<usize> {
    let mut groups = HashMap::new();
    let mut count = 0;
    ensure!(c.query_row("SELECT NOT EXISTS(SELECT 1 FROM settings WHERE key='migrated') AND NOT EXISTS(SELECT 1 FROM tasks) AND NOT EXISTS(SELECT 1 FROM rules) AND NOT EXISTS(SELECT 1 FROM log)",[],|r|r.get::<_,bool>(0))?,"Migration requires a fresh database");
    for table in [
        "task_groups",
        "tasks",
        "task_recurring_rules",
        "mood_entries",
        "health_records",
        "voice_reminders",
        "finance_transactions",
    ] {
        let path = dir.join(format!("{table}.csv"));
        if !path.is_file() {
            continue;
        }
        let mut reader = csv::Reader::from_path(&path)?;
        for record in reader.deserialize::<HashMap<String, String>>() {
            let r = record?;
            let field = |k: &str| {
                r.get(k)
                    .map(String::as_str)
                    .filter(|s| !matches!(*s, "NULL" | "\\N"))
                    .unwrap_or("")
            };
            if table != "finance_transactions" && field("wp_user_id") != owner {
                continue;
            }
            let time = |k: &str| {
                if field(k).is_empty() {
                    Ok(None)
                } else {
                    db::timestamp(field(k)).map(Some)
                }
            };
            let num = |k: &str, d: f64| {
                if field(k).is_empty() {
                    Ok(d)
                } else {
                    field(k).parse::<f64>()
                }
            };
            let cat = groups
                .get(field("group_id"))
                .cloned()
                .unwrap_or_else(|| "General".to_string());
            match table {
                "task_groups" => {
                    groups.insert(field("id").to_owned(), field("name").to_owned());
                }
                "tasks" => {
                    let completed =
                        field("completion_status") == "completed" || field("status") == "completed";
                    let hidden = matches!(field("status"), "decayed" | "cancelled" | "canceled")
                        || field("visibility_status") == "decayed";
                    let due = time("due_at")?;
                    let occurrence = field("recurrence_key")
                        .strip_prefix("recurring_")
                        .and_then(|k| k.split_once('_'))
                        .and_then(|(id, _)| due.map(|d| format!("{id}:{d}")));
                    c.execute("INSERT INTO tasks(id,title,category,due,decay,completed,hidden,occurrence,notified) VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(occurrence) DO NOTHING",
                        params![field("id"),field("title"),cat,due,num("decay_after_hours",12.)?,completed,hidden,occurrence,
                            if due.is_some_and(|d|d<db::now()){3}else{0}])?;
                }
                "task_recurring_rules" => {
                    let Some(due) = time("next_due_at")? else {
                        continue;
                    };
                    let freq = field("frequency");
                    let every = field("interval_count").parse::<u32>()?;
                    ensure!(
                        matches!(freq, "daily" | "hourly" | "weekly" | "monthly" | "yearly")
                            && (1..=365).contains(&every),
                        "Unsupported schedule"
                    );
                    let meta: Value =
                        serde_json::from_str(field("metadata_json")).unwrap_or_default();
                    let custom = ["weekdays", "skip_dates", "date_overrides"]
                        .iter()
                        .any(|k| {
                            meta[k].as_array().is_some_and(|a| !a.is_empty())
                                || meta[k].as_object().is_some_and(|o| !o.is_empty())
                        });
                    if custom {
                        eprintln!("Paused custom rule #{} for review", field("id"));
                    }
                    c.execute("INSERT INTO rules(id,title,category,due,decay,frequency,every,lead,active,ends) VALUES(?,?,?,?,?,?,?,?,?,?)",
                        params![field("id"),field("title"),cat,due,num("decay_after_hours",12.)?,freq,every,num("seen_at_hours",4.)?,
                            field("status")=="active"&&!custom,time("end_at")?])?;
                }
                "mood_entries" => db::log(
                    c,
                    "Mood",
                    field("category"),
                    field("note"),
                    time("happened_at")?,
                )?,
                "health_records" => {
                    let at = db::timestamp(field("start_at"))?;
                    let value = if field("metric_type") == "sleep_interval" {
                        (time("end_at")?.unwrap_or(at) - at) as f64 / 3600.
                    } else {
                        num("value_decimal", 0.)?
                    };
                    c.execute(
                        "INSERT INTO health(metric,value,unit,at) VALUES(?,?,?,?)",
                        params![field("metric_type"), value, field("unit"), at],
                    )?;
                }
                "voice_reminders" => {
                    if field("status") != "scheduled" {
                        continue;
                    }
                    c.execute(
                        "INSERT INTO reminders(message,due) VALUES(?,?)",
                        params![
                            field("message"),
                            time("scheduled_at")?.context("Missing send time")?
                        ],
                    )?;
                }
                "finance_transactions" => {
                    c.execute(
                        "INSERT INTO finance(name,amount,date,account,source_id) VALUES(?,?,?,?,?)",
                        params![
                            field("name"),
                            num("amount", 0.)?,
                            field("date_posted"),
                            field("account_id"),
                            format!("{}:{}", field("account_id"), field("transaction_id"))
                        ],
                    )?;
                }
                _ => unreachable!(),
            }
            count += 1;
        }
    }
    ensure!(count > 0, "No matching CSV rows");
    crate::delivery::set(c, "migrated", owner)?;
    Ok(count)
}
