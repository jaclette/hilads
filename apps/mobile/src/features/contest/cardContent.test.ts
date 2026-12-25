import { test } from 'node:test';
import assert from 'node:assert/strict';
import { hasCardContent } from './cardContent.ts';

test('a card with its text draws', () => {
  assert.equal(hasCardContent({ title: 'Win 7 days in a mystery destination', action: 'Guess' }), true);
  assert.equal(hasCardContent({ title: null, action: 'Guess' }), true);
});

test('a card without its text is not drawn (no empty block)', () => {
  assert.equal(hasCardContent({ title: '', action: null }), false);
  assert.equal(hasCardContent({ title: '   ', action: '' }), false);
  assert.equal(hasCardContent({}), false);
});
