import TranslateLink from './components/TranslateLink'
import { thumbUrl } from './lib/imageThumb'
import { loadGuestKey, saveGuestKey } from './lib/guestKey'
import { useState, useEffect, useLayoutEffect, useRef, useMemo, lazy, Suspense } from 'react'
import { useTranslation } from 'react-i18next'
import i18n, { SUPPORTED, DEFAULT_LOCALE } from './i18n'
import { localizeCityName, shortCityName } from './i18n/cityName'
import { CityFlag, CityName } from './components/CityName'
import { CityBubble, HelloLine, WorldBubble } from './components/TitleShapes'
import { cityGreeting } from './i18n/greetings'
import { track, trackDeferred, identifyUser, setAnalyticsContext, resetAnalytics } from './lib/analytics'
import { useProfileCompletion } from './lib/profileCompletion'
import FlashToast from './components/FlashToast'
import { requestFeatureLocation } from './lib/gpsFeature'
import { answerStarted, isFirstDay, questionSeen } from './lib/questionEvents'
import { createGuestSession, resolveLocation, reverseGeocodeCountry, fetchMessages, fetchLeanMessages, sendMessage, fetchChannels, fetchMessageBadges, joinChannel, uploadImage, sendImageMessage, fetchEvents, fetchCityEvents, fetchCityTopics, fetchNowFeed, fetchUpcomingEvents, createTopic, fetchCityMembers, fetchCityAmbassadors, fetchEventMessages, sendEventMessage, sendEventImageMessage, fetchEventParticipants, fetchEventGoingList, toggleEventParticipation, authMe, authLogout, deleteAccount, createOrGetDirectConversation, fetchConversations, fetchConversationsUnread, markEventRead, fetchCityBySlug, fetchEventById, fetchTopicById, fetchChallengeById, fetchShowcaseItem, createChallenge, fetchCityChallenges, fetchEventInspiration, fetchUnreadCount, fetchMyEvents, deleteEvent, fetchUserEvents, fetchUserFriends, authForgotPassword, authValidateResetToken, authResetPassword, toggleChannelReaction, fetchCanCreateEvent, EventLimitReachedError, fetchHangoutParticipants, updateTopic, deleteTopic, setCurrentCity, editChannelMessage, deleteChannelMessage, editDmMessage, deleteDmMessage, fetchWorldMessages, sendWorldMessage, toggleWorldReaction, fetchWorldActivity, fetchWorldArrivals, markChannelRead, fetchUnread, fetchDailyProofStates, prefetchDailyToday , onHiHeader, markPlanRead } from './api'
import EventLimitReachedScreen from './components/EventLimitReachedScreen'
import Lightbox from './components/Lightbox'
import { ArrivalsBar, ArrivalsSheet } from './components/ArrivalsBar'
import ExampleEventCard from './components/ExampleEventCard'
import AppMapCard from './components/AppMapCard'
import { deviceStore } from './components/map/spotsShared'
import { openAppModal } from './components/AppModal'
import TodayScreen, { preloadTodayHero } from './components/today/TodayScreen'
import { LogoHat, SeasonalDayIcon, TabGhost, useEventFeature, useSeasonalLive } from './components/event/seasonal'
import PassportScreen from './components/passport/PassportScreen'
import { NextPlanRow, PlanLine, QuestionCard, ScrollToLatest, WinnerNewsLine } from './components/chat/HiRows'
import HiQuestionScreen from './components/hi/HiQuestionScreen'
import SeasonResultGate from './components/SeasonResultGate'
import { FriendsScreen, MyPhotosScreen, MySpotsScreen } from './components/passport/FriendsScreens'
import InviteScreen from './components/passport/InviteScreen'
import VisitorsScreen from './components/passport/VisitorsScreen'
import { ContestPrize } from './components/contest/ContestScreen'
import TripScreen from './components/contest/TripScreen'
import CalendarScreen from './components/daily/CalendarScreen'
import { ProposeScreen, TwistScreen, ProposalsScreen } from './components/daily/ProposalScreens'
import { DailyContext, VoteButton, LocalPassBadge, seedStates, useHere, useOriginal, OriginalToggle, getLastToday } from './components/daily/dailyShared'
import { CommentButton, CommentPreview, PhotoCommentsHost, openPhotoComments } from './components/daily/PhotoCommentsSheet'
import { LikesHost } from './components/daily/LikesSheet'
import { ReactionsHost, openReactions, useLongPress } from './components/chat/ReactionsSheet'
import { DualPhoto, selfieOf } from './components/daily/DualPhoto'
import { bindCommentsSocket } from './components/daily/comments'
import { themeColor } from './components/joy/Joy'
import PeopleRow from './components/chat/PeopleRow'
import DailyPinBar from './components/chat/DailyPinBar'
import QuickStart from './components/chat/QuickStart'
import { createSocket } from './socket'
import { cityFlag } from './cityMeta'
import Icon, { hasIcon } from './components/Icon'
import { useContestTab } from './components/contest/useContestTab'
import { THEME_ICON, eventIcon, VIBE_ICONS, TOPIC_ICONS, CHALLENGE_TYPE_ICONS } from './lib/icons'
import { badgeLabel } from './badgeMeta'
import { getTimeLabel, getEventLocation, getEventMapsUrl, formatTime, eventSlug, osmPointUrl } from './eventUtils'
import { haversineMeters, formatDistance } from './distance'
import { formatExpiresIn } from './expiry'
import { usePrefersReducedMotion } from './hooks/usePrefersReducedMotion'
import Logo from './components/Logo'
import { setTheme, getStoredTheme } from './lib/theme'
import { updateProfile, setNetHint } from './api'
import { searchCities, pickCity, setMyCity } from './api'
import LandingPage from './components/LandingPage'
import StoriesLanding from './components/StoriesLanding'
import TodayLanding from './components/TodayLanding'
import { openPhotoPicker, requestPlay, setPlayContext } from './lib/webPlay'
import { openPhotoRules } from './lib/photoRules'
import { prefetchHub } from './lib/hiHubStore'
import { guessCity } from './lib/landingCity.mjs'
import { campaignTags } from './lib/utm'
import { FEATURED_CITY, MIN_LIVE_COUNT } from './config/featuredCity'
import { saigonRecheckOutcome } from './lib/saigonRecheck'
import AttendeeAvatars from './components/AttendeeAvatars'
import useMentions from './hooks/useMentions'
import { splitContentByMentions } from './lib/mentions'
import { countryToFlag } from './lib/countryFlag'
import { linkifyText, extractFirstUrl } from './linkify.jsx'
import LinkPreviewCard from './components/LinkPreviewCard'
import ScoreCelebrationLaunchGate from './components/ScoreCelebrationLaunchGate'
import ChallengeResultLaunchGate from './components/ChallengeResultLaunchGate'
import ThumbImg from './components/ThumbImg'
import { ReactionPills, ReplyPreview, MessageActionBubble, CopyTranslateText, ChatPhotoReportSheet } from './components/MessageActions'
import { Marquee } from './components/Marquee'
import AuthScreen from './components/AuthScreen'
import SignUpSheet from './components/SignUpSheet'
import AccountWelcome from './components/AccountWelcome'
import PromoAsk from './components/PromoAsk'
import ForgotPasswordScreen from './components/ForgotPasswordScreen'
import ResetPasswordScreen from './components/ResetPasswordScreen'
import VerifyEmailScreen from './components/VerifyEmailScreen'
import GuestProfileCard from './components/GuestProfileCard'
import AppearanceLanguageCard from './components/AppearanceLanguageCard'
import ShowcasePreviewModal from './components/ShowcasePreviewModal'
import { fetchIncomingFriendRequestCount } from './api'
import { fetchLeaderboard } from './api'
import BackButton from './components/BackButton'
import DeleteAccountPage from './components/DeleteAccountPage'
import InstallPromptBanner from './components/InstallPromptBanner'
import useBeforeInstallPrompt from './hooks/useBeforeInstallPrompt'
import AppPromoBanner from './components/AppPromoBanner'
import AppPromoInterstitial from './components/AppPromoInterstitial'
import MessageComposer from './components/MessageComposer'
import ShareActionSheet from './components/ShareActionSheet'
import ReactionBurstLayer from './components/ReactionBurstLayer'
import { registerPush, unregisterPush } from './push'
import BellButton from './components/notifications/BellButton'
import HiButton from './components/hi/HiButton'
import MuteButton from './components/hi/MuteButton'
import { useHiCountsSync, bumpHi } from './lib/hiCounts'
import NotificationSettings from './components/notifications/NotificationSettings'
import { bumpNotifCounts, patchNotifCounts, refreshNotifCounts, useNotifCounts, useNotifCountsSync } from './lib/notifCounts'
import { markNotificationTypesRead } from './api'
import { themeName } from './components/map/spotsShared'
import { useBackLayer, useBackStack } from './lib/backLayers'
import { placeholderStyle } from './lib/thumbhash'

// Screens that are never the first one, in their own chunks (Leaflet and the map with the
// Map tab, the Daily stack, chats, profiles...): the first screen loads ~half the JavaScript.
// Each has its own boundary, so the rest of the app never blanks while a chunk loads.
function lazyScreen(load, { quiet = false } = {}) {
  const Screen = lazy(load)
  const Lazy = (props) => (
    <Suspense fallback={quiet ? null : <div className="lazy-screen" aria-busy="true"><span className="r6-spinner" /></div>}>
      <Screen {...props} />
    </Suspense>
  )
  Lazy.preload = load
  return Lazy
}
const MapScreen = lazyScreen(() => import('./components/map/MapScreen'))
const RanksScreen = lazyScreen(() => import('./components/ranks/RanksScreen'))
const RivalsScreen = lazyScreen(() => import('./components/daily/RivalsScreen'))
const ChallengeScreen = lazyScreen(() => import('./components/daily/ChallengeScreen'))
const CountriesScreen = lazyScreen(() => import('./components/daily/CountriesScreen'))
const StoriesScreen = lazyScreen(() => import('./components/daily/StoriesScreen'))
const ArchiveScreen = lazyScreen(() => import('./components/daily/ArchiveScreen'))
const IndexScreen = lazyScreen(() => import('./components/daily/IndexScreen'))
const PhotosScreen = lazyScreen(() => import('./components/daily/PhotosScreen'))
const NotificationsScreen = lazyScreen(() => import('./components/NotificationsScreen'))
const SettingsScreen = lazyScreen(() => import('./components/settings/SettingsScreen'))
const PublicProfileScreen = lazyScreen(() => import('./components/PublicProfileScreen'))
const VenueScreen = lazyScreen(() => import('./components/VenueScreen'))
const ConversationsScreen = lazyScreen(() => import('./components/ConversationsScreen'))
const DirectMessageScreen = lazyScreen(() => import('./components/DirectMessageScreen'))
const FriendRequestsScreen = lazyScreen(() => import('./components/FriendRequestsScreen'))
const HiScreen = lazyScreen(() => import('./components/hi/HiScreen'))
const CreateEventPage = lazyScreen(() => import('./components/CreateEventModal'))
const CreateTopicPage = lazyScreen(() => import('./components/CreateTopicPage'))
const TopicChatPage = lazyScreen(() => import('./components/TopicChatPage'))
const ChallengeChatPage = lazyScreen(() => import('./components/ChallengeChatPage'))
// The location picker (Leaflet): its own overlay, nothing to show while it loads.
const LocationPicker = lazyScreen(() => import('./components/LocationPicker'), { quiet: true })
// Once the first screen is in, the tabs' screens load in the background (the Map tab opens at once).
if (typeof window !== 'undefined') {
  window.addEventListener('load', () => setTimeout(() => {
    const go = () => { for (const s of [MapScreen, RanksScreen, NotificationsScreen, ChallengeScreen, PhotosScreen]) s.preload().catch(() => {}) }
    if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(go, { timeout: 5000 })
    else go()
  }, 10000), { once: true })
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function cityToSlug(name) {
  // Accents folded ("San José" → "san-jose", SEO audit 2026-12-03; the API accepts the older "san-jos" too,
  // and the prerender 301s it). Mirrors DailyRules::citySlug - keep in sync.
  return String(name || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[đĐ]/g, 'd').replace(/[øØ]/g, 'o').replace(/[łŁ]/g, 'l').replace(/ß/g, 'ss')
    .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
}

// Leading locale segment to strip from deep-link paths (Option A): ANY supported
// locale prefix, e.g. /fr, /es, /it, /pt-br, /zh-hans. Built from the canonical
// SUPPORTED list so adding a locale never desyncs the router - the old hardcoded
// (fr|vi|es) silently dropped /it, /de, … to the landing page. Longest-first +
// a segment-boundary lookahead so /zh-hant can't be shadowed by a shorter prefix.
const LOCALE_PREFIX_RE = new RegExp(
  `^/(${[...SUPPORTED].sort((a, b) => b.length - a.length).join('|')})(?=/|$)`
)

function parseDeepLink() {
  // Strip an optional leading locale segment - Option A localized routes resolve
  // to the same views as their un-prefixed English canonical. The locale itself
  // is read separately by src/i18n (resolveInitialLocale).
  const path = window.location.pathname.replace(LOCALE_PREFIX_RE, '') || '/'
  const params = new URLSearchParams(window.location.search)
  const cityMatch         = path.match(/^\/city\/([^/]+)$/)
  const cityPastMatch     = path.match(/^\/city\/([^/]+)\/past$/)
  const cityCategoryMatch = path.match(/^\/city\/([^/]+)\/([a-z]+)$/)
  // /event/:slug accepts both legacy bare 16-hex IDs AND slug-with-trailing-hex
  // formats - e.g. /event/cong-ca-phe-2e617620a3f3b6f7. The trailing 16 hex
  // chars are always extracted as the canonical ID via extractEventHex().
  const eventMatch     = path.match(/^\/event\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i)
  // /challenge/:slug accepts both bare hex AND slug+hex (same shape as events).
  // The SSR prerender renders the full SEO content; the SPA just joins the
  // host city on hydration so the user lands in a usable place.
  const challengeMatch = path.match(/^\/challenge\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i)
  // /challenge/{date}-{slug}: a past Daily Challenge's public page (the prerender
  // serves its photos); the app opens that day's challenge sheet.
  const dailyMatch     = path.match(/^\/challenge\/(\d{4}-\d{2}-\d{2})(?:-[a-z0-9-]+)?$/)
  const venueMatch     = path.match(/^\/venue\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i)
  const shortLinkMatch = path.match(/^\/e\/([a-f0-9]{16})$/)
  const topicMatch     = path.match(/^\/t\/([a-f0-9]{16})$/)
  // /c/:hex16 - AD-CREATIVE deep link. Unlike /challenge/:id (which silently
  // auto-joins into the app), this shows the STORIES landing with the challenge
  // highlighted on Screen 2; the primary CTA joins the user into that challenge.
  const landingChallengeMatch = path.match(/^\/c\/([a-f0-9]{16})$/)
  // /city/:slug/:category - SPA treats as a regular city deep-link; the
  // prerender handles the SEO-specific /category route. SPA hydration just
  // shows the city page. (Future: pre-apply category filter from link[2].)
  if (cityPastMatch)       return { type: 'past',          slug: cityPastMatch[1] }
  if (cityCategoryMatch)   return { type: 'city',          slug: cityCategoryMatch[1], category: cityCategoryMatch[2] }
  if (cityMatch)           return { type: 'city',          slug: cityMatch[1] }
  if (eventMatch)          return { type: 'event',         id: eventMatch[1] }
  if (challengeMatch)      return { type: 'challenge',     id: challengeMatch[1] }
  if (dailyMatch)          return { type: 'daily',         date: dailyMatch[1] }
  if (venueMatch)          return { type: 'venue',         id: venueMatch[1] }
  if (shortLinkMatch)      return { type: 'event',         id: shortLinkMatch[1] }
  if (topicMatch)          return { type: 'topic',         id: topicMatch[1] }
  if (landingChallengeMatch) return { type: 'landing_challenge', id: landingChallengeMatch[1] }
  if (path === '/leaderboard') return {
    type: 'leaderboard',
    scope:  params.get('scope')  ?? 'city',
    period: params.get('period') ?? 'month',
  }
  // The app's own screens (UX audit: a URL per screen, kept as the top screen changes).
  // A bare /world is the World tab's own address (Photos · Today · World); an older link carries ?scope / ?period.
  if (path === '/world')         return { type: 'leaderboard', scope: params.get('scope'), period: params.get('period') }
  if (path === '/passport')      return { type: 'passport' }
  // The campaign's Trip tab (and the older Launch Season addresses).
  if (path === '/trip' || path === '/launch-season' || path === '/contest') return { type: 'trip', section: params.get('section') ?? 'overview' }
  if (path === '/settings')      return { type: 'settings' }
  if (path === '/challenges')    return { type: 'challenges' }
  if (path === '/map')           return { type: 'map' }
  if (path === '/conversations') return { type: 'conversations' }
  // Hi: one place for conversations and people (?view=people&scope=city|world). Not /hi: that is the Hindi prefix.
  if (path === '/chats')         return { type: 'hi', view: params.get('view') === 'people' ? 'people' : params.get('view') === 'chats' ? 'chats' : undefined, scope: params.get('scope') === 'world' ? 'world' : params.get('scope') === 'city' ? 'city' : undefined }
  if (path === '/notifications') return { type: 'notifications' }
  if (path === '/friend-requests') return { type: 'friend-requests' }
  if (path === '/reset-password') return { type: 'reset-password', token: params.get('token') ?? '' }
  if (path === '/verify-email')   return { type: 'verify-email', token: params.get('token') ?? '' }
  if (path === '/forgot-password')   return { type: 'forgot-password' }
  if (path === '/delete-account')    return { type: 'delete-account' }
  return null
}

/**
 * Deep links a visitor may enter on WITHOUT an account - we auto-create a guest
 * session and join a city so they land on the content instead of LandingPage.
 *
 * 'challenges' and 'leaderboard' belong here: they render public city content,
 * and their deep link only sets openScreenOnJoinRef, which is consumed inside
 * handleJoin - so without an auto-join the flag is never read and the URL
 * dead-ends on the landing page (what /challenges did for every logged-out
 * visitor). conversations / notifications / friend-requests stay OFF this list
 * on purpose: they're personal surfaces that need a real account.
 */
// Bare hilads.live/ (any locale) opens the app on Today, like the app (W5):
// no stories landing. The landing stays for ad links (/c/…) and /join; a
// ?auth=signup visit still goes to sign-up.
function isBareHome(link) {
  if (link !== null) return false
  try { return !new URLSearchParams(window.location.search).get('auth') } catch { return true }
}

/**
 * The web's Today landing (2026-12-05): a new visitor on / (no account, no saved guest and city) sees
 * today's challenge and plays from there; nothing is created before Play or the email. Everyone else as before.
 */
function isTodayLandingVisit() {
  try {
    return isBareHome(parseDeepLink()) && !localStorage.getItem(AUTH_FLAG_KEY) && !loadIdentity()?.channelId && !loadGuestId()
  } catch { return false }
}

function isPublicEntryLink(link) {
  return !!link && [
    'city', 'event', 'topic', 'challenge', 'venue', 'past',
    'challenges', 'leaderboard', 'map', 'daily', 'passport',
  ].includes(link.type)
}

// Detect a shared INTERNAL Hilads link inside a chat message (leaderboard,
// challenge, Hi plan/event, Hi now/topic) so we can hide the raw URL and render a
// fun contextual CTA that opens it in-app. External links fall through to null
// (→ normal link-preview card). Returns { url, kind, id?, scope?, period? }.
function parseSharedHiladsLink(content) {
  if (!content) return null
  const m = content.match(/https?:\/\/\S+/i)
  if (!m) return null
  const url = m[0]
  let path
  try { path = new URL(url).pathname } catch { return null }
  path = path.replace(LOCALE_PREFIX_RE, '') || '/'
  if (/^\/leaderboard$/.test(path)) {
    const q = url.split('?')[1] || ''
    const get = (k) => { const mm = q.match(new RegExp('(?:^|&)' + k + '=([^&#]*)')); return mm ? decodeURIComponent(mm[1]) : null }
    return { url, kind: 'leaderboard', scope: get('scope') || 'city', period: get('period') || 'month' }
  }
  const qparam = (k) => { const mm = (url.split('?')[1] || '').match(new RegExp('(?:^|&)' + k + '=([^&#]*)')); return mm ? decodeURIComponent(mm[1]) : null }
  let mm
  if ((mm = path.match(/^\/challenge\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i))) return { url, kind: 'challenge', id: mm[1], campaign: qparam('c') === '1', scope: qparam('scope') || undefined }
  if ((mm = path.match(/^\/event\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i)) || (mm = path.match(/^\/e\/([a-f0-9]{16})$/i))) return { url, kind: 'event', id: mm[1] }
  if ((mm = path.match(/^\/(?:t|topic)\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i))) return { url, kind: 'topic', id: mm[1] }
  return null
}

// Prefix an internal path with the active locale so navigation stays in the
// localized cluster (Option A): from /fr/, an event link → /fr/event/…. The
// default locale (en) stays bare (x-default). parseDeepLink() strips the prefix
// on read, so this only affects what we write to the URL bar.
// Localized recurrence label from the event's structured fields. The backend's
// recurrence_label is English-only; build the display string here (event ns).
// Falls back to the server string for older payloads. Weekday names come from
// i18n (event.weekdays).
function formatRecurrence(ev) {
  const type = ev?.recurrence_type
  if (!type) return ev?.recurrence_label ?? null
  const T = (k, opts) => i18n.t(k, { ns: 'event', ...opts })
  if (type === 'daily') return T('recur.everyday')
  if (type === 'every_n_days') return T('recur.everyNDays', { count: ev.recurrence_interval ?? 1 })
  if (type === 'weekly') {
    const days = [...(ev.recurrence_weekdays ?? [])].sort((a, b) => a - b)
    if (days.length === 0) return T('recur.weekly')
    if (days.length === 7) return T('recur.everyday')
    const names = i18n.t('weekdays', { ns: 'event', returnObjects: true })
    return days.map((d) => (Array.isArray(names) ? names[d] : null) ?? '?').join(' · ')
  }
  return ev?.recurrence_label ?? null
}

function localizePath(path) {
  const lang = i18n.language
  if (!lang || lang === DEFAULT_LOCALE || !SUPPORTED.includes(lang)) return path
  if (!path.startsWith('/')) return path                       // leave hashes / absolute URLs
  if (path === `/${lang}` || path.startsWith(`/${lang}/`)) return path  // already prefixed
  return `/${lang}${path}`
}

// The URL shows where you are (a city, an event) for reloads, sharing and SEO.
// It REPLACES the current history entry, never adds one: history entries belong
// to the back layers (lib/backLayers), so browser back always closes the top
// layer. `state` is merged into the entry (hlHome: the entry was Today's).
let currentUrlPath = null
function setUrl(path, state = null) {
  const target = localizePath(path)
  currentUrlPath = target
  if (window.location.pathname !== target || state) {
    window.history.replaceState({ ...(window.history.state ?? {}), ...(state ?? {}) }, '', target)
  }
}

// ── Guest gate copy ────────────────────────────────────────────────────────────
// Centralised copy for every member-only action gate.
// All gates share the same UI; only the copy changes.

function setPageMeta(title, description) {
  document.title = title
  let desc = document.querySelector('meta[name="description"]')
  if (!desc) { desc = document.createElement('meta'); desc.name = 'description'; document.head.appendChild(desc) }
  desc.content = description
  let ogTitle = document.querySelector('meta[property="og:title"]')
  if (!ogTitle) { ogTitle = document.createElement('meta'); ogTitle.setAttribute('property', 'og:title'); document.head.appendChild(ogTitle) }
  ogTitle.content = title
  let ogDesc = document.querySelector('meta[property="og:description"]')
  if (!ogDesc) { ogDesc = document.createElement('meta'); ogDesc.setAttribute('property', 'og:description'); document.head.appendChild(ogDesc) }
  ogDesc.content = description
  let ogUrl = document.querySelector('meta[property="og:url"]')
  if (!ogUrl) { ogUrl = document.createElement('meta'); ogUrl.setAttribute('property', 'og:url'); document.head.appendChild(ogUrl) }
  ogUrl.content = window.location.href
}

/**
 * Build the share payload for a city. Centralised so every "Share city" button
 * (header chip, switch-city row, "Invite friends" feed prompt) renders the
 * same chat-thread-friendly copy.
 *
 * `text` is no longer threaded through to navigator.share - see share()
 * below for why. We keep it on the return shape only as a hint to any future
 * caller that wants to add an inline UI (e.g. a custom share modal). It does
 * NOT reach navigator.share.
 */
function composeCityShare(cityName) {
  const url   = `${window.location.origin}/city/${cityToSlug(cityName)}`
  // Web shares pass ONLY { title, url } to navigator.share (text is dropped to
  // keep Copy clean - see share() below), so the title is the one text field
  // the recipient sees in the share dialog. Lead with the brand name so the
  // app is recommendable by name. The OG preview still supplies the city +
  // live-activity description from the page itself. The tagline, localized.
  const title = `${cityName} · Hilads 🔥 ${i18n.t('firstLaunch', { ns: 'common' })}`
  return { title, url }
}

/**
 * Share helper.
 *
 * Why we drop `text` here even though the Web Share API spec accepts it:
 *   When `navigator.share({ title, text, url })` is invoked on Chrome
 *   desktop / some Chromium variants, the native share dialog's "Copy"
 *   option flattens the three fields into one string - typically
 *   `${url}\n${text}` or `${url} ${text}`. That landed in users' clipboards
 *   as a broken URL with the description text appended (the bug report).
 *   Per the Web Share API spec the fields are distinct, but in the wild
 *   different OS/browser share sheets concatenate on Copy. The only way to
 *   GUARANTEE a clean URL on clipboard is to give the share dialog only a
 *   URL - no `text` to concatenate. The OG preview (M1+M2+M3) supplies
 *   title/description/image to the recipient's chat client automatically.
 *
 * Defensive belt: we ALSO pre-write the URL to clipboard before invoking
 * navigator.share. If any browser's Copy is still broken, our pre-write
 * already populated the clipboard with the clean URL.
 */
async function share({ title, url }) {
  // Defensive pre-copy: clean URL in clipboard before any system dialog can
  // mangle it on Copy. Best-effort; ignored on non-secure or unsupported.
  if (navigator.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(url) } catch (_) {}
  }

  if (navigator.share) {
    try {
      await navigator.share({ title, url })
      return
    } catch (_) {
      // user cancelled or share threw - pre-copy already covers the user
    }
  }

  // No native share or it failed - clipboard.writeText is our primary path.
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(url)
      return 'copied'
    } catch (_) {}
  }

  // Final fallback for very old / non-HTTPS contexts.
  try {
    const el = document.createElement('input')
    el.value = url
    el.style.cssText = 'position:fixed;top:0;left:0;opacity:0'
    document.body.appendChild(el)
    el.focus()
    el.select()
    document.execCommand('copy')
    document.body.removeChild(el)
    return 'copied'
  } catch (_) {}
}

// ── Share vibe button ─────────────────────────────────────────────────────────

function ShareVibeBtn({ eventId, title, city }) {
  const { t } = useTranslation('event')
  const [copied, setCopied] = useState(false)
  async function handleShare() {
    // Slug URL - readable in chat threads, ranks better in SERPs, 301-resolves
    // for any legacy hex-only consumer. Locale-aware: from /fr|/vi the shared
    // link carries the prefix so the recipient lands on the localized page.
    const slug = eventSlug({ id: eventId, title })
    const url = `${window.location.origin}${localizePath(`/event/${slug}`)}`
    // Title gives the share dialog a label; URL stays clean. We deliberately
    // do not pass descriptive text - the OG preview supplies it.
    const result = await share({ title: city ? `${title} · ${city}` : title, url })
    if (result === 'copied') {
      setCopied(true)
      setTimeout(() => setCopied(false), 2200)
    }
  }
  return (
    <button
      className="v3-round"
      onClick={handleShare}
      title={copied ? t('share.linkCopied') : t('share.vibeTitle')}
      aria-label={t('share.eventAria')}
    >
      <Icon name={copied ? 'checkmark' : 'share-outline'} size={22} />
    </button>
  )
}

// ── Feature flags ─────────────────────────────────────────────────────────────
// Hangouts (topics) are re-enabled as the "Hi now" temporality in the Hi Local
// feed (spontaneous, ~8h TTL) alongside events ("Hi later").
const HANGOUTS_ENABLED = true

// ── Bottom nav icons ──────────────────────────────────────────────────────────

const NAV_ICON_PROPS = {
  width: 26, height: 26, viewBox: '0 0 24 24', fill: 'none',
  stroke: 'currentColor', strokeWidth: '1.9',
  strokeLinecap: 'round', strokeLinejoin: 'round',
}

// CHALLENGES tab - flame. Asymmetric flickering shape (à la Lucide) so it
// reads as fire, not a water drop. Single path keeps the stroke clean.
// The app's tab icons (Ionicons outline equivalents): today, world, map, passport.
function NavIconToday() {
  return (
    <svg {...NAV_ICON_PROPS}>
      <rect x="3" y="5" width="18" height="16" rx="3" /><path d="M3 10h18M8 3v4M16 3v4" />
    </svg>
  )
}

function NavIconPassport() {
  return (
    <svg {...NAV_ICON_PROPS}>
      <rect x="5" y="3" width="14" height="18" rx="2.5" /><circle cx="12" cy="10" r="3" /><path d="M9 16h6" />
    </svg>
  )
}

// World (UX audit option B: the ranks tab, renamed): a globe.
function NavIconWorld() {
  return (
    <svg {...NAV_ICON_PROPS}>
      <circle cx="12" cy="12" r="9" /><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" />
    </svg>
  )
}

function NavIconMap() {
  return (
    <svg {...NAV_ICON_PROPS}>
      <path d="M9 4 3 6.5v13.5l6-2.5 6 2.5 6-2.5V4l-6 2.5L9 4z" />
      <path d="M9 4v13.5M15 6.5V20" />
    </svg>
  )
}

function NavIconPeople() {
  return (
    <svg {...NAV_ICON_PROPS}>
      {/* Back person */}
      <circle cx="9" cy="8" r="3" />
      <path d="M3 21c0-3.3 2.7-6 6-6" />
      {/* Front person */}
      <circle cx="15.5" cy="8" r="3.5" />
      <path d="M8 21a9 9 0 0 1 14 0" />
    </svg>
  )
}

// MY CITY tab - house (replaces the old building glyph).
// EVENTS tab - party popper.
// ── Chat icons ────────────────────────────────────────────────────────────────

function ImageIcon() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <rect x="3" y="3" width="18" height="18" rx="2" ry="2" />
      <circle cx="8.5" cy="8.5" r="1.5" />
      <polyline points="21 15 16 10 5 21" />
    </svg>
  )
}

const AVATAR_PALETTES = [
  ['#7c6aff', '#c084fc'],
  ['#ff6a9f', '#fb7185'],
  ['#22d3ee', '#38bdf8'],
  ['#4ade80', '#34d399'],
  ['#fb923c', '#fbbf24'],
  ['#f472b6', '#e879f9'],
  ['#818cf8', '#60a5fa'],
  ['#2dd4bf', '#a3e635'],
]

function avatarColors(name) {
  if (name == null) console.warn('[avatarColors] called with', name, new Error().stack?.split('\n')[2]?.trim())
  const hash = (name || '?').split('').reduce((acc, ch) => acc + ch.charCodeAt(0), 0)
  return AVATAR_PALETTES[hash % AVATAR_PALETTES.length]
}


// ── My event row (used in both guest and registered Me screens) ──────────────

function MyEventRow({ event, cityTimezone, onSelect, onDelete }) {
  const { t } = useTranslation('city')
  const now = Date.now() / 1000
  const isLive = event.starts_at <= now && event.expires_at > now
  const recur = formatRecurrence(event)
  return (
    <div className="my-event-row">
      <button className="my-event-row-body" onClick={onSelect}>
        <span className="my-event-title"><Icon name={eventIcon(event.type)} size={15} /> {event.title}</span>
        <span className="my-event-meta">
          {recur
            ? recur
            : getTimeLabel(event.starts_at, cityTimezone || 'UTC') + (event.ends_at ? ` – ${formatTime(event.ends_at, cityTimezone || 'UTC')}` : '')}
        </span>
        <span className={`my-event-badge${isLive ? ' my-event-badge--live' : (recur ? ' my-event-badge--recurring' : '')}`}>
          {isLive ? t('myEvent.live') : (recur ? t('myEvent.recurring') : t('myEvent.upcoming'))}
        </span>
      </button>
      <button className="my-event-delete" onClick={onDelete} aria-label={t('myEvent.delete')}><Icon name="close" size={16} /></button>
    </div>
  )
}

const AMBIENT_MESSAGES = [
  () => `🔥 People are arriving`,
  () => `🍻 Who's out tonight?`,
  () => `💬 The city is waking up`,
  () => `🌙 Night owls are online`,
  () => `👀 Someone just arrived`,
  () => `🔥 New face in the city`,
  () => `🎉 People are here right now`,
  () => `🌆 Locals checking in`,
]

function randomActivity() {
  const variant = Math.floor(Math.random() * AMBIENT_MESSAGES.length)
  return { subtype: 'crowd', variant, text: AMBIENT_MESSAGES[variant]() }
}

function typingText(users, mySessionId, t) {
  const others = users.filter(u => u.sessionId !== mySessionId)
  if (others.length === 0) return null
  if (others.length === 1) return t('typing.one', { name: others[0].nickname })
  if (others.length === 2) return t('typing.two', { a: others[0].nickname, b: others[1].nickname })
  return t('typing.many')
}

// ── Vibe display ──────────────────────────────────────────────────────────────

// Icon + English fallback per vibe. The DISPLAY label is resolved at render
// time by vibeLabel() from common.vibe.* (translated per locale, mirrors the
// mobile app + profile.json). The English strings here are only the fallback.
const VIBE_META = {
  party:       { icon: VIBE_ICONS.party,       label: 'Party' },
  board_games: { icon: VIBE_ICONS.board_games, label: 'Board Games' },
  coffee:      { icon: VIBE_ICONS.coffee,      label: 'Coffee' },
  music:       { icon: VIBE_ICONS.music,       label: 'Music' },
  food:        { icon: VIBE_ICONS.food,        label: 'Food' },
  chill:       { icon: VIBE_ICONS.chill,       label: 'Chill' },
}

// Localized vibe label. Uses the i18n singleton (not a hook) so it works from
// the .map() filter builders too; components rendering it already re-render on
// language change via their own useTranslation, so the label stays in sync.
function vibeLabel(vibe) {
  return i18n.t(`vibe.${vibe}`, { ns: 'common', defaultValue: VIBE_META[vibe]?.label || vibe })
}

const MODE_META = {
  local:     { icon: 'location-outline', label: 'Local'     },
  exploring: { icon: 'compass-outline',  label: 'Exploring' },
}

function messageKey(m) {
  if (!m) return null
  if (m.type === 'system' && m.event === 'join') return `system_${m.createdAt}_${m.nickname}`
  return m.id
}

// ── Message time / date utilities (mirrors native src/lib/messageTime.ts) ─────

function normalizePgTs(ts) {
  return ts
    .replace(' ', 'T')
    .replace(/(\.\d{3})\d+/, '$1')
    .replace(/([+-]\d{2})$/, '$1:00')
}

function tsToMs(ts) {
  if (ts === undefined || ts === null || ts === '') return 0
  if (typeof ts === 'number') return ts < 1e10 ? ts * 1000 : ts
  const ms = new Date(normalizePgTs(ts)).getTime()
  return isNaN(ms) ? 0 : ms
}

function startOfDay(d) {
  return new Date(d.getFullYear(), d.getMonth(), d.getDate())
}

function msgIsSameDay(ts1, ts2) {
  if (!ts1 || !ts2) return true
  return startOfDay(new Date(tsToMs(ts1))).getTime() ===
         startOfDay(new Date(tsToMs(ts2))).getTime()
}

/** A message's time alone, where a date separator already says the day (the city and World chat, 2026-12-02). */
function formatClock(ts) {
  const ms = tsToMs(ts)
  return ms ? new Date(ms).toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' }) : ''
}

function formatMsgTime(ts) {
  const ms = tsToMs(ts)
  if (!ms) return ''
  const d   = new Date(ms)
  const now = new Date()
  const time      = d.toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' })
  const today     = startOfDay(now)
  const yesterday = new Date(today.getTime() - 86_400_000)
  const msgDay    = startOfDay(d)
  if (msgDay.getTime() === today.getTime())     return time
  if (msgDay.getTime() === yesterday.getTime()) return `${i18n.t('time.yesterday', { ns: 'common' })} · ${time}`
  const opts = { month: 'short', day: 'numeric' }
  if (d.getFullYear() !== now.getFullYear()) opts.year = 'numeric'
  return `${d.toLocaleDateString(i18n.language, opts)} · ${time}`
}

function formatMsgDateLabel(ts) {
  const ms = tsToMs(ts)
  if (!ms) return ''
  const d   = new Date(ms)
  const now = new Date()
  const today     = startOfDay(now)
  const yesterday = new Date(today.getTime() - 86_400_000)
  const msgDay    = startOfDay(d)
  if (msgDay.getTime() === today.getTime())     return i18n.t('time.today', { ns: 'common' })
  if (msgDay.getTime() === yesterday.getTime()) return i18n.t('time.yesterday', { ns: 'common' })
  const opts = { month: 'short', day: 'numeric' }
  if (d.getFullYear() !== now.getFullYear()) opts.year = 'numeric'
  return d.toLocaleDateString(i18n.language, opts)
}

const JOIN_TEMPLATES = [
  (n) => `👋 ${n} just landed`,
  (n) => `🔥 ${n} joined them`,
  (n) => `🍻 ${n} is here`,
  (n) => `👀 ${n} just showed up`,
  (n) => `✨ ${n} arrived`,
]

// Strip duplicate weather items from a feed array built from history, keeping only the most recent.
// Also drops nulls - toFeedItem returns null for suppressed items (own-arrival join, throttled joins),
// and a null in the feed would crash the render (item.type) and this dedupe pass.
function dedupeWeather(items) {
  items = items.filter(Boolean)
  const lastWeatherIdx = items.reduce((last, item, i) =>
    (item.type === 'activity' && item.subtype === 'weather') ? i : last, -1)
  return lastWeatherIdx === -1
    ? items
    : items.filter((item, i) => !(item.type === 'activity' && item.subtype === 'weather') || i === lastWeatherIdx)
}

// Current user's identity, kept current by the component (see SELF_IDENTITY writes).
// Module-level because toFeedItem is module-level and runs from many call sites;
// there is exactly one active user per page session.
const SELF_IDENTITY = { guestId: null, userId: null }

// Weekly themes (V2-03): names are English content from the API; the icon
// per theme comes from THEME_ICON (lib/icons, same as mobile).

// Daily Challenge card in the feed (read-only on web; the app holds the sheet
// and the proof flow). The CTA goes to /today: the app opens on today's sheet
// when installed, else the page offers the stores. Shows V2 details too: the
// theme and "Proposed by" on the challenge, Local Pass / Early on proofs, and
// the hour's group card of a busy channel (photo strip, count, cities).
function DailyFeedCard({ item, t, onOpen }) {
  const p = item.payload || {}
  const time = item.createdAt ? formatMsgTime(item.createdAt) : null
  const [showOriginal, toggleOriginal] = useOriginal()
  if (item.subtype === 'daily_proof_group') {
    const proofs = Array.isArray(p.proofs) ? p.proofs : []
    if (proofs.length === 0) return null
    const count = p.count || proofs.length
    // Same rule as the server's fallback line: two cities, then "and N more" proofs.
    const named = (p.cities || []).slice(0, 2).map(c => localizeCityName(c))
    const more = count - named.length
    const where = named.length === 0 ? '' : more > 0 ? t('daily.groupCitiesMore', { cities: named.join(', '), n: more }) : named.join(', ')
    const shown = proofs.slice(0, 4)
    return (
      <div className="feed-daily feed-daily--proof">
        <div className="feed-daily-kicker"><Icon name="camera-outline" size={13} /> {t('daily.groupTitle', { n: count })}</div>
        {where && <div className="feed-daily-sub feed-daily-where">{(p.countries || []).slice(0, named.length).map((cc, i) => <CityFlag key={i} country={cc} size={14} />)}<span>{where}</span></div>}
        <div className="feed-daily-strip">
          {shown.map((e, i) => (
            <div key={e.proofId} className="feed-daily-strip-cell">
              {e.thumbUrl ? <img src={thumbUrl(e.thumbUrl)} alt="" loading="lazy" /> : <span />}
              {i === shown.length - 1 && count > shown.length && <span className="feed-daily-strip-more">+{count - shown.length + 1}</span>}
            </div>
          ))}
        </div>
        <button type="button" className="feed-daily-cta feed-daily-cta--ghost" onClick={() => onOpen({ date: p.date ?? 'today' })}>{t('dc.seeProofs', { ns: 'challenge' })}</button>
        {time && <span className="feed-join-time">{time}</span>}
      </div>
    )
  }
  if (item.subtype === 'daily_challenge') {
    if (!p.text) return null
    const by = p.proposedBy?.user ? (p.proposedBy.user.displayName || p.proposedBy.user.username || '') : null
    const store = deviceStore()
    // The reader's language from the challenge's translations (refreshed by the API), English as fallback.
    const translated = !!p.translations?.[i18n.language]
    const tr = showOriginal ? null : p.translations?.[i18n.language]
    // Today's drop wears today's theme color (an older card keeps its line).
    const today = getLastToday()?.challenge
    const accent = today && today.date === p.date ? themeColor(today.special ? 'special' : today.theme?.key) : null
    return (
      <div className="feed-daily-wrap">
        {/* The daily drop comes from Hilads: its "Hi" avatar and name, like a friendly bot. */}
        <div className="feed-daily-from"><img src="/logo/icon.svg" alt="" width="22" height="22" />Hilads</div>
        <div className="feed-daily feed-daily--clickable" role="button" tabIndex={0} onClick={() => onOpen({ date: p.date ?? 'today' })}
             style={accent ? { borderColor: accent.line ?? accent.fill, borderLeftWidth: 5 } : undefined}>
          <div className="feed-daily-kicker"><Icon name="flame-outline" size={13} /> {t('daily.kicker')}</div>
          {themeName(p.theme?.key) && <span className="feed-daily-theme">{THEME_ICON[p.theme.key] && <Icon name={THEME_ICON[p.theme.key]} size={13} />} {themeName(p.theme.key)}</span>}
          <div className="feed-daily-text">{tr?.text ?? p.text}</div>
          {p.context && <div className="feed-daily-context">{tr?.context ?? p.context}</div>}
          <OriginalToggle translated={translated} showingOriginal={showOriginal} onClick={toggleOriginal} />
          {by && (
            <div className="feed-daily-by"><Icon name="bulb-outline" size={14} /> {p.proposedBy.city?.name
              ? t('daily.proposedByCity', { name: by, city: localizeCityName(p.proposedBy.city.name) })
              : t('daily.proposedBy', { name: by })}</div>
          )}
          {p.twist?.text && <div className="feed-daily-twist"><Icon name="location-outline" size={14} /> {t('daily.localTwist')}: {tr?.twist ?? p.twist.text}</div>}
          {/* Photos are posted from the app (W2 decision): "Take it" opens the app modal. */}
          <button type="button" className="feed-daily-cta"
             onClick={(e) => { e.stopPropagation(); track('web_today_take_clicked', { store: store ?? 'ios', surface: 'chat_card' }); openAppModal({ action: 'play', surface: 'chat_card' }) }}>
            {t('dc.takeIt', { ns: 'challenge' })}
          </button>
          {time && <span className="feed-join-time">{time}</span>}
        </div>
      </div>
    )
  }
  if (!p.photoUrl) return null
  const name = p.user?.displayName || p.user?.username || item.nickname || ''
  return (
    <div className="feed-daily feed-daily--proof">
      <div className="feed-daily-author">
        <strong>{name}</strong>
        {p.user?.localPass && <LocalPassBadge />}
        <span className={`feed-daily-chip ${p.isLocal ? 'feed-daily-chip--local' : 'feed-daily-chip--traveler'}`}>
          {p.isLocal ? t('daily.local') : t('daily.traveler')}
        </span>
        {p.isEarly && <span className="feed-daily-early"><Icon name="flash-outline" size={11} /> {t('daily.early')}</span>}
      </div>
      {p.selfieUrl ? (
        <DualPhoto card className="feed-daily-photo" main={{ url: p.photoUrl, thumb: p.thumbUrl, hash: p.thumbHash }} selfie={selfieOf(p)} alt={p.caption || ''}
                   onClick={() => onOpen({ date: p.date ?? 'today', proofId: p.proofId ?? p.id })} />
      ) : <img className="feed-daily-photo" src={thumbUrl(p.thumbUrl || p.photoUrl)} style={placeholderStyle(p.thumbHash)} alt={p.caption || ''} loading="lazy"
           onClick={() => onOpen({ date: p.date ?? 'today', proofId: p.proofId ?? p.id })} />}
      {p.caption && <div className="feed-daily-caption">{p.caption}</div>}
      <div className="feed-daily-tags">
        {p.spot && <span className="feed-daily-tag"><Icon name="location-outline" size={12} /> {p.spot.name}</span>}
        {themeName(p.theme?.key) && <span className="feed-daily-tag">{THEME_ICON[p.theme.key] && <Icon name={THEME_ICON[p.theme.key]} size={12} />} {themeName(p.theme.key)}</span>}
        {p.city?.name && <CityName name={p.city.name} country={p.city.country} className="feed-daily-tag" />}
      </div>
      {p.proofId && (
        <div className="feed-daily-actions">
          <VoteButton proof={{ id: p.proofId, date: p.date, city: p.city }} variant="card" source="hi_card" />
          {/* Comments live on the photo (one thread wherever it shows), never as chat messages. */}
          <CommentButton target={proofCommentsTarget(p)} variant="inline" />
          <button type="button" className="pc-btn pc-btn--inline" aria-label={t('shareLink.share', { ns: 'common' })}
                  onClick={() => shareProofLink(p)}><Icon name="share-outline" size={18} /></button>
        </div>
      )}
      {p.proofId && <CommentPreview target={proofCommentsTarget(p)} />}
      {time && <span className="feed-join-time">{time}</span>}
    </div>
  )
}

/** A chat card's photo as a comments target (its payload is a snapshot; the comments come live). */
function proofCommentsTarget(p) {
  return {
    proofId: p.proofId, thumbUrl: p.thumbUrl ?? p.photoUrl, selfieThumb: p.selfieThumbUrl ?? p.selfieUrl ?? null, author: p.user ?? null, city: p.city ?? null,
    theme: p.theme?.key ?? null, isMine: !!p.user?.id && p.user.id === SELF_IDENTITY.userId,
  }
}

/** Share a photo's public page (hilads.live/p/{id}): the system sheet, else the link copied. */
function shareProofLink(p) {
  const url = `${window.location.origin}/p/${p.proofId}`
  if (navigator.share) navigator.share({ title: p.user?.displayName || 'Hilads', text: p.caption || p.challengeText || '', url }).catch(() => {})
  else navigator.clipboard?.writeText(url)
}

// lastJoinAtRef: pass the component ref so join messages are throttled to 1 per 8s.
// Returns null for suppressed joins - callers must filter nulls.
function toFeedItem(m, staggerDelay, lastJoinAtRef = null) {
  if (m.type === 'system' && m.event === 'join') {
    // Never show a user their OWN arrival line (the join is a channel message
    // everyone polls; others still see it).
    if ((m.guestId && m.guestId === SELF_IDENTITY.guestId) ||
        (m.userId  && m.userId  === SELF_IDENTITY.userId)) return null
    if (lastJoinAtRef) {
      const now = Date.now()
      if (now - lastJoinAtRef.current < 8000) return null // throttle rapid joins
      lastJoinAtRef.current = now
    }
    const joinVariant = Math.floor(Math.random() * JOIN_TEMPLATES.length)
    return { type: 'activity', subtype: 'join', id: messageKey(m), joinVariant, text: JOIN_TEMPLATES[joinVariant](m.nickname), createdAt: m.createdAt, nickname: m.nickname, userId: m.userId ?? null, guestId: m.guestId ?? null, thumbAvatarUrl: m.thumbAvatarUrl ?? null }
  }
  // Weather system messages have no nickname/id - render as a subtle activity line.
  if (m.type === 'system' && m.event === 'weather') {
    return { type: 'activity', subtype: 'weather', id: `weather_${m.createdAt}`, text: m.content, createdAt: m.createdAt }
  }
  // World cross-city system messages render INLINE as distinct info rows (unlike
  // city joins, which are diverted to the arrivals bar). Payload carries the
  // structured fields (cities, challenge, nickname) for localized rendering.
  // World "new_user" arrivals are surfaced by the arrivals pill (✈️ N arrivals),
  // so the inline "X from City just joined" lines are redundant noise - drop them.
  if (m.type === 'system' && m.event === 'new_user') return null
  if (m.type === 'system' && (m.event === 'challenge_created' || m.event === 'challenge_won')) {
    return { type: 'world_system', subtype: m.event, id: m.id || `wsys_${m.createdAt}`, payload: m.payload || {}, nickname: m.nickname, createdAt: m.createdAt }
  }
  // Daily Challenge cards (World + live city channels): read-only on web, the
  // challenge and the proof flow live in the app.
  if (m.type === 'system' && (m.event === 'daily_challenge' || m.event === 'daily_proof' || m.event === 'daily_proof_group')) {
    return { type: 'daily', subtype: m.event, id: m.id || `daily_${m.createdAt}`, payload: m.payload || {}, nickname: m.nickname, userId: m.userId ?? null, createdAt: m.createdAt }
  }
  // The Hi chat's own rows: the question of the day, a plan created.
  if (m.type === 'system' && m.event === 'hi_question') return { type: 'hi_question', id: m.id, content: m.content, payload: m.payload || {}, nickname: m.nickname, createdAt: m.createdAt }
  if (m.type === 'system' && m.event === 'winner_news') return { type: 'winner_news', id: m.id, content: m.content, payload: m.payload || {}, nickname: m.nickname, createdAt: m.createdAt }
  if (m.type === 'system' && m.event === 'plan_created') return { type: 'plan_line', id: m.id, content: m.content, payload: m.payload || {}, nickname: m.nickname, createdAt: m.createdAt }
  // Guard: any other system message that slips through has no nickname - skip it rather than crash.
  if (m.type === 'system') {
    console.warn('[feed] unhandled system message - skipping:', m)
    return null
  }
  return { type: 'message', staggerDelay, ...m }
}

// Lowercase snake-case Hilads-flavored handles. ~30 × 30 × 10000 = 9M combos
// vs the old 144 - collisions become statistically negligible at any scale
// the app is likely to hit, and the words read as "drift / city / time-of-day"
// rather than generic animals. Produces e.g. `wandering_owl_4231`,
// `dusk_traveler_8273`, `electric_neighbor_0192`.
const NB_ADJECTIVES = [
  'wandering', 'curious', 'golden', 'rusty', 'midnight', 'dawn',
  'dusk', 'lively', 'drifting', 'restless', 'easy', 'sunny',
  'foggy', 'neon', 'electric', 'breezy', 'lazy', 'quiet',
  'bold', 'free', 'urban', 'late', 'slow', 'swift',
  'calm', 'wild', 'hidden', 'friendly', 'casual', 'warm',
]
const NB_NOUNS = [
  'traveler', 'explorer', 'wanderer', 'drifter', 'owl', 'fox',
  'cat', 'ghost', 'spirit', 'ember', 'spark', 'breeze',
  'echo', 'light', 'shadow', 'flame', 'voyager', 'scout',
  'dreamer', 'pioneer', 'neighbor', 'local', 'visitor', 'observer',
  'regular', 'stranger', 'guest', 'listener', 'friend', 'nomad',
]

function generateNickname() {
  const adj = NB_ADJECTIVES[Math.floor(Math.random() * NB_ADJECTIVES.length)]
  const noun = NB_NOUNS[Math.floor(Math.random() * NB_NOUNS.length)]
  const num  = String(Math.floor(Math.random() * 10000)).padStart(4, '0')
  return `${adj}_${noun}_${num}`
}


// Unique per page load - generated fresh so duplicated tabs never share a sessionId.
// Stored as a module-level constant so the same ID is used across re-renders and
// Vite HMR fast-refresh (where the module is preserved, not reloaded).
const PAGE_SESSION_ID = crypto.randomUUID()

const IDENTITY_KEY  = 'hilads_identity'
const GUEST_ID_KEY  = 'hilads_guest_id'
// Presence of this flag means the device has (or had) a registered session.
// Used to skip the authMe() round-trip entirely for pure guests.
const AUTH_FLAG_KEY = 'hilads_has_auth'

function saveGuestId(id) {
  localStorage.setItem(GUEST_ID_KEY, id)
}

function loadGuestId() {
  const id = localStorage.getItem(GUEST_ID_KEY)
  return (id && /^[a-f0-9]{32}$/.test(id)) ? id : null
}

// how: 'ip' (placed by the IP lookup) or 'picked' (chosen: picker, city switch, "Stay"). A re-save of the
// same city keeps it. Identities saved before 2026-11-26 have none (see the Saigon re-check below).
function saveIdentity(nickname, channelId, city, timezone = null, how = undefined) {
  let prev = null
  try { prev = JSON.parse(localStorage.getItem(IDENTITY_KEY) || 'null') } catch { prev = null }
  const keep = how ?? (prev && String(prev.channelId) === String(channelId) ? prev.how : undefined)
  localStorage.setItem(IDENTITY_KEY, JSON.stringify({ nickname, channelId, city, timezone, ...(keep ? { how: keep } : {}) }))
}

function loadIdentity() {
  try {
    const raw = localStorage.getItem(IDENTITY_KEY)
    if (!raw) return null
    const { nickname, channelId, city, timezone, how } = JSON.parse(raw)
    if (!nickname?.trim() || !channelId) return null
    return { nickname: nickname.trim(), channelId, city: city ?? null, timezone: timezone ?? null, how: how ?? null }
  } catch {
    return null
  }
}

function clearIdentity() {
  localStorage.removeItem(IDENTITY_KEY)
}

// ── Geo city persistence ──────────────────────────────────────────────────────
// The geolocated city is stored separately from the selected city so that
// "Back to my location" survives page refreshes and city switches.
const GEO_CITY_KEY = 'hilads_geo_city'

function saveGeoCity({ channelId, city, country, timezone }) {
  if (!channelId) return
  localStorage.setItem(GEO_CITY_KEY, JSON.stringify({ channelId, city: city ?? null, country: country ?? null, timezone: timezone ?? null }))
}

function loadGeoCity() {
  try {
    const raw = localStorage.getItem(GEO_CITY_KEY)
    if (!raw) return null
    const d = JSON.parse(raw)
    return d?.channelId ? d : null
  } catch {
    return null
  }
}

async function hydrateSavedLocation(rejoinData) {
  if (!rejoinData?.channelId) return null
  if (rejoinData.timezone) {
    return {
      channelId: rejoinData.channelId,
      city: rejoinData.city ?? null,
      timezone: rejoinData.timezone,
      country: rejoinData.country ?? null,
    }
  }

  try {
    const data = await fetchChannels()
    const match = (data.channels ?? []).find(ch => ch.channelId === rejoinData.channelId)
    if (match) {
      return {
        channelId: match.channelId,
        city: match.city,
        timezone: match.timezone ?? 'UTC',
        country: match.country ?? null,
      }
    }
  } catch {}

  return {
    channelId: rejoinData.channelId,
    city: rejoinData.city ?? null,
    timezone: 'UTC',
    country: rejoinData.country ?? null,
  }
}

const WELCOME_KEY = 'hilads_welcomed'

function hasBeenWelcomed(channelId) {
  try {
    const raw = localStorage.getItem(WELCOME_KEY)
    return raw ? !!JSON.parse(raw)[channelId] : false
  } catch { return false }
}

function markWelcomed(channelId) {
  try {
    const raw = localStorage.getItem(WELCOME_KEY)
    const map = raw ? JSON.parse(raw) : {}
    map[channelId] = 1
    localStorage.setItem(WELCOME_KEY, JSON.stringify(map))
  } catch {}
}

// Build the onlineUsers array for the sidebar/strip, marking the current user.
// Users come from presenceSnapshot (keyed by sessionId).
function buildOnlineUsers(users, mySessionId) {
  return users.map(u => ({
    id: u.sessionId,
    sessionId: u.sessionId,
    nickname: u.nickname,
    userId: u.userId ?? null,
    guestId: u.guestId ?? null,   // stable id for guest @mentions (live-only)
    isRegistered: !!u.userId,
    isMe: u.sessionId === mySessionId,
    mode: u.mode ?? null,
  }))
}

// City short name for the challenge hero (English-only this phase, mirrors
// mobile). Known cities map to a canonical short form; else full name unless
// it's too long (>12 chars), then ellipsize.
const CITY_SHORT = {
  'Ho Chi Minh City': 'HCMC',
  'New York City':    'NYC',
  'New York':         'NYC',
  'San Francisco':    'SF',
  'Los Angeles':      'LA',
  'Rio de Janeiro':   'Rio',
}
function cityShortName(name) {
  if (!name) return ''
  if (CITY_SHORT[name]) return CITY_SHORT[name]
  if (name.length <= 12) return name
  return name.slice(0, 11).trimEnd() + '…'
}

// ── Component ─────────────────────────────────────────────────────────────────

export default function App() {
  const { t } = useTranslation('city')
  const installPrompt = useBeforeInstallPrompt()
  const [status, setStatus] = useState('onboarding') // onboarding | joining | ready | error
  // A first guest visit to / or a public link joins at once (W5): "Joining" from the
  // first paint, never a flash of the landing (whose assets would load for nothing).
  // Signed-in visits have the rehydrating spinner. Off once the join starts, so a
  // later return to onboarding (logout, failed join) shows the landing again.
  const [entryJoin, setEntryJoin] = useState(() => {
    const link = parseDeepLink()
    try { return (isPublicEntryLink(link) || isBareHome(link)) && !localStorage.getItem(AUTH_FLAG_KEY) && !isTodayLandingVisit() } catch { return false }
  })
  // The Today landing (new visitors on /) and its city: IP, else the browser's time zone, else its language.
  const [todayLanding, setTodayLanding] = useState(() => isTodayLandingVisit())
  const todayLandingRef = useRef(todayLanding); todayLandingRef.current = todayLanding
  const [landingCity, setLandingCity] = useState(null)              // {channelId, city, country, timezone, how}
  const [landingCityStatus, setLandingCityStatus] = useState('detecting') // detecting | ok | failed
  const [landingStories, setLandingStories] = useState(null)        // null, or {photo} : the stories from the landing
  const playAfterPickRef = useRef(false)
  const [todayKey, setTodayKey] = useState(0)
  useEffect(() => { if (status !== 'onboarding') setEntryJoin(false) }, [status])
  // ── World channel (global companion channel) ──
  const [channelScope, setChannelScope] = useState('city') // 'city' | 'world'
  const [worldUnread,  setWorldUnread]  = useState(0)
  const [cityUnread,   setCityUnread]   = useState(0)
  // Web map of spots (SPEC 9.5): a full screen, from the Map tab or the map card.
  const [showMap, setShowMap] = useState(false)
  // Today, the home (W1, web = the app's 4 tabs): shown on entry unless the
  // URL points at content (a city, an event, a challenge…), which opens Chat.
  // A city URL that replaced the bare root after the first join (hlHome) is
  // still Today on reload, not that city's chat.
  const [showToday, setShowToday] = useState(() => {
    const link = parseDeepLink()
    return link === null || (link.type === 'city' && window.history.state?.hlHome === true)
  })
  const [showScopeSheet, setShowScopeSheet] = useState(false)
  // The Daily screens (W2): a small stack over the tabs - the challenge
  // screen, propose, tomorrow's twist, my proposals, the calendar.
  const [dailyStack, setDailyStack] = useState([])
  const openDaily  = (name, params = {}) => setDailyStack(st => [...st, { name, params }])
  const closeDaily = () => setDailyStack(st => st.slice(0, -1))
  const [mapSpotId, setMapSpotId] = useState(null)
  const [mapTheme, setMapTheme] = useState(null)   // the challenge screen's "Places pinned": the map on that theme
  // Passport (W4): Settings behind the gear, and the screens behind its rows.
  const [showSettings, setShowSettings] = useState(false)
  // "Add a few words about you" on my profile: Settings opens on Profile with About me focused.
  // Settings opened straight on Profile (2026-12-19): { source, focus } (passport_avatar | passport_edit_button |
  // completion_card | notification | own_profile; focus 'about' | 'photo' | null). Null: the hub.
  const [settingsProfile, setSettingsProfile] = useState(null)
  useEffect(() => { if (!showSettings) setSettingsProfile(null) }, [showSettings])
  const [passportSub, setPassportSub] = useState(null) // 'photos' | 'spots' | 'friends' | null
  // The campaign's Trip tab (a full page while a campaign is on) and its section.
  const [showTrip, setShowTrip] = useState(false)
  // Opened on a Trip link without an account: the Trip page is the landing (see the onboarding branch).
  const [tripLanding] = useState(() => parseDeepLink()?.type === 'trip')
  const [tripSection, setTripSection] = useState('overview')
  const [worldActivity, setWorldActivity] = useState(null) // { online, cities, crossCity }
  const [worldArrivals, setWorldArrivals] = useState([])   // global recent arrivals
  const [showWorldArrivals, setShowWorldArrivals] = useState(false)
  const channelScopeRef = useRef('city')
  const worldJoinedRef  = useRef(false)
  useEffect(() => { channelScopeRef.current = channelScope }, [channelScope])
  // Desktop shows the app in a phone-width column once inside (index.css).
  useEffect(() => {
    document.documentElement.classList.toggle('app-shell', status === 'ready')
  }, [status])
  const [rehydrating, setRehydrating] = useState(() => !!localStorage.getItem(AUTH_FLAG_KEY))
  const [error, setError] = useState(null)
  const [city, setCity] = useState(() => loadIdentity()?.city ?? null)
  const [channelId, setChannelId] = useState(null)
  // Keep the World pills (N online / N cities) fresh while viewing World - the
  // aggregate is server-cached ~45s, so a single fetch on entry can show a stale
  // count. Re-poll every 30s so "0 en ligne" self-corrects.
  useEffect(() => {
    if (channelScope !== 'world') return
    const id = setInterval(() => {
      fetchWorldActivity().then(setWorldActivity).catch(() => {})
      fetchWorldArrivals().then(setWorldArrivals).catch(() => {})
    }, 30000)
    return () => clearInterval(id)
  }, [channelScope])
  const [guest, setGuest] = useState(null)
  const [nickname, setNickname] = useState(() => loadIdentity()?.nickname ?? generateNickname())
  const [feed, setFeed] = useState([])
  const [hasMoreMessages, setHasMoreMessages] = useState(false)
  const [loadingOlder, setLoadingOlder] = useState(false)
  const [input, setInput] = useState('')
  const [showEmoji, setShowEmoji] = useState(false)
  const [sending, setSending] = useState(false)
  const [replyingTo, setReplyingTo] = useState(null)   // { id, nickname, content, type }
  const [hiQ, setHiQ] = useState(null)                 // the new question format's page: { cityId, entry }
  // Hi's question card (2026-12-01): the chat opens at today's question; Answer also starts the reply (keyboard up).
  const [pendingQuestion, setPendingQuestion] = useState(null)   // { id, answer }
  // The Hi chat (2026-11-23): the header's live counts, scroll-to-latest.
  const [hiCounts, setHiCounts] = useState({})
  useEffect(() => onHiHeader((scope, hi) => setHiCounts(c => ({ ...c, [scope]: hi }))), [])
  const [awayFromLatest, setAwayFromLatest] = useState(false)
  // Edit mode - { id, content, surface: 'channel'|'dm' } | null. Pre-fills the
  // input; handleSend dispatches to the right edit endpoint instead of sending
  // a new message. Reply and edit are mutually exclusive.
  const [editingMsg, setEditingMsg] = useState(null)
  const [actionBubble, setActionBubble] = useState(null) // { msg, x, y }
  const [highlightedMsgId, setHighlightedMsgId] = useState(null)
  const [mentionNudge, setMentionNudge] = useState(false)  // guest got @mentioned while online
  const msgRefsMap = useRef(new Map())
  const [sendError, setSendError] = useState(null)
  const [reactionBursts, setReactionBursts] = useState([])
  const reactionBurstIdRef = useRef(0)
  const triggerReactionBurstRef = useRef(null)
  const [onlineCount, setOnlineCount] = useState(null)
  // Total city members - gates the header pill (see the pill render): with <2
  // nearby we show "N members", and hide the pill entirely for empty cities.
  const [cityMemberCount, setCityMemberCount] = useState(null)
  const [showCityPicker, setShowCityPicker] = useState(false)
  // 'browse' (the header's city) or 'here' (Today's "Not in Berlin? Change": where I am).
  const [cityPickerMode, setCityPickerMode] = useState('browse')
  // GPS found another city than the account's (resolve switchFrom): "Switch?" {to, from}.
  const [cityProposal, setCityProposal] = useState(null)
  const [channels, setChannels] = useState([])          // ranked top-10 (used in default mode)
  const [allChannels, setAllChannels] = useState([])    // all channels unranked (used in search mode)
  const [channelsLoading, setChannelsLoading] = useState(false)
  const [fadingIds, setFadingIds] = useState(new Set())
  // Reminder auto-dismiss: cards fade then leave the feed; the NOW tab pulses
  // (or, under reduce-motion, shows a transient static dot). reduceMotionRef
  // lets the deferred timer read the current setting without re-scheduling.
  const reduceMotion = usePrefersReducedMotion()
  const reduceMotionRef = useRef(reduceMotion)
  reduceMotionRef.current = reduceMotion
  const [nowTabPulsing, setNowTabPulsing] = useState(false)
  const [nowTabDot,     setNowTabDot]     = useState(false)
  const reminderScheduledRef = useRef(new Set())
  const reminderTimersRef    = useRef([])
  const nowDotTimerRef       = useRef(null)
  const [onlineUsers, setOnlineUsers] = useState([])
  // userId → { thumbAvatarUrl, primaryBadge, ... } for the "here now" list. WS
  // presence carries no avatar and online users may be outside the paginated
  // crew list, so we resolve avatars/badges by userId directly (see effect).
  const [onlineBadges, setOnlineBadges] = useState({})
  const [typingUsers, setTypingUsers] = useState([])
  const [uploading, setUploading] = useState(false)
  const [lightboxUrl, setLightboxUrl] = useState(null)
  // The city chat photo open full screen when it is someone else's (its flag), and the one being reported.
  const [lightboxMsg, setLightboxMsg] = useState(null)
  const [reportingPhoto, setReportingPhoto] = useState(null)
  const [showShareSheet, setShowShareSheet]       = useState(false)
  const [spotLoading, setSpotLoading]             = useState(false)
  const [locationPickerCoords, setLocationPickerCoords] = useState(null) // { lat, lng }

  // Events state
  const [events, setEvents] = useState([])
  const [cityEvents, setCityEvents] = useState([])
  // Inspiration "idea book" for the zero-activity events empty state. Read-only
  // examples from the most-active OTHER city; fetched lazily only when the
  // events drawer is open AND empty, so active cities never pay for it.
  const [eventInspiration,     setEventInspiration]     = useState([])
  const [eventInspirationCity, setEventInspirationCity] = useState(null)

  const [previewTimezone, setPreviewTimezone] = useState(() => loadIdentity()?.timezone ?? 'UTC')
  // Real "people online now" for the featured/preview city (channel activeUsers).
  // Starts at 0; the StoriesLanding hides the people-online line below
  // MIN_LIVE_COUNT and leads with the persistent challenges/events counts instead.
  const [previewLiveCount, setPreviewLiveCount] = useState(0)
  // /c/:id ad-landing: the highlighted challenge shown on Screen 2 (null on bare /).
  const [landingChallenge, setLandingChallenge] = useState(null)
  // Landing CTA state (drives copy + primary action on the stories landing):
  //   'city_join'    - IP matched a supported city → "Join {city} 🔥", joins it
  //   'city_picker'  - no confident IP match → "Choose your city 🔥" → picker
  //   'deep_link'    - /c/:id → "Take this challenge 🔥" (no IP detection)
  // Starts 'city_join' (the featured-city default) and settles within ~200ms of
  // the /api/geo race. detectedCity is the resolved city name (or 'unknown') for
  // aggregate analytics only - never the raw IP.
  const [landingState, setLandingState] = useState('city_join')
  const [detectedCity, setDetectedCity] = useState(null)
  // The IP-detected city's channel: a guest's own city for Today until GPS knows better.
  const [ipChannelId, setIpChannelId] = useState(null)
  // Bumped when GPS placed me (Today refetches its "Answer for [city]").
  const [hereVersion, setHereVersion] = useState(0)
  // Where I am, as Today last said ({id, name, country, source}): the scope pill's mark and its sheet's "You're in [city]".
  const dailyHere = useHere()
  const [previewEventCount, setPreviewEventCount] = useState(0)
  const [previewEvents, setPreviewEvents]         = useState([])
  const [previewTopicCount, setPreviewTopicCount] = useState(0)
  const [previewTopics,     setPreviewTopics]     = useState([])
  // Landing preview defis - parallel fetch alongside /now (which is event +
  // topic only). Surfaces the new primary entity in the city card so the
  // first-impression activity advertises défis, not just events/hangouts.
  const [previewChallengeCount, setPreviewChallengeCount] = useState(0)
  const [previewChallenges,     setPreviewChallenges]     = useState([])
  const [previewChannelId, setPreviewChannelId]   = useState(() => loadIdentity()?.channelId ?? null)
  // Geo-resolved city - persisted to localStorage so "Back to my location" survives
  // page refreshes. These are set once when geo resolves and never overwritten on city switch.
  const [geoChannelId,    setGeoChannelId]        = useState(() => loadGeoCity()?.channelId ?? null)
  const [geoCity,         setGeoCity]             = useState(() => loadGeoCity()?.city      ?? null)
  const [geoCountry,      setGeoCountry]          = useState(() => loadGeoCity()?.country   ?? null)
  const [geoTimezone,     setGeoTimezone]         = useState(() => loadGeoCity()?.timezone  ?? null)
  // Viewer coords for NOW distance display - set only by the boot geolocation
  // (which runs on every load). NOT restored from storage: if the user has
  // disabled geolocation, this stays null so cards show the address (or nothing
  // when there's no address) and use the default ordering - never a stale fix.
  const [userLocation,    setUserLocation]         = useState(null)
  const [activeEventId, setActiveEventId] = useState(null)
  const [activeEvent, setActiveEvent] = useState(null)
  const [showEventDrawer, setShowEventDrawer] = useState(false)
  const [showPeopleDrawer, setShowPeopleDrawer] = useState(false)
  const [showArrivalsSheet, setShowArrivalsSheet] = useState(false)
  const [legends,      setLegends]      = useState([])  // city ambassadors (Local legends section)
  const [crewMembers,  setCrewMembers]  = useState([])
  const [crewPage,     setCrewPage]     = useState(1)
  const [crewHasMore,  setCrewHasMore]  = useState(false)
  const [crewLoading,  setCrewLoading]  = useState(false)
  const [filterBadge,  setFilterBadge]  = useState(null)
  const [filterVibe,   setFilterVibe]   = useState(null)
  const [filterMode,   setFilterMode]   = useState(null)
  const [viewingProfile, setViewingProfile] = useState(null) // { userId, nickname } for public profile
  const [viewingVenueId, setViewingVenueId] = useState(() => {
    // Eager init: if the cold-load URL is /venue/<...>, capture the id now so
    // the overlay renders on the very first paint. The deep-link effect below
    // also handles guest bootstrap so the app shell becomes ready underneath.
    const link = parseDeepLink()
    return (link && link.type === 'venue') ? link.id : null
  })
  const [guestProfile,   setGuestProfile]   = useState(null) // { guestId, nickname } for guest-only profiles

  // Central access rule: guest users cannot view registered profiles.
  // Use this everywhere instead of calling setViewingProfile directly.
  // source (2026-12-23): 'hi_answer' when opened from a Hi answer (its friend request and private chat say so).
  function openProfile(userId, nickname = '', source = null) {
    if (!account) { setGuestGate({ reason: 'view_profile' }); return }
    setViewingProfile({ userId, nickname, ...(source ? { source } : {}) })
    track('viewed_profile', { profile_id: userId })
  }

  // Render message text with @mentions as styled, clickable spans (→ profile).
  // Mentions carry the CURRENT username resolved by the backend.
  function renderMessageContent(item) {
    return splitContentByMentions(item.content ?? '', item.mentions).map((seg, i) => {
      if (seg.type === 'text') return <span key={i}>{linkifyText(seg.text, `m${i}-`)}</span>
      // Online-guest mention: 👻 pill, inert (no profile nav). Anchored on the
      // stable guestId; if the guest has left it just renders as styled text.
      if (seg.guestId) {
        const online = onlineUsers.some(u => u.guestId === seg.guestId)
        return (
          <span
            key={i}
            className={`msg-mention msg-mention--guest${online ? '' : ' msg-mention--offline'}`}
            title={online ? undefined : 'This guest has left'}
          ><Icon name="person-outline" size={13} /> @{seg.username}</span>
        )
      }
      return <span key={i} className="msg-mention" onClick={e => { e.stopPropagation(); openProfile(seg.userId, seg.username) }}>@{seg.username}</span>
    })
  }
  const [showConversations, setShowConversations] = useState(false)
  const [activeDm, setActiveDm] = useState(null) // { conversation, otherUser }
  const [conversations, setConversations] = useState(null) // { dms, events } - loaded by ConversationsScreen on open
  const [conversationsHasUnread, setConversationsHasUnread] = useState(false) // lightweight dot, set at boot
  const [showProfileDrawer, setShowProfileDrawer] = useState(false)
  const [showAuthScreen, setShowAuthScreen] = useState(false)
  const [showAuthScreenTab, setShowAuthScreenTab] = useState('signup') // 'signup' | 'login'
  const [showAccountWelcome, setShowAccountWelcome] = useState(false)  // one-time congrats, shown after signup only
  const [showForgotPassword, setShowForgotPassword] = useState(false)
  const [resetPasswordToken, setResetPasswordToken] = useState(null) // non-null = show reset screen
  const [verifyEmailToken, setVerifyEmailToken] = useState(null)     // non-null = show the email confirmation
  const [account, setAccount] = useState(null)        // null = guest, object = registered
  // Profile completion (2026-12-19): the Passport tab's dot while the photo or the bio is missing.
  const completion = useProfileCompletion(account)
  // Live votes on the chat's Daily proof cards (W3): their payload carries no
  // vote state, so fetch it for the cards on screen (the card's Vote button).
  const dailyProofIdsKey = feed
    .filter(i => i.subtype === 'daily_proof' && i.payload?.proofId)
    .map(i => i.payload.proofId).slice(-50).join(',')
  useEffect(() => {
    if (!dailyProofIdsKey) return
    fetchDailyProofStates(dailyProofIdsKey.split(','))
      .then(r => seedStates(r.items, r.myVotes))
      .catch(() => {})
  }, [dailyProofIdsKey, account?.id]) // eslint-disable-line react-hooks/exhaustive-deps

  // Reconcile the account's theme whenever it loads (authMe, sign-in, sign-up).
  // If the account has a saved theme, it's the cross-device source of truth →
  // apply it (setTheme caches locally too; no DB write, so no loop with the
  // toggle). If it has none (fresh signup, or a member who never set one), push
  // the current local preference up so it starts following the account.
  useEffect(() => {
    if (account?.theme === 'light' || account?.theme === 'dark') {
      setTheme(account.theme)
    } else if (account?.id) {
      const local = getStoredTheme()
      if (local === 'light' || local === 'dark') updateProfile({ theme: local }).catch(() => {})
    }
  }, [account?.theme, account?.id])
  const [showNotifications, setShowNotifications] = useState(false)
  // V6: the notification preferences, their own page (from the ⚙️ of Notifications).
  const [notifOnly, setNotifOnly] = useState(null)
  const [showNotifSettings, setShowNotifSettings] = useState(false)
  // V6: what the Ranks tab opens on (a deep link, a notification, Passport).
  const [ranksParams, setRanksParams] = useState({ tab: 'photos', period: 'today', scope: null, at: 0 })
  const [showFriendRequests, setShowFriendRequests] = useState(false)
  // The Members screen (2026-11-28): { scope: 'city', cityId, name, country } | { scope: 'world' } | null
  // Hi (the header icon's screen): null = closed, else { view?, scope? }.
  const [hiOpen, setHiOpen] = useState(null)
  const [notifUnreadCount, setNotifUnreadCount] = useState(0)
  const [liveNotif, setLiveNotif] = useState(null)  // the last notification pushed live (WS newNotification)
  const [friendReqCount, setFriendReqCount] = useState(0)

  // Event limit reached - shown when a non-Legend user has already created
  // their event today (preflight check), or when the POST returns the
  // `event_limit_reached` error code (race safety).
  const [showEventLimitReached, setShowEventLimitReached] = useState(false)

  // ── /?auth=signup deep-link ─────────────────────────────────────────────────
  // The /join paid-traffic landing sends its "Sign up" CTA here so the visitor
  // lands straight on account creation instead of the stories landing. Open the
  // signup screen once, on mount. A fresh visitor is in status 'onboarding' and
  // reaches AuthScreen via obShowAuth (the landing's own auth path); a returning
  // guest is 'ready' and reaches it via showProfileDrawer + showAuthScreen. We
  // set both so it opens from either entry state (each is a no-op in the other).
  useEffect(() => {
    try {
      if (new URLSearchParams(window.location.search).get('auth') === 'signup') {
        cameFromJoinRef.current = true
        setObAuthInitialTab('signup')
        setObShowAuth(true)
        setShowProfileDrawer(true)
        setShowAuthScreenTab('signup')
        setShowAuthScreen(true)
      }
    } catch { /* no-op */ }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // ── Tab scroll preservation ─────────────────────────────────────────────────
  // Each of the 3 inline tab drawers (NOW / HERE / ME-guest) has its own scroll
  // container. Drawers unmount when their flag flips false, so we stash the
  // last scrollTop in a ref and restore it the next time the tab opens.
  // ProfileScreen (signed-in ME) has its own internal scroll - not preserved
  // here; see TODO in ProfileScreen.jsx if that becomes important.
  const tabScrollTops = useRef({ now: 0, here: 0, meGuest: 0 })
  const nowBodyRef        = useRef(null)
  const hereBodyRef       = useRef(null)
  const meGuestBodyRef    = useRef(null)

  useEffect(() => {
    if (!showEventDrawer) return
    const el = nowBodyRef.current
    if (!el) return
    el.scrollTop = tabScrollTops.current.now
    return () => { tabScrollTops.current.now = el.scrollTop }
  }, [showEventDrawer])

  useEffect(() => {
    if (!showPeopleDrawer) return
    const el = hereBodyRef.current
    if (!el) return
    el.scrollTop = tabScrollTops.current.here
    return () => { tabScrollTops.current.here = el.scrollTop }
  }, [showPeopleDrawer])

  useEffect(() => {
    // Only applies to the guest ME path (inline drawer). Signed-in ME uses
    // <ProfileScreen /> which manages its own scroll.
    if (!showProfileDrawer || account) return
    const el = meGuestBodyRef.current
    if (!el) return
    el.scrollTop = tabScrollTops.current.meGuest
    return () => { tabScrollTops.current.meGuest = el.scrollTop }
  }, [showProfileDrawer, account])

  // Single source of truth for the current user's display name.
  // Registered users always use backend display_name; guests use localStorage nickname.
  const activeNickname = account?.display_name ?? nickname

  // Use full conversations state when available (after ConversationsScreen loads), else lightweight boot flag.
  const hasAnyUnread = conversations != null
    ? (conversations.dms.some(dm => dm.has_unread) || conversations.events.some(ev => ev.has_unread))
    : conversationsHasUnread

  const [profileNickInput, setProfileNickInput] = useState('')
  const [showCreateEvent,    setShowCreateEvent]    = useState(false)
  const [showCreateTopic,    setShowCreateTopic]    = useState(false)
  const [cityChallenges,     setCityChallenges]     = useState([])
  const [activeTopic,        setActiveTopic]        = useState(null)  // topic object
  const [activeChallenge,    setActiveChallenge]    = useState(null)  // challenge object - opens ChallengeChatPage
  // PR2 - per-acceptance threads
  // Thread chat retired in step D - the 1:1 surface moved into the
  // unified public challenge channel. State + setter kept off the tree
  // to avoid a dead handle lingering elsewhere.
  const [showLeaderboard,       setShowLeaderboard]       = useState(false) // the Ranks tab (V6; was LeaderboardPage)
  const leaderboardLinkRef = useRef({ scope: null, period: null }) // an old /leaderboard or /world link's ?scope / ?period
  const [celebrationRefetchKey, setCelebrationRefetchKey] = useState(0)     // bumps on WS score pings (join, own create)
  const [challengeResultRefetchKey, setChallengeResultRefetchKey] = useState(0) // bumps on WS challenge_validated → group result reveal
  const [myCityRank,            setMyCityRank]            = useState(null)  // caller's monthly city rank - drives the 🏆 chip in renderCityHero
  // Sign-up / sign-in opened from the sign-up sheet or a Sign up button (W5):
  // above the current screen, so the guest is back where they were. { tab, action }
  const [gateAuth, setGateAuth] = useState(null)
  const [guestGate, setGuestGate] = useState(null) // { reason: 'create_event' | 'view_profile' | ... }

  // Lazy inspiration fetch for the events drawer: only when it's open AND the
  // city has zero events (matches the empty-state condition). Re-runs on city
  // change. Empty result → the block renders nothing.
  useEffect(() => {
    if (!showEventDrawer || events.length > 0 || cityEvents.length > 0 || !channelId) {
      setEventInspiration([])
      setEventInspirationCity(null)
      return
    }
    let alive = true
    fetchEventInspiration(channelId).then(r => {
      if (!alive) return
      setEventInspiration(r.examples ?? [])
      setEventInspirationCity(r.city ?? null)
    })
    return () => { alive = false }
  }, [showEventDrawer, events.length, cityEvents.length, channelId])


  // Hangouts are members-only - gate guests to signup, otherwise open the channel.
  const openHangout = (topic) => {
    if (!account) { setGuestGate({ reason: 'join_hangout' }); return }
    setActiveTopic(topic)
  }
  // Hosting a hangout is members-only too - gate guests to signup.
  const openCreateHangout = () => {
    if (!account) { setGuestGate({ reason: 'create_hangout' }); return }
    setShowCreateTopic(true)
  }
  // World "🏆 X won the challenge Y" line → the same success preview the
  // challenges carousel opens. Falls back to the challenge itself when the win
  // isn't showcase-eligible (private, or no approved proof yet), so the row is
  // never a dead tap.
  const [wonPreview, setWonPreview] = useState(null)
  // Plain function, not useCallback - this file doesn't import it, and the
  // handler isn't a dependency of anything memoized.
  const openWonChallenge = async (challengeId) => {
    if (!challengeId) return
    const item = await fetchShowcaseItem(challengeId)
    if (item) { setWonPreview(item); return }
    fetchChallengeById(challengeId)
      .then(d => { if (d?.challenge) setActiveChallenge(d.challenge) })
      .catch(() => {})
  }
  const [createFromDrawer, setCreateFromDrawer] = useState(false)
  const [showEditEvent, setShowEditEvent] = useState(false)
  const [showEditPulse, setShowEditPulse] = useState(false)
  const [successToast, setSuccessToast] = useState(null) // { msg: string }
  const [myEvents, setMyEvents] = useState([])
  const [myEventsLoaded, setMyEventsLoaded] = useState(false)
  const [myFriends, setMyFriends] = useState([])
  const [myFriendsLoaded, setMyFriendsLoaded] = useState(false)
  const [cityTimezone, setCityTimezone] = useState('UTC')
  const [eventPresence, setEventPresence] = useState({}) // { [eventId]: count }
  const [showGoingModal,    setShowGoingModal]    = useState(false)
  const [goingList,         setGoingList]         = useState([])
  const [goingListLoading,  setGoingListLoading]  = useState(false)
  const [membersNoun,       setMembersNoun]       = useState('going') // 'going' (events) | 'in this hangout'
  const [editTopic,         setEditTopic]         = useState(null)    // hangout being edited (owner)
  const [eventParticipants, setEventParticipants] = useState({}) // { [eventId]: number }
  const [participatedEvents, setParticipatedEvents] = useState(new Set()) // eventIds user toggled
  const [topics,          setTopics]          = useState([])
  // Distance (meters) from the viewer per located item - computed once per
  // [events, cityEvents, topics, userLocation] change (not per render). Topics
  // (hangouts) use the creator's coords captured at creation.
  const distanceByEventId = useMemo(() => {
    const map = new Map()
    if (!userLocation) return map
    for (const e of [...events, ...cityEvents, ...topics]) {
      if (typeof e.venue_lat === 'number' && typeof e.venue_lng === 'number') {
        map.set(e.id, haversineMeters(userLocation.lat, userLocation.lng, e.venue_lat, e.venue_lng))
      }
    }
    return map
  }, [events, cityEvents, topics, userLocation])
  const [hotEventsStatus, setHotEventsStatus] = useState('loading') // 'loading' | 'ready' | 'error'
  const [cityCountry, setCityCountry] = useState(null)
  // 'pending' | 'resolving' | 'denied' | 'error'
  const [geoState, setGeoState] = useState('pending')
  const [obPickingCity, setObPickingCity] = useState(false)
  const [obShowAuth, setObShowAuth] = useState(false)
  const [obAuthInitialTab, setObAuthInitialTab] = useState('signup')

  // ── Browser back (the navigation rule, same as the app) ───────────────────
  // Back closes the top layer: a modal, a sheet, a screen over the tabs; from
  // another tab it goes to Today; only Today with nothing open leaves the site.
  // Each layer closes the way its own back button does.
  const ready = status === 'ready'
  const onTodayTab = showToday && !showMap && !showProfileDrawer
  // Hi opens at once (2026-12-21, as the app): Today preloads the hub 0.8 s after it shows.
  useEffect(() => {
    if (!onTodayTab || (!account && !guest?.guestId)) return
    const id = setTimeout(() => prefetchHub({ owner: account?.id ?? `guest:${guest?.guestId ?? ''}`, guestId: account ? null : guest?.guestId, cityId: channelId }), 800)
    return () => clearTimeout(id)
  }, [onTodayTab, account?.id, guest?.guestId, channelId]) // eslint-disable-line react-hooks/exhaustive-deps
  useBackLayer(ready && !onTodayTab, () => goToTodayTab())
  useBackStack(ready ? dailyStack.length : 0, closeDaily)
  useBackLayer(showScopeSheet, () => setShowScopeSheet(false))
  useBackLayer(showSettings, () => setShowSettings(false))
  useBackLayer(passportSub !== null, () => setPassportSub(null))
  useBackLayer(showWorldArrivals, () => setShowWorldArrivals(false))
  useBackLayer(showCityPicker, () => setShowCityPicker(false))
  // The web play flow (mounted beside App, main.jsx) gets the account, the city it plays from, the guest and
  // what to do after a sign-up / a publish. The callbacks go through refs: the latest render's functions.
  const webAuthRef = useRef(null); webAuthRef.current = completeWebAuth
  const webDoneRef = useRef(null)
  webDoneRef.current = () => { goToTodayTab(); setTodayKey(k => k + 1) }
  useEffect(() => {
    setPlayContext({
      account, cityName: city ? shortCityName(city) : null, channelId: channelId ?? landingCity?.channelId ?? null,
      guestId: guest?.guestId ?? null, guestNickname: nickname,
      onAuthed: (u, isSignup) => webAuthRef.current?.(u, isSignup),
      onForgotPassword: () => setShowForgotPassword(true),
      onDone: () => webDoneRef.current?.(),
    })
  }, [account, city, channelId, landingCity, guest, nickname])
  useBackLayer(showEventDrawer, () => setShowEventDrawer(false))
  useBackLayer(showPeopleDrawer, () => setShowPeopleDrawer(false))
  useBackLayer(showArrivalsSheet, () => setShowArrivalsSheet(false))
  useBackLayer(showConversations, () => setShowConversations(false))
  useBackLayer(activeDm !== null, () => setActiveDm(null))
  useBackLayer(viewingProfile !== null, () => setViewingProfile(null))
  useBackLayer(showAuthScreen, () => setShowAuthScreen(false))
  useBackLayer(showNotifications, () => setShowNotifications(false))
  useBackLayer(showFriendRequests, () => setShowFriendRequests(false))
  useBackLayer(hiOpen !== null, () => setHiOpen(null))
  useBackLayer(showEventLimitReached, () => setShowEventLimitReached(false))
  useBackLayer(showEditEvent, () => setShowEditEvent(false))
  useBackLayer(showCreateTopic, () => { setShowCreateTopic(false); setEditTopic(null) })
  useBackLayer(activeTopic !== null, () => setActiveTopic(null))
  useBackLayer(activeChallenge !== null, () => setActiveChallenge(null))
  useBackLayer(activeEventId !== null, () => handleBackToCity())   // an event chat (Hi, a Map plan pin)
  useBackLayer(showCreateEvent, () => closeCreateEvent())
  useBackLayer(showNotifSettings, () => setShowNotifSettings(false))
  useBackLayer(showForgotPassword, () => closeForgotPassword())
  useBackLayer(viewingVenueId !== null, () => closeVenue())
  useBackLayer(guestProfile !== null, () => setGuestProfile(null))
  useBackLayer(showGoingModal, () => setShowGoingModal(false))
  // Their own back buttons and browser back close them the same way.
  function closeCreateEvent() {
    setShowCreateEvent(false)
    if (createFromDrawer) { setShowEventDrawer(true) }
    setCreateFromDrawer(false)
  }
  function closeForgotPassword() { setShowForgotPassword(false); setShowAuthScreen(true); setShowAuthScreenTab('login') }
  function closeVenue() {
    setViewingVenueId(null)
    // If the cold-load URL was /venue/, send user to home so the
    // landing flow takes over rather than a blank app shell.
    if (window.location.pathname.startsWith('/venue/')) {
      window.location.assign('/')
    }
  }

  // ── Screen views (analytics) ──────────────────────────────────────────────
  // One `$screen` per change of the screen on top, named like the app's routes
  // ("today", "daily/[date]", "user/[id]"…) so one query covers both platforms.
  // Topmost first, in the render order below (a later layer covers an earlier one).
  const DAILY_SCREEN = { challenge: 'daily/[date]', index: 'daily/compared', rivals: 'rivals/[city]' }
  const topDaily = dailyStack[dailyStack.length - 1]
  const screenName = !ready ? null
    : activeChallenge ? 'challenge/[id]'
    : activeTopic ? 'topic/[id]'
    : showEventLimitReached ? 'event/limit-reached'
    : showCreateEvent ? 'event/create'
    : showEditEvent ? 'event/[id]/edit'
    : showNotifSettings ? 'notification-settings'
    : showNotifications ? 'notifications'
    : showFriendRequests ? 'friend-requests'
    : hiOpen ? 'hi'
    : showForgotPassword ? 'forgot-password'
    : showProfileDrawer && showAuthScreen ? 'sign-up'
    : showProfileDrawer && showSettings ? 'settings'
    : showProfileDrawer && passportSub ? ({ photos: 'my-photos', spots: 'my-spots', friends: 'friends', visitors: 'profile-visitors', 'visitors-notification': 'profile-visitors' }[passportSub] ?? passportSub)
    : showProfileDrawer ? 'passport'
    : showConversations && activeDm ? 'dm/[id]'
    : showConversations ? 'messages'
    : viewingProfile ? 'user/[id]'
    : viewingVenueId ? 'venue/[id]'
    : showPeopleDrawer ? 'here'
    : showEventDrawer ? 'events'
    : showCityPicker ? 'switch-city'
    : showMap ? 'map'
    : showTrip ? 'trip'
    : topDaily ? (DAILY_SCREEN[topDaily.name] ?? `daily/${topDaily.name}`)
    : showLeaderboard ? 'ranks'
    : showToday ? 'today'
    : activeEventId ? 'event/[id]'
    : 'chat'
  // Hi: the chat on screen is read when it shows and when it goes (what arrived while it was watched is
  // seen), so the header icon's dot clears; never just because the city was joined (2026-11-30).
  const chatReadTarget = screenName === 'chat' && channelId ? (channelScope === 'world' ? 'world' : channelId) : null
  useEffect(() => {
    const gid = guest?.guestId
    if (!chatReadTarget || !gid) return undefined
    markChannelRead(chatReadTarget, gid).then(() => bumpHi(300))
    return () => { markChannelRead(chatReadTarget, gid).then(() => bumpHi(300)) }
  }, [chatReadTarget, guest?.guestId])
  // The same for a plan chat on screen (server read position: every device agrees; guests by guestId).
  const planReadTarget = screenName === 'event/[id]' ? activeEventId : null
  useEffect(() => {
    if (!planReadTarget || (!account && !guest?.guestId)) return undefined
    const gid = account ? null : guest?.guestId
    markPlanRead(planReadTarget, gid).then(() => bumpHi(300))
    return () => { markPlanRead(planReadTarget, gid).then(() => bumpHi(300)) }
  }, [planReadTarget, account, guest?.guestId])

  const lastScreenRef = useRef(null)
  useEffect(() => {
    if (!screenName || screenName === lastScreenRef.current) return
    const from = lastScreenRef.current
    lastScreenRef.current = screenName
    trackDeferred('$screen', { $screen_name: screenName, from_screen: from })
  }, [screenName])

  // A URL per screen (UX audit): the top screen's own address, shareable and kept on reload
  // (parseDeepLink reads them back). setUrl replaces the current history entry, so each back
  // layer's entry keeps its screen's address and back restores it. Today and Hi share the
  // city's address (hlHome tells them apart on reload); an event keeps its own (set where it opens).
  const SCREEN_PATH = { trip: '/trip', ranks: '/world', map: '/map', passport: '/passport', notifications: '/notifications',
    messages: '/conversations', hi: '/chats', settings: '/settings', 'notification-settings': '/settings', 'daily/archive': '/challenges' }
  const topDailyDate = topDaily?.name === 'challenge' && /^\d{4}-\d{2}-\d{2}$/.test(topDaily.params?.date ?? '') ? topDaily.params.date : null
  useEffect(() => {
    if (!screenName) return
    if (SCREEN_PATH[screenName]) { setUrl(SCREEN_PATH[screenName], { hlHome: false }); return }
    if (screenName === 'daily/[date]' && topDailyDate) { setUrl(`/challenge/${topDailyDate}`, { hlHome: false }); return }
    if ((screenName === 'today' || screenName === 'chat') && city) setUrl(`/city/${cityToSlug(city)}`, { hlHome: screenName === 'today' })
  }, [screenName, topDailyDate, city]) // eslint-disable-line react-hooks/exhaustive-deps

  const [obChannels, setObChannels] = useState([])
  const [obChannelsLoading, setObChannelsLoading] = useState(false)
  const [citySearchQuery, setCitySearchQuery] = useState('')
  const [cityFilter, setCityFilter] = useState('active') // 'active' | 'events' | 'online'

  // ── Lazy-load full channel list - only fetched when user actually searches ───
  // The ranked top-10 (loadChannels) is fetched on open; the full unsorted list
  // is only needed for search filtering, so we defer it until the first keystroke.
  useEffect(() => {
    if (!showCityPicker || !citySearchQuery.trim() || allChannels.length > 0) return
    let cancelled = false
    fetchChannels(null)
      .then(d => { if (!cancelled) setAllChannels(d.channels ?? []) })
      .catch(() => {})
    return () => { cancelled = true }
  }, [showCityPicker, citySearchQuery, allChannels.length]) // eslint-disable-line react-hooks/exhaustive-deps

  // ── City search on the server (2+ letters): every city in the world, any
  // language or alias ("saig" → Ho Chi Minh City). results null = not searched
  // or failed (the local list filter answers then).
  const [citySearch, setCitySearch] = useState({ q: '', results: null })
  const [cityPicking, setCityPicking] = useState(false)
  const [cityPickError, setCityPickError] = useState(null)
  useEffect(() => {
    const q = citySearchQuery.trim()
    if (!(showCityPicker || obPickingCity) || q.length < 2) { setCitySearch({ q: '', results: null }); return }
    const ctrl = new AbortController()
    const timer = setTimeout(() => {
      searchCities(q, { signal: ctrl.signal })
        .then(results => setCitySearch({ q, results }))
        .catch(() => { if (!ctrl.signal.aborted) setCitySearch({ q, results: null }) })
    }, 250)
    return () => { clearTimeout(timer); ctrl.abort() }
  }, [citySearchQuery, showCityPicker, obPickingCity])

  // ── Local legends fetch - ambassadors for this city (no filter dependency) ──
  useEffect(() => {
    if (!showPeopleDrawer || viewingProfile || !channelId) return
    fetchCityAmbassadors(channelId)
      .then(data => setLegends(data.ambassadors ?? []))
      .catch(() => {})
  }, [showPeopleDrawer, channelId]) // eslint-disable-line react-hooks/exhaustive-deps

  // ── Here-now avatar/badge resolve - by userId (presence has no avatar and an
  //    online user may be outside the paginated crew list). ──
  const onlineUserIdsKey = onlineUsers.map(u => u.userId).filter(Boolean).sort().join(',')
  useEffect(() => {
    if (!showPeopleDrawer || !channelId) return
    const ids = onlineUsers.map(u => u.userId).filter(Boolean)
    if (ids.length === 0) { setOnlineBadges({}); return }
    fetchMessageBadges(channelId, ids).then(setOnlineBadges).catch(() => {})
  }, [showPeopleDrawer, channelId, onlineUserIdsKey]) // eslint-disable-line react-hooks/exhaustive-deps

  // ── City crew fetch - triggered when people drawer opens or filters change ──
  // Guard: skip when a profile overlay is open - the crew list isn't visible.
  const crewChannelRef = useRef(null)
  useEffect(() => {
    if (!showPeopleDrawer || viewingProfile || !channelId) return
    const cid = channelId
    crewChannelRef.current = cid
    setCrewMembers([])
    setCrewPage(1)
    setCrewHasMore(false)
    setCrewLoading(true)
    fetchCityMembers(cid, { page: 1, badge: filterBadge, vibe: filterVibe, mode: filterMode })
      .then(data => {
        if (crewChannelRef.current !== cid) return
        setCrewMembers(data.members)
        setCrewHasMore(data.hasMore)
        setCrewPage(1)
      })
      .catch(() => {})
      .finally(() => { if (crewChannelRef.current === cid) setCrewLoading(false) })
  }, [showPeopleDrawer, channelId, filterBadge, filterVibe, filterMode])

  function loadMoreCrew() {
    if (!channelId || crewLoading || !crewHasMore) return
    const cid  = channelId
    const next = crewPage + 1
    setCrewLoading(true)
    fetchCityMembers(cid, { page: next, badge: filterBadge, vibe: filterVibe, mode: filterMode })
      .then(data => {
        if (crewChannelRef.current !== cid) return
        setCrewMembers(prev => [...prev, ...data.members])
        setCrewHasMore(data.hasMore)
        setCrewPage(next)
      })
      .catch(() => {})
      .finally(() => { if (crewChannelRef.current === cid) setCrewLoading(false) })
  }

  const isNearBottomRef = useRef(true) // true = auto-pin viewport to bottom on new content
  const FEED_MAX = 250 // trim oldest messages to keep React render time bounded
  const hasMoreMessagesRef = useRef(false) // mirrors hasMoreMessages state, readable inside scroll handlers
  const oldestMessageIdRef = useRef(null)  // ID of the oldest message in the feed - pagination cursor
  const loadingOlderRef    = useRef(false) // true while an older-page fetch is in flight
  const appendFeed = (items) => setFeed(prev => {
    const next = Array.isArray(items) ? [...prev, ...items] : [...prev, items]
    return next.length > FEED_MAX ? next.slice(next.length - FEED_MAX) : next
  })
  const pollRef = useRef(null)
  const activityRef = useRef(null)
  const activeRef = useRef(false)
  const knownIdsRef = useRef(new Set())
  const lastJoinAtRef = useRef(0)          // throttle: timestamp of last join shown in feed
  const promptsShownRef = useRef(new Set())// tracks which prompt subtypes have been injected
  const prevEventCountRef = useRef(0)      // detects new events added to the events list
  const prevChallengeCountRef = useRef(0)  // detects new challenges added to cityChallenges
  const locPromiseRef = useRef(null)
  const openScreenOnJoinRef = useRef(null) // set by deep link; opened after handleJoin completes
  // Stories-landing: challenge id to open after the join completes (set by a
  // Screen-2 challenge-row tap or a /c/:id primary CTA).
  const pendingChallengeRef = useRef(null)
  // True when the visitor is on the stories ad-landing (bare / or /c/:id) so
  // handleJoin joins the FEATURED city (via locPromiseRef) rather than a stale
  // saved city, and we kick off background geo (no prompt) after entry.
  const featuredEntryRef = useRef(false)
  // The IP lookup found no city: the first join opens the city picker instead of a default city.
  const geoPickerRef = useRef(false)
  // True when this session arrived via the /join landing's ?auth=signup deep-link.
  // Drives (a) the signup back button → back to /join, and (b) dropping the new
  // user straight into the World (international) channel after signup.
  const cameFromJoinRef = useRef(false)
  // Guard for the auto-bootstrap effect - prevents the deep-link auto-join
  // from firing twice under React StrictMode in dev.
  const guestAutoJoinedRef = useRef(false)
  const activeChannelRef = useRef(null) // guards against rapid-switch race conditions
  const chatInputRef = useRef(null)
  // @mention autocomplete for the shared city/event composer. Context follows the
  // active event (event chat) or falls back to the city channel.
  const mentions = useMentions({
    context:   activeEvent ? 'event' : channelScope === 'world' ? 'world' : 'city',
    channelId: activeEvent ? activeEvent.id : channelScope === 'world' ? 'world' : channelId,
    value:     input,
    setValue:  setInput,
    inputRef:  chatInputRef,
    onlineUsers,   // city context: currently-online guests become mentionable (live-only)
  })
  const sessionIdRef = useRef(PAGE_SESSION_ID)
  // Signed in or up while already in a city: a new presence session and join, so the account arrives (the server
  // records an arrival only for a session it hasn't seen in this city).
  const arriveAsAccount = (user) => {
    const cid = channelId
    const gid = guest?.guestId
    if (!cid || !gid || !user) return
    sessionIdRef.current = crypto.randomUUID()
    joinChannel(cid, sessionIdRef.current, gid, user.display_name, null, 'saved').catch(() => {})
  }
  const guestIdRef   = useRef(null)   // always-current guestId for own-message WS echo detection
  const pollFnRef = useRef(null)      // current room's poll function - called immediately on tab focus
  const tabHiddenAtRef = useRef(null) // timestamp when tab was last hidden - guards doRefresh against rapid cycles
  const socketRef = useRef(null)      // WebSocket presence client
  const nicknameRef = useRef(nickname) // tracks current nickname for use in closures
  const accountRef  = useRef(account)  // tracks current account for use in closures
  const heartbeatRef = useRef(null)   // periodic heartbeat interval
  // Tracks status for use inside effects without adding status as a reactive dep
  const statusRef = useRef('onboarding')
  // AbortController for the landing-page preview /now fetch. Aborted when bootstrap starts
  // so the preview never competes with the critical join + messages requests.
  const previewNowAbortRef = useRef(null)
  const typingTimeoutRef = useRef(null) // debounce timer for typingStop
  const isTypingRef = useRef(false)     // true while typingStart has been sent
  const fileInputRef = useRef(null)

  // Events refs
  const activeEventIdRef = useRef(null)

  // City feed cache - saved when entering event chat, restored on return to city.
  // Avoids an extra GET /messages round-trip every time the user leaves an event.
  const cityFeedCacheRef    = useRef([])           // feed snapshot before event entry
  const cityKnownIdsCacheRef = useRef(new Set())   // knownIds snapshot before event entry
  const cityCursorCacheRef  = useRef({ oldestId: null, hasMore: false }) // reverse-scroll cursor snapshot before event entry
  // City messages received via WS while the user is in event mode (normally filtered out).
  // Buffered here so they can be replayed on return - eliminates the delta fetchMessages call.
  const cityMsgBufferRef    = useRef([])           // { message } objects buffered during event mode

  const hasInstallFeedPrompt = feed.some(item => item.type === 'prompt' && item.subtype === 'install')
  // A seasonal event's live day: Today's tab wears its icon (Halloween: a pumpkin).
  const seasonalLive = useSeasonalLive()
  const chatEvent = useEventFeature('chatChips')
  const installBannerUsesBottomNav = !showCityPicker && !showEventDrawer && !showPeopleDrawer
  const showInstallOnMainSurface = status === 'ready' && (
    (!showCityPicker && !showEventDrawer && !showPeopleDrawer && !showProfileDrawer && !showConversations && !showNotifications && !showCreateEvent && !showEditEvent)
    || showCityPicker
    || showEventDrawer
    || (showPeopleDrawer && !viewingProfile)
  )
  const showInstallBanner = showInstallOnMainSurface && installPrompt.shouldShowBanner && !hasInstallFeedPrompt
  const compactInstallText = installPrompt.canUseNativePrompt
    ? t('pwa.addToHome')
    : installPrompt.instructionText

  function injectFeedInstallMessage() {
    if (
      activeEventIdRef.current ||
      installPrompt.feedPromptSeen ||
      showInstallBanner ||
      !installPrompt.shouldShowBanner
    ) {
      return
    }

    setFeed(prev => {
      if (prev.some(item => item.type === 'prompt' && item.subtype === 'install')) return prev
      installPrompt.markFeedPromptShown()
      promptsShownRef.current.add('install')
      return [
        ...prev,
        {
          type: 'prompt',
          subtype: 'install',
          id: `prompt-install-${Date.now()}`,
          text: 'Add Hilads to your home screen\nNever miss what\'s happening in your city',
          cta: installPrompt.canUseNativePrompt ? 'Add' : 'How'
        },
      ]
    })
  }

  // City member count → gates the header pill (see its render). Kept off the boot
  // critical path: only the total is needed, so limit=1 keeps it tiny. Refetch on
  // city change; skip in World scope (the World hero has no nearby/members pill).
  useEffect(() => {
    setCityMemberCount(null)
    if (!channelId || channelScope === 'world') return
    fetchCityMembers(channelId, { limit: 1 }).then(r => setCityMemberCount(r?.total ?? 0)).catch(() => {})
  }, [channelId, channelScope])

  // Lightweight unread check at boot - only fetches a boolean, not the full conversations list.
  // Full conversations are loaded by ConversationsScreen when it mounts.
  // Deferred 2 s so it doesn't compete with join + messages on the critical path.
  useEffect(() => {
    if (!account) { setConversationsHasUnread(false); setConversations(null); return }
    const t = setTimeout(() => {
      fetchConversationsUnread()
        .then(d => {
          if (d === null) {
            // 401 - session expired mid-session; sign out cleanly
            localStorage.removeItem(AUTH_FLAG_KEY)
            accountRef.current = null
            setAccount(null)
            return
          }
          setConversationsHasUnread(d.has_unread ?? false)
        })
        .catch(() => {})
    }, 2000)
    return () => clearTimeout(t)
  }, [account]) // eslint-disable-line react-hooks/exhaustive-deps

  // Load "My events" whenever the profile drawer opens - registered users only.
  // Ghost users cannot create events (event creation requires auth), so there is
  // nothing to show and no point calling the now-auth-gated endpoint.
  useEffect(() => {
    if (!showProfileDrawer || !account || !guest?.guestId) return
    setMyEventsLoaded(false)
    fetchMyEvents(guest.guestId)
      .then(data => { setMyEvents(data.events ?? []); setMyEventsLoaded(true) })
      .catch(() => setMyEventsLoaded(true))
  }, [showProfileDrawer]) // eslint-disable-line react-hooks/exhaustive-deps

  // Load my friends whenever the profile drawer opens (registered only).
  useEffect(() => {
    if (!showProfileDrawer || !account?.id) return
    setMyFriendsLoaded(false)
    fetchUserFriends(account.id)
      .then(data => { setMyFriends(data.friends ?? []); setMyFriendsLoaded(true) })
      .catch(() => setMyFriendsLoaded(true))
  }, [showProfileDrawer]) // eslint-disable-line react-hooks/exhaustive-deps

  // Pending incoming friend-request count for the badge on the Me drawer's
  // Friends tab. Bumped/decremented via per-user WS so the badge stays fresh
  // without re-fetching on every drawer open.
  useEffect(() => {
    if (!account?.id) { setFriendReqCount(0); return }
    fetchIncomingFriendRequestCount().then(setFriendReqCount).catch(() => {})
    const sock = socketRef.current
    if (!sock?.on) return
    const offRecv   = sock.on('friendRequestReceived',  () => setFriendReqCount(c => c + 1))
    const offCxled  = sock.on('friendRequestCancelled', () => setFriendReqCount(c => Math.max(0, c - 1)))
    const offAccept = sock.on('friendRequestAccepted',  () => { /* I'm the sender; my outgoing went down, not incoming */ })
    return () => { offRecv(); offCxled(); offAccept() }
  }, [account?.id])

  // PR7 - Leaderboard 🏆 chip in the city header. One bounded fetch per
  // (account, channelId) change. limit=1 so we only round-trip the caller's
  // me.rank/me.points - the list is fetched in full only when the user
  // opens the dedicated screen.
  useEffect(() => {
    let cancelled = false
    if (!account?.id || !channelId) { setMyCityRank(null); return }
    fetchLeaderboard({
      scope: 'city', period: 'month', limit: 1, offset: 0,
      cityId: `city_${channelId}`,
    }).then(res => {
      if (cancelled) return
      setMyCityRank(res?.me?.rank ?? null)
    })
    return () => { cancelled = true }
  }, [account?.id, channelId])

  // Fetch notification unread count once on account load.
  // Badge is kept current via local state transitions:
  //   - NotificationsScreen sets it to the true server count on open
  //   - handleMarkAllRead / handleClickNotif decrement it locally
  // Deferred 2 s so it doesn't compete with join + messages on the critical path.
  useEffect(() => {
    if (!account) { setNotifUnreadCount(0); return }
    let cancelled = false
    const t = setTimeout(() => {
      fetchUnreadCount()
        .then(d => {
          if (cancelled) return
          if (d === null) {
            // 401 - session expired mid-session; sign out cleanly
            localStorage.removeItem(AUTH_FLAG_KEY)
            accountRef.current = null
            setAccount(null)
            return
          }
          setNotifUnreadCount(d.count)
        })
        .catch(() => {})
    }, 2000)
    return () => { cancelled = true; clearTimeout(t) }
  }, [account]) // eslint-disable-line react-hooks/exhaustive-deps

  // V6: unread counts per category (the bell, "While you were away", the tab badges).
  useNotifCountsSync(!!account)
  // Hi: the header icon's number and dot (members and guests; backend Hi::counts).
  useHiCountsSync({ member: !!account, guestId: guest?.guestId, cityId: channelId, enabled: !!account || !!guest?.guestId })
  // Phase 1: members → their conversations, guests → the city chat (they can talk there). Phase 2: the Hi screen.
  const openHi = (opts = {}) => setHiOpen(opts)
  const notifCounts = useNotifCounts()
  // The Launch Season's temporary 5th tab (only while a season is Upcoming or Running).
  const seasonTab = useContestTab()

  // V6: opening a tab clears its badge (the notifications behind it are read).
  const chatTabActive = !showToday && !showMap && !showProfileDrawer && !showEventDrawer && !showCityPicker
    && !showPeopleDrawer && !showConversations && !showNotifications && !showLeaderboard && !showTrip
  const badgeTab = chatTabActive ? 'chat' : showProfileDrawer ? 'passport' : showLeaderboard ? 'ranks' : null
  useEffect(() => {
    const types = { chat: ['mention', 'city_here'], passport: ['daily_local_pass', 'daily_season_result'], ranks: ['daily_result', 'daily_rank'] }[badgeTab]
    if (!types || !notifCounts.badges[badgeTab]) return
    patchNotifCounts(c => ({ ...c, badges: { ...c.badges, [badgeTab]: 0 } }))
    markNotificationTypesRead(types).then(refreshNotifCounts)
  }, [badgeTab, notifCounts.badges]) // eslint-disable-line react-hooks/exhaustive-deps


  // Register push when account becomes available (login/register or page reload with session).
  // Also handles silent re-registration when permission was already granted.
  // Deferred 3 s - completely non-critical, must not compete with join/messages.
  useEffect(() => {
    if (!account) return
    const t = setTimeout(() => { registerPush().catch(() => {}) }, 3000)
    return () => clearTimeout(t)
  }, [account?.id]) // eslint-disable-line react-hooks/exhaustive-deps

  // Handle navigate messages from the service worker (push notification click).
  useEffect(() => {
    if (!('serviceWorker' in navigator)) return
    const handler = (e) => {
      if (e.data?.type !== 'navigate') return
      const url  = e.data.url ?? '/'
      const path = new URL(url, window.location.origin).pathname
      if (path === '/conversations' || path === '/chats') { setHiOpen({ view: 'chats' }); return }   // Hi: conversations in one place
      if (path === '/notifications')  { setShowNotifications(true); return }
      if (path === '/friend-requests') { setShowFriendRequests(true); return }
      if (path === '/photo-rules') { openPhotoRules('notification'); return }
      const eventMatch = path.match(/^\/event\/(?:[a-z0-9-]+-)?([a-f0-9]{16})$/i)
      if (eventMatch) {
        const eid = eventMatch[1].toLowerCase()
        const ev  = events.find(e => e.id === eid) ?? cityEvents.find(e => e.id === eid)
        if (ev) handleSelectEvent(ev)
        else    setShowEventDrawer(true)
        return
      }
      const userMatch = path.match(/^\/user\/([a-f0-9-]+)$/)
      if (userMatch) {
        openProfile(userMatch[1], '')
      }
      if (path === '/me') {
        setShowProfileDrawer(true)
      }
    }
    navigator.serviceWorker.addEventListener('message', handler)
    return () => navigator.serviceWorker.removeEventListener('message', handler)
  }, [events, cityEvents]) // eslint-disable-line react-hooks/exhaustive-deps

  // Keep statusRef in sync so effects can read current status without reactive deps.
  useEffect(() => { statusRef.current = status }, [status])

  // Keep accountRef + nicknameRef in sync so closures always see the latest identity.
  // Also re-assert WS presence when login/logout happens mid-session.
  useEffect(() => {
    accountRef.current = account
    SELF_IDENTITY.userId = account?.id ?? null
    // Registered users: override nicknameRef with the backend display_name immediately.
    if (account?.display_name) {
      nicknameRef.current = account.display_name
    }
    if (status === 'ready' && activeChannelRef.current && socketRef.current) {
      socketRef.current.joinRoom(
        activeChannelRef.current,
        sessionIdRef.current,
        nicknameRef.current,
        account?.id ?? null,
        account?.mode ?? 'exploring',
        guestIdRef.current,
      )
    }
    // Subscribe to the per-user WS channel so friend-request events reach
    // this tab. Replayed automatically on reconnect via the socket client.
    if (account?.id && socketRef.current) {
      socketRef.current.joinUser(account.id)
    }
  }, [account]) // eslint-disable-line react-hooks/exhaustive-deps

  // Once a city is joined, the header names that channel: an entry lookup (IP, featured
  // city) that lands later must not rename it, or the header says Saigon over Berlin's content.
  const joinedCityRef = useRef(false)
  function showEntryCity(name, country, timezone) {
    if (joinedCityRef.current) return
    setCity(name)
    setCityCountry(country)
    setCityTimezone(timezone)
  }

  // Show the featured city's live content as a PREVIEW on the landing (no join, header untouched):
  // used when the visitor's own city is unknown, behind the city picker.
  function previewFeaturedCity() {
    fetchCityBySlug(FEATURED_CITY.slug).then(data => {
      if (!data || joinedCityRef.current) return
      setPreviewChannelId(data.channelId)
      setPreviewTimezone(data.timezone ?? 'UTC')
    }).catch(() => {})
  }

  // IP → city at the edge (/api/geo, no GPS prompt), with a 1.5 s budget. Every lookup is measured
  // (geo_detection: state, source, reason, delay; never the IP).
  //   city_matched    → a Hilads city within 50 km
  //   country_matched → the nearest Hilads city in the visitor's country
  //   anything else (unknown / data centre / too slow / error) → null: the caller shows the city
  //   picker. NEVER a default city (it used to be Saigon for everyone not found in time).
  const GEO_BUDGET_MS = 1500
  function fetchGeo(path, { raw = false, budget = GEO_BUDGET_MS } = {}) {
    const t0 = performance.now()
    let timedOut = false
    return Promise.race([
      fetch('/api/geo', { headers: { Accept: 'application/json' } }).then(r => (r.ok ? r.json() : null)).catch(() => null),
      new Promise(resolve => setTimeout(() => { timedOut = true; resolve(null) }, budget)),
    ]).then(geo => {
      if (geo?.network === 'datacenter') setNetHint('dc')
      track('geo_detection', {
        path,
        state: geo?.state ?? (timedOut ? 'timeout' : 'error'),
        via: geo?.via ?? null, source: geo?.source ?? null, reason: geo?.reason ?? null,
        km: geo?.km ?? null, visitor_country: geo?.visitorCountry ?? null, city: geo?.city ?? null,
        server_ms: geo?.ms ?? null, client_ms: Math.round(performance.now() - t0), list: geo?.list ?? null,
      })
      if (raw) return geo
      const ok = geo && (geo.state === 'city_matched' || geo.state === 'country_matched') && geo.channelId
      return ok ? geo : null
    })
  }

  // Bare-root landing: the visitor's city by IP (State A), else the city picker (State B).
  // Returns the location to join, or null (nothing is joined; handleJoin opens the picker).
  function resolveLandingCity() {
    featuredEntryRef.current = true
    geoPickerRef.current = false
    return fetchGeo('landing').then(geo => {
      if (geo) {
        showEntryCity(geo.city, geo.country, geo.timezone)
        setPreviewChannelId(geo.channelId)
        setPreviewTimezone(geo.timezone ?? 'UTC')
        setLandingState('city_join')
        setDetectedCity(geo.city)
        setIpChannelId(geo.channelId)
        fetchChannels().then(list => {
          const ch = (list?.channels ?? []).find(c => c.channelId === geo.channelId)
          const n = Number(ch?.activeUsers ?? 0)
          if (n > 0) setPreviewLiveCount(n)
        }).catch(() => {})
        return { channelId: geo.channelId, city: geo.city, timezone: geo.timezone, country: geo.country, how: 'ip' }
      }
      // No confident city: the picker, never a default city. The featured city only fills the
      // landing's preview behind it.
      geoPickerRef.current = true
      setLandingState('city_picker')
      setDetectedCity('unknown')
      previewFeaturedCity()
      return null
    })
  }

  // The Today landing's city (2026-12-05). The landing is on screen at once, whatever this takes:
  //   1. IP (/api/geo), 3 s (the owner's own Reddit visit timed out at 1.5 s and got the picker)
  //   2. the browser's time zone (Asia/Ho_Chi_Minh → Saigon), 3. its language's country (es-AR → Argentina)
  //   none → "Choose your city" (the picker opens on that, or on Play). Never a default city.
  // Returns the location to join, or null. Nothing is joined here: Play does.
  function resolveTodayCity() {
    featuredEntryRef.current = true
    geoPickerRef.current = false
    const citiesP = import('../api/_cities.mjs').then(m => m.CITIES).catch(() => [])
    const done = (loc, method, extra = {}) => {
      track('city_auto_detected', { success: !!loc, method: method ?? 'none', city: loc?.city ?? null, ...extra, ...campaignTags() })
      setLandingCity(loc)
      setLandingCityStatus(loc ? 'ok' : 'failed')
      if (loc) {
        setCity(loc.city)
        setCityCountry(loc.country ?? null)
        setPreviewChannelId(loc.channelId)
        setPreviewTimezone(loc.timezone ?? 'UTC')
        setDetectedCity(loc.city)
      } else {
        setDetectedCity('unknown')
      }
      return loc
    }
    return fetchGeo('today_landing', { budget: 3000 }).then(async (geo) => {
      if (geo) {
        setIpChannelId(geo.channelId)
        return done({ channelId: geo.channelId, city: geo.city, country: geo.country, timezone: geo.timezone, how: 'ip' }, 'ip', { geo_state: geo.state })
      }
      let tz = null
      try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone } catch { tz = null }
      const langs = (typeof navigator !== 'undefined' && (navigator.languages?.length ? navigator.languages : [navigator.language])) || []
      const { location, method } = guessCity(await citiesP, { tz, langs })
      return done(location ? { ...location, how: 'ip' } : null, method, { timezone: tz })
    })
  }

  // ── Deep link resolution on cold load ─────────────────────────────────────
  // Runs once. If the URL is /city/:slug or /event/:id, override geolocation
  // by pointing locPromiseRef at the linked city before handleJoin fires.
  useEffect(() => {
    const link = parseDeepLink()
    if (!link) return
    // A city / event / topic / past link joins without the IP lookup: ask /api/geo for the network only, so a
    // crawler from a data centre (link previewers render these pages) records no arrival.
    if (['city', 'past', 'event', 'topic', 'landing_challenge'].includes(link.type)) {
      fetch('/api/geo', { headers: { Accept: 'application/json' } }).then(r => (r.ok ? r.json() : null))
        .then(g => { if (g?.network === 'datacenter') setNetHint('dc') }).catch(() => {})
    }

    if (link.type === 'city') {
      locPromiseRef.current = fetchCityBySlug(link.slug).then(data => {
        if (!data) return null
        setCity(data.city)
        setCityCountry(data.country)
        setCityTimezone(data.timezone)
        return { channelId: data.channelId, city: data.city, timezone: data.timezone, country: data.country, how: 'link' }
      })
    }

    if (link.type === 'past') {
      // Same city resolution as a /city/:slug link, then auto-open the archive
      // once the join completes (handled below via openScreenOnJoinRef).
      openScreenOnJoinRef.current = 'past'
      locPromiseRef.current = fetchCityBySlug(link.slug).then(data => {
        if (!data) return null
        setCity(data.city)
        setCityCountry(data.country)
        setCityTimezone(data.timezone)
        return { channelId: data.channelId, city: data.city, timezone: data.timezone, country: data.country, how: 'link' }
      })
    }

    if (link.type === 'event') {
      locPromiseRef.current = fetchEventById(link.id).then(async data => {
        if (!data) return null
        const { event, cityName, country, timezone } = data
        setCity(cityName)
        setCityCountry(country)
        setCityTimezone(timezone)
        // After join the city, open the event - defer until handleJoin completes
        setTimeout(() => handleSelectEvent(event), 800)
        return { channelId: event.channel_id, city: cityName, timezone, country, how: 'link' }
      })
    }

    if (link.type === 'topic') {
      locPromiseRef.current = fetchTopicById(link.id).then(data => {
        if (!data) return null
        const { topic, channelId, cityName, country, timezone } = data
        setCity(cityName)
        setCityCountry(country)
        setCityTimezone(timezone)
        setTimeout(() => setActiveTopic(topic), 800)
        return { channelId, city: cityName, timezone, country, how: 'link' }
      })
    }

    if (link.type === 'challenge') {
      // A shared challenge (esp. an INTERNATIONAL one, e.g. HCMC → São Paulo)
      // must open for the recipient in THEIR OWN city - not the challenge's
      // origin city. So we place the visitor via IP geolocation (/api/geo, no
      // GPS prompt) and fall back to the origin city only when IP finds no
      // supported city. pendingChallengeRef makes the post-join flow open the
      // challenge chat once the visitor's city is loaded (challenge chat is its
      // own channel, independent of which city the user is in).
      locPromiseRef.current = fetchChallengeById(link.id).then(async data => {
        if (!data) return null
        const { challenge, channelId, cityName, country, timezone } = data
        pendingChallengeRef.current = challenge.id
        const origin = { channelId, city: cityName, timezone, country, how: 'link' }
        // IP geo raced against a short budget (/api/geo answers in ~30ms; the
        // budget only covers a cold lambda boot). Failure/timeout → origin.
        const geo = await fetchGeo('challenge')
        const loc = geo
          ? { channelId: geo.channelId, city: geo.city, timezone: geo.timezone, country: geo.country, how: 'ip' }
          : origin
        showEntryCity(loc.city, loc.country ?? null, loc.timezone ?? 'UTC')
        return loc
      })
    }

    if (link.type === 'landing_challenge') {
      // /c/:id AD-CREATIVE deep link. Resolve the challenge + its host city and
      // highlight it on the stories landing, but DO NOT auto-join (this type is
      // excluded from the guest auto-join list below). The primary CTA / row tap
      // joins into it via pendingChallengeRef. Falls back to the featured city on 404.
      featuredEntryRef.current = true
      setLandingState('deep_link')   // /c/:id CTA = "Take this challenge 🔥", no IP detection
      locPromiseRef.current = fetchChallengeById(link.id).then(data => {
        if (!data) return resolveLandingCity()   // a broken ad link: the visitor's city by IP, never a default city
        const { challenge, channelId, cityName, country, timezone } = data
        setLandingChallenge(challenge)
        pendingChallengeRef.current = challenge.id
        setCity(cityName)
        setCityCountry(country)
        setCityTimezone(timezone)
        setPreviewChannelId(channelId)
        setPreviewTimezone(timezone ?? 'UTC')
        fetchChannels().then(list => {
          const ch = (list?.channels ?? []).find(c => c.channelId === channelId)
          const n = Number(ch?.activeUsers ?? 0)
          if (n > 0) setPreviewLiveCount(n)
        }).catch(() => {})
        return { channelId, city: cityName, timezone, country, how: 'link' }
      })
    }

    if (link.type === 'leaderboard') {
      // Read when the screen opens (a ref: the state would still be the first render's there).
      leaderboardLinkRef.current = { scope: link.scope ?? null, period: link.period ?? null }
      openScreenOnJoinRef.current = 'leaderboard'
    }
    if (link.type === 'challenges')      openScreenOnJoinRef.current = 'challenges'
    if (link.type === 'daily')           openScreenOnJoinRef.current = `daily:${link.date}`
    if (link.type === 'map')             openScreenOnJoinRef.current = 'map'
    if (link.type === 'conversations')   openScreenOnJoinRef.current = 'conversations'
    if (link.type === 'hi')              openScreenOnJoinRef.current = { hi: { view: link.view, scope: link.scope } }
    if (link.type === 'notifications')   openScreenOnJoinRef.current = 'notifications'
    if (link.type === 'passport')        openScreenOnJoinRef.current = 'passport'
    if (link.type === 'trip')            openScreenOnJoinRef.current = `trip:${link.section}`
    if (link.type === 'settings')        openScreenOnJoinRef.current = 'settings'
    if (link.type === 'reset-password')  setResetPasswordToken(link.token)
    if (link.type === 'verify-email')    setVerifyEmailToken(link.token)
    if (link.type === 'forgot-password') setShowForgotPassword(true)
  }, []) // eslint-disable-line react-hooks/exhaustive-deps


  // Back only closes layers (lib/backLayers); a city or event change is never a
  // history step (setUrl replaces). An entry made before a city switch still has
  // the old city's URL: landing on it, keep the URL on where you are now.
  useEffect(() => {
    const onPop = () => {
      if (currentUrlPath && window.location.pathname !== currentUrlPath) {
        window.history.replaceState(window.history.state, '', currentUrlPath)
      }
    }
    window.addEventListener('popstate', onPop)
    return () => window.removeEventListener('popstate', onPop)
  }, [])

  useEffect(() => {
    // Resolve the target city. The stories ad-landing (bare / or /c/:id) features
    // a fixed city with NO GPS prompt; real deep links keep geolocation as the
    // fallback. Registered users with a saved city auto-rejoin (below) and never
    // await locPromiseRef, so we skip resolving anything for them.
    if (!locPromiseRef.current) {
      const entryLink   = parseDeepLink()
      const storiesEntry = !entryLink || entryLink.type === 'landing_challenge'
      const willAutoRejoin = !!localStorage.getItem(AUTH_FLAG_KEY) && !!loadIdentity()?.channelId
      if (todayLandingRef.current) {
        // A new visitor on /: the Today landing finds their city (IP, time zone, language), no join.
        locPromiseRef.current = resolveTodayCity()
      } else if (storiesEntry && !willAutoRejoin) {
        // Bare / : IP-detect the closest supported city (State A/B), no GPS prompt.
        // (/c/:id already set locPromiseRef above, so it never reaches here.)
        locPromiseRef.current = resolveLandingCity()
      } else {
        // Registered / unhandled routes: resolve a city by IP too - never a GPS
        // prompt on any landing/entry surface.
        locPromiseRef.current = resolveLandingCity()
      }
    }

    // Resolve auth state BEFORE auto-rejoining so handleJoin always has the
    // correct identity. Without this, accountRef.current is null when
    // handleJoin runs and falls back to the guest nickname from localStorage.
    // Only call if the device has ever had a registered session - skip for pure
    // guests to avoid a guaranteed 401 on every mount.
    if (localStorage.getItem(AUTH_FLAG_KEY)) {
      authMe()
        .then(data => {
          if (data) {
            accountRef.current = data.user // sync ref so handleJoin reads it immediately
            setAccount(data.user)
            // One PostHog person per human: the account id on every visit, not only at log-in.
            identifyUser(data.user.id, { account_type: 'registered' })
            // Auto-rejoin if the user has a saved city - skip the landing page entirely
            const saved = loadIdentity()
            if (saved?.channelId) {
              setRehydrating(false) // clear BEFORE rejoin - else a later logout
              handleJoin(null)      // (status→onboarding) gets stuck on the spinner
              return
            }
            // Signed in but no saved city (signed up on another device/browser):
            // a public deep link must still resolve a city and join, or the URL
            // dead-ends on LandingPage exactly like the logged-out case did.
            if ((isPublicEntryLink(parseDeepLink()) || isBareHome(parseDeepLink())) && !guestAutoJoinedRef.current) {
              guestAutoJoinedRef.current = true
              setRehydrating(false)
              handleJoin(null)
              return
            }
          } else {
            // 401 - session expired; clear the flag so future mounts skip this call
            localStorage.removeItem(AUTH_FLAG_KEY)
          }
          setRehydrating(false)
        })
        .catch(() => {
          setRehydrating(false)
          /* network error - keep flag, session may still be valid */
        })
    } else {
      // ── Guest auto-bootstrap on deep-link entry ────────────────────────────
      // First-time visitors hitting a public deep link (/city/:slug, /event/*,
      // /e/*, /t/*) should land directly on the content, not on LandingPage.
      // Auto-create a guest session in the background. LandingPage stays the
      // entry point only for direct hilads.live/ visits (the marketing path).
      const link = parseDeepLink()
      // The Today landing joins on Play only (2026-12-05).
      if ((isPublicEntryLink(link) || isBareHome(link)) && !guestAutoJoinedRef.current && !todayLandingRef.current) {
        guestAutoJoinedRef.current = true
        // handleJoin awaits locPromiseRef.current (already set by the deep-link
        // resolver effect above), creates the guest session, joins the
        // channel, flips status to 'ready'. The user never sees LandingPage.
        // Bare / (W5): a first visit joins the IP city like the landing's
        // "Join" (featured = no GPS prompt); a returning guest rejoins theirs.
        handleJoin(null, null, isBareHome(link) && !loadIdentity()?.channelId ? { featured: true } : null)
      }
    }

    // Tab close is treated as a SILENT disconnect, not an explicit leave -
    // intentionally NO leaveRoom / disconnectBeacon here. The WS server's 20s
    // grace + 5-min heartbeat TTL (HEARTBEAT_TTL_MS) lets the user linger on
    // the Here screen the same way mobile users do when the app is killed.
    // City switch still calls leaveRoom (see channel-change handler below) -
    // that's a different intent and stays instant. If you reopen the tab
    // inside the window, joinRoom on mount re-registers the same session
    // and the presence row just gets its last_seen_at bumped.

    // When returning to a hidden tab: re-assert presence and refresh messages.
    // Send joinRoom (not just heartbeat) so the session is re-registered if it somehow expired.
    // Guard: only call doRefresh when the tab was hidden for ≥10 s - prevents permission dialogs
    // and rapid tab-switches from firing fetchMessages multiple times per session.
    const handleVisibilityChange = () => {
      if (document.hidden) {
        tabHiddenAtRef.current = Date.now()
        return
      }
      if (!activeRef.current) return
      if (activeChannelRef.current) {
        socketRef.current?.joinRoom(activeChannelRef.current, sessionIdRef.current, nicknameRef.current, accountRef.current?.id ?? null, accountRef.current?.mode ?? 'exploring', guestIdRef.current)
      }
      const hiddenMs = tabHiddenAtRef.current ? Date.now() - tabHiddenAtRef.current : Infinity
      tabHiddenAtRef.current = null
      if (hiddenMs >= 10_000) {
        pollFnRef.current?.()
      }
    }
    document.addEventListener('visibilitychange', handleVisibilityChange)

    const handleKeyDown = (e) => { if (e.key === 'Escape') setLightboxUrl(null) }
    document.addEventListener('keydown', handleKeyDown)

    return () => {
      clearInterval(pollRef.current)
      clearInterval(heartbeatRef.current)
      activeRef.current = false
      clearTimeout(activityRef.current)
      clearTimeout(typingTimeoutRef.current)
      socketRef.current?.disconnect()
      document.removeEventListener('visibilitychange', handleVisibilityChange)
      document.removeEventListener('keydown', handleKeyDown)
    }
  }, [])

  // Sticky-bottom scroll: keep the viewport pinned to the bottom whenever the user
  // is already there. Fires synchronously after every DOM commit (useLayoutEffect) so
  // the browser never paints an intermediate scroll position.
  //
  // "Near bottom" is tracked by the scroll listener below (isNearBottomRef). It starts
  // true so the initial load always lands at the bottom. When the user scrolls up it
  // becomes false; when they scroll back within 150 px of the bottom it becomes true
  // again. Any new feed item - messages, event pills, topic pills, system items - will
  // keep them pinned as long as they haven't scrolled away.
  //
  // Channel/event switch: feed clears to [] → reset isNearBottomRef = true so the next
  // channel also starts pinned.
  const messagesContainerRef = useRef(null)
  useLayoutEffect(() => {
    const container = messagesContainerRef.current
    if (!container) return

    if (feed.length === 0) {
      isNearBottomRef.current = true   // arm pinning for the next channel's content
      return
    }

    if (isNearBottomRef.current) {
      container.scrollTop = container.scrollHeight
    }
  }, [feed])

  // Late-loading media (avatar thumbs, image messages, link-preview cards like the
  // Google Maps embed) grows the feed AFTER the feed-change scroll above has run,
  // with no state change to re-trigger it - so the viewport drifts off the bottom
  // and you land mid-conversation. Re-pin whenever any <img>/<iframe> inside the
  // feed finishes loading, but only while the user is already at the bottom.
  // `load` doesn't bubble, so listen in the capture phase.
  useEffect(() => {
    const container = messagesContainerRef.current
    if (!container) return
    const repin = () => { if (isNearBottomRef.current) container.scrollTop = container.scrollHeight }
    container.addEventListener('load', repin, true)
    return () => container.removeEventListener('load', repin, true)
  }, [status])

  // ── Load older messages (pagination) ─────────────────────────────────────
  // Triggered by the scroll listener below when the user scrolls near the top.
  // Uses refs throughout to avoid stale closures - the scroll handler is attached once.

  async function loadOlderMessages() {
    // Same machinery for city and event chat - they share the feed + scroll
    // container. When an event is open we page its messages; otherwise the city.
    const eventId   = activeEventIdRef.current
    const channelId = activeChannelRef.current
    if ((!eventId && !channelId) || loadingOlderRef.current || !hasMoreMessagesRef.current || !oldestMessageIdRef.current) return

    const container        = messagesContainerRef.current
    const scrollHeightBefore = container?.scrollHeight ?? 0
    const scrollTopBefore    = container?.scrollTop    ?? 0

    loadingOlderRef.current = true
    setLoadingOlder(true)

    try {
      const data = eventId
        ? await fetchEventMessages(eventId, { beforeId: oldestMessageIdRef.current, limit: 50 })
        : await fetchMessages(channelId, { beforeId: oldestMessageIdRef.current, limit: 50 })
      // bail if the user switched context (city/event) while loading
      if (eventId ? activeEventIdRef.current !== eventId : activeChannelRef.current !== channelId) return

      const msgs  = data.messages ?? []
      const fresh = msgs.filter(m => !knownIdsRef.current.has(messageKey(m)))
      fresh.forEach(m => knownIdsRef.current.add(messageKey(m)))

      // Cursor = oldest message that HAS an id (system rows now carry one too).
      const nextOldest = msgs.find(m => m.id)?.id
      if (nextOldest) oldestMessageIdRef.current = nextOldest

      if (fresh.length > 0) {
        setFeed(prev => [...fresh.map(m => toFeedItem(m)).filter(Boolean), ...prev])
      }

      // Stop if the cursor couldn't advance: a page with no id-bearing message
      // would otherwise refetch the SAME before_id forever (the request flood).
      const more = (data.hasMore ?? false) && !!nextOldest
      hasMoreMessagesRef.current = more
      setHasMoreMessages(more)

      // Restore scroll position: pin to the same visual content, not the same pixel offset
      requestAnimationFrame(() => {
        if (container) {
          container.scrollTop = scrollTopBefore + (container.scrollHeight - scrollHeightBefore)
        }
      })
    } catch {
      // silent - user can scroll up again to retry
    } finally {
      loadingOlderRef.current = false
      setLoadingOlder(false)
    }
  }

  useEffect(() => {
    if (!pendingQuestion) return
    const item = feed.find(f => f.id === pendingQuestion.id)
    if (!item) return   // not loaded yet: runs again when the feed arrives
    setPendingQuestion(null)
    if (pendingQuestion.reply) {
      // Hi's reply card (2026-12-26): the reply to that message ready.
      setReplyingTo({ id: item.id, nickname: item.nickname, content: item.content ?? '', type: item.type ?? 'text' })
      setTimeout(() => chatInputRef.current?.focus(), 80)
    } else if (pendingQuestion.answer) {
      replyToQuestion(item, 'hi_bar')
      setTimeout(() => chatInputRef.current?.focus(), 80)
    }
    setTimeout(() => scrollToMessage(item.id), 300)
  }, [pendingQuestion, feed]) // eslint-disable-line react-hooks/exhaustive-deps

  // Open on a message once it is loaded ("Also shared in World", 2026-12-20).
  const [pendingScroll, setPendingScroll] = useState(null)
  useEffect(() => {
    if (!pendingScroll) return
    const m = feed.find(f => f.id === pendingScroll)
    if (!m) return
    setPendingScroll(null)
    setTimeout(() => scrollToMessage(m.threadOf ?? m.id), 300)
  }, [pendingScroll, feed]) // eslint-disable-line react-hooks/exhaustive-deps

  // Every question of the day in the feed (fix 3: replies to one show a short tag).
  const questionIds = new Set(feed.filter(f => f.type === 'hi_question').map(f => f.id))
  // Hi questions shared in World (2026-12-20): the replies under a loaded shared answer move right under it
  // (indented, _thread), oldest first, in both chats; the rest keeps its time order.
  const viewFeed = (() => {
    const answers = new Set(feed.filter(f => f.hiAnswer && f.id).map(f => f.id))
    if (answers.size === 0) return feed
    const under = new Map()
    for (const f of feed) if (f.threadOf && answers.has(f.threadOf)) under.set(f.threadOf, [...(under.get(f.threadOf) ?? []), { ...f, _thread: true }])
    const out = []
    for (const f of feed) {
      if (f.threadOf && answers.has(f.threadOf)) continue
      out.push(f)
      if (f.hiAnswer && under.has(f.id)) out.push(...under.get(f.id))
    }
    return out
  })()
  const questionText = (it) => it?.payload?.questionI18n?.[i18n.language] ?? it?.content ?? ''
  // The new question format's reactions on an answer (2026-12-24), next to the heart: "Same here 2 · No way! 1".
  const hiReactLine = (a, tt) => {
    const r = a?.hiReactions
    if (!r) return ''
    return ['same', 'noway', 'want'].filter(k => r[k] > 0).map(k => `${tt(`hiq.react.${k}`, { ns: 'chat' })} ${r[k]}`).join(' · ')
  }
  // entry (2026-12-23): where the reply box was opened from, for "answer started" (lib/questionEvents).
  const replyToQuestion = (it, entry = 'other') => {
    answerStarted(it.id, channelScopeRef.current === 'world' ? 'world_chat' : 'city_chat', entry, account ? null : guest?.guestId)
    // The new question format (2026-12-24): a question with a type opens its own page; without one (Admin's switch
    // off) the reply box as before.
    if (typeof it?.payload?.kind === 'string') {
      const cid = it.payload.cityId ?? String(city?.channelId ?? '').replace(/^city_/, '')
      if (cid) { setHiQ({ cityId: Number(cid), entry }); return }
    }
    setReplyingTo({ id: it.id, nickname: it.nickname || 'Hilads', content: questionText(it), type: 'text',
      note: t('hi.sharedNote', { ns: 'chat' }) })
  }

  function scrollToMessage(id) {
    const el = msgRefsMap.current.get(id)
    if (!el) return
    el.scrollIntoView({ behavior: 'smooth', block: 'center' })
    setHighlightedMsgId(id)
    setTimeout(() => setHighlightedMsgId(null), 1500)
  }

  const EMOJI_TO_TYPE = { '❤️': 'heart', '👍': 'like', '😂': 'laugh', '😮': 'wow', '🔥': 'fire' }

  function triggerReactionBurst(emojiOrType, messageId) {
    const el = msgRefsMap.current.get(messageId)
    if (!el) return // message not visible - skip
    const rect = el.getBoundingClientRect()
    const x    = rect.left + rect.width  / 2
    const y    = rect.top  + rect.height * 0.3
    const type = EMOJI_TO_TYPE[emojiOrType] ?? emojiOrType
    const id   = ++reactionBurstIdRef.current
    setReactionBursts(prev => [...prev, { id, type, x, y }])
  }
  // Keep ref current so the socket listener (closed over on mount) always calls the latest version
  triggerReactionBurstRef.current = triggerReactionBurst

  // City-channel reaction toggle (shared by the reaction pills + action bubble).
  // Includes the local burst animation + the WS sendReaction the other surfaces
  // don't need.
  const reactChannelMsg = async (msgId, emoji) => {
    if (!msgId) return
    const isWorld = channelScopeRef.current === 'world'
    const target = feed.find(m => m.id === msgId)
    if (target?.hiAnswer && emoji === '❤️' && !target.reactions?.find(r => r.emoji === '❤️')?.self) track('hi_answer_like', { where: isWorld ? 'world' : 'city', platform_surface: 'web' })
    triggerReactionBurst(emoji, msgId)
    socketRef.current?.sendReaction(EMOJI_TO_TYPE[emoji] ?? emoji, msgId, isWorld ? 'world' : channelId, accountRef.current?.id ?? null)
    try {
      const reactions = isWorld
        ? await toggleWorldReaction(msgId, emoji, guest?.guestId)
        : (await toggleChannelReaction(channelId, msgId, emoji, guest?.guestId)).reactions
      setFeed(prev => prev.map(m => m.id === msgId ? { ...m, reactions } : m))
    } catch { /* silent */ }
  }

  // Attach scroll listener to the messages container.
  // - Tracks isNearBottomRef: true when within 150 px of the bottom, false otherwise.
  //   This drives the sticky-bottom behavior in useLayoutEffect([feed]) above.
  // - Fires loadOlderMessages when the user scrolls within 200 px of the top.
  // Re-attaches whenever status changes so the ref is always populated.
  // Collapse-on-scroll for the event header. The container is shared with the
  // city channel scroll, but the .event-header--collapsed class only takes
  // effect when the event-header is rendered (event mode), so it's safe to
  // toggle unconditionally.
  const [eventHeaderCollapsed, setEventHeaderCollapsed] = useState(false)
  const eventHeaderCollapsedRef = useRef(false)
  // The feed scrolled into history: the pinned challenge shrinks to a slim pill.
  const [pinCompact, setPinCompact] = useState(false)
  const pinCompactRef = useRef(false)
  // Today's challenge as the pin loaded it (the quick-start theme chip).
  const [dailyToday, setDailyToday] = useState(null)
  // Nobody wrote in the city today (a plain text message, type absent = text): the quick-start chips show.
  const quietToday = useMemo(() => {
    const dayStart = new Date(); dayStart.setHours(0, 0, 0, 0)
    const at = (v) => (typeof v === 'number' ? v * 1000 : Date.parse(v))
    return !feed.some(m => (m.type === 'message' || m.type === 'text') && !!m.createdAt && at(m.createdAt) >= dayStart.getTime())
  }, [feed])

  useEffect(() => {
    const container = messagesContainerRef.current
    if (!container) return

    const handleScroll = () => {
      const dist = container.scrollHeight - container.scrollTop - container.clientHeight
      isNearBottomRef.current = dist < 150
      setAwayFromLatest(dist > 600)

      // Toggle the event-header collapsed class once the user scrolls past a
      // small threshold. Using a ref-guarded setState avoids re-renders on
      // every scroll tick.
      const shouldCollapse = container.scrollTop > 30
      if (shouldCollapse !== eventHeaderCollapsedRef.current) {
        eventHeaderCollapsedRef.current = shouldCollapse
        setEventHeaderCollapsed(shouldCollapse)
      }

      // Hysteresis: the pin's own height change moves the bottom distance.
      const compact = pinCompactRef.current ? dist > 40 : dist > 80
      if (compact !== pinCompactRef.current) {
        pinCompactRef.current = compact
        setPinCompact(compact)
      }

      if (container.scrollTop < 200 && !loadingOlderRef.current && hasMoreMessagesRef.current) {
        loadOlderMessages()
      }
    }

    container.addEventListener('scroll', handleScroll, { passive: true })
    return () => container.removeEventListener('scroll', handleScroll)
  }, [status]) // re-attach when status changes (e.g. container mounts on 'ready')

  useEffect(() => {
    if (!channelId || cityTimezone !== 'UTC') return

    let cancelled = false
    fetchChannels()
      .then(data => {
        if (cancelled) return
        const match = (data.channels ?? []).find(ch => ch.channelId === channelId)
        if (!match?.timezone || match.timezone === 'UTC') return
        setCityTimezone(match.timezone)
        if (city) {
          saveIdentity(activeNickname, channelId, city, match.timezone)
        }
      })
      .catch(() => {})

    return () => { cancelled = true }
  }, [channelId, cityTimezone, city, activeNickname])

  // switchCity=false: capture coords + record the geo city for "Back to my
  // location" WITHOUT relocating the user. Used post-entry on the stories landing
  // so we honor "request GPS after entry" but never yank someone out of the
  // featured city they chose to enter.
  async function startGeolocation({ switchCity = true } = {}) {
    setGeoState('pending')
    try {
      const position = await getPosition()
      setGeoState('resolving')
      const userLat = position.coords.latitude
      const userLng = position.coords.longitude
      // Capture the viewer's coords for NOW distance display (single read; no watcher).
      setUserLocation({ lat: userLat, lng: userLng })
      // Reverse-geocode to country (Nominatim) so backend can constrain
      // nearest-city to the same country. Non-fatal if it fails - backend
      // falls back to global nearest when no country is sent.
      const country = await reverseGeocodeCountry(userLat, userLng)
      const location = await resolveLocation(userLat, userLng, country)
      proposeCitySwitch(location)
      if (switchCity) {
        setCity(location.city)
        setCityCountry(location.country ?? null)
        setPreviewTimezone(location.timezone ?? 'UTC')
        setPreviewChannelId(location.channelId ?? null)
      }
      setGeoChannelId(location.channelId ?? null)
      setGeoCity(location.city ?? null)
      setGeoCountry(location.country ?? null)
      setGeoTimezone(location.timezone ?? null)
      // Persist so "Back to my location" survives page refreshes
      saveGeoCity({ channelId: location.channelId, city: location.city, country: location.country, timezone: location.timezone })
      if (location && !location.how) location.how = 'gps'
      setGeoState('resolved')
      return location
    } catch (err) {
      // Geolocation unavailable/denied → clear any coords so NOW falls back to
      // showing addresses instead of a stale distance.
      setUserLocation(null)
      // GeolocationPositionError.PERMISSION_DENIED = code 1
      // POSITION_UNAVAILABLE = 2, TIMEOUT = 3 - permission was granted but no fix
      // No city within 50 km (V5-01): the picker, never a city far away.
      if (err?.code === 'no_city') {
        setGeoState('error')
        openCityPicker()
      } else if (err && err.code === 1) {
        setGeoState('denied')
      } else {
        // covers: no geolocation API, GPS unavailable/timeout, network/server error
        setGeoState('error')
      }
      return null
    }
  }

  function getPosition() {
    return new Promise((resolve, reject) => {
      if (!navigator.geolocation) {
        reject(new Error('Geolocation not supported'))
        return
      }
      // Pass the raw GeolocationPositionError so callers can inspect .code
      navigator.geolocation.getCurrentPosition(resolve, (err) => reject(err))
    })
  }

  // Silently reuse an ALREADY-granted location permission - never prompts. Lets
  // event/hangout distance display keep working for users who granted GPS in a
  // past session, now that we no longer request location up-front. No-op unless
  // the Permissions API reports 'granted'.
  async function hydrateLocationIfGranted() {
    try {
      if (typeof navigator === 'undefined' || !navigator.geolocation || !navigator.permissions?.query) return
      const st = await navigator.permissions.query({ name: 'geolocation' })
      if (st.state !== 'granted') return
      navigator.geolocation.getCurrentPosition(
        (pos) => {
          setUserLocation({ lat: pos.coords.latitude, lng: pos.coords.longitude })
          // Where I am, for the Daily Challenge: GPS replaces an IP guess (never moves the browsed city).
          placeHere(pos.coords.latitude, pos.coords.longitude).catch(() => {})
        },
        () => {},
        { timeout: 8000, maximumAge: 600000 },
      )
    } catch { /* Permissions API unavailable → skip silently (never prompt) */ }
  }

  // Where I am (the Daily Challenge's "Answer for [city]"), apart from the browsed city:
  // /location/resolve makes it the account's current city; a guest keeps it as the geo city.
  async function placeHere(lat, lng) {
    const country = await reverseGeocodeCountry(lat, lng)
    const location = await resolveLocation(lat, lng, country)
    if (!location?.channelId) return null
    proposeCitySwitch(location)
    setGeoChannelId(location.channelId)
    setGeoCity(location.city ?? null)
    setGeoCountry(location.country ?? null)
    setGeoTimezone(location.timezone ?? null)
    saveGeoCity({ channelId: location.channelId, city: location.city, country: location.country, timezone: location.timezone })
    setHereVersion(v => v + 1)
    return location
  }

  // "Not in Berlin? Change" / an unknown city: ask for the location now. True when placed.
  async function locateHere() {
    try {
      const pos = await getPosition()
      setUserLocation({ lat: pos.coords.latitude, lng: pos.coords.longitude })
      return !!(await placeHere(pos.coords.latitude, pos.coords.longitude))
    } catch (err) {
      // No city within 50 km: pick where I am by hand.
      if (err?.code === 'no_city') openCityPicker('here')
      return false
    }
  }

  // Fetch landing page preview: events + topics for the pre-join activity block.
  // Fallback chain:
  //   1. /now → today's Hilads events + active topics + Ticketmaster publicEvents
  //   2. If no events at all → /events/upcoming (generates series occurrences for next 7 days)
  // Topics from /now are always used if available (24h TTL, user-created).
  // The upcoming fallback ensures recurring city events (daily/weekly series) always show.
  //
  // Critical path guard:
  //   - Skip entirely when status is already 'joining' or 'ready' - the post-join
  //     fetchNowFeed (inside handleJoin) will load events after bootstrap.
  //   - Store the AbortController in previewNowAbortRef so handleJoin can cancel this
  //     request the moment bootstrap starts, preventing /now from competing with
  //     POST /join + GET /messages?lean=1 for server resources.
  useEffect(() => {
    if (!previewChannelId) return
    // Don't fire if we're already joining or in the channel - post-join fetchNowFeed handles it.
    if (statusRef.current !== 'onboarding') return

    // Cancel any previous in-flight preview /now before starting a new one.
    previewNowAbortRef.current?.abort()
    const controller = new AbortController()
    previewNowAbortRef.current = controller

    fetchNowFeed(previewChannelId, null, { signal: controller.signal })
      .then(async data => {
        if (controller.signal.aborted) return
        const items        = data.items        ?? []
        const publicEvents = data.publicEvents ?? []

        const eventItems = items.filter(i => i.kind === 'event')
        const topicItems = items.filter(i => i.kind === 'topic')

        // Topics: use whatever /now returned
        setPreviewTopicCount(topicItems.length)
        setPreviewTopics(topicItems.slice(0, 3))

        // Events: Hilads today → Ticketmaster → upcoming series (next 7 days)
        let eventsToShow = eventItems.length > 0 ? eventItems : publicEvents

        if (eventsToShow.length === 0) {
          try {
            const up = await fetchUpcomingEvents(previewChannelId, 7)
            eventsToShow = (up.events ?? [])
              .slice(0, 3)
              .map(e => ({ ...e, kind: 'event', event_type: e.type ?? 'other' }))
          } catch {
            // ignore - leave eventsToShow empty
          }
        }

        setPreviewEventCount(eventsToShow.length)
        setPreviewEvents(eventsToShow.slice(0, 3))
      })
      .catch(() => {})

    // Parallel - challenges aren't part of /now (separate axis); fetch them
    // alongside so the landing card surfaces the new primary entity. Best-
    // effort; any failure just leaves previewChallenges empty.
    fetchCityChallenges(previewChannelId, 8).then(chs => {
      if (controller.signal.aborted) return
      // Landing preview shows only LOCAL challenges (origin = this city).
      // getByCity also mirrors in international challenges that merely TARGET
      // this city, surfacing foreign-themed titles (e.g. Paris challenges on
      // the HCMC page) - incoherent and publicly indexed. Filter them out;
      // fetch a few extra so we still have up to 3 after filtering.
      const list = (Array.isArray(chs) ? chs : []).filter(c => (c.mode ?? 'local') === 'local')
      setPreviewChallengeCount(list.length)
      setPreviewChallenges(list.slice(0, 3))
    }).catch(() => {})

    return () => { controller.abort(); previewNowAbortRef.current = null }
  }, [previewChannelId])

  function injectWelcomeCard(cid, cityName) {
    if (!cityName || hasBeenWelcomed(cid)) return
    markWelcomed(cid)
    setFeed(prev => [...prev, { type: 'welcome', id: `welcome-${cid}`, city: cityName }])
  }

  function scheduleActivity(isFirst = false) {
    // First ambient message: 30s after join. Recurring: every 60–120s.
    // Skipped entirely when the feed already has real user messages (not noisy then).
    const delay = isFirst ? 30000 : 60000 + Math.random() * 60000
    activityRef.current = setTimeout(() => {
      if (!activeRef.current) return
      const activity = randomActivity()
      setFeed((prev) => {
        // Suppress if there are 3+ real messages - city is active enough
        const realMsgs = prev.filter(m => m.type === 'message').length
        if (realMsgs >= 3) return prev
        return [...prev, { type: 'activity', id: `act-${Date.now()}`, subtype: activity.subtype, variant: activity.variant, text: activity.text }]
      })
      scheduleActivity()
    }, delay)
  }

  function schedulePrompts() {
    // Only inject in city chat (not event chat), only once per subtype per session.
    // Each prompt checks activity level before injecting - suppressed when city is busy.

    // explore: 15s, only if feed is still empty
    setTimeout(() => {
      if (!activeRef.current || activeEventIdRef.current) return
      if (promptsShownRef.current.has('explore')) return
      setFeed(prev => {
        if (prev.filter(m => m.type === 'message').length > 0) return prev
        promptsShownRef.current.add('explore')
        return [...prev, { type: 'prompt', subtype: 'explore', id: `prompt-explore-${Date.now()}`, text: 'See what\'s happening now', cta: 'See what\'s happening' }]
      })
    }, 15000)

    // photo: 30s, only if low activity
    setTimeout(() => {
      if (!activeRef.current || activeEventIdRef.current) return
      if (promptsShownRef.current.has('photo')) return
      setFeed(prev => {
        if (prev.filter(m => m.type === 'message').length >= 3) return prev
        promptsShownRef.current.add('photo')
        return [...prev, { type: 'prompt', subtype: 'photo', id: `prompt-photo-${Date.now()}`, text: 'Share what\'s happening', cta: 'Shoot' }]
      })
    }, 30000)

    // create-event: 60s, only if low activity
    setTimeout(() => {
      if (!activeRef.current || activeEventIdRef.current) return
      if (promptsShownRef.current.has('create-event')) return
      setFeed(prev => {
        if (prev.filter(m => m.type === 'message').length >= 3) return prev
        promptsShownRef.current.add('create-event')
        return [...prev, { type: 'prompt', subtype: 'create-event', id: `prompt-create-${Date.now()}`, text: 'Got a plan tonight?', cta: 'Create event' }]
      })
    }, 60000)

    setTimeout(() => {
      if (!activeRef.current || activeEventIdRef.current) return
      if (promptsShownRef.current.has('install') || installPrompt.feedPromptSeen) return
      injectFeedInstallMessage()
    }, 12000)
  }

  function handlePromptCta(item) {
    setFeed(prev => prev.filter(f => f.id !== item.id))
    if (item.subtype === 'explore') {
      setShowEventDrawer(true)
    } else if (item.subtype === 'photo') {
      fileInputRef.current?.click()
    } else if (item.subtype === 'create-event') {
      openCreateEvent()
    } else if (item.subtype === 'install') {
      installPrompt.promptInstall().catch(() => {})
    } else if (item.subtype === 'new-event') {
      const event = events.find(e => e.id === item.eventId) ?? cityEvents.find(e => e.id === item.eventId)
      if (event) handleSelectEvent(event)
    }
  }

  function scheduleEphemeral(id) {
    setTimeout(() => {
      setFadingIds((prev) => new Set([...prev, id]))
      setTimeout(() => {
        setFeed((prev) => prev.filter((f) => f.id !== id))
        setFadingIds((prev) => { const next = new Set(prev); next.delete(id); return next })
      }, 600)
    }, 5000)
  }

  // Reminder cards (new event / new hangout / explore-photo-create prompts /
  // ambient crowd) - transient nudges, not conversation. Fade them out after a
  // delay and pulse the NOW tab to point at where that content lives. Real
  // messages, "X joined", weather, install prompt and the welcome card stay.
  function isReminderCard(item) {
    return item.type === 'event'
      || item.type === 'topic'
      || item.type === 'challenge'
      || item.type === 'challenge_validated'
      // 'install' is a sticky prompt: the user might miss it on first reflow.
      || (item.type === 'prompt' && item.subtype !== 'install')
      || (item.type === 'activity' && item.subtype === 'crowd')
  }

  // Pulse the NOW tab once (coalesced while already pulsing). Under reduce-motion,
  // show a static dot for a few seconds instead of animating.
  function pulseNowTab() {
    if (reduceMotionRef.current) {
      setNowTabDot(true)
      if (nowDotTimerRef.current) clearTimeout(nowDotTimerRef.current)
      nowDotTimerRef.current = setTimeout(() => setNowTabDot(false), 3000)
      return
    }
    setNowTabPulsing(true)
  }

  // One timer per reminder id (tracked so we never double-schedule). Fade via the
  // exit CSS class, then drop from the feed + pulse NOW. Reduce-motion: remove
  // instantly, no fade class.
  function scheduleReminderDismiss(id) {
    const t1 = setTimeout(() => {
      if (reduceMotionRef.current) {
        setFeed((prev) => prev.filter((f) => f.id !== id))
        pulseNowTab()
        return
      }
      setFadingIds((prev) => new Set([...prev, id]))
      const t2 = setTimeout(() => {
        setFeed((prev) => prev.filter((f) => f.id !== id))
        setFadingIds((prev) => { const next = new Set(prev); next.delete(id); return next })
        pulseNowTab()
      }, 520)
      reminderTimersRef.current.push(t2)
    }, 6000)
    reminderTimersRef.current.push(t1)
  }

  // Schedule a dismiss for each newly-seen reminder card (once per id).
  useEffect(() => {
    for (const item of feed) {
      if (!item.id || reminderScheduledRef.current.has(item.id)) continue
      if (isReminderCard(item)) {
        reminderScheduledRef.current.add(item.id)
        scheduleReminderDismiss(item.id)
      }
    }
    // isReminderCard/scheduleReminderDismiss are stable within this component.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [feed])

  // Clear all pending reminder timers on unmount.
  useEffect(() => () => {
    reminderTimersRef.current.forEach(clearTimeout)
    if (nowDotTimerRef.current) clearTimeout(nowDotTimerRef.current)
  }, [])

  async function handleJoin(e, rejoinData = null, opts = null) {
    if (e) e.preventDefault()
    // Registered users always lead with their backend display_name.
    // This handles the authMe() → handleJoin() race on auto-rejoin.
    const name = accountRef.current?.display_name
      ?? rejoinData?.nickname
      ?? (nickname.trim() || generateNickname())
    setNickname(name)
    nicknameRef.current = name
    setStatus('joining')

    // Funnel: fire only for genuine anonymous (guest) joins - the landing funnel,
    // not registered auto-rejoins.
    if (!accountRef.current) {
      track('anonymous_join_started', { entry: featuredEntryRef.current ? 'stories' : 'other', has_challenge: !!pendingChallengeRef.current })
    }

    const _t0 = performance.now()

    try {
      const savedGuestId   = loadGuestId()
      const savedIdentity  = loadIdentity()

      // ── Guest session: start early, in parallel with location resolution ─────
      // For new users: createGuestSession and geo are both network calls with no
      // dependency on each other. Starting sessionPromise here saves ~200ms that
      // was previously sequential (geo resolved first, then createGuestSession).
      // Security audit C1: a browser with its key reuses its public id; one with only an older id exchanges it
      // once (if that fails, e.g. offline, it keeps the older id, sent the old way, and exchanges next time).
      const savedKey = loadGuestKey()
      const sessionPromise = savedGuestId && savedKey
        ? Promise.resolve({ guestId: savedGuestId, nickname: name })
        : createGuestSession(name, savedGuestId).then((s) => {
            if (s?.guestKey) saveGuestKey(s.guestKey)
            return s
          }).catch((e) => {
            if (savedGuestId) return { guestId: savedGuestId, nickname: name }
            throw e
          })
      // The session POST runs eagerly (parallel with geo) but is only awaited
      // far below - after `await locPromiseRef.current`, which takes 700ms-3.4s.
      // If the POST rejects during that window (e.g. a network blip →
      // "TypeError: Failed to fetch"), no handler is attached yet, so the browser
      // fires `unhandledrejection` and Sentry reports phantom noise. Attaching a
      // passive catch marks it handled; the real `await sessionPromise` below
      // still observes the rejection and routes it to the catch at the bottom.
      sessionPromise.catch(() => {})

      // ── Location: fast path for returning users ───────────────────────────────
      // Problem: `await locPromiseRef.current` (GPS fix + resolve API) blocks for
      // 700ms–3400ms before bootstrap even starts - but returning users have
      // channelId already in localStorage and don't need geo at all.
      //
      // Fast path: if savedIdentity.channelId exists, use it immediately.
      //   → bootstrap fires in <5ms (just localStorage reads, no network).
      //
      // Slow path: first-time users with no saved channelId must wait for geo
      //   to discover which city they're in.
      //
      // Geo continues running in background regardless - it updates geoCity /
      // geoChannelId / cityCountry for UI display, but is no longer on the
      // bootstrap critical path.
      let location
      // A /city|/event|/topic|/past URL is authoritative: the cold-load resolver
      // pointed locPromiseRef at the linked city, so it must win over the saved
      // "last city". Without this, a returning user opening /city/abidjan gets
      // dropped back into their saved channel (header says Abidjan but feed/events
      // stay HCMC) - and SSR (URL-based) disagrees with the hydrated app.
      const urlLink = parseDeepLink()
      const deepLinkCity = !rejoinData && urlLink &&
        (urlLink.type === 'city' || urlLink.type === 'event' || urlLink.type === 'topic' || urlLink.type === 'challenge' || urlLink.type === 'past')
      // opts.featured (stories primary CTA) makes the FEATURED city (already in
      // locPromiseRef) win over any stale saved city - the ad says "Enter Saigon",
      // so we join Saigon even for a returning guest with an old saved city.
      const useLocPromise = deepLinkCity || (!rejoinData && opts?.featured)
      if (rejoinData) {
        console.debug('[hilads:join] path=rejoin ms=0')
        location = await hydrateSavedLocation(rejoinData)
      } else if (useLocPromise) {
        console.debug('[hilads:join] path=' + (urlLink?.type ?? 'featured') + ' ms=' + Math.round(performance.now() - _t0))
        location = await locPromiseRef.current
        // Resolution failed (bad slug / offline) → fall back to saved city rather
        // than dumping a returning user into onboarding.
        if (!location && savedIdentity?.channelId) {
          location = {
            channelId: savedIdentity.channelId,
            city:      savedIdentity.city     ?? null,
            timezone:  savedIdentity.timezone ?? 'UTC',
            country:   null,
            saved:     true,
          }
        }
      } else if (savedIdentity?.channelId) {
        // Instant - no network call, no GPS wait
        location = {
          channelId: savedIdentity.channelId,
          city:      savedIdentity.city     ?? null,
          timezone:  savedIdentity.timezone ?? 'UTC',
          country:   null,
          saved:     true,   // re-saved below without changing how it was first set (ip / picked / before the fix)
        }
        console.debug('[hilads:join] path=saved-identity channelId=' + savedIdentity.channelId + ' ms=' + Math.round(performance.now() - _t0))
      } else {
        // First-time user: wait for GPS + city resolve
        console.debug('[hilads:join] path=geo-wait ms=' + Math.round(performance.now() - _t0))
        location = await locPromiseRef.current
        console.debug('[hilads:join] geo-resolved ms=' + Math.round(performance.now() - _t0))
      }

      if (!location && !rejoinData) {
        // No city (the IP lookup found none, or geo was denied): back to the landing, and when the
        // IP lookup is why, open the city picker at once (like the app). Never a default city.
        setStatus('onboarding')
        if (geoPickerRef.current) openLandingCityPicker()
        return
      }
      if (rejoinData?.city) setCity(rejoinData.city)
      // The header names the channel being joined, flag included (a saved city has no
      // country: the channels list has it) - never an entry lookup that lands later.
      joinedCityRef.current = true
      if (location?.city) setCity(location.city)
      setCityCountry(location?.country ?? null)
      if (location?.channelId && !location.country) {
        fetchChannels().then(list => {
          const ch = (list?.channels ?? []).find(c => String(c.channelId) === String(location.channelId))
          if (ch?.country && String(activeChannelRef.current) === String(location.channelId)) setCityCountry(ch.country)
        }).catch(() => {})
      }

      const session = await sessionPromise
      console.debug('[hilads:join] session-ready → bootstrap ms=' + Math.round(performance.now() - _t0))
      setAnalyticsContext({
        city:     location.city ?? null,
        country:  location.country ?? null,
        is_guest: !accountRef.current,
        guest_id: session.guestId,
        user_id:  accountRef.current?.id ?? null,
      })
      if (session.guestId !== savedGuestId) {
        saveGuestId(session.guestId)
        // identifyUser / guest_created deferred to after bootstrap - see below
      }
      guestIdRef.current = session.guestId
      SELF_IDENTITY.guestId = session.guestId
      setGuest(session)
      setChannelId(location.channelId)
      // Today's data now, not after the join (~2 s sooner on Slow 4G): the same request
      // Today will make (here as in dailyCtx), handed over by the API client.
      prefetchDailyToday(location.channelId, i18n.language,
        accountRef.current ? null : geoChannelId ? { cityId: geoChannelId, gps: true } : ipChannelId ? { cityId: ipChannelId, gps: false } : null)
        .then(preloadTodayHero).catch(() => {})
      setCityTimezone(location.timezone ?? 'UTC')
      activeChannelRef.current = location.channelId

      setHotEventsStatus('loading')

      // Reset pagination state for this channel
      hasMoreMessagesRef.current = false
      setHasMoreMessages(false)
      oldestMessageIdRef.current = null

      // Abort any in-flight landing-page preview /now so it doesn't compete with
      // the critical bootstrap requests on the server side.
      previewNowAbortRef.current?.abort()
      previewNowAbortRef.current = null

      // Parallel fetch: join (presence CTE + join event) and messages (read-only, lean)
      // run concurrently - critical path = max(join, messages) instead of their sum.
      const [joinData, messagesData] = await Promise.all([
        // How this city was chosen (Admin › Arrivals): ip / link / gps / picked, saved for a returning visit.
        joinChannel(location.channelId, sessionIdRef.current, session.guestId, name, null, rejoinData || location.saved ? 'saved' : (location.how ?? 'picked')),
        fetchLeanMessages(location.channelId, { limit: 50 }),
      ])
      const boot = {
        joinMessage: joinData.message ?? null,
        messages:    messagesData.messages ?? [],
        hasMore:     messagesData.hasMore  ?? false,
        onlineCount: null, // WS presenceSnapshot will set this immediately after socket join
      }

      // boot.joinMessage is null for re-joins within presence TTL - handle gracefully
      const joinKey = boot.joinMessage ? messageKey(boot.joinMessage) : null
      knownIdsRef.current = new Set(boot.messages.map(messageKey).filter(Boolean))

      const total = boot.messages.length
      const initialItems = dedupeWeather(boot.messages.map((m, idx) => {
        const staggerIndex = Math.max(0, idx - (total - 8))
        const delay = staggerIndex > 0 ? `${staggerIndex * 45}ms` : undefined
        return toFeedItem(m, delay)
      }))

      isNearBottomRef.current = true   // enter the city at the newest message
      setFeed(initialItems)
      // Force the viewport to the bottom after paint. A single rAF can fire
      // before late layout (banners, lazy avatar thumbs) settles and leaves the
      // user mid-conversation, so re-pin once more shortly after.
      requestAnimationFrame(() => { const c = messagesContainerRef.current; if (c) c.scrollTop = c.scrollHeight })
      setTimeout(() => { if (isNearBottomRef.current) { const c = messagesContainerRef.current; if (c) c.scrollTop = c.scrollHeight } }, 250)

      // Set pagination cursor: oldest message that HAS an id (system messages
      // - arrivals/weather - come back id-less, so boot.messages[0] is often id-less).
      const more = boot.hasMore ?? false
      hasMoreMessagesRef.current = more
      setHasMoreMessages(more)
      if (more) oldestMessageIdRef.current = boot.messages.find(m => m.id)?.id ?? null
      setOnlineUsers([{ id: 'me', sessionId: sessionIdRef.current, nickname: name, isMe: true }])
      setOnlineCount(boot.onlineCount ?? null)
      setStatus('ready')

      // ── Stories ad-landing post-entry hooks ──────────────────────────────────
      if (!accountRef.current) {
        track('anonymous_join_completed', { channel_id: location.channelId, has_challenge: !!pendingChallengeRef.current })
      }

      // A city always opens on its own chat (2026-12-02): the old rule that sent every city except Saigon to World is gone.
      // A Screen-2 challenge tap / /c/:id CTA queued a challenge to open once the
      // city is joined. Fetch the full object and open its chat.
      if (pendingChallengeRef.current) {
        const chId = pendingChallengeRef.current
        pendingChallengeRef.current = null
        setTimeout(() => {
          fetchChallengeById(chId).then(d => { if (d?.challenge) setActiveChallenge(d.challenge) }).catch(() => {})
        }, 600)
      }
      // No GPS on entry. The city is already known (IP-detected or user-picked),
      // so joining never prompts for location. Precise GPS is requested later,
      // only at the moment a feature that needs it is used. If the user ALREADY
      // granted location in a past session, silently reuse it (no prompt) so
      // event/hangout distances still render.
      featuredEntryRef.current = false
      hydrateLocationIfGranted()

      // If the user entered via the bare root (hilads.live, /fr, /vi) and then
      // joined a city - onboarding pick or returning-user auto-rejoin - reflect
      // the city in the URL (localized via setUrl; hlHome keeps a reload on Today). Without this the URL stays
      // on the root shell, so a fresh load / view-source returns the static
      // English index.html instead of the city's localized SSR meta. Deep-link
      // entries (/city, /event, …) already carry the right URL; setUrl no-ops
      // when the localized target matches the current path.
      if (/^\/(fr|vi|es)?$/.test(window.location.pathname) && location.city) {
        setUrl(`/city/${cityToSlug(location.city)}`, { hlHome: true })
      }

      // ── Deferred badge enrichment ────────────────────────────────────────────
      // Bootstrap (lean=1) skips the badge DB query - messages arrive with ghost
      // badges by default. Enrich registered-user messages immediately after the
      // screen is usable so badges appear within ~200 ms of first render.
      // Regular chat messages come back with type UNDEFINED (only system rows
      // carry type='system'), so filter by "has a userId and isn't a system row"
      // - NOT m.type === 'text', which matched nothing and left every city
      // message un-enriched (letter avatars + default mode).
      const joinBadgeIds = [...new Set(
        boot.messages
          .filter(m => m.userId)
          .map(m => m.userId)
      )]
      const joinBadgeChannel = location.channelId
      if (joinBadgeIds.length > 0) {
        fetchMessageBadges(joinBadgeChannel, joinBadgeIds).then(badges => {
          if (activeChannelRef.current !== joinBadgeChannel) return
          if (!badges || Object.keys(badges).length === 0) return
          setFeed(prev => prev.map(item => {
            if (!item.userId || !badges[item.userId]) return item
            const b = badges[item.userId]
            // Arrival ("join") rows also show the arriver's avatar in the arrivals sheet.
            // Server-side attachJoinAvatars already fills these in - never clobber a
            // value it resolved, this is only a fallback.
            if (item.type === 'activity' && item.subtype === 'join') return { ...item, thumbAvatarUrl: b.thumbAvatarUrl ?? item.thumbAvatarUrl ?? null }
            if (item.type !== 'message') return item
            return { ...item, primaryBadge: b.primaryBadge, contextBadge: b.contextBadge, vibe: b.vibe ?? null, mode: b.mode ?? null, thumbAvatarUrl: b.thumbAvatarUrl ?? null, country: b.country ?? null, localPass: !!b.localPass }
          }))
        })
      }

      // ── Analytics after critical path ────────────────────────────────────────
      // Deferred so PostHog HTTP requests don't compete with /now fetch or the
      // first paint of the city channel. Context (_ctx) is captured at call-time
      // inside trackDeferred so city/country/user are still correct.
      if (!savedGuestId) {
        // The campaign that brought them, set once on the person (utm_* of the entry, else the first one kept).
        const utm = campaignTags()
        identifyUser(session.guestId, { account_type: 'guest' }, Object.keys(utm).length ? utm : undefined)
        trackDeferred('guest_created', utm)
      }
      trackDeferred('joined_city', { city: location.city ?? rejoinData?.city ?? null, channel_id: location.channelId })

      saveIdentity(name, location.channelId, location.city ?? rejoinData?.city ?? null, location.timezone ?? null,
                   rejoinData || location.saved ? undefined : (location.how ?? 'picked'))
      if (joinKey) scheduleEphemeral(joinKey)
      injectWelcomeCard(location.channelId, location.city ?? rejoinData?.city ?? null)
      // /challenges: the past challenges (Today's archive); /challenge/{date}-{slug}: that day's sheet.
      if (openScreenOnJoinRef.current === 'challenges')    { goToTodayTab(); openDaily('archive'); openScreenOnJoinRef.current = null }
      if (String(openScreenOnJoinRef.current).startsWith('daily:')) {
        goToTodayTab()
        openDaily('challenge', { date: openScreenOnJoinRef.current.slice(6), source: 'link' })
        openScreenOnJoinRef.current = null
      }
      if (openScreenOnJoinRef.current === 'map')           { setShowMap(true); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current === 'conversations') { setHiOpen({ view: 'chats' }); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current?.hi) { setHiOpen(openScreenOnJoinRef.current.hi); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current === 'notifications') { setShowNotifications(true); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current === 'passport')      { goToMeTab(); openScreenOnJoinRef.current = null }
      if (String(openScreenOnJoinRef.current).startsWith('trip:')) { goToTripTab(openScreenOnJoinRef.current.slice(5)); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current === 'settings')      { goToMeTab(); setShowSettings(true); openScreenOnJoinRef.current = null }
      if (openScreenOnJoinRef.current === 'leaderboard')   { openRanks(ranksFromLeaderboard(leaderboardLinkRef.current.scope, leaderboardLinkRef.current.period));  openScreenOnJoinRef.current = null }

      activeRef.current = true
      // Hi is a pure chat since 2026-11-23: no local prompts or ambient lines.
      promptsShownRef.current = new Set()

      // ── Socket: real-time presence ───────────────────────────────────────────
      const socket = socketRef.current ?? createSocket()
      socketRef.current = socket
      bindCommentsSocket(socket)   // live comments on the Daily photos on screen

      // If the user is already authed by the time the socket spins up, kick
      // off the per-user channel subscription. This covers the cold-start
      // ordering where account state lands before handleJoin runs (the
      // account-change effect would have skipped the call because socketRef
      // was still null then).
      if (accountRef.current?.id) {
        socket.joinUser(accountRef.current.id)
      }

      // The API returns channelId as a string but the WS server uses integer Map keys,
      // so the server always sends cityId as a number. Use String() coercion on both
      // sides so "1" === 1 compares equal instead of being silently filtered out.
      const matchesChannel = (cityId) => String(activeChannelRef.current) === String(cityId)

      socket.on('presenceSnapshot', ({ cityId, users, count }) => {
        if (!matchesChannel(cityId)) return
        setOnlineUsers(buildOnlineUsers(users, sessionIdRef.current))
        setOnlineCount(count)
      })

      socket.on('userJoined', ({ cityId, user }) => {
        if (!matchesChannel(cityId)) return
        setOnlineUsers((prev) => {
          if (prev.some((u) => u.sessionId === user.sessionId)) return prev
          return [...prev, { id: user.sessionId, sessionId: user.sessionId, nickname: user.nickname, userId: user.userId ?? null, isRegistered: !!user.userId, isMe: false }]
        })
      })

      socket.on('userLeft', ({ cityId, user }) => {
        if (!matchesChannel(cityId)) return
        setOnlineUsers((prev) => prev.filter((u) => u.sessionId !== user.sessionId))
      })

      socket.on('onlineCountUpdated', ({ cityId, count }) => {
        if (!matchesChannel(cityId)) return
        setOnlineCount(count)
      })

      socket.on('typingUsers', ({ cityId, users }) => {
        if (!matchesChannel(cityId)) return
        setTypingUsers(users)
      })

      socket.on('event_presence_update', ({ eventId, count }) => {
        setEventPresence(prev => ({ ...prev, [eventId]: count }))
      })

      socket.on('event_participants_update', ({ eventId, count }) => {
        setEventParticipants(prev => ({ ...prev, [eventId]: count }))
      })

      // Socket: push new messages instantly instead of waiting for the 3s poll.
      // The poll remains as a fallback for when WS is disconnected.
      socket.on('newMessage', ({ channelId, message }) => {
        bumpHi()   // the header Hi icon (its dot, a mention)
        const scope  = channelScopeRef.current
        const myGId  = guestIdRef.current
        const myUId  = accountRef.current?.id
        const isMine = (myGId && message.guestId === myGId) || (myUId && message.userId === myUId)
        // Broadcast DTOs omit `type` for plain text (set only for non-text:
        // system/event/image/join). Treat an absent type as text — otherwise the
        // cross-scope World/City unread badges never bump for normal messages.
        const isChat = message.type == null || message.type === 'text' || message.type === 'image'

        // World message arriving while NOT viewing World → bump the World unread badge.
        if (String(channelId) === 'world' && scope !== 'world') {
          // A city answer shared in World (2026-12-20) is not World news: no World badge for it.
          if (!isMine && isChat && !message.hiAnswer && !message.threadOf && !message.worldThread) setWorldUnread(u => Math.min(u + 1, 999))
          return
        }
        // City message for MY city arriving while viewing World → bump the city badge.
        if (scope === 'world' && String(channelId) === String(activeChannelRef.current)
            && channelId !== activeEventIdRef.current) {
          if (!isMine && isChat) setCityUnread(u => Math.min(u + 1, 999))
          return
        }

        // City channelId is a number from WS but string from API - use String() coercion.
        // In World scope the active feed channel is 'world'; otherwise the city channel.
        const isCityMsg  = String(channelId) === String(scope === 'world' ? 'world' : activeChannelRef.current)
        const isEventMsg = channelId === activeEventIdRef.current

        if (!isCityMsg && !isEventMsg) return
        // In event mode: buffer city messages rather than discarding them.
        // handleBackToCity will replay the buffer so no delta GET /messages is needed.
        if (activeEventIdRef.current && !isEventMsg) {
          cityMsgBufferRef.current.push(message)
          return
        }

        const key = isEventMsg ? message.id : messageKey(message)
        // An approved Daily proof edit, or a proof group card growing (V2-08), re-sends
        // the SAME card id: replace it in place.
        if (key && knownIdsRef.current.has(key) && message.type === 'system'
            && (message.event === 'daily_proof' || message.event === 'daily_proof_group')) {
          const updated = toFeedItem(message, 0)
          if (updated) setFeed(prev => prev.map(it => (it.id === message.id ? updated : it)))
          return
        }
        if (!key || knownIdsRef.current.has(key)) return
        knownIdsRef.current.add(key)

        // Own-message echo detection: if WS delivers our own message while an optimistic
        // placeholder (localId) is still in the feed, replace it atomically instead of
        // appending. This eliminates the brief duplicate that appears when WS beats the
        // POST /messages API response.
        const myGuestId = guestIdRef.current
        const myUserId  = accountRef.current?.id
        const isOwnMsg  = (myGuestId && message.guestId === myGuestId) ||
                          (myUserId  && message.userId  === myUserId)

        if (isEventMsg) {
          setFeed(prev => {
            if (isOwnMsg) {
              const pendingIdx = prev.findIndex(f => f.localId != null)
              if (pendingIdx !== -1) {
                const updated = [...prev]
                updated[pendingIdx] = { type: 'message', ...message }
                return updated.length > FEED_MAX ? updated.slice(updated.length - FEED_MAX) : updated
              }
            }
            const next = [...prev, { type: 'message', ...message }]
            return next.length > FEED_MAX ? next.slice(next.length - FEED_MAX) : next
          })
        } else {
          const item = toFeedItem(message, undefined, lastJoinAtRef)
          if (!item) return // throttled join or unhandled system message
          if (item.subtype === 'join') scheduleEphemeral(item.id)
          // Guest got @mentioned by someone else while online → real-time in-app
          // signal only (highlight + discreet signup nudge). Guests have no push
          // channel, so nothing is sent server-side - this is purely local.
          if (item.type === 'message' && !isOwnMsg && !accountRef.current && myGuestId
              && Array.isArray(message.mentions)
              && message.mentions.some(m => m && m.guestId === myGuestId)) {
            if (message.id) {
              setHighlightedMsgId(message.id)
              setTimeout(() => setHighlightedMsgId(null), 2500)
            }
            setMentionNudge(true)
            setTimeout(() => setMentionNudge(false), 7000)
          }
          setFeed(prev => {
            if (isOwnMsg && item.type === 'message') {
              const pendingIdx = prev.findIndex(f => f.localId != null)
              if (pendingIdx !== -1) {
                const updated = [...prev]
                updated[pendingIdx] = item
                return updated.length > FEED_MAX ? updated.slice(updated.length - FEED_MAX) : updated
              }
            }
            const next = [...prev, item]
            return next.length > FEED_MAX ? next.slice(next.length - FEED_MAX) : next
          })
        }
      })

      // Socket: handle new_event - append card directly from WS payload (no HTTP fetch).
      socket.on('new_event', ({ channelId, hiladsEvent }) => {
        if (String(channelId) !== String(activeChannelRef.current)) return
        if (!hiladsEvent?.id) return
        const ev = {
          kind:             'event',
          id:               hiladsEvent.id,
          title:            hiladsEvent.title ?? '',
          description:      hiladsEvent.location ?? hiladsEvent.venue ?? null,
          created_at:       hiladsEvent.created_at ?? Math.floor(Date.now() / 1000),
          last_activity_at: null,
          active_now:       true,
          event_type:       hiladsEvent.event_type ?? hiladsEvent.type ?? 'other',
          source_type:      hiladsEvent.source_type ?? hiladsEvent.source ?? 'hilads',
          starts_at:        hiladsEvent.starts_at,
          expires_at:       hiladsEvent.expires_at,
          location:         hiladsEvent.location ?? null,
          participant_count: hiladsEvent.participant_count ?? 1,
          is_participating: false,
          recurrence_label: hiladsEvent.recurrence_label ?? null,
          recurrence_type:  hiladsEvent.recurrence_type ?? null,
          recurrence_weekdays: hiladsEvent.recurrence_weekdays ?? [],
          recurrence_interval: hiladsEvent.recurrence_interval ?? null,
        }
        setEvents(prev => prev.some(e => e.id === ev.id) ? prev : [...prev, ev])
        setEventParticipants(prev => ({ ...prev, [ev.id]: ev.participant_count }))
      })

      // Socket: handle new_challenge - append to cityChallenges so (a) the
      // NOW screen strip updates live without a refetch, and (b) the
      // useEffect watching cityChallenges below injects a feed pill into
      // the city chat (mirrors how new_event populates the feed).
      socket.on('new_challenge', ({ channelId, challenge }) => {
        if (String(channelId) !== String(activeChannelRef.current)) return
        if (!challenge?.id) return
        setCityChallenges(prev => prev.some(c => c.id === challenge.id) ? prev : [...prev, challenge])
      })

      // Socket: handle challenge_validated - inject a separate celebration
      // pill ("🏆 Challenge done!") into the city feed. Independent from the
      // original creation pill - both are timeline-worthy events. Dedup by
      // id since the same validation arrives once per session.
      socket.on('challenge_validated', ({ channelId, challenge }) => {
        // A group challenge just resolved → refetch the viewer's pending result
        // reveals (winner/loser/present/absent/host). Done before the active-
        // channel guard so it fires for any city-room member who got the event.
        setChallengeResultRefetchKey(k => k + 1)
        if (String(channelId) !== String(activeChannelRef.current)) return
        if (!challenge?.id) return
        const id = `challenge-validated-${challenge.id}`
        setFeed(prev => {
          if (prev.some(f => f.id === id)) return prev
          return [...prev, {
            type:        'challenge_validated',
            id,
            challengeId: challenge.id,
            title:       challenge.title,
            nickname:    challenge.nickname,
          }]
        })
        // Also flip the in-memory challenge status so other surfaces (NOW
        // strip, detail page) reflect the new state if the user navigates.
        setCityChallenges(prev => prev.map(c => c.id === challenge.id ? challenge : c))
      })

      // Socket: handle newTopic - append pill directly from WS payload.
      socket.on('newTopic', ({ channelId, topic }) => {
        if (String(channelId) !== String(activeChannelRef.current)) return
        if (!topic?.id) return
        const t = {
          kind:             'topic',
          id:               topic.id,
          title:            topic.title ?? '',
          description:      topic.description ?? null,
          created_at:       topic.created_at ?? Math.floor(Date.now() / 1000),
          last_activity_at: null,
          active_now:       true,
          category:         topic.category ?? 'general',
          message_count:    0,
        }
        setTopics(prev => prev.some(p => String(p.id) === String(t.id)) ? prev : [...prev, t])
      })

      // A bell row written live (Daily votes and Local Twist completions, prompt 12):
      // bump the badge, and the open notifications list prepends it.
      socket.on('newNotification', (notif) => {
        if (!notif?.id || notif.type === 'dm_message') return
        setNotifUnreadCount(c => c + 1)
        setLiveNotif(notif)
        bumpNotifCounts()   // V6: the counts per category (bell, cards, tab badges)
      })

      // Reaction updates - PHP sends "city_N" for city channels, plain eventId for events.
      socket.on('reactionUpdate', ({ channelId: ch, messageId, reactions }) => {
        const isCityMatch  = String(ch) === `city_${activeChannelRef.current}` || (String(ch) === 'world' && channelScopeRef.current === 'world')
        const isEventMatch = ch === activeEventIdRef.current
        if (!isCityMatch && !isEventMatch) return
        setFeed(prev => prev.map(m => m.id === messageId ? { ...m, reactions } : m))
      })

      // DM reaction updates - update by messageId match (IDs are globally unique).
      socket.on('dmReactionUpdate', ({ messageId, reactions }) => {
        setFeed(prev => prev.map(m => m.id === messageId ? { ...m, reactions } : m))
      })

      // Edit / delete broadcasts - channel feed (city + event).
      socket.on('messageEdited', ({ channelId: ch, messageId, content, editedAt }) => {
        const isCityMatch  = String(ch) === String(activeChannelRef.current) || String(ch) === `city_${activeChannelRef.current}` || (String(ch) === 'world' && channelScopeRef.current === 'world')
        const isEventMatch = ch === activeEventIdRef.current
        if (!isCityMatch && !isEventMatch) return
        setFeed(prev => prev.map(m => m.id === messageId ? { ...m, content, editedAt: editedAt ?? Math.floor(Date.now() / 1000) } : m))
      })
      socket.on('messageDeleted', ({ channelId: ch, messageId, deletedAt }) => {
        const isCityMatch  = String(ch) === String(activeChannelRef.current) || String(ch) === `city_${activeChannelRef.current}` || (String(ch) === 'world' && channelScopeRef.current === 'world')
        const isEventMatch = ch === activeEventIdRef.current
        if (!isCityMatch && !isEventMatch) return
        // A removed Daily card disappears (no "deleted" tombstone).
        setFeed(prev => prev
          .filter(m => !(m.id === messageId && m.type === 'daily'))
          .map(m => m.id === messageId ? { ...m, content: '', imageUrl: undefined, deletedAt: deletedAt ?? Math.floor(Date.now() / 1000) } : m))
      })
      // DM edit / delete - feed holds both surfaces while a DM is open; match by id.
      socket.on('dmMessageEdited', ({ messageId, content, editedAt }) => {
        setFeed(prev => prev.map(m => m.id === messageId ? { ...m, content, edited_at: editedAt ?? new Date().toISOString() } : m))
      })
      socket.on('dmMessageDeleted', ({ messageId, deletedAt }) => {
        setFeed(prev => prev.map(m => m.id === messageId ? { ...m, content: '', image_url: undefined, deleted_at: deletedAt ?? new Date().toISOString() } : m))
      })

      // Real-time reaction animations - purely visual, no stored state changed.
      socket.on('reaction', ({ type, messageId }) => {
        triggerReactionBurstRef.current?.(type, messageId)
      })

      // Group join - the +2 join spark landed. The server broadcasts
      // challenge_accepted to the joiner + the creator, so the "+points"
      // popin shows without a reload.
      socket.on('challenge_accepted', () => {
        setCelebrationRefetchKey(k => k + 1)
      })

      // Challenge just created by US - the +10 challenge_created reward landed.
      // The backend pings our room so the "+10 points!" celebration pops right
      // after creating (self-gates if the daily cap was hit).
      socket.on('challenge_created_self', () => {
        setCelebrationRefetchKey(k => k + 1)
      })

      socket.joinRoom(location.channelId, sessionIdRef.current, name, accountRef.current?.id ?? null, accountRef.current?.mode ?? 'exploring', session.guestId)

      // Subscribe to the global World room (additive - keeps the city room) so its
      // unread badge updates in realtime even while the user reads their city.
      socket.joinWorld(sessionIdRef.current)
      worldJoinedRef.current = true
      // Seed the symmetric unread badges from the server (persisted read positions).
      fetchUnread([location.channelId, 'world'], session.guestId).then(u => {
        setCityUnread(Math.min(u[String(location.channelId)] ?? 0, 999))
        setWorldUnread(Math.min(u.world ?? 0, 999))
      }).catch(() => {})
      // (Read positions move only while the chat itself is on screen: see the Hi effect by screenName.)

      // ── Periodic heartbeat: keeps session alive regardless of tab visibility ──
      clearInterval(heartbeatRef.current)
      heartbeatRef.current = setInterval(() => {
        if (activeRef.current && activeChannelRef.current) {
          socketRef.current?.heartbeat(activeChannelRef.current, sessionIdRef.current)
        }
      }, 30_000)

      // ── Tab-focus refresh: one-time catch-up when returning to a hidden tab ───
      // New messages arrive via WebSocket; this only runs when the tab was hidden.
      const doRefresh = async () => {
        if (!activeRef.current) return
        const latest = await fetchMessages(location.channelId, { limit: 50 })
        if (activeChannelRef.current !== location.channelId) return // discard if switched away
        const newMsgs = latest.messages.filter((m) => !knownIdsRef.current.has(messageKey(m)))
        if (newMsgs.length > 0) {
          newMsgs.forEach((m) => knownIdsRef.current.add(messageKey(m)))
          const newItems = newMsgs.map((m) => toFeedItem(m, undefined, lastJoinAtRef)).filter(Boolean)
          setFeed((prev) => [...prev, ...newItems])
          newItems.forEach((item) => { if (item.subtype === 'join') scheduleEphemeral(item.id) })
        }
      }
      pollFnRef.current = doRefresh

      // ── Events + Topics: fetch in background after messages are shown ────────
      // Bootstrap no longer includes events - /now fires separately so it never
      // blocks the initial chat render. hotEventsStatus was set to 'loading' above.
      const joinChannelId = location.channelId
      fetchCityChallenges(joinChannelId).then(chs => { if (activeChannelRef.current === joinChannelId) setCityChallenges(chs) }).catch(() => {})
      fetchNowFeed(joinChannelId, sessionIdRef.current).then(data => {
        if (activeChannelRef.current !== joinChannelId) return
        const nowItems = data.items ?? []
        const evs  = nowItems.filter(i => i.kind === 'event')
        const tops = nowItems.filter(i => i.kind === 'topic')
        setEvents(evs)
        setTopics(tops)
        const counts = {}
        const participated = new Set()
        evs.forEach(ev => {
          counts[ev.id] = ev.participant_count ?? 0
          if (ev.is_participating) participated.add(ev.id)
        })
        setEventParticipants(counts)
        setParticipatedEvents(participated)
        setCityEvents(data.publicEvents ?? [])
        setHotEventsStatus('ready')
      }).catch(() => setHotEventsStatus('ready'))
    } catch (err) {
      if (rejoinData) {
        // stored channel may no longer exist - fall back to home
        clearIdentity()
        setStatus('onboarding')
      } else {
        setError(err.message)
        setStatus('error')
      }
    }
  }

  function stopTyping() {
    clearTimeout(typingTimeoutRef.current)
    if (isTypingRef.current) {
      isTypingRef.current = false
      socketRef.current?.typingStop(activeChannelRef.current, sessionIdRef.current)
    }
  }

  function handleInputChange(e) {
    mentions.onValueChange(e.target.value)
    if (!socketRef.current || !activeChannelRef.current) return
    if (!isTypingRef.current) {
      isTypingRef.current = true
      socketRef.current.typingStart(activeChannelRef.current, sessionIdRef.current, nicknameRef.current)
    }
    clearTimeout(typingTimeoutRef.current)
    typingTimeoutRef.current = setTimeout(stopTyping, 1500)
  }

  async function handleImageSelect(e) {
    const file = e.target.files?.[0]
    // Reset so selecting the same file again triggers onChange
    e.target.value = ''
    if (!file) return

    // Client-side pre-flight - real validation happens on the server too
    const allowed = ['image/jpeg', 'image/png', 'image/webp']
    if (!allowed.includes(file.type)) {
      alert(t('imageType'))
      return
    }
    if (file.size > 10 * 1024 * 1024) {
      alert(t('imageTooLarge'))
      return
    }

    stopTyping()
    setUploading(true)
    const localId = `local-img-${Date.now()}`
    try {
      const { url } = await uploadImage(file)
      const msg = activeEventIdRef.current
        ? await sendEventImageMessage(activeEventIdRef.current, guest.guestId, activeNickname, url)
        : await sendImageMessage(channelId, sessionIdRef.current, guest.guestId, activeNickname, url)
      // Reconcile: WS may have already inserted the server message while we were uploading.
      // If so, just add the server ID to knownIds (dedup future echoes) - no feed append needed.
      // If not, append now. localId placeholder was never inserted for images (upload takes time),
      // so there is nothing to replace - just guard against the WS-wins race.
      knownIdsRef.current.add(msg.id)
      setFeed((prev) => {
        if (prev.some(f => f.id === msg.id)) return prev   // WS already inserted it
        return [...prev, { ...msg }]
      })
    } catch (err) {
      console.error('[send-image] failed:', err)
      setSendError("Couldn't send image. Please try again.")
      setTimeout(() => setSendError(null), 4000)
    } finally {
      setUploading(false)
    }
  }

  function insertEmoji(emoji) {
    const el = chatInputRef.current
    if (!el) { setInput(prev => prev + emoji); setShowEmoji(false); return }
    const start = el.selectionStart ?? input.length
    const end   = el.selectionEnd   ?? input.length
    setInput(prev => prev.slice(0, start) + emoji + prev.slice(end))
    setShowEmoji(false)
    requestAnimationFrame(() => {
      el.focus()
      el.setSelectionRange(start + emoji.length, start + emoji.length)
    })
  }

  async function doSendText(content) {
    if (!content || sending) return
    stopTyping()

    const currentReply = replyingTo
    setReplyingTo(null)
    if (currentReply) {
      const to = feed.find(f => f.id === currentReply.id)
      if (to?.type === 'hi_question') track('hi_answer_posted', { source: channelScopeRef.current === 'world' ? 'world' : 'city', platform_surface: 'web',
        first_day: isFirstDay(account?.signup_day, to.payload?.date ?? null), day: to.payload?.date ?? null })
      else if (to?.hiAnswer || to?.threadOf) track('hi_answer_reply', { where: channelScopeRef.current === 'world' ? 'world' : 'city', platform_surface: 'web' })
    }

    // Build @mention offsets from the final text, then reset the picker state.
    const builtMentions = mentions.buildAndReset(content.trim())

    // Optimistic insert - message appears instantly without waiting for HTTP.
    const localId = `local-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`
    const optimistic = {
      type:      'message',
      id:        localId,
      localId,
      guestId:   guest?.guestId,
      nickname:  activeNickname,
      content:   content.trim(),
      createdAt: Date.now() / 1000,
      replyTo:   currentReply ? { id: currentReply.id, nickname: currentReply.nickname, content: currentReply.content, type: currentReply.type } : undefined,
      mentions:  builtMentions.length ? builtMentions : undefined,
    }
    setFeed(prev => [...prev, optimistic])

    setSending(true)
    try {
      let msg
      const mArg = builtMentions.length ? builtMentions : null
      if (activeEventIdRef.current) {
        msg = await sendEventMessage(activeEventIdRef.current, guest.guestId, activeNickname, content, currentReply?.id ?? null, mArg)
      } else if (channelScopeRef.current === 'world') {
        const r = await sendWorldMessage(guest.guestId, activeNickname, content, mArg, currentReply?.id ?? null)
        msg = r.message ?? r
      } else {
        msg = await sendMessage(channelId, sessionIdRef.current, guest.guestId, activeNickname, content, currentReply?.id ?? null, mArg)
      }

      track('message_sent', {
        cityId: channelScopeRef.current === 'world' ? 'world' : channelId,
        messageLength: content.length,
      })

      knownIdsRef.current.add(msg.id)

      setFeed(prev => {
        if (prev.some(f => f.id === msg.id)) return prev.filter(f => f.id !== localId)
        return prev.map(f => f.id === localId ? { type: 'message', ...msg } : f)
      })

      if (!activeEventIdRef.current && !installPrompt.feedPromptSeen) {
        setTimeout(() => injectFeedInstallMessage(), 300)
      }
    } catch (err) {
      console.error('[send] failed:', err)
      setFeed(prev => prev.filter(f => f.id !== localId))
      setSendError("Couldn't send message. Please try again.")
      setTimeout(() => setSendError(null), 4000)
    } finally {
      setSending(false)
    }
  }

  async function handleSend(e) {
    e.preventDefault()
    const content = input.trim()
    if (!content) return
    // Edit mode: dispatch to the edit endpoint and exit edit mode.
    if (editingMsg) {
      const current = editingMsg
      setEditingMsg(null)
      setInput('')
      if (content === current.content) return  // no-op when unchanged
      // Optimistic patch - server WS broadcast will reconcile.
      const stamp = current.surface === 'dm' ? new Date().toISOString() : Math.floor(Date.now() / 1000)
      const key = current.surface === 'dm' ? 'edited_at' : 'editedAt'
      setFeed(prev => prev.map(m => m.id === current.id ? { ...m, content, [key]: stamp } : m))
      try {
        if (current.surface === 'dm') {
          await editDmMessage(current.id, content)
        } else {
          await editChannelMessage(current.id, content, guest?.guestId)
        }
      } catch (err) {
        console.error('[edit] failed:', err)
        setFeed(prev => prev.map(m => m.id === current.id ? { ...m, content: current.content, [key]: undefined } : m))
        setSendError(t('editFailed', { ns: 'chat', defaultValue: "Couldn't save edit. Please try again." }))
        setTimeout(() => setSendError(null), 4000)
      }
      return
    }
    setInput('')
    await doSendText(content)
  }

  // Tombstone a message (optimistic + rollback). `surface` selects channel vs DM endpoint.
  async function deleteMessageAction(msg, surface) {
    const confirmed = window.confirm(t('deleteConfirmBody', { ns: 'chat', defaultValue: 'Delete this message? It will be removed for everyone.' }))
    if (!confirmed) return
    const key = surface === 'dm' ? 'deleted_at' : 'deletedAt'
    const stamp = surface === 'dm' ? new Date().toISOString() : Math.floor(Date.now() / 1000)
    const prevContent = msg.content
    const prevImageUrl = surface === 'dm' ? msg.image_url : msg.imageUrl
    setFeed(prev => prev.map(m => m.id === msg.id
      ? (surface === 'dm'
          ? { ...m, content: '', image_url: undefined, [key]: stamp }
          : { ...m, content: '', imageUrl: undefined, [key]: stamp })
      : m))
    try {
      if (surface === 'dm') await deleteDmMessage(msg.id)
      else                  await deleteChannelMessage(msg.id, guest?.guestId)
    } catch (err) {
      console.error('[delete] failed:', err)
      setFeed(prev => prev.map(m => m.id === msg.id
        ? (surface === 'dm'
            ? { ...m, content: prevContent, image_url: prevImageUrl, [key]: undefined }
            : { ...m, content: prevContent, imageUrl: prevImageUrl, [key]: undefined })
        : m))
      setSendError(t('deleteFailed', { ns: 'chat', defaultValue: "Couldn't delete message. Please try again." }))
      setTimeout(() => setSendError(null), 4000)
    }
  }

  async function handleMySpot() {
    setShowShareSheet(false)
    setSpotLoading(true)
    const res = await requestFeatureLocation('share_spot')
    if (res.ok) {
      setLocationPickerCoords(res.coords)
    } else {
      setSendError("Couldn't get your location. Please enable location access and try again.")
      setTimeout(() => setSendError(null), 4000)
    }
    setSpotLoading(false)
  }

  async function handleLocationConfirm({ place, address, lat, lng }) {
    setLocationPickerCoords(null)
    const label = place || 'somewhere'
    const coordLine = `${lat.toFixed(6)},${lng.toFixed(6)}`
    const text = address
      ? `📍 ${activeNickname} is at ${label}\n${coordLine}\n${address}`
      : `📍 ${activeNickname} is at ${label}\n${coordLine}`
    await doSendText(text)
  }

  async function loadChannels(sort) {
    setChannelsLoading(true)
    try {
      const data = await fetchChannels(sort)
      setChannels(data.channels ?? [])
    } finally {
      setChannelsLoading(false)
    }
  }

  async function openCityPicker(mode = 'browse') {
    setCityPickerMode(mode === 'here' ? 'here' : 'browse')
    setCityPickError(null)
    setShowCityPicker(true)
    setCitySearchQuery('')
    loadChannels(cityFilter)
  }

  // A pick in the picker: a list row ({channelId, city, timezone, country}) or a
  // city the search found, settled first by the server (POST /cities/pick:
  // created when new, Brooklyn → New York). Browse switches the header's city;
  // 'here' (Today's Change) sets where I am.
  async function pickFromPicker(row, onCity) {
    if (cityPicking) return
    setCityPickError(null)
    setCityPicking(true)
    try {
      const c = row.geonameId != null && row.timezone === undefined ? await pickCity(row.geonameId) : row
      await onCity(c)
    } catch (err) {
      setCityPickError(err?.code === 'city_change_limit' ? t('picker.changeLimit') : t('picker.pickFailed'))
    } finally {
      setCityPicking(false)
    }
  }

  function pickInCityPicker(row) {
    return pickFromPicker(row, async (c) => {
      if (cityPickerMode !== 'here') { switchCity(c.channelId, c.city, c.timezone, c.country); return }
      await setHereCity(c)
      setShowCityPicker(false)
    })
  }

  // Where I am, by hand (any source, a VPN or a border town gets GPS wrong): an
  // account's city on the server (POST /me/city); a guest keeps it on the device.
  async function setHereCity(c) {
    const placed = account ? await setMyCity({ channelId: c.channelId }) : c
    setGeoChannelId(placed.channelId)
    setGeoCity(placed.city ?? null)
    setGeoCountry(placed.country ?? null)
    setGeoTimezone(placed.timezone ?? null)
    saveGeoCity({ channelId: placed.channelId, city: placed.city, country: placed.country, timezone: placed.timezone })
    setHereVersion(v => v + 1)
    track('here_set', { to: placed.city ?? null, platform_surface: 'web' })
  }

  // GPS found another city than the account's (a city it confirmed by GPS or
  // chose): ask once a session per city instead of switching silently.
  const STAY_KEY = 'hilads_city_stay'
  function proposeCitySwitch(location) {
    if (!account || !location?.switchFrom || !location.channelId) return
    try {
      const stayed = JSON.parse(sessionStorage.getItem(STAY_KEY) || '[]')
      if (stayed.includes(String(location.channelId))) return
    } catch { /* storage blocked: ask */ }
    setCityProposal({ to: location, from: location.switchFrom })
  }

  function stayInCity() {
    if (cityProposal?.guest) {
      // "Stay in Saigon" is a choice: never asked again.
      const id = loadIdentity()
      if (id) saveIdentity(id.nickname, id.channelId, id.city, id.timezone, 'picked')
    }
    if (cityProposal) {
      try {
        const stayed = JSON.parse(sessionStorage.getItem(STAY_KEY) || '[]')
        sessionStorage.setItem(STAY_KEY, JSON.stringify([...stayed, String(cityProposal.to.channelId)]))
      } catch { /* storage blocked */ }
      track('city_switch_proposal', { choice: 'stay', to: cityProposal.to.city, platform_surface: 'web' })
    }
    setCityProposal(null)
  }

  async function acceptCitySwitch() {
    const to = cityProposal?.to
    setCityProposal(null)
    if (!to) return
    track('city_switch_proposal', { choice: 'switch', to: to.city, platform_surface: 'web' })
    if (account) {
      try {
        await setMyCity({ channelId: to.channelId })
        setHereVersion(v => v + 1)
      } catch { /* the next GPS fix asks again */ }
    }
    switchCity(to.channelId, to.city, to.timezone ?? 'UTC', to.country)
  }

  // One-time Saigon re-check (2026-11-26). Before the geo fix, the web joined visitors whose city it
  // could not find in time to Saigon, and saved it. A visitor WITHOUT an account, whose saved city is
  // Saigon and was saved before the fix (no "how" marker: we can't tell an automatic join from a
  // choice), gets one IP lookup on their next visit:
  //   - in Vietnam (or unknown / a data centre / no answer): nothing happens;
  //   - abroad, with a Hilads city found: "You're in {city}. Switch / Stay in Saigon" (one tap);
  //   - abroad, no Hilads city found: the city picker opens (closing it keeps Saigon).
  // Nobody is moved without a tap; accounts are never touched. Runs once per browser.
  const RECHECK_KEY = 'hilads_saigon_recheck_v1'
  useEffect(() => {
    if (status !== 'ready' || account || localStorage.getItem(AUTH_FLAG_KEY)) return
    let done = false
    try { done = !!localStorage.getItem(RECHECK_KEY) } catch { done = true }
    const id = loadIdentity()
    if (done || !id || id.how) return
    let cancelled = false
    ;(async () => {
      const saigon = await fetchCityBySlug(FEATURED_CITY.slug).catch(() => null)
      if (cancelled || !saigon) return
      if (String(id.channelId) !== String(saigon.channelId)) { try { localStorage.setItem(RECHECK_KEY, 'not_saigon') } catch {} return }
      const geo = await fetchGeo('recheck', { raw: true })
      if (cancelled) return
      const outcome = saigonRecheckOutcome({ identity: id, saigonId: saigon.channelId, geo, hasAccount: false })
      if (outcome === 'proposed') {
        setCityProposal({ guest: true, to: { channelId: geo.channelId, city: geo.city, timezone: geo.timezone, country: geo.country },
                          from: { city: saigon.city ?? id.city ?? 'Saigon' } })
      } else if (outcome === 'picker') {
        openCityPicker('browse')
      }
      track('saigon_recheck', { outcome, visitor_country: geo?.visitorCountry ?? null, state: geo?.state ?? 'timeout', to: outcome === 'proposed' ? geo.city : null })
      try { localStorage.setItem(RECHECK_KEY, outcome) } catch {}
    })()
    return () => { cancelled = true }
  }, [status, account])

  function renderCityProposal() {
    if (!cityProposal) return null
    const to   = shortCityName(cityProposal.to.city)
    const from = shortCityName(cityProposal.from.city)
    return (
      <div className="v3-sheet-wrap" role="dialog" aria-modal="true" aria-label={t('switchSheet.title', { city: to })}>
        <button type="button" className="v3-sheet-scrim" onClick={stayInCity} aria-label={t('switchSheet.stay', { from })} />
        <div className="v3-sheet">
          <span className="v3-sheet-grabber" aria-hidden="true" />
          <p className="v3-sheet-title"><CityFlag country={cityProposal.to.country} /> {t('switchSheet.title', { city: to })}</p>
          <p className="city-switch-sub">{t('switchSheet.body', { city: to, from })}</p>
          <button type="button" className="city-switch-btn" onClick={acceptCitySwitch}>{t('switchSheet.switch', { city: to })}</button>
          <button type="button" className="city-switch-stay" onClick={stayInCity}>{t('switchSheet.stay', { from })}</button>
        </div>
      </div>
    )
  }

  // Search results (2+ letters): every city in the world, with where it plays.
  // Returns null when the server search hasn't answered (the local filter shows).
  function renderCitySearchResults(onPick) {
    const q = citySearchQuery.trim()
    if (q.length < 2 || citySearch.q !== q || !citySearch.results) return null
    if (citySearch.results.length === 0) return <div className="city-no-results">{t('picker.noResults', { query: q })}</div>
    return (
      <>
        {citySearch.results.map(r => (
          <button key={r.geonameId} className="city-row" disabled={cityPicking} onClick={() => onPick(r)}>
            <div className="city-row-top">
              <div className="city-row-left">
                <span className={`activity-dot${r.channelId ? ' live' : ''}`} />
                <CityFlag country={r.country} />
                <span className="city-row-name">{r.name}</span>
              </div>
            </div>
            {r.playsIn && <div className="city-row-stats"><span className="city-row-members">{t('picker.playsIn', { city: r.playsIn.name })}</span></div>}
          </button>
        ))}
        <div className="city-credit">{t('picker.credit')} <a href="https://www.geonames.org" target="_blank" rel="noopener noreferrer">GeoNames</a> (CC BY 4.0)</div>
      </>
    )
  }

  // "My city" bottom-tab handler - closes every drawer so the City Channel
  // (the implicit default render) becomes visible.
  // Dismiss anything rendered as a .full-page overlay (z-index: 200) so the
  // bottom-nav tabs actually swap screens instead of staying buried under
  // a stuck Topic/Challenge/Create page. Called from every goTo* handler.
  function dismissFullPageOverlays() {
    setShowTrip(false)
    setShowSettings(false)
    setShowLeaderboard(false)
    setPassportSub(null)
    setShowMap(false)
    setShowToday(false)
    setDailyStack([])
    setMapSpotId(null)
    setActiveTopic(null)
    setActiveChallenge(null)
    setShowCreateEvent(false)
    setShowCreateTopic(false)
  }

  function goToCityChannel() {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    // "Go to my city" means the CITY channel - if we're on World, switch back so
    // a share-to-my-city (or any city-channel return) doesn't land on World.
    if (channelScopeRef.current === 'world') switchScope('city')
  }

  // Share-to-my-city: post the entity's deeplink (only the URL - the city feed
  // renders the link-preview card) into the user's current city channel, then
  // jump to the city feed so they see it land. Used by the owner of a
  // topic/event/challenge and by a challenge taker.
  async function shareToMyCity(content, mentions) {
    const cid = activeChannelRef.current
    if (!cid || !content || !guest?.guestId) return
    try {
      const msg = await sendMessage(cid, sessionIdRef.current, guest.guestId, activeNickname, content, null, mentions)
      // Append to the (city) feed so the link card shows immediately - the WS
      // echo may not reach us since the socket was in the other room. knownIds
      // guards against a later duplicate from the echo.
      if (msg?.id) {
        knownIdsRef.current.add(msg.id)
        setFeed(prev => prev.some(f => f.id === msg.id) ? prev : [...prev, { type: 'message', ...msg }])
      }
    } catch { /* best-effort - still navigate so the user can retry from the feed */ }
    goToCityChannel()
  }

  // Owner shares an INTERNATIONAL challenge into the global World channel (the
  // World version of shareToMyCity). Posts the challenge deeplink as a message -
  // the feed renders it as a clickable link card - then opens World scope.
  async function shareToWorld(content, mentions) {
    if (!content || !guest?.guestId) return
    const nickname = account?.display_name ?? guest?.nickname ?? activeNickname
    try {
      if (!worldJoinedRef.current) { socketRef.current?.joinWorld(sessionIdRef.current); worldJoinedRef.current = true }
      await sendWorldMessage(guest.guestId, nickname, content, mentions)
    } catch { /* best-effort - still switch so the user can retry from the feed */ }
    switchScope('world')
  }


  // From a profile's rank rows → open the leaderboard in the tapped scope
  // (city rank → city board; worldwide rank → world board). Close the profile
  // overlays first so the leaderboard renders on the clean shell.
  function openLeaderboardFromProfile(scope) {
    setViewingProfile(null)
    setShowProfileDrawer(false)
    openRanks({ tab: 'players', period: 'season', scope: scope === 'world' ? 'world' : 'city' })
  }

  // Open a shared internal link (from a feed CTA) in-app - no full navigation.
  function openSharedLink(link) {
    if (!link) return
    if (link.kind === 'leaderboard') {
      openRanks(ranksFromLeaderboard(link.scope, link.period))
    } else if (link.kind === 'challenge') {
      fetchChallengeById(link.id).then(d => { if (d?.challenge) setActiveChallenge(d.challenge) }).catch(() => {})
    } else if (link.kind === 'event') {
      const ev = events.find(e => e.id === link.id) ?? cityEvents.find(e => e.id === link.id)
      if (ev) handleSelectEvent(ev)
      else fetchEventById(link.id).then(d => { if (d?.event) handleSelectEvent(d.event) }).catch(() => {})
    } else if (link.kind === 'topic') {
      const tp = (topics || []).find(x => x.id === link.id)
      if (tp) setActiveTopic(tp)
      else fetchTopicById(link.id).then(d => { if (d?.topic) setActiveTopic(d.topic) }).catch(() => {})
    }
  }

  // Bottom-tab handlers for CHALLENGES / EVENTS / HERE / ME - each clears every
  // other top-level flag before setting its own. Without this, tapping e.g.
  // EVENTS then CHALLENGES leaves both drawer flags true and closing the top
  // one reveals the one underneath instead of returning to the City Channel.
  function goToEventsTab() {
    setShowCityPicker(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setShowEventDrawer(true)
  }
  function goToTodayTab() {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setShowToday(true)
  }
  function goToMapTab() {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setShowMap(true)
  }
  // Back-compat alias - some call sites still reference goToNowTab.
  const goToNowTab = goToEventsTab
  function goToHereTab() {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setShowPeopleDrawer(true)
  }
  function goToMeTab() {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    setProfileNickInput(activeNickname)
    dismissFullPageOverlays()
    setShowProfileDrawer(true)
  }

  // V6: the Ranks tab, on a segment (photos / players / cities), period and scope.
  function openRanks({ tab = 'photos', period = 'today', scope = null, cityId = null, focus = null } = {}) {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setRanksParams({ tab, period, scope, cityId, focus, at: Date.now() })
    setShowLeaderboard(true)
  }
  function goToRanksTab() { openRanks({ ...ranksParams, focus: null }) }
  // An older link or screen asking for the campaign home or ranking as a Passport sub-screen: the Trip tab now.
  useEffect(() => {
    if (passportSub === 'contest' || passportSub === 'contest-ranking') goToTripTab(passportSub === 'contest-ranking' ? 'ranking' : 'overview')
  }, [passportSub]) // eslint-disable-line react-hooks/exhaustive-deps
  // The campaign's Trip tab, on a section (overview / ranking / friends / rules).
  // The Today banner's action (2026-12-09; "I'm in", "I live elsewhere" and "Post today's photo" are handled on Today).
  function bannerAction(action) {
    if (action === 'notify') goToTripTab('overview')   // a guest: the Trip page's "Notify me" takes an email
    else if (action === 'invite') { goToMeTab(); setPassportSub('invite') }
    else if (action === 'join') goToTripTab('join')
    else if (action === 'signup') { setObAuthInitialTab('signup'); setObShowAuth(true) }
    else if (action === 'vote') openRanks({ tab: 'photos', period: 'today', scope: 'world' })
    else if (action === 'ranking') goToTripTab('ranking')
    else if (action === 'guess') goToTripTab('overview')
    else goToTripTab('overview')
  }

  function goToTripTab(section = 'overview') {
    setShowCityPicker(false)
    setShowEventDrawer(false)
    setShowPeopleDrawer(false)
    setShowProfileDrawer(false)
    setShowConversations(false)
    setShowNotifications(false)
    setViewingProfile(null)
    dismissFullPageOverlays()
    setTripSection(section)
    setShowTrip(true)
  }
  // An old leaderboard link (scope city / cities / world, period month / alltime) → its Ranks segment.
  const ranksFromLeaderboard = (scope, period) => scope == null ? {} : ({
    tab: scope === 'cities' ? 'cities' : 'players', period: period === 'alltime' ? 'alltime' : scope === 'cities' ? 'week' : 'season', scope: scope === 'world' ? 'world' : 'city',
  })

  function changeCityFilter(f) {
    setCityFilter(f)
    loadChannels(f)
  }

  // ── Shared app header ──────────────────────────────────────────────────────
  // Persistent across all 4 tabs (mobile viewport) so Notifications + Messages
  // stay one tap away from any screen. Share is MY-CITY-only and passed in via
  // withShare so it renders left of the DM icon on the home tab.
  // The app's header (W1, SPEC 9.1): the "Hi" mark, the city / World selector
  // (one choice for every tab), then private messages and the bell for
  // members, or "Sign up" for guests.
  // The scope pill (city / World), opening the scope sheet: in the header and next to the Map's search.
  function renderScopePill(extraClass = '') {
    const otherUnread = channelScope === 'world' ? cityUnread > 0 : worldUnread > 0
    const fullLabel = channelScope === 'world' ? t('scope.world', { ns: 'common' }) : (city ? localizeCityName(city) : t('scope.pickCity', { ns: 'common' }))
    // The pill is tight: the city's short name ("Saigon") after its flag.
    const label = channelScope === 'city' && city ? shortCityName(city) : fullLabel
    // Somewhere else than the city shown: a small location mark on the pill.
    const shownId = channelId ?? previewChannelId
    const away = channelScope === 'city' && !!dailyHere && shownId != null && String(dailyHere.id) !== String(shownId)
    const hereName = dailyHere?.name ? shortCityName(dailyHere.name) : null
    return (
      <button
        type="button"
        className={`v3-scope ${extraClass}`.trim()}
        onClick={() => setShowScopeSheet(true)}
        aria-label={[t('scope.a11y', { ns: 'common', scope: fullLabel }), away && hereName ? t('scope.here', { ns: 'common', city: hereName }) : null].filter(Boolean).join('. ')}
      >
        {channelScope === 'world' ? <Icon name="globe-outline" size={18} /> : <CityFlag country={cityCountry} />}
        <span className="v3-scope-label">{label}</span>
        {away && <Icon name="navigate" size={13} className="v3-scope-away" />}
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
          <polyline points="6 9 12 15 18 9" />
        </svg>
        {otherUnread && <span className="v3-dot" aria-hidden="true" />}
      </button>
    )
  }

  // Hi (conversations and people) and the bell, for the tabs whose header isn't the app header (Map, Trip,
  // Passport): conversations one tap away from every tab, for guests too; the bell is for members.
  function renderInboxButtons() {
    return (
      <span className="v3-inbox">
        <HiButton onClick={openHi} />
        {account && <BellButton onClick={() => setShowNotifications(true)} label={t('header.notifications')} />}
      </span>
    )
  }

  function renderAppHeader() {
    return (
      <div className="v3-header">
        {/* A seasonal event's live day: the mark wears its hat. */}
        <span className="v3-mark-wrap"><img className="v3-mark" src="/logo/icon.svg" alt="" aria-hidden="true" /><LogoHat /></span>
        {renderScopePill()}
        {/* Hi: conversations and people, for members and guests (like the app). */}
        <HiButton onClick={openHi} />
        {account ? (
          <BellButton onClick={() => setShowNotifications(true)} label={t('header.notifications')} />
        ) : (
          <button
            type="button"
            className="v3-signup"
            onClick={() => setGateAuth({ tab: 'signup', action: 'header' })}
          >
            {t('signUp', { ns: 'common' })}
          </button>
        )}
      </div>
    )
  }

  // The scope sheet: my city, World, where I am, change city.
  function renderScopeSheet() {
    if (!showScopeSheet) return null
    const pick = (scope) => {
      setShowScopeSheet(false)
      if (scope === 'city' && !city) { openCityPicker(); return }
      // Map → World (2026-12-19): the selector is one of the switch's sources.
      if (scope === 'world' && showMap && channelScope !== 'world') track('map_world_switch', { source: 'selector', city: city ? shortCityName(city) : null, platform_surface: 'web' })
      switchScope(scope)
    }
    const hereName = dailyHere?.name ? shortCityName(dailyHere.name) : null
    const Row = ({ icon, title, flag, sub, active, onClick }) => (
      <button type="button" className={`v3-scope-row${active ? ' v3-scope-row--on' : ''}`} onClick={onClick} aria-pressed={!!active}>
        <span className="v3-scope-row-icon" aria-hidden="true"><Icon name={icon} size={20} /></span>
        <span className="v3-scope-row-body">
          <span className="v3-scope-row-title">{flag && <CityFlag country={flag} />}{title}</span>
          {sub && <span className="v3-scope-row-sub">{sub}</span>}
        </span>
        {active && <Icon name="checkmark" size={18} />}
      </button>
    )
    return (
      <div className="v3-sheet-wrap" role="dialog" aria-modal="true" aria-label={t('scope.title', { ns: 'common' })}>
        <button type="button" className="v3-sheet-scrim" onClick={() => setShowScopeSheet(false)} aria-label={t('scope.title', { ns: 'common' })} />
        <div className="v3-sheet">
          <span className="v3-sheet-grabber" aria-hidden="true" />
          <p className="v3-sheet-title">{t('scope.title', { ns: 'common' })}</p>
          {/* The pill's name ("Saigon"), so the sheet reads like the header. */}
          <Row icon="location-outline" title={city ? shortCityName(city) : t('scope.pickCity', { ns: 'common' })} flag={city ? cityCountry : null} sub={t('scope.citySub', { ns: 'common' })}
               active={channelScope === 'city'} onClick={() => pick('city')} />
          <Row icon="globe-outline" title={t('scope.world', { ns: 'common' })} sub={t('scope.worldSub', { ns: 'common' })}
               active={channelScope === 'world'} onClick={() => pick('world')} />
          {/* Where I play today (an IP guess, a VPN, GPS at a border): always correctable (Today's old "Not in Berlin? Change"). */}
          <Row icon="navigate-outline" title={hereName ? t('scope.here', { ns: 'common', city: hereName }) : t('scope.hereUnknown', { ns: 'common' })}
               flag={hereName ? dailyHere.country : null} sub={t('scope.hereSub', { ns: 'common' })}
               onClick={() => {
                 setShowScopeSheet(false)
                 track('here_change', { from: dailyHere?.name ?? null, source: dailyHere?.source ?? null, surface: 'scope_sheet', platform_surface: 'web' })
                 openCityPicker('here')
               }} />
          <Row icon="swap-horizontal-outline" title={t('scope.changeCity', { ns: 'common' })} onClick={() => { setShowScopeSheet(false); openCityPicker() }} />
        </div>
      </div>
    )
  }

  async function openObCityPicker() {
    setObPickingCity(true)
    setCitySearchQuery('')
    setObChannelsLoading(true)
    try {
      const data = await fetchChannels()
      setObChannels(data.channels)
    } catch {
      setObChannels([])
    } finally {
      setObChannelsLoading(false)
    }
  }

  // State-B CTA: open the existing city picker (fires the analytics marker).
  function openLandingCityPicker() {
    track('city_picker_shown', { detected_city: detectedCity ?? 'unknown' })
    openObCityPicker()
  }

  function joinCityFromOb(newChannelId, cityName, timezone, country) {
    track('city_picker_selected', { city: cityName })
    setObPickingCity(false)
    // The Today landing: "change" sets the city it plays from (no join until Play).
    if (todayLandingRef.current) {
      track('city_changed', { from: landingCity?.city ?? null, to: cityName, ...campaignTags() })
      const loc = { channelId: newChannelId, city: cityName, timezone: timezone ?? 'UTC', country: country ?? null, how: 'picked' }
      setLandingCity(loc)
      setLandingCityStatus('ok')
      setCity(cityName)
      setCityCountry(country ?? null)
      setPreviewChannelId(newChannelId)
      setPreviewTimezone(timezone ?? 'UTC')
      locPromiseRef.current = Promise.resolve(loc)
      // Play was tapped with no city: the play flow opens now (its "Choose a photo" is the next tap).
      if (playAfterPickRef.current) { playAfterPickRef.current = false; startTodayPlay(loc, false) }
      return
    }
    setCity(cityName)
    setCityCountry(country ?? null)
    setPreviewChannelId(newChannelId)
    setPreviewTimezone(timezone ?? 'UTC')
    locPromiseRef.current = Promise.resolve({ channelId: newChannelId, city: cityName, timezone: timezone ?? 'UTC', country: country ?? null })
    handleJoin(null)
  }

  // Play on the Today landing now sends to the app (TodayLanding, 2026-12-24); a city picked after a Play still plays here.
  function startTodayPlay(loc, withPicker) {
    if (withPicker) openPhotoPicker()
    requestPlay('landing')
    setTodayLanding(false)
    locPromiseRef.current = Promise.resolve(loc)
    handleJoin(null, null, { featured: true })
  }

  function retryGeo() {
    setGeoState('pending')
    locPromiseRef.current = startGeolocation()
  }

  // Toggle the in-tab channel between the current city and the global World
  // channel. City presence/typing stay on the city (activeChannelRef unchanged);
  // World is an overlay feed. Resets the feed + dedup and loads the target's
  // messages, marks it read, and clears its unread badge.
  async function switchScope(scope) {
    if (scope === channelScopeRef.current) return
    channelScopeRef.current = scope
    setChannelScope(scope)
    setFeed([])
    knownIdsRef.current = new Set()

    if (scope === 'world') {
      track('world_channel_viewed', {})
      setWorldUnread(0)
      if (!worldJoinedRef.current) { socketRef.current?.joinWorld(sessionIdRef.current); worldJoinedRef.current = true }
      try {
        const { messages } = await fetchWorldMessages({ limit: 50, city: channelId || null })
        if (channelScopeRef.current !== 'world') return // toggled back mid-fetch
        const items = (messages || []).map(m => toFeedItem(m)).filter(Boolean)
        items.forEach(m => { const k = messageKey(m) || m.id; if (k) knownIdsRef.current.add(k) })
        ;(messages || []).forEach(m => { const k = messageKey(m); if (k) knownIdsRef.current.add(k) })
        isNearBottomRef.current = true   // land at the bottom after toggling scope
        setFeed(items)
        requestAnimationFrame(() => { const c = messagesContainerRef.current; if (c) c.scrollTop = c.scrollHeight })
        // Enrich World message authors (badges + avatar thumb + mode) - the
        // message-badges endpoint resolves user_ids regardless of channel.
        const uids = [...new Set((messages || []).filter(m => m.userId).map(m => m.userId))]
        if (uids.length && channelId) {
          fetchMessageBadges(channelId, uids).then(badges => {
            if (channelScopeRef.current !== 'world' || !badges) return
            setFeed(prev => prev.map(item => {
              if (item.type !== 'message' || !item.userId || !badges[item.userId]) return item
              const b = badges[item.userId]
              return { ...item, primaryBadge: b.primaryBadge, contextBadge: b.contextBadge, vibe: b.vibe ?? null, mode: b.mode ?? null, thumbAvatarUrl: b.thumbAvatarUrl ?? null, country: b.country ?? null, localPass: !!b.localPass }
            }))
          }).catch(() => {})
        }
      } catch { /* realtime will populate */ }
      fetchWorldActivity().then(a => setWorldActivity(a)).catch(() => {})
      fetchWorldArrivals().then(setWorldArrivals).catch(() => {})
      if (guest?.guestId) markChannelRead('world', guest.guestId)
    } else {
      setCityUnread(0)
      try {
        const { messages } = await fetchLeanMessages(channelId, { limit: 50 })
        if (channelScopeRef.current !== 'city') return
        // NOTE: do NOT pass lastJoinAtRef here. That throttle is for LIVE joins
        // arriving one at a time; applied to a bulk history reload it collapses
        // every arrival into one (the "1 recent" bug after toggling back from World).
        const items = (messages || []).map(m => toFeedItem(m)).filter(Boolean)
        ;(messages || []).forEach(m => { const k = messageKey(m); if (k) knownIdsRef.current.add(k) })
        isNearBottomRef.current = true   // land at the bottom after toggling scope
        setFeed(items)
        requestAnimationFrame(() => { const c = messagesContainerRef.current; if (c) c.scrollTop = c.scrollHeight })
        // Re-enrich author badges + avatar + mode: the lean reload returns ghost
        // badges, so without this, toggling back from World drops everyone's
        // Legend / Local-mode / avatar (kitty_3 → "Exploring", etc.).
        const uids = [...new Set((messages || []).filter(m => m.userId).map(m => m.userId))]
        if (uids.length) {
          fetchMessageBadges(channelId, uids).then(badges => {
            if (channelScopeRef.current !== 'city' || !badges) return
            setFeed(prev => prev.map(item => {
              if (item.type !== 'message' || !item.userId || !badges[item.userId]) return item
              const b = badges[item.userId]
              return { ...item, primaryBadge: b.primaryBadge, contextBadge: b.contextBadge, vibe: b.vibe ?? null, mode: b.mode ?? null, thumbAvatarUrl: b.thumbAvatarUrl ?? null, country: b.country ?? null, localPass: !!b.localPass }
            }))
          }).catch(() => {})
        }
      } catch { /* */ }
      if (guest?.guestId) markChannelRead(channelId, guest.guestId)
    }
  }

  async function switchCity(newChannelId, newCityName, newCityTimezone, newCityCountry) {
    if (newChannelId === channelId) {
      setShowCityPicker(false)
      // Picking my city from World shows it.
      if (channelScopeRef.current === 'world') switchScope('city')
      return
    }
    setShowCityPicker(false)
    // Picking a city from World shows that city: the scope turns to the city
    // before the switch below loads its feed.
    if (channelScopeRef.current === 'world') {
      channelScopeRef.current = 'city'
      setChannelScope('city')
      setCityUnread(0)
    }
    setCityCountry(newCityCountry ?? null)

    // Switch-city is a browse surface - NEVER overwrites the home city,
    // not even for Legends. The home city is strictly geolocation-driven
    // (set by /location/resolve). Legends still have an explicit override
    // path on their profile (HOME CITY input), which is the only place
    // /me/city is called from now.

    // stop everything tied to the previous room
    activeRef.current = false
    pollFnRef.current = null // prevent visibility handler from calling old room's poll
    clearTimeout(activityRef.current)
    clearTimeout(typingTimeoutRef.current)
    isTypingRef.current = false
    setTypingUsers([])
    clearInterval(pollRef.current)
    clearInterval(heartbeatRef.current)
    socketRef.current?.leaveRoom(channelId, sessionIdRef.current)

    // mark which channel we're switching to - used to discard stale async results
    activeChannelRef.current = newChannelId

    // reset all room-specific state immediately so UI never shows stale data
    setFeed([])
    setOnlineUsers([])
    knownIdsRef.current      = new Set()
    cityFeedCacheRef.current     = []
    cityKnownIdsCacheRef.current = new Set()
    cityMsgBufferRef.current     = []
    setCity(newCityName)
    setChannelId(newChannelId)
    saveIdentity(activeNickname, newChannelId, newCityName, newCityTimezone ?? null, 'picked')
    setCityTimezone(newCityTimezone ?? 'UTC')
    setEvents([])
    setCityEvents([])
    setTopics([])
    setHotEventsStatus('loading')
    setActiveEventId(null)
    setUrl(`/city/${cityToSlug(newCityName)}`)
    setPageMeta(
      i18n.t('meta.cityTitle', { ns: 'common', city: localizeCityName(newCityName) }),
      i18n.t('meta.cityDesc',  { ns: 'common', city: localizeCityName(newCityName) }),
    )
    setActiveEvent(null)
    activeEventIdRef.current = null

    try {
      // Reset pagination state for the new channel
      hasMoreMessagesRef.current = false
      setHasMoreMessages(false)
      oldestMessageIdRef.current = null

      // Parallel fetch: join + lean messages fire concurrently
      const [switchJoinData, switchMsgsData] = await Promise.all([
        joinChannel(newChannelId, sessionIdRef.current, guest.guestId, activeNickname, channelId, 'picked'),
        fetchLeanMessages(newChannelId, { limit: 50 }),
      ])
      const boot = {
        joinMessage: switchJoinData.message ?? null,
        messages:    switchMsgsData.messages ?? [],
        hasMore:     switchMsgsData.hasMore  ?? false,
        onlineCount: null, // WS presenceSnapshot restores this after socket room join
      }

      // another switch happened while we were loading - discard
      if (activeChannelRef.current !== newChannelId) return

      // boot.joinMessage is null for re-joins within presence TTL - handle gracefully
      const joinKey = boot.joinMessage ? messageKey(boot.joinMessage) : null

      knownIdsRef.current = new Set(boot.messages.map(messageKey).filter(Boolean))
      const total = boot.messages.length
      const initialItems = dedupeWeather(boot.messages.map((m, idx) => {
        const staggerIndex = Math.max(0, idx - (total - 8))
        const delay = staggerIndex > 0 ? `${staggerIndex * 45}ms` : undefined
        return toFeedItem(m, delay)
      }))
      setFeed(initialItems)

      // Set pagination cursor: oldest message that HAS an id (skip id-less system messages)
      const switchMore = boot.hasMore ?? false
      hasMoreMessagesRef.current = switchMore
      setHasMoreMessages(switchMore)
      if (switchMore) oldestMessageIdRef.current = boot.messages.find(m => m.id)?.id ?? null
      setOnlineUsers([{ id: 'me', sessionId: sessionIdRef.current, nickname: activeNickname, isMe: true }])
      setOnlineCount(boot.onlineCount ?? null)
      if (joinKey) scheduleEphemeral(joinKey)
      injectWelcomeCard(newChannelId, newCityName)

      // Deferred badge enrichment - same pattern as handleJoin
      const switchBadgeIds = [...new Set(
        boot.messages
          .filter(m => m.userId)
          .map(m => m.userId)
      )]
      if (switchBadgeIds.length > 0) {
        fetchMessageBadges(newChannelId, switchBadgeIds).then(badges => {
          if (activeChannelRef.current !== newChannelId) return
          if (!badges || Object.keys(badges).length === 0) return
          setFeed(prev => prev.map(item => {
            if (!item.userId || !badges[item.userId]) return item
            const b = badges[item.userId]
            // Arrival ("join") rows also show the arriver's avatar in the arrivals sheet.
            // Server-side attachJoinAvatars already fills these in - never clobber a
            // value it resolved, this is only a fallback.
            if (item.type === 'activity' && item.subtype === 'join') return { ...item, thumbAvatarUrl: b.thumbAvatarUrl ?? item.thumbAvatarUrl ?? null }
            if (item.type !== 'message') return item
            return { ...item, primaryBadge: b.primaryBadge, contextBadge: b.contextBadge, vibe: b.vibe ?? null, mode: b.mode ?? null, thumbAvatarUrl: b.thumbAvatarUrl ?? null, country: b.country ?? null, localPass: !!b.localPass }
          }))
        })
      }

      activeRef.current = true
      // Hi is a pure chat since 2026-11-23: no local prompts or ambient lines.
      promptsShownRef.current = new Set()

      // Socket: join new room - existing handlers (set up in handleJoin) remain active
      socketRef.current?.joinRoom(newChannelId, sessionIdRef.current, activeNickname, accountRef.current?.id ?? null, accountRef.current?.mode ?? 'exploring', guestIdRef.current)

      // Restart heartbeat for the new room (same policy - no !document.hidden)
      heartbeatRef.current = setInterval(() => {
        if (activeRef.current && activeChannelRef.current) {
          socketRef.current?.heartbeat(activeChannelRef.current, sessionIdRef.current)
        }
      }, 30_000)

      // Tab-focus refresh only - new messages arrive via WebSocket
      const doRefresh = async () => {
        if (!activeRef.current) return
        const latest = await fetchMessages(newChannelId, { limit: 50 })
        if (activeChannelRef.current !== newChannelId) return // discard if switched away again
        const newMsgs = latest.messages.filter((m) => !knownIdsRef.current.has(messageKey(m)))
        if (newMsgs.length > 0) {
          newMsgs.forEach((m) => knownIdsRef.current.add(messageKey(m)))
          const newItems = newMsgs.map((m) => toFeedItem(m, undefined, lastJoinAtRef)).filter(Boolean)
          setFeed((prev) => [...prev, ...newItems])
          newItems.forEach((item) => { if (item.subtype === 'join') scheduleEphemeral(item.id) })
        }
      }
      pollFnRef.current = doRefresh

      // Events + Topics: fetch in background after messages are shown
      fetchCityChallenges(newChannelId).then(chs => { if (activeChannelRef.current === newChannelId) setCityChallenges(chs) }).catch(() => {})
      fetchNowFeed(newChannelId, sessionIdRef.current).then(data => {
        if (activeChannelRef.current !== newChannelId) return
        const nowItems = data.items ?? []
        const evs  = nowItems.filter(i => i.kind === 'event')
        const tops = nowItems.filter(i => i.kind === 'topic')
        setEvents(evs)
        setTopics(tops)
        const counts = {}
        const participated = new Set()
        evs.forEach(ev => {
          counts[ev.id] = ev.participant_count ?? 0
          if (ev.is_participating) participated.add(ev.id)
        })
        setEventParticipants(counts)
        setParticipatedEvents(participated)
        setCityEvents(data.publicEvents ?? [])
        setHotEventsStatus('ready')
      }).catch(() => setHotEventsStatus('ready'))
    } catch {
      // silently fail - user stays with empty feed for new city
    }
  }

  // Switch to an event's chat
  function handleSelectEvent(event) {
    if (activeEventIdRef.current === event.id) {
      setShowEventDrawer(false)
      return
    }

    // Leave previous event if switching from one event to another
    if (activeEventIdRef.current) {
      socketRef.current?.leaveEvent(activeEventIdRef.current, sessionIdRef.current)
    }

    // Pause city/current-event polling
    clearInterval(pollRef.current)
    pollFnRef.current = null

    // Save city feed + known IDs before entering event mode.
    // Restored by handleBackToCity so we don't need a GET /messages round-trip on return.
    if (!activeEventIdRef.current) {
      // Only cache when coming from city (not switching between events)
      cityFeedCacheRef.current     = feed
      cityKnownIdsCacheRef.current = new Set(knownIdsRef.current)
      // Snapshot the city reverse-scroll cursor too - the event reuses these
      // shared refs, so we restore them in handleBackToCity to keep city
      // pagination intact after returning.
      cityCursorCacheRef.current   = { oldestId: oldestMessageIdRef.current, hasMore: hasMoreMessagesRef.current }
      cityMsgBufferRef.current     = [] // clear buffer for this event session
    }

    const eid = event.id
    activeEventIdRef.current = eid
    socketRef.current?.joinEvent(eid, sessionIdRef.current)
    setActiveEventId(eid)
    setActiveEvent(event)
    setShowEventDrawer(false)

    // Inject owner prompt + trigger edit-button pulse when entering your own event
    const ownsThisEvent = account
      ? event.created_by === account.id || event.guest_id === guest?.guestId
      : event.guest_id === guest?.guestId
    if (ownsThisEvent) {
      setFeed([{ type: 'owner-prompt', id: '__owner_prompt__' }])
      setShowEditPulse(true)
    } else {
      setFeed([])
      setShowEditPulse(false)
    }
    knownIdsRef.current = new Set()
    // Reset reverse-scroll cursors for this event; set on the first load below.
    oldestMessageIdRef.current = null
    hasMoreMessagesRef.current = false
    setHasMoreMessages(false)
    setUrl(`/event/${eventSlug(event)}`)
    setPageMeta(
      i18n.t('meta.eventTitle', { ns: 'common', title: event.title }),
      i18n.t('meta.eventDesc',  { ns: 'common', title: event.title }),
    )

    // Initial fetch for event messages; subsequent messages arrive via WebSocket.
    // doRefresh doubles as the poll fn - only the FIRST load (cursor still null)
    // seeds the pagination cursor + hasMore; later polls just append new ones.
    const doRefresh = async () => {
      if (!activeRef.current) return
      const isInitial = oldestMessageIdRef.current === null
      const latest = await fetchEventMessages(eid, { limit: 50 }).catch(() => null)
      if (!latest || activeEventIdRef.current !== eid) return
      const newMsgs = latest.messages.filter(m => !knownIdsRef.current.has(m.id))
      if (newMsgs.length > 0) {
        newMsgs.forEach(m => knownIdsRef.current.add(m.id))
        const items = newMsgs.map(m => toFeedItem(m)).filter(Boolean)
        setFeed(prev => [...prev, ...items])
      }
      if (isInitial && latest.messages.length > 0) {
        oldestMessageIdRef.current = latest.messages.find(m => m.id)?.id ?? null // skip id-less system messages
        hasMoreMessagesRef.current = latest.hasMore ?? false
        setHasMoreMessages(latest.hasMore ?? false)
      }
    }

    doRefresh()
    pollFnRef.current = doRefresh
  }

  // Fetch persistent participation state when active event changes
  useEffect(() => {
    if (!activeEvent?.id || !sessionIdRef.current) return
    fetchEventParticipants(activeEvent.id, sessionIdRef.current).then(({ count, isIn }) => {
      setEventParticipants(prev => ({ ...prev, [activeEvent.id]: count }))
      setParticipatedEvents(prev => {
        const next = new Set(prev)
        isIn ? next.add(activeEvent.id) : next.delete(activeEvent.id)
        return next
      })
    }).catch(() => {})
  }, [activeEvent?.id])

  // Toggle "I'm in" participation for an event
  async function handleToggleParticipation(eventId) {
    // Joining a plan needs an account (Hi, 2026-11-30); leaving one never does.
    if (!account && !participatedEvents.has(eventId)) { setGuestGate({ reason: 'join_plan' }); return }
    try {
      const { count, isIn } = await toggleEventParticipation(eventId, sessionIdRef.current)
      setEventParticipants(prev => ({ ...prev, [eventId]: count }))
      setParticipatedEvents(prev => {
        const next = new Set(prev)
        isIn ? next.add(eventId) : next.delete(eventId)
        return next
      })
    } catch {
      // silent - state stays as-is
    }
  }

  // Members list opened by tapping the avatar row on a NOW card (event or hangout).
  async function openMembersList(item, kind) {
    setShowGoingModal(true)
    setGoingListLoading(true)
    setGoingList([])
    setMembersNoun(kind === 'topic' ? 'in this hangout' : 'going')
    try {
      const data = kind === 'topic'
        ? await fetchHangoutParticipants(item.id)
        : await fetchEventGoingList(item.id)
      setGoingList(data.participants ?? [])
    } catch { /* silent */ }
    finally { setGoingListLoading(false) }
  }

  // Open a hangout by id (used when the create-limit panel links to the existing one).
  async function goToHangoutById(topicId) {
    setShowCreateTopic(false)
    try {
      const data = await fetchTopicById(topicId)
      const topic = data.topic ?? data
      if (topic) setActiveTopic(topic)
    } catch { /* silent */ }
  }

  async function handleOpenGoingModal() {
    if (!activeEvent) return
    setShowGoingModal(true)
    setMembersNoun('going')
    setGoingListLoading(true)
    setGoingList([])
    try {
      const data = await fetchEventGoingList(activeEvent.id)
      setGoingList(data.participants ?? [])
    } catch { /* silent */ }
    finally { setGoingListLoading(false) }
  }

  // Return to city chat from an event
  function handleBackToCity() {
    if (activeEventIdRef.current) {
      socketRef.current?.leaveEvent(activeEventIdRef.current, sessionIdRef.current)
    }

    clearInterval(pollRef.current)
    pollFnRef.current = null

    const cid = activeChannelRef.current
    activeEventIdRef.current = null
    setActiveEventId(null)
    setActiveEvent(null)
    if (city) {
      setUrl(`/city/${cityToSlug(city)}`)
      setPageMeta(
        i18n.t('meta.cityTitle', { ns: 'common', city: localizeCityName(city) }),
        i18n.t('meta.cityDesc',  { ns: 'common', city: localizeCityName(city) }),
      )
    }

    // Restore the city feed snapshot cached when entering event mode.
    // Also replay any city WS messages that were buffered during event mode
    // (the newMessage handler buffers them instead of discarding while in event mode).
    // This gives instant UX continuity with no GET /messages call.
    const cachedFeed   = cityFeedCacheRef.current
    const cachedIds    = cityKnownIdsCacheRef.current
    const buffered     = cityMsgBufferRef.current
    if (cachedFeed.length > 0) {
      // Restore snapshot
      knownIdsRef.current = cachedIds
      // Replay buffered city messages that arrived during event mode
      const bufferedNew = buffered.filter(m => {
        const k = messageKey(m)
        if (!k || knownIdsRef.current.has(k)) return false
        knownIdsRef.current.add(k)
        return true
      })
      const restoredFeed = bufferedNew.length > 0
        ? [...cachedFeed, ...bufferedNew.map(m => toFeedItem(m, undefined, lastJoinAtRef)).filter(Boolean)]
        : cachedFeed
      setFeed(restoredFeed)
      // Restore the city reverse-scroll cursor snapshotted on event entry
      // (the event overwrote these shared refs).
      oldestMessageIdRef.current = cityCursorCacheRef.current.oldestId
      hasMoreMessagesRef.current = cityCursorCacheRef.current.hasMore
      setHasMoreMessages(cityCursorCacheRef.current.hasMore)
    } else {
      // No cache (e.g. user entered event before city feed loaded) - fetch fresh.
      knownIdsRef.current = new Set()
      setFeed([])
      oldestMessageIdRef.current = null
      hasMoreMessagesRef.current = false
      setHasMoreMessages(false)
      fetchMessages(cid, { limit: 50 }).then(data => {
        if (activeEventIdRef.current !== null || activeChannelRef.current !== cid) return
        knownIdsRef.current = new Set(data.messages.map(messageKey))
        const total = data.messages.length
        setFeed(dedupeWeather(data.messages.map((m, idx) => {
          const staggerIndex = Math.max(0, idx - (total - 8))
          const delay = staggerIndex > 0 ? `${staggerIndex * 45}ms` : undefined
          return toFeedItem(m, delay)
        })))
        oldestMessageIdRef.current = data.messages[0]?.id ?? null
        hasMoreMessagesRef.current = data.hasMore ?? false
        setHasMoreMessages(data.hasMore ?? false)
      }).catch(() => {})
    }

    // Clear cache + buffer so they don't persist across city switches
    cityFeedCacheRef.current     = []
    cityKnownIdsCacheRef.current = new Set()
    cityMsgBufferRef.current     = []

    // Tab-focus refresh only - new messages arrive via WebSocket
    const doRefresh = async () => {
      if (!activeRef.current) return
      const latest = await fetchMessages(cid, { limit: 50 })
      if (activeChannelRef.current !== cid || activeEventIdRef.current !== null) return
      const newMsgs = latest.messages.filter(m => !knownIdsRef.current.has(messageKey(m)))
      if (newMsgs.length > 0) {
        newMsgs.forEach(m => knownIdsRef.current.add(messageKey(m)))
        const items = newMsgs.map(m => toFeedItem(m, undefined, lastJoinAtRef)).filter(Boolean)
        setFeed(prev => [...prev, ...items])
        items.forEach(item => { if (item.subtype === 'join') scheduleEphemeral(item.id) })
      }
    }

    pollFnRef.current = doRefresh
  }

  // Refresh event in list after edit
  function handleEventUpdated(updatedEvent) {
    setShowEditEvent(false)
    if (!updatedEvent?.id) return
    setActiveEvent(updatedEvent)
    setEvents(prev => prev.map(e => e.id === updatedEvent.id ? updatedEvent : e))
    setMyEvents(prev => prev.map(e => e.id === updatedEvent.id ? updatedEvent : e))
  }

  // Clean up after event deletion
  function handleEventDeleted(eventId) {
    setShowEditEvent(false)
    setEvents(prev => prev.filter(e => e.id !== eventId))
    setMyEvents(prev => prev.filter(e => e.id !== eventId))
    if (activeEvent?.id === eventId) handleBackToCity()
    setSuccessToast({ msg: t('toast.eventDeleted') })
    setTimeout(() => setSuccessToast(null), 3000)
  }

  // Guard: only registered users can create events
  // Legacy name kept so existing callers don't need to change - now just
  // delegates to tryOpenCreateEvent so every entry point gets the preflight.
  function openCreateEvent() {
    tryOpenCreateEvent()
  }

  // Preflights the 1-event-per-day rule before opening the form. On limit
  // hit → show the friendly limit screen. On network error → optimistically
  // open the form (server enforces on POST and surfaces the same screen).
  //
  // `fromDrawer` = true closes the NOW drawer on open and records that the
  // user came from there (so creation can return them to it via
  // `createFromDrawer`).
  async function tryOpenCreateEvent({ fromDrawer = false } = {}) {
    if (!account) {
      setGuestGate({ reason: 'create_event' })
      return
    }
    try {
      const r = await fetchCanCreateEvent(channelId, guest?.guestId)
      if (!r.canCreate) {
        if (fromDrawer) setShowEventDrawer(false)
        setShowEventLimitReached(true)
        return
      }
    } catch {
      // Fall through - optimistic open.
    }
    if (fromDrawer) {
      setShowEventDrawer(false)
      setCreateFromDrawer(true)
    }
    setShowCreateEvent(true)
  }

  function handleTopicCreated(topic) {
    setShowCreateTopic(false)
    if (!topic?.id) return
    // Idempotent: the WS `newTopic` echo of our own creation can land before or
    // after this, so drop any existing copy by id before prepending the fresh one.
    setTopics(prev => [
      { ...topic, message_count: 0, last_activity_at: null, kind: 'topic' },
      ...prev.filter(p => String(p.id) !== String(topic.id)),
    ])
  }

  // Refresh events list after creation
  function handleEventCreated(newEvent) {
    setShowCreateEvent(false)
    setCreateFromDrawer(false)
    // Optimistic update: show the new event immediately using the POST response,
    // so the creator doesn't see a blank gap while the re-fetch is in flight.
    if (newEvent?.id) {
      setEvents(prev => [...prev, newEvent])
      setHotEventsStatus('ready')
      // Creator is auto-joined server-side - reflect that immediately in UI
      setParticipatedEvents(prev => new Set([...prev, newEvent.id]))
      setEventParticipants(prev => ({ ...prev, [newEvent.id]: 1 }))
    }
    // Confirm with server (catches any server-side pruning or ordering)
    const cid = activeChannelRef.current
    if (!cid) return
    fetchCityChallenges(cid).then(chs => { if (activeChannelRef.current === cid) setCityChallenges(chs) }).catch(() => {})
    fetchNowFeed(cid, sessionIdRef.current).then(data => {
      if (activeChannelRef.current === cid) {
        const nowItems = data.items ?? []
        const evs  = nowItems.filter(i => i.kind === 'event')
        const tops = nowItems.filter(i => i.kind === 'topic')
        setEvents(evs)
        setTopics(tops)
        setHotEventsStatus('ready')
        const counts = {}
        evs.forEach(ev => { counts[ev.id] = ev.participant_count ?? 0 })
        setEventParticipants(prev => ({ ...prev, ...counts }))
      }
    }).catch(() => {})
  }

  const typingLabel = typingText(typingUsers, sessionIdRef.current, t)

  // City composer placeholder - single brand-aligned string, no rotation.
  const cityComposerPlaceholder = t('composer.placeholderCity', { ns: 'common' })

  // Inject a new-event message when events array grows (real-time event added).
  // Only in city chat. Stays in feed permanently like a normal message.
  useEffect(() => {
    if (!activeRef.current || activeEventIdRef.current) {
      prevEventCountRef.current = events.length
      return
    }
    // Event pills no longer fan into the chat feed - they're folded
    // into the single persistent city-activity counter above the
    // messages list. We still track the count so the counter ticks
    // up in real time when a fresh event lands.
    prevEventCountRef.current = events.length
  }, [events]) // eslint-disable-line react-hooks/exhaustive-deps

  // Inject a new-challenge pill when cityChallenges grows (real-time defi
  // added). Mirrors the events injection above - only in city chat (not
  // when an event is open), dedup via prev.some, stays in feed permanently
  // like a normal message. Audience picks the locale-aware verb template.
  useEffect(() => {
    if (!activeRef.current || activeEventIdRef.current) {
      prevChallengeCountRef.current = cityChallenges.length
      return
    }
    // Challenge pills no longer fan into the chat feed - see the
    // events branch above. Count is read live by the activity pill.
    prevChallengeCountRef.current = cityChallenges.length
  }, [cityChallenges]) // eslint-disable-line react-hooks/exhaustive-deps

  // Topic / hangout pills no longer fan into the chat feed - folded
  // into the single persistent city-activity counter above the
  // messages list. The `topics` state is still kept so the counter
  // can read its length and the rest of the app (NOW feed, hangouts
  // surfaces) keeps working.

  function cityScore(ch) {
    return ((ch.eventCount ?? 0) * 10) + ((ch.topicCount ?? 0) * 5) + (ch.activeUsers * 3) + (ch.messageCount * 1)
  }

  // ── Shared city row renderer ────────────────────────────────────────────────

  function renderCityRow(ch, onClick, isActive = false) {
    const hasActivity = ch.activeUsers > 0
    const eventCount = ch.eventCount ?? 0
    const topicCount = ch.topicCount ?? 0
    const challengeCount = ch.challengeCount ?? 0
    const memberCount = ch.memberCount ?? 0
    return (
      <button
        key={ch.channelId}
        className={`city-row${isActive ? ' active' : ''}`}
        onClick={() => onClick(ch)}
      >
        <div className="city-row-top">
          <div className="city-row-left">
            <span className={`activity-dot${hasActivity ? ' live' : ''}`} />
            <CityFlag country={ch.country} />
            <span className="city-row-name">{localizeCityName(ch.city)}</span>
          </div>
          {isActive && <span className="city-row-current">{t('picker.youreHere')}</span>}
        </div>
        <div className="city-row-stats">
          {/* Challenges first - the app's headline feature */}
          {challengeCount > 0 && <span className="city-row-challenges">{t('picker.challenges', { count: challengeCount })}</span>}
          {/* Presence: ≥2 online → "X online"; <2 online → "X members" (if any); none → nothing */}
          {/* Without an account (2026-12-05): members from 5 up only, and no chat-era counts (events, messages). */}
          {ch.activeUsers >= 2
            ? <span className="city-row-users">{t('picker.online', { count: ch.activeUsers })}</span>
            : memberCount >= (account ? 1 : 5)
              ? <span className="city-row-members">{t('picker.members', { count: memberCount })}</span>
              : null}
          {account && eventCount > 0 && <span className="city-row-events">{t('picker.events', { count: eventCount })}</span>}
          {account && topicCount > 0 && <span className="city-row-topics">{t('picker.hangout', { count: topicCount })}</span>}
          {account && ch.messageCount > 0 && <span className="city-row-count">{t('picker.msgs', { count: ch.messageCount })}</span>}
        </div>
      </button>
    )
  }

  // ── Global overlays (shown regardless of app status) ──────────────────────

  if (window.location.pathname === '/delete-account') {
    return <DeleteAccountPage />
  }

  if (verifyEmailToken !== null) {
    return <VerifyEmailScreen token={verifyEmailToken} onDone={() => { window.location.assign('/trip') }} />
  }

  if (resetPasswordToken !== null) {
    return (
      <ResetPasswordScreen
        token={resetPasswordToken}
        onSuccess={(user) => {
          if (user) {
            localStorage.setItem(AUTH_FLAG_KEY, '1')
            accountRef.current = user
            setAccount(user)
            identifyUser(user.id, { account_type: 'registered' })
            setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null })
            track('user_authenticated')
          }
          setResetPasswordToken(null)
          window.history.replaceState(null, '', '/')
        }}
        onRequestNew={() => {
          setResetPasswordToken(null)
          window.history.replaceState(null, '', '/')
          setShowForgotPassword(true)
        }}
      />
    )
  }

  // ── Rehydrating (auth session check in progress) ───────────────────────────

  if (rehydrating && status === 'onboarding') {
    return (
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', height: '100dvh', background: '#FBF6F0' }}>
        <div style={{ width: 32, height: 32, border: '3px solid #EADDD0', borderTopColor: '#C24A38', borderRadius: '50%', animation: 'spin 0.7s linear infinite' }} />
      </div>
    )
  }

  // ── Onboarding ─────────────────────────────────────────────────────────────

  if ((status === 'onboarding' && entryJoin) || status === 'joining') {
    return (
      <div className="screen center">
        <div className="loading-spinner" />
        <p className="loading-text">{city ? t('joining', { city }) : t('joiningDefault')}</p>
      </div>
    )
  }

  if (status === 'onboarding') {
    if (showForgotPassword) {
      return (
        <ForgotPasswordScreen
          onBack={() => { setShowForgotPassword(false); setObShowAuth(true); setObAuthInitialTab('login') }}
        />
      )
    }

    if (obShowAuth) {
      return (
        <AuthScreen
          guestId={guest?.guestId ?? loadGuestId() ?? undefined}
          guestNickname={nickname}
          initialTab={obAuthInitialTab}
          onSuccess={(user, isSignup) => {
            localStorage.setItem(AUTH_FLAG_KEY, '1') // skip useless authMe() 401 on next boot
            accountRef.current = user // sync ref before handleJoin reads it
            setAccount(user)
            setObShowAuth(false)
            // The /join ?auth=signup handler also primed the ME-tab auth states;
            // clear them so closing the welcome lands on the city page, not back
            // on the signup screen.
            setShowAuthScreen(false)
            setShowProfileDrawer(false)
            if (isSignup) setShowAccountWelcome(true)
            identifyUser(user.id, { account_type: 'registered' })
            setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null })
            track('user_authenticated')
            handleJoin(null, null)
          }}
          onBack={() => {
            // Came from the /join landing → go back THERE, not the stories landing.
            if (cameFromJoinRef.current) {
              if (window.history.length > 1) window.history.back()
              else window.location.assign('/join')
            } else {
              setObShowAuth(false)
            }
          }}
          onForgotPassword={() => { setObShowAuth(false); setShowForgotPassword(true) }}
        />
      )
    }

    // A Launch Trip share link (hilads.live/trip?ref=…) opened by someone without an account: the Trip
    // page itself is the landing (prize, dates, players, ranking, rules), no city needed first. "Join the
    // race" signs up (the invite code is kept), then the join lands on the Trip tab (openScreenOnJoin).
    if (tripLanding && !obPickingCity) {
      return (
        <TripScreen account={null} cityName={(detectedCity && detectedCity !== 'unknown' ? detectedCity : null) ?? loadIdentity()?.city ?? null} initialSection={parseDeepLink()?.section ?? 'overview'}
          onOpenToday={() => handleJoin(null, null, { featured: true })}
          onSignUp={() => { setObAuthInitialTab('signup'); setObShowAuth(true) }}
          onOpenProfile={() => {}} />
      )
    }

    // The Today landing (new visitors on /, 2026-12-05). "See all answers" opens the photo stories here,
    // without a guest (voting, commenting: the sign-up). The city picker below opens on "change".
    const landingDailyCtx = {
      account, cityId: landingCity?.channelId ?? null, scope: 'world', here: null, cityCountry, cityName: city,
      openDaily: () => {}, openProfile: () => {}, openSpot: () => {}, openMapTheme: () => {},
      needAccount: () => { setLandingStories(null); setObAuthInitialTab('signup'); setObShowAuth(true) },
      openNotifications: () => {}, openNotification: () => {}, openRanks: () => {}, openToday: () => setLandingStories(null), openCityChat: () => {},
    }
    return (
      <>
        {todayLanding ? (landingStories ? (
          <DailyContext.Provider value={landingDailyCtx}>
            <Suspense fallback={null}>
              <StoriesScreen city={landingStories.city} photo={landingStories.photo} source="today_landing" onBack={() => setLandingStories(null)} />
            </Suspense>
            {/* Who liked a photo (the like counts in the stories). */}
            <LikesHost />
            <ReactionsHost />
          </DailyContext.Provider>
        ) : (
          <TodayLanding
            city={landingCity}
            cityStatus={landingCityStatus}
            onChangeCity={openLandingCityPicker}
            onSeeAll={(p) => {
              track('see_all_answers_clicked', { from_photo: !!p, ...campaignTags() })
              setLandingStories({ city: p?.city?.id ?? null, photo: p?.id ?? null })
            }}
          />
        )) : (
        <StoriesLanding
          cityName={city}
          cityCountry={cityCountry}
          landingChallenge={landingChallenge}
          landingState={landingState}
          detectedCity={detectedCity}
          previewLiveCount={previewLiveCount}
          previewEventCount={previewEventCount}
          previewTopicCount={previewTopicCount}
          previewChallengeCount={previewChallengeCount}
          previewChallenges={previewChallenges}
          previewTopics={previewTopics}
          previewEvents={previewEvents}
          previewTimezone={previewTimezone}
          onPrimaryCta={() => handleJoin(null, null, { featured: true })}
          onChooseCity={openLandingCityPicker}
          onChallengeRow={(ch) => { pendingChallengeRef.current = ch?.id ?? null; handleJoin(null, null, { featured: true }) }}
          onSignUp={() => { setObAuthInitialTab('signup'); setObShowAuth(true) }}
          onSignIn={() => { setObAuthInitialTab('login');  setObShowAuth(true) }}
        />
        )}

        {obPickingCity && (
          <div className="full-page">
            <div className="page-header">
              <BackButton onClick={() => setObPickingCity(false)} />
              <span className="page-title">{t('picker.title')}</span>
            </div>
            <div className="city-search-wrap">
              <input
                className="city-search-input"
                type="search"
                placeholder={t('picker.search')}
                value={citySearchQuery}
                onChange={e => setCitySearchQuery(e.target.value)}
                autoFocus
              />
            </div>
            <div className="page-body">
              {obChannelsLoading ? (
                <div className="city-skeleton">
                  {[...Array(8)].map((_, i) => (
                    <div key={i} className="city-skeleton-row">
                      <div className="city-skeleton-left">
                        <div className="skel skel-dot" />
                        <div className="skel skel-flag" />
                        <div className="skel skel-name" style={{ width: `${52 + (i * 17) % 34}%` }} />
                      </div>
                      <div className="skel skel-stat" />
                    </div>
                  ))}
                </div>
              ) : (() => {
                const found = renderCitySearchResults(r => pickFromPicker(r, c => joinCityFromOb(c.channelId, c.city, c.timezone, c.country)))
                if (found) return found
                const q = citySearchQuery.trim().toLowerCase()
                const sorted = [...obChannels]
                  .filter(ch => !q || ch.city.toLowerCase().includes(q))
                  .sort((a, b) => cityScore(b) - cityScore(a) || a.city.localeCompare(b.city))
                if (sorted.length === 0) return <div className="city-no-results">{t('picker.noResults', { query: citySearchQuery })}</div>
                if (q) {
                  return sorted.map(ch => renderCityRow(
                    ch,
                    (ch) => joinCityFromOb(ch.channelId, ch.city, ch.timezone, ch.country),
                    false
                  ))
                }
                const active = [...obChannels]
                  .filter(ch => cityScore(ch) > 0)
                  .sort((a, b) => cityScore(b) - cityScore(a) || a.city.localeCompare(b.city))
                const fillerIds = new Set(active.map(ch => ch.channelId))
                const filler = [...obChannels]
                  .filter(ch => !fillerIds.has(ch.channelId))
                  .sort((a, b) => a.channelId - b.channelId)
                const top10 = [...active, ...filler].slice(0, 10)
                const label = active.length > 0 ? t('picker.topCities') : t('picker.cities')
                return (
                  <>
                    <div className="city-list-label">{label}</div>
                    {top10.map(ch => renderCityRow(
                      ch,
                      (ch) => joinCityFromOb(ch.channelId, ch.city, ch.timezone, ch.country),
                      false
                    ))}
                  </>
                )
              })()}
            </div>
          </div>
        )}
      </>
    )
  }

  // ── Error ──────────────────────────────────────────────────────────────────

  if (status === 'error') {
    return (
      <div className="screen center">
        <p className="error-emoji" style={{ color: 'var(--muted2)' }}><Icon name="cloud-offline-outline" size={32} /></p>
        <p className="error-text">{error}</p>
        <button
          className="retry-btn"
          onClick={() => {
            locPromiseRef.current = resolveLandingCity()
            setStatus('onboarding')
            setError(null)
          }}
        >
          {t('tryAgain')}
        </button>
      </div>
    )
  }

  // ── Online users panel (shared between sidebar and mobile strip) ───────────

  function OnlineUserAvatar({ user }) {
    const [c1, c2] = avatarColors(user.nickname)
    return (
      <span
        className="online-avatar"
        title={user.isMe ? `${user.nickname} (you)` : user.nickname}
        style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}
        data-me={user.isMe ? 'true' : undefined}
      >
        {(user.nickname ?? '?')[0].toUpperCase()}
      </span>
    )
  }

  // Challenge hero (mobile city home). Combines the city's open-challenge count
  // with the viewer's rank; copy adapts to each state. English-only this phase.
  function renderCityHero(className = 'header-hero') {
    return (
      <div className={className}>
        <div className="header-hero-brand">
          <Logo variant="icon" size="lg" />
          <span className="header-brand-text">
            <span className="header-brand-name">Hilads</span>
            <span className="header-tagline">{i18n.t('firstLaunch', { ns: 'common' })}</span>
          </span>
        </div>
        <div className="header-hero-city">
          <div className="header-city-line">
            <span className="header-city-name">
              <span className="header-city-flag" aria-hidden="true">{cityFlag(cityCountry)}</span>
              <span>{localizeCityName(city)}</span>
            </span>
            <span className="header-city-sep" aria-hidden="true">·</span>
            <button
              type="button"
              className="header-city-online"
              onClick={() => { setShowPeopleDrawer(true); setViewingProfile(null) }}
              aria-label={t('header.seeWhosHere')}
            >
              <span className="online-pulse" />
              {onlineCount != null ? t('header.online', { count: onlineCount }) : t('header.liveNow')}
            </button>
            <>
              <span className="header-city-sep" aria-hidden="true">·</span>
              <button
                type="button"
                className="header-city-leaderboard"
                onClick={() => openRanks({ tab: 'players', period: 'season', scope: 'city' })}
                aria-label={
                  myCityRank
                    ? t('leaderboard.chip.ranked', { rank: myCityRank, ns: 'challenge' })
                    : t('leaderboard.chip.neutral', { ns: 'challenge' })
                }
              >
                {myCityRank === null
                  ? t('leaderboard.chip.neutral', { ns: 'challenge' })
                  : myCityRank > 99
                    ? t('leaderboard.chip.rankedOver', { ns: 'challenge' })
                    : t('leaderboard.chip.ranked', { rank: myCityRank, ns: 'challenge' })}
              </button>
            </>
          </div>
        </div>
      </div>
    )
  }

  // ── Chat ───────────────────────────────────────────────────────────────────

  // True when the active event was created by the current user (guest or registered).
  const isMyEvent = activeEvent
    ? (account
        ? activeEvent.created_by === account.id || activeEvent.guest_id === guest?.guestId
        : activeEvent.guest_id === guest?.guestId)
    : false

  // What the Daily screens, the chat's pinned challenge and its Daily cards need.
  // A notification opened (the Notifications screen, or Today's "While you were away" card): the thing itself.
  function openNotification(notif) {
    setShowNotifications(false)
    const d = notif.data ?? {}
    if (notif.type === 'daily_result') {
      // V6: yesterday's results → the ranking of that day's photos, on mine (a little confetti).
      openRanks({ tab: 'photos', period: 'yesterday', focus: 'me' })
    } else if (notif.type === 'daily_rank') {
      openRanks({ tab: 'players', period: 'season', scope: d.scope === 'world' ? 'world' : 'city' })
    } else if (notif.type === 'daily_season_ending') {
      // Scoring v2: the season's end → this season's players; its results → all time.
      openRanks({ tab: 'players', period: 'season', scope: 'world' })
    } else if (notif.type === 'daily_season_result') {
      openRanks({ tab: 'players', period: 'alltime', scope: 'world' })
    } else if (notif.type === 'daily_photo_removed') {
      // "Your photo was removed" (2026-12-21): the Photo rules.
      openPhotoRules('notification')
    } else if (notif.type === 'daily_perfect_week') {
      goToMeTab()
    } else if (notif.type === 'email_unconfirmed') {
      // "Confirm your email" (EmailNudge): the Trip tab, where the card is.
      goToTripTab()
    } else if (notif.type === 'profile_incomplete') {
      // "Finish your passport" (ProfileNudge): Profile edit.
      goToMeTab()
      setSettingsProfile({ source: 'notification', focus: null })
      setShowSettings(true)
    } else if (['daily_friend_signed_up', 'daily_friend_joined', 'daily_crew_bonus'].includes(notif.type)) {
      // The invite steps → "Bring your crew".
      goToMeTab()
      setPassportSub('invite')
    } else if (notif.type === 'daily_local_pass') {
      goToMeTab()
    } else if (notif.type === 'dm_message') {
      setHiOpen({ view: 'chats' })
    } else if (notif.type === 'event_message' || notif.type === 'event_join') {
      const ev = events.find(e => e.id === d.eventId) ?? cityEvents.find(e => e.id === d.eventId)
      if (ev) handleSelectEvent(ev)
      else setShowEventDrawer(true)
    } else if (notif.type === 'new_event') {
      const ev = events.find(e => e.id === d.eventId) ?? cityEvents.find(e => e.id === d.eventId)
      if (ev) handleSelectEvent(ev)
      else setShowEventDrawer(true)
    } else if (notif.type === 'mention') {
      // Route to the exact channel the mention happened in.
      if (d.challengeId) {
        fetchChallengeById(d.challengeId).then(x => { if (x?.challenge) setActiveChallenge(x.challenge) }).catch(() => {})
      } else if (d.eventId) {
        const ev = events.find(e => e.id === d.eventId) ?? cityEvents.find(e => e.id === d.eventId)
        if (ev) handleSelectEvent(ev); else setShowEventDrawer(true)
      } else if (d.topicId) {
        const t = (topics || []).find(tp => tp.id === d.topicId)
        if (t) setActiveTopic(t)
      } else if (d.scope === 'world' || d.channelId === 'world') {
        switchScope('world')
      }
      // city-channel mentions: closing the panel returns to the city chat.
    } else if (notif.type === 'friend_request_received') {
      setShowFriendRequests(true)
    } else if (notif.type === 'friend_request_accepted' && d.accepterUserId) {
      openProfile(d.accepterUserId, d.accepterName ?? '')
    } else if (notif.type === 'friend_added' && d.senderUserId) {
      // Legacy notifications from before the request flow shipped
      openProfile(d.senderUserId, d.senderName ?? '')
    } else if (notif.type === 'vibe_received') {
      setShowProfileDrawer(true)
    } else if (notif.type === 'profile_view') {
      // Every visitor, not the last one (2026-12-20, as the app): Profile visitors.
      if (account) { goToMeTab(); setPassportSub('visitors-notification') }
      else if (d.viewerId) openProfile(d.viewerId, d.viewerName ?? '')
    } else if ((notif.type === 'photo_comment' || notif.type === 'photo_mention') && d.proofId) {
      // A comment on a photo → its comments, on that comment (the header shows the photo).
      openPhotoComments({ proofId: d.proofId, focusCommentId: d.commentId ?? null })
    } else if (notif.type === 'daily_vote' && d.proofId) {
      // A vote on my photo → Today's photos on it (a photo of another day opens on its challenge);
      // several likes → with Who voted open (2026-12-20, as the app).
      openDaily('photos', { proofId: d.proofId, source: 'notification', voters: (notif.count ?? 1) > 1 })
    } else if ((notif.type === 'city_join' || notif.type === 'world_arrival') && (notif.count ?? 1) > 1) {
      // Several arrivals → Hi, where the newcomers row is.
      setHiOpen({ view: 'chats' })
    } else if (notif.type === 'hi_answer_like' || notif.type === 'hi_answer_reply') {
      // A like or a reply on my answer to the question of the day → the answer, in the chat where it happened
      // (its city chat when it is mine, else World, where every shared answer shows).
      const inMyCity = d.scope !== 'world' && String(d.channelId ?? '') === `city_${activeChannelRef.current}`
      goToCityChannel()
      if (!inMyCity) switchScope('world')
      if (d.messageId) setPendingScroll(d.replyId && d.scope === 'world' ? d.replyId : d.messageId)
    } else if (notif.type === 'daily_twist_completed' && d.proofId) {
      // A completion of my Local Twist → that proof in its sheet.
      openDaily('challenge', { date: d.date ?? 'today', proofId: d.proofId })
    } else if (notif.type === 'daily_twist_picked') {
      openDaily('twist')
    }
  }

  // An account made or signed in from the web play flow or the landing's email (2026-12-05): same steps as the
  // Me tab's sign-up, without leaving the screen the visitor is on.
  function completeWebAuth(user, isSignup) {
    try { localStorage.setItem(AUTH_FLAG_KEY, '1') } catch { /* private mode */ }
    accountRef.current = user
    setAccount(user)
    if (status === 'ready') arriveAsAccount(user)
    identifyUser(user.id, { account_type: 'registered' })
    setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null })
    track('user_authenticated', { via: isSignup ? 'web_play_signup' : 'web_play_login' })
  }

  const dailyCtx = {
    // The browsed city (the header's), before joining too.
    account, cityId: channelId ?? previewChannelId, scope: channelScope,
    // A guest's public id: lists that hide people I blocked (who liked a photo).
    guestId: account ? null : SELF_IDENTITY.guestId,
    // Where I am, apart from the browsed city: a guest's GPS city, else the IP guess (an
    // account's comes from the server). hereVersion bumps once GPS placed me.
    here: account ? null : geoChannelId ? { cityId: geoChannelId, gps: true } : ipChannelId ? { cityId: ipChannelId, gps: false } : null,
    hereVersion, locateHere,
    // The current city's country: prices are shown in its currency (SPEC 10.5).
    cityCountry,
    // The header's city name: World's scope toggle names it ("🇻🇳 Saigon").
    cityName: city,
    openDaily,
    openProfile: (id, name) => openProfile(id, name ?? ''),
    // A spot (or the map) from Today / a proof: the Map tab, on that spot.
    openSpot: (id) => { goToMapTab(); setMapTheme(null); setMapSpotId(id ?? null) },
    openMapTheme: (theme) => { goToMapTab(); setMapSpotId(null); setMapTheme(theme ?? null) },
    needAccount: (reason, extra = {}) => setGuestGate({ reason, ...extra }),
    // V6: the notifications (the "While you were away" card) and the Ranks tab.
    // only: the item ids to show (the card's "+3"), else everything.
    openNotifications: (only = null) => { setNotifOnly(only); setShowNotifications(true) },
    openNotification,
    openRanks: (params) => openRanks(params),
    // Ranks' empty podium places lead to Today.
    openToday: () => goToTodayTab(),
    // The city's chat (Hi), from Today's row (no longer a tab).
    openCityChat: () => { track('city_chat_opened', { source: 'today', mentions: notifCounts.badges.chat ?? 0 }); goToCityChannel() },
    // A guest plays on the web (2026-12-05): the photo picker opens in the tap, then the play flow.
    startWebPlay: (source) => { track('play_today_clicked', { surface: source, city: city ?? null, ...campaignTags() }); openPhotoPicker(); requestPlay(source) },
  }

  return (
    <DailyContext.Provider value={dailyCtx}>
    <div className="chat-layout">

      {/* Android Play Store promo - renders only on Android non-installed visitors */}
      <AppPromoBanner />
      <AppPromoInterstitial />

      <div className="screen chat">
        <header className="chat-header">
          {activeEvent ? (
            /* Event mode */
            <div className={`event-header${eventHeaderCollapsed ? ' event-header--collapsed' : ''}`}>
              <div className="event-header-top">
                <BackButton onClick={handleBackToCity} className="event-back-btn" ariaLabel={`Back to ${city}`} />
                <span className="event-header-city">{city}</span>
                <MuteButton target={`event:${activeEvent.id}`} guestId={account ? null : guest?.guestId} />
                <ShareVibeBtn
                  eventId={activeEvent.id}
                  title={activeEvent.title}
                  city={city}
                />
              </div>
              <div className="event-header-body">
                <div className="event-header-title-row">
                  <CopyTranslateText as="h1" value={activeEvent.title} className="event-header-title" />
                  {isMyEvent ? (
                    <button
                      className={`event-join-btn event-join-btn--edit${showEditPulse ? ' event-join-btn--pulse' : ''}`}
                      onClick={() => setShowEditEvent(true)}
                      onAnimationEnd={() => setShowEditPulse(false)}
                    >
                      <Icon name="create-outline" size={14} /> {t('eventHeader.edit')}
                    </button>
                  ) : (
                    <button
                      className={`event-join-btn${participatedEvents.has(activeEvent.id) ? ' event-join-btn--active' : ''}`}
                      onClick={() => handleToggleParticipation(activeEvent.id)}
                    >
                      {participatedEvents.has(activeEvent.id) ? t('eventHeader.joined') : t('eventHeader.join')}
                    </button>
                  )}
                </div>
                <span className="event-meta-label">
                  <Icon name="time-outline" size={15} />{' '}
                  {getTimeLabel(activeEvent.starts_at, cityTimezone || 'UTC', { withDate: !(activeEvent.recurrence_label || activeEvent.series_id) })}
                  {activeEvent.ends_at ? ` – ${formatTime(activeEvent.ends_at, cityTimezone || 'UTC')}` : ''}
                  {` · ${t('eventHeader.here', { count: eventPresence[activeEvent.id] ?? 0 })} · `}
                  <button className="going-count-btn" onClick={handleOpenGoingModal}>
                    {t('eventHeader.going', { count: eventParticipants[activeEvent.id] ?? 0 })}
                  </button>
                </span>
                {(() => {
                  const loc = getEventLocation(activeEvent)
                  const url = getEventMapsUrl(activeEvent)
                  if (url) return (
                    <a href={url} target="_blank" rel="noopener noreferrer" className="event-location">
                      <Icon name="location-outline" size={15} /> {loc}
                    </a>
                  )
                  return <span className="event-location event-location--muted"><Icon name="location-outline" size={15} /> {loc ?? t('eventHeader.locationPending')}</span>
                })()}
                {activeEvent.host_nickname && !isMyEvent && (
                  <span className="event-host"><Icon name="person-outline" size={15} /> {t('eventHeader.hostedBy', { name: activeEvent.host_nickname })}</span>
                )}
              </div>
            </div>
          ) : (
            /* City mode */
            <>
              {/* ── Desktop layout - unchanged, hidden on mobile ── */}
              <div className="header-desktop-layout">
                <div className="header-desktop-zone header-desktop-zone--left">
                  <div className="header-desktop-left">
                    <button className="change-city-btn" onClick={openCityPicker} title={t('header.switchCity')}>
                      <Icon name="globe-outline" size={15} /> <span className="city-btn-name">{city || '…'}</span> <span className="city-btn-arrow"><Icon name="chevron-down" size={12} /></span>
                    </button>
                  </div>
                </div>
                <div className="header-desktop-zone header-desktop-zone--center">
                  {renderCityHero('header-hero header-hero--desktop')}
                </div>
                <div className="header-desktop-zone header-desktop-zone--right">
                  <div className="header-desktop-right">
                    <div className="header-desktop-actions">
                      {account && <BellButton variant="desktop" onClick={() => setShowNotifications(true)} label={t('header.notifications')} />}
                      {city && (
                        <button
                          className="header-icon-btn"
                          onClick={() => share(composeCityShare(city))}
                          title={t('header.shareCity')}
                          aria-label={t('header.shareCity')}
                        >
                          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.1" strokeLinecap="round" strokeLinejoin="round">
                            <circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/>
                            <line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>
                          </svg>
                        </button>
                      )}
                      <MuteButton variant="desktop" target={channelScope === 'world' ? 'world' : channelId ? `city_${channelId}` : null} guestId={account ? null : guest?.guestId} />
                      <HiButton variant="desktop" onClick={openHi} />
                    </div>
                    <span className="you-badge"><Icon name="person-outline" size={13} /> {activeNickname}</span>
                  </div>
                </div>
              </div>

              {/* ── Mobile layout - new 3-section design, hidden on desktop ── */}
              <div className="header-new">

                {/* The app's Chat header (W3, chat.html): "Chat", share the
                    city, private messages; then the City / World switch.
                    Tapping the active city changes city; unread counts on the
                    other side. */}
                <div className="chat-top chat-top--art">
                  {/* A screen of the city since the UX audit (opened from Today): back returns there. */}
                  <BackButton onClick={goToTodayTab} />
                  {/* The title is a speech bubble (owner, 2026-12-21, as the app): teal with the globe for the World,
                      the city's colour with its flag and a hello in its language for a city. */}
                  {(() => {
                    const cityLabel = city ? shortCityName(typeof city === 'string' ? city : city.name) : ''
                    return channelScope === 'world'
                      ? <WorldBubble label={t('hi.titleWorld', { ns: 'chat' })} />
                      : <CityBubble label={t('hi.title', { ns: 'chat', city: cityLabel })} country={cityCountry} text={cityGreeting(cityCountry, cityLabel)} />
                  })()}
                  <span className="hi-grow" />
                  {city && (
                    <button type="button" className="v3-round chat-top-share" onClick={() => share(composeCityShare(city))} aria-label={t('shareCity', { ns: 'chat' })}>
                      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="M4 12v7a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7" /><polyline points="16 6 12 2 8 6" /><line x1="12" y1="2" x2="12" y2="15" />
                      </svg>
                    </button>
                  )}
                  <MuteButton target={channelScope === 'world' ? 'world' : channelId ? `city_${channelId}` : null} guestId={account ? null : guest?.guestId} />
                  <HiButton onClick={openHi} />
                </div>
                <div className="ts-under">
                  {channelScope === 'world' ? <HelloLine /> : <p className="ts-city-line">{t('hi.cityLine', { ns: 'chat' })}</p>}
                  <p className="tab-subtitle">{(() => {
                      const h = hiCounts[channelScope === 'world' ? 'world' : 'city'] || {}
                      const line = [
                        h.here > 0 ? t('hi.here', { ns: 'chat', count: h.here }) : null,
                        h.members > 0 ? t('hi.members', { ns: 'chat', count: h.members }) : null,
                        // No "· N cities" (2026-12-02 critique): it wrapped the World line; the members screen keeps them.
                      ].filter(Boolean).join(' · ')
                      if (!line) return t('subtitles.hi', { ns: 'common' })
                      // The members line opens Members (a full screen): faces + chevron make it visibly tappable.
                      return (
                        <button type="button" className="hi-members-line" aria-label={t('hi.openMembers', { ns: 'members' })}
                                onClick={() => setHiOpen({ view: 'people', scope: channelScope === 'world' ? 'world' : 'city' })}>
                          {!!h.avatars?.length && (
                            <span className="hi-faces" aria-hidden="true">{h.avatars.slice(0, 3).map((f, i) => f.photo
                              ? <img key={i} className="mb-avatar" src={thumbUrl(f.photo) ?? f.photo} alt="" width={20} height={20} style={{ width: 20, height: 20 }} />
                              : <span key={i} className="mb-avatar mb-avatar--initial" style={{ width: 20, height: 20, fontSize: 9, background: 'var(--primary)' }}>{(f.name || '?').charAt(0).toUpperCase()}</span>)}</span>
                          )}
                          <span>{line}</span>
                          <Icon name="chevron-forward" size={14} />
                        </button>
                      )
                    })()}</p>
                </div>
                {city && (
                  <div className="chat-scope" role="tablist">
                    <button type="button" role="tab" aria-selected={channelScope === 'city'}
                            className={`chat-scope-btn${channelScope === 'city' ? ' chat-scope-btn--on' : ''}`}
                            onClick={() => (channelScope === 'world' ? switchScope('city') : openCityPicker())}>
                      <CityFlag country={cityCountry} />
                      <span className="chat-scope-label">{shortCityName(city)}</span>
                      {/* Chosen: tapping it again changes city. */}
                      {channelScope === 'city' && <Icon name="chevron-down" size={16} />}
                      {channelScope === 'world' && cityUnread > 0 && <span className="chat-scope-badge">{cityUnread > 99 ? '99+' : cityUnread}</span>}
                    </button>
                    <button type="button" role="tab" aria-selected={channelScope === 'world'}
                            className={`chat-scope-btn${channelScope === 'world' ? ' chat-scope-btn--on' : ''}`}
                            onClick={() => switchScope('world')}>
                      <Icon name="globe-outline" size={17} />
                      <span className="chat-scope-label">{t('world.tab')}</span>
                      {channelScope === 'city' && worldUnread > 0 && <span className="chat-scope-badge">{worldUnread > 99 ? '99+' : worldUnread}</span>}
                    </button>
                  </div>
                )}

              </div>
            </>
          )}
        </header>

        {/* ── The app's Chat (W3, SPEC 9.6): the people row (only above the
            threshold; World shows its arrivals from 3 on), then today's Daily
            Challenge pinned in both scopes. ── */}
        {/* The city's next plan in one row ("+N more" opens the plans list); Hi is a pure chat (no pin, no pills). */}
        {city && !activeEvent && channelScope === 'city' && channelId && (
          <NextPlanRow channelId={channelId} guestId={guest?.guestId ?? null} sessionId={sessionIdRef.current} onNeedAccount={account ? null : () => setGuestGate({ reason: 'join_plan' })}
                       onOpen={(id) => fetchEventById(id).then(d => { if (d?.event) handleSelectEvent(d.event) }).catch(() => {})}
                       onAll={goToEventsTab} />
        )}

        {awayFromLatest && !activeEvent && (
          <ScrollToLatest count={0} onClick={() => { const c = messagesContainerRef.current; if (c) c.scrollTo({ top: c.scrollHeight, behavior: 'smooth' }) }} />
        )}
        <div className="messages" ref={messagesContainerRef}>
          {loadingOlder && (
            <div className="messages-load-older">
              <span className="messages-load-older-spinner" />
            </div>
          )}
          {!hasMoreMessages && !loadingOlder && feed.length > 0 && (
            <div className="messages-beginning">{t('chatEmpty.beginning')}</div>
          )}
          {feed.length === 0 && (
            <div className="empty">
              <p className="empty-icon" style={{ color: 'var(--primary-text)' }}><Icon name={activeEvent ? 'chatbubbles-outline' : 'flame-outline'} size={32} /></p>
              <p className="empty-title">
                {activeEvent ? `${activeEvent.title}` : t('chatEmpty.arriving')}
              </p>
              <p className="empty-sub">
                {activeEvent
                  ? t('chatEmpty.firstChat')
                  : t('chatEmpty.firstHi')
                }
              </p>
            </div>
          )}
          {viewFeed.map((item, i) => {
            // Deleted messages disappear from city and World (no "Message deleted"
            // placeholder; private conversations keep it).
            if (item.deletedAt && !activeEvent) return null
            if (item.type === 'hi_question') {
              // Only today's (the newest) question is a card; earlier days' are not shown.
              if (item.id !== feed.findLast(f => f.type === 'hi_question')?.id) return null
              return <QuestionCard key={item.id} item={{ ...item, content: questionText(item) }} world={channelScope === 'world'} country={cityCountry}
                                   onAnswer={() => replyToQuestion(item, 'question_card')}
                                   onSeen={() => questionSeen(item.id, channelScope === 'world' ? 'world_chat' : 'city_chat', account ? null : guest?.guestId)} />
            }
            if (item.type === 'winner_news') {
              return <WinnerNewsLine key={item.id} item={item}
                                     onProfile={(id, nick) => { track('winner_news_profile', { kind: item.payload?.kind }); openProfile(id, nick, 'winner_news') }}
                                     onPhoto={(proofId) => { track('winner_news_photo', {}); openDaily('photos', { proofId, source: 'winner_news' }) }}
                                     onToday={() => { track('winner_news_today', {}); goToTodayTab() }} />
            }
            if (item.type === 'plan_line') {
              // The same person's same plan announced again right after (2026-12-02 critique): one line, the newest.
              // The next newer row actually drawn: past joins and earlier days' questions are not.
              const newestQ = feed.findLast(f => f.type === 'hi_question')?.id
              const nx = viewFeed.slice(i + 1).find(f => !(f.type === 'hi_question' && f.id !== newestQ) && !(f.type === 'system' && f.event === 'join'))
              if (nx?.type === 'plan_line' && nx.nickname === item.nickname && (nx.payload?.title ?? nx.content) === (item.payload?.title ?? item.content)) return null
              return <PlanLine key={item.id} item={item} onOpen={(id) => fetchEventById(id).then(d => { if (d?.event) handleSelectEvent(d.event) }).catch(() => {})} />
            }
            if (item.type === 'daily') {
              return <DailyFeedCard key={item.id} item={item} t={t} onOpen={(params) => openDaily('challenge', { source: 'chat', ...params })} />
            }
            if (item.type === 'world_system') {
              const p = item.payload || {}
              const nick = item.nickname || p.nickname || ''
              const text = item.subtype === 'challenge_created'
                ? t('world.sys.challengeCreated', { nickname: nick, cityA: p.city_a || '', cityB: p.city_b || '' })
                : item.subtype === 'new_user'
                  ? t('world.sys.newUser', { nickname: nick, city: p.city || '' })
                  : t('world.sys.challengeWon', { nickname: nick, city: p.city || '', challenge: p.challenge || '' })
              const wonId = item.subtype === 'challenge_won' ? (p.challenge_id || null) : null
              return (
                <div
                  key={item.id}
                  className={`feed-world-sys${wonId ? ' feed-world-sys--tappable' : ''}`}
                  onClick={wonId ? () => openWonChallenge(wonId) : undefined}
                  role={wonId ? 'button' : undefined}
                  tabIndex={wonId ? 0 : undefined}
                  onKeyDown={wonId ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openWonChallenge(wonId) } } : undefined}
                >
                  {text}
                  {item.createdAt && <span className="feed-join-time">{formatMsgTime(item.createdAt)}</span>}
                </div>
              )
            }
            if (item.type === 'activity') {
              if (item.subtype === 'weather') return null
              // Arrivals render in the ArrivalsBar / ArrivalsSheet, not inline.
              if (item.subtype === 'join') return null
              const isClickable = item.subtype === 'join' && (item.userId || item.guestId)
              return (
                <div
                  key={item.id}
                  className={item.subtype === 'join'
                    ? `feed-join${fadingIds.has(item.id) ? ' feed-join--exit' : ''}${isClickable ? ' feed-join--clickable' : ''}`
                    : `feed-activity${fadingIds.has(item.id) ? ' feed-activity--exit' : ''}`}
                  onClick={isClickable ? () => {
                    if (item.userId) {
                      openProfile(item.userId, item.nickname ?? '')
                    } else {
                      setGuestProfile({ guestId: item.guestId, nickname: item.nickname ?? '' })
                    }
                  } : undefined}
                >
                  {item.subtype === 'join' && item.joinVariant != null
                    ? t(`feedJoin.${item.joinVariant}`, { name: item.nickname })
                    : item.subtype === 'crowd' && item.variant != null
                      ? t(`ambient.${item.variant}`)
                      : item.text}
                  {item.createdAt && <span className="feed-join-time">{formatMsgTime(item.createdAt)}</span>}
                </div>
              )
            }

            if (item.type === 'welcome') {
              return (
                <div key={item.id} className="feed-welcome">
                  <div className="feed-welcome-header">
                    <span className="feed-welcome-city">{t('welcome.live', { city: localizeCityName(item.city) })}</span>
                    <button
                      className="feed-welcome-dismiss"
                      onClick={() => setFeed(prev => prev.filter(f => f.id !== item.id))}
                      aria-label={t('welcome.dismiss')}
                    >×</button>
                  </div>
                  <p className="feed-welcome-body">{t('welcome.body')}</p>
                  <div className="feed-welcome-actions">
                    <button
                      className="feed-welcome-btn feed-welcome-btn--primary"
                      onClick={() => {
                        setFeed(prev => prev.filter(f => f.id !== item.id))
                        chatInputRef.current?.focus()
                      }}
                    >{t('welcome.sayHi')}</button>
                    <button
                      className="feed-welcome-btn feed-welcome-btn--secondary"
                      onClick={() => {
                        setFeed(prev => prev.filter(f => f.id !== item.id))
                        share(composeCityShare(item.city))
                      }}
                    >{t('welcome.invite')}</button>
                  </div>
                </div>
              )
            }

            if (item.type === 'owner-prompt') {
              return (
                <div key={item.id} className="feed-owner-prompt">
                  <div className="feed-owner-prompt-body">
                    <span className="feed-owner-prompt-text">{t('ownerPrompt.text')}</span>
                    <span className="feed-owner-prompt-sub">{t('ownerPrompt.sub')}</span>
                  </div>
                  <button
                    className="feed-owner-prompt-btn"
                    onClick={() => setShowEditEvent(true)}
                  >
                    {t('ownerPrompt.edit')}
                  </button>
                </div>
              )
            }

            if (item.type === 'event') {
              const ev = events.find(e => e.id === item.eventId) ?? cityEvents.find(e => e.id === item.eventId)
              return (
                <div key={item.id} className={`feed-prompt${fadingIds.has(item.id) ? ' feed-prompt--exit' : ''}`}>
                  <Icon name="calendar-outline" size={18} style={{ color: 'var(--primary-text)' }} />
                  <span className="feed-prompt-text">{item.title ? t('feedNew.event', { title: item.title }) : item.text}</span>
                  <button className="feed-prompt-btn" onClick={() => ev && handleSelectEvent(ev)}>{t('feedNew.join')}</button>
                </div>
              )
            }

            // Challenge feed item - parallel shape to events. The text key
            // varies by mode (international stands apart) then by audience
            // (locals vs travelers) for Local rows. Tapping "Voir →" opens
            // the ChallengeChatPage via setActiveChallenge.
            if (item.type === 'challenge') {
              const challenge = cityChallenges.find(c => c.id === item.challengeId)
              const isIntl    = item.mode === 'international'
              const textKey   = isIntl
                ? 'feedNew.challengeInternational'
                : item.audience === 'explorers' ? 'feedNew.challengeExplorers' : 'feedNew.challengeLocals'
              // PR19 - origin → target flag pair for the international
              // banner. Falls back to 🌍 when target country is null
              // ("anywhere"). Local rows ignore these - i18next no-ops
              // missing tokens.
              const fromFlag = isIntl ? (countryToFlag(item.country) || '🌐') : ''
              const toFlag   = isIntl ? (countryToFlag(item.targetCountry) || '🌍') : ''
              // (Commit 1) Status sub-pill removed with max_participants.
              // Commit 2 brings it back with 1:1 semantics.
              return (
                <div key={item.id} className={`feed-prompt feed-prompt--challenge${fadingIds.has(item.id) ? ' feed-prompt--exit' : ''}`}>
                  <Icon name="flame-outline" size={18} style={{ color: 'var(--primary-text)' }} />
                  <span className="feed-prompt-text">
                    {t(textKey, {
                      name:  item.nickname,
                      title: item.title,
                      fromFlag,
                      toFlag,
                    })}
                  </span>
                  <button
                    className="feed-prompt-btn"
                    onClick={() => challenge && setActiveChallenge(challenge)}
                  >
                    {t('feedNew.challengeCta')}
                  </button>
                </div>
              )
            }

            // Validated-challenge celebration - fires when the owner flips
            // the challenge to validated. Independent pill from the original
            // creation one (both stay visible in the timeline). Same Voir →
            // CTA so users can land on the archived chat.
            if (item.type === 'challenge_validated') {
              const challenge = cityChallenges.find(c => c.id === item.challengeId)
              return (
                <div key={item.id} className={`feed-prompt feed-prompt--challenge-validated${fadingIds.has(item.id) ? ' feed-prompt--exit' : ''}`}>
                  <Icon name="trophy-outline" size={18} style={{ color: 'var(--local-text)' }} />
                  <span className="feed-prompt-text">{t('feedNew.challengeValidated', { name: item.nickname, title: item.title })}</span>
                  <button
                    className="feed-prompt-btn"
                    onClick={() => challenge && setActiveChallenge(challenge)}
                  >
                    {t('feedNew.challengeCta')}
                  </button>
                </div>
              )
            }

            if (item.type === 'topic') {
              const topic = topics.find(tp => tp.id === item.topicId)
              if (!topic) return null
              const mc = topic.message_count ?? 0
              const repliesText = mc > 0 ? ` · ${t('feedNew.replies', { count: mc })}` : ''
              return (
                <div key={item.id} className={`feed-prompt feed-prompt--topic${fadingIds.has(item.id) ? ' feed-prompt--exit' : ''}`}>
                  <Icon name="hand-left-outline" size={18} style={{ color: 'var(--primary-text)' }} />
                  <span className="feed-prompt-text">{topic.title}{repliesText}</span>
                  <button
                    className="feed-prompt-btn feed-prompt-btn--topic"
                    onClick={() => openHangout(topic)}
                  >{t('feedNew.join')}</button>
                </div>
              )
            }

            if (item.type === 'prompt') {
              const promptTk = {
                explore:           { text: t('prompt.exploreText'),       cta: t('prompt.exploreCta') },
                photo:             { text: t('prompt.photoText'),         cta: t('prompt.shoot') },
                'create-event':    { text: t('prompt.createEventText'),    cta: t('prompt.createEventCta') },
                install:           { text: t('prompt.installText'),       cta: installPrompt.canUseNativePrompt ? t('prompt.installAdd') : t('prompt.installHow') },
              }[item.subtype]
              return (
                <div key={item.id} className={`feed-prompt${fadingIds.has(item.id) ? ' feed-prompt--exit' : ''}`}>
                  <span className="feed-prompt-text">{promptTk ? promptTk.text : item.text}</span>
                  <button className="feed-prompt-btn" onClick={() => handlePromptCta(item)}>{promptTk ? promptTk.cta : item.cta}</button>
                </div>
              )
            }

            // Match by userId too: a registered user's own messages carry a
            // guest_id from a PRIOR session that no longer equals the current
            // one, so a guestId-only check mis-flags them as someone else's
            // (left-aligned, no own-flag). userId is stable across sessions.
            const isMine = (!!item.guestId && item.guestId === guest?.guestId)
                        || (!!item.userId && item.userId === account?.id)
            const prevItem = viewFeed[i - 1]
            const nextItem = viewFeed[i + 1]
            // group consecutive messages/images from the same sender (a reply under a shared answer never groups)
            const isGrouped = prevItem?.guestId === item.guestId && prevItem?.type !== 'activity' && !item._thread && !prevItem?._thread
            // Hi questions shared in World (2026-12-20): the World card of a city answer; my own answer in the city chat.
            const hiCard = item.hiAnswer && channelScope === 'world' && !activeEvent
            const heart = item.reactions?.find(r => r.emoji === '❤️')
            const threadCount = item.hiAnswer ? Math.max(item.hiAnswer.replies ?? 0, feed.filter(f => f.threadOf === item.id).length) : 0
            // The time once, under the last bubble of a run (2026-12-02 critique): one person's messages with no pause
            // of 5 minutes or more; the time alone (formatClock), the date separators carry the day.
            const showTime = !nextItem || nextItem.guestId !== item.guestId || !['text', 'image'].includes(nextItem.type ?? '')
              || tsToMs(nextItem.createdAt) - tsToMs(item.createdAt) >= 5 * 60_000
            // Show a date separator above the first message of a new day.
            // Anchor to the nearest OLDER item that actually carries a
            // timestamp: interleaved system/activity rows can lack one, and
            // msgIsSameDay returns true when a side is absent - which suppressed
            // the separator and made a new-day message render under the
            // PREVIOUS day's header (e.g. a Jul 13 message shown under "Jul 9").
            let prevDated = null
            for (let j = i - 1; j >= 0; j--) { if (tsToMs(viewFeed[j].createdAt) > 0) { prevDated = viewFeed[j]; break } }
            const dateLabel = !item._thread && tsToMs(item.createdAt) > 0 && (!prevDated || !msgIsSameDay(item.createdAt, prevDated.createdAt))
              ? formatMsgDateLabel(item.createdAt) : null
            const [c1, c2] = avatarColors(item.nickname)

            return (
              <div key={item.id} ref={el => { if (el) msgRefsMap.current.set(item.id, el); else msgRefsMap.current.delete(item.id) }}>
                {dateLabel && (
                  <div className="date-sep">
                    <span className="date-sep-label">{dateLabel}</span>
                  </div>
                )}
                <div
                  className={['message', isMine ? 'mine' : '', isGrouped ? 'grouped' : '', item._thread ? 'msg-thread' : '', 'animate', highlightedMsgId === item.id ? 'msg-highlight' : ''].filter(Boolean).join(' ')}
                  style={item.staggerDelay ? { animationDelay: item.staggerDelay } : undefined}
                >
                  {/* The author line shows on the first message of every run,
                      including your OWN - you want to see your nickname on your
                      messages (in both World and city). Own headers align right
                      via msg-meta--mine. */}
                  {!isGrouped && (
                    <div
                      className={`msg-meta${isMine ? ' msg-meta--mine' : ''}${(item.userId || item.guestId) ? ' msg-meta--tappable' : ''}`}
                      onClick={
                        item.userId    ? () => openProfile(item.userId, item.nickname, (item.hiAnswer || item._thread || item.threadOf || (item.replyTo && questionIds.has(item.replyTo.id))) ? 'hi_answer' : null)
                        : item.guestId ? () => setGuestProfile({ guestId: item.guestId, nickname: item.nickname ?? '' })
                        : undefined
                      }
                      title={item.userId ? `View ${item.nickname}'s profile` : (item.guestId ? `View ${item.nickname}` : undefined)}
                    >
                      {(() => {
                        // Own messages aren't badge-enriched (that's for other
                        // authors), so fall back to the account's own photo.
                        // /auth/me returns profile_photo_url (full); thumbUrl()
                        // derives the small thumbnail from it.
                        const avatarThumb = item.thumbAvatarUrl || (isMine ? account?.profile_photo_url : null)
                        return avatarThumb ? (
                          <img className="msg-avatar msg-avatar--photo" src={thumbUrl(avatarThumb)} alt={item.nickname ?? ''} loading="lazy" />
                        ) : (
                          <span
                            className="msg-avatar"
                            style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}
                          >
                            {(item.nickname ?? '?')[0].toUpperCase()}
                          </span>
                        )
                      })()}
                      <span className="msg-author" style={{ color: c1 }}>{item.nickname}</span>
                      {channelScope === 'world'
                        ? (() => { const cc = item.country || (isMine ? cityCountry : null); return cc ? <span className="msg-flag">{cityFlag(cc)}</span> : null })()
                        : (() => { const m = item.mode || (isMine ? account?.mode : null) || 'exploring'; return MODE_META[m] ? <span className={`msg-mode msg-mode--${m}`}><Icon name={MODE_META[m].icon} size={11} /> {t(`mode.${m}.label`, { ns: 'common' })}</span> : null; })()}
                      {item.contextBadge?.key === 'host' && (
                        <span className="badge-pill badge-pill--host">{badgeLabel(item.contextBadge.key)}</span>
                      )}
                      {/* Daily Challenge Local Pass of this city (city chats only). */}
                      {channelScope !== 'world' && item.localPass && (
                        <span className="feed-daily-pass" title={t('daily.localPass')}>
                          {/* The Local Pass tier's short word (2026-12-03, as the app), with the award icon. */}
                          <Icon name={item.localPassTier ? 'ribbon' : 'ticket-outline'} size={11} />
                          {item.localPassTier ? i18n.t(`pp.passport.levels.tier.${['stamped', 'regular', 'insider', 'expert', 'icon'][item.localPassTier - 1]}`, { ns: 'profile' }) : null}
                        </span>
                      )}
                    </div>
                  )}
                  <div
                    className={`msg-bubble-wrap ${isMine ? 'mine' : ''} ${isGrouped && !isMine ? 'grouped' : ''}`}
                    onClick={e => {
                      if (item.type === 'system' || item.type === 'event' || item.type === 'topic') return
                      if (item.deletedAt) return  // tombstone has no actions
                      const rect = e.currentTarget.getBoundingClientRect()
                      setActionBubble({ msg: item, x: rect.left, y: rect.top, isMine })
                    }}
                  >
                    {item.deletedAt ? (
                      <div className="msg-content msg-content--deleted">
                        <span className="msg-text">{t('messageDeleted', { ns: 'chat', defaultValue: 'Message deleted' })}</span>
                      </div>
                    ) : item.type === 'image' ? (
                      <ThumbImg
                        src={item.imageUrl}
                        className="msg-image"
                        alt="shared image"
                        onClick={() => { setLightboxUrl(item.imageUrl); setLightboxMsg(isMine ? null : item) }}
                      />
                    ) : item.content?.startsWith('📍') ? (
                      (() => {
                        const parts = item.content.split('\n')
                        const line1 = parts[0] ?? ''
                        let lat, lng, addr
                        if (parts.length >= 3) {
                          const coordParts = (parts[1] ?? '').split(',')
                          lat = parseFloat(coordParts[0] ?? '')
                          lng = parseFloat(coordParts[1] ?? '')
                          if (isNaN(lat) || isNaN(lng) || coordParts.length !== 2) { lat = undefined; lng = undefined }
                          addr = lat !== undefined ? parts.slice(2).join('\n') : parts.slice(1).join('\n')
                        } else {
                          addr = parts.slice(1).join('\n')
                        }
                        const hasCoords = lat !== undefined && lng !== undefined
                        const mapsUrl = hasCoords ? osmPointUrl(lat, lng) : null
                        return (
                          <div
                            className={`loc-bubble${isMine ? ' loc-bubble--me' : ''}${hasCoords ? ' loc-bubble--tappable' : ''}`}
                            onClick={mapsUrl ? () => window.open(mapsUrl, '_blank', 'noopener') : undefined}
                          >
                            <span className="loc-bubble-icon"><Icon name="location" size={22} /></span>
                            <div className="loc-bubble-body">
                              <span className="loc-bubble-place">{line1.replace('📍 ', '')}</span>
                              {addr && <span className="loc-bubble-addr">{addr}</span>}
                              {hasCoords && <span className="loc-bubble-tap">{i18n.t('tapToOpenMaps', { ns: 'common' })}</span>}
                            </div>
                          </div>
                        )
                      })()
                    ) : (
                      <div className="msg-content">
                        {/* The tag once per run (2026-12-02 critique): not again on the next answer from the same person. */}
                        {hiCard && (
                          <div className="msg-hi-card-head">
                            <span className="msg-question-tag msg-hi-card-label"><Icon name="help-circle-outline" size={14} /> {t('hi.cardLabel', { ns: 'chat', city: item.hiAnswer.city ?? '' })}</span>
                            <span className="msg-hi-card-question">{item.hiAnswer.questionI18n?.[i18n.language] ?? item.hiAnswer.question}</span>
                          </div>
                        )}
                        {!hiCard && item.replyTo && questionIds.has(item.replyTo.id) && !(isGrouped && prevItem?.replyTo && questionIds.has(prevItem.replyTo.id)) && (
                          // A reply to the question of the day: a one-line tag, not the question again (critique fix 3).
                          <button type="button" className="msg-question-tag" onClick={(e) => { e.stopPropagation(); scrollToMessage(item.replyTo.id) }}>
                            <Icon name="help-circle-outline" size={14} /> {t('hi.question', { ns: 'chat' })}
                          </button>
                        )}
                        {item.replyTo && !questionIds.has(item.replyTo.id) && !hiCard && !item._thread && (
                          <div
                            className={`msg-reply-quote${item.replyTo.id ? ' msg-reply-quote--tappable' : ''}`}
                            onClick={item.replyTo.id ? (e) => { e.stopPropagation(); scrollToMessage(item.replyTo.id) } : undefined}
                          >
                            <span className="msg-reply-quote-name">{item.replyTo.nickname}</span>
                            <span className="msg-reply-quote-text">
                              {item.replyTo.type === 'image' ? <><Icon name="camera-outline" size={13} /> Photo</> : (item.replyTo.content || 'Original message unavailable')}
                            </span>
                          </div>
                        )}
                        {(() => {
                          // Shared internal link (challenge / Hi plan / Hi now /
                          // leaderboard) → hide the raw URL, show a fun CTA. Else
                          // keep the normal text + link-preview card.
                          const shared = parseSharedHiladsLink(item.content)
                          const textItem = shared ? { ...item, content: (item.content ?? '').replace(shared.url, '').trimEnd() } : item
                          const u = shared ? null : extractFirstUrl(item.content)
                          return (
                            <>
                              <span className="msg-text">
                                {renderMessageContent(textItem)}
                                {item.editedAt && (
                                  <span className="msg-edited-tag">{` ${t('edited', { ns: 'chat', defaultValue: 'edited' })}`}</span>
                                )}
                              </span>
                              {/* A question-of-the-day answer (city chat, or the World card): "Translate" under it. */}
                              {(hiCard || (item.replyTo && questionIds.has(item.replyTo.id))) && (
                                <TranslateLink text={(textItem.content ?? '').replace(/@[A-Za-z0-9_]{1,30}/g, ' ')} mine={isMine} place="answer" messageId={textItem.id} hiAnswer />
                              )}
                              {shared ? (() => {
                                const isCampaign = shared.kind === 'challenge' && shared.campaign
                                const pill = isCampaign
                                  ? (shared.scope === 'global' ? 'All cities' : shared.scope === 'world' ? 'World' : null)
                                  : null
                                return (
                                  <>
                                    {pill && <span className="campaign-scope-pill"><Icon name="globe-outline" size={12} /> {pill}</span>}
                                    <a
                                      className={`shared-link-cta${isCampaign ? ' shared-link-cta--campaign' : ''}`}
                                      href={shared.url}
                                      onClick={(e) => { e.preventDefault(); e.stopPropagation(); openSharedLink(shared) }}
                                    >
                                      {isCampaign
                                        ? '+ Double scoring points · Take the challenge'
                                        : t(`shareCta.${shared.kind}`, { ns: 'common' })}
                                    </a>
                                  </>
                                )
                              })() : (u ? <LinkPreviewCard url={u} /> : null)}
                            </>
                          )
                        })()}
                      </div>
                    )}
                  </div>
                  {hiCard ? (
                    <div className={`msg-hi-card-foot${isMine ? ' msg-hi-card-foot--mine' : ''}`}>
                      <HiHeart className={`msg-hi-card-action${heart?.self ? ' is-on' : ''}`} onClick={() => reactChannelMsg(item.id, '❤️')}
                              onOpenList={(item.reactions?.length ?? 0) > 0 ? () => openReactions({ kind: 'chat', messageId: item.id, place: 'hi_answer', from: 'heart' }) : null}
                              aria-label={t('hi.likeA11y', { ns: 'chat', count: heart?.count ?? 0 })}>
                        <Icon name={heart?.self ? 'heart' : 'heart-outline'} size={17} />{(heart?.count ?? 0) > 0 && <span>{heart.count}</span>}
                      </HiHeart>
                      {hiReactLine(item.hiAnswer, t) && <span className="msg-hi-card-action">{hiReactLine(item.hiAnswer, t)}</span>}
                      <button type="button" className="msg-hi-card-action"
                              onClick={() => { setReplyingTo({ id: item.id, nickname: item.nickname, content: item.content ?? '', type: 'text' }); chatInputRef.current?.focus() }}>
                        <Icon name="chatbubble-outline" size={15} /><span>{threadCount > 0 ? t('hi.replyCount', { ns: 'chat', count: threadCount }) : t('hi.reply', { ns: 'chat' })}</span>
                      </button>
                    </div>
                  ) : (
                    <ReactionPills reactions={item.reactions} isMine={isMine} onToggle={emoji => reactChannelMsg(item.id, emoji)}
                                   onOpenList={() => openReactions({ kind: 'chat', messageId: item.id, place: item.hiAnswer ? 'hi_answer' : activeEvent ? 'chat' : channelScope === 'world' ? 'world' : 'city', from: 'pill' })} />
                  )}
                  {!hiCard && !item.deletedAt && hiReactLine(item.hiAnswer, t) && (
                    <div className={`msg-hi-card-foot${isMine ? ' msg-hi-card-foot--mine' : ''}`}><span className="msg-hi-card-action">{hiReactLine(item.hiAnswer, t)}</span></div>
                  )}
                  {item.hiAnswer && isMine && channelScope === 'city' && !activeEvent && !item.deletedAt && (
                    <button type="button" className="msg-hi-shared-line"
                            onClick={() => { setPendingScroll(item.id); switchScope('world'); track('hi_shared_line_opened', { platform_surface: 'web' }) }}>
                      <Icon name="globe-outline" size={13} />
                      <span>{t('hi.sharedLine', { ns: 'chat', likes: t('hi.likes', { ns: 'chat', count: heart?.count ?? 0 }), replies: t('hi.replies', { ns: 'chat', count: threadCount }) })}</span>
                      <Icon name="chevron-forward" size={13} />
                    </button>
                  )}
                  {showTime && item.createdAt && (
                    <span className={`msg-time${isMine ? ' msg-time--mine' : ''}`}>{formatClock(item.createdAt)}</span>
                  )}
                </div>
              </div>
            )
          })}
        </div>

        {typingLabel && (
          <div className="typing-indicator">
            <span className="typing-dots">
              <span /><span /><span />
            </span>
            {typingLabel}
          </div>
        )}

        {(() => {
          const ab = actionBubble
          const canEdit = !!(ab?.isMine && ab.msg.content && !ab.msg.content.startsWith('📍') && (ab.msg.type ?? 'text') === 'text')
          return (
            <MessageActionBubble
              bubble={ab}
              onClose={() => setActionBubble(null)}
              onReact={emoji => { if (ab) reactChannelMsg(ab.msg.id, emoji) }}
              onReply={() => {
                if (!ab) return
                setReplyingTo({ id: ab.msg.id, nickname: ab.msg.nickname, content: ab.msg.content ?? '', type: ab.msg.type ?? 'text' })
                chatInputRef.current?.focus()
              }}
              onEdit={canEdit ? () => {
                setReplyingTo(null)
                setEditingMsg({ id: ab.msg.id, content: ab.msg.content ?? '', surface: 'channel' })
                setInput(ab.msg.content ?? '')
                chatInputRef.current?.focus()
              } : undefined}
              onDelete={ab?.isMine ? () => deleteMessageAction(ab.msg, 'channel') : undefined}
              onSeeReactions={ab?.msg?.id ? () => openReactions({ kind: 'chat', messageId: ab.msg.id, place: activeEvent ? 'chat' : channelScope === 'world' ? 'world' : 'city', from: 'menu' }) : undefined}
            />
          )
        })()}

        {showInstallBanner && installBannerUsesBottomNav && (
          <div className="chat-install-slot">
            <InstallPromptBanner
              compact
              canInstall={installPrompt.canUseNativePrompt}
              instructionText={compactInstallText}
              manualHelpVisible={installPrompt.manualHelpVisible}
              onAdd={() => installPrompt.promptInstall().catch(() => {})}
              onDismiss={installPrompt.dismissBanner}
            />
          </div>
        )}

        {sendError && (
          <div className="send-error-toast">{sendError}</div>
        )}

        {successToast && (
          <div className="success-toast">{successToast.msg}</div>
        )}

        {locationPickerCoords && (
          <LocationPicker
            initialLat={locationPickerCoords.lat}
            initialLng={locationPickerCoords.lng}
            nickname={activeNickname}
            onConfirm={handleLocationConfirm}
            onClose={() => setLocationPickerCoords(null)}
          />
        )}

        {showShareSheet && (
          <ShareActionSheet
            onSnap={() => { setShowShareSheet(false); fileInputRef.current?.click() }}
            onSpot={handleMySpot}
            onPlan={channelScope === 'city' && !activeEvent ? () => { setShowShareSheet(false); openCreateEvent() } : undefined}
            onHiNow={channelScope === 'city' && !activeEvent ? () => { setShowShareSheet(false); openCreateHangout() } : undefined}
            onClose={() => setShowShareSheet(false)}
            spotLoading={spotLoading}
          />
        )}

        {/* A quiet city chat today: three ways to start, prefilled in the composer. */}
        {city && !activeEvent && channelScope === 'city' && (quietToday || !!chatEvent) && (
          <QuickStart city={shortCityName(city)} themeKey={dailyToday?.challenge?.theme?.key ?? null} eventKey={chatEvent?.key ?? null}
                      onPick={(text) => {
                        setInput(text)
                        requestAnimationFrame(() => { const el = chatInputRef.current; if (el) { el.focus(); el.setSelectionRange(text.length, text.length) } })
                      }} />
        )}

        {!editingMsg && <ReplyPreview replyingTo={replyingTo} onCancel={() => setReplyingTo(null)} />}

        {editingMsg && (
          <div className="edit-preview">
            <div className="edit-preview-body">
              <span className="edit-preview-name">{t('editingBanner', { ns: 'chat', defaultValue: 'Editing message' })}</span>
              <span className="edit-preview-text">{editingMsg.content}</span>
            </div>
            <button
              className="edit-preview-close"
              type="button"
              onClick={() => { setEditingMsg(null); setInput('') }}
              aria-label={t('cancel', { ns: 'common', defaultValue: 'Cancel' })}
            >
              <Icon name="close" size={16} />
            </button>
          </div>
        )}

        <MessageComposer
          inputRef={chatInputRef}
          fileInputRef={fileInputRef}
          value={input}
          onChange={handleInputChange}
          onSubmit={handleSend}
          onFileSelect={handleImageSelect}
          onShareClick={() => setShowShareSheet(true)}
          showEmoji={showEmoji}
          onEmojiToggle={() => setShowEmoji(p => !p)}
          onEmojiSelect={insertEmoji}
          onEmojiClose={() => setShowEmoji(false)}
          placeholder={activeEvent
            ? t('composer.placeholderEvent', { ns: 'common' })
            : channelScope === 'world' ? t('composer.placeholderWorld', { ns: 'common' })
            : city ? cityComposerPlaceholder : ''
          }
          uploading={uploading}
          sending={sending}
          spotLoading={spotLoading}
          mentionSuggestions={mentions.suggestions}
          onMentionSelect={mentions.selectMention}
        />

        {/* Bottom navigation - mobile only */}
        {/* Hi is a full screen, as in the app: no tab bar over it (Hi critique fix 5). */}
        <nav className={`bottom-nav${seasonTab ? ' bottom-nav--five' : ''}${hiOpen ? ' bottom-nav--hidden' : ''}`} aria-label={i18n.t('a11y.mainNav', { ns: 'common' })}>
          {(() => {
            const onPassport = showProfileDrawer
            const onChat = !showToday && !showMap && !onPassport && !showEventDrawer && !showTrip &&
              !showCityPicker && !showPeopleDrawer && !showConversations && !showNotifications && !showLeaderboard
            // Four tabs (UX audit option B, as the app): Today, World (the ranks), Map, Passport.
            // Hi is a screen of the city, opened from Today: Today stays lit while it's open.
            const tabs = [
              { key: 'today',    label: 'tabs.today',    active: (showToday || onChat) && !showMap && !onPassport && !showLeaderboard, onClick: goToTodayTab, Icon: NavIconToday },
              { key: 'ranks',    label: 'scope.world',   active: showLeaderboard && !showMap && !onPassport, onClick: goToRanksTab, Icon: NavIconWorld },
              { key: 'map',      label: 'tabs.map',      active: showMap,                              onClick: goToMapTab,      Icon: NavIconMap },
              { key: 'passport', label: 'tabs.passport', active: onPassport,                           onClick: goToMeTab,       Icon: NavIconPassport },
            ]
            // V6 tab badges (dots): Passport = its own news (a Local Pass, a season medal), World = results out. Hi's mentions: the bell, the inbox.
            // The Passport's dot also while the profile has no photo or no bio and its card isn't dismissed (2026-12-19).
            const badge = { passport: notifCounts.badges.passport || (completion.show ? 1 : 0), ranks: notifCounts.badges.ranks }
            // The campaign's temporary Trip tab (in the middle, a raised gold pill), only while a campaign
            // is on; label and icon from the server (Admin › Launch Season), else "Trip" and a plane.
            if (seasonTab) {
              tabs.splice(2, 0, { key: 'trip', label: seasonTab.label ?? 'tabs.trip', active: showTrip && !showProfileDrawer, season: true,
                onClick: () => { seasonTab.markSeen(); track('tab_pressed', { from: null, to: 'trip', platform_surface: 'web' }); goToTripTab() },
                Icon: () => <Icon name={[`${seasonTab.icon}-outline`, seasonTab.icon].find(hasIcon) ?? 'airplane-outline'} size={24} /> })
            }
            return tabs.map(({ key, label, active, onClick, Icon, season }) => season ? (
              <button key={key} type="button" className={`bottom-nav-tab bottom-nav-tab--season${active ? ' active' : ''}`} onClick={onClick}
                      aria-current={active ? 'page' : undefined}
                      aria-label={`${seasonTab.label ?? t(label, { ns: 'common' })}${seasonTab.isTest ? ' (TEST)' : ''}`}>
                <span className="bottom-nav-icon trip-pill"><span className={seasonTab.glide ? 'season-plane is-glide' : 'season-plane'}><Icon /></span>
                  {seasonTab.isTest && <span className="bottom-nav-test">TEST</span>}
                  {seasonTab.isNew && <span className={`n6-tab-dot${seasonTab.isTest ? ' n6-tab-dot--left' : ''}`} />}
                </span>
                <span className="bottom-nav-label">{seasonTab.label ?? t(label, { ns: 'common' })}</span>
              </button>
            ) : (
              <button key={key} type="button" className={`bottom-nav-tab${active ? ' active' : ''}`} onClick={onClick}
                      aria-current={active ? 'page' : undefined}>
                {active && <TabGhost />}
                <span className="bottom-nav-icon">{key === 'today' && seasonalLive?.key === 'halloween' ? <SeasonalDayIcon themeKey="halloween" size={26} /> : <Icon />}
                  {!active && badge[key] > 0 && <span className="n6-tab-dot" />}
                </span>
                <span className="bottom-nav-label">{t(label, { ns: 'common' })}</span>
              </button>
            ))
          })()}
        </nav>
      </div>

      {/* ── Full-screen pages ─────────────────────────── */}

      <>
        {showTrip && !showMap && !showProfileDrawer && (
          <TripScreen account={account} inbox={renderInboxButtons()} cityName={city || null} initialSection={tripSection} onOpenToday={goToTodayTab}
            onSignUp={() => setGateAuth({ tab: 'signup', action: 'passport' })}
            onOpenInvite={() => { goToMeTab(); setPassportSub('invite') }}
            onOpenProfile={(uid, name) => openProfile(uid, name)} />
        )}
        {showLeaderboard && !showMap && !showProfileDrawer && (
          <RanksScreen header={renderAppHeader()} initial={ranksParams} />
        )}
        {showToday && !showMap && !showProfileDrawer && !showLeaderboard && (
          <TodayScreen key={todayKey} header={renderAppHeader()} onOpenContest={() => goToTripTab()} onBannerAction={bannerAction} />
        )}
      </>

      {renderScopeSheet()}
      {renderCityProposal()}

      {showMap && (
        <MapScreen
          key={mapSpotId ?? (mapTheme ? `map-${mapTheme}` : 'map')}
          initialSpotId={mapSpotId}
          initialTheme={mapTheme}
          channelId={channelId}
          cityName={city ? shortCityName(city) : null}
          scope={channelScope}
          scopePill={renderScopePill('v3-scope--map')}
          inbox={renderInboxButtons()}
          onScopeCity={() => { if (city) switchScope('city') }}
          onScopeWorld={() => switchScope('world')}
          onOpenPlan={(id) => {
            setShowMap(false)
            fetchEventById(id).then(d => { if (d?.event) handleSelectEvent(d.event) }).catch(() => {})
          }}
        />
      )}
      {/* Daily screens sit above the map (its empty card and spot pages open them), and
          above the Passport and its sub-screens while it's open (they come later in the DOM). */}
      {(() => {
        const top = dailyStack[dailyStack.length - 1]
        if (!top) return null
        const key = `${dailyStack.length}:${top.name}`
        const screen =
          top.name === 'challenge' ? <ChallengeScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'photos'    ? <PhotosScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'countries' ? <CountriesScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'stories'   ? <StoriesScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'rivals'    ? <RivalsScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'propose'   ? <ProposeScreen key={key} {...top.params} onBack={closeDaily} />
          : top.name === 'twist'     ? <TwistScreen key={key} onBack={closeDaily} />
          : top.name === 'proposals' ? <ProposalsScreen key={key} onBack={closeDaily} />
          : top.name === 'calendar'  ? <CalendarScreen key={key} onBack={closeDaily} />
          : top.name === 'archive'   ? <ArchiveScreen key={key} onBack={closeDaily} />
          : top.name === 'index'     ? <IndexScreen key={key} focus={top.params.focus ?? null} onBack={closeDaily} />
          : null
        return screen && <div className={showProfileDrawer ? 'dc-over-passport' : undefined}>{screen}</div>
      })()}

      {showWorldArrivals && (
        <div className="full-page">
          <div className="page-header">
            <BackButton onClick={() => setShowWorldArrivals(false)} />
            <span className="page-title">{t('world.arrivalsTitle')}</span>
          </div>
          <div className="page-body">
            {worldArrivals.length === 0 ? (
              <div className="wa-empty">{t('world.arrivalsEmpty')}</div>
            ) : worldArrivals.map((a, i) => {
              const [ac1, ac2] = avatarColors(a.nickname)
              return (
                <div
                  key={`${a.guestId ?? a.userId ?? a.nickname}-${a.createdAt}-${i}`}
                  className={`wa-row${a.userId ? ' wa-row--tappable' : ''}`}
                  onClick={a.userId ? () => { setShowWorldArrivals(false); openProfile(a.userId, a.nickname) } : undefined}
                >
                  {a.thumbAvatarUrl ? (
                    <img className="wa-avatar wa-avatar--photo" src={thumbUrl(a.thumbAvatarUrl)} alt={a.nickname ?? ''} loading="lazy" />
                  ) : (
                    <span className="wa-avatar" style={{ background: `linear-gradient(135deg, ${ac1}, ${ac2})` }}>
                      {(a.nickname ?? '?')[0].toUpperCase()}
                    </span>
                  )}
                  <span className="wa-name">{a.nickname}</span>
                  <span className="wa-meta">
                    <span className="wa-city"><CityFlag country={a.country} /> {localizeCityName(a.city)}</span>
                    <span className="wa-time">{formatMsgTime(a.createdAt)}</span>
                  </span>
                </div>
              )
            })}
          </div>
        </div>
      )}

      {showCityPicker && (
        // One layer above the other full pages: Settings › My cities › Current city opens it on top of Settings.
        <div className="full-page" style={{ zIndex: 210 }}>
          <div className="page-header">
            <BackButton onClick={() => setShowCityPicker(false)} />
            <span className="page-title">{cityPickerMode === 'here' ? t('picker.hereTitle') : t('picker.switchTitle')}</span>
          </div>
          <div className="city-search-wrap">
            <input
              className="city-search-input"
              type="search"
              placeholder={t('picker.search')}
              value={citySearchQuery}
              onChange={e => setCitySearchQuery(e.target.value)}
              autoFocus
            />
          </div>
          {!citySearchQuery.trim() && (
            <div className="city-filter-tabs">
              {[
                { id: 'active', label: t('picker.filterActive') },
                { id: 'challenges', label: t('picker.filterChallenges') },
                { id: 'events', label: t('picker.filterEvents') },
                { id: 'online', label: t('picker.filterOnline') },
              ].map(f => (
                <button
                  key={f.id}
                  className={`city-filter-tab${cityFilter === f.id ? ' active' : ''}`}
                  onClick={() => { if (cityFilter !== f.id) changeCityFilter(f.id) }}
                >
                  {f.label}
                </button>
              ))}
            </div>
          )}
          {cityPickerMode === 'here' && (
            <button
              className="back-to-location-btn"
              disabled={cityPicking}
              onClick={async () => {
                setCityPickError(null)
                setCityPicking(true)
                const ok = await locateHere()
                setCityPicking(false)
                if (ok) setShowCityPicker(false)
                else setCityPickError(t('represent.locationNeeded', { ns: 'common' }))
              }}
            >
              <span className="back-to-location-icon" style={{ color: 'var(--primary-text)' }}><Icon name="locate-outline" size={20} /></span>
              <span className="back-to-location-text">
                <span className="back-to-location-label">{t('picker.useMyLocation')}</span>
              </span>
              <span className="back-to-location-arrow"><Icon name="chevron-forward" size={18} /></span>
            </button>
          )}
          {cityPickError && <div className="city-no-results">{cityPickError}</div>}
          {cityPickerMode === 'browse' && geoChannelId && geoChannelId !== channelId && geoCity && (
            <button
              className="back-to-location-btn"
              onClick={() => switchCity(geoChannelId, geoCity, geoTimezone ?? 'UTC', geoCountry)}
            >
              <span className="back-to-location-icon" style={{ color: 'var(--primary-text)' }}><Icon name="location-outline" size={20} /></span>
              <span className="back-to-location-text">
                <span className="back-to-location-label">{t('picker.backToLocation')}</span>
                <span className="back-to-location-sub">{geoCity}</span>
              </span>
              <span className="back-to-location-arrow"><Icon name="chevron-forward" size={18} /></span>
            </button>
          )}
          <div className="page-body">
            {channelsLoading ? (
              <div className="city-skeleton">
                {[...Array(8)].map((_, i) => (
                  <div key={i} className="city-skeleton-row">
                    <div className="city-skeleton-left">
                      <div className="skel skel-dot" />
                      <div className="skel skel-flag" />
                      <div className="skel skel-name" style={{ width: `${52 + (i * 17) % 34}%` }} />
                    </div>
                    <div className="skel skel-stat" />
                  </div>
                ))}
              </div>
            ) : (() => {
              const q = citySearchQuery.trim().toLowerCase()

              const found = renderCitySearchResults(pickInCityPicker)
              if (found) return found
              if (q) {
                // Search mode - query against all channels (full unranked list)
                const results = [...allChannels]
                  .filter(ch => ch.city.toLowerCase().includes(q))
                  .sort((a, b) => cityScore(b) - cityScore(a) || a.city.localeCompare(b.city))
                if (results.length === 0) return <div className="city-no-results">{t('picker.noResults', { query: q })}</div>
                return results.map(ch => renderCityRow(
                  ch,
                  pickInCityPicker,
                  ch.channelId === channelId
                ))
              }

              // Default mode - backend already sorted & sliced to top 10, pin current city first
              const activeCh = channels.find(ch => ch.channelId === channelId)
              const others   = channels.filter(ch => ch.channelId !== channelId)
              const top10    = activeCh ? [activeCh, ...others] : others
              const label    = channels.some(ch => (ch.activeUsers ?? 0) > 0) ? t('picker.topCities') : t('picker.cities')
              return (
                <>
                  <div className="city-list-label">{label}</div>
                  {top10.map(ch => renderCityRow(
                    ch,
                    pickInCityPicker,
                    ch.channelId === channelId
                  ))}
                </>
              )
            })()}
          </div>
        </div>
      )}

      {showEventDrawer && (
        <div className="full-page">
          <div className="page-header">
            <BackButton onClick={() => setShowEventDrawer(false)} />
            <span className="page-title">{t('feed.hiNow')}</span>
            {city && <span className="page-header-sub">{city}</span>}
          </div>
          <div className="page-body" ref={nowBodyRef}>
            {(() => {
              const openCreate = () => { tryOpenCreateEvent({ fromDrawer: true }) }
              const tz = cityTimezone || 'UTC'
              const hiladsEvents = [...events].sort((a, b) => a.starts_at - b.starts_at)
              // Distance-sort public events (nearest → farthest; no-coord last)
              // when the viewer's location is known; otherwise by start time.
              const publicEvents = [...cityEvents].sort((a, b) => {
                const aDist = distanceByEventId.get(a.id)
                const bDist = distanceByEventId.get(b.id)
                const aHas = aDist !== undefined
                const bHas = bDist !== undefined
                if (aHas !== bHas) return aHas ? -1 : 1
                if (aHas && bHas && aDist !== bDist) return aDist - bDist
                return a.starts_at - b.starts_at
              })
              const totalVisibleEvents = hiladsEvents.length + publicEvents.length + (HANGOUTS_ENABLED ? topics.length : 0)
              const renderTopicRow = (topic) => {
                const icon = TOPIC_ICONS[topic.category] ?? TOPIC_ICONS.general
                const replies = topic.message_count ?? 0
                const isHost = (topic.created_by && topic.created_by === SELF_IDENTITY.userId)
                  || (topic.guest_id && topic.guest_id === SELF_IDENTITY.guestId)
                const activeNow = topic.active_now === true
                const timeAgo = topic.last_activity_at
                  ? (() => {
                      const diff = Math.floor((Date.now() / 1000) - topic.last_activity_at)
                      if (diff < 60) return t('time.justNow', { ns: 'common' })
                      if (diff < 3600) return t('time.mAgo', { ns: 'common', count: Math.floor(diff / 60) })
                      return t('time.hAgo', { ns: 'common', count: Math.floor(diff / 3600) })
                    })()
                  : null
                const meters = distanceByEventId.get(topic.id)
                return (
                  <button key={topic.id} className="city-row event-row-card topic-row" style={{ cursor: 'pointer', textAlign: 'left' }} onClick={() => { setShowEventDrawer(false); openHangout(topic) }}>
                    <div className="er-header">
                      <span className="er-title"><Icon name={icon} size={15} /> {topic.title}</span>
                      <span className="er-going er-going--now"><Icon name="flame-outline" size={12} /> {t('feed.nowTag')}</span>
                    </div>
                    <div className="er-badges">
                      {activeNow && <span className="now-active-badge">{t('feed.activeNow')}</span>}
                      {formatExpiresIn(topic.expires_at) && (
                        <span className="city-row-current"><Icon name="hourglass-outline" size={12} /> {formatExpiresIn(topic.expires_at)}</span>
                      )}
                      <span className="city-row-current city-row-current--reply">
                        <Marquee
                          text={replies > 0
                            ? `${t('feed.replies', { count: replies })}${timeAgo ? ` · ${timeAgo}` : ''}`
                            : isHost ? t('feed.hostWaiting')
                            : (topic.host_nickname ? t('feed.sayHi', { name: topic.host_nickname }) : t('feed.sayHiGeneric'))}
                          className="now-reply-marquee"
                          fadeColor="#101a2b"
                        />
                      </span>
                    </div>
                    {topic.description && (
                      <span className="er-location">{topic.description}</span>
                    )}
                    {meters !== undefined && (
                      <span className="er-location"><Icon name="location-outline" size={13} /> {formatDistance(meters)}</span>
                    )}
                    <AttendeeAvatars
                      preview={topic.participants_preview ?? []}
                      total={topic.participant_count ?? 0}
                      onClick={() => openMembersList(topic, 'topic')}
                    />
                  </button>
                )
              }
              const renderEventRow = (event, group = 'hilads') => {
                const going = eventParticipants[event.id] ?? 0
                return (
                  <button
                    key={event.id}
                    className={`city-row event-row-card${activeEventId === event.id ? ' active' : ''}${going >= 3 ? ' event-row--buzzing' : ''}`}
                    onClick={() => handleSelectEvent(event)}
                  >
                    <div className="er-header">
                      <span className="er-title">
                        <Icon name={eventIcon(event.event_type ?? event.type)} size={15} /> {event.title}
                      </span>
                      {group === 'public'
                        ? <span className="er-going er-going--public">{t('feed.public')}</span>
                        : <span className="er-going er-going--later"><Icon name="calendar-outline" size={12} /> {t('feed.laterTag')}</span>}
                    </div>
                    <div className="er-badges">
                      <span className="city-row-current">
                        {getTimeLabel(event.starts_at, tz, { withDay: true })}
                        {event.ends_at ? ` – ${formatTime(event.ends_at, tz)}` : ''}
                      </span>
                      {formatRecurrence(event) && (
                        <span className="recur-badge"><Icon name="repeat-outline" size={12} /> {formatRecurrence(event)}</span>
                      )}
                      {going > 0 && <span className="city-row-current">{t('feed.going', { count: going })}</span>}
                    </div>
                    {(() => {
                      // NOW feed: show distance when we have it; otherwise the address.
                      const meters = distanceByEventId.get(event.id)
                      if (meters !== undefined) return <span className="er-location"><Icon name="location-outline" size={13} /> {formatDistance(meters)}</span>
                      const loc = getEventLocation(event)
                      return loc ? <span className="er-location"><Icon name="location-outline" size={15} /> {loc}</span> : null
                    })()}
                    {event.host_nickname && (
                      <span className="er-host">{t('feed.hostedBy', { name: event.host_nickname })}</span>
                    )}
                    {group !== 'public' && (
                      <AttendeeAvatars
                        preview={event.participants_preview ?? []}
                        total={going || (event.participant_count ?? 0)}
                        onClick={() => openMembersList(event, 'event')}
                      />
                    )}
                  </button>
                )
              }
              const renderSkeletonRow = (_, idx) => (
                <div key={`event-skel-${idx}`} className="city-row event-row-card event-row-skeleton" aria-hidden="true">
                  <div className="er-header">
                    <span className="skel skel-er-title" />
                    <span className="skel skel-er-going" />
                  </div>
                  <div className="er-badges">
                    <span className="skel skel-er-badge" />
                    <span className="skel skel-er-badge skel-er-badge--short" />
                  </div>
                  <span className="skel skel-er-location" />
                </div>
              )

              if (hotEventsStatus === 'loading') {
                return (
                  <>
                    <p className="events-group-label" style={{ padding: '10px 12px 2px' }}>{t('feed.groupHilads')}</p>
                    {[...Array(3)].map(renderSkeletonRow)}
                    <p className="events-group-label events-group-label--city" style={{ padding: '18px 12px 2px' }}>{t('feed.groupPublic')}</p>
                    {[...Array(2)].map((_, idx) => renderSkeletonRow(_, idx + 3))}
                  </>
                )
              }

              if (hotEventsStatus === 'error') {
                return (
                  <div className="events-empty-state">
                    <p className="events-empty-title">{t('feed.loadError')}</p>
                    <p className="events-empty-sub">{t('feed.loadErrorSub', { city })}</p>
                    <button className="events-empty-cta btn-primary" onClick={openCreate}>{t('feed.createEvent')}</button>
                  </div>
                )
              }

              if (totalVisibleEvents === 0) {
                const isLocalUser = account?.mode === 'local'
                return (
                  <div className="events-empty-state">
                    <span className="events-empty-icon"><Icon name="flash-outline" size={30} /></span>
                    <p className="events-empty-title">{isLocalUser ? t('feed.emptyLocalTitle') : t('feed.emptyTitle')}</p>
                    <p className="events-empty-sub">
                      {isLocalUser ? t('feed.emptyLocalSub', { city }) : t('feed.emptySub', { city })}
                    </p>

                    {/* Inspiration "idea book" - inert example hangouts/events
                        from the most-active other city. NOT joinable: each
                        card's only action routes back to LOCAL creation.
                        Renders nothing when no other city qualifies. */}
                    {eventInspiration.length > 0 && (
                      <div className="challenge-inspiration-block">
                        <p className="challenge-inspiration-heading">{t('inspiration.heading')}</p>
                        <p className="challenge-inspiration-sub">{t('inspiration.sub')}</p>
                        {eventInspiration.map((ex, i) => (
                          <ExampleEventCard
                            key={`${ex.id}-${i}`}
                            example={ex}
                            sourceCity={eventInspirationCity ?? ''}
                            currentCity={city ? localizeCityName(city) : ''}
                            onOpen={() => {
                              if (ex.kind === 'hangout') {
                                fetchTopicById(ex.id).then(d => { if (d?.topic) { setShowEventDrawer(false); openHangout(d.topic) } }).catch(() => {})
                              } else {
                                fetchEventById(ex.id).then(d => { if (d?.event) { setShowEventDrawer(false); handleSelectEvent(d.event) } }).catch(() => {})
                              }
                            }}
                            onCreate={openCreate}
                          />
                        ))}
                      </div>
                    )}
                  </div>
                )
              }

              // Unified list: merge hilads events + topics, sort by activity
              const nowTs = Date.now() / 1000
              const taggedEvents = hiladsEvents.map(e => ({ ...e, _kind: 'event' }))
              const taggedTopics = HANGOUTS_ENABLED ? topics.map(t => ({ ...t, _kind: 'topic' })) : []
              const unified = [...taggedEvents, ...taggedTopics].sort((a, b) => {
                // Hangouts take priority over events
                const aTopic = a._kind === 'topic' ? 1 : 0
                const bTopic = b._kind === 'topic' ? 1 : 0
                if (aTopic !== bTopic) return bTopic - aTopic
                // Within a group, when the viewer's location is known, sort
                // nearest → farthest; items without coords sort after located ones.
                const aDist = distanceByEventId.get(a.id)
                const bDist = distanceByEventId.get(b.id)
                const aHas = aDist !== undefined
                const bHas = bDist !== undefined
                if (aHas !== bHas) return aHas ? -1 : 1
                if (aHas && bHas && aDist !== bDist) return aDist - bDist
                // Recurring events are city anchors - always float to top
                const aRecur = a._kind === 'event' && !!(a.series_id ?? a.recurrence_label) ? 1 : 0
                const bRecur = b._kind === 'event' && !!(b.series_id ?? b.recurrence_label) ? 1 : 0
                if (aRecur !== bRecur) return bRecur - aRecur
                const aLive = a._kind === 'event' && a.starts_at <= nowTs && (a.expires_at ?? 0) > nowTs
                const bLive = b._kind === 'event' && b.starts_at <= nowTs && (b.expires_at ?? 0) > nowTs
                if (aLive !== bLive) return aLive ? -1 : 1
                if (aLive && bLive) return a.starts_at - b.starts_at
                const aAct = a.last_activity_at ?? a.created_at ?? 0
                const bAct = b.last_activity_at ?? b.created_at ?? 0
                return bAct - aAct
              })

              // Hi Local → both temporalities: events ("Later") + topics ("Now").
              const filtered = unified

              // Only truly empty when there are no public events to show below either.
              if (filtered.length === 0 && publicEvents.length === 0) {
                return (
                  <div className="events-empty-state">
                    <p className="events-empty-title">{t('feed.noEvents')}</p>
                    <p className="events-empty-sub">{t('feed.noEventsSub', { city })}</p>
                    <button className="events-empty-cta btn-primary" onClick={openCreate}>{t('feed.createEvent')}</button>
                  </div>
                )
              }

              return (
                <>
                  {filtered.map(item => item._kind === 'topic'
                    ? renderTopicRow(item)
                    : renderEventRow(item, 'hilads')
                  )}
                  {publicEvents.length > 0 && (
                    <>
                      <p className="events-group-label events-group-label--city" style={{ padding: '18px 12px 2px' }}>{t('feed.groupPublicTicket')}</p>
                      {publicEvents.map(event => renderEventRow(event, 'public'))}
                    </>
                  )}
                </>
              )
            })()}
          </div>
          {/* Bottom action bar - single horizontal row:
              [ See what's coming 🔮 (flex:1) ] [+ (48×48 circle)]
              The + always opens the create chooser regardless of user mode,
              so both flows ("Start a pulse" / "Host your spot") sit behind
              one consistent picker UX. */}
          {/* Hi Local → two create CTAs side by side: "Hi now" (spontaneous
              hangout) + "Hi later" (planned event). "See what's coming" below. */}
          <div className="now-actions-bar now-actions-bar--hilocal">
            <button
              className="hilocal-cta hilocal-cta--now btn-primary"
              onClick={() => { setShowEventDrawer(false); openCreateHangout() }}
            >
              <Icon name="flash-outline" size={18} /> {t('feed.hiNow')}
            </button>
            <button
              className="hilocal-cta hilocal-cta--later btn-secondary"
              onClick={() => { setShowEventDrawer(false); tryOpenCreateEvent({ fromDrawer: true }) }}
            >
              <Icon name="calendar-outline" size={18} /> {t('feed.hiLater')}
            </button>
          </div>
        </div>
      )}




      {/* Success preview opened from the World "won the challenge" line.
          Same component the challenges carousel uses. */}
      <ShowcasePreviewModal
        item={wonPreview}
        onClose={() => setWonPreview(null)}
        onTry={null}
        onAvatar={(uid) => { setWonPreview(null); openProfile(uid, '') }}
      />


      {showPeopleDrawer && !viewingProfile && (() => {
        // ── helpers scoped to this render ──────────────────────────────────────
        const BADGE_FILTER_OPTIONS = [
          { key: 'fresh',   label: badgeLabel('fresh')   },
          { key: 'regular', label: badgeLabel('regular') },
          { key: 'host',    label: badgeLabel('host')    },
        ]
        const VIBE_FILTER_OPTIONS = Object.entries(VIBE_META).map(([k, v]) => ({ key: k, icon: v.icon, label: vibeLabel(k) }))
        const MODE_FILTER_OPTIONS = Object.entries(MODE_META).map(([k, v]) => ({ key: k, icon: v.icon, label: t(`mode.${k}.label`, { ns: 'common' }) }))

        // Enrich HERE NOW users with badge/vibe from crew data (WS presence has no badges).
        // CityMember is now UserDTO with badges[], so we derive primaryBadge/contextBadge from it.
        const CONTEXT_BADGE_KEYS_WEB = new Set(['host'])
        const crewLookupMap = new Map(crewMembers.map(m => [m.id, m]))
        const enrichedOnline = onlineUsers.map(u => {
          if (!u.userId) return u // guest: no enrichment possible
          const crew = crewLookupMap.get(u.userId)
          const b    = onlineBadges[u.userId] // resolved by userId - covers online users not in the crew page
          if (!crew && !b && !u.isMe) return u
          const primaryKey = (crew?.badges ?? []).find(k => !CONTEXT_BADGE_KEYS_WEB.has(k))
          const contextKey = (crew?.badges ?? []).find(k => CONTEXT_BADGE_KEYS_WEB.has(k))
          return {
            ...u,
            primaryBadge:    primaryKey ? { key: primaryKey, label: badgeLabel(primaryKey) } : (b?.primaryBadge ?? u.primaryBadge),
            contextBadge:    contextKey ? { key: contextKey, label: badgeLabel(contextKey) } : (b?.contextBadge ?? u.contextBadge),
            vibe:            crew?.vibe ?? b?.vibe ?? u.vibe,
            mode:            crew?.mode ?? b?.mode ?? u.mode,
            // avatarUrl only needs to be truthy for the row to render an <img>;
            // the thumb from onlineBadges serves both the guard and the src.
            avatarUrl:       crew?.avatarUrl      ?? b?.thumbAvatarUrl ?? (u.isMe ? account?.profile_photo_url       : undefined) ?? u.avatarUrl,
            thumbAvatarUrl:  crew?.thumbAvatarUrl ?? b?.thumbAvatarUrl ?? (u.isMe ? account?.profile_thumb_photo_url : undefined) ?? u.thumbAvatarUrl,
          }
        })

        // Apply badge + vibe filters to the live list (small → client-side)
        const filteredOnline = enrichedOnline.filter(u => {
          if (filterBadge && !u.isMe) {
            const bk = u.primaryBadge?.key
            if (filterBadge === 'host') return u.contextBadge?.key === 'host'
            if (bk !== filterBadge) return false
          }
          if (filterVibe && !u.isMe && u.vibe !== filterVibe) return false
          if (filterMode && !u.isMe && u.mode !== filterMode) return false
          return true
        })

        const renderOnlineUser = (user) => {
          const [c1, c2] = avatarColors(user.nickname)
          const tappable = !user.isMe && user.isRegistered
          const handleTap = () => {
            if (user.isMe) return
            if (user.isRegistered) openProfile(user.userId, user.nickname)
          }
          return (
            <div
              key={user.id}
              className={`people-drawer-row${tappable ? ' people-drawer-row--tappable' : ''}`}
              onClick={(!user.isMe && (tappable || !account)) ? handleTap : undefined}
            >
              {user.avatarUrl
                ? <img loading="lazy" className="online-avatar" src={thumbUrl(user.thumbAvatarUrl ?? user.avatarUrl)} alt={user.nickname} style={{ objectFit: 'cover' }} data-me={user.isMe ? 'true' : undefined} />
                : <span className="online-avatar" style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }} data-me={user.isMe ? 'true' : undefined}>
                    {(user.nickname ?? '?')[0].toUpperCase()}
                  </span>
              }
              <div className="people-drawer-content">
                <span className="people-drawer-name">
                  {user.nickname}{user.isMe && <span className="people-drawer-you"> {t('here.you')}</span>}
                </span>
                <div className="people-drawer-meta">
                  {user.mode && MODE_META[user.mode] && (
                    <span className={`vibe-badge vibe-badge--${user.mode}`}><Icon name={MODE_META[user.mode].icon} size={12} /></span>
                  )}
                  {user.primaryBadge
                    ? <span className={`badge-pill badge-pill--${user.primaryBadge.key}`}>{badgeLabel(user.primaryBadge.key)}</span>
                    : user.isRegistered
                      ? <span className="badge-pill badge-pill--regular">{badgeLabel('regular')}</span>
                      : <span className="badge-pill badge-pill--ghost">{badgeLabel('ghost')}</span>
                  }
                  {user.contextBadge && (
                    <span className={`badge-pill badge-pill--${user.contextBadge.key}`}>{badgeLabel(user.contextBadge.key)}</span>
                  )}
                  {user.vibe && VIBE_META[user.vibe] && (
                    <span className="vibe-badge"><Icon name={VIBE_META[user.vibe].icon} size={12} /> {vibeLabel(user.vibe)}</span>
                  )}
                </div>
              </div>
              {!user.isMe && user.isRegistered && (
                <button className="people-dm-btn" aria-label={t('here.messageAria', { name: user.nickname })}
                  onClick={async (e) => {
                    e.stopPropagation()
                    if (!account) { setShowPeopleDrawer(false); setShowProfileDrawer(true); setShowAuthScreen(true); return }
                    try {
                      const { conversation, otherUser } = await createOrGetDirectConversation(user.userId)
                      setShowPeopleDrawer(false); setShowConversations(true); setActiveDm({ conversation, otherUser })
                    } catch { /* silent */ }
                  }}
                >
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                  </svg>
                </button>
              )}
            </div>
          )
        }

        const renderCrewMember = (m) => {
          const [c1, c2] = avatarColors(m.displayName)
          return (
            <div key={m.id} className="people-drawer-row people-drawer-row--tappable"
              onClick={() => openProfile(m.id, m.displayName)}
            >
              {m.avatarUrl
                ? <img loading="lazy" className="online-avatar" src={thumbUrl(m.thumbAvatarUrl ?? m.avatarUrl)} alt={m.displayName} style={{ objectFit: 'cover' }} />
                : <span className="online-avatar" style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}>
                    {(m.displayName ?? '?')[0].toUpperCase()}
                  </span>
              }
              <div className="people-drawer-content">
                <span className="people-drawer-name">{m.displayName}</span>
                <div className="people-drawer-meta">
                  {m.mode && MODE_META[m.mode] && <span className={`vibe-badge vibe-badge--${m.mode}`}><Icon name={MODE_META[m.mode].icon} size={12} /></span>}
                  {(m.badges ?? []).map(k => (
                    <span key={k} className={`badge-pill badge-pill--${k}`}>{badgeLabel(k)}</span>
                  ))}
                  {m.vibe && VIBE_META[m.vibe] && <span className="vibe-badge"><Icon name={VIBE_META[m.vibe].icon} size={12} /> {vibeLabel(m.vibe)}</span>}
                </div>
              </div>
            </div>
          )
        }

        return (
          <div className="full-page">
            <div className="page-header">
              <BackButton onClick={() => setShowPeopleDrawer(false)} />
              <span className="page-title">{t('here.title')}</span>
            </div>

            {/* ── Filters ── */}
            <div className="here-filters">
              <div className="here-filter-row">
                <span className="here-filter-label">{t('here.filterBadge')}</span>
                <div className="here-filter-chips">
                  {BADGE_FILTER_OPTIONS.map(opt => (
                    <button key={opt.key}
                      className={`here-chip${filterBadge === opt.key ? ' here-chip--on' : ''}`}
                      onClick={() => setFilterBadge(v => v === opt.key ? null : opt.key)}
                    >{opt.icon && <><Icon name={opt.icon} size={12} />{' '}</>}{opt.label}</button>
                  ))}
                </div>
              </div>
              <div className="here-filter-row">
                <span className="here-filter-label">{t('here.filterVibe')}</span>
                <div className="here-filter-chips">
                  {VIBE_FILTER_OPTIONS.map(opt => (
                    <button key={opt.key}
                      className={`here-chip${filterVibe === opt.key ? ' here-chip--on' : ''}`}
                      onClick={() => setFilterVibe(v => v === opt.key ? null : opt.key)}
                    >{opt.icon && <><Icon name={opt.icon} size={12} />{' '}</>}{opt.label}</button>
                  ))}
                </div>
              </div>
              <div className="here-filter-row">
                <span className="here-filter-label">{t('here.filterMode')}</span>
                <div className="here-filter-chips">
                  {MODE_FILTER_OPTIONS.map(opt => (
                    <button key={opt.key}
                      className={`here-chip${filterMode === opt.key ? ` here-chip--on-${opt.key}` : ''}`}
                      onClick={() => setFilterMode(v => v === opt.key ? null : opt.key)}
                    >{opt.icon && <><Icon name={opt.icon} size={12} />{' '}</>}{opt.label}</button>
                  ))}
                </div>
              </div>
            </div>

            <div className="page-body people-page-body" ref={hereBodyRef}>

              {/* ── Section 1: Here now — only when ≥2 people are present. On your
                  own it's just you, which isn't activity worth a section (matches
                  the header pill dropping to "Members"). ── */}
              {filteredOnline.length >= 2 && (
                <>
                  <div className="here-section-header">
                    <span className="here-section-dot here-section-dot--live" />
                    {t('here.hereNow')} · {filteredOnline.length}
                  </div>
                  {filteredOnline.map(renderOnlineUser)}
                </>
              )}

              {/* ── Section 2: Local legends ── */}
              {legends.length > 0 && (
                <>
                  <div className="here-section-header here-section-header--legends" style={{ marginTop: 20 }}>
                    <Icon name="ribbon-outline" size={14} /> {t('here.legends')}
                    <span className="here-legends-hook">{t('here.legendsSub')}</span>
                  </div>
                  {legends.map(m => {
                    const [c1, c2] = avatarColors(m.displayName)
                    return (
                      <div key={m.id} className="people-drawer-row people-drawer-row--tappable people-drawer-row--legend"
                        onClick={() => openProfile(m.id, m.displayName)}
                      >
                        {m.avatarUrl
                          ? <img loading="lazy" className="online-avatar" src={thumbUrl(m.thumbAvatarUrl ?? m.avatarUrl)} alt={m.displayName} style={{ objectFit: 'cover' }} />
                          : <span className="online-avatar online-avatar--legend" style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}>
                              {(m.displayName ?? '?')[0].toUpperCase()}
                            </span>
                        }
                        <div className="people-drawer-content">
                          <span className="people-drawer-name">{m.displayName}</span>
                          <div className="people-drawer-meta">
                            {(m.badges ?? []).map(k => (
                              <span key={k} className={`badge-pill badge-pill--${k}`}>{badgeLabel(k)}</span>
                            ))}
                            {m.vibe && VIBE_META[m.vibe] && <span className="vibe-badge"><Icon name={VIBE_META[m.vibe].icon} size={12} /> {vibeLabel(m.vibe)}</span>}
                          </div>
                          {m.ambassadorPicks && (() => {
                            const first = m.ambassadorPicks.tip ?? m.ambassadorPicks.restaurant ?? m.ambassadorPicks.spot ?? m.ambassadorPicks.story
                            return first ? <span className="legend-pick-preview"><Icon name="bulb-outline" size={12} /> {first}</span> : null
                          })()}
                        </div>
                      </div>
                    )
                  })}
                </>
              )}

              {/* ── Section 3: City crew ── */}
              <div className="here-section-header" style={{ marginTop: 20 }}>
                <Icon name="people-outline" size={14} /> {t('here.cityCrew')}
              </div>
              {crewLoading && crewMembers.length === 0
                ? <p className="here-section-empty">{t('loading', { ns: 'common' })}</p>
                : crewMembers.length === 0
                  ? <p className="here-section-empty">{t('here.noMatchCrew')}</p>
                  : crewMembers.map(renderCrewMember)
              }
              {crewHasMore && (
                <button className="here-load-more" onClick={loadMoreCrew} disabled={crewLoading}>
                  {crewLoading ? t('loading', { ns: 'common' }) : t('here.loadMore')}
                </button>
              )}

            </div>
          </div>
        )
      })()}

      {showInstallBanner && !installBannerUsesBottomNav && (
        <InstallPromptBanner
          canInstall={installPrompt.canUseNativePrompt}
          instructionText={installPrompt.instructionText}
          manualHelpVisible={installPrompt.manualHelpVisible}
          onAdd={() => installPrompt.promptInstall().catch(() => {})}
          onDismiss={installPrompt.dismissBanner}
        />
      )}

      {viewingVenueId && (
        <VenueScreen
          venueId={viewingVenueId}
          onBack={closeVenue}
          onOpenCity={(cityInfo) => {
            // Navigate to the venue's city page - full page nav, lets the
            // normal city deep-link flow handle join + render.
            window.location.assign(`/city/${cityInfo.slug}`)
          }}
        />
      )}

      {hiOpen && (
        <HiScreen
          account={account}
          guestId={guest?.guestId}
          guestName={activeNickname}
          city={channelId ? { channelId, name: city, country: cityCountry } : null}
          initialView={hiOpen.view}
          initialScope={hiOpen.scope}
          onBack={() => setHiOpen(null)}
          onOpenChannel={(kind, question, messageId) => {
            setHiOpen(null); if (activeEventIdRef.current) handleBackToCity(); goToCityChannel(); switchScope(kind === 'world' ? 'world' : 'city')
            if (question) setPendingQuestion(question)
            else if (messageId) setPendingScroll(messageId)   // Hi's reply card: Open the chat (2026-12-26)
          }}
          onOpenNotifications={() => { setHiOpen(null); setShowNotifications(true) }}
          onOpenPlan={(p) => { setHiOpen(null); handleSelectEvent({ id: p.channelId, title: p.title, starts_at: p.startsAt, location: p.place }) }}
          onJoinPlan={(p) => {
            if (!account) { setGuestGate({ reason: 'join_plan' }); return }
            track('plan_join', { source: 'hi_nearby', platform: 'web' })
            setHiOpen(null); handleSelectEvent({ id: p.channelId, title: p.title, starts_at: p.startsAt, location: p.place })
          }}
          onOpenDm={async (userId) => {
            if (!account) { setGuestGate({ reason: 'send_dm' }); return }
            try {
              const { conversation, otherUser } = await createOrGetDirectConversation(userId)
              setHiOpen(null); setShowConversations(true); setActiveDm({ conversation, otherUser })
            } catch { /* silent */ }
          }}
          onOpenProfile={(uid, name) => openProfile(uid, name)}
          onNeedAccount={(reason) => setGuestGate({ reason })}
          onPickCity={() => { setHiOpen(null); setShowCityPicker(true) }}
        />
      )}

      {viewingProfile && (
        <PublicProfileScreen
          userId={viewingProfile.userId}
          source={viewingProfile.source ?? null}
          account={account}
          guest={guest}
          onOpenLeaderboard={openLeaderboardFromProfile}
          onBack={() => setViewingProfile(null)}
          onViewProfile={(uid, nickname) => openProfile(uid, nickname)}
          onOpenHangout={(h) => { setViewingProfile(null); openHangout(h) }}
          onOpenChallenge={(c) => { setViewingProfile(null); setActiveChallenge(c) }}
          onOpenLightbox={setLightboxUrl}
          preview={!!viewingProfile.preview}
          onOpenPhotos={(list, proofId) => openDaily('photos', { list, proofId, source: 'profile' })}
          onEditAbout={account ? () => { setViewingProfile(null); goToMeTab(); setSettingsProfile({ source: 'own_profile', focus: 'about' }); setShowSettings(true) } : undefined}
          onSendDm={account ? async (targetUserId) => {
            try {
              const { conversation, otherUser } = await createOrGetDirectConversation(targetUserId, viewingProfile?.source === 'hi_answer' ? 'hi_answer' : undefined)
              setViewingProfile(null)
              setShowPeopleDrawer(false)
              setShowConversations(true)
              setActiveDm({ conversation, otherUser })
            } catch { /* silent */ }
          } : null}
        />
      )}

      {guestProfile && (
        <GuestProfileCard
          guestId={guestProfile.guestId}
          nickname={guestProfile.nickname}
          cityName={city}
          account={account}
          guest={guest}
          onBack={() => setGuestProfile(null)}
        />
      )}

      <ArrivalsSheet
        open={showArrivalsSheet}
        arrivals={feed.filter(i => i.type === 'activity' && i.subtype === 'join')}
        formatTime={formatMsgTime}
        onClose={() => setShowArrivalsSheet(false)}
        onTapUser={(a) => {
          setShowArrivalsSheet(false)
          if (a.userId) {
            openProfile(a.userId, a.nickname ?? '')
          } else if (a.guestId) {
            setGuestProfile({ guestId: a.guestId, nickname: a.nickname ?? '' })
          }
        }}
      />

      {showConversations && !activeDm && account && (
        <ConversationsScreen
          account={account}
          conversations={conversations}
          onConversationsLoaded={setConversations}
          onBack={() => setShowConversations(false)}
          onOpenNotifSettings={() => setShowNotifSettings(true)}
          onOpenDm={(dm) => {
            // Optimistically clear unread before navigating
            setConversations(prev => prev ? {
              ...prev,
              dms: prev.dms.map(d => d.id === dm.id ? { ...d, has_unread: false } : d),
            } : prev)
            setActiveDm({ conversation: dm, otherUser: { id: dm.other_user_id, display_name: dm.other_display_name, profile_photo_url: dm.other_photo_url } })
          }}
          onOpenEvent={(ev) => {
            setShowConversations(false)
            // Optimistically clear unread before navigating
            setConversations(prev => prev ? {
              ...prev,
              events: prev.events.map(e => e.channel_id === ev.channel_id ? { ...e, has_unread: false } : e),
            } : prev)
            markEventRead(ev.channel_id).then(() => bumpHi(300)) // fire-and-forget
            // ev.channel_id is the event channel id - same as event.id in handleSelectEvent
            handleSelectEvent({ id: ev.channel_id, title: ev.title, starts_at: ev.starts_at, location: ev.location })
          }}
        />
      )}

      {showConversations && activeDm && !viewingProfile && (
        <DirectMessageScreen
          conversation={activeDm.conversation}
          otherUser={activeDm.otherUser}
          account={account}
          socket={socketRef.current}
          onBack={() => { setActiveDm(null); setShowConversations(false); setHiOpen({ view: 'chats' }) }}   // back to Hi
          onOpenProfile={(uid, nick) => openProfile(uid, nick)}
        />
      )}

      {showProfileDrawer && !showAuthScreen && !showSettings && (
        <PassportScreen
          inbox={renderInboxButtons()}
          account={account}
          guestName={activeNickname}
          guestMode={loadIdentity()?.mode ?? null}
          cityId={channelId}
          cityName={city}
          cityCountry={cityCountry}
          onSettings={() => setShowSettings(true)}
          onEditProfile={(source, focus) => { setSettingsProfile({ source, focus }); setShowSettings(true) }}
          onSignUp={() => setGateAuth({ tab: 'signup', action: 'passport' })}
          onSignIn={() => setGateAuth({ tab: 'login', action: 'passport' })}
          onOpen={(row, params) => {
            if (['proposals', 'propose', 'challenge', 'stories', 'rivals'].includes(row)) openDaily(row, params)
            else if (row === 'alltime') { openRanks({ tab: 'players', period: 'alltime', scope: channelId ? 'city' : 'world' }) }
            else if (row === 'week') { openRanks({ tab: 'players', period: 'season', scope: channelId ? 'city' : 'world' }) }
            else if (row === 'viewAsOthers' && account) { setViewingProfile({ userId: account.id, nickname: account.display_name ?? '', preview: true }) }
            else if (row === 'notifications') { setNotifOnly(null); setShowNotifications(true) }
            else if (row === 'messages') setHiOpen({ view: 'chats' })
            else if (row === 'today') goToTodayTab()
            else if (row === 'invite' && !account) setGateAuth({ tab: 'signup', action: 'passport' })
            else setPassportSub(row)
          }}
        />
      )}
      {showProfileDrawer && passportSub === 'photos' && (
        <MyPhotosScreen onBack={() => setPassportSub(null)} onOpenPhoto={(p) => openDaily('challenge', { date: p.date, proofId: p.id })} />
      )}
      {showProfileDrawer && passportSub === 'spots' && (
        <MySpotsScreen onBack={() => setPassportSub(null)} onOpenSpot={(id) => { goToMapTab(); setMapSpotId(id) }} />
      )}
      {showProfileDrawer && passportSub === 'contest-prize' && (
        <ContestPrize account={account} onBack={() => setPassportSub(null)} onOpenHome={() => goToTripTab()}
          onSignUp={() => setGateAuth({ tab: 'signup', action: 'passport' })} />
      )}
      {hiQ && (
        <HiQuestionScreen cityId={hiQ.cityId} entry={hiQ.entry} account={account} guest={guest}
          cityName={city ? shortCityName(city) : ''}
          onSignUp={() => setGateAuth({ tab: 'signup', action: 'hi_question' })}
          onClose={() => setHiQ(null)} />
      )}
      {showProfileDrawer && passportSub === 'invite' && account && (
        <InviteScreen account={account} onBack={() => setPassportSub(null)}
          onOpenProfile={(uid, name) => { setShowProfileDrawer(false); openProfile(uid, name) }} />
      )}
      {showProfileDrawer && (passportSub === 'visitors' || passportSub === 'visitors-notification') && account && (
        <VisitorsScreen account={account} source={passportSub === 'visitors' ? 'profile_row' : 'notification'}
          onBack={() => setPassportSub(null)}
          onAccountChange={setAccount}
          onGoToday={() => { setPassportSub(null); goToTodayTab() }}
          onOpenProfile={(uid, name) => { setShowProfileDrawer(false); openProfile(uid, name) }}
          onOpenChat={async (u) => {
            try {
              const { conversation, otherUser } = await createOrGetDirectConversation(u.id)
              setShowProfileDrawer(false); setShowConversations(true); setActiveDm({ conversation, otherUser })
            } catch { /* silent */ }
          }} />
      )}
      {showProfileDrawer && passportSub === 'friends' && account && (
        <FriendsScreen
          account={account}
          onBack={() => setPassportSub(null)}
          onOpenRequests={() => { setShowProfileDrawer(false); setShowFriendRequests(true) }}
          onOpenProfile={(uid, name) => { setShowProfileDrawer(false); openProfile(uid, name) }}
        />
      )}

      {/* A short confirmation over any screen (flash: "Profile saved"). */}
      <FlashToast />
      {showProfileDrawer && !showAuthScreen && showSettings && account && (
        <SettingsScreen
          account={account}
          onBack={() => { setShowSettings(false); setSettingsProfile(null) }}
          source={settingsProfile?.source ?? null}
          focus={settingsProfile?.focus ?? null}
          onOpenNotifSettings={() => setShowNotifSettings(true)}
          cityName={city}
          cityCountry={cityCountry}
          // My cities › Current city: the same "Change where you play" picker as the scope sheet.
          onChangeCity={() => { track('here_change', { from: city ?? null, source: null, surface: 'settings', platform_surface: 'web' }); openCityPicker('here') }}
          onSave={setAccount}
          onSignOut={() => {
            track('auth_logout')
            resetAnalytics()
            // Local state reset must run SYNCHRONOUSLY so the UI transitions
            // out of the profile screen immediately on click. The previous
            // version awaited authLogout() + unregisterPush() before any
            // setState - if those network calls hung (slow backend, offline
            // device, push API stuck), the UI froze on the profile screen
            // for as long as the request took (or forever, on hang). What
            // the user saw was "Sign Out does nothing".
            //
            // The WS disconnect still runs synchronously (it's just a
            // .close() call, doesn't hit the network). The push + auth
            // cleanups fire-and-forget in parallel - the cookie stays
            // alive for a moment but the next request hits 401 anyway,
            // and the next mount lands on LandingPage either way.
            socketRef.current?.disconnect()
            socketRef.current = null
            unregisterPush().catch(() => {})
            authLogout().catch(() => {})
            localStorage.removeItem(AUTH_FLAG_KEY) // next boot is guest - skip authMe()
            setRehydrating(false)  // never leave the boot spinner armed post-logout
            setAccount(null)
            clearIdentity()       // prevent auto-rejoin on next boot
            // A fresh guest for the next person in this browser (2026-12-01): a new guest id and key. The old ones kept
            // an account's guest identity alive after sign-out (Arrivals showed "camilo" for a signed-out browser).
            localStorage.removeItem(GUEST_ID_KEY)
            saveGuestKey(null)
            // Reset the target city so the next guest join re-resolves it - via
            // IP now (no GPS prompt), rather than reusing the member's stale city.
            locPromiseRef.current = resolveLandingCity()
            // Clear all overlay state so authenticated screens don't re-mount
            // if the user re-enters the app as a guest in the same session.
            setShowConversations(false)
            setShowNotifications(false)
            setActiveDm(null)
            setViewingProfile(null)
            setStatus('onboarding')
            setShowProfileDrawer(false)
          }}
          onDeleteAccount={() => {
            // Account is already soft-deleted + session cleared by the API.
            // Mirror the same client-side teardown as Sign out - including
            // the sync state reset so the UI doesn't freeze on the profile
            // screen if push unregistration hangs.
            track('account_deleted')
            resetAnalytics()
            socketRef.current?.disconnect()
            socketRef.current = null
            unregisterPush().catch(() => {})
            localStorage.removeItem(AUTH_FLAG_KEY)
            setRehydrating(false)
            setAccount(null)
            clearIdentity()
            setShowConversations(false)
            setShowNotifications(false)
            setActiveDm(null)
            setViewingProfile(null)
            setStatus('onboarding')
            setShowProfileDrawer(false)
          }}
        />
      )}

      {showProfileDrawer && !showAuthScreen && showSettings && !account && (
        <div className="full-page">
          <div className="page-header">
            <BackButton onClick={() => setShowSettings(false)} />
            <span className="page-title">{t('settings', { ns: 'common' })}</span>
          </div>
          <div className="page-body me-page-body" ref={meGuestBodyRef}>
            <>
              {(() => {
                const [c1, c2] = avatarColors(profileNickInput || nickname)
                return (
                  <div className="me-card me-card--hero">
                    <div className="profile-avatar-row">
                      <span className="online-avatar profile-avatar-lg" style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}>
                        {(profileNickInput || nickname)[0]?.toUpperCase() ?? '?'}
                      </span>
                      <div className="me-hero-copy">
                        <h2 className="me-hero-name">{profileNickInput || nickname || 'Guest'}</h2>
                        <p className="me-hero-sub">{t('nickname.heroSub')}</p>
                      </div>
                    </div>
                  </div>
                )
              })()}
              <div className="me-card">
                <div className="modal-field">
                  <label className="modal-label">{t('nickname.label')}</label>
                  <input
                    className="modal-input"
                    type="text"
                    value={profileNickInput}
                    onChange={(e) => setProfileNickInput(e.target.value)}
                    maxLength={20}
                    placeholder={t('nickname.placeholder')}
                  />
                </div>
                <button
                  className="modal-submit btn-primary"
                  onClick={() => {
                    const trimmed = profileNickInput.trim()
                    if (trimmed) {
                      setNickname(trimmed)
                      nicknameRef.current = trimmed
                      saveIdentity(trimmed, channelId, city, cityTimezone ?? null)
                    }
                    setShowProfileDrawer(false)
                  }}
                  disabled={!profileNickInput.trim()}
                >{t('nickname.save')}</button>
              </div>
              {/* Appearance + Language — guests can pick their theme + language too. */}
              <div className="me-card">
                <AppearanceLanguageCard account={null} />
              </div>
              <div className="me-card">
                <div className="me-upgrade">
                  <p className="me-upgrade-hint">{t('nickname.upgradeHint')}</p>
                  <button className="me-upgrade-btn btn-primary" onClick={() => { setShowAuthScreenTab('signup'); setShowAuthScreen(true) }}>
                    {t('guestGate.createAccount')}
                  </button>
                  <p className="me-upgrade-signin-hint">{t('nickname.haveAccount')}</p>
                  <button className="me-upgrade-btn btn-secondary" onClick={() => { setShowAuthScreenTab('login'); setShowAuthScreen(true) }}>
                    {t('guestGate.signIn')}
                  </button>
                </div>
              </div>
              {myEventsLoaded && myEvents.length > 0 && (
                <div className="me-card">
                  <p className="me-section-label">{t('nickname.myEvents')}</p>
                  {myEvents.map(ev => (
                    <MyEventRow
                      key={ev.id}
                      event={ev}
                      cityTimezone={cityTimezone}
                      onSelect={() => { setShowProfileDrawer(false); handleSelectEvent(ev) }}
                      onDelete={async () => {
                        try {
                          await deleteEvent(ev.id, guest.guestId)
                          setMyEvents(prev => prev.filter(e => e.id !== ev.id))
                          setEvents(prev => prev.filter(e => e.id !== ev.id))
                          if (activeEvent?.id === ev.id) handleBackToCity()
                        } catch (_) {}
                      }}
                    />
                  ))}
                </div>
              )}
                <p className="profile-hint">{t('nickname.anonymous')}</p>
            </>
          </div>
        </div>
      )}

      {showProfileDrawer && showAuthScreen && (
        <AuthScreen
          guestId={guest?.guestId}
          guestNickname={nickname}
          initialTab={showAuthScreenTab}
          onSuccess={(user, isSignup) => {
            localStorage.setItem(AUTH_FLAG_KEY, '1') // skip useless authMe() 401 on next boot
            accountRef.current = user // sync ref so closures see updated identity immediately
            setAccount(user)
            arriveAsAccount(user)
            setShowAuthScreen(false)
            setShowProfileDrawer(false)
            if (isSignup) setShowAccountWelcome(true)
            identifyUser(user.id, { account_type: 'registered' })
            setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null })
            track('user_authenticated')
          }}
          onBack={() => setShowAuthScreen(false)}
          onForgotPassword={() => { setShowAuthScreen(false); setShowForgotPassword(true) }}
        />
      )}

      {showForgotPassword && (
        <ForgotPasswordScreen
          onBack={closeForgotPassword}
        />
      )}

      {/* Friend requests inbox - full-screen page */}
      {showFriendRequests && (
        <FriendRequestsScreen
          wsClient={socketRef.current}
          onBack={() => setShowFriendRequests(false)}
          onViewProfile={(uid) => { setShowFriendRequests(false); openProfile(uid, '') }}
        />
      )}

      {/* Notifications - full-screen page */}
      {showNotifications && (
        <NotificationsScreen
          onBack={() => setShowNotifications(false)}
          onOpenSettings={() => setShowNotifSettings(true)}
          incoming={liveNotif}
          only={notifOnly}
          onNavigate={openNotification}
        />
      )}

      {/* V6: notification preferences, their own page. */}
      {showNotifSettings && <NotificationSettings onBack={() => setShowNotifSettings(false)} />}

      {/* Edit event - full-screen page (reuses CreateEventPage in edit mode) */}
      {showEditEvent && activeEvent && (
        <CreateEventPage
          editEvent={activeEvent}
          channelId={channelId}
          guest={guest}
          nickname={activeNickname}
          cityTimezone={cityTimezone}
          account={account}
          onCreated={handleEventUpdated}
          onDeleted={handleEventDeleted}
          onBack={() => setShowEditEvent(false)}
        />
      )}

      {/* Going list modal - public, no auth gate */}
      {showGoingModal && (
        <div className="modal-overlay" onClick={() => setShowGoingModal(false)}>
          <div className="modal-panel going-modal" onClick={e => e.stopPropagation()}>
            <div className="modal-header">
              <span className="modal-title">
                <Icon name="people-outline" size={14} /> {goingList.length || (activeEvent && (eventParticipants[activeEvent.id] ?? 0))} {membersNoun === 'in this hangout' ? t('goingModal.inThisHangout') : t('goingModal.going')}
              </span>
              <button className="going-modal-close" onClick={() => setShowGoingModal(false)} aria-label={t('close', { ns: 'common', defaultValue: 'Close' })}><Icon name="close" size={18} /></button>
            </div>
            <div className="going-modal-body">
              {goingListLoading ? (
                <p className="going-modal-empty">{t('goingModal.loading')}</p>
              ) : goingList.length === 0 ? (
                <p className="going-modal-empty">{t('goingModal.empty')}</p>
              ) : (
                goingList.map(p => {
                  const isRegistered = p.accountType === 'registered'
                  const [c1, c2] = avatarColors(p.id)
                  const badgeKey = p.badges?.[0]
                  return (
                    <div
                      key={p.id}
                      className={`people-drawer-row${isRegistered ? ' people-drawer-row--tappable' : ''}`}
                      onClick={isRegistered ? () => { setShowGoingModal(false); openProfile(p.id, p.displayName) } : undefined}
                    >
                      {p.avatarUrl ? (
                        <img loading="lazy" src={thumbUrl(p.thumbAvatarUrl ?? p.avatarUrl)} className="online-avatar" alt="" />
                      ) : (
                        <span className="online-avatar" style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}>
                          {(p.displayName ?? '?')[0].toUpperCase()}
                        </span>
                      )}
                      <div className="people-drawer-content">
                        <span className="people-drawer-name">{p.displayName}</span>
                        {(badgeKey || p.vibe) && (
                          <div className="people-drawer-meta">
                            {badgeKey && <span className={`badge-pill badge-pill--${badgeKey}`}>{badgeLabel(badgeKey)}</span>}
                            {p.vibe && VIBE_META[p.vibe] && (
                              <span className="vibe-badge"><Icon name={VIBE_META[p.vibe].icon} size={12} /> {vibeLabel(p.vibe)}</span>
                            )}
                          </div>
                        )}
                      </div>
                    </div>
                  )
                })
              )}
            </div>
          </div>
        </div>
      )}

      {/* Guest gate - shown when a ghost user tries a member-only action */}
      {guestGate && (
        <SignUpSheet
          reason={guestGate.reason}
          city={guestGate.city ?? null}
          onClose={() => setGuestGate(null)}
          onAuth={(tab, action) => { setGuestGate(null); setGateAuth({ tab, action }) }}
        />
      )}
      {gateAuth && (
        <div className="su-auth">
          <AuthScreen
            guestId={guest?.guestId}
            guestNickname={nickname}
            initialTab={gateAuth.tab}
            onSuccess={(user, isSignup) => {
              localStorage.setItem(AUTH_FLAG_KEY, '1')
              accountRef.current = user
              setAccount(user)
              arriveAsAccount(user)
              if (isSignup) setShowAccountWelcome(true)
              identifyUser(user.id, { account_type: 'registered' })
              setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null })
              track('user_authenticated')
              // Which gated action converted (W5, same event as the app).
              track('guest_signup_completed', { action: gateAuth.action, method: isSignup ? 'signup' : 'signin' })
              setGateAuth(null)
            }}
            onBack={() => setGateAuth(null)}
            onForgotPassword={() => { setGateAuth(null); setShowForgotPassword(true) }}
          />
        </div>
      )}

      {/* Create event - full-screen page */}
      {showCreateEvent && (
        <CreateEventPage
          channelId={channelId}
          guest={guest}
          nickname={activeNickname}
          cityTimezone={cityTimezone}
          account={account}
          onCreated={handleEventCreated}
          onLimitReached={() => {
            setShowCreateEvent(false)
            setCreateFromDrawer(false)
            setShowEventLimitReached(true)
          }}
          onBack={closeCreateEvent}
        />
      )}

      {/* Create topic - full-screen page */}
      {(showCreateTopic || editTopic) && (
        <CreateTopicPage
          channelId={channelId}
          guest={guest}
          userLocation={userLocation}
          editTopic={editTopic}
          onCreated={handleTopicCreated}
          onUpdated={(t) => { setEditTopic(null); if (t) setActiveTopic(t) }}
          onGoToHangout={goToHangoutById}
          onBack={() => { setShowCreateTopic(false); setEditTopic(null) }}
        />
      )}

      {/* Challenge create / edit - orange-brand full-page modal. Same
          component handles both modes via the editChallenge prop. On create
          success, lands on the new challenge's detail page. On edit success,


      {/* Event limit reached - friendly full-page over the feed/drawer. */}
      {showEventLimitReached && (
        <EventLimitReachedScreen
          onClose={() => setShowEventLimitReached(false)}
          guest={guest}
          cityTimezone={cityTimezone}
          onSelectEvent={handleSelectEvent}
        />
      )}

      {/* Creation chooser bottom sheet - challenge (the new primary CTA) on
          top per the product spec, hangout (instant) in the middle, event

      {/* Topic chat - full-screen page */}
      {activeTopic && (
        <TopicChatPage
          topic={activeTopic}
          guest={guest}
          nickname={activeNickname}
          account={account}
          onBack={() => setActiveTopic(null)}
          onEdit={(t) => { setActiveTopic(null); setEditTopic(t) }}
          onDeleted={() => setActiveTopic(null)}
          onShareToCity={shareToMyCity}
          onShareToWorld={shareToWorld}
          socket={socketRef.current}
          sessionId={PAGE_SESSION_ID}
          onViewProfile={openProfile}
        />
      )}

      {/* Challenge chat - Phase 10 web-side detail screen. Reuses the
          topic-chat-page CSS skeleton for consistent layout; brand-orange
          accents come from the inline challenge-* classes (see App.css). */}
      {activeChallenge && (
        <ChallengeChatPage
          challenge={activeChallenge}
          guest={guest}
          nickname={activeNickname}
          account={account}
          onBack={() => {
            // Back returns to where the user came from (the challenges
            // browser is retired, as in the app).
            setActiveChallenge(null)
          }}
          onDeleted={() => setActiveChallenge(null)}
          onShareToCity={shareToMyCity}
          onShareToWorld={shareToWorld}
          onNeedAuth={(reason) => {
            // KEEP activeChallenge set so the challenge view stays mounted
            // underneath the guest-gate overlay (.full-page z-index:200).
            // After successful auth the gate closes and the user lands
            // right back on the originating challenge - no extra return-
            // path plumbing needed; the challenge was always there.
            setGuestGate({ reason })
          }}
          onOpenMyProfile={() => {
            // mode_required / mode_mismatch alert offers "Open my profile" -
            // the profile drawer is where you switch local/exploring.
            if (account?.id) {
              setActiveChallenge(null);
              setViewingProfile({ userId: account.id, nickname: account.display_name });
            }
          }}
          onOpenProfile={(userId, nickname) => {
            // PR27 - tapping a row in the channel-members modal opens that
            // user's public profile. Routes through the same openProfile
            // helper used by @mentions etc., so the ghost-viewer auth gate
            // applies uniformly. Close the challenge page so the profile
            // drawer lands on top of the city/now feed, matching the
            // tap-mention-on-now flow.
            setActiveChallenge(null);
            openProfile(userId, nickname ?? '');
          }}
          onSendDm={account ? async (targetUserId) => {
            // "Message creator" → standard DM. Reuses the same path the
            // profile card uses (createOrGetDirectConversation), so the DM
            // surfaces in the conversation drawer with the rest of the
            // user's chats - no special challenge-DM concept.
            try {
              const { conversation, otherUser } = await createOrGetDirectConversation(targetUserId)
              setActiveChallenge(null)
              setShowConversations(true)
              setActiveDm({ conversation, otherUser })
            } catch { /* silent */ }
          } : null}
          socket={socketRef.current}
          sessionId={PAGE_SESSION_ID}
        />
      )}

      {/* PR2 - "My challenge threads" index. Taps now route to the challenge
          channel (where the inline thread chat lives) - single surface, no



      {/* PR17 - "+X points!" popin once per page load when the user has
          unacknowledged score_events. */}
      <ChallengeResultLaunchGate
        account={account}
        refetchKey={challengeResultRefetchKey}
        onOpenLeaderboard={(scope) => {
          // Rank-row tap on the result reveal → leaderboard, scoped to that lens.
          openRanks({ tab: 'players', period: 'season', scope: scope === 'world' ? 'world' : 'city' })
        }}
      />
      {/* The points reward's victory screen: a medal or "See the ranking" opens that Ranks segment and period. */}
      <ScoreCelebrationLaunchGate
        account={account}
        refetchKey={celebrationRefetchKey}
        onOpenRanks={({ tab, period, scope }) => openRanks({ tab, period, scope })}
        onToast={(msg) => { setSuccessToast({ msg }); setTimeout(() => setSuccessToast(null), 2500) }}
      />

      {/* Scoring v2: the season's results, once a month. */}
      <SeasonResultGate account={account} onPlay={() => openDaily('challenge', { source: 'season_result' })} />

      {/* Desktop-only sidebar - always rendered to preserve 3-column layout */}
      <aside className="online-sidebar">
        <p className="online-sidebar-title">Online · {onlineUsers.length}</p>
        {onlineUsers.map((user) => {
          const [c1, c2] = avatarColors(user.nickname)
          return (
            <div key={user.id} className="sidebar-user">
              <span
                className="online-avatar"
                style={{ background: `linear-gradient(135deg, ${c1}, ${c2})` }}
                data-me={user.isMe ? 'true' : undefined}
              >
                {(user.nickname ?? '?')[0].toUpperCase()}
              </span>
              <span className="sidebar-user-name">
                {user.nickname}
                {user.isMe && <span className="sidebar-you"> (you)</span>}
              </span>
            </div>
          )
        })}
      </aside>

      {/* Lightbox */}
      {/* Guest got @mentioned while online - discreet, non-blocking signup nudge. */}
      {mentionNudge && !account && (
        <div className="mention-nudge" role="status">
          <span className="mention-nudge-text">You're getting mentioned! Create an account so you never miss it.</span>
          <button className="mention-nudge-btn" onClick={() => { setMentionNudge(false); setShowAuthScreenTab('signup'); setShowProfileDrawer(true); setShowAuthScreen(true) }}>{i18n.t('signUp', { ns: 'common' })}</button>
          <button className="mention-nudge-dismiss" onClick={() => setMentionNudge(false)} aria-label={i18n.t('a11y.dismiss', { ns: 'common' })}>×</button>
        </div>
      )}

      <Lightbox url={lightboxUrl} onClose={() => { setLightboxUrl(null); setLightboxMsg(null) }}
                onReport={lightboxMsg && lightboxMsg.imageUrl === lightboxUrl && !lightboxMsg.deletedAt
                  ? () => { setReportingPhoto(lightboxMsg); setLightboxUrl(null); setLightboxMsg(null) } : null} />
      <ChatPhotoReportSheet msg={reportingPhoto} onClose={() => setReportingPhoto(null)} />

      <ReactionBurstLayer
        bursts={reactionBursts}
        onDone={id => setReactionBursts(prev => prev.filter(b => b.id !== id))}
      />

      {/* Daily promo (SPEC 10.13): the one-time "feature your photos?" ask, never over the welcome. */}
      {!showAccountWelcome && <PromoAsk account={account} onAnswered={setAccount} />}

      {/* One-time congrats screen, shown right after account creation (signup only). */}
      {showAccountWelcome && account && (
        <AccountWelcome
          username={account.username ?? account.display_name ?? ''}
          onClose={() => setShowAccountWelcome(false)}
        />
      )}
    </div>
    {/* Comments on a Daily photo, from anywhere (above every screen and viewer). */}
    <PhotoCommentsHost />
    <LikesHost />
    {/* Who reacted to a chat message (a long press on a reaction pill, or the message menu). */}
    <ReactionsHost />
    </DailyContext.Provider>
  )
}

/** The heart under a question-of-the-day answer: a tap likes, a long press (or right click) opens who reacted. */
function HiHeart({ onOpenList, onClick, children, ...rest }) {
  const { handlers, spent } = useLongPress(onOpenList)
  return <button type="button" {...rest} {...handlers} onClick={(e) => { if (spent()) return; onClick?.(e) }}>{children}</button>
}
