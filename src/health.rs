use crate::{db, delivery};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, NaiveDate};
use chrono_tz::Tz;
use rusqlite::{params, Connection};
use serde::Deserialize;
use serde_json::{json, value::RawValue, Value};
use std::collections::HashMap;

#[derive(Deserialize)]
struct Export<'a> {
    #[serde(borrow)]
    data: Option<Metrics<'a>>,
    #[serde(borrow)]
    metrics: Option<Vec<Metric<'a>>>,
}
#[derive(Deserialize)]
struct Metrics<'a> {
    #[serde(borrow)]
    metrics: Vec<Metric<'a>>,
}
#[derive(Deserialize)]
struct Metric<'a> {
    name: String,
    units: Option<String>,
    #[serde(borrow)]
    data: Option<&'a RawValue>,
}

struct Measurement {
    metric: &'static str,
    value: f64,
    unit: String,
    at: i64,
}
#[derive(Default)]
pub struct Batch {
    records: HashMap<String, Measurement>,
    skipped: usize,
}

// Skip the sample arrays of unrelated metrics without building a JSON tree
// for the entire upload. Parse daily summaries outside the SQLite transaction.
pub fn parse(body: &[u8], tz: Tz) -> Result<Batch> {
    let input: Export =
        serde_json::from_slice(body).context("Expected Health Auto Export JSON v2 metrics.")?;
    let metrics = input
        .data
        .map(|data| data.metrics)
        .or(input.metrics)
        .context("Expected Health Auto Export JSON v2 metrics.")?;
    let mut batch = Batch::default();
    let mut supported = false;
    for m in metrics {
        let metric = match m.name.as_str() {
            "step_count" => "step_count",
            "sleep_analysis" => "sleep_hours",
            "heart_rate" => "heart_rate",
            "resting_heart_rate" => "resting_heart_rate",
            "weight_body_mass" | "body_mass" | "weight" => "weight",
            "active_energy" | "active_energy_burned" => "active_energy",
            "walking_running_distance" | "walking_+_running_distance" => "walking_distance",
            _ => {
                batch.skipped += 1;
                continue;
            }
        };
        supported = true;
        let unit = match metric {
            "sleep_hours" => "h",
            "step_count" => "steps",
            "heart_rate" | "resting_heart_rate" => "bpm",
            _ => m.units.as_deref().unwrap_or_default(),
        };
        ensure!(unit.len() <= 32, "Invalid measurement unit");
        let samples: Vec<&RawValue> =
            serde_json::from_str(m.data.context("Expected metric samples.")?.get())
                .context("Expected metric samples.")?;
        for sample in samples {
            let sample: Value =
                serde_json::from_str(sample.get()).context("Invalid measurement.")?;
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
                !batch.records.contains_key(&key),
                "Use Summarize Data with daily grouping."
            );
            let qty = match metric {
                "sleep_hours" => sample["totalSleep"].as_f64(),
                "heart_rate" => sample["Avg"].as_f64().or_else(|| sample["qty"].as_f64()),
                _ => sample["qty"].as_f64(),
            };
            let Some(value) = qty.filter(|n| n.is_finite() && *n >= 0.) else {
                batch.skipped += 1;
                continue;
            };
            let at = db::date_bounds(day, day, tz)?[0];
            batch.records.insert(
                key,
                Measurement {
                    metric,
                    value,
                    unit: unit.into(),
                    at,
                },
            );
        }
    }
    ensure!(
        !batch.records.is_empty() || (!supported && batch.skipped > 0),
        "No supported daily measurements. Use Summarize Data with daily grouping."
    );
    Ok(batch)
}

impl Batch {
    pub fn save(self, c: &Connection) -> Result<Value> {
        let mut written = 0;
        // A batch of unrelated metrics should not stop subsequent requests
        // or overwrite the last successful upload status.
        if !self.records.is_empty() {
            let mut upsert = c.prepare(
                "INSERT INTO health(metric,value,unit,at,source_id) VALUES(?,?,?,?,?)
                ON CONFLICT(source_id) DO UPDATE SET value=excluded.value,unit=excluded.unit,at=excluded.at
                WHERE value<>excluded.value OR unit<>excluded.unit OR at<>excluded.at",
            )?;
            for (key, m) in self.records {
                written += upsert.execute(params![m.metric, m.value, m.unit, m.at, key])?;
            }
            delivery::set(c, "apple_last", &db::now().to_string())?;
            delivery::set(c, "apple_count", &written.to_string())?;
        }
        Ok(json!({"updated":written,"skipped":self.skipped}))
    }
}
