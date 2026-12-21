import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import Icon from '../Icon'
import { FlagSticker } from '../joy/Joy'
import { useDc } from '../daily/dailyShared'
import { LikeCount } from '../daily/LikesSheet'
import i18n from '../../i18n'
import { ordinal } from '../../lib/ordinal'

/** Podium block colors: gold, silver, bronze (the saturated medal tokens, ink on top). */
export const MEDAL = ['var(--medal-gold)', 'var(--medal-silver)', 'var(--medal-bronze)']
export const MEDAL_EMOJI = ['🥇', '🥈', '🥉']
const reduced = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

/** A number counting up from 0 (once); plain with reduced motion. */
export function CountUp({ value, format, className }) {
  const [n, setN] = useState(() => (reduced() ? value : 0))
  useEffect(() => {
    if (reduced()) { setN(value); return undefined }
    const start = performance.now()
    let raf = 0
    const step = (now) => {
      const p = Math.min(1, (now - start) / 700)
      setN(Math.round(value * (1 - Math.pow(1 - p, 3))))
      if (p < 1) raf = requestAnimationFrame(step)
    }
    raf = requestAnimationFrame(step)
    return () => cancelAnimationFrame(raf)
  }, [value])
  return <span className={className}>{format ? format(n) : n}</span>
}

/** ▲2 (green), ▼1, "new", or – when unchanged; nothing when the period has no movement. */
// hideNew: no "new" chip (a list where most rows are new: it would say nothing).
export function Movement({ rank, prevRank, show, hideNew = false }) {
  const { t } = useDc()
  if (!show) return null
  if (prevRank == null) return hideNew ? null : <span className="r6-new">{t('ranks.new')}</span>
  const d = prevRank - rank
  if (d === 0) return <span className="r6-move">–</span>
  return <span className={`r6-move ${d > 0 ? 'r6-move--up' : 'r6-move--down'}`}>{d > 0 ? `▲${d}` : `▼${-d}`}</span>
}

/** A little confetti burst (CSS only), skipped with reduced motion. */
export function Confetti({ run }) {
  if (!run || reduced()) return null
  return (
    <span className="r6-confetti" aria-hidden="true">
      {Array.from({ length: 28 }, (_, i) => (
        <i key={i} style={{ left: `${(i * 37) % 100}%`, background: ['#FFC93C', '#FF6F61', '#1FB5A8', '#3D9BF0', '#FF7EB0', '#FF7A3D'][i % 6],
                            animationDelay: `${(i * 53) % 300}ms`, '--drift': `${((i * 29) % 60) - 30}px` }} />
      ))}
    </span>
  )
}

let celebrated = false   // confetti once per session, the first podium shown

/**
 * The top 3 on gold, silver and bronze blocks (2-1-3), a crown on #1, rising blocks, counting numbers.
 * With fewer than 3, the missing places are dashed ghosts (`ghost(rank)`: {label, icon, onClick?}), never a lone block.
 */
export function Podium({ items, ghost }) {
  const [party] = useState(() => { const first = !celebrated && items.length > 0; if (first) celebrated = true; return first })
  const order = [items[1], items[0], items[2]]
  return (
    <div className="r6-podium">
      {order.map((it, i) => (it ? (
        <button key={it.key} type="button" className="r6-step" onClick={it.onClick} disabled={!it.onClick} aria-label={`${ordinal(it.rank, i18n.language)}, ${it.label}`}
                style={{ animationDelay: `${[120, 0, 240][i]}ms` }}>
          <span className="r6-lead">{it.rank === 1 && <Crown />}{it.lead}</span>
          <span className="r6-podium-name">{it.label}</span>
          {it.sub && <span className="r6-podium-sub">{it.sub}</span>}
          <span className="r6-value-row">{it.likesOf
            // A photo's likes: who liked it (its own target, inside the step).
            ? <LikeCount nested proofId={it.likesOf.proofId} count={it.value} surface="ranks_podium" own={it.likesOf.own} className="r6-podium-likes">{it.heart && <Icon name="heart" size={16} className="r6-heart" />}<CountUp value={it.value} format={it.format} className="r6-podium-value" /></LikeCount>
            : <>{it.heart && <Icon name="heart" size={16} className="r6-heart" />}<CountUp value={it.value} format={it.format} className="r6-podium-value" /></>}
            {/* A photo's comments next to its likes (hidden at 0), as in the rows; a click opens them (2026-12-21). */}
            {(it.comments ?? 0) > 0 && (
              <span role="button" tabIndex={0} className="r6-podium-comments" aria-label={it.commentsLabel}
                    onClick={e => { e.stopPropagation(); it.onComments?.() }}
                    onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); it.onComments?.() } }}>
                <Icon name="chatbubble-outline" size={14} />{it.comments}</span>
            )}</span>
          <span className={`r6-block r6-block--${it.rank}`} style={{ background: MEDAL[it.rank - 1] }}><span>{it.rank}</span></span>
        </button>
      ) : ghost ? <GhostStep key={`g${i}`} rank={[2, 1, 3][i]} ghost={ghost(([2, 1, 3][i]))} delay={[120, 0, 240][i]} />
        : <span key={`e${i}`} className="r6-step" />))}
      <Confetti run={party} />
    </div>
  )
}

