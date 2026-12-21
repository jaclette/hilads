import { useEffect, useRef, useState, useSyncExternalStore } from 'react'
import { useTranslation } from 'react-i18next'
import AuthScreen from './AuthScreen'
import Icon from './Icon'
import { openPhotoRules } from '../lib/photoRules'
import { uploadImage, postDailyProof, setMyCity, authSendVerifyEmail } from '../api'
import { loadGuestKey } from '../lib/guestKey'
import { track } from '../lib/analytics'
import { campaignTags } from '../lib/utm'
import { registerPhotoInput, onPlayRequest, keptPhoto, keepPhoto, subscribePlayContext, getPlayContext, openPhotoPicker, onPickerBlocked, browserLink, inAppBrowser } from '../lib/webPlay'
import { storeForAgent, storeLink } from '../lib/storeLinks.mjs'
import './todayLanding.css'

/**
 * Playing today's challenge on the web (2026-12-05): photo → account → published.
 *  a. Play (the landing or Today): the picker opens in the tap (lib/webPlay); the guest is created meanwhile.
 *  b. The photo is shrunk to 1600 px (uploadImage) and uploaded as the guest.
 *  c. Preview + caption.
 *  d. No account yet: the existing email sign-up, in this same screen ("Create a free account to publish your photo").
 *  e. Published (same endpoint, moderation and points as the app), then "You played for Saigon" + the app.
 * The uploaded photo is kept for this browser session (lib/webPlay keptPhoto): leaving at d and tapping
 * Play again comes back to the preview. Mounted once at the app's root, in every app state.
 */
