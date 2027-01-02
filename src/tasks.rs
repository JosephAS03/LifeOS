use crate::db::{log, rows, text};
use anyhow::{bail, ensure, Context, Result};
use chrono::{DateTime, Days, Duration, Months, NaiveDate, Utc};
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
    pub space_id: Option<i64>,
    pub due: Option<i64>,
    pub decay: Option<f64>,
    pub frequency: Option<String>,
    pub every: Option<u32>,
    pub lead: Option<f64>,
    pub clear_due: bool,
}

pub fn list(c: &Connection, managed: bool) -> Result<Value> {
    let table = if managed { "task_windows" } else { "checklist" };
    rows(
        c,
        &format!(
            "SELECT json_object('id',id,'title',title,'category',category,'due',due,
        'decay',decay,'expires',expires,'completed',completed,'space_id',space_id,
        'skipped',skipped,'visible',hidden=0 AND skipped=0 AND (expires IS NULL OR expires>unixepoch()))
        FROM {table} ORDER BY due IS NULL,due,id"
        ),
        [],
    )
}

pub fn summary(c: &Connection, from: NaiveDate, to: NaiveDate, tz: Tz) -> Result<Value> {
    ensure!(from <= to, "Start date must not be after end date");
    let bounds = crate::db::date_bounds(from, to, tz)?;
    let categories = rows(c,
        "SELECT json_object('category',category,'total',count(*),'completed',sum(completed))
         FROM task_windows WHERE skipped=0 AND due>=?1 AND due<?2 GROUP BY category ORDER BY category",
        bounds)?;
    let all = c.query_row(
        "SELECT json_object('total',count(*),'completed',coalesce(sum(completed),0))
         FROM task_windows WHERE skipped=0 AND due>=?1 AND due<?2",
        bounds,
        |r| r.get::<_, Value>(0),
    )?;
    Ok(json!({"from":from,"to":to,"all":all,"categories":categories}))
}

// Project later occurrences without generating them early or advancing the real schedule.
pub fn overrides(c: &Connection, day: NaiveDate, tz: Tz) -> Result<Value> {
    let [from, until] = crate::db::date_bounds(day, day, tz)?;
    let mut result = rows(
        c,
        "SELECT json_object('key',coalesce(occurrence,'task:'||id),
        'title',title,'category',category,'due',due,'skipped',skipped)
        FROM task_windows WHERE completed=0 AND due>=? AND due<? ORDER BY due,id",
        [from, until],
    )?;
    let items = result.as_array_mut().unwrap();
    project(c, from, until, tz, items, true)?;
    items.sort_by_key(|t| t["due"].as_i64());
    Ok(result)
}

pub fn project(
    c: &Connection,
    from: i64,
    until: i64,
    tz: Tz,
    items: &mut Vec<Value>,
    include_skipped: bool,
) -> Result<()> {
    let mut rules = c.prepare(
        "SELECT id,title,category,due,frequency,every,ends,decay,space_id FROM rules
        WHERE active=1 AND due<? AND (ends IS NULL OR ends>=?)",
    )?;
    let mut cursor = rules.query([until, from])?;
    let mut lookup = c.prepare(
        "SELECT EXISTS(SELECT 1 FROM tasks WHERE occurrence=?1),
        EXISTS(SELECT 1 FROM task_overrides WHERE occurrence_key=?1 AND due=?2)",
    )?;
    while let Some(r) = cursor.next()? {
        let id = r.get::<_, i64>(0)?;
        let title = r.get::<_, String>(1)?;
        let category = r.get::<_, String>(2)?;
        let mut due = r.get::<_, i64>(3)?;
        let frequency = r.get::<_, String>(4)?;
        let every = r.get::<_, u32>(5)?;
        let ends = r.get::<_, Option<i64>>(6)?;
        let decay = r.get::<_, f64>(7)?;
        let space_id = r.get::<_, Option<i64>>(8)?;
        ensure!((1..=365).contains(&every), "Invalid schedule interval");
        if frequency == "hourly" && due < from {
            let step = i64::from(every) * 3600;
            due += ((from - due - 1) / step + 1) * step;
        }
        while due < until && ends.is_none_or(|end| due <= end) {
            if due >= from {
                let key = format!("{id}:{due}");
                let (exists, skipped) = lookup.query_row(params![key, due], |r| {
                    Ok((r.get::<_, bool>(0)?, r.get::<_, i64>(1)?))
                })?;
                let expires = (decay > 0.).then(|| due + (decay * 3600.).round() as i64);
                if !exists
                    && (include_skipped
                        || (skipped == 0 && expires.is_none_or(|ts| ts > crate::db::now())))
                {
                    items.push(json!({"kind":"task","key":key,"title":title,"category":category,"due":due,"skipped":skipped,"expires":expires,"space_id":space_id}));
                }
            }
            due = advance(due, &frequency, every, tz)?;
        }
    }
    Ok(())
}

#[derive(Deserialize)]
pub struct Override {
    pub day: NaiveDate,
    pub keys: std::collections::HashSet<String>,
    pub skip: bool,
}

