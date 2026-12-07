import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchHiHub, fetchMembers } from '../../api'
import { track } from '../../lib/analytics'
import { shareLink } from '../../lib/shareLink'
import { refreshHi, useHiCounts } from '../../lib/hiCounts'
import { shortCityName } from '../../i18n/cityName'
import { CityFlag } from '../CityName'
import BackButton from '../BackButton'
import Icon from '../Icon'
import { markNewOpened, openedNew } from '../../lib/openedNew'
import { breakableHandle } from '../../lib/handleBreak'
import MembersScreen, { MemberAvatar, MemberRow, WaveButton } from '../MembersScreen'

/**
 * Hi (web parity of apps/mobile/app/hi.tsx, docs/mockups/hilads_hi_hub_mockup.html): one place for
 * conversations and people, from the header icon on every tab. Back, the title, compose (→ People),
 * one search bar, Chats | People. The view is remembered for the session and opens on Chats whenever
 * something is unread. Every count and name comes from GET /hi.
 */
let lastView = 'chats'
let lastCard = 'city'   // the question card shown last this session (my city first)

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
  onOpenDm, onOpenProfile, onNeedAccount, onPickCity }) {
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
  const [hub, setHub] = useState(null)
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    return fetchHiHub(account ? null : guestId, city?.channelId).then(setHub).catch(() => setFailed(true))
  }, [account, guestId, city?.channelId])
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

  // Something waits for me in Conversations: the question card shrinks so it shows (critique fix 1).
  const waiting = convs.some(c => c.kind === 'wave' || (c.kind === 'plan' ? c.plan.unread > 0 && !c.plan.muted : c.dm.unread > 0 && !c.dm.muted))

  const chats = hub && (
    <div className="hi-stack">
      <HiBubbles hub={hub} t={t} tm={tm}
                 onNew={() => { track('hi_bubble_tap', { type: 'new', platform: 'web' }); if (!account) { onNeedAccount('send_dm'); return } setView('people') }}
                 onChannel={c => { track('hi_bubble_tap', { type: c.kind, platform: 'web' }); track(c.kind === 'world' ? 'hi_world_opened' : 'hi_city_opened', { source: 'hi', platform: 'web' }); onOpenChannel(c.kind) }}
                 onPerson={b => { track('hi_bubble_tap', { type: 'person', here: b.here, platform: 'web' }); if (!account) { onNeedAccount('wave'); return } if (!b.here && hub.people.bubbles?.fresh) markNewOpened(b.id); onOpenProfile(b.id, b.name) }}
                 onMoreNew={n => { track('hi_bubble_tap', { type: 'more_new', count: n, platform: 'web' }); setPeopleScope('world'); setView('people') }}
                 onSeeAll={() => { track('hi_bubble_tap', { type: 'see_all', platform: 'web' }); setView('people') }} />

      <HiQuestionCard channels={hub.channels} t={t} waiting={waiting} account={account}
                      onOpen={(c, action) => {
                        track('hi_question_answer_tap', { scope: c.kind, state: action, platform: 'web' })
                        onOpenChannel(c.kind, c.question && action !== 'open_chat' ? { id: c.question.id, answer: action === 'answer' } : null)
                      }} />

      {convs.length > 0 && (<>
        <h3 className="hi-sec">{t('hiHub.conversations')}</h3>
        <div className="hi-card">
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
              <Meta at={c.dm.last?.at} unread={c.dm.muted ? 0 : c.dm.unread} muted={c.dm.muted} t={t} lang={lang} />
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
      </>)}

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
        <h3 className="hi-sec">{t('hiHub.conversations')}</h3>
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
        <span className="page-title">{t('hi.title')}</span>
        <span className="hi-grow" />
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
                             </button>
                             <button type="button" role="tab" aria-selected={peopleScope === 'world'} className={`chat-scope-btn${peopleScope === 'world' ? ' chat-scope-btn--on' : ''}`}
                                     onClick={() => { setPeopleScope('world'); track('hi_people_scope', { scope: 'world', platform: 'web' }) }}>
                               <Icon name="globe-outline" size={16} /><span className="chat-scope-label">{people ? `${t('scope.world')} · ${people.worldMembers}` : t('scope.world')}</span>
                             </button>
                           </div>
                         ) : null} />
        ) : hub ? chats : failed ? (
          <div className="mb-empty"><b>{tm('errorTitle')}</b><p>{tm('errorBody')}</p><button type="button" className="btn-secondary" onClick={load}>{tm('retry')}</button></div>
        ) : (
          <div className="mb-list">{[0, 1, 2].map(i => <div key={i} className="mb-skeleton" aria-hidden="true" />)}</div>
        )}
      </div>
    </div>
  )
}

