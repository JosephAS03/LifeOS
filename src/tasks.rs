use crate::db::{log, rows, text};
use anyhow::{bail, ensure, Context, Result};
use chrono::{DateTime, Days, Duration, Months, Utc};
use chrono_tz::Tz;
use rusqlite::{params, Connection, OptionalExtension};
use serde::Deserialize;
use serde_json::{json, Value};

#[derive(Deserialize, Default)]
#[serde(default)]
pub struct Edit {
    pub ids: Vec<i64>,
    pub titles: Vec<String>,
    pub category: Option<String>,
    pub due: Option<i64>,
    pub decay: Option<f64>,
    pub frequency: Option<String>,
    pub every: Option<u32>,
    pub lead: Option<f64>,
    pub clear_due: bool,
}

pub fn list(c: &Connection, managed: bool) -> Result<Value> {
    let table = if managed { "tasks" } else { "checklist" };
    rows(
        c,
        &format!(
            "SELECT json_object('id',id,'title',title,'category',category,'due',due,
        'decay',decay,'completed',completed,'visible',id IN (SELECT id FROM checklist))
        FROM {table} ORDER BY due IS NULL,due,id"
        ),
        [],
    )
}

pub fn rules(c: &Connection) -> Result<Value> {
    rows(
        c,
        "SELECT json_object('id',id,'title',title,'category',category,'due',due,
        'decay',decay,'frequency',frequency,'every',every,'lead',lead,'active',active,'ends',ends)
        FROM rules ORDER BY due,id",
        [],
    )
}

pub fn edit(c: &Connection, recurring: bool, action: &str, mut e: Edit) -> Result<Value> {
    let table = if recurring { "rules" } else { "tasks" };
    ensure!(
        e.ids.len() <= 10000 && e.titles.len() <= 500,
        "Batch is too large"
    );
    if let Some(category) = &e.category {
        e.category = Some(text(category, 80)?);
    }
    ensure!(
        (0.0..=87600.0).contains(&e.decay.unwrap_or(12.0))
            && (0.0..=8760.0).contains(&e.lead.unwrap_or(4.0)),
        "Invalid hours"
    );
    ensure!(
        (1..=365).contains(&e.every.unwrap_or(1)),
        "Interval must be 1 to 365"
    );
    if let Some(due) = e.due {
        ensure!((0..=32503680000).contains(&due), "Invalid due date");
    }
    if let Some(f) = &e.frequency {
        ensure!(
            matches!(
                f.as_str(),
                "hourly" | "daily" | "weekly" | "monthly" | "yearly"
            ),
            "Invalid frequency"
        );
    }
    if action == "create" {
        ensure!(!e.titles.is_empty(), "Add a title");
        let mut ids = vec![];
        let cat = e.category.as_deref().unwrap_or("General");
        for title in &e.titles {
            let title = text(title, 240)?;
            let decay = e.decay.unwrap_or(12.0);
            if recurring {
                c.execute("INSERT INTO rules(title,category,due,decay,frequency,every,lead) VALUES(?,?,?,?,?,?,?)",
                    params![title,cat,e.due.context("First due date required")?,decay,
                    e.frequency.as_deref().unwrap_or("daily"),e.every.unwrap_or(1),e.lead.unwrap_or(4.0)])?;
            } else {
                c.execute(
                    "INSERT INTO tasks(title,category,due,decay) VALUES(?,?,?,?)",
                    params![title, cat, e.due, decay],
                )?;
            }
            ids.push(c.last_insert_rowid());
            log(
                c,
                if recurring { "Recurring" } else { "Tasks" },
                &title,
                "Created",
                None,
            )?;
        }
        return Ok(json!({"ids":ids}));
    }
    if action == "clear" && recurring {
        let n = c.execute("DELETE FROM rules", [])?;
        log(c, "Recurring", "Cleared schedules", &n.to_string(), None)?;
        return Ok(json!({"count":n}));
    }
    ensure!(!e.ids.is_empty(), "Select at least one row");
    let title = match e.titles.as_slice() {
        [] => None,
        [s] if e.ids.len() == 1 => Some(text(s, 240)?),
        _ => bail!("Rename one item at a time"),
    };
    for id in e.ids {
        let name: String = c
            .query_row(
                &format!("SELECT title FROM {table} WHERE id=?"),
                [id],
                |r| r.get(0),
            )
            .optional()?
            .context("Item not found")?;
        let changed=match (recurring,action) {
            (_,"delete")=>c.execute(&format!("DELETE FROM {table} WHERE id=?"),[id])?,
            (true,"pause"|"resume")=>c.execute("UPDATE rules SET active=? WHERE id=?",params![action=="resume",id])?,
            (true,"edit")=>c.execute("UPDATE rules SET title=coalesce(?,title),category=coalesce(?,category),due=coalesce(?,due),decay=coalesce(?,decay),
                frequency=coalesce(?,frequency),every=coalesce(?,every),lead=coalesce(?,lead) WHERE id=?",
                params![title,e.category,e.due,e.decay,e.frequency,e.every,e.lead,id])?,
            (false,"complete"|"reopen")=>c.execute("UPDATE tasks SET completed=? WHERE id=? AND completed<>?",
                params![action=="complete",id,action=="complete"])?,
            (false,"edit")=>c.execute("UPDATE tasks SET title=coalesce(?,title),category=coalesce(?,category),
                due=CASE WHEN ? THEN NULL ELSE coalesce(?,due) END,decay=coalesce(?,decay),
                notified=CASE WHEN ? IS NOT NULL THEN 0 ELSE notified END WHERE id=?",
                params![title,e.category,e.clear_due,e.due,e.decay,e.due,id])?,
            (false,"snooze")=>c.execute("UPDATE tasks SET due=?,hidden=0,notified=0 WHERE id=? AND completed=0",
                params![e.due.context("Missing snooze time")?,id])?,
            _=>bail!("Invalid action"),
        };
        if changed > 0 {
            log(
                c,
                if recurring { "Recurring" } else { "Tasks" },
                &name,
                action,
                None,
            )?;
        } else if action == "snooze" {
            bail!("Task is already completed");
        }
    }
    Ok(json!({"ok":true}))
}

