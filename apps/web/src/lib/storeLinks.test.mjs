// node --test apps/web/src/lib/storeLinks.test.mjs — store links carry the visitor's campaign (tracking item 4)
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { withAttribution, storeLink, PLAY_STORE_URL, APP_STORE_URL } from './storeLinks.mjs'

const ref = (href) => Object.fromEntries(new URLSearchParams(new URL(href).searchParams.get('referrer')))

test('a plain Play link gets the ad campaign in its referrer', () => {
  const r = ref(withAttribution(PLAY_STORE_URL, { utm_source: 'tiktok', utm_medium: 'paid', utm_campaign: 'launch_jan', ttclid: 'E.C.P.abc' }))
  assert.deepEqual(r, { utm_source: 'tiktok', utm_medium: 'paid', utm_campaign: 'launch_jan', ttclid: 'E.C.P.abc' })
})

test("an outside campaign wins over our own modal tags, the action and city stay", () => {
  const base = storeLink('android', { action: 'play', cityId: 'city_1566083', surface: 'today' })
  const r = ref(withAttribution(base, { utm_source: 'ig', utm_medium: 'social', utm_content: 'link_in_bio' }))
  assert.equal(r.utm_source, 'ig')
  assert.equal(r.utm_medium, 'social')
  assert.equal(r.utm_content, 'link_in_bio')
  assert.equal(r.utm_campaign, undefined)
  assert.equal(r.hilads_action, 'play')
  assert.equal(r.hilads_city, 'city_1566083')
})

test('a click id alone names the network', () => {
  assert.equal(ref(withAttribution(PLAY_STORE_URL, { fbclid: 'IwZXh0' })).utm_source, 'meta')
})

test('no campaign: the link only keeps an invite ref', () => {
  assert.equal(withAttribution(PLAY_STORE_URL, {}), PLAY_STORE_URL)
  assert.deepEqual(ref(withAttribution(PLAY_STORE_URL, { ref: 'AB12CD' })), { ref: 'AB12CD' })
})

test('App Store: ct from the campaign, pt only when configured, mt=8', () => {
  const u = new URL(withAttribution(APP_STORE_URL, { utm_source: 'tiktok', utm_medium: 'paid', utm_campaign: 'Launch Jan' }, '123456'))
  assert.equal(u.searchParams.get('ct'), 'tiktok_paid_launch-jan')
  assert.equal(u.searchParams.get('pt'), '123456')
  assert.equal(u.searchParams.get('mt'), '8')
  const n = new URL(withAttribution(APP_STORE_URL, {}, '123456'))
  assert.equal(n.searchParams.get('pt'), null, 'no ct, no pt')
})

test('other links and junk are returned unchanged', () => {
  assert.equal(withAttribution('https://hilads.live/get', { utm_source: 'x' }), 'https://hilads.live/get')
  assert.equal(withAttribution('not a url', { utm_source: 'x' }), 'not a url')
})

test('it can be inlined: no outside names', () => {
  const inlined = new Function('return ' + withAttribution.toString())()
  assert.equal(ref(inlined(PLAY_STORE_URL, { utm_source: 'yt' })).utm_source, 'yt')
})
