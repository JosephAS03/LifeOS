# LifeOS

A Rust web console with two roles sharing one workspace. One process runs the dashboard, live task checklist, recurring jobs, reminders, health, mood, finance, timeline, GitHub release checks and Discord gateway. SQLite and the web assets are bundled. The old plugin, Node bot and implementation book are historical references only. Do not start the old bot alongside this one.

## Wispbyte

1. Use a Linux x86-64 application server. Extract the LifeOS release and upload the file named `lifeos` to the server root. Leave `data/` and `.env` untouched when upgrading.
2. Set the startup command to `chmod u+x ./lifeos && exec ./lifeos`. LifeOS uses `SERVER_PORT`, then `PORT`, and listens on all interfaces when either is set. If the environment lacks a port, use `chmod u+x ./lifeos && exec env SERVER_PORT=10976 ./lifeos` with your assigned port.
3. Configure any optional integrations in the Wispbyte Environment editor (see [.env.example](.env.example)). Start the server. Use its **HTTPS** domain, not its raw IP address. The unauthenticated `/healthz` endpoint returns only `ok`.
4. Sign in as `admin` with `password`. On a network deployment also enter the private **First sign-in code** from the current startup in the host console. Set a password of at least 12 characters. Until then the default credentials cannot access the dashboard. A restart before setup generates a new code. The password is stored as an Argon2id hash. Sessions expire after 12 hours or on restart.
5. Protect access to the server panel, logs, database and backups. Use a private backup of the whole `data/` directory with LifeOS stopped before any replacement. SQLite stores personal records unencrypted. Run one process per database.

## Development

Use stable Rust with a native C compiler (bundled SQLite). Run `cargo test --locked`, then `cargo run --locked -- --preview` for a loopback-only preview at http://127.0.0.1:8080. This uses `data/preview.sqlite`, ignores the .env file, and skips Discord, voice, health bridge and SimpleFIN integration. It still checks for public GitHub releases. For the real instance, run `cargo run --release --locked`. With no port or host configured, the default is loopback port 8080.

- `LIFE_OS_DB` defaults to `data/lifeos.sqlite`. The local and hosted databases are separate.
- `LIFE_OS_TIMEZONE` defaults to `America/New_York` for daily summaries and recurring schedules. The web date inputs and displayed task times use the browser's local zone. Discord accepts RFC 3339 timestamps with an explicit timezone.
- **Recurring tasks** accepts one title per line; clear all removes schedules only. The default visibility window is four hours before a recurring task is due until 12 hours after.

## Daily use

- As `admin`, open **System > User account > Generate setup code**. Sign out, sign in with `User` / `user`, then enter that code, name, username and a new password together. The code expires in 15 minutes. These initial credentials only open setup; use the new username and password thereafter. Admin can reset the user password, which signs out all user sessions. Both accounts share Today, Tasks, Override, Reminders, Health, Mood, Finance and Timeline. Only admin can manage task history and recurring task rules, reset passwords, test integrations and install releases.
- **Tasks > Checklist** shows visible tasks. Completed tasks expire on the same schedule as unfinished tasks. **Task manager** shows completion, visibility and expiry separately. Undated tasks and zero decay never expire. Changing a schedule's decay also updates live occurrences still using its old window.
- **Tasks > Summary** uses inclusive due dates in the LifeOS time zone. It counts dated task records, including expired tasks, but not undated tasks, future occurrences not yet generated or tasks removed through Override.
- **Override** removes today's incomplete tasks individually, by category or all at once. This includes recurring tasks due later today. They won't count against completion or trigger alerts, and tomorrow's schedule stays intact. Use **Override > Removed** to restore an item today.
- **Reminders > Schedule message** can repeat hourly, daily, weekly, monthly or yearly. Choose the interval (e.g., weekly with interval 2 for every other week). Cancel a series from its row. Discord's `/message-me` also accepts `frequency` and `every`.

## Discord and alerts

In **System > Notifications**, **Test Discord** sends a private DM to the configured owner. **Test Voice Monkey** requests a spoken announcement on the configured speaker. Each button contacts only its named service, without scheduling a reminder. An accepted announcement does not confirm that the speaker played it. Both tests are disabled in preview.

