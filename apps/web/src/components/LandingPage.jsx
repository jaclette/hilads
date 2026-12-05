import { useRef, useEffect } from 'react'
import { useTranslation } from 'react-i18next'
import { track } from '../lib/analytics'
import Logo from './Logo'
import Icon from './Icon'
import { cityFlag } from '../cityMeta'
import { eventIcon, CHALLENGE_TYPE_ICONS } from '../lib/icons'
import { formatTime } from '../eventUtils'

// ── Avatar palette - same set as App.jsx ─────────────────────────────────────

const AVATAR_PALETTES = [
  ['#E14D2A', '#F7941D'],
  ['#6C63FF', '#A78BFA'],
  ['#059669', '#34D399'],
  ['#DB2777', '#F472B6'],
  ['#D97706', '#FCD34D'],
  ['#7C3AED', '#C4B5FD'],
  ['#0891B2', '#67E8F9'],
  ['#DC2626', '#FCA5A5'],
]
function avatarColors(name) {
  const hash = (name || '?').split('').reduce((acc, ch) => acc + ch.charCodeAt(0), 0)
  return AVATAR_PALETTES[hash % AVATAR_PALETTES.length]
}

// Render a translated string that contains "\n" as <br/>-separated lines.
function nl2br(text) {
  return String(text).split('\n').map((line, i) => (
    <span key={i}>{i > 0 && <br />}{line}</span>
  ))
}

// Icon + number for the "How it works" steps - text (title/desc) comes from i18n.
const HOW_META = [
  { icon: 'earth-outline', num: '01' },
  { icon: 'flame-outline', num: '02' },
  { icon: 'hand-right-outline', num: '03' },
]

// ── Join form card (shared between hero + footer CTA) ─────────────────────────


