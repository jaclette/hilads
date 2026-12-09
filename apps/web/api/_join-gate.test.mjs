// node --test apps/web/api/_join-gate.test.mjs — /join's excluded-countries gate (2026-12-09): a visitor whose IP country
// is in the season's list gets "not available in your country" instead of the app buttons, with "I live elsewhere".
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { renderJoin } from './join.mjs'

const season = (excludedCountries) => ({ excludedCountries, points: {}, prize: { title: 'Trip' }, photos: [] })
const page = (s, country, locale = 'en') => renderJoin({ locale, s, ex: null, utm: {}, country, pixelId: null, qrSvg: '' })

test('a visitor from an excluded country sees the gate, in their language, with "I live elsewhere"', () => {
  const html = page(season(['BR', 'IT']), 'BR', 'fr')
  assert.match(html, /<body class="gated">/)
  assert.match(html, /id="gate-elsewhere"/)
  assert.match(html, /Brésil/)
})

test('everyone else, and a season without a list, sees the buttons as before', () => {
  for (const html of [page(season(['BR']), 'FR'), page(season([]), 'BR'), page(season(undefined), 'BR'), page(season(['BR']), '')]) {
    assert.doesNotMatch(html, /class="gated"/)
    assert.doesNotMatch(html, /id="gate"/)
  }
})
