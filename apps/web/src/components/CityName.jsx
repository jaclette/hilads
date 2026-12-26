import { useState } from 'react'
import { localizeCityName, shortCityName } from '../i18n/cityName'
import { countryToFlag } from '../lib/countryFlag'

const CODE = /^[A-Za-z]{2}$/

/**
 * A city's country flag: an SVG from /flags (4:3, about 16 px wide) with a
 * hairline border so white flags stay visible. It stands for the place, never
 * for a person's nationality, and is decorative: screen readers read the city
 * name next to it. A flag that fails to load shows its emoji flag (2026-12-26), never an empty space.
 */
export function CityFlag({ country, size = 16 }) {
  const [failed, setFailed] = useState(false)
  if (typeof country !== 'string' || !CODE.test(country)) return null
  if (failed) return <span className="city-flag-emoji" aria-hidden="true" style={{ fontSize: Math.round(size * 0.8), lineHeight: 1 }}>{countryToFlag(country)}</span>
  return (
    <img className="city-flag" src={`/flags/${country.toLowerCase()}.svg`} alt="" aria-hidden="true"
         width={size} height={Math.round(size * 0.75)} loading="lazy" decoding="async"
         onError={() => setFailed(true)} />
  )
}

/** Flag + localized city name; short = the city's short name ("Saigon") where space is tight. */
export function CityName({ name, country, short = false, className = '' }) {
  if (!name) return null
  return (
    <span className={`city-name ${className}`.trim()}>
      <CityFlag country={country} />
      <span className="city-name-text">{short ? shortCityName(name) : localizeCityName(name)}</span>
    </span>
  )
}
