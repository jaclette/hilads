import { helloLine } from '../i18n/greetings'
import { CityFlag } from './CityName'
import Icon from './Icon'
import { FitText } from './ranks/parts'

/**
 * Screen titles shaped like their object (owner, 2026-12-21, docs/mockups/screen-titles.html, as the app):
 * a speech bubble for the chats, an ink stamp for the Passport. The shapes are decorative: each carries the
 * plain title for screen readers (`label`, an h1).
 */

/** A speech bubble: rounded, one squared corner bottom-left, a darker bottom edge; pops once (never with reduced motion). */
export function SpeechBubble({ tone = 'city', size = 'md', label, children }) {
  return (
    <h1 className={`ts-bubble ts-bubble--${tone} ts-bubble--${size}`} aria-label={label}>
      <span aria-hidden="true" className="ts-bubble-in">{children}</span>
    </h1>
  )
}

/** The Hi screen's bubble. */
export function HiBubble({ label }) {
  return <SpeechBubble size="lg" label={label}><span className="ts-bubble-text">Hi!</span></SpeechBubble>
}

/** Hi World: teal, the globe. */
export function WorldBubble({ label }) {
  return <SpeechBubble tone="world" label={label}><Icon name="globe-outline" size={22} /><span className="ts-bubble-text"><FitText min={0.6}>{label}</FitText></span></SpeechBubble>
}

/** A city: its flag in a white circle and a hello in its language ("Salut Paris !"); a long name shrinks, then ends in "…". */
export function CityBubble({ label, country, text }) {
  return (
    <SpeechBubble label={label}>
      <span className="ts-flag"><CityFlag country={country} size={16} /></span>
      <span className="ts-bubble-text"><FitText min={0.6}>{text}</FitText></span>
    </SpeechBubble>
  )
}

/** "Hola Halo Salut Kumusta Hello": the app language's hello first and bold, one line. */
export function HelloLine() {
  const [mine, ...rest] = helloLine()
  return <p className="ts-hello" aria-hidden="true"><b>{mine}</b>{rest.map(w => <span key={w}>{w}</span>)}</p>
}

/** The green dot and "N here now". */
export function HereNow({ label }) {
  return <p className="ts-here"><span className="ts-dot" aria-hidden="true" />{label}</p>
}

/** The Passport's ink stamp: a double border, slightly turned, "PASSPORT" in spaced capitals and "HILADS · CITY · YEAR". */
export function InkStamp({ label, title, line }) {
  return (
    <h1 className="ts-stamp" aria-label={label}>
      <span className="ts-stamp-in" aria-hidden="true">
        <span className="ts-stamp-title"><FitText min={0.6}>{title}</FitText></span>
        <span className="ts-stamp-line"><FitText min={0.7}>{line}</FitText></span>
      </span>
    </h1>
  )
}
