const fs = require('fs');
const path = require('path');

class MemoryStore {
  constructor(filePath) {
    this.filePath = filePath;
    this.state = {
      timezone: 'America/New_York',
      user: {},
      tasks: [],
      voiceReminders: [],
      voiceMonkey: { config: {}, alerts: [] },
      loginReminder: {},
      lastSyncAt: null,
      lastHeartbeatAt: null
    };
    this.load();
  }

  load() {
    if (!fs.existsSync(this.filePath)) {
      return;
    }

    try {
      this.state = { ...this.state, ...JSON.parse(fs.readFileSync(this.filePath, 'utf8')) };
    } catch (error) {
      console.error('[memory] failed to read memory file:', error.message);
    }
  }

  save() {
    fs.mkdirSync(path.dirname(this.filePath), { recursive: true });
    fs.writeFileSync(this.filePath, JSON.stringify(this.state, null, 2));
  }

  mergeSync(data) {
    this.state.timezone = data.timezone || 'America/New_York';
    this.state.user = data.user || {};
    this.state.tasks = Array.isArray(data.tasks) ? data.tasks : [];
    this.state.voiceReminders = Array.isArray(data.voice_reminders) ? data.voice_reminders : [];
    this.state.voiceMonkey = data.voice_monkey || { config: {}, alerts: [] };
    this.state.lastSyncAt = new Date().toISOString();
    this.save();
  }

  applyEvent(event) {
    const type = event.event_type;
    const payload = event.payload || {};

    if (payload.task) {
      this.upsertById('tasks', payload.task);
    }

    if (type === 'task_deleted' && payload.task_id) {
      this.state.tasks = this.state.tasks.filter((task) => Number(task.id) !== Number(payload.task_id));
    }

    if (payload.voice_reminder) {
      this.upsertById('voiceReminders', payload.voice_reminder);
    }

    if (type === 'voice_reminder_cancelled' && payload.voice_reminder_id) {
      this.state.voiceReminders = this.state.voiceReminders.map((reminder) =>
        Number(reminder.id) === Number(payload.voice_reminder_id)
          ? { ...reminder, status: 'cancelled' }
          : reminder
      );
    }

    if (event.timezone) {
      this.state.timezone = event.timezone;
    }

    this.save();
  }

  upsertById(collection, item) {
    const id = Number(item.id);
    const existing = this.state[collection].findIndex((entry) => Number(entry.id) === id);
    if (existing >= 0) {
      this.state[collection][existing] = item;
      return;
    }

    this.state[collection].push(item);
  }

  markAlertDone(id) {
    const alerts = this.state.voiceMonkey?.alerts || [];
    this.state.voiceMonkey.alerts = alerts.filter((alert) => Number(alert.id) !== Number(id));
    this.save();
  }

  markVoiceReminderSent(id) {
    this.state.voiceReminders = this.state.voiceReminders.map((reminder) =>
      Number(reminder.id) === Number(id)
        ? { ...reminder, status: 'sent', sent_at: new Date().toISOString() }
        : reminder
    );
    this.save();
  }
}

module.exports = {
  MemoryStore
};
