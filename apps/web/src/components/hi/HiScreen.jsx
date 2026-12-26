import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchMembers } from '../../api'
import { loadHub, useKeptHub } from '../../lib/hiHubStore'
import { track } from '../../lib/analytics'
import { questionSeen } from '../../lib/questionEvents'
import { hasNewPeople, newPeopleIn, peopleCount, refreshHi, useHiCounts } from '../../lib/hiCounts'
import { shortCityName } from '../../i18n/cityName'
import { CityFlag } from '../CityName'
import { HelloLine, HereNow, HiBubble } from '../TitleShapes'
import BackButton from '../BackButton'
import Icon from '../Icon'
import MembersScreen, { MemberAvatar, MemberRow, WaveButton } from '../MembersScreen'

/**
 * Hi (web parity of apps/mobile/app/hi.tsx, docs/mockups/hilads_hi_hub_mockup.html): one place for
 * conversations and people, from the header icon on every tab. Back, the title, compose (→ People),
 * one search bar, Chats | People. The view is remembered for the session and opens on Chats whenever
 * something is unread. Every count and name comes from GET /hi.
 */
let lastView = 'chats'

const norm = (s) => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()

export function hiTime(sec, t, lang) {
  if (!sec) return ''
  const diff = Date.now() - sec * 1000
  if (diff < 60_000) return t('hiHub.now')
  if (diff < 3_600_000) return t('hiHub.min', { count: Math.floor(diff / 60_000) })
  const d = new Date(sec * 1000)
  const today = new Date(); today.setHours(0, 0, 0, 0)
  if (d >= today) return d.toLocaleTimeString(lang, { hour: 'numeric', minute: '2-digit' })
  if (d.getTime() >= today.getTime() - 86_400_000) return t('time.yesterday')
  return d.toLocaleDateString(lang, { month: 'short', day: 'numeric' })
}
/** A recurring plan (2026-12-02, as the app): "Every day · 6:00 PM", "Every Tuesday · 6:00 PM", "Every 3 days · 6:00 PM". */
const repeatWhen = (repeat, sec, lang, t) => {
  const day = (d, style) => new Date(2026, 0, 4 + d, 12).toLocaleDateString(lang, { weekday: style }).replace('.', '')   // 2026-01-04: a Sunday
  const days = repeat.weekdays ?? []
  const rule = repeat.type === 'every_n_days' ? t('hiHub.everyNDays', { count: repeat.intervalDays ?? 1 })
    : repeat.type === 'weekly' && days.length === 1 ? t('hiHub.everyWeekday', { day: day(days[0], 'long') })
    : repeat.type === 'weekly' && days.length > 1 ? t('hiHub.everyWeekday', { day: days.map(d => day(d, 'short')).join(', ') })
    : t('hiHub.everyDay')
  return sec ? `${rule} · ${new Date(sec * 1000).toLocaleTimeString(lang, { hour: 'numeric', minute: '2-digit' })}` : rule
}

const planWhen = (sec, lang) => {
  if (!sec) return ''
  const d = new Date(sec * 1000)
  return `${d.toLocaleDateString(lang, { weekday: 'short' })} ${d.toLocaleTimeString(lang, { hour: 'numeric', minute: '2-digit' })}`
}

