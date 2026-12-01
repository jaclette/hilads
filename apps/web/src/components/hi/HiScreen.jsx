import { useCallback, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchHiHub, fetchMembers } from '../../api'
import { track } from '../../lib/analytics'
import { refreshHi, useHiCounts } from '../../lib/hiCounts'
import { shortCityName } from '../../i18n/cityName'
import { CityFlag } from '../CityName'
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

  const chats = hub && (
    <div className="hi-stack">
      {(people.here > 0 || people.new > 0) && (
        <button type="button" className="hi-people-row" onClick={() => setView('people')}>
          <span className="hi-faces" aria-hidden="true">{people.avatars.map(a => <MemberAvatar key={a.id} photo={a.photoUrl} name={a.name} size={26} />)}</span>
          <b>{[people.here > 0 ? tm('hereCount', { count: people.here }) : null, people.new > 0 ? t('hiHub.newCount', { count: people.new }) : null].filter(Boolean).join(' · ')}</b>
          <span className="hi-link">{t('hiHub.people')} <Icon name="chevron-forward" size={14} /></span>
        </button>
      )}

      <h3 className="hi-sec">{t('hiHub.channels')}</h3>
      {hub.channels.map(c => {
        const name = c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '')
        return (
          <button type="button" key={c.id} className="hi-card hi-channel" onClick={() => { track(c.kind === 'world' ? 'hi_world_opened' : 'hi_city_opened', { source: 'hi', platform: 'web' }); onOpenChannel(c.kind) }}
                  aria-label={[name, tm('hereCount', { count: c.here }), c.muted ? t('hiHub.muted') : c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : c.unread > 0 ? t('hiHub.newMessages') : null].filter(Boolean).join(', ')}>
            <span className="hi-channel-top">
              {c.kind === 'world' ? <Icon name="globe-outline" size={20} /> : <CityFlag country={c.country} size={18} />}
              <b>{name}</b>
              {c.muted && <Icon name="notifications-off-outline" size={16} />}
              <span className="hi-grow" />
              {!c.muted && (c.mentions > 0 ? <span className="hi-mention">{t('hiHub.mentions', { count: c.mentions })}</span> : c.unread > 0 ? <span className="hi-dot" /> : null)}
            </span>
            <small className="hi-here">{c.here > 0 && <i className="mb-live-dot" />}{tm('hereCount', { count: c.here })}</small>
            {c.line && (
              <span className="hi-line">
                <small>{c.line.kind === 'question' ? t('hiHub.question') : t('hiHub.latest')}</small>
                <span>{c.line.kind === 'latest' ? `${c.line.nickname}: ${c.line.text}` : c.line.text}</span>
              </span>
            )}
          </button>
        )
      })}

      {hub.plans.length > 0 ? (<>
        <h3 className="hi-sec">{t('hiHub.plans')}</h3>
        <div className="hi-card">
          {hub.plans.map(p => (
            <button type="button" key={p.channelId} className="hi-row" onClick={() => onOpenPlan(p)}>
              <span className="hi-plan-icon"><Icon name="calendar-outline" size={20} /></span>
              <span className="hi-row-body">
                <b className={p.unread > 0 && !p.muted ? 'is-unread' : ''}>{[p.title, planWhen(p.startsAt, lang)].filter(Boolean).join(' · ')}</b>
                <small>{p.last ? `${p.last.nickname}: ${p.last.image ? t('hiHub.photo') : p.last.content}` : t('hiHub.noMessage')}</small>
              </span>
              <Meta at={p.last?.at} unread={p.muted ? 0 : p.unread} muted={p.muted} t={t} lang={lang} />
            </button>
          ))}
        </div>
      </>) : hub.nearby.length > 0 ? (<>
        <h3 className="hi-sec">{t('hiHub.plansNear')}</h3>
        <div className="hi-card">
          {hub.nearby.map(p => (
            <div key={p.channelId} className="hi-row">
              <button type="button" className="hi-row-open" onClick={() => onOpenPlan(p)}>
                <span className="hi-plan-icon"><Icon name="calendar-outline" size={20} /></span>
                <span className="hi-row-body">
                  <b>{[p.title, planWhen(p.startsAt, lang)].filter(Boolean).join(' · ')}</b>
                  <small>{[t('hiHub.going', { count: p.going }), p.place].filter(Boolean).join(' · ')}</small>
                </span>
              </button>
              <button type="button" className="hi-join" onClick={() => onJoinPlan(p)}>{t('hiHub.join')}</button>
            </div>
          ))}
        </div>
      </>) : null}

      <h3 className="hi-sec">{t('hiHub.dms')}</h3>
      {!account ? (
        <div className="hi-card hi-gate">
          <b>{t('hiHub.guestDmTitle')}</b>
          <p>{t('hiHub.guestDmBody')}</p>
          <button type="button" className="btn-primary" onClick={() => { track('hi_signup_card', { reason: 'dm', platform: 'web' }); onNeedAccount('send_dm') }}>{t('hiHub.createAccount')}</button>
        </div>
      ) : hub.dms.length === 0 && hub.waves.length === 0 ? (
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
      ) : (
        <div className="hi-card">
          {hub.waves.map(w => (
            <div key={`w${w.userId}`} className="hi-row">
              <button type="button" className="hi-row-open" onClick={() => onOpenProfile(w.userId, w.name)}>
                <MemberAvatar photo={w.photoUrl} name={w.name} />
                <span className="hi-row-body"><b>{w.name}</b><small>{t('hiHub.wavedAtYou')}</small></span>
              </button>
              <WaveButton user={{ id: w.userId, displayName: w.name }} initial="received" source="members" account={account}
                          onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />
            </div>
          ))}
          {hub.dms.map(d => (
            <button type="button" key={d.conversationId} className="hi-row" onClick={() => { track('dm_opened', { source: 'hi', platform: 'web' }); onOpenDm(d.userId) }}>
              <span className="mb-row-face"><MemberAvatar photo={d.photoUrl} name={d.name} />{d.online && <i className="mb-online" />}</span>
              <span className="hi-row-body">
                <b className={d.unread > 0 && !d.muted ? 'is-unread' : ''}>{d.name}</b>
                <small>{d.last ? (d.last.mine ? t('hiHub.you', { text: d.last.content }) : d.last.content) : t('hiHub.noMessage')}</small>
              </span>
              <Meta at={d.last?.at} unread={d.muted ? 0 : d.unread} muted={d.muted} t={t} lang={lang} />
            </button>
          ))}
        </div>
      )}
    </div>
  )

  return (
    <div className="full-page hi-screen">
      <div className="page-header">
        <BackButton onClick={onBack} />
        <span className="page-title">{t('hi.title')}</span>
        <span className="hi-grow" />
        {!searching && (<>
          <button type="button" className="v3-round" aria-label={t('hiHub.compose')} onClick={() => { setView('people'); track('hi_compose', { platform: 'web' }) }}>
            <Icon name="create-outline" size={20} />
          </button>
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

        {searching ? (query ? (
          <HiSearch query={query} hub={hub} account={account} t={t} tm={tm} onOpenChannel={onOpenChannel} onOpenPlan={onOpenPlan} onOpenDm={onOpenDm}
                    onOpenProfile={onOpenProfile} onNeedAccount={onNeedAccount} />
        ) : null) : view === 'people' ? (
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

function Meta({ at, unread, muted, t, lang }) {
  return (
    <span className="hi-meta">
      {at ? <small>{hiTime(at, t, lang)}</small> : null}
      {muted ? <Icon name="notifications-off-outline" size={14} /> : unread > 0 ? <em className="hi-count">{unread > 99 ? '99+' : unread}</em> : null}
    </span>
  )
}

/** Hi's one search: people (handle, name, city) and my conversations, grouped by type. */
function HiSearch({ query, hub, account, t, tm, onOpenChannel, onOpenPlan, onOpenDm, onOpenProfile, onNeedAccount }) {
  const [people, setPeople] = useState(null)
  const q = query.trim()
  useEffect(() => {
    if (!q) return undefined
    let gone = false
    const id = setTimeout(() => {
      fetchMembers({ scope: 'world' }, { q }).then(r => { if (!gone) setPeople(r.members.slice(0, 20)) }).catch(() => { if (!gone) setPeople([]) })
      track('hi_search', { length: q.length, platform: 'web' })
    }, 250)
    return () => { gone = true; clearTimeout(id) }
  }, [q])
  const n = norm(q)
  const channels = (hub?.channels ?? []).filter(c => norm(c.kind === 'world' ? t('scope.world') : c.name).includes(n))
  const plans = (hub?.plans ?? []).filter(p => norm(p.title).includes(n))
  const dms = (hub?.dms ?? []).filter(d => norm(d.name).includes(n))
  const convs = channels.length + plans.length + dms.length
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
      <h3 className="hi-sec">{t('hiHub.peopleTab')}</h3>
      {people === null ? <div className="mb-skeleton" aria-hidden="true" />
        : people.length ? (
          <div className="mb-list">
            {people.map(m => <MemberRow key={m.id} member={m} world account={account} onOpen={u => onOpenProfile(u.id, u.displayName)}
                                        onNeedAccount={() => onNeedAccount('wave')} onOpenChat={u => onOpenDm(u.id)} />)}
          </div>
        ) : <p className="mb-empty">{convs ? t('hiHub.noPeople') : t('hiHub.noResults', { q })}</p>}
    </div>
  )
}