fn advance(due: i64, frequency: &str, n: u32, tz: Tz) -> Result<i64> {
    let t = DateTime::<Utc>::from_timestamp(due, 0)
        .context("Invalid timestamp")?
        .with_timezone(&tz);
    let days = match frequency {
        "daily" => n,
        "weekly" => 7 * n,
        _ => 0,
    };
    let local = t.naive_local();
    let next = match frequency {
        "hourly" => return Ok(due + 3600 * n as i64),
        "daily" | "weekly" => local.checked_add_days(Days::new(days as u64)),
        "monthly" | "yearly" => {
            local.checked_add_months(Months::new(if frequency == "yearly" { 12 * n } else { n }))
        }
        _ => None,
    }
    .context("Invalid schedule")?;
    // Prefer the earlier time on fall-back and move through the spring DST gap.
    Ok(next
        .and_local_timezone(tz)
        .earliest()
        .or_else(|| {
            (next + Duration::hours(1))
                .and_local_timezone(tz)
                .earliest()
        })
        .context("Invalid local date")?
        .timestamp())
}

// Called within a transaction: insertion and cursor advancement commit together.
pub fn generate(c: &Connection, now: i64, tz: Tz) -> Result<()> {
    let mut stmt = c.prepare(
        "SELECT id,due,frequency,every,lead,ends FROM rules WHERE active=1 AND due<=?+lead*3600",
    )?;
    let pending = stmt
        .query_map([now], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                r.get::<_, i64>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, u32>(3)?,
                r.get::<_, f64>(4)?,
                r.get::<_, Option<i64>>(5)?,
            ))
        })?
        .collect::<rusqlite::Result<Vec<_>>>()?;
    for (id, mut due, f, n, lead, ends) in pending {
        for _ in 0..100 {
            if due > now + (lead * 3600.) as i64 || ends.is_some_and(|e| due > e) {
                break;
            }
            c.execute("INSERT INTO tasks(title,category,due,decay,occurrence)
                SELECT title,category,?,decay,? FROM rules WHERE id=? ON CONFLICT(occurrence) DO NOTHING",
                params![due,format!("{id}:{due}"),id])?;
            due = advance(due, &f, n, tz)?;
        }
        c.execute(
            "UPDATE rules SET due=?,active=? WHERE id=?",
            params![due, ends.is_none_or(|e| due <= e), id],
        )?;
    }
    Ok(())
}
