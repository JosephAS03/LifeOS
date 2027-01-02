const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

const calendar = vm.createContext({
  document: { addEventListener() {} },
  data: { zone: 'America/New_York' }
});
vm.runInContext(readFileSync(require.resolve('../web/calendar.js'), 'utf8'), calendar);

test('Julian labels retain leading zeros and count leap days', () => {
  assert.equal(calendar.julian('2003-01-01'), '03001');
  assert.equal(calendar.julian('2024-12-31'), '24366');
  assert.equal(calendar.julian('2027-01-01'), '27001');
});

test('hour labels skip the spring gap and distinguish repeated hours', () => {
  const hours = (from, to) => calendar.hourSlots([Date.parse(from)/1000, Date.parse(to)/1000]);
  const spring = hours('2027-03-14T05:00Z','2027-03-15T04:00Z');
  assert.equal(spring.length, 23);
  assert.equal(spring[2].label, '3 AM');
  const fall = hours('2027-11-07T04:00Z','2027-11-08T05:00Z');
  assert.equal(fall.length, 25);
  assert.match(fall[1].label, /^1 AM /);
  assert.match(fall[2].label, /^1 AM /);
  assert.notEqual(fall[1].label, fall[2].label);
  assert.equal(calendar.eventTime(fall[2].ts), '2027-11-07T01:00');
});

test('overlaps share columns, but adjacent items regain full width', () => {
  const [a,b,c,d] = calendar.timedLayout([
    {due:3600, finish:7200}, {due:4500, finish:8100},
    {due:7200, finish:9000}, {due:9000, finish:12600}
  ], [0,86400]);
  assert.equal(a.group.columns, 2);
  assert.notEqual(a.lane, b.lane);
  assert.equal(c.lane, a.lane);
  assert.equal(d.group.columns, 1);
  const points = calendar.timedLayout([{due:0},{due:0},{due:24*60}], [0,86400]);
  assert.equal(points[0].group.columns, 2);
  assert.equal(points[2].group.columns, 1);
});

test('overnight blocks clip to the day while all-day items stay off the grid', () => {
  const blocks = calendar.timedLayout([
    {due:-3600, finish:0}, {due:-3600, finish:3600},
    {due:0, finish:86400, all_day:true}, {due:23*3600, finish:25*3600},
    {due:86400}
  ], [0,86400]);
  assert.equal(blocks.length, 2);
  assert.equal(blocks[0].top, 0);
  assert.equal(blocks[1].bottom, blocks[0].bottom * 24);
});
