import { useEffect, useMemo, useRef, useState } from 'react'
import { breakableHandle } from '../../lib/handleBreak'
import { useTranslation } from 'react-i18next'
import { thumbUrl } from '../../lib/imageThumb'
import { updateProfile, uploadImage, deleteAccount, checkUsernameAvailability, savePrivacy, answerPromo, fetchChannels, fetchMyBlocks, unblockById } from '../../api'
import { setLocale } from '../../i18n'
import { setTheme } from '../../lib/theme'
import { MAPS_APP_NAMES, getMapsApp, mapsApps, setMapsApp } from '../../lib/directions'
import { localizeCityName, shortCityName } from '../../i18n/cityName'
import { themeColor } from '../joy/Joy'
import { CityFlag } from '../CityName'
import { LANGS } from '../AppearanceLanguageCard'
import BackButton from '../BackButton'
import Icon from '../Icon'
import { useBackLayer } from '../../lib/backLayers'
import { track } from '../../lib/analytics'
import { flash } from '../FlashToast'
import { openPhotoRules } from '../../lib/photoRules'

/**
 * Settings (2026-12-01 redesign, web parity of the app's app/settings/*): a hub, then one screen per topic.
 * Hub: a small dark identity card (the Passport card's look) with Edit → Profile; "You": Profile · My cities;
 * "The app": Appearance · Language · Directions (iPhone browsers) · Notifications; "Privacy and account":
 * Privacy · Blocked users · Account; Sign out (outlined); the GeoNames credit.
 * Profile has its own Save (enabled once something changed; leaving asks first). Everything else applies at
 * once, with an error and a revert if the save fails. Nothing is saved differently from before: each screen
 * keeps the old page's calls; the Profile save no longer sends vibe, interests or the birth year (the server
 * keeps them). New on the web: Back home and Blocked users (as the app). Members only (guests keep their page).
 */
const MODES = [
  { key: 'local',     icon: 'location-outline' },
  { key: 'exploring', icon: 'compass-outline' },
]
const AMBASSADOR_PICKS = [
  { key: 'restaurant', icon: 'restaurant-outline', maxLen: 200 },
  { key: 'spot',       icon: 'map-outline',        maxLen: 200 },
  { key: 'tip',        icon: 'bulb-outline',       maxLen: 300 },
  { key: 'story',      icon: 'book-outline',       maxLen: 400 },
]
const tone = (k) => { const c = themeColor(k); return { '--c': c.tone, '--ci-l': c.tone, '--ci-d': c.dark } }