export default function HiScreen({ account, guestId, guestName, city, initialView, initialScope, onBack, onOpenChannel, onOpenPlan, onJoinPlan,
  onOpenDm, onOpenProfile, onNeedAccount, onPickCity, onOpenNotifications }) {
  const { t, i18n } = useTranslation('common')
  const tm = useTranslation('members').t
  const counts = useHiCounts()
  const [view, setViewRaw] = useState(() => initialView ?? (counts.count > 0 || counts.dot ? 'chats' : lastView))
  const setView = (v) => { setViewRaw(v); lastView = v; track('hi_view', { view: v, platform: 'web' }) }
  const [peopleScope, setPeopleScope] = useState(initialScope ?? (city?.channelId ? 'city' : 'world'))
  const [query, setQuery] = useState('')
  // Search opens from the header's icon (2026-12-01): the field and its results take the place of Chats | People.
  const [searching, setSearching] = useState(false)
  const closeSearch = () => { setQuery(''); setSearching(false) }
  // Kept (2026-12-21): the last loaded hub shows at once, refreshed in the background.
  const owner = account?.id ?? `guest:${guestId ?? ''}`
  const hub = useKeptHub({ owner, cityId: city?.channelId })
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    return loadHub({ owner, guestId: account ? null : guestId, cityId: city?.channelId }).catch(() => setFailed(true))
  }, [owner, account, guestId, city?.channelId])
  useEffect(() => { load(); refreshHi() }, [load])
  useEffect(() => { track('hi_opened', { view, unread: counts.count, dot: counts.dot, member: !!account, platform: 'web' }) }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const cityName = shortCityName(city?.name ?? '')
  const people = hub?.people
  const lang = i18n.language

  // One list (2026-12-01): plans I joined, private chats and waves I got, latest activity first.
  const convs = hub ? [
    ...hub.plans.map(plan => ({ kind: 'plan', at: plan.last?.at ?? 0, plan })),
    ...(account ? hub.dms.map(dm => ({ kind: 'dm', at: dm.last?.at ?? 0, dm })) : []),
    ...(account ? hub.waves.map(wave => ({ kind: 'wave', at: wave.at, wave })) : []),
  ].sort((a, b) => b.at - a.at) : []

  // Say hi to someone (Chats v2): the server's row; an older server: my DMs, then its bubbles and new players.
  const rowPeople = hub ? (people?.row ?? (() => {
    const seen = new Set(account ? [account.id] : []); const out = []
    const add = x => { if (x.id && !seen.has(x.id) && out.length < 12) { seen.add(x.id); out.push(x) } }
    if (account) hub.dms.forEach(d => add({ id: d.userId, name: d.name, photoUrl: d.photoUrl, country: null, dm: true }))
    ;(people?.bubbles?.list ?? []).forEach(b => add({ id: b.id, name: b.name, photoUrl: b.photoUrl, country: b.country ?? null, dm: false }))
    ;(people?.bubbles?.fresh ?? []).forEach(f => add({ id: f.id, name: f.name, photoUrl: f.photoUrl, country: f.country, dm: false }))
    return out
  })()) : []
  // City first, then World, always pinned on top of Conversations; a group with new messages first (2026-12-26).
  const fresh = (c) => !c.muted && c.unread > 0
  const groups = hub ? [...hub.channels].sort((a, b) => (a.kind === 'city' ? 0 : 1) - (b.kind === 'city' ? 0 : 1))
                                     .sort((a, b) => (fresh(a) ? 0 : 1) - (fresh(b) ? 0 : 1)) : []
  // Hi shown with unread groups: which, and how many, once per visit.
  const unreadShown = useRef(false)
  useEffect(() => {
    const on = (hub?.channels ?? []).filter(fresh)
    if (unreadShown.current || on.length === 0) return
    unreadShown.current = true
    track('hi_unread_groups_shown', { groups: on.map(c => c.kind).join(','), city: on.find(c => c.kind === 'city')?.unread ?? 0,
                                      world: on.find(c => c.kind === 'world')?.unread ?? 0, platform: 'web' })
  }, [hub?.channels]) // eslint-disable-line react-hooks/exhaustive-deps
  // Someone replied to me or mentioned me: the card (2026-12-26).
  const card = hub?.replyCard ?? null
  const cardChannel = card ? (hub.channels.find(c => c.kind === card.scope) ?? null) : null
  const cardChat = card ? (card.scope === 'world' ? t('hiHub.worldChat') : t('hiHub.cityChat', { city: shortCityName(cardChannel?.name ?? '') })) : ''

  const chats = hub && (
    <div className="hi-stack">
      {/* Chats v2 (owner, 2026-12-19, docs/mockups/hi-chats.html, as the app): people only, stacked questions, pinned group chats. */}
      <h3 className="hi-sec">{t('hiHub.sayHi')}</h3>
      <PeopleRow people={rowPeople} t={t}
                 onNew={() => { track('hi_bubble_tap', { type: 'new', platform: 'web' }); if (!account) { onNeedAccount('send_dm'); return } setView('people') }}
                 onPerson={b => { track('hi_bubble_tap', { type: 'person', dm: b.dm, platform: 'web' }); if (!account) { onNeedAccount('send_dm'); return } onOpenDm(b.id) }} />

      <QuestionBars channels={groups} t={t} guestId={account ? null : guestId}
                    onOpen={(c, action) => {
                      track('hi_question_answer_tap', { scope: c.kind, state: action, entry: 'bar', platform: 'web' })
                      onOpenChannel(c.kind, c.question ? { id: c.question.id, answer: action === 'answer' } : null)
                    }} />

      {card && <ReplyCard key={card.id} card={card} chat={cardChat} country={cardChannel?.country ?? null} t={t} lang={lang}
                          onReply={() => { track('hi_reply_card_reply', { kind: card.kind, scope: card.scope, platform: 'web' }); onOpenChannel(card.scope, { id: card.id, reply: true }) }}
                          onOpen={() => { track('hi_reply_card_open', { kind: card.kind, scope: card.scope, platform: 'web' }); onOpenChannel(card.scope, null, card.id) }}
                          onMore={() => { track('hi_reply_card_more', { more: card.more, platform: 'web' }); onOpenNotifications?.() }} />}

      <h3 className="hi-sec">{t('hiHub.conversations')}</h3>
      <div className="hi-card">
        {groups.map(c => <GroupRow key={c.id} c={c} t={t} lang={lang}
                                   onOpen={() => {
                                     track(c.kind === 'world' ? 'hi_world_opened' : 'hi_city_opened', { source: 'hi', entry: 'pinned_row', unread: c.unread, mentions: c.mentions, platform: 'web' })
                                     track('hi_group_row_tapped', { scope: c.kind, unread: fresh(c), count: c.muted ? 0 : c.unread, platform: 'web' })
                                     onOpenChannel(c.kind)
                                   }} />)}
        {convs.map(c => c.kind === 'plan' ? (
          <button type="button" key={`p${c.plan.channelId}`} className="hi-row" onClick={() => onOpenPlan(c.plan)}
                  aria-label={[t('hiHub.planTag'), c.plan.title, c.plan.repeat ? repeatWhen(c.plan.repeat, c.plan.nextAt ?? c.plan.startsAt, lang, t) : planWhen(c.plan.nextAt ?? c.plan.startsAt, lang)].filter(Boolean).join(', ')}>
            {c.plan.repeat ? <RepeatTile /> : <DateTile at={c.plan.nextAt ?? c.plan.startsAt} lang={lang} />}
            <span className="hi-row-body">
              <b className={c.plan.unread > 0 && !c.plan.muted ? 'is-unread' : ''}>{c.plan.title}</b>
              {c.plan.repeat && <small>{repeatWhen(c.plan.repeat, c.plan.nextAt ?? c.plan.startsAt, lang, t)}</small>}
              <span className="hi-conv-line"><em className="hi-plan-tag">{t('hiHub.planTag')}</em>
                <small className={c.plan.unread > 0 && !c.plan.muted ? 'is-unread' : ''}>{c.plan.last ? `${c.plan.last.nickname}: ${c.plan.last.image ? t('hiHub.photo') : c.plan.last.content}` : t('hiHub.noMessage')}</small></span>
            </span>
            <Meta at={c.plan.last?.at} unread={c.plan.muted ? 0 : c.plan.unread} muted={c.plan.muted} t={t} lang={lang} />
          </button>
        ) : c.kind === 'dm' ? (
          <button type="button" key={`d${c.dm.conversationId}`} className="hi-row" onClick={() => { track('dm_opened', { source: 'hi', platform: 'web' }); onOpenDm(c.dm.userId) }}>
            <span className="mb-row-face"><MemberAvatar photo={c.dm.photoUrl} name={c.dm.name} />{c.dm.online && <i className="mb-online" />}</span>
            <span className="hi-row-body">
              <b className={c.dm.unread > 0 && !c.dm.muted ? 'is-unread' : ''}>{c.dm.name}</b>
              <small className={c.dm.unread > 0 && !c.dm.muted ? 'is-unread' : ''}>{c.dm.last ? (c.dm.last.mine ? t('hiHub.you', { text: c.dm.last.content }) : c.dm.last.content) : t('hiHub.noMessage')}</small>
            </span>
            <Meta at={c.dm.last?.at} unread={c.dm.muted ? 0 : c.dm.unread} muted={c.dm.muted} t={t} lang={lang} tone />
          </button>
        ) : (
          <div key={`w${c.wave.userId}`} className="hi-row">
            <button type="button" className="hi-row-open" onClick={() => onOpenProfile(c.wave.userId, c.wave.name)}>
              <MemberAvatar photo={c.wave.photoUrl} name={c.wave.name} />
              <span className="hi-row-body"><b className="is-unread">{c.wave.name}</b><small className="hi-wrap">{t('hiHub.wavedAtYou')}</small></span>
            </button>
            <WaveButton user={{ id: c.wave.userId, displayName: c.wave.name }} initial="received" source="members" account={account}
                        onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />
          </div>
        ))}
      </div>

      {hub.plans.length === 0 && hub.nearby.length > 0 && (<>
        <h3 className="hi-sec">{t('hiHub.plansNear')}</h3>
        <div className="hi-card">
          {hub.nearby.map(p => (
            <div key={p.channelId} className="hi-row">
              <button type="button" className="hi-row-open" onClick={() => onOpenPlan(p)}>
                {p.repeat ? <RepeatTile /> : <DateTile at={p.startsAt} lang={lang} />}
                <span className="hi-row-body">
                  <b>{p.title}</b>
                  <small>{[p.repeat ? repeatWhen(p.repeat, p.startsAt, lang, t) : planWhen(p.startsAt, lang), t('hiHub.going', { count: p.going }), p.place].filter(Boolean).join(' · ')}</small>
                </span>
              </button>
              <button type="button" className="hi-join" onClick={() => onJoinPlan(p)}>{t('hiHub.join')}</button>
            </div>
          ))}
        </div>
      </>)}

      {!account ? (
        <div className="hi-card hi-gate">
          <b>{t('hiHub.guestDmTitle')}</b>
          <p>{t('hiHub.guestDmBody')}</p>
          <button type="button" className="btn-primary" onClick={() => { track('hi_signup_card', { reason: 'dm', platform: 'web' }); onNeedAccount('send_dm') }}>{t('hiHub.createAccount')}</button>
        </div>
      ) : convs.length === 0 ? (<>
        <div className="hi-card hi-empty">
          <b>{t('hiHub.emptyTitle')}</b>
          <p>{people.suggest?.length ? t('hiHub.emptyBody') : t('hiHub.emptyBodyNobody')}</p>
          <div className="mb-list">
            {(people.suggest ?? []).map(m => (
              <MemberRow key={m.id} member={m} account={account} source="here_now" onOpen={u => onOpenProfile(u.id, u.displayName)}
                         onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />
            ))}
          </div>
        </div>
      </>) : null}
    </div>
  )

  return (
    <div className="full-page hi-screen">
      <div className="page-header">
        <BackButton onClick={onBack} />
        {/* The title is a speech bubble "Hi!" with the players' hellos, "N here now" from 5 people (owner, 2026-12-21, as the app). */}
        <HiBubble label={t('hi.title')} />
        <div className="ts-beside">
          <HelloLine />
          {(people?.here ?? 0) >= 5 && <HereNow label={t('hi.here', { ns: 'chat', count: people.here })} />}
        </div>
        {!searching && (<>
          <button type="button" className="v3-round" aria-label={t('hiHub.search')} onClick={() => { setSearching(true); track('hi_search_opened', { platform: 'web' }) }}>
            <Icon name="search-outline" size={20} />
          </button>
        </>)}
      </div>
      <div className="hi-body">
        {!account && <p className="hi-guest">{t('hiHub.guestLine', { name: guestName })}</p>}
        {searching && (
          <div className="hi-search-row">
            <label className="mb-search"><Icon name="search-outline" size={18} />
              <input autoFocus value={query} onChange={e => setQuery(e.target.value)} onKeyDown={e => { if (e.key === 'Escape') closeSearch() }}
                     placeholder={t('hiHub.search')} aria-label={t('hiHub.search')} />
              {query && <button type="button" className="mb-clear" onClick={() => setQuery('')} aria-label={tm('clearSearch')}><Icon name="close-circle" size={18} /></button>}
            </label>
            <button type="button" className="hi-cancel" onClick={closeSearch}>{t('cancel')}</button>
          </div>
        )}
        {!searching && (
          <div className="chat-scope" role="tablist">
            {['chats', 'people'].map(k => (
              <button key={k} type="button" role="tab" aria-selected={view === k} className={`chat-scope-btn${view === k ? ' chat-scope-btn--on' : ''}`} onClick={() => setView(k)}>
                <span className="chat-scope-label">{k === 'chats' ? t('hiHub.chats') : t('hiHub.peopleTab')}</span>
                {k === 'chats' && counts.count > 0 && <span className="chat-scope-badge">{counts.count > 99 ? '99+' : counts.count}</span>}
                {k === 'people' && view === 'chats' && hasNewPeople(counts) && <span className="hi-new-dot" aria-hidden="true" />}
              </button>
            ))}
          </div>
        )}

        {searching ? ((
          <HiSearch onPick={setQuery} query={query} hub={hub} account={account} t={t} tm={tm} onOpenChannel={onOpenChannel} onOpenPlan={onOpenPlan} onOpenDm={onOpenDm}
                    onOpenProfile={onOpenProfile} onNeedAccount={onNeedAccount} />
        )) : view === 'people' ? (
          <MembersScreen key={peopleScope} embedded account={account}
                         scope={peopleScope === 'world' ? { scope: 'world' } : { scope: 'city', cityId: city?.channelId, name: city?.name, country: city?.country }}
                         onOpenProfile={(id, name) => { track('profile_from_people', { source: 'hi_people', platform: 'web' }); onOpenProfile(id, name) }}
                         onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} onPickCity={onPickCity}
                         top={city?.channelId ? (
                           <div className="chat-scope hi-scope" role="tablist">
                             <button type="button" role="tab" aria-selected={peopleScope === 'city'} className={`chat-scope-btn${peopleScope === 'city' ? ' chat-scope-btn--on' : ''}`}
                                     onClick={() => { setPeopleScope('city'); track('hi_people_scope', { scope: 'city', platform: 'web' }) }}>
                               <CityFlag country={city.country} /><span className="chat-scope-label">{people?.cityMembers != null ? `${cityName} · ${people.cityMembers}` : cityName}</span>
                               {newPeopleIn(counts, 'city') > 0 && <span className="chat-scope-badge">+{peopleCount(newPeopleIn(counts, 'city'))}</span>}
                             </button>
                             <button type="button" role="tab" aria-selected={peopleScope === 'world'} className={`chat-scope-btn${peopleScope === 'world' ? ' chat-scope-btn--on' : ''}`}
                                     onClick={() => { setPeopleScope('world'); track('hi_people_scope', { scope: 'world', platform: 'web' }) }}>
                               <Icon name="globe-outline" size={16} /><span className="chat-scope-label">{people ? `${t('scope.world')} · ${people.worldMembers}` : t('scope.world')}</span>
                               {newPeopleIn(counts, 'world') > 0 && <span className="hi-new-dot" aria-hidden="true" />}
                             </button>
                           </div>
                         ) : null} />
        ) : hub ? chats : failed ? (
          <div className="mb-empty"><b>{tm('errorTitle')}</b><p>{tm('errorBody')}</p><button type="button" className="btn-secondary" onClick={load}>{tm('retry')}</button></div>
        ) : (
          // First open with nothing kept: the screen's shape (the question card, then chat rows).
          <div className="mb-list hi-skeleton" aria-hidden="true">
            <div className="mb-skeleton hi-skel-card" />
            {[0, 1, 2, 3, 4].map(i => <div key={i} className="hi-skel-row"><span className="hi-skel-avatar" /><span className="hi-skel-lines"><span /><span /></span></div>)}
          </div>
        )}
      </div>
    </div>
  )
}

