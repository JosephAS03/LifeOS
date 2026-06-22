const { parseUtcish, easternDateKey, isAfterEastern } = require('./time');

async function runBotSync(lifeOsClient, memory) {
  const data = await lifeOsClient.botSync();
  memory.mergeSync(data);
  return data;
}

async function dispatchDueAlerts(discordClient, lifeOsClient, voiceMonkeyClient, memory, config) {
  const alerts = memory.state.voiceMonkey?.alerts || [];
  const voiceConfig = memory.state.voiceMonkey?.config || {};
  const now = new Date();

  for (const alert of alerts) {
    const scheduledFor = parseUtcish(alert.scheduled_for || alert.created_at);
    if (scheduledFor && scheduledFor > now) {
      continue;
    }

    const text = formatAlertForDiscord(alert, memory.state.tasks);
    await trySendDiscordText(discordClient, memory, config, text);
    try {
      const response = await voiceMonkeyClient.announce(voiceConfig, alert);
      await lifeOsClient.markVoiceMonkeySent(alert.id, response.id || response.request_id || null);
      memory.markAlertDone(alert.id);
      console.log(`[alerts] sent Discord text and Alexa alert #${alert.id}`);
    } catch (error) {
      await lifeOsClient.markVoiceMonkeyFailed(alert.id, error.message);
      memory.markAlertDone(alert.id);
      console.error(`[alerts] Alexa alert #${alert.id} failed:`, error.message);
    }
  }

  await dispatchDueVoiceReminders(discordClient, lifeOsClient, voiceMonkeyClient, memory, config);
}

async function sendLoginReminderIfDue(discordClient, memory, config) {
  if (!isAfterEastern(21, 30)) {
    return;
  }

  const today = easternDateKey();
  if (memory.state.loginReminder?.date === today) {
    return;
  }

  const lastLogin = parseUtcish(memory.state.user?.last_login_at);
  if (lastLogin && easternDateKey(lastLogin) === today) {
    return;
  }

  await trySendDiscordText(
    discordClient,
    memory,
    config,
    'LIFE OS check-in: you have not logged into the site today by 9:30 PM Eastern.'
  );
  memory.state.loginReminder = { date: today, sent_at: new Date().toISOString() };
  memory.save();
}

async function sendDiscordText(discordClient, memory, config, message) {
  const userId = memory.state.user?.discord_user_id || config.discordUserId;
  if (!userId) {
    console.warn('[discordText] no linked Discord user id is available');
    return;
  }

  const user = await discordClient.users.fetch(userId);
  await user.send(message);
}

function formatAlertForDiscord(alert, tasks) {
  const lines = [
    `LIFE OS Alert: ${alert.title || alert.alert_type}`,
    alert.message || ''
  ].filter(Boolean);

  const metadata = alert.metadata || {};
  if (metadata.task_id) {
    const task = tasks.find((item) => Number(item.id) === Number(metadata.task_id));
    if (task) {
      lines.push('', 'Due task:', formatTask(task));
    }
  }

  if (Array.isArray(metadata.task_ids) && metadata.task_ids.length > 0) {
    const dueTasks = tasks.filter((task) => metadata.task_ids.map(Number).includes(Number(task.id)));
    if (dueTasks.length > 0) {
      lines.push('', 'Due tasks:', ...dueTasks.map(formatTask));
    }
  }

  return lines.join('\n');
}

async function dispatchDueVoiceReminders(discordClient, lifeOsClient, voiceMonkeyClient, memory, config) {
  const reminders = memory.state.voiceReminders || [];
  const voiceConfig = memory.state.voiceMonkey?.config || {};
  const now = new Date();

  for (const reminder of reminders) {
    if (reminder.status !== 'scheduled') {
      continue;
    }

    const scheduledAt = parseUtcish(reminder.scheduled_at) || parseUtcish(reminder.created_at);
    if (scheduledAt && scheduledAt > now) {
      continue;
    }

    const alert = {
      id: `voice-reminder-${reminder.id}`,
      title: reminder.title || 'LIFE OS Message',
      message: reminder.message,
      target: reminder.target || voiceConfig.default_target
    };

    await trySendDiscordText(discordClient, memory, config, `LIFE OS Message: ${alert.title}\n${alert.message}`);
    await voiceMonkeyClient.announce(voiceConfig, alert);
    await lifeOsClient.markVoiceReminderSent(reminder.id);
    memory.markVoiceReminderSent(reminder.id);
    console.log(`[messages] sent scheduled message #${reminder.id}`);
  }
}

async function trySendDiscordText(discordClient, memory, config, message) {
  try {
    await sendDiscordText(discordClient, memory, config, message);
  } catch (error) {
    console.error('[discordText] failed:', error.message);
  }
}

function formatTask(task) {
  const due = task.due_at ? `due ${task.due_at} UTC` : 'no due date';
  const priority = task.priority ? `, ${task.priority} priority` : '';
  const group = task.group_name ? `, group: ${task.group_name}` : '';
  return `#${task.id} ${task.title} (${task.status}, ${due}${priority}${group})`;
}

module.exports = {
  dispatchDueAlerts,
  runBotSync,
  sendLoginReminderIfDue
};