function JoinCard({ city, cityCountry, geoState, nickname, setNickname, handleJoin, previewLiveCount, previewEventCount = 0, previewTopicCount = 0, previewChallengeCount = 0, previewChallenges = [], previewTopics = [], previewEvents = [], previewTimezone = 'UTC', onOpenCityPicker, retryGeo, onSignUp, onSignIn, autoFocus = false, variant = 'primary' }) {
  const { t } = useTranslation('landing')
  const noGeo = geoState === 'denied' || geoState === 'error'
  const [c1, c2] = avatarColors(nickname || 'A')

  return (
    <div className="ob-card lp-join-card">
      {/* City info */}
      <div className="ob-city-block">
        {city ? (
          <>
            <span className="ob-city-name">
              {city}{' '}
              <span style={{ fontSize: '0.8em', verticalAlign: 'middle', WebkitTextFillColor: 'initial' }}>
                {cityFlag(cityCountry)}
              </span>
            </span>
            <div className="ob-activity-block">
              <span className="ob-activity-line">
                {t('join.peopleLive', { count: previewLiveCount })}
              </span>
              {previewChallengeCount > 0 && (
                <span className="ob-activity-line">
                  {t('join.challenges', { count: previewChallengeCount })}
                </span>
              )}
              {previewEventCount > 0 && (
                <span className="ob-activity-line">
                  {t('join.events', { count: previewEventCount })}
                </span>
              )}
              {previewTopicCount > 0 && (
                <span className="ob-activity-line">
                  {t('join.hangouts', { count: previewTopicCount })}
                </span>
              )}
            </div>
            {previewChallenges.length > 0 && (
              <div className="ob-events-preview ob-challenges-preview">
                {previewChallenges.map(ch => (
                  <div key={ch.id} className="ob-event-row ob-challenge-row">
                    <span className="ob-event-title">
                      <Icon name={CHALLENGE_TYPE_ICONS[ch.challenge_type] ?? 'flame-outline'} size="1em" /> {ch.title}
                    </span>
                  </div>
                ))}
              </div>
            )}
            {previewEvents.length > 0 && (
              <div className="ob-events-preview">
                {previewEvents.map(e => (
                  <div key={e.id} className="ob-event-row">
                    <span className="ob-event-title">
                      <Icon name={eventIcon(e.event_type)} size="1em" /> {e.title}
                    </span>
                    <span className="ob-event-time">
                      {formatTime(e.starts_at, previewTimezone)}
                    </span>
                  </div>
                ))}
              </div>
            )}
            {previewTopics.length > 0 && (
              <div className="ob-events-preview ob-topics-preview">
                {previewTopics.map(topic => (
                  <div key={topic.id} className="ob-event-row ob-topic-row">
                    <span className="ob-event-title"><Icon name="chatbubbles-outline" size="1em" /> {topic.title}</span>
                    {(topic.message_count ?? 0) > 0 && (
                      <span className="ob-event-time">{t('join.replies', { count: topic.message_count })}</span>
                    )}
                  </div>
                ))}
              </div>
            )}
          </>
        ) : noGeo ? (
          <p className="ob-geo-headline">{nl2br(t('join.pickCity'))}</p>
        ) : (
          <span className="ob-locating">{t('join.locating')}</span>
        )}
      </div>

      <div className="ob-sep" />

      {/* Form */}
      <form
        className="ob-form"
        onSubmit={noGeo ? (e) => { e.preventDefault(); onOpenCityPicker() } : handleJoin}
      >
        {noGeo ? (
          <>
            <button type="submit" className="ob-btn btn-primary">{t('join.browseCities')}</button>
            <label className="ob-label" style={{ marginTop: 'var(--sp-4)' }}>{t('join.yourName')}</label>
            <div className="ob-input-row">
              <span
                className="ob-avatar-preview"
                style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}
              >
                {(nickname[0] || 'A').toUpperCase()}
              </span>
              <input
                className="ob-input"
                type="text"
                value={nickname}
                onChange={e => setNickname(e.target.value)}
                maxLength={20}
                placeholder={t('join.namePlaceholder')}
              />
            </div>
            {typeof navigator !== 'undefined' && navigator.geolocation && (
              <button type="button" className="ob-geo-retry" onClick={retryGeo}>
                {geoState === 'error' ? t('join.tryAgain') : t('join.useLocation')}
              </button>
            )}
          </>
        ) : (
          <>
            <label className="ob-label">{t('join.yourName')}</label>
            <div className="ob-input-row">
              <span
                className="ob-avatar-preview"
                style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}
              >
                {(nickname[0] || 'A').toUpperCase()}
              </span>
              <input
                className="ob-input"
                type="text"
                value={nickname}
                onChange={e => setNickname(e.target.value)}
                maxLength={20}
                autoFocus={autoFocus}
                placeholder={t('join.namePlaceholder')}
              />
            </div>
            <button type="submit" className={`ob-btn ${variant === 'secondary' ? 'btn-secondary' : 'btn-primary'}`}>
              {city ? t('join.joinCity', { city }) : t('join.joinChat')}
            </button>
          </>
        )}
        <p className="ob-hint">{t('join.hint')}</p>
      </form>

      {/* Auth section */}
      <div className="jc-auth">
        <div className="jc-auth-divider">
          <span className="jc-auth-divider-text">{t('join.keepIdentity')}</span>
        </div>
        <div className="jc-auth-actions">
          <button className="jc-auth-signup" onClick={onSignUp}>
            {t('join.createAccount')}
          </button>
          <button className="jc-auth-signin" onClick={onSignIn}>
            {t('join.logIn')}
          </button>
        </div>
        <p className="jc-auth-hint">{t('join.authHint')}</p>
      </div>
    </div>
  )
}

// ── Phone frame wrapper ────────────────────────────────────────────────────────

function PhoneFrame({ children }) {
  return (
    <div className="lp-phone">
      <div className="lp-phone-notch" />
      <div className="lp-phone-screen">
        {children}
      </div>
    </div>
  )
}

// ── Local mockup: "Host your spot" event creation ─────────────────────────────
// NOTE: mockup content is decorative app-preview imagery - left in English on
// purpose (it mimics user-generated data, which is never translated).