/** Say hi to someone (Chats v2): New chat, then people only (DM partners, my city, the world), names on one line. */
function PeopleRow({ people, t, onNew, onPerson }) {
  return (
    <div className="hi-bubbles hi-people" role="list">
      <button type="button" role="listitem" className="hi-person" aria-label={t('hiHub.newMessageA11y')} onClick={onNew}>
        <span className="hi-person-face hi-person-new"><Icon name="add" size={24} /></span>
        <span className="hi-person-name hi-person-name--new">{t('hiHub.newChat')}</span>
      </button>
      {people.map(p => (
        <button key={p.id} type="button" role="listitem" className="hi-person" aria-label={t('hiHub.messageA11y', { name: p.name ?? '' })} onClick={() => onPerson(p)}>
          <span className="hi-person-face"><MemberAvatar photo={p.photoUrl} name={p.name ?? ''} size={52} />
            {p.country && <span className="flag-badge flag-badge--sm"><CityFlag country={p.country} size={16} /></span>}</span>
          <span className="hi-person-name">{p.name}</span>
        </button>
      ))}
    </div>
  )
}

/** Today's questions: one bar per chat that has one (city, then World); the bar and its button do the same. */
function QuestionBars({ channels, t, onOpen, guestId }) {
  const withQ = channels.filter(c => c.question)
  // The bars are on screen (2026-12-23): each question "seen" in the Hi bar, once per day (lib/questionEvents).
  const seenKey = withQ.map(c => c.question.id).join(',')
  useEffect(() => { withQ.forEach(c => questionSeen(c.question.id, 'hi_bar', guestId)) }, [seenKey]) // eslint-disable-line react-hooks/exhaustive-deps
  if (!withQ.length) return null
  return (
    <div className="hi-qbars">
      {withQ.map(c => {
        const world = c.kind === 'world'
        const place = world ? t('scope.world') : shortCityName(c.name ?? '')
        const action = c.question.mine ? 'see_answers' : 'answer'   // the same rule as before
        const label = c.question.mine ? t('hiHub.answersBtn') : t('hiHub.answer')
        return (
          <button key={c.id} type="button" className={`hi-qbar${world ? ' hi-qbar--world' : ''}`} aria-label={c.question.text} onClick={() => onOpen(c, action)}>
            <span className="hi-qbar-icon" aria-hidden="true">{world ? <Icon name="globe-outline" size={18} /> : <CityFlag country={c.country} size={18} />}</span>
            <span className="hi-qbar-body" aria-hidden="true">
              <small>{t('hiHub.todaysQuestion', { place })}</small>
              <b>{c.question.text}</b>
            </span>
            <span className="hi-qbar-btn" aria-hidden="true">{label}</span>
          </button>
        )
      })}
    </div>
  )
}

