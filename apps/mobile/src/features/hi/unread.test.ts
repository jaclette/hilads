import { test } from 'node:test';
import assert from 'node:assert/strict';
import { liveBadgeTab, markerIndex, scrollTarget } from './unread.ts';

// Newest first, as the chat holds them.
const feed = [
  { id: 'r2', threadOf: 'a1', worldThread: 'a1' },   // a reply under the answer (drawn inside a1)
  { id: 'm3' },
  { id: 'a1', worldThread: 'a1' },
  { id: 'm1' },
];

test('a badge lands on the first unread message: the marker sits right below it, the chat scrolls to it', () => {
  assert.equal(markerIndex(feed, 'm3'), 2);
  assert.equal(scrollTarget(feed, 'm3'), 'm3');
});

test('a new reply under a shared answer: the marker and the scroll go to the answer that draws it', () => {
  assert.equal(markerIndex(feed, 'r2'), 3);
  assert.equal(scrollTarget(feed, 'r2'), 'a1');
});

test('not loaded: no marker, no scroll', () => {
  assert.equal(markerIndex(feed, 'zz'), -1);
  assert.equal(scrollTarget(feed, null), null);
});

test('a shared message counts once, on the tab where it was written', () => {
  const inWorld = { id: 'r', worldThread: 'a', writtenIn: 'world' };
  assert.equal(liveBadgeTab('world', inWorld), 'world');
  assert.equal(liveBadgeTab('city', inWorld), null);
  const inCity = { id: 'a', worldThread: 'a', writtenIn: 'city' };
  assert.equal(liveBadgeTab('city', inCity), 'city');
  assert.equal(liveBadgeTab('world', inCity), null);
  assert.equal(liveBadgeTab('world', { id: 'w' }), 'world');
});
