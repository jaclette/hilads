import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { authVerifyEmail } from '../api'
import Icon from './Icon'

/**
 * On a phone, the app on its Trip screen (the campaign), else the web's: the email's link opens here, in the browser.
 * iOS: the hilads:// scheme (a universal link to our own domain wouldn't leave the browser); Android: an intent URL that
 * falls back to the web's Trip screen when the app isn't installed (2026-12-03).
 */
export function openTrip(onDone) {
  const ua = navigator.userAgent || ''
  if (/android/i.test(ua)) {
    window.location.href = 'intent://trip#Intent;scheme=hilads;package=com.hilads.app;S.browser_fallback_url='
      + encodeURIComponent(window.location.origin + '/trip') + ';end'
    return
  }
  if (/iphone|ipad|ipod/i.test(ua) || (/macintosh/i.test(ua) && navigator.maxTouchPoints > 1)) {
    window.location.href = 'hilads://trip'
    // Not installed: the scheme does nothing; the web's Trip screen after a moment, unless the app took over.
    const t = setTimeout(() => { if (!document.hidden) onDone() }, 1500)
    document.addEventListener('visibilitychange', () => clearTimeout(t), { once: true })
    return
  }
  onDone()
}

/** hilads.live/verify-email?token=… (security audit H3): confirms the account's email, once; a link opened again by a confirmed account says so too. */
export default function VerifyEmailScreen({ token, onDone }) {
  const { t } = useTranslation('auth')
  const [ok, setOk] = useState(null)   // null = checking

  useEffect(() => {
    if (!token) { setOk(false); return }
    authVerifyEmail(token).then(setOk).catch(() => setOk(false))
  }, [token])

  return (
    <div className="full-page">
      <div className="page-body page-body--centered">
        {ok === null ? (
          <p className="auth-hint-top" style={{ textAlign: 'center' }}>{t('verifyEmail.checking')}</p>
        ) : (
          <div className="auth-success">
            <p className="auth-success-icon" style={{ color: ok ? 'var(--green)' : 'var(--warning)' }}>
              <Icon name={ok ? 'checkmark-circle-outline' : 'warning-outline'} size={40} />
            </p>
            <p className="auth-success-title">{t(ok ? 'verifyEmail.doneTitle' : 'verifyEmail.expiredTitle')}</p>
            <p className="auth-success-body">{t(ok ? 'verifyEmail.doneBody' : 'verifyEmail.expiredBody')}</p>
            <button className="modal-submit btn-primary" onClick={() => openTrip(onDone)} style={{ marginTop: 'var(--sp-24)' }}>
              {t('verifyEmail.continue')}
            </button>
          </div>
        )}
      </div>
    </div>
  )
}