/**
 * A group chat pinned on top of Conversations. With new messages (2026-12-26, docs/mockups/hi-new-messages.html): an
 * edge in the group's colour, the latest message in bold, its time in that colour with the unread count under it,
 * and who wrote since my last visit in place of "{n} people". Quiet otherwise.
 */
function GroupRow({ c, t, lang, onOpen }) {
  const world = c.kind === 'world'
  const title = world ? t('hiHub.worldChat') : t('hiHub.cityChat', { city: shortCityName(c.name ?? '') })
  const people = t('hiHub.peopleCount', { count: c.members ?? 0 })
  const latest = c.latest !== undefined ? c.latest : (c.line?.kind === 'latest' ? { nickname: c.line.nickname, text: c.line.text } : null)
  const join = !latest || c.opened === false
  const text = latest ? (latest.image ? t('hiHub.photo') : latest.text) : ''
  const fresh = !c.muted && c.unread > 0
  const writers = fresh && c.writers?.list?.length ? c.writers : null
  const wrote = writers ? writersLine(writers, t) : null
  const state = c.muted ? t('hiHub.muted') : fresh ? t('hiHub.unreadA11y', { count: c.unread }) : null
  return (
    <button type="button" className={`hi-row hi-group${world ? ' hi-group--world' : ''}${fresh ? ' is-new' : ''}`} onClick={onOpen}
            aria-label={[t('hiHub.groupA11y', { name: title }), join ? t('hiHub.tapToJoin') : `${latest.nickname}: ${text}`, wrote ?? people, state,
                         !c.muted && c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : null].filter(Boolean).join(', ')}>
      <span className="hi-group-icon" aria-hidden="true">{world ? <Icon name="globe-outline" size={24} /> : <CityFlag country={c.country} size={26} />}</span>
      <span className="hi-row-body" aria-hidden="true">
        <span className="hi-group-head"><b>{title}</b><em className="hi-group-pill">{t('hiHub.groupTag')}</em></span>
        {join ? <small className="hi-group-sub">{t('hiHub.tapToJoin')}</small>
          : <small className="hi-group-sub"><b className="hi-group-nick">{`${latest.nickname}:`}</b> <span className={fresh ? 'hi-group-text is-new' : 'hi-group-text'}>{text}</span></small>}
        {writers ? (
          <span className="hi-writers">
            <span className="hi-faces">{writers.list.slice(0, 3).map(w => <span key={w.id} className="hi-face"><MemberAvatar photo={w.photoUrl} name={w.name} size={24} /></span>)}</span>
            <span className="hi-wrote">{wrote}</span>
          </span>
        ) : <small className="hi-group-people">{people}</small>}
      </span>
      <span className="hi-group-meta" aria-hidden="true">
        {latest?.at ? <small className="hi-group-time">{hiTime(latest.at, t, lang)}</small> : null}
        {c.muted ? <Icon name="notifications-off-outline" size={18} /> : fresh ? <em className="hi-group-count">{c.unread > 99 ? '99+' : c.unread}</em> : null}
      </span>
    </button>
  )
}

