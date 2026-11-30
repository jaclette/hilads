import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { setChatMute } from '../../api'
import { refreshHi } from '../../lib/hiCounts'
import { shortCityName } from '../../i18n/cityName'
import { CityFlag } from '../CityName'
import Icon from '../Icon'

const BASE = (import.meta.env.VITE_API_URL ?? '') + '/api/v1'

/** Notification settings: the chats I muted, each with Unmute (the app's MutedChats). */
export default function MutedChats({ guestId, className = '' }) {
  const { t } = useTranslation('common')
  const [mutes, setMutes] = useState(null)
  useEffect(() => {
    fetch(`${BASE}/hi/mutes${guestId ? `?guestId=${encodeURIComponent(guestId)}` : ''}`, { credentials: 'include' })
      .then(r => (r.ok ? r.json() : { mutes: [] })).then(r => setMutes(r.mutes ?? [])).catch(() => setMutes([]))
  }, [guestId])
  const unmute = (m) => {
    setMutes(list => list?.filter(x => x.target !== m.target) ?? list)
    setChatMute(m.target, false, guestId).then(() => refreshHi())
  }
  const name = (m) => (m.kind === 'world' ? t('scope.world') : m.kind === 'city' ? shortCityName(m.name ?? '') : m.name ?? '')
  return (
    <div className={`hi-muted ${className}`}>
      <b>{t('hiHub.mutedChats')}</b>
      <small>{t('hiHub.mutedChatsSub')}</small>
      {mutes?.length === 0 && <small>{t('hiHub.noMutedChats')}</small>}
      {mutes?.map(m => (
        <div key={m.target} className="hi-muted-row">
          {m.kind === 'city' ? <CityFlag country={m.country} size={16} /> : <Icon name={m.kind === 'world' ? 'globe-outline' : m.kind === 'plan' ? 'calendar-outline' : 'person-outline'} size={16} />}
          <span>{name(m)}</span>
          <button type="button" className="btn-secondary" onClick={() => unmute(m)}>{t('hiHub.unmuteShort')}</button>
        </div>
      ))}
    </div>
  )
}