/** Text on one line that shrinks (to `min` of its size) rather than being cut when its box is too narrow. */
export function FitText({ children, min = 0.7 }) {
  const ref = useRef(null)
  const [scale, setScale] = useState(1)
  const now = useRef(1)
  now.current = scale
  useLayoutEffect(() => {
    const el = ref.current
    if (!el) return undefined
    const measure = () => {
      const full = el.scrollWidth / now.current
      const room = el.clientWidth
      setScale(full > room && full > 0 ? Math.max(min, Math.floor((room / full) * 100) / 100) : 1)
    }
    measure()
    document.fonts?.ready?.then(measure).catch(() => {})   // the web font changes the width once loaded
    if (typeof ResizeObserver === 'undefined') return undefined
    const ro = new ResizeObserver(measure)
    ro.observe(el)
    return () => ro.disconnect()
  }, [children, min])
  return <span ref={ref} className="r6-fit" style={scale < 1 ? { fontSize: `${scale}em` } : undefined}>{children}</span>
}

/** An empty podium place: an invitation (a button), or, for a past period, just "Nobody took this spot". */
function GhostStep({ rank, ghost, delay }) {
  const Tag = ghost.onClick ? 'button' : 'span'
  return (
    <Tag type={ghost.onClick ? 'button' : undefined} className={`r6-step r6-step--ghost${ghost.onClick ? '' : ' r6-step--muted'}`} onClick={ghost.onClick}
         aria-label={`${ordinal(rank, i18n.language)}, ${ghost.label}`} style={{ '--medal': MEDAL[rank - 1], animationDelay: `${delay}ms` }}>
      <span className="r6-lead"><span className="r6-ghost-lead"><Icon name={ghost.icon} size={24} /></span></span>
      <span className="r6-ghost-label">{ghost.label}</span>
      <span className={`r6-block r6-block--${rank} r6-ghost-block`}><span>{rank}</span></span>
    </Tag>
  )
}

/** A row from #4: rank, leading visual, name and sub line, movement, value pill. */
export function RankRow({ rank, lead, title, sub, movement, value, mine, onClick, extra, rowRef }) {
  return (
    <button type="button" ref={rowRef} className={`r6-row${mine ? ' r6-row--mine' : ''}`} onClick={onClick} disabled={!onClick} aria-label={`${ordinal(rank, i18n.language)}, ${title}, ${value}`}>
      <span className="r6-rank">{rank}</span>
      {lead}
      <span className="r6-row-body">
        <span className="r6-row-title">{title}</span>
        {sub && <span className="r6-row-sub">{sub}</span>}
        {extra}
      </span>
      {movement}
      <span className="r6-pill">{value}</span>
    </button>
  )
}

/** The sticky "You" bar: where you stand and who's next; a click scrolls to your row. */
export function YouBar({ text, onClick }) {
  return <button type="button" className="r6-you" onClick={onClick}>{text}</button>
}

/** A bar filling to `ratio` (0..1) when it appears: the city race. */
export function RaceBar({ ratio, color, delay = 0 }) {
  const [w, setW] = useState(reduced() ? ratio : 0)
  useEffect(() => { const id = setTimeout(() => setW(ratio), reduced() ? 0 : 40 + delay); return () => clearTimeout(id) }, [ratio, delay])
  return <span className="r6-track"><span className="r6-fill" style={{ width: `${Math.max(4, w * 100)}%`, background: color }} /></span>
}

/** The #1 crown (design pass): drawn in the medal gold with an ink outline, never the 👑 emoji (the app's Crown). */
export function Crown() {
  return (
    <svg className="r6-crown" width="30" height="24" viewBox="0 0 30 24" aria-hidden="true">
      <path d="M3 8.5 L8.5 14 L15 4.5 L21.5 14 L27 8.5 L25 21 L5 21 Z" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.8" strokeLinejoin="round" />
      <circle cx="3" cy="7.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" />
      <circle cx="15" cy="3.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" />
      <circle cx="27" cy="7.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" />
    </svg>
  )
}
