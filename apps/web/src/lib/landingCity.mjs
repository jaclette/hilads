// The Today landing's city when the IP lookup (/api/geo) fails or is too slow (2026-12-05: the owner's
// own visit from the Reddit app timed out at 1.5 s and got the city picker). Two guesses from the
// browser itself, no network and no permission prompt:
//   1. its time zone: Asia/Ho_Chi_Minh → Ho Chi Minh City (Saigon), America/Argentina/Buenos_Aires → Buenos Aires
//   2. its language's country: es-AR → a city in Argentina (the one in the visitor's time zone first)
// Cities come from the bundled snapshot (api/_cities.mjs: {id: channelId, c, co, tz}). Pure.

const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()

const asLocation = (c) => (c ? { channelId: c.id, city: c.c, country: c.co, timezone: c.tz } : null)

// One name per zone: browsers report old names (Chrome: Asia/Saigon, Asia/Calcutta; the list has
// Asia/Ho_Chi_Minh, Asia/Kolkata). ICU's canonical id makes both sides comparable; the table covers an
// engine whose Intl doesn't canonicalize.
const ALIASES = {
  'Asia/Saigon': 'Asia/Ho_Chi_Minh', 'Asia/Calcutta': 'Asia/Kolkata', 'Asia/Katmandu': 'Asia/Kathmandu',
  'Asia/Rangoon': 'Asia/Yangon', 'Europe/Kiev': 'Europe/Kyiv', 'America/Buenos_Aires': 'America/Argentina/Buenos_Aires',
  'Asia/Istanbul': 'Europe/Istanbul', 'Asia/Ulan_Bator': 'Asia/Ulaanbaatar', 'Asia/Dacca': 'Asia/Dhaka',
  'Asia/Macao': 'Asia/Macau', 'Asia/Thimbu': 'Asia/Thimphu', 'Atlantic/Faeroe': 'Atlantic/Faroe',
}
const canonCache = new Map()
function canon(tz) {
  if (!canonCache.has(tz)) {
    let c = ALIASES[tz] ?? tz
    try { c = ALIASES[new Intl.DateTimeFormat('en-US', { timeZone: c }).resolvedOptions().timeZone] ?? new Intl.DateTimeFormat('en-US', { timeZone: c }).resolvedOptions().timeZone } catch { /* unknown zone */ }
    canonCache.set(tz, c)
  }
  return canonCache.get(tz)
}
const sameZone = (a, b) => a === b || canon(a) === canon(b)

/** The city that names the zone ("Ho_Chi_Minh" → "Ho Chi Minh City"), else the oldest city of the zone. */
function pickInZone(list) {
  const seg = norm(String(list[0]?.tz ?? '').split('/').pop())
  const named = seg && list.find((c) => norm(c.c) === seg || norm(c.c).startsWith(seg + ' ') || seg.startsWith(norm(c.c) + ' '))
  return named || [...list].sort((a, b) => a.id - b.id)[0] || null
}

export function cityFromTimezone(cities, tz) {
  if (!tz || typeof tz !== 'string' || /^(Etc\/)?(UTC|GMT|UCT|Universal|Zulu)$/.test(tz)) return null
  const inZone = cities.filter((c) => sameZone(c.tz, tz))
  return asLocation(inZone.length ? pickInZone(inZone) : null)
}

/** The country of a language tag ("es-AR" → "AR", "pt-BR" → "BR"); null without a region. */
export function regionOf(lang) {
  const m = String(lang || '').match(/^[a-z]{2,3}(?:-[A-Za-z]{4})?-([A-Za-z]{2})\b/i)
  return m ? m[1].toUpperCase() : null
}

export function cityFromLocale(cities, lang, tz) {
  const country = regionOf(lang)
  if (!country) return null
  const inCountry = cities.filter((c) => c.co === country)
  if (!inCountry.length) return null
  const inZone = tz ? inCountry.filter((c) => sameZone(c.tz, tz)) : []
  return asLocation(inZone.length ? pickInZone(inZone) : [...inCountry].sort((a, b) => a.id - b.id)[0])
}

/** {location, method} from the browser alone: time zone, then language. location null = the picker. */
export function guessCity(cities, { tz, langs = [] } = {}) {
  const byTz = cityFromTimezone(cities, tz)
  if (byTz) return { location: byTz, method: 'timezone' }
  for (const lang of langs) {
    const byLang = cityFromLocale(cities, lang, tz)
    if (byLang) return { location: byLang, method: 'locale' }
  }
  return { location: null, method: null }
}