/** "kitty_3, maikaso and azu wrote" / "kitty_3 and 4 others wrote". */
function writersLine(w, t) {
  const n = w.list.map(x => x.name)
  if (w.total > 3 || n.length === 0) return t('hiHub.wroteMany', { a: n[0] ?? '', count: Math.max(1, w.total - 1) })
  if (n.length === 1) return t('hiHub.wroteOne', { a: n[0] })
  if (n.length === 2) return t('hiHub.wroteTwo', { a: n[0], b: n[1] })
  return t('hiHub.wroteThree', { a: n[0], b: n[1], c: n[2] })
}

/** Closed reply cards: the newest one closed, by time (this browser). */
const CARD_KEY = 'hi.replyCard.closedAt.v1'
function cardClosedAt() { try { return Number(localStorage.getItem(CARD_KEY) || 0) } catch { return 0 } }

/**
 * Someone replied to me or mentioned me in my city or World chat (2026-12-26, panel 2): one card, the newest. It goes
 * once the message is read (the server stops sending it) or when I close it.
 */
function ReplyCard({ card, chat, country, t, lang, onReply, onOpen, onMore }) {
  const [closed, setClosed] = useState(() => cardClosedAt() >= card.at)
  useEffect(() => { if (!closed) track('hi_reply_card_shown', { kind: card.kind, scope: card.scope, more: card.more, platform: 'web' }) }, []) // eslint-disable-line react-hooks/exhaustive-deps
  if (closed) return null
  const world = card.scope === 'world'
  const close = () => {
    track('hi_reply_card_closed', { kind: card.kind, scope: card.scope, platform: 'web' })
    try { localStorage.setItem(CARD_KEY, String(card.at)) } catch { /* private mode */ }
    setClosed(true)
  }
  return (
    <div className={`hi-reply${world ? ' hi-reply--world' : ''}`}>
      <div className="hi-reply-head">
        <span className="hi-reply-icon" aria-hidden="true">{world ? <Icon name="globe-outline" size={17} /> : <CityFlag country={country} size={18} />}</span>
        <b>{t(card.kind === 'reply' ? 'hiHub.repliedToYou' : 'hiHub.mentionedYou', { name: card.from.name, chat })}</b>
        <button type="button" className="hi-reply-close" aria-label={t('hiHub.cardClose')} onClick={close}><Icon name="close" size={20} /></button>
      </div>
      <div className="hi-reply-msg">
        <MemberAvatar photo={card.from.photoUrl} name={card.from.name} size={36} />
        <div className="hi-reply-body">
          <div className="hi-reply-who"><b>{card.from.name}</b>{card.from.country ? <CityFlag country={card.from.country} size={13} /> : null}<small>{hiTime(card.at, t, lang)}</small></div>
          <div className="hi-reply-bubble">{card.image ? t('hiHub.photo') : card.text}</div>
        </div>
      </div>
      <div className="hi-reply-actions">
        <button type="button" className="hi-reply-btn" onClick={onReply}>{t('hiHub.cardReply')}</button>
        <button type="button" className="hi-reply-btn hi-reply-btn--outline" onClick={onOpen}>{t('hiHub.cardOpen')}</button>
      </div>
      {card.more > 0 && <button type="button" className="hi-reply-more" onClick={onMore}>{t('hiHub.cardMore', { count: card.more })}</button>}
    </div>
  )
}

