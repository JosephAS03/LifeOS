use crate::{db, tasks};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, Datelike, NaiveDate, NaiveDateTime, TimeZone, Utc};
use chrono_tz::Tz;
use rusqlite::{params, Connection};
use serde::Deserialize;
use serde_json::{json, Value};

#[derive(Deserialize)]
pub struct Event {
    pub id: Option<String>,
    pub title: String,
    #[serde(default)]
    pub location: String,
    pub start: String,
    pub finish: String,
    #[serde(default)]
    pub all_day: bool,
    pub etag: Option<String>,
}
impl Event {
    pub fn times(&self, tz: Tz) -> Result<[i64; 2]> {
        db::text(&self.title, 240)?;
        ensure!(self.location.chars().count() <= 300, "Location is too long");
        let parse = |s: &str| -> Result<i64> {
            let local = if self.all_day {
                s.parse::<NaiveDate>()
                    .context("Invalid date")?
                    .and_hms_opt(0, 0, 0)
                    .unwrap()
            } else {
                NaiveDateTime::parse_from_str(s, "%Y-%m-%dT%H:%M").context("Invalid event time")?
            };
            Ok(tz
                .from_local_datetime(&local)
                .earliest()
                .context("This time does not exist in your time zone")?
                .timestamp())
        };
        let start = parse(&self.start)?;
        let end = if self.all_day {
            let last = self
                .finish
                .parse::<NaiveDate>()
                .context("Invalid end date")?;
            db::date_bounds(last, last, tz)?[1]
        } else {
            parse(&self.finish)?
        };
        ensure!(
            start < end && start >= 0 && end <= 32503680000,
            "End must be after start (1970 to 2999)"
        );
        Ok([start, end])
    }
    pub fn save(self, c: &Connection, tz: Tz) -> Result<Value> {
        let [start, end] = self.times(tz)?;
        let id = if let Some(raw) = self.id {
            let id = raw.parse::<i64>().context("Invalid event")?;
            ensure!(
                c.execute(
                    "UPDATE events SET title=?,location=?,start=?,finish=?,all_day=? WHERE id=?",
                    params![
                        self.title.trim(),
                        self.location.trim(),
                        start,
                        end,
                        self.all_day,
                        id
                    ]
                )? == 1,
                "Event not found"
            );
            id
        } else {
            c.execute(
                "INSERT INTO events(title,location,start,finish,all_day) VALUES(?,?,?,?,?)",
                params![
                    self.title.trim(),
                    self.location.trim(),
                    start,
                    end,
                    self.all_day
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
        'location',location,'due',start,'finish',finish,'all_day',all_day)
        FROM events WHERE finish>?1 AND start<?2
        UNION ALL SELECT json_object('kind','task','id',id,'title',title,'category',category,
        'due',due,'completed',completed,'expires',expires) FROM checklist WHERE due>=?1 AND due<?2",
        bounds,
    )?;
    let items = values.as_array_mut().unwrap();
    tasks::project(c, from, to, tz, items, false)?;
    let mut q = c.prepare("SELECT message,due,frequency,every,sent FROM reminders WHERE due<?")?;
    let mut rows = q.query([to])?;
    while let Some(row) = rows.next()? {
        let title = row.get::<_, String>(0)?;
        let mut due = row.get::<_, i64>(1)?;
        let repeat = row.get::<_, Option<String>>(2)?;
        let every = row.get::<_, u32>(3)?;
        let sent = row.get::<_, i64>(4)? != 0 && repeat.is_none();
        ensure!(every > 0, "Invalid reminder interval");
        if repeat.as_deref() == Some("hourly") && due < from {
            let step = 3600 * i64::from(every);
            due += ((from - due - 1) / step + 1) * step;
        }
        while due < to {
            if due >= from {
                items.push(json!({"kind":"reminder","title":title,"due":due,"sent":sent}));
            }
            let Some(freq) = repeat.as_deref() else { break };
            due = tasks::advance(due, freq, every, tz)?;
        }
    }
    Ok(std::mem::take(items))
}

pub fn iso(ts: i64) -> String {
    DateTime::<Utc>::from_timestamp(ts, 0).unwrap().to_rfc3339()
}