pub fn set_override(c: &Connection, tz: Tz, input: Override) -> Result<Value> {
    ensure!(
        input.day == crate::db::day(tz),
        "The day has changed. Refresh and try again."
    );
    ensure!(
        !input.keys.is_empty() && input.keys.len() <= 10000,
        "Select today's tasks"
    );
    let current = overrides(c, input.day, tz)?;
    let mut count = 0;
    for item in current.as_array().unwrap() {
        let key = item["key"].as_str().unwrap();
        if !input.keys.contains(key) {
            continue;
        }
        let due = item["due"].as_i64().unwrap();
        if input.skip {
            c.execute(
                "INSERT OR REPLACE INTO task_overrides(occurrence_key,due) VALUES(?,?)",
                params![key, due],
            )?;
        } else {
            c.execute(
                "DELETE FROM task_overrides WHERE occurrence_key=? AND due=?",
                params![key, due],
            )?;
        }
        count += 1;
    }
    ensure!(
        count == input.keys.len(),
        "Some tasks changed. Refresh and try again."
    );
    Ok(json!({"count":count}))
}

pub fn rules(c: &Connection) -> Result<Value> {
    rows(
        c,
        "SELECT json_object('id',id,'title',title,'category',category,'due',due,
        'decay',decay,'frequency',frequency,'every',every,'lead',lead,'active',active,'ends',ends,'space_id',space_id)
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
    let space = crate::spaces::target(c, e.space_id)?;
    if action == "create" {
        ensure!(!e.titles.is_empty(), "Add a title");
        let mut ids = vec![];
        let cat = e.category.as_deref().unwrap_or("General");
        for title in &e.titles {
            let title = text(title, 240)?;
            let decay = e.decay.unwrap_or(12.0);
            if recurring {
                c.execute("INSERT INTO rules(title,category,due,decay,frequency,every,lead,space_id) VALUES(?,?,?,?,?,?,?,?)",
                    params![title,cat,e.due.context("First due date required")?,decay,
                    e.frequency.as_deref().unwrap_or("daily"),e.every.unwrap_or(1),e.lead.unwrap_or(4.0),space])?;
            } else {
                c.execute(
                    "INSERT INTO tasks(title,category,due,decay,space_id) VALUES(?,?,?,?,?)",
                    params![title, cat, e.due, decay, space],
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
        let changed = match (recurring, action) {
            (false, "assign") => {
                ensure!(e.space_id.is_some(), "Choose an assignment");
                c.execute("UPDATE tasks SET space_id=? WHERE id=?", params![space, id])?
            }
            (_, "delete") => c.execute(&format!("DELETE FROM {table} WHERE id=?"), [id])?,
            (true, "pause" | "resume") => c.execute(
                "UPDATE rules SET active=? WHERE id=?",
                params![action == "resume", id],
            )?,
            (true, "edit") => {
                if e.space_id.is_some() {
                    c.execute(
                        "UPDATE tasks SET space_id=?1 WHERE occurrence GLOB ?2
                        AND space_id IS (SELECT space_id FROM rules WHERE id=?3)
                        AND id IN (SELECT id FROM checklist)",
                        params![space, format!("{id}:*"), id],
                    )?;
                }
                // Apply a changed window to live occurrences still using the previous default.
                // Do not revive history, change a manual override, or reset due notifications.
                if let Some(hours) = e.decay {
                    c.execute(
                        "UPDATE tasks SET decay=?1,notified=notified & 3
                         WHERE occurrence GLOB ?2 AND decay<>?1
                         AND decay=(SELECT decay FROM rules WHERE id=?3)
                         AND id IN (SELECT id FROM checklist)",
                        params![hours, format!("{id}:*"), id],
                    )?;
                }
                c.execute("UPDATE rules SET title=coalesce(?,title),category=coalesce(?,category),due=coalesce(?,due),decay=coalesce(?,decay),
                frequency=coalesce(?,frequency),every=coalesce(?,every),lead=coalesce(?,lead),
                space_id=nullif(coalesce(?,space_id),0) WHERE id=?",
                params![title,e.category,e.due,e.decay,e.frequency,e.every,e.lead,e.space_id,id])?
            }
            (false, "complete" | "reopen") => c.execute(
                "UPDATE tasks SET completed=? WHERE id=? AND completed<>?",
                params![action == "complete", id, action == "complete"],
            )?,
            (false, "edit") => c.execute(
                "UPDATE tasks SET title=coalesce(?,title),category=coalesce(?,category),
                due=CASE WHEN ? THEN NULL ELSE coalesce(?,due) END,decay=coalesce(?,decay),
                notified=CASE WHEN ?3 OR coalesce(?4,due) IS NOT due THEN 0
                    WHEN coalesce(?5,decay)<>decay THEN notified & 3 ELSE notified END,
                space_id=nullif(coalesce(?7,space_id),0) WHERE id=?6",
                params![
                    title,
                    e.category,
                    e.clear_due,
                    e.due,
                    e.decay,
                    id,
                    e.space_id
                ],
            )?,
            (false, "snooze") => c.execute(
                "UPDATE tasks SET due=?,hidden=0,notified=0 WHERE id=? AND completed=0",
                params![e.due.context("Missing snooze time")?, id],
            )?,
            _ => bail!("Invalid action"),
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

pub fn advance(due: i64, frequency: &str, n: u32, tz: Tz) -> Result<i64> {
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
            c.execute("INSERT INTO tasks(title,category,due,decay,occurrence,space_id)
                SELECT title,category,?,decay,?,space_id FROM rules WHERE id=? ON CONFLICT(occurrence) DO NOTHING",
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
