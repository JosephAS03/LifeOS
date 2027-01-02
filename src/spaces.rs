use crate::db::{rows, text};
use anyhow::{bail, ensure, Context, Result};
use rusqlite::{params, Connection};
use serde_json::{json, Value};

pub fn list(c: &Connection) -> Result<Value> {
    rows(
        c,
        "SELECT json_object('id',id,'kind',kind,'name',name,'parent',parent,
        'color',color,'archived',archived) FROM spaces ORDER BY name COLLATE NOCASE,id",
        [],
    )
}
pub fn posts(c: &Connection, all: bool) -> Result<Value> {
    rows(c,"SELECT json_object('id',p.id,'space_id',space_id,'title',title,'url',url,'kind',p.kind,'at',at)
        FROM space_posts p JOIN spaces s ON s.id=p.space_id
        WHERE ?1 OR (s.archived=0 AND p.kind='announcement')
        ORDER BY at DESC,p.id DESC LIMIT CASE WHEN ?1 THEN -1 ELSE 3 END",[all])
}
pub fn target(c: &Connection, id: Option<i64>) -> Result<Option<i64>> {
    let Some(id) = id.filter(|n| *n != 0) else {
        return Ok(None);
    };
    ensure!(
        c.query_row(
            "SELECT EXISTS(SELECT 1 FROM spaces WHERE id=? AND archived=0)",
            [id],
            |r| r.get::<_, bool>(0)
        )?,
        "Choose an active project or organization."
    );
    Ok(Some(id))
}

pub fn edit(c: &Connection, p: &Value) -> Result<Value> {
    let action = p["action"].as_str().context("Choose an action")?;
    let string = |k: &str| p[k].as_str().unwrap_or_default();
    let id = p["id"].as_i64();
    match action {
        "save" => {
            let kind = string("kind");
            ensure!(matches!(kind, "project" | "organization"), "Invalid type");
            let name = text(string("name"), 120)?;
            let color = string("color");
            ensure!(
                color.len() == 7
                    && color.starts_with('#')
                    && color[1..].bytes().all(|v| v.is_ascii_hexdigit()),
                "Use a six-digit hex color, e.g. #16825C"
            );
            let parent = p["parent"].as_i64().filter(|v| *v != 0);
            if let Some(parent) = parent {
                let valid = c.query_row(
                    "SELECT EXISTS(SELECT 1 FROM spaces WHERE id=?1 AND kind='organization' AND
                    (archived=0 OR id=(SELECT parent FROM spaces WHERE id=?2)))",
                    params![parent, id],
                    |r| r.get::<_, bool>(0),
                )?;
                ensure!(valid, "Choose an active parent organization.");
                if let Some(id) = id {
                    let cycle = c.query_row(
                        "WITH RECURSIVE ancestors(id,parent) AS (
                        SELECT id,parent FROM spaces WHERE id=? UNION
                        SELECT s.id,s.parent FROM spaces s JOIN ancestors a ON a.parent=s.id)
                        SELECT EXISTS(SELECT 1 FROM ancestors WHERE id=?)",
                        [parent, id],
                        |r| r.get::<_, bool>(0),
                    )?;
                    ensure!(
                        !cycle,
                        "An organization cannot own itself or one of its parents."
                    );
                }
            }
            let id = if let Some(id) = id {
                ensure!(c.execute("UPDATE spaces SET name=?,color=?,parent=? WHERE id=? AND kind=? AND archived=0",params![name,color,parent,id,kind])?==1,"Not found or archived");
                id
            } else {
                c.execute(
                    "INSERT INTO spaces(name,color,parent,kind) VALUES(?,?,?,?)",
                    params![name, color, parent, kind],
                )?;
                c.last_insert_rowid()
            };
            Ok(json!({"id":id}))
        }
        "archive" | "restore" => {
            ensure!(
                c.execute(
                    "UPDATE spaces SET archived=? WHERE id=?",
                    params![action == "archive", id]
                )? == 1,
                "Not found"
            );
            Ok(json!({"ok":true}))
        }
        "post" => {
            let space =
                target(c, p["space_id"].as_i64())?.context("Choose a project or organization")?;
            let kind = string("kind");
            let (title, url) = match kind {
                "announcement" => (text(string("title"), 2000)?, None),
                "document" | "link" => {
                    let url = reqwest::Url::parse(&text(string("url"), 2048)?)
                        .context("Enter an http or https link")?;
                    ensure!(
                        matches!(url.scheme(), "https" | "http")
                            && url.has_host()
                            && url.username().is_empty()
                            && url.password().is_none(),
                        "Use a web link without credentials."
                    );
                    (text(string("title"), 180)?, Some(url.to_string()))
                }
                _ => bail!("Invalid resource type"),
            };
            if let Some(id) = id {
                ensure!(
                    c.execute(
                        "UPDATE space_posts SET title=?,kind=?,url=? WHERE id=? AND space_id=?",
                        params![title, kind, url, id, space]
                    )? == 1,
                    "Post not found"
                );
            } else {
                c.execute(
                    "INSERT INTO space_posts(space_id,title,kind,url) VALUES(?,?,?,?)",
                    params![space, title, kind, url],
                )?;
            }
            Ok(json!({"ok":true}))
        }
        "remove" => {
            ensure!(c.execute("DELETE FROM space_posts WHERE id=? AND space_id IN (SELECT id FROM spaces WHERE archived=0)",[id])?==1,"Post not found or archived");
            Ok(json!({"ok":true}))
        }
        _ => bail!("Unknown action"),
    }
}
