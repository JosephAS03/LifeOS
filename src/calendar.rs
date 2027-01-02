use crate::{db, tasks};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, Datelike, NaiveDate, NaiveDateTime, TimeZone, Utc};
use chrono_tz::Tz;
use rusqlite::{params, Connection};
use serde::Deserialize;
use serde_json::{json, Value};

#[derive(Deserialize)]
pub struct Event {
    pub space_id: Option<i64>,
    pub id: Option<String>,
    pub title: String,
    #[serde(default)]
    pub location: String,
    pub start: String,
    pub finish: String,
    pub start_at: Option<i64>,
    pub finish_at: Option<i64>,
    #[serde(default)]
    pub all_day: bool,
    pub etag: Option<String>,
}
impl Event {
    pub fn times(&self, tz: Tz) -> Result<[i64; 2]> {
        db::text(&self.title, 240)?;
        ensure!(self.location.chars().count() <= 300, "Location is too long");
        let parse = |s: &str, hint: Option<i64>| -> Result<i64> {
            let local = if self.all_day {
                s.parse::<NaiveDate>()
                    .context("Invalid date")?
                    .and_hms_opt(0, 0, 0)
                    .unwrap()
            } else {
                NaiveDateTime::parse_from_str(s, "%Y-%m-%dT%H:%M").context("Invalid event time")?
            };
            let time = tz.from_local_datetime(&local);
            // A local time can mean two different instants during fall-back.
            // Accept a hint only if it identifies the later valid instant.
            if let chrono::LocalResult::Ambiguous(_, later) = time {
                if !self.all_day && hint == Some(later.timestamp()) {
                    return Ok(later.timestamp());
                }
            }
            Ok(time
                .earliest()
                .context("This time does not exist in your time zone")?
                .timestamp())
        };
        let start = parse(&self.start, self.start_at)?;
        let end = if self.all_day {
            let last = self
                .finish
                .parse::<NaiveDate>()
                .context("Invalid end date")?;
            db::date_bounds(last, last, tz)?[1]
        } else {
            parse(&self.finish, self.finish_at)?
        };
        ensure!(
            start < end && start >= 0 && end <= 32503680000,
            "End must be after start (1970 to 2999)"
        );
        Ok([start, end])
    }
    pub fn save(self, c: &Connection, tz: Tz) -> Result<Value> {
        let [start, end] = self.times(tz)?;
        let space = crate::spaces::target(c, self.space_id)?;
        let id = if let Some(raw) = self.id {
            let id = raw.parse::<i64>().context("Invalid event")?;
            ensure!(
                c.execute(
                    "UPDATE events SET title=?,location=?,start=?,finish=?,all_day=?,space_id=CASE WHEN ? IS NULL THEN space_id ELSE ? END WHERE id=?",
                    params![
                        self.title.trim(),
                        self.location.trim(),
                        start,
                        end,
                        self.all_day,
                        self.space_id,space,
                        id
                    ]
                )? == 1,
                "Event not found"
            );
            id
        } else {
            c.execute(
                "INSERT INTO events(title,location,start,finish,all_day,space_id) VALUES(?,?,?,?,?,?)",
                params![
                    self.title.trim(),
                    self.location.trim(),
                    start,
                    end,
                    self.all_day,space
                ],
            )?;
            c.last_insert_rowid()
        };
        Ok(json!({"id":id}))
    }
}
pub fn bounds(date: NaiveDate, tz: Tz) -> Result<[i64; 2]> {
    ensure!(
        (1970..=2999).contains(&date.year()),
        "Calendar date out of range"
    );
    let first = date.with_day(1).unwrap();
    let next = first.checked_add_months(chrono::Months::new(1)).unwrap();
    db::date_bounds(first, next.pred_opt().unwrap(), tz)
}
pub fn month(c: &Connection, bounds: [i64; 2], tz: Tz) -> Result<Vec<Value>> {
    let [from, to] = bounds;
    let mut values = db::rows(
        c,
        "SELECT json_object('kind','event','id',cast(id as text),'title',title,
        'location',location,'due',start,'finish',finish,'all_day',all_day,'space_id',space_id)
        FROM events WHERE finish>?1 AND start<?2
        UNION ALL SELECT json_object('kind','task','id',id,'title',title,'category',category,
        'due',due,'completed',completed,'expires',expires,'space_id',space_id) FROM checklist WHERE due>=?1 AND due<?2
        UNION ALL SELECT json_object('kind','reminder','title',message,'due',due,'sent',1,'space_id',space_id)
        FROM reminder_history WHERE due>=?1 AND due<?2",
        bounds,
    )?;
    let items = values.as_array_mut().unwrap();
    tasks::project(c, from, to, tz, items, false)?;
    let mut q =
        c.prepare("SELECT message,due,frequency,every,sent,space_id FROM reminders WHERE due<?")?;
    let mut rows = q.query([to])?;
    while let Some(row) = rows.next()? {
        let title = row.get::<_, String>(0)?;
        let mut due = row.get::<_, i64>(1)?;
        let repeat = row.get::<_, Option<String>>(2)?;
        let every = row.get::<_, u32>(3)?;
        let sent = row.get::<_, i64>(4)? != 0 && repeat.is_none();
        let space = row.get::<_, Option<i64>>(5)?;
        ensure!(every > 0, "Invalid reminder interval");
        if repeat.as_deref() == Some("hourly") && due < from {
            let step = 3600 * i64::from(every);
            due += ((from - due - 1) / step + 1) * step;
        }
        while due < to {
            if due >= from {
                items.push(
                    json!({"kind":"reminder","title":title,"due":due,"sent":sent,"space_id":space}),
                );
            }
            let Some(freq) = repeat.as_deref() else { break };
            due = tasks::advance(due, freq, every, tz)?;
        }
    }
    Ok(std::mem::take(items))
}

