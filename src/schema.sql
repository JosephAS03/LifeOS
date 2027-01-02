PRAGMA journal_mode=WAL;
PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS sessions(
    digest TEXT PRIMARY KEY, admin INTEGER NOT NULL, linked INTEGER NOT NULL, expires INTEGER NOT NULL
);
DELETE FROM sessions WHERE expires<=unixepoch();
CREATE TABLE IF NOT EXISTS spaces(
    id INTEGER PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('project','organization')),
    name TEXT NOT NULL, color TEXT NOT NULL, parent INTEGER REFERENCES spaces(id),
    archived INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS space_parent ON spaces(parent);
CREATE TABLE IF NOT EXISTS space_posts(
    id INTEGER PRIMARY KEY AUTOINCREMENT, space_id INTEGER NOT NULL REFERENCES spaces(id),
    kind TEXT NOT NULL, title TEXT NOT NULL, url TEXT, at INTEGER NOT NULL DEFAULT (unixepoch())
);
CREATE TABLE IF NOT EXISTS google_spaces(
    event TEXT PRIMARY KEY, space_id INTEGER NOT NULL REFERENCES spaces(id)
);
CREATE TABLE IF NOT EXISTS tasks(
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    category TEXT NOT NULL COLLATE NOCASE,
    due INTEGER,
    decay REAL NOT NULL DEFAULT 12,
    completed INTEGER NOT NULL DEFAULT 0,
    hidden INTEGER NOT NULL DEFAULT 0,
    occurrence TEXT UNIQUE,
    notified INTEGER NOT NULL DEFAULT 0
);
-- Replace the old checklist on upgrades as well as fresh installs.
BEGIN;
CREATE TABLE IF NOT EXISTS task_overrides(
    occurrence_key TEXT PRIMARY KEY, due INTEGER NOT NULL
);
DROP VIEW IF EXISTS checklist;
DROP VIEW IF EXISTS task_windows;
CREATE VIEW task_windows AS SELECT tasks.*,
    o.occurrence_key IS NOT NULL AS skipped,
    CASE WHEN decay>0 AND tasks.due IS NOT NULL THEN tasks.due+CAST(round(decay*3600) AS INTEGER) END AS expires
    FROM tasks LEFT JOIN task_overrides o
    ON o.occurrence_key=coalesce(tasks.occurrence,'task:'||tasks.id) AND o.due=tasks.due;
CREATE VIEW checklist AS SELECT * FROM task_windows WHERE hidden=0 AND skipped=0
    AND (expires IS NULL OR expires>unixepoch());
CREATE INDEX IF NOT EXISTS task_due ON tasks(due);
COMMIT;
CREATE TABLE IF NOT EXISTS rules(
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    category TEXT NOT NULL COLLATE NOCASE,
    due INTEGER NOT NULL,
    decay REAL NOT NULL,
    frequency TEXT NOT NULL,
    every INTEGER NOT NULL,
    lead REAL NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    ends INTEGER
);
CREATE TABLE IF NOT EXISTS log(
    id INTEGER PRIMARY KEY, domain TEXT NOT NULL, title TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
    at INTEGER NOT NULL DEFAULT (unixepoch())
);
CREATE INDEX IF NOT EXISTS log_time ON log(at);
CREATE TABLE IF NOT EXISTS events(
    id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, location TEXT NOT NULL,
    start INTEGER NOT NULL, finish INTEGER NOT NULL CHECK(finish>start), all_day INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS event_start ON events(start);
CREATE TABLE IF NOT EXISTS health(
    id INTEGER PRIMARY KEY, metric TEXT NOT NULL, value REAL NOT NULL,
    unit TEXT NOT NULL, at INTEGER NOT NULL, source_id TEXT UNIQUE
);
CREATE TABLE IF NOT EXISTS finance(
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, amount REAL NOT NULL, date TEXT NOT NULL,
    account TEXT NOT NULL, source_id TEXT UNIQUE
);
CREATE TABLE IF NOT EXISTS balances(
    connection TEXT NOT NULL, account TEXT NOT NULL, name TEXT NOT NULL, institution TEXT NOT NULL,
    currency TEXT NOT NULL, balance TEXT NOT NULL, available TEXT, at INTEGER,
    PRIMARY KEY(connection, account)
);
CREATE TABLE IF NOT EXISTS reminders(
    id INTEGER PRIMARY KEY AUTOINCREMENT, message TEXT NOT NULL, due INTEGER NOT NULL,
    sent INTEGER NOT NULL DEFAULT 0, frequency TEXT, every INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS settings(key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS nonces(nonce TEXT PRIMARY KEY, expires INTEGER NOT NULL);