/**
 * The bubbles row (docs/mockups/hilads_hi_screen_v2_mockup.html, option B): New, my city, World, then people here now
 * (green dot), then the new players from every city (2026-12-07: my city first, newest first, the ones I opened in this
 * browser or welcomed after the others without NEW; 8 at most, then "+N new" to People › World). Every person carries the
 * flag of their current city's country. An older server (no 'fresh'): its own list, unchanged.
 */
function HiBubbles({ hub, t, tm, onNew, onChannel, onPerson, onSeeAll, onMoreNew }) {
  const b = hub.people.bubbles ?? {}
  const freshAll = b.fresh
  const people = freshAll ? (b.list ?? []).filter(p => p.here) : b.list ?? []
  const hereIds = new Set(people.map(p => p.id))
  const opened = openedNew()
  const ordered = (freshAll ?? []).filter(f => !hereIds.has(f.id)).map(f => ({ ...f, seen: f.welcomed || !!opened[f.id] }))
  const all = [...ordered.filter(f => !f.seen), ...ordered.filter(f => f.seen)]
  const fresh = freshAll ? all.slice(0, b.freshMax ?? 8) : []
  const freshMore = freshAll ? Math.max(0, Math.max(b.freshTotal ?? 0, all.length) - fresh.length - (freshAll.length - ordered.length)) : 0
  return (
    <div className="hi-bubbles" role="list">
      <button type="button" role="listitem" className="hi-bubble" aria-label={t('hiHub.newMessageA11y')} onClick={onNew}>
        <span className="hi-bubble-face hi-bubble-plain"><Icon name="add" size={28} /></span>
        <span className="hi-bubble-label">{t('hiHub.new')}</span>
      </button>
      {hub.channels.map(c => {
        const world = c.kind === 'world'
        const name = world ? t('scope.world') : shortCityName(c.name ?? '')
        const a11y = [t('hiHub.chatA11y', { name }), c.muted ? t('hiHub.muted') : c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : c.unread > 0 ? t('hiHub.newMessages') : null].filter(Boolean).join(', ')
        return (
          <button key={c.id} type="button" role="listitem" className="hi-bubble" aria-label={a11y} onClick={() => onChannel(c)}>
            <span className={`hi-bubble-face hi-bubble-ring${world ? ' hi-bubble-ring--world' : ''}`}>
              <span className="hi-bubble-inner">{world ? <Icon name="globe-outline" size={26} /> : <CityFlag country={c.country} size={26} />}</span>
              {!c.muted && (c.mentions > 0 ? <em className="hi-bubble-count">{c.mentions > 9 ? '9+' : c.mentions}</em> : c.unread > 0 ? <i className="hi-bubble-dot" /> : null)}
            </span>
            <span className="hi-bubble-label">{name}</span>
          </button>
        )
      })}
      {people.map(p => (
        <button key={p.id} type="button" role="listitem" className="hi-bubble" onClick={() => onPerson(p)}
                aria-label={p.here ? tm('hereA11y', { name: p.name }) : t('hiHub.newA11y', { name: p.name })}>
          <span className="hi-bubble-face">
            <MemberAvatar photo={p.photoUrl} name={p.name} size={60} />
            {p.country && <span className="flag-badge"><CityFlag country={p.country} size={18} /></span>}
            {p.here ? <i className="hi-bubble-online" /> : <em className="hi-bubble-new">{tm('newTag')}</em>}
          </span>
          <span className="hi-bubble-label">{breakableHandle(p.name)}</span>
        </button>
      ))}
      {fresh.map(p => (
        <button key={`new-${p.id}`} type="button" role="listitem" className="hi-bubble" onClick={() => onPerson({ ...p, here: false, new: true })}
                aria-label={t('hiHub.newA11y', { name: p.name })}>
          <span className="hi-bubble-face">
            <MemberAvatar photo={p.photoUrl} name={p.name} size={60} />
            {p.country && <span className="flag-badge"><CityFlag country={p.country} size={18} /></span>}
            {!p.seen && <em className="hi-bubble-new">{tm('newTag')}</em>}
          </span>
          <span className="hi-bubble-label">{breakableHandle(p.name)}</span>
        </button>
      ))}
      {freshMore > 0 && (
        <button type="button" role="listitem" className="hi-bubble" aria-label={t('hiHub.moreNewA11y', { count: freshMore })} onClick={() => onMoreNew(freshMore)}>
          <span className="hi-bubble-face hi-bubble-plain"><b className="hi-bubble-more">+{freshMore > 99 ? 99 : freshMore}</b></span>
          <span className="hi-bubble-label">{t('hiHub.moreNew', { count: freshMore })}</span>
        </button>
      )}
      {!freshAll && b.more && (
        <button type="button" role="listitem" className="hi-bubble" aria-label={t('hiHub.seeAll')} onClick={onSeeAll}>
          <span className="hi-bubble-face hi-bubble-plain"><Icon name="people-outline" size={24} /></span>
          <span className="hi-bubble-label">{t('hiHub.seeAll')}</span>
        </button>
      )}
    </div>
  )
}

