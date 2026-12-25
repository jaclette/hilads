// Run: npm test (node --test, Node 24 strips the types).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { todayOrder } from './order.ts';

test('not posted today: the challenge is first, friends right under it, past days below', () => {
  const o = todayOrder(false);
  assert.equal(o[0], 'ticket');
  assert.equal(o[1], 'friends');
  for (const past of ['likes', 'away', 'results'] as const) assert.ok(o.indexOf(past) > o.indexOf('friends'), past);
  assert.equal(o[o.length - 1], 'nextStep');
});

test('posted today: the likes card comes first and the challenge after the cards', () => {
  const o = todayOrder(true);
  assert.equal(o[0], 'likes');
  assert.equal(o[o.length - 1], 'ticket');
});

test('both states hold the same blocks once each', () => {
  assert.deepEqual([...todayOrder(true)].sort(), [...todayOrder(false)].sort());
  assert.equal(new Set(todayOrder(false)).size, todayOrder(false).length);
});
