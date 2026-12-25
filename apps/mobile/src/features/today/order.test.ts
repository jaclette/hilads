// Run: npm test (node --test, Node 24 strips the types).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { neverPosted, todayOrder } from './order.ts';

test('not posted today: challenge, friends, the day\'s photos, the trip card and What\'s Hilads, then the rest', () => {
  for (const over of [false, true]) {
    const o = todayOrder(false, over);
    assert.deepEqual(o.slice(0, 5), ['ticket', 'friends', 'countries', 'season', 'whats'], `campaign over: ${over}`);
    for (const rest of ['likes', 'away', 'results', 'winner', 'nextStep', 'push', 'teaser'] as const) {
      assert.ok(o.indexOf(rest) > o.indexOf('whats'), rest);
    }
  }
});

test('posted today: unchanged, the likes card first and the challenge after the cards', () => {
  const o = todayOrder(true);
  assert.deepEqual(o, ['likes', 'nextStep', 'friends', 'winner', 'away', 'results', 'ticket', 'push', 'whats', 'season', 'teaser', 'countries']);
  const over = todayOrder(true, true);
  assert.equal(over[over.length - 1], 'season');
  assert.ok(over.indexOf('season') > over.indexOf('countries'));
});

test('every state holds the same blocks once each', () => {
  const all = [todayOrder(false), todayOrder(false, true), todayOrder(true), todayOrder(true, true)];
  for (const o of all) {
    assert.deepEqual([...o].sort(), [...todayOrder(false)].sort());
    assert.equal(new Set(o).size, o.length);
  }
});

test('never posted: an account with no first photo, or not known yet; never a guest, never after a photo today', () => {
  assert.equal(neverPosted(true, false, false), true);
  assert.equal(neverPosted(true, false, null), true);
  assert.equal(neverPosted(true, false, true), false);
  assert.equal(neverPosted(true, true, false), false);
  assert.equal(neverPosted(false, false, false), false);
});