/** One line, cut at a whole word. */
const wordCut = (text, max = 44) => {
  const v = (text || '').replace(/\s+/g, ' ').trim()
  if (v.length <= max) return v
  const cut = v.slice(0, max); const sp = cut.lastIndexOf(' ')
  return `${(sp > 12 ? cut.slice(0, sp) : cut).replace(/[,.;:!?-]+$/, '')}…`
}

/**
 * The card once I answered (2026-12-02, as the app): full size, the question smaller, a check mark, up to three real
 * answers as bubbles (World: flag, city and name; mine on the right in pale yellow), then "N cities answered" /
 * "N answers" + See answers, or, as the only answer so far, "First answer in <city> today" and Ask a friend.
 */
function Answered({ c, q, t, place, world, onOpen }) {
  const bubbles = q.sample?.length ? q.sample : [{ name: null, text: q.mine?.text ?? '', mine: true, city: null, country: null }]
  const alone = q.answers <= 1
  const ask = async () => {
    track('hi_question_ask_friend', { scope: c.kind, platform: 'web' })
    const path = !world && c.slug ? `/city/${c.slug}` : '/'
    await shareLink({ type: 'hi_question', path, text: t('hiHub.shareQuestion', { question: q.text }), source: 'hi_question' }).catch(() => {})
  }
  return (<>
    <span className="hi-q-check" role="img" aria-label={t('hiHub.answeredA11y')}><Icon name="checkmark" size={14} /></span>
    <h3 className="hi-q-text hi-q-text--small">{q.text}</h3>
    <div className="hi-q-bubbles">
      {bubbles.map((b, i) => {
        const head = [world ? b.city : null, b.mine ? t('hiHub.youLabel') : b.name].filter(Boolean).join(' · ')
        return (
          <button key={i} type="button" className={`hi-q-bubble${b.mine ? ' hi-q-bubble--mine' : ''}`} onClick={() => onOpen(c, 'see_answers')} aria-label={`${head}: ${b.text}`}>
            <small>{world && b.country ? <CityFlag country={b.country} size={12} /> : null}{head}</small>
            <span>{wordCut(b.text)}</span>
          </button>
        )
      })}
    </div>
    <span className="hi-q-fill" />
    {alone ? (
      <div className="hi-q-foot">
        <span className="hi-q-foot-text"><b>{world ? t('hiHub.firstAnswerWorld') : t('hiHub.firstAnswerCity', { city: place })}</b>
          <small>{world ? t('hiHub.whoElseWorld') : t('hiHub.whoElseCity')}</small></span>
        <button type="button" className="hi-q-btn hi-q-small-btn" onClick={ask}><Icon name="share-outline" size={16} />{t('hiHub.askFriend')}</button>
      </div>
    ) : (
      <div className="hi-q-foot">
        <span className="hi-q-foot-text"><b>{world ? t('hiHub.citiesAnswered', { count: q.cities ?? 1 }) : t('hiHub.answers', { count: q.answers })}</b></span>
        <button type="button" className="hi-q-btn hi-q-small-btn" onClick={() => onOpen(c, 'see_answers')}>{t('hiHub.seeAnswers')}</button>
      </div>
    )}
  </>)
}

/**
 * The question of the day (option B): one large card per chat (my city, World), swiped sideways (scroll snap), the
 * dots under it tappable too. The full question, one real answer and "+N", then Answer. I answered: my answer and
 * See answers. No question today: the chat's latest message and Open chat. Unread stays on the bubbles.
 */