function LocalMockup() {
  return (
    <PhoneFrame>
      <div className="lp-app-header">
        <span className="lp-app-back"><Icon name="chevron-back" size="1em" /></span>
        <span className="lp-app-title">Launch a challenge</span>
      </div>
      <div className="lp-phone-body">
        <div className="lp-mock-section-label">WHO'S IT FOR?</div>
        <div className="lp-mock-presets">
          <div className="lp-mock-preset">
            <span className="lp-mock-preset-emoji"><Icon name="home-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Locals</span>
          </div>
          <div className="lp-mock-preset lp-mock-preset--on">
            <span className="lp-mock-preset-emoji"><Icon name="airplane-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Travelers</span>
          </div>
        </div>

        <div className="lp-mock-section-label">TYPE</div>
        <div className="lp-mock-presets">
          <div className="lp-mock-preset lp-mock-preset--on">
            <span className="lp-mock-preset-emoji"><Icon name="restaurant-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Food</span>
          </div>
          <div className="lp-mock-preset">
            <span className="lp-mock-preset-emoji"><Icon name="location-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Place</span>
          </div>
          <div className="lp-mock-preset">
            <span className="lp-mock-preset-emoji"><Icon name="color-palette-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Culture</span>
          </div>
        </div>

        <div className="lp-mock-field-label">YOUR CHALLENGE</div>
        <div className="lp-mock-field">Find me the best ramen in town</div>

        <div className="lp-mock-field-label">AND THEN?</div>
        <div className="lp-mock-field">...and come share it with me 🍜</div>

        {/* Privacy pill - same Public / Friends shape as the real form, so
            prospective users see the new control on the landing tile and
            don't get surprised post-signup. Decorative; mirrors the live UI. */}
        <div className="lp-mock-section-label">WHO CAN SEE THIS?</div>
        <div className="lp-mock-presets">
          <div className="lp-mock-preset lp-mock-preset--on">
            <span className="lp-mock-preset-emoji"><Icon name="earth-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Public</span>
          </div>
          <div className="lp-mock-preset">
            <span className="lp-mock-preset-emoji"><Icon name="people-outline" size="1em" /></span>
            <span className="lp-mock-preset-label">Friends</span>
          </div>
        </div>
      </div>
      <div className="lp-mock-submit lp-mock-submit--local">Launch challenge</div>
    </PhoneFrame>
  )
}

// ── Exploring mockup: Hot / Events feed ───────────────────────────────────────
// Decorative app-preview - left in English (mimics user data). See note above.

function ExploringMockup() {
  return (
    <PhoneFrame>
      <div className="lp-app-header lp-app-header--explore">
        <span className="lp-app-city"><Icon name="flame-outline" size="1em" /> Now · Barcelona 🇪🇸</span>
        <span className="lp-app-count"><Icon name="ellipse" size="0.6em" /> 14 online</span>
      </div>
      <div className="lp-phone-body">

        <div className="lp-mock-card lp-mock-card--recurring">
          <div className="lp-mock-badges">
            <span className="lp-mock-badge lp-mock-badge--recur">FOOD CHALLENGE</span>
            <span className="lp-mock-badge lp-mock-badge--live">LIVE</span>
          </div>
          <div className="lp-mock-card-title"><Icon name="restaurant-outline" size="1em" /> Find me the best ramen in town</div>
          <div className="lp-mock-card-meta">by Marta · for travelers</div>
          <div className="lp-mock-card-footer">
            <span className="lp-mock-going">2 / 3 taken on</span>
            <span className="lp-mock-join lp-mock-join--live">Accept</span>
          </div>
        </div>

        <div className="lp-mock-card">
          <div className="lp-mock-card-title"><Icon name="location-outline" size="1em" /> Show me the best sunset spot</div>
          <div className="lp-mock-card-meta">by Luis · for travelers</div>
          <div className="lp-mock-card-footer">
            <span className="lp-mock-going">0 / 5 taken on</span>
            <span className="lp-mock-join">Accept</span>
          </div>
        </div>

        <div className="lp-mock-card">
          <div className="lp-mock-card-title"><Icon name="color-palette-outline" size="1em" /> A real local music night</div>
          <div className="lp-mock-card-meta">by Sofia · for travelers</div>
          <div className="lp-mock-card-footer">
            <span className="lp-mock-going">1 / 4 taken on</span>
            <span className="lp-mock-join">Accept</span>
          </div>
        </div>

        <div className="lp-mock-activity">
          <span className="lp-mock-activity-dot" />
          jack accepted Marta's challenge
        </div>

      </div>
      <div className="lp-mock-submit lp-mock-submit--exploring">See live challenges</div>
    </PhoneFrame>
  )
}

// ── Store badge button ─────────────────────────────────────────────────────────