Set `DISCORD_TOKEN` and `DISCORD_USER_ID` (the owner's numeric Discord ID, not the application ID). Invite the application with the bot and applications.commands scopes, enable DMs from the bot, and restart LifeOS. `DISCORD_CLIENT_ID` is an optional consistency check. Set `DISCORD_GUILD_ID` for guild registration or omit for global registration. Check **System** for connection status. No webhook, WordPress account, OAuth redirect, or separate command registration script is required.

- Commands: `/today`, `/moment`, `/mood`, `/task-add`, `/task-done`, `/task-snooze`, `/health-summary`, `/finance-recent`, `/message-me`. Only the configured owner may read or write data. Replies are private.
- The scheduler checks every 15 seconds for due tasks, scheduled messages and a final reminder for unfinished tasks 15 minutes before expiry. Tasks with the same cutoff are grouped. During that final window only the final reminder is sent. Discord and Voice Monkey track successful delivery separately. Set `VOICE_MONKEY_TOKEN` and `VOICE_MONKEY_DEVICE` to also announce messages and task alerts. The 9:30 PM Eastern sign-in reminder uses Discord only.

## Updates

**System > Check now** and the five-minute background job both query the latest published [GitHub release](https://docs.github.com/en/rest/releases/releases#get-the-latest-release), starting immediately on boot. Set `LIFE_OS_REPO=owner/repository` to override `JosephAS03/LifeOS`. For private releases provide a server-only `GITHUB_TOKEN` with read access to repository contents. A 404 can mean no release or no access. A commit to main is not a release.

**System > Install update** is available starting in 1.0.3. The button enables for a newer stable release with a compatible package on Linux x86-64. The five-minute checks never install anything. Back up your data, confirm the version in the dialog, and sign in again after the restart. Versions through 1.0.2 need one manual upgrade. Use a stable, writable filename such as `lifeos-live` for the executable in your startup command.

Only the configured official repository `JosephAS03/LifeOS` is eligible. The installer trusts its release publishers. It verifies the ZIP against the GitHub API's SHA-256 digest (not an independent signature), extracts only the root executable, checks its reported version, saves the current executable as `lifeos.previous`, and atomically replaces the running file before restarting. If launch fails, the previous executable is restored. If the new process starts but then fails, stop the server and restore `lifeos.previous` under the startup filename. Keep a separate data backup for schema changes.

To publish an update, bump the version in Cargo.toml, refresh Cargo.lock, commit and push the code, then push a **matching tag**. For example, for version 1.0.5, run `git tag -a v1.0.5 -m "LifeOS 1.0.5"` and `git push origin v1.0.5`. Wait for **Actions > LifeOS for Wispbyte** to finish testing and publishing the Linux ZIP and checksums before choosing **Check now**. Never reuse a published version.

## Health and finance

- Set `HEALTH_BRIDGE_SECRET` to enable `POST /health/import`. Supply `X-LifeOS-Timestamp` (RFC 3339), `X-LifeOS-Nonce` (unique), and `X-LifeOS-Signature` (hex HMAC SHA-256 of `{timestamp}.{nonce}.POST./health/import.{rawBody}`). Send JSON with a source and records, e.g. `{"source":"phone","records":[{"source_id":"sample-1","type":"step_count","start_at":"2026-05-12T15:00:00Z","value":100}]}`. Use start_at and end_at for sleep_interval.
- For SimpleFIN Bridge, paste your setup token into `SIMPLEFIN_SETUP_TOKEN` on the server and restart. If you already entered a token in `SIMPLEFIN_ACCESS_URL`, leave it there. Both settings accept a setup token or an existing access URL; the setup setting takes priority. Use only one.
- LifeOS exchanges a new Bridge token once and stores the encrypted access credential in SQLite. Keep the same environment value for subsequent restarts, and back it up separately from the database. Revoking a connection or losing the saved credential requires a fresh token. To disconnect, revoke access at SimpleFIN Bridge and clear both settings before restarting.
- Finance syncs account balances and the last 90 days of posted transactions on startup, every 23 hours, or via **Finance > Sync**. Totals use reported balances grouped by currency. Check the balance timestamps, especially after a partial sync. Manual transaction totals and the transaction list use USD. See the [SimpleFIN protocol](https://www.simplefin.org/protocol.html) for details.

## Optional one-time migration

No data is read from a legacy site automatically. Keep your original database backup. Export UTF-8 comma-separated CSV with original column headers, one file per table without table prefixes: `task_groups.csv`, `tasks.csv`, `task_recurring_rules.csv`, `mood_entries.csv`, `health_records.csv`, `voice_reminders.csv`, and/or `finance_transactions.csv`. **Pre-filter finance transactions to only your accounts**; that table lacks a user ID. Do not export secrets or provider connections.

Stop the Rust process. Before creating any records, run `./lifeos import /path/to/exports 1` with the original numeric user ID and same database path, then start normally. The import runs as one transaction. It imports core records, not a full plugin clone: advanced recurrence exceptions require review, group alert settings and provider credentials are not copied, and historical timeline events are not rebuilt. Review paused schedules and outstanding reminders before enabling alerts.

## Assets

Lucide icons are included under [their license](web/LICENSE-lucide). The [lake photograph](https://images.unsplash.com/photo-1470770841072-f978cf4d019e) is bundled for offline rendering.