function HiQuestionCard({ channels, t, onOpen, waiting, account }) {
  const ref = useRef(null)
  const start = Math.max(0, channels.findIndex(c => c.kind === lastCard))
  const [page, setPage] = useState(start)
  const pageRef = useRef(start)
  const reduced = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  useEffect(() => { const el = ref.current; if (el && start > 0) el.scrollLeft = start * el.clientWidth }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const settle = (i, via) => {
    if (i === pageRef.current || !channels[i]) return
    pageRef.current = i; setPage(i); lastCard = channels[i].kind
    track('hi_question_swipe', { to: channels[i].kind, via, platform: 'web' })
  }
  const onScroll = () => { const el = ref.current; if (el) settle(Math.round(el.scrollLeft / el.clientWidth), 'swipe') }
  const goTo = (i) => { const el = ref.current; if (!el) return; settle(i, 'dot'); el.scrollTo({ left: i * el.clientWidth, behavior: reduced ? 'auto' : 'smooth' }) }
  return (
    <div className="hi-q">
      <div className="hi-q-pager" ref={ref} onScroll={onScroll}>
        {channels.map(c => {
          const world = c.kind === 'world'
          const place = world ? t('scope.world') : shortCityName(c.name ?? '')
          const q = c.question ?? null
          const latest = !q && c.line?.kind === 'latest' ? c.line : null
          if (waiting) {
            // One line + its button (fix 1), both cards together: the conversations stay in view; it grows back once all is read.
            const text = q ? q.text : latest ? `${latest.nickname}: ${latest.text}` : t('hiHub.beFirst')
            const action = q ? (q.mine ? 'see_answers' : 'answer') : 'open_chat'
            const label = q ? (q.mine ? t('hiHub.seeAnswers') : t('hiHub.answer')) : t('hiHub.openChat')
            return (
              <section key={c.id} className={`hi-q-card hi-q-card--compact${world ? ' hi-q-card--world' : ''}`} aria-label={q ? t('hiHub.questionOf', { place }) : t('hiHub.chatA11y', { name: place })}>
                <span className="hi-q-compact-icon">{world ? <Icon name="globe-outline" size={18} /> : <CityFlag country={c.country} size={18} />}</span>
                <span className="hi-q-compact-text">{text}</span>
                <button type="button" className="hi-q-btn hi-q-compact-btn" onClick={() => onOpen(c, action)} aria-label={`${label}: ${text}`}>{label}</button>
              </section>
            )
          }
          return (
            <section key={c.id} className={`hi-q-card${world ? ' hi-q-card--world' : ''}`} aria-label={q ? t('hiHub.questionOf', { place }) : t('hiHub.chatA11y', { name: place })}>
              <span className="hi-q-mark" aria-hidden="true">?</span>
              <div className="hi-q-top">
                <span className="hi-q-pill">{world ? <Icon name="globe-outline" size={16} /> : <CityFlag country={c.country} size={16} />}
                  {q ? t('hiHub.questionOf', { place }) : t('hiHub.chatA11y', { name: place })}</span>
              </div>
              {q?.mine ? <Answered c={c} q={q} t={t} place={place} world={world} onOpen={onOpen} /> : q ? (<>
                <h3 className="hi-q-text">{q.text}</h3>
                {/* A quiet line under the question (2026-12-02): who answered and how many, or an invitation as plain text. */}
                <button type="button" className="hi-q-quiet" onClick={() => onOpen(c, q.answers > 0 ? 'preview' : 'answer')}>
                  {q.preview && <span className="hi-q-face"><MemberAvatar photo={q.preview.photoUrl} name={q.preview.name} size={24} /></span>}
                  <span>{q.answers > 0 ? t('hiHub.answersSoFar', { count: q.answers }) : t('hiHub.beFirst')}</span>
                </button>
                <span className="hi-q-fill" />
                {/* The web keeps a plain button (no slide). */}
                <button type="button" className="hi-q-btn hi-q-answer-btn" onClick={() => onOpen(c, 'answer')}
                        aria-label={account ? t('hiHub.answerA11y') : `${t('hiHub.answerA11y')}. ${t('hiHub.writeAnswerGuest')}`}>
                  {t('hiHub.answer')}<Icon name="arrow-forward" size={18} />
                </button>
              </>) : (<>
                {latest
                  ? <div className="hi-q-box"><small>{latest.nickname}</small><span className="hi-q-clamp3">{latest.text}</span></div>
                  : <div className="hi-q-box"><span>{t('hiHub.beFirst')}</span></div>}
                <span className="hi-q-fill" />
                <button type="button" className="hi-q-btn" onClick={() => onOpen(c, 'open_chat')}>{t('hiHub.openChat')}</button>
              </>)}
            </section>
          )
        })}
      </div>
      {channels.length > 1 && (
        <div className="hi-q-dots">
          {channels.map((c, i) => (
            <button key={c.id} type="button" className="hi-q-dot" aria-pressed={i === page} onClick={() => goTo(i)}
                    aria-label={t('hiHub.cardA11y', { name: c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '') })}><i /></button>
          ))}
        </div>
      )}
    </div>
  )
}

/** Weekday on a tangerine band, the day number under it: the next time a plan happens. */
/** A recurring plan's tile: the repeat icon (a date would read as a one-off). */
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

function Meta({ at, unread, muted, t, lang }) {
  return (
    <span className="hi-meta">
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
