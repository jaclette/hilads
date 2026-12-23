import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import i18n from '../../i18n'
import { fetchChannelPlans, fetchEventParticipants, toggleEventParticipation } from '../../api'
import Icon from '../Icon'
import { CityFlag } from '../CityName'
import { observeSeen } from '../../lib/questionEvents'
import { countryToFlag } from '../../lib/countryFlag'

/**
 * The Hi chat's own rows on the web (as the app's features/chat/HiRows): the question of the
 * day, the "🎉 maxime created a plan" line, the unread marker, scroll-to-latest, the next plan.
 */
export function QuestionCard({ item, world, country, onAnswer, onSeen }) {
  // The same card as on Hi (critique fix 3): the city's warm ground or World's teal, the question in white, icons.
  const { t } = useTranslation('chat')
  const answers = Number(item.payload?.answers ?? 0)
  // Half of the card on screen (2026-12-23): the question "seen" (lib/questionEvents).
  const ref = useRef(null)
  useEffect(() => (onSeen ? observeSeen(ref.current, onSeen) : undefined), [item.id, world]) // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <div ref={ref} className={`hi-question${world ? ' hi-question--world' : ''}`} role="group" aria-label={t('hi.question')}>
      <p className="hi-question-kicker">{world || !country ? <Icon name="globe-outline" size={14} /> : <CityFlag country={country} size={14} />} {t('hi.question')}</p>
      <p className="hi-question-text">{item.content}</p>
      <div className="hi-question-row">
        <span><Icon name="chatbubbles-outline" size={16} /> {answers > 0 ? t('hi.answers', { count: answers }) : t('hi.firstAnswer')}</span>
        <button type="button" className="hi-answer" onClick={onAnswer}>{t('hi.answer')}</button>
      </div>
    </div>
  )
}

export function PlanLine({ item, onOpen }) {
  const { t } = useTranslation('chat')
  const p = item.payload ?? {}
  const when = p.startsAt ? new Date(p.startsAt * 1000).toLocaleString(i18n.language, { weekday: 'short', hour: 'numeric', minute: '2-digit' }) : ''
  return (
    <button type="button" className="hi-plan-line" disabled={!p.eventId} onClick={() => p.eventId && onOpen?.(p.eventId)}>
      <Icon name="calendar-outline" size={15} /> {t('hi.planCreated', { name: item.nickname, title: p.title ?? item.content ?? '', when })}
    </button>
  )
}

/** Hilads's World lines about the day's winner (2026-12-23, WinnerAnnounce): the win (photo, likes, the day they set)
 *  and, on that day, "Today's challenge is set by…" with a Today button. The name opens the profile. */
export function WinnerNewsLine({ item, onProfile, onPhoto, onToday }) {
  const { t } = useTranslation('chat')
  const p = item.payload ?? {}
  const lang = i18n.language
  const name = p.user?.username || p.user?.displayName || ''
  const place = [countryToFlag(p.country), p.city].filter(Boolean).join(' ') || '🌍'
  const day = (ymd, opts) => { try { return ymd ? new Date(`${ymd}T12:00:00Z`).toLocaleDateString(lang, { ...opts, timeZone: 'UTC' }) : '' } catch { return ymd || '' } }
  const text = p.kind === 'live'
    ? t('hi.winnerLive', { name, place, text: p.textI18n?.[lang] ?? p.textI18n?.[String(lang).toLowerCase()] ?? p.textI18n?.en ?? '' })
    : t('hi.winnerWin', { name, place, count: Number(p.likes ?? 0), day: day(p.winDate, { weekday: 'long' }), target: day(p.targetDate, { weekday: 'long', month: 'long', day: 'numeric' }) })
  const parts = text.split(/<name>(.*?)<\/name>/)
  return (
    <div className={`hi-winner-news hi-winner-news--${p.kind}`}>
      {p.kind === 'win' && p.thumbUrl
        ? <button type="button" className="hi-winner-news__photo" onClick={() => onPhoto?.(p.proofId)} aria-label={parts.join('')}><img src={p.thumbUrl} alt="" loading="lazy" /></button>
        : <span className="hi-winner-news__icon" aria-hidden="true"><Icon name="trophy" size={18} /></span>}
      <div className="hi-winner-news__body">
        <p>{parts.map((s, i) => i % 2 === 1
          ? <button key={i} type="button" className="hi-winner-news__name" onClick={() => p.user?.id && onProfile?.(p.user.id, name)}>{s}</button>
          : s)}</p>
        {p.kind === 'live' && <button type="button" className="hi-winner-news__today" onClick={() => onToday?.()}>{t('hi.winnerToday')}</button>}
      </div>
    </div>
  )
}

export function UnreadMarker({ count }) {
  const { t } = useTranslation('chat')
  return <div className="hi-unread" role="separator"><span>{t('hi.unread', { count })}</span></div>
}

export function ScrollToLatest({ count, onClick }) {
  const { t } = useTranslation('chat')
  return (
    <button type="button" className="hi-latest" onClick={onClick} aria-label={count > 0 ? t('hi.newBelow', { count }) : t('hi.latest')}>
      <Icon name="arrow-down" size={20} />{count > 0 && <b>{count > 9 ? '9+' : count}</b>}
    </button>
  )
}

export function NextPlanRow({ channelId, guestId, sessionId, onOpen, onAll, onNeedAccount }) {
  const { t } = useTranslation('chat')
  const [plans, setPlans] = useState(null)
  const [going, setGoing] = useState(null)
  useEffect(() => {
    let alive = true
    fetchChannelPlans(channelId, guestId).then(evs => {
      if (!alive) return
      const now = Date.now() / 1000
      const next = (evs ?? []).filter(e => (e.ends_at ?? e.starts_at + 3 * 3600) > now).sort((a, b) => a.starts_at - b.starts_at)
      setPlans(next)
      if (next[0]) {
        setGoing({ count: next[0].participant_count ?? 0, isIn: !!next[0].is_participating })
        // The upcoming list doesn't say whether I joined: ask, as the app does (critique fix 5: no "Join" for a member in it).
        fetchEventParticipants(next[0].id, sessionId).then(r => { if (alive) setGoing({ count: r.count ?? 0, isIn: !!r.isIn }) }).catch(() => {})
      }
    }).catch(() => setPlans([]))
    return () => { alive = false }
  }, [channelId, guestId, sessionId])
  const first = plans?.[0]
  if (!first) return null
  const more = plans.length - 1
  const when = new Date(first.starts_at * 1000).toLocaleString(i18n.language, { weekday: 'short', hour: 'numeric', minute: '2-digit' })
  const join = async () => {
    if (onNeedAccount) { onNeedAccount(); return }   // joining a plan needs an account
    try { setGoing(await toggleEventParticipation(first.id, sessionId)) } catch { /* unchanged */ }
  }
  return (
    <div className="hi-plan">
      <button type="button" className="hi-plan-main" onClick={() => onOpen?.(first.id)}>
        <Icon name="calendar-outline" size={20} />
        <span className="hi-plan-body"><b>{first.title}</b>
          <small>{when}{going?.count > 0 ? ` · ${t('hi.going', { count: going.count })}` : ''}</small></span>
      </button>
      {more > 0 && <button type="button" className="hi-plan-more" onClick={onAll}>+{more}</button>}
      <button type="button" className={`hi-join${going?.isIn ? ' on' : ''}`} onClick={join} aria-pressed={!!going?.isIn}>{going?.isIn ? '✓' : t('hi.join')}</button>
    </div>
  )
}
