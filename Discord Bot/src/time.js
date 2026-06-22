const EASTERN_TIMEZONE = 'America/New_York';

function easternParts(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone: EASTERN_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false
  }).formatToParts(date);

  return Object.fromEntries(parts.map((part) => [part.type, part.value]));
}

function easternDateKey(date = new Date()) {
  const parts = easternParts(date);
  return `${parts.year}-${parts.month}-${parts.day}`;
}

function isAfterEastern(hour, minute, date = new Date()) {
  const parts = easternParts(date);
  const current = Number(parts.hour) * 60 + Number(parts.minute);
  return current >= hour * 60 + minute;
}

function parseUtcish(value) {
  if (!value) {
    return null;
  }

  const text = String(value);
  const date = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(text) ? text : `${text.replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? null : date;
}

module.exports = {
  EASTERN_TIMEZONE,
  easternDateKey,
  isAfterEastern,
  parseUtcish
};
