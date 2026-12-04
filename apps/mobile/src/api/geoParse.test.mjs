// node --test apps/mobile/src/api/geoParse.test.mjs — the app's first-launch city from /api/geo (fix 2026-12-04)
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { parseGeo } from './geoParse.ts'

const base = { country: 'FR', timezone: 'Europe/Paris', via: 'proximity', source: 'ipinfo' }

test('a city within 50 km is used', () => {
  const r = parseGeo({ ...base, state: 'city_matched', city: 'Rennes', channelId: 41 })
  assert.equal(r.match, 'city_matched')
  assert.deepEqual(r.city, { channelId: '41', name: 'Rennes', country: 'FR', timezone: 'Europe/Paris', slug: 'rennes' })
})

test("the nearest city in the visitor's country is used too (it used to send them to the picker)", () => {
  const r = parseGeo({ ...base, state: 'country_matched', city: 'Bordeaux', channelId: 9 })
  assert.equal(r.match, 'country_matched')
  assert.equal(r.city.name, 'Bordeaux')
  assert.equal(r.city.channelId, '9')
})

test('unknown, or an answer without a city id, goes to the picker without a failure', () => {
  assert.deepEqual(parseGeo({ state: 'city_unknown', detectedCity: 'unknown', reason: 'datacenter' }), { city: null })
  assert.deepEqual(parseGeo({ state: 'country_matched', city: 'Bordeaux' }), { city: null })
  assert.deepEqual(parseGeo(null), { city: null })
})

test('a two-word city gets a dashed slug', () => {
  assert.equal(parseGeo({ state: 'city_matched', city: 'Ho Chi Minh City', channelId: 20 }).city.slug, 'ho-chi-minh-city')
})
