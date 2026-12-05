// node --test apps/web/src/lib/landingCity.test.mjs — the Today landing's city without the IP lookup.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { CITIES } from '../../api/_cities.mjs'
import { cityFromTimezone, cityFromLocale, regionOf, guessCity } from './landingCity.mjs'

test('a time zone names its city', () => {
  assert.equal(cityFromTimezone(CITIES, 'Asia/Ho_Chi_Minh')?.city, 'Ho Chi Minh City')
  assert.equal(cityFromTimezone(CITIES, 'America/Argentina/Buenos_Aires')?.city, 'Buenos Aires')
  assert.equal(cityFromTimezone(CITIES, 'Europe/Paris')?.city, 'Paris')
  assert.equal(cityFromTimezone(CITIES, 'Asia/Kolkata')?.country, 'IN')
  assert.equal(cityFromTimezone(CITIES, 'America/Sao_Paulo')?.country, 'BR')
})

test('old zone names browsers report still match (Chrome: Asia/Saigon, Asia/Calcutta)', () => {
  assert.equal(cityFromTimezone(CITIES, 'Asia/Saigon')?.city, 'Ho Chi Minh City')
  assert.equal(cityFromTimezone(CITIES, 'Asia/Calcutta')?.country, 'IN')
  assert.equal(cityFromTimezone(CITIES, 'America/Buenos_Aires')?.city, 'Buenos Aires')
})

test('UTC and unknown zones give nothing', () => {
  assert.equal(cityFromTimezone(CITIES, 'UTC'), null)
  assert.equal(cityFromTimezone(CITIES, 'Etc/UTC'), null)
  assert.equal(cityFromTimezone(CITIES, 'Mars/Olympus'), null)
  assert.equal(cityFromTimezone(CITIES, undefined), null)
})

test('the language region is the fallback country', () => {
  assert.equal(regionOf('es-AR'), 'AR')
  assert.equal(regionOf('pt-BR'), 'BR')
  assert.equal(regionOf('zh-Hant-TW'), 'TW')
  assert.equal(regionOf('en'), null)
  assert.equal(cityFromLocale(CITIES, 'es-MX', 'UTC')?.country, 'MX')
  assert.equal(cityFromLocale(CITIES, 'en', 'UTC'), null)
})

test('time zone first, then language, else the picker', () => {
  assert.deepEqual(guessCity(CITIES, { tz: 'Asia/Ho_Chi_Minh', langs: ['en-US'] }).method, 'timezone')
  const byLang = guessCity(CITIES, { tz: 'UTC', langs: ['en', 'pt-BR'] })
  assert.equal(byLang.method, 'locale')
  assert.equal(byLang.location.country, 'BR')
  assert.deepEqual(guessCity(CITIES, { tz: 'UTC', langs: ['en'] }), { location: null, method: null })
})