// Apple logo as inline SVG. The U+F8FF Apple glyph only renders on Apple
// devices (tofu elsewhere), so we draw it - crisp on every platform, sized to
// match the Google Play ▶ glyph and tinted via currentColor.
function AppleIcon() {
  return (
    <svg viewBox="0 0 384 512" width="20" height="24" fill="currentColor" aria-hidden="true" focusable="false">
      <path d="M318.7 268.7c-.2-36.7 16.4-64.4 50-84.8-18.8-26.9-47.2-41.7-84.7-44.6-35.5-2.8-74.3 20.7-88.5 20.7-15 0-49.4-19.7-76.4-19.7C63.3 141.2 4 184.8 4 273.5q0 39.3 14.4 81.2c12.8 36.7 59 126.7 107.2 125.2 25.2-.6 43-17.9 75.8-17.9 31.8 0 48.3 17.9 76.4 17.9 48.6-.7 90.4-82.5 102.6-119.3-65.2-30.7-61.7-90-61.7-91.9zm-56.6-164.2c27.3-32.4 24.8-61.9 24-72.5-24.1 1.4-52 16.4-67.9 34.9-17.5 19.8-27.8 44.3-25.6 71.9 26.1 2 49.9-11.4 69.5-34.3z"/>
    </svg>
  )
}

function StoreBadge({ icon, top, bottom, href, ariaLabel }) {
  const inner = (
    <>
      <span className="lp-store-icon">{icon}</span>
      <span className="lp-store-label">
        <span className="lp-store-top">{top}</span>
        <strong className="lp-store-bottom">{bottom}</strong>
      </span>
    </>
  )
  if (href) {
    return (
      <a className="lp-store-btn lp-store-btn--live" href={href} target="_blank" rel="noopener noreferrer" aria-label={ariaLabel}>
        {inner}
      </a>
    )
  }
  return (
    <button className="lp-store-btn" disabled title="Coming soon">
      {inner}
    </button>
  )
}

// ── Landing page ──────────────────────────────────────────────────────────────