export default function WebPlayFlow({ account, cityName, channelId, guestId, guestNickname, onAuthed, onForgotPassword, onDone }) {
  const { t } = useTranslation('landing')
  const inputRef = useRef(null)
  const [open, setOpen] = useState(false)
  const [step, setStep] = useState('pick')   // pick | preview | auth | publishing | done
  const [preview, setPreview] = useState(null)   // what is shown: an object URL, or the kept upload's URL
  const [photoUrl, setPhotoUrl] = useState(null) // the upload, once done
  const [uploading, setUploading] = useState(false)
  const [caption, setCaption] = useState('')
  const [error, setError] = useState(null)
  const [publishWhenUploaded, setPublishWhenUploaded] = useState(false)
  const sourceRef = useRef('today')
  const accountRef = useRef(account); accountRef.current = account

  useEffect(() => { registerPhotoInput(inputRef.current); return () => registerPhotoInput(null) }, [])
  // The picker didn't open (an in-app browser without one): offer the phone's browser.
  const [blocked, setBlocked] = useState(false)
  useEffect(() => onPickerBlocked(() => {
    setBlocked(true)
    track('photo_picker_blocked', { in_app: inAppBrowser(), source: sourceRef.current, ...campaignTags() })
  }), [])
  useEffect(() => onPlayRequest((source) => {
    sourceRef.current = source || 'today'
    const kept = keptPhoto()
    if (kept?.url) {
      setPreview(kept.url); setPhotoUrl(kept.url); setCaption(kept.caption ?? ''); setStep('preview')
    } else if (!preview) {
      setStep('pick')
    }
    setError(null)
    setOpen(true)
  }), [preview])

  // A guest key is needed to upload (the join creates it right after the Play tap): wait for it, 20 s at most.
  async function guestReady() {
    for (let i = 0; i < 100 && !loadGuestKey() && !accountRef.current; i++) await new Promise(r => setTimeout(r, 200))
    return !!loadGuestKey() || !!accountRef.current
  }

  async function onFile(e) {
    const file = e.target.files?.[0]
    if (!file) return
    setBlocked(false)
    setOpen(true)
    setError(null)
    setPreview(URL.createObjectURL(file))
    setPhotoUrl(null)
    setStep('preview')
    track('photo_started', { source: sourceRef.current, ...campaignTags() })
    setUploading(true)
    try {
      if (!(await guestReady())) throw new Error('no_guest')
      const { url } = await uploadImage(file)
      setPhotoUrl(url)
      keepPhoto({ url, caption })
    } catch {
      setError(t('today.flow.uploadFailed'))
      setPreview(null)
      setStep('pick')
    } finally {
      setUploading(false)
    }
  }

  // The publish waits for the upload when tapped during it.
  useEffect(() => {
    if (publishWhenUploaded && photoUrl && !uploading) { setPublishWhenUploaded(false); publish() }
  }, [publishWhenUploaded, photoUrl, uploading]) // eslint-disable-line react-hooks/exhaustive-deps

  function onPublishTap() {
    keepPhoto(photoUrl ? { url: photoUrl, caption } : null)
    if (!accountRef.current) { setStep('auth'); return }
    if (!photoUrl) { setPublishWhenUploaded(true); setStep('publishing'); return }
    publish()
  }

  async function publish() {
    if (!photoUrl) { setPublishWhenUploaded(true); setStep('publishing'); return }
    setStep('publishing')
    setError(null)
    try {
      // The photo's city is the account's current city: the one the visitor plays from.
      if (channelId) await setMyCity({ channelId: Number(String(channelId).replace(/^city_/, '')) }).catch(() => {})
      await postDailyProof({ photoUrl, caption: caption.trim() })
      keepPhoto(null)
      setStep('done')
    } catch (err) {
      if (err?.code === 'already_posted') { keepPhoto(null); setStep('done'); return }
      if (err?.status === 401) { setStep('auth'); return }
      setError(err?.message || t('today.errorGeneric'))
      setStep('preview')
    }
  }

  function close() {
    setOpen(false)
    if (step === 'done') { setPreview(null); setPhotoUrl(null); setCaption(''); setStep('pick'); onDone?.() }
  }

  const store = typeof navigator !== 'undefined' ? storeForAgent(navigator.userAgent) : null
  const input = (
    <input ref={inputRef} type="file" accept="image/*" className="tl-file" onChange={onFile} tabIndex={-1} aria-hidden="true" />
  )
  if (!open) return input

  if (step === 'auth') {
    return (
      <>
        {input}
        <div className="wpf-auth">
          <AuthScreen
            guestId={guestId}
            guestNickname={guestNickname}
            initialTab="signup"
            intro={(
              <div className="wpf-auth-intro">
                {preview && <img src={preview} alt="" className="wpf-auth-thumb" />}
                <div>
                  <p className="wpf-auth-title">{t('today.flow.accountTitle')}</p>
                  <p className="wpf-auth-sub">{t('today.flow.accountSub')}</p>
                </div>
              </div>
            )}
            onSuccess={(user, isSignup) => { onAuthed?.(user, isSignup); accountRef.current = user; publish() }}
            onBack={() => setStep('preview')}
            onForgotPassword={() => { setOpen(false); onForgotPassword?.() }}
          />
        </div>
      </>
    )
  }

  return (
    <>
      {input}
      <div className="wpf" data-theme="light" role="dialog" aria-modal="true" aria-label={t('today.flow.title')}>
        <div className="wpf-top">
          <button type="button" className="wpf-close" onClick={close} aria-label={t('today.flow.close')}><Icon name="close" size={24} /></button>
        </div>

        {step === 'pick' && (
          <div className="wpf-body wpf-body--center">
            <h2 className="wpf-title">{t('today.flow.title')}</h2>
            <p className="wpf-sub">{t('today.flow.chooseHint')}</p>
            {error && <p className="wpf-error" role="alert">{error}</p>}
            {blocked ? <BlockedPicker /> : (
              <button type="button" className="tl-cta" onClick={() => openPhotoPicker()}>
                <Icon name="camera-outline" size={22} />{t('today.flow.choose')}
              </button>
            )}
          </div>
        )}

        {(step === 'preview' || step === 'publishing') && (
          <div className="wpf-body">
            <div className="wpf-photo">
              {preview && <img src={preview} alt="" />}
              {uploading && <span className="wpf-uploading"><span className="loading-spinner" />{t('today.flow.uploading')}</span>}
            </div>
            <button type="button" className="wpf-change" onClick={() => openPhotoPicker()} disabled={step === 'publishing'}>
              {t('today.flow.change')}
            </button>
            <input className="wpf-caption" type="text" maxLength={140} value={caption} placeholder={t('today.flow.captionPlaceholder')}
              onChange={(e) => setCaption(e.target.value)} disabled={step === 'publishing'} />
            <button type="button" className="wpf-rules" onClick={() => openPhotoRules('caption')}>{t('photoRules.title', { ns: 'common' })}</button>
            {error && <p className="wpf-error" role="alert">{error}</p>}
            <button type="button" className="tl-cta" onClick={onPublishTap} disabled={step === 'publishing'}>
              {step === 'publishing' ? t('today.flow.publishing') : t('today.flow.publish')}
            </button>
            {cityName && <p className="wpf-city">{t('today.playingFrom', { city: cityName })}</p>}
          </div>
        )}

        {step === 'done' && (
          <div className="wpf-body wpf-body--center">
            {preview && <img src={preview} alt="" className="wpf-done-photo" />}
            <h2 className="wpf-title">{cityName ? t('today.flow.doneTitle', { city: cityName }) : t('today.flow.doneTitleNoCity')}</h2>
            <p className="wpf-sub">{t('today.flow.doneSub')}</p>
            {accountRef.current?.email_verified === false && <ConfirmLater />}
            <div className="wpf-tomorrow">
              <p className="wpf-tomorrow-title">{t('today.flow.tomorrow')}</p>
              <p className="wpf-sub">{t('today.flow.tomorrowSub')}</p>
              <StoreButtons store={store} surface="web_play_done" />
            </div>
            <button type="button" className="tl-secondary" onClick={close}>{t('today.flow.seeToday')}</button>
          </div>
        )}
      </div>
    </>
  )
}

/**
 * The gentle step after a photo of an unconfirmed account (2026-12-20, owner, the app's ConfirmLaterSheet): not a wall.
 * The web confirms with the emailed link (no code entry on the web): "Send me the link" or "Later".
 * Events: email_confirm_ask_shown, email_confirm_ask {choice: link | later}.
 */
