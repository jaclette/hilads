// node --test apps/mobile/src/features/invites/installReferrer.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { parseInstallReferrer } from './installReferrer.ts'

test('an ad install', () => {
  assert.deepEqual(parseInstallReferrer('utm_source=tiktok&utm_medium=paid&utm_campaign=launch_jan&ttclid=E.C.P'),
    { install_source: 'tiktok', utm_source: 'tiktok', utm_medium: 'paid', utm_campaign: 'launch_jan', ttclid: 'E.C.P' })
})
test('encoded once more', () => {
  assert.equal(parseInstallReferrer('utm_source%3Dig%26utm_medium%3Dsocial').utm_medium, 'social')
})
test('the store search', () => {
  assert.equal(parseInstallReferrer('utm_source=google-play&utm_medium=organic').install_source, 'google-play')
})
test('an invite from /today, and a click id alone', () => {
  const r = parseInstallReferrer('ref=AB12CD&utm_source=invite&utm_medium=share')
  assert.equal(r.ref, 'AB12CD'); assert.equal(r.install_source, 'invite')
  assert.equal(parseInstallReferrer('fbclid=IwZ').install_source, 'meta')
})
test('nothing', () => {
  assert.deepEqual(parseInstallReferrer(''), { install_source: 'none' })
  assert.deepEqual(parseInstallReferrer(null), { install_source: 'none' })
})
