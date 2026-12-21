import { useEffect } from 'react'
import { useTranslation } from 'react-i18next'
import BackButton from './BackButton'
import Icon from './Icon'
import { track } from '../lib/analytics'
import { useBackLayer } from '../lib/backLayers'
import { closePhotoRules, openPhotoRules, usePhotoRulesSource } from '../lib/photoRules'

const RULES = [
  { key: 'rule1', icon: 'camera-outline' },
  { key: 'rule2', icon: 'warning-outline' },
  { key: 'rule3', icon: 'eye-off-outline' },
  { key: 'rule4', icon: 'chatbubble-ellipses-outline' },
  { key: 'rule5', icon: 'people-outline' },
  { key: 'rule6', icon: 'lock-closed-outline' },
]

/**
 * Photo rules (owner, 2026-12-21; the app's app/photo-rules.tsx): what a Daily photo may show. Opened from Settings,
 * the caption step of the play flow, the "Your photo was removed" notification and a /photo-rules link.
 */
export function PhotoRulesHost() {
  const source = usePhotoRulesSource()
  useBackLayer(source !== null, closePhotoRules)
  useEffect(() => {
    // A /photo-rules link (the web push of a removed photo): open it, then leave the address as the app's home.
    if (window.location.pathname.replace(/^\/[a-z]{2}(-[a-z]+)?(?=\/)/, '') === '/photo-rules') {
      window.history.replaceState(window.history.state, '', '/')
      openPhotoRules('notification')
    }
  }, [])
  if (source === null) return null
  return <PhotoRulesScreen source={source} />
}

function PhotoRulesScreen({ source }) {
  const { t } = useTranslation('common')
  useEffect(() => { track('photo_rules_shown', { source, platform_surface: 'web' }) }, [source])
  return (
    <div className="full-page set-page photo-rules">
      <div className="page-header"><BackButton onClick={closePhotoRules} /><span className="page-title">{t('photoRules.title')}</span></div>
      <div className="page-body set-body">
        <ul className="pr-list">
          {RULES.map(r => (
            <li key={r.key} className="pr-row">
              <span className="pr-icon" aria-hidden="true"><Icon name={r.icon} size={22} /></span>
              <span className="pr-text">{t(`photoRules.${r.key}`)}</span>
            </li>
          ))}
        </ul>
        <p className="pr-footer">{t('photoRules.footer')}</p>
      </div>
    </div>
  )
}