export default function SettingsScreen({ account, cityName, cityCountry, onBack, onSave, onSignOut, onDeleteAccount, onOpenNotifSettings, onChangeCity, focus = null, source = null }) {
  const { t, i18n } = useTranslation(['profile', 'common', 'notifications', 'members'])
  // Opened for the profile (source: the Passport, its completion card, a notification, my profile): straight to
  // Profile, with About me focused (focus 'about') or the photo picker open (focus 'photo'). A save goes back
  // where I came from; from the hub (source null) it goes back to the hub.
  const direct = source !== null
  const [sub, setSub] = useState(direct ? 'profile' : null)   // null (the hub) | profile | cities | privacy | blocked | account
  const [sheet, setSheet] = useState(null) // appearance | language | directions
  const [error, setError] = useState(null)
  const [profileDirty, setProfileDirty] = useState(false)
  useBackLayer(!!sheet, () => setSheet(null))
  const leave = () => {
    if (sub === 'profile' && profileDirty && !window.confirm(`${t('hub.discardTitle')}\n${t('hub.discardBody')}`)) return
    setProfileDirty(false)
    if (direct && sub === 'profile') onBack()
    else setSub(null)
  }
  const profileSaved = () => {
    flash(t('profileSaved'))
    setProfileDirty(false)
    if (direct) onBack()
    else setSub(null)
  }
  useBackLayer(!!sub, leave)
  const city = cityName ? shortCityName(cityName) : null
  const failed = () => { setError(t('hub.saveFailed')); setTimeout(() => setError(null), 3000) }

  const [theme, setThemeChoice] = useState(() => document.documentElement.getAttribute('data-theme') || 'light')
  const pickTheme = (tv) => {
    setSheet(null)
    if (tv === theme) return
    const prev = theme
    setTheme(tv); setThemeChoice(tv)
    updateProfile({ theme: tv }).catch(() => { setTheme(prev); setThemeChoice(prev); failed() })
  }
  const [mapsApp, setMapsChoice] = useState(getMapsApp)
  const langName = (LANGS.find(l => l.code === i18n.language) || LANGS[0]).name

  if (sub) {
    const title = { profile: t('hub.profile'), cities: t('hub.cities'), privacy: t('hub.privacy'), blocked: t('hub.blockedUsers'), account: t('hub.account') }[sub]
    return (
      <div className="full-page set-page">
        <div className="page-header"><BackButton onClick={leave} /><span className="page-title">{title}</span></div>
        <div className="page-body set-body">
          {sub === 'profile' && <ProfileForm account={account} city={city} onSave={onSave} onDirty={setProfileDirty} focus={focus} source={source ?? 'settings'} onDone={profileSaved} />}
          {sub === 'cities' && <Cities account={account} city={city} onSave={onSave} onChangeCity={onChangeCity} failed={failed} />}
          {sub === 'privacy' && <Privacy account={account} onSave={onSave} failed={failed} />}
          {sub === 'blocked' && <Blocked />}
          {sub === 'account' && <Account account={account} onDeleteAccount={onDeleteAccount} />}
        </div>
        {error && <p className="set-toast" role="alert">{error}</p>}
      </div>
    )
  }

  return (
    <div className="full-page set-page">
      <div className="page-header">{onBack && <BackButton onClick={onBack} />}<span className="page-title">{t('settings', { ns: 'common' })}</span></div>
      <div className="page-body set-body">
        <button type="button" className="set-card" onClick={() => setSub('profile')}>
          <Avatar account={account} size={56} />
          <span className="set-card-body">
            <b>{breakableHandle(account.username ? `@${account.username}` : account.display_name)}</b>
            {city && <small>{cityCountry && <CityFlag country={cityCountry} size={13} />}{t(account.mode === 'local' ? 'pp.passport.localOf' : 'pp.passport.exploring', { city })}</small>}
            <small>{t('hub.profileValue')}</small>
          </span>
            {/* The card is the Profile entry (2026-12-03 critique): no separate Profile row, no tangerine Edit. */}
          <Icon name="chevron-forward" size={20} className="set-card-chev" />
        </button>

        <p className="set-group">{t('hub.groupYou')}</p>
        <div className="pp-rows">
          <SRow icon="location-outline" theme="hidden_gem" label={t('hub.cities')} value={city ?? ''} onClick={() => setSub('cities')} />
        </div>

        <p className="set-group">{t('hub.groupApp')}</p>
        <div className="pp-rows">
          <SRow icon={theme === 'dark' ? 'moon-outline' : 'sunny-outline'} theme="local_find" label={t('appearance')} value={theme === 'dark' ? t('themeDark') : t('themeLight')} onClick={() => setSheet('appearance')} />
          <SRow icon="globe-outline" theme="get_around" label={t('language', { ns: 'common' })} value={langName} onClick={() => setSheet('language')} />
          {mapsApps().length > 1 && (
            <SRow icon="navigate-outline" theme="hidden_gem" label={t('directions.setting', { ns: 'common' })} value={mapsApp ? MAPS_APP_NAMES[mapsApp] : t('directions.ask', { ns: 'common' })} onClick={() => setSheet('directions')} />
          )}
          <SRow icon="notifications-outline" theme="taste" label={t('settings.title', { ns: 'notifications' })} onClick={onOpenNotifSettings} />
          <SRow icon="camera-outline" theme="local_find" label={t('photoRules.title', { ns: 'common' })} onClick={() => openPhotoRules('settings')} />
        </div>

        <p className="set-group">{t('hub.groupPrivacy')}</p>
        <div className="pp-rows">
          <SRow icon="lock-closed-outline" theme="night_out" label={t('hub.privacy')} value={t('hub.privacyValue')} onClick={() => setSub('privacy')} />
          <SRow icon="ban-outline" theme="sip" label={t('hub.blockedUsers')} onClick={() => setSub('blocked')} />
          <SRow icon="mail-outline" theme="local_find" label={t('hub.account')} value={t('hub.accountValue')} onClick={() => setSub('account')} />
        </div>

        <button type="button" className="btn-secondary set-signout" onClick={onSignOut}><Icon name="log-out-outline" size={18} />{t('signOut')}</button>
        <a className="set-credit" href="https://www.geonames.org" target="_blank" rel="noreferrer">{t('hub.cityDataCredit')}</a>
      </div>

      {sheet && (
        <div className="v3-sheet-wrap" role="dialog" aria-modal="true">
          <button type="button" className="v3-sheet-scrim" onClick={() => setSheet(null)} aria-label={t('close', { ns: 'common' })} />
          <div className="v3-sheet set-sheet">
            <span className="v3-sheet-grabber" aria-hidden="true" />
            {sheet === 'appearance' && (<>
              <p className="v3-sheet-title">{t('appearance')}</p>
              {['light', 'dark'].map(k => <Option key={k} icon={k === 'dark' ? 'moon-outline' : 'sunny-outline'} label={k === 'dark' ? t('themeDark') : t('themeLight')} on={theme === k} onClick={() => pickTheme(k)} />)}
            </>)}
            {sheet === 'language' && (<>
              <p className="v3-sheet-title">{t('language', { ns: 'common' })}</p>
              <div className="set-sheet-list">
                {LANGS.map(l => <Option key={l.code} flag={l.flag} label={l.name} on={i18n.language === l.code} onClick={() => { setSheet(null); setLocale(l.code) }} />)}
              </div>
            </>)}
            {sheet === 'directions' && (<>
              <p className="v3-sheet-title">{t('directions.setting', { ns: 'common' })}</p>
              {[...mapsApps(), null].map(app => <Option key={app ?? 'ask'} label={app ? MAPS_APP_NAMES[app] : t('directions.ask', { ns: 'common' })} on={mapsApp === app}
                                                        onClick={() => { setMapsApp(app); setMapsChoice(app); setSheet(null) }} />)}
            </>)}
          </div>
        </div>
      )}
      {error && <p className="set-toast" role="alert">{error}</p>}
    </div>
  )
}