function RepeatTile() {
  return <span className="hi-tile" aria-hidden="true"><span className="hi-tile-body hi-tile-full"><Icon name="repeat-outline" size={22} /></span></span>
}

function DateTile({ at, lang }) {
  if (!at) return <span className="hi-tile"><span className="hi-tile-body"><Icon name="calendar-outline" size={20} /></span></span>
  const d = new Date(at * 1000)
  return (
    <span className="hi-tile" aria-hidden="true">
      <span className="hi-tile-day">{d.toLocaleDateString(lang, { weekday: 'short' }).replace('.', '')}</span>
      <span className="hi-tile-body">{d.getDate()}</span>
    </span>
  )
}

function Meta({ at, unread, muted, t, lang, tone }) {
  return (
    <span className={`hi-meta${tone && unread > 0 ? ' is-new' : ''}`}>
      {at ? <small>{hiTime(at, t, lang)}</small> : null}
      {muted ? <Icon name="notifications-off-outline" size={14} /> : unread > 0 ? <em className="hi-count">{unread > 99 ? '99+' : unread}</em> : null}
    </span>
  )
}

/** Hi's one search: people (handle, name, city) and my conversations, grouped by type. */
let recentSearches = []   // this session's searches, newest first, 5 at most (critique fix 7)

function HiSearch({ query, hub, account, t, tm, onOpenChannel, onOpenPlan, onOpenDm, onOpenProfile, onNeedAccount, onPick }) {
  const [people, setPeople] = useState(null)
  const q = query.trim()
  useEffect(() => {
    if (!q) return undefined
    let gone = false
    const id = setTimeout(() => {
      fetchMembers({ scope: 'world' }, { q }).then(r => { if (!gone) setPeople(r.members.slice(0, 20)) }).catch(() => { if (!gone) setPeople([]) })
      track('hi_search', { length: q.length, platform: 'web' })
      if (q.length >= 2) recentSearches = [q, ...recentSearches.filter(r => r.toLowerCase() !== q.toLowerCase())].slice(0, 5)
    }, 250)
    return () => { gone = true; clearTimeout(id) }
  }, [q])
  const n = norm(q)
  const channels = (hub?.channels ?? []).filter(c => norm(c.kind === 'world' ? t('scope.world') : c.name).includes(n))
  const plans = (hub?.plans ?? []).filter(p => norm(p.title).includes(n))
  const dms = (hub?.dms ?? []).filter(d => norm(d.name).includes(n))
  const convs = channels.length + plans.length + dms.length
  // One result per person (fix 7): someone I already talk to shows under Conversations only.
  const dmIds = new Set(dms.map(d => d.userId))
  const others = (people ?? []).filter(m => !dmIds.has(m.id))
  // Nothing typed yet (fix 7): recent searches and the people here now, never a blank screen.
  if (!q) {
    const here = hub?.people?.suggest ?? []
    return (
      <div className="hi-stack">
        {recentSearches.length > 0 && (<>
          <h3 className="hi-sec">{t('hiHub.recent')}</h3>
          <div className="hi-card">
            {recentSearches.map(r => (
              <button type="button" key={r} className="hi-row" onClick={() => { track('hi_search_recent', { platform: 'web' }); onPick(r) }}>
                <Icon name="time-outline" size={20} /><b>{r}</b>
              </button>
            ))}
          </div>
        </>)}
        {here.length > 0 && (<>
          <h3 className="hi-sec">{tm('hereNow')}</h3>
          <div className="mb-list">
            {here.map(m => <MemberRow key={m.id} member={m} account={account} source="here_now" onOpen={u => onOpenProfile(u.id, u.displayName)}
                                       onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />)}
          </div>
        </>)}
      </div>
    )
  }
  return (
    <div className="hi-stack">
      {convs > 0 && (<>
        <h3 className="hi-sec">{t('hiHub.conversations')}</h3>
        <div className="hi-card">
          {channels.map(c => (
            <button type="button" key={c.id} className="hi-row" onClick={() => onOpenChannel(c.kind)}>
              {c.kind === 'world' ? <Icon name="globe-outline" size={20} /> : <CityFlag country={c.country} size={18} />}
              <b>{c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '')}</b>
            </button>
          ))}
          {plans.map(p => <button type="button" key={p.channelId} className="hi-row" onClick={() => onOpenPlan(p)}><Icon name="calendar-outline" size={20} /><b>{p.title}</b></button>)}
          {dms.map(d => <button type="button" key={d.conversationId} className="hi-row" onClick={() => onOpenDm(d.userId)}><MemberAvatar photo={d.photoUrl} name={d.name} size={28} /><b>{d.name}</b></button>)}
        </div>
      </>)}
      {!(people?.length && !others.length) && <h3 className="hi-sec">{t('hiHub.peopleTab')}</h3>}
      {people?.length && !others.length ? null : people === null ? <div className="mb-skeleton" aria-hidden="true" />
        : others.length ? (
          <div className="mb-list">
            {others.map(m => <MemberRow key={m.id} member={m} world account={account} onOpen={u => onOpenProfile(u.id, u.displayName)}
                                        onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />)}
          </div>
        ) : <p className="mb-empty">{convs ? t('hiHub.noPeople') : t('hiHub.noResults', { q })}</p>}
    </div>
  )
}
