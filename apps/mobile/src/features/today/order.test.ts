// Run: npm test (node --test, Node 24 strips the types).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { HERO_MIN, heroHeight, neverPosted, todayOrder } from './order.ts';

test('not posted today: While you were away, then the challenge, friends, the day\'s photos, the trip card and What\'s Hilads, then the rest', () => {
  for (const over of [false, true]) {
    const o = todayOrder(false, over);
    assert.deepEqual(o.slice(0, 6), ['away', 'ticket', 'friends', 'countries', 'season', 'whats'], `campaign over: ${over}`);
    for (const rest of ['likes', 'results', 'winner', 'nextStep', 'push', 'teaser'] as const) {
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

test('While you were away above the challenge; the likes card below it until I post, first once I have (2026-12-26)', () => {
  const o = todayOrder(false);
  assert.equal(o[0], 'away');
  assert.equal(o[1], 'ticket');
  assert.ok(o.indexOf('likes') > o.indexOf('ticket'));
  const p = todayOrder(true);
  assert.equal(p[0], 'likes');
  assert.ok(p.indexOf('away') < p.indexOf('ticket'));
});

test('the slim band leaves the challenge button on screen: the cover shrinks to what is left, never below its floor', () => {
  // No band, or no room known: the 4:5 cover.
  assert.equal(heroHeight(343, null), 343 * 5 / 4);
  // A small phone (viewport 487 pt) with a 52 pt band: the cover takes what is left after the band and the gap.
  assert.equal(heroHeight(343, 487 - 52 - 24), 411);
  // Plenty of room: the cover stays 4:5.
  assert.equal(heroHeight(343, 700), 343 * 5 / 4);
  // Never below the floor that keeps the headline and the button.
  assert.equal(heroHeight(343, 200), HERO_MIN);
});