function SRow({ icon, theme, label, value = '', line = null, onClick }) {
  return (
    <button type="button" className="pp-row set-row" onClick={onClick}>
      <span className="pp-row-disc" style={tone(theme)}><Icon name={icon} size={20} /></span>
      <span className="set-row-text"><span className="pp-row-label">{label}</span>{line && <small>{line}</small>}</span>
      {value && <span className="pp-row-value">{value}</span>}
      <Icon name="chevron-forward" size={18} style={{ color: 'var(--muted2)' }} />
    </button>
  )
}

function Option({ icon, flag, cityCountry, label, on, onClick }) {
  return (
    <button type="button" className={`set-option${on ? ' set-option--on' : ''}`} role="radio" aria-checked={on} onClick={onClick}>
      {flag ? <span aria-hidden="true">{flag}</span> : cityCountry ? <CityFlag country={cityCountry} size={18} /> : icon ? <Icon name={icon} size={20} /> : null}
      <span>{label}</span>
      {on && <Icon name="checkmark" size={18} />}
    </button>
  )
}

function Avatar({ account, size }) {
  const src = account.thumbAvatarUrl ?? account.profile_photo_url ?? null
  const name = account.username || account.display_name || '?'
  return src ? <img className="set-avatar" style={{ width: size, height: size }} src={thumbUrl(src)} alt="" />
    : <span className="set-avatar set-avatar--empty" style={{ width: size, height: size }}>{name[0].toUpperCase()}</span>
}

