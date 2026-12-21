import { useCallback, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import BackButton from '../BackButton'
import Icon from '../Icon'
import { CityFlag } from '../CityName'
import { MemberAvatar, WaveButton } from '../MembersScreen'
import { fetchProfileVisitors, savePrivacy } from '../../api'
import { track } from '../../lib/analytics'
import i18n from '../../i18n'

const DAY = 86400

/**
 * A visit's time (viewedAt, seconds; 2026-12-21, as the app): "now" under a minute, "5 min ago", "3 h ago" today,
 * "Yesterday 14:32", then the date ("Dec 18"; with the year when not this year).
 */
function when(ts) {
  const d = new Date(ts * 1000)
  const now = new Date()
  const day = x => Date.UTC(x.getFullYear(), x.getMonth(), x.getDate())
  const days = Math.round((day(now) - day(d)) / 86_400_000)
  const t = (k, o) => i18n.t(`time.${k}`, { ns: 'common', ...o })
  if (days === 1) return `${t('yesterday')} ${d.toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' })}`
  if (days >= 2) return d.toLocaleDateString(i18n.language, { month: 'short', day: 'numeric', ...(d.getFullYear() !== now.getFullYear() ? { year: 'numeric' } : {}) })
  const secs = Math.max(0, Math.floor(Date.now() / 1000 - ts))
  if (secs < 60) return t('nowShort')
  if (secs < 3600) return t('mAgo', { count: Math.floor(secs / 60) })
  return t('hAgo', { count: Math.floor(secs / 3600) })
}

function sectionOf(ts) {
  const start = new Date(); start.setHours(0, 0, 0, 0)
  const today = start.getTime() / 1000
  if (ts >= today) return 'today'
  if (ts >= today - 6 * DAY) return 'week'
  return 'earlier'
}

/**
 * Profile visitors (2026-12-20, as the app's /profile-visitors): the week's count, the visitors
 * by Today · Earlier this week · Earlier (NEW, flag, city, time; Wave or Message), the empty and
 * private states. Values from GET /me/profile-visitors (30 days kept, latest visit per person).
 */
export default function VisitorsScreen({ account, source = 'profile_row', onBack, onOpenProfile, onOpenChat, onGoToday, onAccountChange }) {
  const { t } = useTranslation('members', { keyPrefix: 'visitors' })
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(false)
  const [more, setMore] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    fetchProfileVisitors(0).then(setData).catch(() => setFailed(true))
  }, [])
  useEffect(() => { load(); track('profile_visitors_opened', { source, platform_surface: 'web' }) }, [load]) // eslint-disable-line react-hooks/exhaustive-deps

  const loadMore = () => {
    if (!data?.nextOffset || more) return
    setMore(true)
    fetchProfileVisitors(data.nextOffset)
      .then(d => setData(prev => ({ ...prev, items: [...prev.items, ...d.items], nextOffset: d.nextOffset })))
      .catch(() => {}).finally(() => setMore(false))
  }

  const turnOn = () => {
    onAccountChange?.({ ...account, showProfileViews: true })
    track('privacy_profile_views_changed', { on: true, source: 'visitors_screen', platform_surface: 'web' })
    savePrivacy({ showProfileViews: true }).then(load).catch(() => onAccountChange?.(account))
  }

  const groups = { today: [], week: [], earlier: [] }
  for (const v of data?.items ?? []) groups[sectionOf(v.viewedAt)].push(v)

  return (
    <div className="full-page dc-page">
      <div className="page-header">
        <BackButton onClick={onBack} />
        <span className="page-title">{t('title')}</span>
      </div>
      <div className="page-body dc-body pv-body">
        {failed ? (
          <button type="button" className="btn-secondary" onClick={load}>{i18n.t('retry', { ns: 'members' })}</button>
        ) : !data ? (
          <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
        ) : data.hidden ? (
          <div className="pv-state">
            <span className="pv-state-icon"><Icon name="eye-off-outline" size={28} /></span>
            <strong>{t('hiddenTitle')}</strong>
            <p className="dc-muted">{t('hiddenBody')}</p>
            <button type="button" className="btn-primary" onClick={turnOn}>{t('turnOn')}</button>
          </div>
        ) : data.items.length === 0 ? (
          <div className="pv-state">
            <span className="pv-state-icon"><Icon name="eye-outline" size={28} /></span>
            <p className="dc-muted">{t('empty')}</p>
            <button type="button" className="btn-primary" onClick={onGoToday}>{t('emptyCta')}</button>
          </div>
        ) : (
          <>
            <div className="pv-summary" aria-label={t('summaryA11y', { count: data.week ?? 0 })}>
              <span className="pv-summary-n">{data.week ?? 0}</span>
              <span>{t('summary', { count: data.week ?? 0 })}</span>
            </div>
            {['today', 'week', 'earlier'].filter(k => groups[k].length > 0).map(k => (
              <section key={k} className="pv-section">
                <h3 className="pv-section-title">{t(`section.${k}`, { count: groups[k].length })}</h3>
                {groups[k].map(v => {
                  const name = v.username ? `@${v.username}` : v.displayName
                  const user = { ...v, displayName: name }
                  return (
                    <div key={v.id} className="mb-row" role="button" tabIndex={0}
                         onClick={() => onOpenProfile(v.id, name)} onKeyDown={(e) => { if (e.key === 'Enter') onOpenProfile(v.id, name) }}>
                      <span className="mb-row-face"><MemberAvatar photo={v.photo} name={name} /></span>
                      <span className="mb-row-body">
                        <span className="mb-row-name">
                          {v.country ? <CityFlag country={v.country} size={14} /> : null}
                          <b>{name}</b>
                          {v.isNew && <span className="mb-new">{i18n.t('newTag', { ns: 'members' })}</span>}
                        </span>
                        <small>{[v.cityName, when(v.viewedAt)].filter(Boolean).join(' · ')}</small>
                      </span>
                      {v.dm && onOpenChat ? (
                        <button type="button" className="mb-wave mb-wave--message" onClick={(e) => { e.stopPropagation(); onOpenChat(user) }}>
                          {i18n.t('wave.message', { ns: 'members' })}
                        </button>
                      ) : (
                        <span onClickCapture={() => { if ((v.wave ?? 'none') === 'none' || v.wave === 'received') track('profile_visitors_wave', { new: !!v.isNew, platform_surface: 'web' }) }}>
                          <WaveButton user={user} initial={v.wave ?? 'none'} source="profile" account={account} onOpenChat={onOpenChat} />
                        </span>
                      )}
                    </div>
                  )
                })}
              </section>
            ))}
            {data.nextOffset != null && (
              <button type="button" className="btn-secondary pv-more" onClick={loadMore} disabled={more}>
                {i18n.t('loadMore', { ns: 'archive' })}
              </button>
            )}
          </>
        )}
      </div>
    </div>
  )
}
