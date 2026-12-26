import { useState } from 'react'
import { countryToFlag } from '../../lib/countryFlag'
import Icon from '../Icon'
import { themeIcon } from '../../lib/icons'

/**
 * The joyful layer on the web (docs/daily-challenge/DESIGN.md), twin of the
 * app's src/ui/joy.tsx: theme colors, flag stickers, answer bubbles,
 * highlighted key words, the tangerine button, stamps, the dashed route and
 * the official wordmark. Styles in index.css (.joy-*).
 */

/** The peach highlight: key words and the Taste pill (5.9:1). The CSS twin is --highlight-bg / --highlight-text. */
export const HIGHLIGHT = { bg: '#FFD2C2', text: '#8A3418' }
// One colour pair per theme (2026-12-01): tint (grounds, the tone as text) and tone (fills, white text), both 4.5:1;
// dark = the theme as text on the night ground. Twin of the app's src/ui/joy.tsx.
export const THEME_COLORS = {
  hidden_gem: { tint: '#D3EFEB', tone: '#1D6E66', fill: '#1D6E66', onFill: '#FFFFFF', light: '#1D6E66', dark: '#6FD3C6', line: '#1D6E66' },
  taste:      { tint: '#FDE2D2', tone: '#B0461A', fill: '#B0461A', onFill: '#FFFFFF', light: '#B0461A', dark: '#FF9A6B', line: '#B0461A' },
  get_around: { tint: '#DDE6FC', tone: '#2C52C4', fill: '#2C52C4', onFill: '#FFFFFF', light: '#2C52C4', dark: '#93AEFF', line: '#2C52C4' },
  local_find: { tint: '#FBEAC2', tone: '#835600', fill: '#835600', onFill: '#FFFFFF', light: '#835600', dark: '#F2C35A', line: '#835600' },
  night_out:  { tint: '#E4E1FB', tone: '#4B3EC0', fill: '#4B3EC0', onFill: '#FFFFFF', light: '#4B3EC0', dark: '#ABA3FF', line: '#4B3EC0' },
  sip:        { tint: '#FBDCE8', tone: '#AD2860', fill: '#AD2860', onFill: '#FFFFFF', light: '#AD2860', dark: '#FF8DBB', line: '#AD2860' },
  only_here:  { tint: '#DDEDD2', tone: '#3B6A20', fill: '#3B6A20', onFill: '#FFFFFF', light: '#3B6A20', dark: '#9BD27A', line: '#3B6A20' },
  special:    { tint: '#FFD2C2', tone: '#963C18', fill: '#963C18', onFill: '#FFFFFF', light: '#963C18', dark: '#FF9A6B', line: '#963C18' },
}
export const ACCENTS = ['#FFC93C', '#FF6F61', '#1FB5A8', '#3D9BF0', '#FF7EB0', '#FF7A3D']
export const themeColor = (key) => THEME_COLORS[key] ?? THEME_COLORS.special
/** The text color on a highlight or theme fill: the theme's own (white on indigo, brown on peach), else ink. */
export const onFillOf = (fill) => (fill === HIGHLIGHT.bg ? HIGHLIGHT.text : Object.values(THEME_COLORS).find(c => c.fill === fill)?.onFill ?? '#2A1C13')

export function FlagSticker({ country, size = 28 }) {
  const [failed, setFailed] = useState(false)
  if (!country) return null
  // A flag that fails to load: its emoji flag (2026-12-26), never an empty circle.
  if (failed) return <span aria-hidden="true" style={{ fontSize: Math.round(size * 0.8), lineHeight: 1 }}>{countryToFlag(country)}</span>
  return (
    <span className="joy-flag" style={{ width: size, height: size, borderWidth: Math.max(2, Math.round(size / 14)) }} aria-hidden="true">
      <img src={`/flags/${country.toLowerCase()}.svg`} alt="" onError={() => setFailed(true)} />
    </span>
  )
}

export function AnswerBubble({ text, tail = 'left', onPhoto = false, size = 'md' }) {
  // dir="auto": a Latin answer ("Prost!") keeps its own direction inside an Arabic page.
  return <span dir="auto" className={`joy-bubble joy-bubble--${size} joy-bubble--tail-${tail}${onPhoto ? ' joy-bubble--photo' : ''}`}>{text}</span>
}

/** A marked title without its marks, for labels and plain text. */
export const plain = (text) => text.replace(/\*/g, '')

/** A title whose key word ("*word*" in the copy) sits on a colored block. */
export function HighlightText({ text, color = HIGHLIGHT.bg, as: Tag = 'span', className }) {
  const on = onFillOf(color)
  if (!text.includes('*')) return <Tag className={className}>{text}</Tag>
  return (
    <Tag className={className}>
      {text.split('*').map((p, i) => (i % 2 ? <mark key={i} className="joy-hl" style={{ background: color, color: on }}>{p}</mark> : p))}
    </Tag>
  )
}

export function JoyButton({ label, icon, onPhoto = false, onClick }) {
  return (
    <button type="button" className={`joy-btn${onPhoto ? ' joy-btn--photo' : ''}`} onClick={onClick}>
      {icon && <Icon name={icon} size={20} />}{label}
    </button>
  )
}

export function ThemeChipJoy({ theme, label }) {
  const c = themeColor(theme)
  return <span className="joy-chip" style={{ background: c.fill, color: c.onFill }}><Icon name={themeIcon(theme)} size={15} />{label}</span>
}

export function Stamp({ theme, label, earned = true }) {
  const c = themeColor(theme)
  return (
    <span className={`joy-stamp${earned ? '' : ' joy-stamp--off'}`} style={{ '--c': c.fill, '--cl': c.line ?? c.fill, '--ct': c.light, '--ctd': c.dark }}>
      <span className="joy-stamp-ring"><Icon name={themeIcon(theme)} size={26} /></span>
      {label && <span className="joy-stamp-label">{label}</span>}
    </span>
  )
}

export function DashedRoute() {
  return (
    <svg className="joy-route" viewBox="0 0 340 70" preserveAspectRatio="none" aria-hidden="true">
      <path d="M 4 56 C 85 7, 153 77, 238 28 S 330 14, 336 35" fill="none" stroke="currentColor" strokeOpacity=".3" strokeWidth="1.5" strokeDasharray="6 6" strokeLinecap="round" />
    </svg>
  )
}

/** The official lockup: the app icon mark and the "hilads" wordmark (never plain UI text). */
export function Wordmark({ height = 28, mark = true }) {
  return (
    <span className="joy-lockup" role="img" aria-label="Hilads" style={{ '--h': `${height}px` }}>
      {mark && <img src="/logo/icon.svg" alt="" />}<span className="joy-word">hilads</span>
    </span>
  )
}