/** Profile: photo (saved at once), Local / Exploring, username, About me, Ambassador picks (ambassadors); Save. */
function ProfileForm({ account, city, onSave, onDirty, focus = null, source = 'settings', onDone }) {
  const { t } = useTranslation(['profile', 'common'])
  const fileRef = useRef(null)
  const [username, setUsername] = useState(account.username ?? '')
  const [about, setAbout] = useState(account.about_me ?? '')
  const [mode, setMode] = useState(account.mode ?? null)
  const picks0 = { restaurant: account.ambassadorPicks?.restaurant ?? '', spot: account.ambassadorPicks?.spot ?? '', tip: account.ambassadorPicks?.tip ?? '', story: account.ambassadorPicks?.story ?? '' }
  const [picks, setPicks] = useState(picks0)
  const [uStatus, setUStatus] = useState('idle')
  const [uReason, setUReason] = useState(null)
  const uTimer = useRef(null)
  const [uploading, setUploading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)
  const dirty = username !== (account.username ?? '') || about !== (account.about_me ?? '') || mode !== (account.mode ?? null)
    || (account.isAmbassador && AMBASSADOR_PICKS.some(p => picks[p.key] !== picks0[p.key]))
  useEffect(() => { onDirty(dirty) }, [dirty]) // eslint-disable-line react-hooks/exhaustive-deps
  // Opened (analytics), and for the photo: the file picker at once (the tap that opened it still counts as the gesture).
  useEffect(() => {
    track('profile_edit_opened', { source, focus, platform_surface: 'web' })
    if (focus === 'photo') fileRef.current?.click()
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  // Leaving the page with unsaved changes: the browser asks.
  useEffect(() => {
    if (!dirty) return undefined
    const ask = (e) => { e.preventDefault(); e.returnValue = '' }
    window.addEventListener('beforeunload', ask)
    return () => window.removeEventListener('beforeunload', ask)
  }, [dirty])

  async function onPhoto(e) {
    const file = e.target.files?.[0]
    e.target.value = ''
    if (!file) return
    setUploading(true); setError(null)
    try {
      const { url, thumbUrl: thumb } = await uploadImage(file)
      const hadPhoto = !!account.profile_photo_url
      const { user } = await updateProfile({ profile_photo_url: url, profile_thumb_photo_url: thumb ?? null })
      onSave(user)
      if (!hadPhoto) track('profile_photo_added', { source, platform_surface: 'web' })
      // Opened for the photo (the Passport's "Add your photo"): saved at once, so back where I came from.
      if (focus === 'photo' && !dirty) onDone()
    } catch { setError(t('errors.photoUpload')) } finally { setUploading(false) }
  }
  function onUsername(val) {
    const cleaned = val.toLowerCase().replace(/[^a-z0-9_]/g, '')
    setUsername(cleaned); setUReason(null); setError(null)
    clearTimeout(uTimer.current)
    if (cleaned === (account.username ?? '')) { setUStatus('idle'); return }
    if (cleaned.length < 3) { setUStatus(cleaned.length === 0 ? 'idle' : 'invalid'); return }
    setUStatus('checking')
    uTimer.current = setTimeout(async () => {
      try {
        const r = await checkUsernameAvailability(cleaned)
        if (!r.valid) { setUStatus('invalid'); setUReason(r.reason) }
        else if (r.available) setUStatus('available')
        else { setUStatus('taken'); setUReason(r.reason) }
      } catch { setUStatus('idle') }
    }, 450)
  }
  async function save() {
    const handle = username.trim().toLowerCase()
    const changed = handle !== (account.username ?? '')
    if (handle.length < 3) { setError(t('errors.usernameTooShort')); return }
    if (changed && uStatus === 'taken') { setError(t('errors.usernameTaken')); return }
    if (changed && uStatus === 'invalid') { setError(uReason || t('errors.usernameInvalid')); return }
    setSaving(true); setError(null)
    try {
      const fields = {
        username: handle, display_name: handle, about_me: about.trim() || null, mode,
        home_city: account.home_city ?? null,   // the old typed home city, sent unchanged as before
        profile_photo_url: account.profile_photo_url ?? null,
      }
      if (account.isAmbassador) {
        fields.ambassador_restaurant = picks.restaurant.trim() || null
        fields.ambassador_spot = picks.spot.trim() || null
        fields.ambassador_tip = picks.tip.trim() || null
        fields.ambassador_story = picks.story.trim() || null
      }
      const { user } = await updateProfile(fields)
      if (!account.about_me?.trim() && user.about_me?.trim()) track('profile_bio_added', { source, platform_surface: 'web' })
      onSave(user)
      onDone()
    } catch (err) {
      // A flagged About me (2026-12-19): say which field to rephrase, in the player's language.
      setError(err.code === 'moderation_blocked' ? t('errors.aboutFlagged') : (err.message || t('errors.saveFailed')))
    } finally { setSaving(false) }
  }

  return (
    <>
      <button type="button" className="set-photo" onClick={() => fileRef.current?.click()} disabled={uploading} aria-label={t('changePhoto')}>
        <Avatar account={account} size={104} />
        <span className="set-photo-cam">{uploading ? '…' : <Icon name="camera" size={18} />}</span>
      </button>
      <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp" style={{ display: 'none' }} onChange={onPhoto} />
      <div className="modal-field">
        <span className="modal-label">{city ? t('hub.modeIn', { city }) : t('mode')}</span>
        <div className="profile-mode-btns" role="group">
          {MODES.map(m => (
            <button key={m.key} type="button" className={`profile-mode-btn${mode === m.key ? ' profile-mode-btn--on' : ''}`} aria-pressed={mode === m.key}
                    onClick={() => setMode(mode === m.key ? null : m.key)}>
              <span className="profile-mode-btn-emoji"><Icon name={m.icon} size={24} /></span>
              <span className="profile-mode-btn-name">{t(`modes.${m.key}`)}</span>
              <span className="profile-mode-btn-desc">{t(`modes.${m.key}Desc`)}</span>
            </button>
          ))}
        </div>
      </div>
      <div className="modal-field">
        <label className="modal-label" htmlFor="set-username">{t('fields.username')}</label>
        <div className="username-input-row">
          <span className="username-at">@</span>
          <input id="set-username" className="modal-input username-input" type="text" value={username} onChange={e => onUsername(e.target.value)}
                 maxLength={20} placeholder={t('fields.usernamePlaceholder')} autoComplete="off" autoCapitalize="none" autoFocus={focus === 'username'} />
        </div>
        {uStatus === 'checking' && <span className="username-hint username-hint--muted">{t('fields.checking')}</span>}
        {uStatus === 'available' && <span className="username-hint username-hint--ok">{t('fields.available', { username })}</span>}
        {(uStatus === 'taken' || uStatus === 'invalid') && uReason && <span className="username-hint username-hint--bad">{uReason}</span>}
      </div>
      <div className="modal-field">
        <label className="modal-label" htmlFor="set-about">{t('fields.aboutMe')} <span className="modal-label-muted">{t('fields.charsLeft', { count: 150 - about.length })}</span></label>
        <textarea id="set-about" className="modal-input modal-textarea" value={about} onChange={e => setAbout(e.target.value)} maxLength={150} rows={3} placeholder={t('fields.aboutPlaceholder')} autoFocus={focus === 'about'} />
        <span className="modal-label-muted">{t('fields.aboutPublic')}</span>
      </div>
      {account.isAmbassador && (
        <div className="set-ambassador">
          <p className="me-section-label">{t('ambassador.title')}</p>
          <p className="dc-muted">{t('ambassador.subtitle')}</p>
          {AMBASSADOR_PICKS.map(({ key, icon, maxLen }) => (
            <div key={key} className="modal-field">
              <label className="modal-label" htmlFor={`set-pick-${key}`} style={{ display: 'flex', alignItems: 'center', gap: 'var(--sp-8)' }}><Icon name={icon} size={15} />{t(`ambassador.${key}`)}</label>
              <textarea id={`set-pick-${key}`} className="modal-input" value={picks[key]} onChange={e => setPicks(p => ({ ...p, [key]: e.target.value }))}
                        maxLength={maxLen} placeholder={t(`ambassador.${key}Placeholder`)} rows={2} style={{ resize: 'none' }} />
            </div>
          ))}
        </div>
      )}
      {error && <p className="profile-sticky-error" role="alert">{error}</p>}
      <button type="button" className="modal-submit btn-primary set-save" onClick={save} disabled={!dirty || saving || uploading}>
        {saving ? t('save.saving') : t('save.save')}
      </button>
    </>
  )
}

/** My cities: Current city (opens "Change where you play") and Back home (a search over Hilads' cities), each saved at once. */
function Cities({ account, city, onSave, onChangeCity, failed }) {
  const { t } = useTranslation(['profile', 'common'])
  const [picking, setPicking] = useState(false)
  const [cities, setCities] = useState(null)
  const [q, setQ] = useState('')
  const home = account.home_city_ref ?? null
  useBackLayer(picking, () => setPicking(false))
  useEffect(() => { if (picking && !cities) fetchChannels().then(c => setCities(c.channels ?? c ?? [])).catch(() => setCities([])) }, [picking, cities])
  const list = useMemo(() => {
    const s = q.trim().toLowerCase()
    return (cities ?? []).filter(c => c.city && (!s || c.city.toLowerCase().includes(s) || localizeCityName(c.city).toLowerCase().includes(s))).slice(0, 60)
  }, [cities, q])
  const saveHome = async (ref) => {
    setPicking(false)
    try { const { user } = await updateProfile({ home_city_ref: ref }); onSave(user) } catch { failed() }
  }
  return (
    <>
      <div className="pp-rows">
        <SRow icon="navigate-outline" theme="hidden_gem" label={t('hub.currentCity')} line={t('hub.currentCityShort')} value={city ?? ''} onClick={onChangeCity} />
      </div>
      <div className="pp-rows">
        <SRow icon="home-outline" theme="get_around" label={t('hub.backHome')} line={t('hub.backHomeShort')}
              value={home ? shortCityName(home.name) : t('hub.homeNotSet')} onClick={() => setPicking(true)} />
      </div>
      {/* The full explanation under the group (2026-12-03 critique): each row keeps one short line. */}
      <div className="set-footnote">
        <p><b>{t('hub.currentCity')}.</b> {t('hub.currentCityLine')}</p>
        <p><b>{t('hub.backHome')}.</b> {t('hub.backHomeLine')}</p>
      </div>
      {picking && (
        <div className="v3-sheet-wrap" role="dialog" aria-modal="true" aria-label={t('hub.backHome')}>
          <button type="button" className="v3-sheet-scrim" onClick={() => setPicking(false)} aria-label={t('close', { ns: 'common' })} />
          <div className="v3-sheet set-sheet">
            <span className="v3-sheet-grabber" aria-hidden="true" />
            <p className="v3-sheet-title">{t('hub.backHome')}</p>
            <input className="modal-input" type="search" value={q} onChange={e => setQ(e.target.value)} placeholder={t('hub.homeSearch')} aria-label={t('hub.homeSearch')} autoFocus />
            <div className="set-sheet-list">
              {cities === null ? <span className="wm-spinner" aria-hidden="true" />
                : list.length === 0 ? <p className="dc-muted">{t('hub.homeNoMatch')}</p>
                : list.map(c => (
                  <Option key={c.channelId} label={localizeCityName(c.city)} cityCountry={c.country} on={home?.id === Number(c.channelId)}
                          onClick={() => saveHome({ id: Number(c.channelId), name: c.city, country: c.country ?? '' })} />
                ))}
            </div>
            {home && <button type="button" className="dc-link" onClick={() => saveHome(null)}>{t('hub.homeClear')}</button>}
          </div>
        </div>
      )}
    </>
  )
}

/** Privacy: three real switches, each saved at once (error + revert on failure). */
function Privacy({ account, onSave, failed }) {
  const { t } = useTranslation(['profile', 'common', 'members'])
  const setPrivacy = (key, on) => {
    onSave({ ...account, [key]: on })
    savePrivacy({ [key]: on }).catch(() => { onSave(account); failed() })
  }
  const setPromo = (on) => {
    const next = on ? 'yes' : 'no'
    onSave({ ...account, promoConsent: next, promoAsk: false })
    answerPromo(next).catch(() => { onSave(account); failed() })
  }
  const rows = [
    ['showInMembers', 'people-outline', 'night_out', t('settings.showInMembers', { ns: 'members' }), t('hub.membersShort'), t('hub.membersLine'), account.showInMembers !== false, v => setPrivacy('showInMembers', v)],
    ['allowWaves', 'hand-left-outline', 'local_find', t('settings.allowWaves', { ns: 'members' }), t('hub.wavesShort'), t('hub.wavesLine'), account.allowWaves !== false, v => setPrivacy('allowWaves', v)],
    ['showProfileViews', 'eye-outline', 'around', t('visitors.setting', { ns: 'members' }), t('visitors.settingShort', { ns: 'members' }), t('visitors.settingLine', { ns: 'members' }), account.showProfileViews !== false,
      v => { setPrivacy('showProfileViews', v); track('privacy_profile_views_changed', { on: v, source: 'settings', platform_surface: 'web' }) }],
    ['promo', 'camera-outline', 'taste', t('promo.setting', { ns: 'common' }), t('hub.promoShort'), t('hub.promoLine'), account.promoConsent !== 'no', setPromo],
  ]
  return (
    <>
      <p className="dc-muted set-intro">{t('hub.privacyIntro')}</p>
      <div className="pp-rows">
        {rows.map(([key, icon, theme, label, line, , on, set]) => (
          <label key={key} className="pp-row set-row set-switch-row">
            <span className="pp-row-disc" style={tone(theme)}><Icon name={icon} size={20} /></span>
            <span className="set-row-text"><span className="pp-row-label">{label}</span><small>{line}</small></span>
            <input type="checkbox" role="switch" className="set-switch" checked={on} onChange={e => set(e.target.checked)} aria-describedby={undefined} />
          </label>
        ))}
      </div>
      <div className="set-footnote">{rows.map(([key, , , label, , full]) => <p key={key}><b>{label}.</b> {full}</p>)}</div>
    </>
  )
}

/** Blocked users (as the app's screen): the list, each with Unblock and a confirmation. */
function Blocked() {
  const { t } = useTranslation(['profile', 'common'])
  const [rows, setRows] = useState(null)
  const [busy, setBusy] = useState(null)
  useEffect(() => { fetchMyBlocks().then(setRows).catch(() => setRows([])) }, [])
  const unblock = async (row) => {
    const name = row.display_name ?? row.target_nickname ?? t('hub.blocked_thisUser')
    if (!window.confirm(`${t('hub.blocked_unblockTitle', { name })}\n${t('hub.blocked_unblockBody', { name })}`)) return
    setBusy(row.id)
    try { await unblockById(row.id); setRows(r => r.filter(x => x.id !== row.id)) }
    catch { window.alert(t('hub.blocked_unblockFailBody')) }
    finally { setBusy(null) }
  }
  if (rows === null) return <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
  if (rows.length === 0) return <div className="set-empty"><Icon name="ban-outline" size={28} /><b>{t('hub.blocked_emptyTitle')}</b><p className="dc-muted">{t('hub.blocked_emptySub')}</p></div>
  return (
    <div className="pp-rows">
      {rows.map(r => {
        const name = r.display_name ?? r.target_nickname ?? t('hub.blocked_ghostName')
        const photo = r.profile_thumb_photo_url ?? r.profile_photo_url
        return (
          <div key={r.id} className="pp-row set-row">
            {photo ? <img className="set-avatar" style={{ width: 40, height: 40 }} src={thumbUrl(photo)} alt="" /> : <span className="set-avatar set-avatar--empty" style={{ width: 40, height: 40 }}>{name[0]?.toUpperCase()}</span>}
            <span className="pp-row-label">{name}</span>
            <button type="button" className="btn-secondary set-unblock" disabled={busy === r.id} onClick={() => unblock(r)}>{t('hub.blocked_unblock')}</button>
          </div>
        )
      })}
    </div>
  )
}

/** Account: the email (read-only), then Delete account at the bottom, with its confirmation. */
function Account({ account, onDeleteAccount }) {
  const { t } = useTranslation(['profile', 'common'])
  const [confirm, setConfirm] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  useBackLayer(confirm, () => !busy && setConfirm(false))
  const del = async () => {
    setBusy(true); setError(null)
    try { await deleteAccount(); onDeleteAccount?.() } catch (err) { setError(err.message ?? t('errors.generic')) } finally { setBusy(false) }
  }
  return (
    <div className="set-account">
      {/* A plain row, not an input (2026-12-03 critique): the address can't be changed here. */}
      {account.email && <div className="set-email-row"><small>{t('fields.email')}</small><span>{account.email}</span></div>}
      <div className="set-danger">
        <b>{t('deleteAccount')}</b>
        <p className="dc-muted">{t('hub.deleteLine')}</p>
        <button type="button" className="set-delete" onClick={() => { setConfirm(true); setError(null) }}><Icon name="trash-outline" size={18} />{t('deleteAccount')}</button>
      </div>
      {confirm && (
        <div className="delete-account-overlay" onClick={() => !busy && setConfirm(false)}>
          <div className="delete-account-sheet" onClick={e => e.stopPropagation()}>
            <p className="delete-account-icon" style={{ color: 'var(--warning)' }}><Icon name="warning-outline" size={32} /></p>
            <h3 className="delete-account-title">{t('delete.title')}</h3>
            <p className="delete-account-body">{t('delete.body')}<br /><br /><strong>{t('delete.irreversible')}</strong></p>
            {error && <p className="delete-account-error">{error}</p>}
            <button className="delete-account-confirm" onClick={del} disabled={busy}>{busy ? t('delete.deleting') : t('delete.confirm')}</button>
            <button className="delete-account-cancel" onClick={() => setConfirm(false)} disabled={busy}>{t('delete.cancel')}</button>
          </div>
        </div>
      )}
    </div>
  )
}
