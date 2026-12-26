import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AUTH_TO_PROOF, PHOTO_ENTRY, PROOF_ROUTE, asksHowItWorks, photoRoute } from './photoEntry.ts';

test("Today's Snap it: the photo screen directly, How it works the first time", () => {
  assert.equal(photoRoute('today_hero', true), PROOF_ROUTE);
  assert.equal(asksHowItWorks('today_hero', true), true);
});

test("the Daily challenge screen's Play for [city]: the photo screen directly", () => {
  assert.equal(photoRoute('challenge_screen', true), PROOF_ROUTE);
  assert.equal(asksHowItWorks('challenge_screen', true), true);
});

test('Snap yours in This week: the photo screen directly', () => {
  assert.equal(photoRoute('week_button', true), PROOF_ROUTE);
  assert.equal(asksHowItWorks('week_button', true), true);
});

test("Snap yours on All challenges' today card: the photo screen directly", () => {
  assert.equal(photoRoute('archive_snap', true), PROOF_ROUTE);
});

test("the welcome screen's Post today's photo: the Daily challenge screen first", () => {
  assert.equal(photoRoute('welcome', true), '/daily/today?source=welcome');
  assert.equal(asksHowItWorks('welcome', true), false);
});

test('the next-step card: the Daily challenge screen first', () => {
  assert.equal(photoRoute('next_step', true), '/daily/today?source=next_step');
  assert.equal(asksHowItWorks('next_step', true), false);
});

test('a guest signs up first, then the photo screen; no How it works before sign-up', () => {
  assert.equal(photoRoute('today_hero', false), AUTH_TO_PROOF);
  assert.equal(asksHowItWorks('today_hero', false), false);
});

test('every route ends on our photo screen, never a bare system camera', () => {
  for (const e of Object.keys(PHOTO_ENTRY) as (keyof typeof PHOTO_ENTRY)[]) {
    const r = photoRoute(e, true);
    assert.ok(r === PROOF_ROUTE || r.startsWith('/daily/today?'), `${e}: ${r}`);
  }
});
