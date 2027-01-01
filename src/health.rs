use crate::{db, delivery};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, NaiveDate};
use chrono_tz::Tz;
use rusqlite::{params, Connection};
use serde_json::{json, Value};

// Health Auto Export v2, summarized per day. A later sync revises the same daily
// number instead of adding another copy of the day's steps or sleep.
pub fn import(c: &Connection, tz: Tz, input: &Value) -> Result<Value> {
    let metrics = input["data"]["metrics"]
        .as_array()
        .or_else(|| input["metrics"].as_array())
        .context("Expected Health Auto Export JSON v2 metrics.")?;
    let mut written = 0;
    let mut skipped = 0;
    let mut accepted = false;
    let mut seen = std::collections::HashSet::new();
    let mut upsert = c.prepare(
        "INSERT INTO health(metric,value,unit,at,source_id) VALUES(?,?,?,?,?)
        ON CONFLICT(source_id) DO UPDATE SET value=excluded.value,unit=excluded.unit,at=excluded.at
        WHERE value<>excluded.value OR unit<>excluded.unit OR at<>excluded.at",
    )?;
    for m in metrics {
        let metric = match m["name"].as_str().unwrap_or_default() {
            "step_count" => "step_count",
            "sleep_analysis" => "sleep_hours",
            "heart_rate" => "heart_rate",
            "resting_heart_rate" => "resting_heart_rate",
            "weight_body_mass" | "body_mass" | "weight" => "weight",
            "active_energy" | "active_energy_burned" => "active_energy",
            "walking_running_distance" | "walking_+_running_distance" => "walking_distance",
            _ => {
                skipped += 1;
                continue;
            }
        };
        let unit = match metric {
            "sleep_hours" => "h",
            "step_count" => "steps",
            "heart_rate" | "resting_heart_rate" => "bpm",
            _ => m["units"].as_str().unwrap_or_default(),
        };
        ensure!(unit.len() <= 32, "Invalid measurement unit");
        for sample in m["data"].as_array().context("Expected metric samples.")? {
            let date = sample["date"]
                .as_str()
                .context("Missing date. Use daily summaries.")?;
            let day = if let Ok(day) = date.parse::<NaiveDate>() {
                day
            } else {
                DateTime::parse_from_rfc3339(date)
                    .or_else(|_| DateTime::parse_from_str(date, "%Y-%m-%d %H:%M:%S %z"))
                    .context("Invalid measurement date.")?
                    .date_naive()
            };
            let key = format!("apple-daily:{metric}:{day}");
            ensure!(
                seen.insert(key.clone()),
                "Use Summarize Data with daily grouping."
            );
            let qty = match metric {
                "sleep_hours" => sample["totalSleep"].as_f64(),
                "heart_rate" => sample["Avg"].as_f64().or_else(|| sample["qty"].as_f64()),
                _ => sample["qty"].as_f64(),
            };
            let Some(value) = qty.filter(|n| n.is_finite() && *n >= 0.) else {
                skipped += 1;
                continue;
            };
            let at = db::date_bounds(day, day, tz)?[0];
            accepted = true;
            written += upsert.execute(params![metric, value, unit, at, key])?;
        }
    }
    ensure!(accepted, "No supported daily measurements.");
    delivery::set(c, "apple_last", &db::now().to_string())?;
    delivery::set(c, "apple_count", &written.to_string())?;
    Ok(json!({"updated":written,"skipped":skipped}))
}
