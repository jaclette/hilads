import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { authVerifyEmail } from '../api'
import Icon from './Icon'

/** hilads.live/verify-email?token=… (security audit H3): confirms the account's email, once. */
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
            <button className="modal-submit btn-primary" onClick={onDone} style={{ marginTop: 'var(--sp-24)' }}>
              {t('verifyEmail.continue')}
            </button>
          </div>
        )}
      </div>
    </div>
  )
}