pub fn range(input: &Value, tz: Tz) -> Result<[i64; 2]> {
    let date = |key: &str| -> Result<NaiveDate> {
        let d = input[key]
            .as_str()
            .unwrap_or_default()
            .parse::<NaiveDate>()
            .context("Invalid date")?;
        ensure!(
            (1970..=2999).contains(&d.year()),
            "Calendar date out of range"
        );
        Ok(d)
    };
    if input.get("from").is_none() {
        return bounds(date("date")?, tz);
    }
    let (from, to) = (date("from")?, date("to")?);
    ensure!(
        from <= to && (to - from).num_days() < 3660,
        "Choose a date range of up to ten years."
    );
    db::date_bounds(from, to, tz)
}

// Only counts leave the server for expired tasks; skipped occurrences never contribute.
pub fn task_counts(c: &Connection, bounds: [i64; 2]) -> Result<Value> {
    db::rows(
        c,
        "SELECT json_object('space_id',space_id,'tasks',count(*),'done',sum(completed))
        FROM task_windows WHERE skipped=0 AND due>=?1 AND due<?2 GROUP BY space_id",
        bounds,
    )
}

pub fn summarize(items: &[Value], counts: &Value, [from, to]: [i64; 2]) -> Vec<Value> {
    use std::collections::BTreeMap;
    #[derive(Default, serde::Serialize)]
    struct Totals {
        events: u64,
        seconds: i64,
        all_day: u64,
        tasks: u64,
        done: u64,
        planned: u64,
        reminders: u64,
    }
    let mut groups = BTreeMap::<Option<i64>, Totals>::new();
    for row in counts.as_array().into_iter().flatten() {
        let t = groups.entry(row["space_id"].as_i64()).or_default();
        t.tasks = row["tasks"].as_u64().unwrap_or(0);
        t.done = row["done"].as_u64().unwrap_or(0);
    }
    for item in items {
        let t = groups.entry(item["space_id"].as_i64()).or_default();
        match item["kind"].as_str() {
            Some("event" | "google") => {
                t.events += 1;
                if item["all_day"] == true || item["all_day"] == 1 {
                    t.all_day += 1
                } else if let (Some(start), Some(end)) =
                    (item["due"].as_i64(), item["finish"].as_i64())
                {
                    t.seconds += (end.min(to) - start.max(from)).max(0);
                }
            }
            Some("task") if item["id"].is_null() => t.planned += 1,
            Some("reminder") => t.reminders += 1,
            _ => {}
        }
    }
    groups
        .into_iter()
        .map(|(id, t)| {
            let mut v = json!(t);
            v["space_id"] = json!(id);
            v
        })
        .collect()
}

pub fn iso(ts: i64) -> String {
    DateTime::<Utc>::from_timestamp(ts, 0).unwrap().to_rfc3339()
}
