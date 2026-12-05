import { useEffect, useState } from 'react'
import { useTranslation, Trans } from 'react-i18next'
import Logo from './Logo'
import Icon from './Icon'
import { CityFlag } from './CityName'
import { QrCode } from './AppModal'
import { StoreButtons } from './WebPlayFlow'
import { fetchTodayLanding, emailOnlySignup } from '../api'
import { mediumUrl } from '../lib/imageThumb'
import { shortCityName } from '../i18n/cityName'
import { track } from '../lib/analytics'
import { campaignTags } from '../lib/utm'
import { storeForAgent, getLink } from '../lib/storeLinks.mjs'
import './todayLanding.css'

/**
 * The first screen of a new visitor on / (2026-12-05: no account and no saved guest; organic, SEO and ads).
 * It keeps the ad's promise: today's challenge, today's photos from different cities, and one tap to play.
 * A visitor not ready to play leaves a way back: the app (daily notification) or "Email me tomorrow's challenge".
 * Nothing is created before Play (the guest) or the email (an email-only account).
 * Always light, peach (#FCF3EC) and Lexend, like the ad; Lexend is loaded here only.
 */

const LEXEND = 'https://fonts.googleapis.com/css2?family=Lexend:wght@400;600;700;800&display=swap'

function useLexend() {
  useEffect(() => {
    if (document.getElementById('font-lexend')) return
    const l = document.createElement('link')
    l.id = 'font-lexend'
    l.rel = 'stylesheet'
    l.href = LEXEND
    document.head.appendChild(l)
  }, [])
}

/** "Open until 9:00" (today) or "Open until 9:00 tomorrow", in the visitor's time and language. */
function deadlineLabel(t, lang, endsAt) {
  if (!endsAt) return null
  const end = new Date(endsAt * 1000)
  let time
  try { time = new Intl.DateTimeFormat(lang, { hour: 'numeric', minute: '2-digit' }).format(end) } catch { time = end.toLocaleTimeString() }
  const sameDay = end.toDateString() === new Date().toDateString()
  return sameDay ? t('today.openUntil', { time }) : t('today.openUntilTomorrow', { time })
}

export default function TodayLanding({ city, cityStatus, account, onPlay, onChangeCity, onSeeAll, onEmailSignedIn, onSignIn }) {
  const { t, i18n } = useTranslation('landing')
  useLexend()
  const [data, setData] = useState(null)
  const [later, setLater] = useState(false)

  useEffect(() => {
    let alive = true
    fetchTodayLanding(i18n.language).then((d) => { if (alive) setData(d) }).catch(() => { if (alive) setData({ proofs: [] }) })
    return () => { alive = false }
  }, [i18n.language])

  useEffect(() => { track('landing_viewed', { surface: 'today_landing', ...campaignTags() }) }, [])

  const proofs = (data?.proofs ?? []).filter((p) => p.city?.name).slice(0, 6)
  const cities = data?.cities ?? null
  const text = data?.challenge?.text ?? null
  const deadline = deadlineLabel(t, i18n.language, data?.endsAt)

  if (later) {
    return <LaterScreen account={account} onBack={() => setLater(false)} onEmailSignedIn={onEmailSignedIn} onSignIn={onSignIn} endsAt={data?.endsAt} />
  }

  return (
    <div className="tl" data-theme="light">
      <div className="tl-wrap">
        <header className="tl-brand"><Logo variant="wordmark" size="sm" /></header>

        <section className="tl-hero">
          <p className="tl-eyebrow">{t('today.eyebrow')}</p>
          <h1 className="tl-title">{text ?? <span className="tl-title-skel" aria-hidden="true" />}</h1>
          {deadline && <p className="tl-deadline"><Icon name="time-outline" size={18} />{deadline}</p>}
        </section>

        <section className="tl-grid-wrap" aria-label={t('today.photosLabel')}>
          {data === null ? (
            <div className="tl-grid">{[0, 1, 2, 3].map((i) => <div key={i} className="tl-tile tl-tile--skel" />)}</div>
          ) : proofs.length > 0 ? (
            <div className={`tl-grid tl-grid--${Math.min(proofs.length, 6)}`}>
              {proofs.map((p) => (
                <button type="button" key={p.id} className="tl-tile" onClick={() => onSeeAll(p)} aria-label={shortCityName(p.city.name)}>
                  <img src={mediumUrl(p.photoUrl)} alt="" loading="lazy" decoding="async" />
                  <span className="tl-pill"><CityFlag country={p.city.country} size={20} />{shortCityName(p.city.name)}</span>
                </button>
              ))}
            </div>
          ) : (
            <p className="tl-empty">{t('today.beFirst')}</p>
          )}
          {cities !== null && cities >= 3 && <p className="tl-count">{t('today.citiesAnswered', { count: cities })}</p>}
        </section>

        <section className="tl-actions">
          <button type="button" className="tl-cta" onClick={onPlay}>
            <Icon name="camera-outline" size={22} />{t('today.playCta')}
          </button>
          <p className="tl-city">
            {cityStatus === 'detecting' ? t('today.detecting')
              : city ? <>{t('today.playingFrom', { city: shortCityName(city.city) })} · <button type="button" className="tl-link" onClick={onChangeCity}>{t('today.change')}</button></>
              : <button type="button" className="tl-link" onClick={onChangeCity}>{t('today.chooseCity')}</button>}
          </p>
          <button type="button" className="tl-secondary" onClick={() => { track('later_clicked', campaignTags()); setLater(true) }}>
            {t('today.later')}
          </button>
          <button type="button" className="tl-link tl-seeall" onClick={() => onSeeAll(null)}>
            {t('today.seeAll')} <Icon name="chevron-forward" size={16} />
          </button>
        </section>
      </div>
    </div>
  )
}

