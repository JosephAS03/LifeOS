# LIFE OS Discord Bot

## Setup

1. Copy `.env.example` to `.env`.
2. Fill in the Discord token, client ID, and LIFE OS API settings.
3. Run `npm install`.
4. Run `npm run register-commands`.
5. Run `npm start`.

The bot talks to the WordPress plugin over signed requests using the shared bot secret.
It now keeps local memory as the operational source for tasks, scheduled messages, reminders, and Voice Monkey/Alexa alert delivery. WordPress can push signed events to the bot at `POST /events` when `LIFE_OS_BOT_EVENT_PORT` is set and the plugin's Bot Event Webhook URL points at that endpoint.

The fallback heartbeat and memory sync run every 3 hours. Local dispatch checks memory every minute, sends Discord DM text plus Voice Monkey announcements for due alerts, and sends the 9:30 PM Eastern login reminder if the user has not logged into the site that day.

Useful optional settings:

- `DISCORD_USER_ID` - fallback DM target if the WordPress Discord link has not populated bot memory yet.
- `LIFE_OS_BOT_EVENT_PORT` - local HTTP port for signed WordPress push events.
- `LIFE_OS_MEMORY_PATH` - path for the bot memory JSON file.
