const { Client, Events, GatewayIntentBits } = require('discord.js');
const config = require('./config');
const { LifeOsClient } = require('./wp-client');
const { handleInteraction } = require('./commands');
const { MemoryStore } = require('./memory-store');
const { VoiceMonkeyClient } = require('./voice-monkey-client');
const { startBotEventServer } = require('./bot-event-server');
const { dispatchDueAlerts, runBotSync, sendLoginReminderIfDue } = require('./dispatcher');

process.on('unhandledRejection', (error) => {
  console.error('[unhandledRejection]', error);
});

process.on('uncaughtException', (error) => {
  console.error('[uncaughtException]', error);
});

const client = new Client({
  intents: [GatewayIntentBits.Guilds, GatewayIntentBits.DirectMessages]
});

const lifeOsClient = new LifeOsClient(config);
const memory = new MemoryStore(config.memoryPath);
const voiceMonkeyClient = new VoiceMonkeyClient();

async function runHeartbeat() {
  try {
    const result = await lifeOsClient.heartbeat();
    memory.state.lastHeartbeatAt = new Date().toISOString();
    memory.save();
    console.log(`[heartbeat] processed at ${result.processed_at}, decayed tasks: ${result.decayed_tasks}`);
  } catch (error) {
    console.error('[heartbeat] failed:', error.message);
  }
}

async function runSync() {
  try {
    const result = await runBotSync(lifeOsClient, memory);
    console.log(`[sync] refreshed bot memory at ${result.synced_at}; tasks: ${memory.state.tasks.length}; alerts: ${memory.state.voiceMonkey?.alerts?.length || 0}`);
  } catch (error) {
    console.error('[sync] failed:', error.message);
  }
}

async function runLocalDispatch() {
  try {
    await dispatchDueAlerts(client, lifeOsClient, voiceMonkeyClient, memory, config);
    await sendLoginReminderIfDue(client, memory, config);
  } catch (error) {
    console.error('[dispatch] failed:', error.message);
  }
}

client.once(Events.ClientReady, async (readyClient) => {
  console.log(`LIFE OS bot ready as ${readyClient.user.tag}`);
  if (config.loadedEnvPath) {
    console.log(`[config] loaded env from ${config.loadedEnvPath}`);
  } else {
    console.log('[config] no local .env file found, relying on host-provided environment variables');
  }
  startBotEventServer(config, memory);
  await runHeartbeat();
  await runSync();
  await runLocalDispatch();
  setInterval(runHeartbeat, 3 * 60 * 60 * 1000);
  setInterval(runSync, 3 * 60 * 60 * 1000);
  setInterval(runLocalDispatch, 60 * 1000);
});

client.on(Events.Error, (error) => {
  console.error('[discordClientError]', error);
});

client.on(Events.InteractionCreate, async (interaction) => {
  if (!interaction.isChatInputCommand()) {
    return;
  }

  try {
    await handleInteraction(interaction, lifeOsClient, memory);
  } catch (error) {
    const message = `LIFE OS request failed: ${error.message}`;
    if (interaction.deferred || interaction.replied) {
      await interaction.followUp({ content: message, ephemeral: true });
      return;
    }

    await interaction.reply({ content: message, ephemeral: true });
  }
});

client.login(config.discordToken).catch((error) => {
  console.error('[login] failed to start the Discord bot:', error);
  process.exitCode = 1;
});