export default function LandingPage({
  city, cityCountry, geoState,
  nickname, setNickname,
  handleJoin,
  previewLiveCount,
  previewEventCount = 0,
  previewTopicCount = 0,
  previewChallengeCount = 0,
  previewChallenges = [],
  previewTopics = [],
  previewEvents = [],
  previewTimezone = 'UTC',
  onSignUp, onSignIn, onOpenCityPicker, retryGeo,
}) {
  const { t } = useTranslation('landing')
  const { t: tw } = useTranslation('challenge')
  const heroJoinRef = useRef(null)

  useEffect(() => {
    track('legacy_landing_viewed')
  }, [])

  function scrollToJoin() {
    heroJoinRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }

  function handleJoinWithTracking(e) {
    track('clicked_join_city', { city: city ?? null, entry_mode: 'guest' })
    handleJoin(e)
  }

  function handleSignUp() {
    track('clicked_sign_up')
    onSignUp()
  }

  function handleSignIn() {
    track('clicked_sign_in')
    onSignIn()
  }

  const localBullets     = t('local.bullets',     { returnObjects: true })
  const exploringBullets = t('exploring.bullets', { returnObjects: true })
  const howSteps         = t('how.steps',          { returnObjects: true })
  const conceptRules     = t('concept.rules',      { returnObjects: true })

  return (
    <div className="lp">

      {/* ── 1. HERO ─────────────────────────────────────────────────────────── */}
      <section className="lp-hero">
        <div className="lp-hero-brand">
          <Logo variant="wordmark" size="lg" />
        </div>

        {/* SPEC 10.1: the hero says why Hilads is unique, the tagline under it what you do. */}
        <h1 className="lp-hero-h1">{tw('dc.worlds.tagline')}</h1>
        <p className="lp-hero-tagline">{t('stories.tagline')}</p>

        <p className="lp-hero-sub">
          {nl2br(t('hero.sub'))}
        </p>

        {/* PRIMARY CTA - download the native app. Promoted above the web-app
            entry: warm bio-link traffic has already seen the native experience
            in the promo video, and the web app lacks push (poor retention). */}
        <div className="lp-hero-stores lp-hero-stores--primary">
          <StoreBadge icon={<AppleIcon />} top={t('hero.storeDownloadOn')} bottom="App Store" href="https://apps.apple.com/app/id6768905591" ariaLabel="Download Hilads on the App Store" />
          <StoreBadge icon="▶" top={t('hero.storeGetItOn')} bottom="Google Play" href="https://play.google.com/store/apps/details?id=com.hilads.app" ariaLabel="Download Hilads on Google Play" />
        </div>

        {/* SECONDARY - take a look in the browser without installing. Demoted:
            the web app stays available (good for cold SEO traffic) but is no
            longer the dominant action. */}
        <p className="lp-hero-preview-label">{t('hero.orPreview')}</p>
        <div ref={heroJoinRef} className="lp-hero-join lp-hero-join--secondary">
          <JoinCard
            city={city}
            cityCountry={cityCountry}
            geoState={geoState}
            nickname={nickname}
            setNickname={setNickname}
            handleJoin={handleJoinWithTracking}
            previewLiveCount={previewLiveCount}
            previewEventCount={previewEventCount}
            previewTopicCount={previewTopicCount}
            previewChallengeCount={previewChallengeCount}
            previewChallenges={previewChallenges}
            previewTopics={previewTopics}
            previewEvents={previewEvents}
            previewTimezone={previewTimezone}
            onOpenCityPicker={onOpenCityPicker}
            retryGeo={retryGeo}
            onSignUp={handleSignUp}
            onSignIn={handleSignIn}
            variant="secondary"
          />
        </div>

        <div className="lp-scroll-hint" aria-hidden="true"><Icon name="chevron-down" size={20} /></div>
      </section>

      {/* ── 2. SPLIT - Local vs Exploring ───────────────────────────────────── */}
      <section className="lp-split-section">

        {/* Local - text left, phone right */}
        <div className="lp-split-row lp-split-row--local">
          <div className="lp-split-text">
            <div className="lp-split-badge">{t('local.badge')}</div>
            <h2 className="lp-split-title">{t('local.title')}</h2>
            <p className="lp-split-tagline">{t('local.tagline')}</p>
            <ul className="lp-split-bullets">
              {localBullets.map((b, i) => <li key={i}>{b}</li>)}
            </ul>
            <button className="lp-split-cta lp-split-cta--local" onClick={scrollToJoin}>
              {t('local.cta')}
            </button>
          </div>
          <div className="lp-split-visual">
            <LocalMockup />
          </div>
        </div>

        {/* Exploring - phone left, text right */}
        <div className="lp-split-row lp-split-row--exploring">
          <div className="lp-split-visual">
            <ExploringMockup />
          </div>
          <div className="lp-split-text">
            <div className="lp-split-badge lp-split-badge--exploring">{t('exploring.badge')}</div>
            <h2 className="lp-split-title">{t('exploring.title')}</h2>
            <p className="lp-split-tagline">{t('exploring.tagline')}</p>
            <ul className="lp-split-bullets lp-split-bullets--exploring">
              {exploringBullets.map((b, i) => <li key={i}>{b}</li>)}
            </ul>
            <button className="lp-split-cta lp-split-cta--exploring" onClick={scrollToJoin}>
              {t('exploring.cta')}
            </button>
          </div>
        </div>

      </section>

      {/* ── 2b. INTERNATIONAL - cross-city growth lane ──────────────────────
          Hero is local-flavored (the soul of the app). This section frames
          International as the always-available alternative that keeps every
          city alive when local activity is quiet. Tagline + 3 bullets +
          single CTA back to join. No phone mockup here - text-heavy by
          design so the page rhythm alternates with the visual-heavy split
          rows above. */}
      <section className="lp-section lp-international">
        <div className="lp-international-inner">
          <div className="lp-international-text">
            <div className="lp-international-badge">{t('international.badge')}</div>
            <h2 className="lp-international-tagline">{t('international.tagline')}</h2>
            <p className="lp-international-sub">{t('international.sub')}</p>
            <ul className="lp-international-bullets">
              {(t('international.bullets', { returnObjects: true }) ?? []).map((b, i) => (
                <li key={i}>{b}</li>
              ))}
            </ul>
            <button className="lp-split-cta lp-split-cta--exploring" onClick={scrollToJoin}>
              {t('international.cta')}
            </button>
          </div>
          {/* PR50 - real-product screenshot of an international challenge
              channel (Berlin food challenge, "find me the best kebab")
              so the section ships with the same visual rhythm as the
              local + exploring rows above, instead of being text-only. */}
          <div className="lp-international-visual">
            <img
              src="/landing/intl-challenge.png"
              alt={t('international.badge')}
              className="lp-international-screenshot"
              loading="lazy"
              decoding="async"
            />
          </div>
        </div>
      </section>

      {/* ── 3. HOW IT WORKS ─────────────────────────────────────────────────── */}
      <section className="lp-section lp-how">
        <p className="lp-section-eyebrow">{t('how.eyebrow')}</p>
        <h2 className="lp-section-title">{t('how.title')}</h2>

        <div className="lp-steps">
          {HOW_META.map((m, i) => (
            <div key={m.num} className="lp-step">
              <span className="lp-step-icon" style={{ color: 'var(--primary-text)' }}><Icon name={m.icon} size={32} /></span>
              <span className="lp-step-num">{m.num}</span>
              <h3 className="lp-step-title">{howSteps[i]?.title}</h3>
              <p className="lp-step-desc">{nl2br(howSteps[i]?.desc ?? '')}</p>
            </div>
          ))}
        </div>
      </section>

      {/* ── 3. STATS ────────────────────────────────────────────────────────── */}
      <section className="lp-section lp-stats">
        <div className="lp-stats-grid">
          <div className="lp-stat">
            <span className="lp-stat-value lp-stat-live">
              <span className="lp-stat-pulse" />
              {previewLiveCount}+
            </span>
            <span className="lp-stat-label">{t('stats.peopleLive')}</span>
          </div>
          <div className="lp-stat">
            <span className="lp-stat-value">20+</span>
            <span className="lp-stat-label">{t('stats.cities')}</span>
          </div>
          <div className="lp-stat">
            <span className="lp-stat-value">500+</span>
            <span className="lp-stat-label">{t('stats.eventsCreated')}</span>
          </div>
          <div className="lp-stat">
            <span className="lp-stat-value">0</span>
            <span className="lp-stat-label">{t('stats.signupsNeeded')}</span>
          </div>
        </div>
      </section>

      {/* ── 5. CONCEPT ──────────────────────────────────────────────────────── */}
      <section className="lp-section lp-concept">
        <div className="lp-concept-inner">
          <h2 className="lp-concept-h2">
            {nl2br(t('concept.title'))}
          </h2>
          <div className="lp-concept-rules">
            {conceptRules.map((r, i) => <p key={i}>{r}</p>)}
          </div>
        </div>
      </section>

      {/* ── 6. SEO ──────────────────────────────────────────────────────────── */}
      <section className="lp-section lp-seo" aria-label="About Hilads">
        <p className="lp-seo-body">
          {t('seo')}
        </p>
      </section>

      {/* ── 7. DOWNLOAD ─────────────────────────────────────────────────────── */}
      <section className="lp-section lp-download">
        <p className="lp-section-eyebrow">{t('download.eyebrow')}</p>
        <h2 className="lp-section-title">{t('download.title')}</h2>
        <p className="lp-download-sub">{t('download.sub')}</p>
        <div className="lp-store-badges">
          <StoreBadge icon="▶" top={t('hero.storeGetItOn')} bottom="Google Play" href="https://play.google.com/store/apps/details?id=com.hilads.app" ariaLabel="Download Hilads on Google Play" />
          <StoreBadge icon={<AppleIcon />} top={t('hero.storeDownloadOn')} bottom="App Store" href="https://apps.apple.com/app/id6768905591" ariaLabel="Download Hilads on the App Store" />
        </div>
      </section>

      {/* ── 7. REPEAT CTA ───────────────────────────────────────────────────── */}
      <section className="lp-section lp-cta">
        <p className="lp-section-eyebrow">{t('repeat.eyebrow')}</p>
        <h2 className="lp-section-title">
          {city ? t('repeat.titleCity', { city }) : t('repeat.titleGeneric')}
        </h2>
        <JoinCard
          city={city}
          cityCountry={cityCountry}
          geoState={geoState}
          nickname={nickname}
          setNickname={setNickname}
          handleJoin={handleJoinWithTracking}
          previewLiveCount={previewLiveCount}
          previewEventCount={previewEventCount}
          previewTopicCount={previewTopicCount}
          previewChallengeCount={previewChallengeCount}
          previewChallenges={previewChallenges}
          previewTopics={previewTopics}
          previewEvents={previewEvents}
          previewTimezone={previewTimezone}
          onOpenCityPicker={onOpenCityPicker}
          retryGeo={retryGeo}
          onSignUp={handleSignUp}
          onSignIn={handleSignIn}
        />
      </section>

      {/* ── FOOTER ──────────────────────────────────────────────────────────── */}
      <footer className="lp-footer">
        <Logo variant="icon" size="sm" />
        {/* Brand tagline - fixed English. */}
        <span className="lp-footer-tagline">{t('stories.tagline')}</span>
        {/* Data credits (CC BY). */}
        <span className="lp-footer-credit">City data © <a href="https://www.geonames.org" target="_blank" rel="noopener noreferrer">GeoNames</a> (CC BY 4.0) · Maps © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a></span>
      </footer>

    </div>
  )
}