function ConfirmLater() {
  const { t } = useTranslation('profile', { keyPrefix: 'pp' })
  const [state, setState] = useState('idle')
  useEffect(() => { track('email_confirm_ask_shown', { platform_surface: 'web' }) }, [])
  if (state === 'later') return null
  const send = () => {
    track('email_confirm_ask', { choice: 'link', platform_surface: 'web' })
    setState('sending')
    authSendVerifyEmail().then(() => setState('sent')).catch(() => setState('error'))
  }
  return (
    <div className="wpf-confirm" role="status">
      <p className="wpf-tomorrow-title">{t('trip.confirm.pointsTitle')}</p>
      <p className="wpf-sub">{t('trip.confirm.afterPhoto')}</p>
      {state === 'sent' ? <p className="wpf-sub">{t('trip.confirmEmail.sent')}</p> : (
        <div className="wpf-confirm-actions">
          <button type="button" className="tl-cta" onClick={send} disabled={state === 'sending'}>{t('trip.confirmEmail.send')}</button>
          <button type="button" className="tl-link" onClick={() => { track('email_confirm_ask', { choice: 'later', platform_surface: 'web' }); setState('later') }}>{t('trip.confirm.later')}</button>
        </div>
      )}
      {state === 'error' && <p className="wpf-sub">{t('trip.confirmEmail.error')}</p>}
    </div>
  )
}

/** This browser can't open photos (an app's built-in browser): the phone's own browser, where Play works. */
function BlockedPicker() {
  const { t } = useTranslation('landing')
  const { url, intent } = browserLink(campaignTags())
  const ios = typeof navigator !== 'undefined' && /iphone|ipad|ipod/i.test(navigator.userAgent || '')
  const go = () => track('open_in_browser_clicked', { in_app: inAppBrowser(), intent: !!intent, ...campaignTags() })
  return (
    <div className="wpf-blocked" role="alert">
      <p className="wpf-blocked-title">{t('today.flow.blockedTitle')}</p>
      <p className="wpf-sub">{t('today.flow.blockedBody')}</p>
      {intent && <a className="tl-cta" href={intent} onClick={go}>{t('today.flow.openChrome')}</a>}
      <p className="wpf-blocked-hint">{ios ? t('today.flow.menuHintIos') : t('today.flow.menuHint')}</p>
      {!intent && <a className="tl-link" href={url} target="_blank" rel="noopener noreferrer" onClick={go}>{t('today.flow.openBrowser')}</a>}
    </div>
  )
}

/** The store badge for this phone (both on desktop). Attribution is added at the click (main.jsx). */
export function StoreButtons({ store, surface }) {
  const { t } = useTranslation('landing')
  const opts = { action: 'tomorrow', surface, medium: 'web_landing' }
  const tap = (s) => () => track('later_app_clicked', { store: s, surface, ...campaignTags() })
  return (
    <div className="tl-stores">
      {store !== 'android' && (
        <a className="tl-store" href={storeLink('ios', opts)} target="_blank" rel="noopener noreferrer" onClick={tap('ios')}>
          <AppleIcon /><span><small>{t('hero.storeDownloadOn')}</small><b>App Store</b></span>
        </a>
      )}
      {store !== 'ios' && (
        <a className="tl-store" href={storeLink('android', opts)} target="_blank" rel="noopener noreferrer" onClick={tap('android')}>
          <span className="tl-store-play" aria-hidden="true">▶</span><span><small>{t('hero.storeGetItOn')}</small><b>Google Play</b></span>
        </a>
      )}
    </div>
  )
}

// Drawn: the Apple glyph is missing outside Apple devices (same as the landing's badges).
function AppleIcon() {
  return (
    <svg viewBox="0 0 384 512" width="20" height="24" fill="currentColor" aria-hidden="true" focusable="false">
      <path d="M318.7 268.7c-.2-36.7 16.4-64.4 50-84.8-18.8-26.9-47.2-41.7-84.7-44.6-35.5-2.8-74.3 20.7-88.5 20.7-15 0-49.4-19.7-76.4-19.7C63.3 141.2 4 184.8 4 273.5q0 39.3 14.4 81.2c12.8 36.7 59 126.7 107.2 125.2 25.2-.6 43-17.9 75.8-17.9 31.8 0 48.3 17.9 76.4 17.9 48.6-.7 90.4-82.5 102.6-119.3-65.2-30.7-61.7-90-61.7-91.9zm-56.6-164.2c27.3-32.4 24.8-61.9 24-72.5-24.1 1.4-52 16.4-67.9 34.9-17.5 19.8-27.8 44.3-25.6 71.9 26.1 2 49.9-11.4 69.5-34.3z" />
    </svg>
  )
}

/** Mounted beside <App /> (main.jsx): the flow with what App publishes (lib/webPlay setPlayContext). */
export function WebPlayHost() {
  const c = useSyncExternalStore(subscribePlayContext, getPlayContext)
  return <WebPlayFlow {...c} />
}