/** "Not now? Get tomorrow's challenge": the app (store or QR) with its daily notification, or the email. */
function LaterScreen({ account, onBack, onEmailSignedIn, onSignIn, endsAt }) {
  const { t, i18n } = useTranslation('landing')
  const store = typeof navigator !== 'undefined' ? storeForAgent(navigator.userAgent) : null
  const [email, setEmail] = useState('')
  const [state, setState] = useState(account?.email ? 'done' : 'idle') // idle | sending | done | taken | invalid | error
  let time = null
  try { time = endsAt ? new Intl.DateTimeFormat(i18n.language, { hour: 'numeric', minute: '2-digit' }).format(new Date(endsAt * 1000)) : null } catch { time = null }

  async function submit(e) {
    e.preventDefault()
    const v = email.trim()
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) { setState('invalid'); return }
    setState('sending')
    try {
      const { user } = await emailOnlySignup(v, null)
      track('later_email_submitted', { ok: true, ...campaignTags() })
      onEmailSignedIn?.(user)
      setState('done')
    } catch (err) {
      track('later_email_submitted', { ok: false, code: err?.code ?? null, ...campaignTags() })
      setState(err?.code === 'email_taken' ? 'taken' : err?.code === 'invalid_email' ? 'invalid' : 'error')
    }
  }

  return (
    <div className="tl" data-theme="light">
      <div className="tl-wrap tl-wrap--narrow">
        <div className="tl-later-top">
          <button type="button" className="tl-back" onClick={onBack} aria-label={t('today.back')}><Icon name="chevron-back" size={24} /></button>
        </div>
        <h1 className="tl-title tl-title--md">{t('today.laterTitle')}</h1>

        <section className="tl-later-block">
          <p className="tl-later-head"><Icon name="notifications-outline" size={20} />{t('today.laterAppPromise')}</p>
          {store ? (
            <StoreButtons store={store} surface="today_landing_later" />
          ) : (
            <div className="tl-qr">
              <QrCode text={getLink({ action: 'tomorrow', surface: 'today_landing_later' })} />
              <p className="tl-qr-hint">{t('today.laterQr')}</p>
            </div>
          )}
        </section>

        <p className="tl-or"><span>{t('today.laterOr')}</span></p>

        <section className="tl-later-block">
          <p className="tl-later-head"><Icon name="mail-outline" size={20} />{t('today.emailLabel')}</p>
          {state === 'done' ? (
            <p className="tl-done" role="status">{time ? t('today.emailDone', { time }) : t('today.emailDoneNoTime')}</p>
          ) : (
            <form className="tl-email" onSubmit={submit} noValidate>
              <input type="email" inputMode="email" autoComplete="email" className="tl-input" value={email}
                placeholder={t('today.emailPlaceholder')} aria-label={t('today.emailLabel')}
                onChange={(e) => { setEmail(e.target.value); if (state !== 'sending') setState('idle') }} />
              <button type="submit" className="tl-cta tl-cta--md" disabled={state === 'sending'}>{t('today.emailSend')}</button>
              {state === 'invalid' && <p className="tl-error" role="alert">{t('today.emailInvalid')}</p>}
              {state === 'error' && <p className="tl-error" role="alert">{t('today.errorGeneric')}</p>}
              {state === 'taken' && (
                <p className="tl-error" role="alert">{t('today.emailTaken')} <button type="button" className="tl-link" onClick={onSignIn}>{t('today.logIn')}</button></p>
              )}
              <p className="tl-terms">
                <Trans t={t} i18nKey="today.emailTerms" components={{ terms: <a href="/terms" target="_blank" rel="noopener noreferrer" />, privacy: <a href="/privacy" target="_blank" rel="noopener noreferrer" /> }} />
              </p>
            </form>
          )}
        </section>
      </div>
    </div>
  )
}
