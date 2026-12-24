/**
 * NotificationHandler - mounts in root layout, no UI rendered.
 *
 * Responsibilities:
 * 1. Configure foreground notification display - suppress alert when user is
 *    already viewing the relevant screen (avoids redundant banners)
 * 2. Listen for notification taps (background + killed → foreground)
 * 3. Handle cold-start notification routing (app opened from a push tap)
 * 4. Route to the correct screen based on notification payload
 *
 * Uses the `router` singleton from expo-router (works outside navigator hooks).
 */
import { useEffect, useRef } from 'react';
import * as Notifications from 'expo-notifications';
import { router } from 'expo-router';
import { Linking } from 'react-native';
import { useApp } from '@/context/AppContext';
import { setupNotificationChannel, setupNotificationCategories } from '@/services/push';
import { acceptFriendRequest, declineFriendRequest } from '@/api/friendRequests';
import { refreshFriends } from '@/features/friends/store';
import { resolveHangoutJoinRequest } from '@/api/topics';
import { acceptInvitation, ignoreInvitation, acceptChallenge } from '@/api/challenges';
import { sendWave } from '@/api/members';
import { track } from '@/services/analytics';
import { parseSharedHiladsLink, sharedLinkRoute } from '@/lib/sharedLink';
import { isContentPush, requestFresh } from '@/lib/freshness';
import { blockReview, notePushOpened } from '@/features/review/review';

// ── Cold-start notification - resolved at module load ─────────────────────────
// Start this promise immediately when the module is first imported, BEFORE any
// component mounts. This gives it the maximum time to resolve and lets
// useAppBoot await it before deciding where to redirect on boot.

const _coldStartPromise = Notifications.getLastNotificationResponseAsync().catch(() => null);

// Cold-start is consumed exactly once across BOTH callers (useAppBoot via
// getColdStartNotificationRoute, and the component mount effect). The guard
// prevents double navigation AND double side-effects (e.g. an Accept action
// button firing its API call twice).
let _coldStartConsumed = false;

/**
 * Resolve the cold-start notification once. For a plain tap it returns the deep
 * link; for an action button (Join / Accept / Decline) it performs the action's
 * side-effect and returns the route to land on afterwards. Returns null if there
 * was no cold-start notification, or if it was already consumed by the other caller.
 */
async function consumeColdStart(): Promise<string | null> {
  const response = await _coldStartPromise;
  if (!response || _coldStartConsumed) return null;
  _coldStartConsumed = true;
  const data     = response.notification.request.content.data as NotifData;
  const actionId = response.actionIdentifier;
  if (actionId === 'accept' || actionId === 'decline' || actionId === 'join' || actionId === 'ignore') {
    return handleNotificationAction(data, actionId);
  }
  if (openAdminAlert(data)) return null;
  const route = resolveRoute(data);
  if (route) trackOpened(data, true);
  return route;
}

/**
 * Returns the route the user should land on if they cold-started the app by
 * tapping a push notification (or an action button on it), or null otherwise.
 */
export async function getColdStartNotificationRoute(): Promise<string | null> {
  const route = await consumeColdStart();
  console.log('[push-nav] cold-start notification check → route:', route ?? 'none');
  return route;
}

// ── Active screen + account state ────────────────────────────────────────────
// Module-level mutable ref so the notification handler (called outside React)
// can read the current state without a closure/stale reference.

const activeScreen = {
  dmId:      null as string | null,
  eventId:   null as string | null,
  accountId: null as string | null, // current logged-in user - used to reject own-sender pushes
};

// ── Foreground display strategy ───────────────────────────────────────────────
// Suppress alert + sound when the user is already viewing the relevant screen.
// Always update the badge so the count stays accurate.

type NotifData = {
  type?:            string;
  /** The admin's moderation alert ('admin_photo'): the photo in Back office › Photos. */
  adminUrl?:        string;
  /** Hi answer like / reply (2026-12-20): where it happened and the answer. */
  scope?:           string;
  messageId?:       string;
  conversationId?:  string;
  eventId?:         string;
  topicId?:         string;
  channelId?:       string;
  senderName?:      string;
  senderUserId?:    string; // set by backend for dm_message - used to reject own-sender pushes
  accepterUserId?:  string; // friend_request_accepted - the user who tapped Accept
  accepterName?:    string;
  requestId?:       string; // friend_request_received - id of the FriendRequest row
  viewerId?:        string;
  actorId?:         string;
  actorName?:       string;
  vibeId?:          number;
  challengeId?:     string; // challenge_invitation / group_join / …
  invitationId?:    string; // challenge_invitation - id of the invitation row
  inviterName?:     string;
  deepLink?:        string; // admin push broadcast - a raw in-app path to open on tap
  tab?:             string; // daily_morning / daily_reminder: "compare" once 2 countries answered
  link?:            string; // the inbox's in-app deep link (server, NotificationCategory::deepLink): any type without a route here
  proofId?:         string;
  date?:            string;
};

/** The server's in-app link for this push (an in-app path only), else null. */
function serverLink(data: NotifData): string | null {
  return typeof data.link === 'string' && data.link.startsWith('/') ? data.link : null;
}

// Admin push broadcasts carry a raw path in data.deepLink (e.g. the "Deep link"
// field on /admin/push) instead of a typed id. Normalize a slug-prefixed
// challenge/event/topic link to its clean id (matching the shared-link parser),
// and pass any other in-app path through as-is.
function deepLinkRoute(data: NotifData): string | null {
  const dl = data.deepLink;
  if (typeof dl !== 'string' || !dl.startsWith('/')) return null;
  // The web's All challenges page (/challenges, any locale) is the app's /daily/archive (2026-12-05: a push
  // with that link landed on "not found"; universal links already went through +native-intent).
  if (/^\/(?:[a-z]{2}(?:-[a-z]{2,4})?\/)?challenges\/?(?:\?|$)/i.test(dl)) return '/daily/archive?source=push';
  if (/^\/daily\/archive\/?(?:\?|$)/.test(dl)) return dl.includes('?') ? dl : '/daily/archive?source=push';
  const parsed = parseSharedHiladsLink('https://hilads.live' + dl);
  return parsed ? sharedLinkRoute(parsed) : dl;
}

Notifications.setNotificationHandler({
  handleNotification: async (notification) => {
    const data = notification.request.content.data as NotifData;

    // Suppress push notifications that were sent by the current user.
    // This handles the case where a push token was re-assigned across accounts
    // (e.g. two accounts on one device) and a push intended for the recipient
    // arrives on the sender's device instead.
    const sentByMe = !!data.senderUserId && data.senderUserId === activeScreen.accountId;

    // Suppress if user is actively viewing the exact thread
    const suppress =
      sentByMe ||
      (data.type === 'dm_message'    && !!data.conversationId && data.conversationId === activeScreen.dmId) ||
      (data.type === 'event_message' && !!data.eventId        && data.eventId        === activeScreen.eventId);

    // SDK 53 / expo-notifications 0.31 split shouldShowAlert into
    // shouldShowBanner (top-of-screen toast) and shouldShowList (notif center).
    // Both must be set to keep prior behavior of "show the notification UI
    // unless the user is already looking at the conversation".
    return {
      shouldShowBanner: !suppress,
      shouldShowList:   !suppress,
      shouldPlaySound:  !suppress,
      shouldSetBadge:   true,
    };
  },
});

// ── Route resolver ────────────────────────────────────────────────────────────

// Handle an action button tapped on a push notification. Performs the side-effect
// (API call) and returns the route to navigate to afterwards, or null to stay put.
// Best-effort - API failures are logged, never thrown.
function handleNotificationAction(data: NotifData, action: string): string | null {
  console.log('[push-action]', action, '| type:', data.type ?? '(none)');
  track('notification_action', { type: data.type ?? 'unknown', action });

  // "Join" on a new-event push → open the event and auto-join there (the event
  // screen owns the join logic, so the button just deep-links with autojoin=1).
  if (action === 'join') {
    return data.type === 'new_event' && data.eventId ? `/event/${data.eventId}?autojoin=1` : null;
  }

  // Wave 👋 → "Wave back" from the push: wave in the background, stay put.
  if (action === 'wave_back' && (data.type === 'wave' || data.type === 'welcome') && data.actorId) {
    sendWave(data.actorId, 'push')
      .then(r => { track('wave_sent', { source: 'push', back: r.back }); if (r.back) track('wave_returned', { source: 'push' }); })
      .catch(err => console.warn('[push-action] wave back failed:', String(err)));
    return null;
  }

  if (data.type === 'friend_request_received' && data.requestId) {
    const p = action === 'accept' ? acceptFriendRequest(data.requestId) : declineFriendRequest(data.requestId);
    p.then(() => { track(action === 'accept' ? 'friends_request_accepted' : 'friends_request_declined', { where: 'push' }); refreshFriends(); })
     .catch(err => console.warn('[push-action] friend request failed:', String(err)));
    return null; // friend request resolves in-place; no navigation
  }

  if (data.type === 'join_request' && data.topicId && data.requestId) {
    resolveHangoutJoinRequest(data.topicId, data.requestId, action === 'accept' ? 'accept' : 'reject')
      .catch(err => console.warn('[push-action] join request failed:', String(err)));
    // After accepting, open the hangout so the host sees it actually worked.
    return action === 'accept' ? `/topic/${data.topicId}` : null;
  }

  // New-challenge offer (cross-city target / your-city new). Accept joins it
  // server-side, then deep-links to the challenge so the user lands on it.
  if (action === 'accept'
      && (data.type === 'challenge_international_target' || data.type === 'new_challenge')
      && data.challengeId) {
    acceptChallenge(data.challengeId)
      .catch(err => console.warn('[push-action] challenge accept failed:', String(err)));
    return `/challenge/${data.challengeId}`;
  }

  // Personal challenge invitation. Accept joins the group challenge server-side
  // and we deep-link to the challenge so the invitee lands in it.
  // Ignore is silent.
  if (data.type === 'challenge_invitation' && data.invitationId) {
    if (action === 'accept') {
      acceptInvitation(data.invitationId)
        .catch(err => console.warn('[push-action] invitation accept failed:', String(err)));
      return data.challengeId ? `/challenge/${data.challengeId}` : null;
    }
    if (action === 'ignore') {
      ignoreInvitation(data.invitationId)
        .catch(err => console.warn('[push-action] invitation ignore failed:', String(err)));
      return null;
    }
  }

  return null;
}

/** Analytics for a push that opened the app, with its type (cold start included). */
function trackOpened(data: NotifData, coldStart: boolean) {
  track('notification_opened', { type: data.type ?? 'unknown', cold_start: coldStart });
  if (typeof data.type === 'string' && data.type.startsWith('daily_')) {
    track('daily_notification_opened', { type: data.type, challenge_date: (data as { date?: string }).date ?? null, cold_start: coldStart });
  }
}

/**
 * The admin's "[Admin] New photo to check" opens the photo in the moderation queue (the back
 * office, in the browser), not in the app's feed. True when it was one.
 */
function openAdminAlert(data: NotifData): boolean {
  if (data.type !== 'admin_photo') return false;
  if (typeof data.adminUrl === 'string' && /^https:\/\//.test(data.adminUrl)) {
    Linking.openURL(data.adminUrl).catch(() => {});
  }
  return true;
}

/** The route a push opens; Today and a Daily sheet also get the push type, for analytics. */
function resolveRoute(data: NotifData): string | null {
  const route = resolvePushRoute(data);
  if (route && (route.startsWith('/daily/') || route.startsWith('/(tabs)/today')) && route.includes('?source=push') && typeof data.type === 'string') {
    return `${route}&push_type=${encodeURIComponent(data.type)}`;
  }
  return route;
}

function resolvePushRoute(data: NotifData): string | null {
  switch (data.type) {
    case 'dm_message':
      if (data.conversationId) {
        // conv param tells DM screen to open by conversationId directly (skip findOrCreateDM).
        // id segment is also the conversationId - only used as a URL segment / display key.
        const namePart = data.senderName ? `&name=${encodeURIComponent(data.senderName)}` : '';
        console.log('[push-nav] tapped DM notification with conversationId=', data.conversationId);
        return `/dm/${data.conversationId}?conv=${encodeURIComponent(data.conversationId)}${namePart}`;
      }
      return '/chats';

    case 'event_message':
    case 'event_join':
      if (data.eventId) return `/event/${data.eventId}`;
      return '/(tabs)/events';

    case 'new_event':
      if (data.eventId) return `/event/${data.eventId}`;
      return '/(tabs)/events';

    // A like or a reply on my Hi answer shared in World (2026-12-20): the chat where it happened, on the answer.
    case 'hi_answer_like':
    case 'hi_answer_reply':
    // A reaction on my answer (the new question format, 2026-12-24): there too.
    case 'hi_answer_react':
      return `/channel?scope=${data.scope === 'city' ? 'city' : 'world'}${typeof data.messageId === 'string' ? `&message=${encodeURIComponent(data.messageId)}` : ''}`;

    // "Mexico and Indonesia answered today's question": the question screen, on the others' answers.
    case 'hi_world_answered': {
      const cid = typeof data.channelId === 'string' ? data.channelId.replace(/^city_/, '') : '';
      return cid ? `/hi-question?cityId=${cid}&entry=push` : '/channel?scope=city';
    }

    case 'mention':
      // Route to the exact channel the mention happened in.
      if (data.challengeId)          return `/challenge/${data.challengeId}`;
      if (data.eventId)              return `/event/${data.eventId}`;
      if (data.topicId)              return `/topic/${data.topicId}`;
      // The chat names its scope (2026-12-02): a city mention opens the city chat even if World was the last
      // one shown (the scope is app-wide), a World mention opens World.
      if (data.channelId === 'world') return '/channel?scope=world';
      return '/channel?scope=city'; // city chat (the user's current city channel)

    case 'topic_message':
    case 'new_topic':
      if (data.topicId) return `/topic/${data.topicId}`;
      return '/(tabs)/events';

    case 'join_request':
      // Tapping the body (not an Accept/Decline action) opens the hangout, where
      // the request shows inline with Accept/Reject. Action buttons are handled
      // separately in handleNotificationAction.
      if (data.topicId) return `/topic/${data.topicId}`;
      return null;

    case 'channel_message':
    case 'city_join':
      // Deep link to the city chat tab - the user's current city channel.
      return '/(tabs)/chat';

    case 'vibe_received':
      // Open own profile on the Vibes tab - that's where the new vibe is visible.
      return '/(tabs)/me?tab=vibes';

    case 'profile_view':
      // Navigate to the viewer's profile so the recipient can see who visited.
      if (data.viewerId) return `/user/${data.viewerId}`;
      return null;

    case 'friend_request_received':
      // Open the inbox so the user can accept/decline.
      return '/friend-requests';

    case 'friend_request_accepted':
      // Open the accepter's profile - the recipient just gained a friend.
      if (data.accepterUserId) return `/user/${data.accepterUserId}`;
      return '/(tabs)/me?tab=friends';

    case 'friend_added':
      // Legacy notification rows from before the request flow shipped.
      // Keep deep-linking to the adder's profile so old pushes still work.
      if (data.senderUserId) return `/user/${data.senderUserId}`;
      return null;

    case 'challenge_invitation':
      // Tap on the body (no action button) → open the challenge page; user can
      // take it on there with the standard CTA. Action buttons (Accept / Ignore)
      // are handled separately in handleNotificationAction.
      if (data.challengeId) return `/challenge/${data.challengeId}`;
      return null;

    case 'challenge_international_target':
    case 'new_challenge':
      // Tap on the body → open the challenge. The "Accept the challenge" action
      // button is handled separately in handleNotificationAction (auto-accept).
      if (data.challengeId) return `/challenge/${data.challengeId}`;
      return null;

    case 'challenge_message':
      // New message in a challenge channel - deep link to that channel's
      // chat. The per-channel ChallengeNotificationPill controls who gets
      // the push in the first place, so by definition the recipient opted
      // into being pulled back here.
      if (data.challengeId) return `/challenge/${data.challengeId}`;
      return null;

    case 'challenge_proof_submitted':
      // Creator tapped "new proof to review" → open the challenge AND auto-open
      // the submissions gallery (reviewProof=1), so they land straight on the
      // photos to pick the winner from.
      if (data.challengeId) return `/challenge/${data.challengeId}?reviewProof=1`;
      return null;

    case 'challenge_group_join':
      // Someone joined the creator's challenge → open it.
      if (data.challengeId) return `/challenge/${data.challengeId}`;
      return null;

    case 'daily_morning':
    case 'daily_reminder':
      // Daily Challenge pushes (no challengeId on purpose) → the challenge,
      // or the compare view once 2 countries answered (data.tab, set at send time).
      return data.tab === 'compare' ? '/daily/countries?source=push' : '/daily/today?source=push';

    case 'daily_vote_reminder':
      // Posted but no vote yet: the Compare tab, where the other cities are.
      return '/daily/countries?source=push';

    case 'daily_top10':
      // My proof entered today's top 10 → Ranks › Photos › Today (V6).
      return '/ranks?tab=photos&period=today&source=push';

    case 'daily_proposal_approved':
    case 'daily_proposal_rejected':
      // My challenge proposal was approved (V2-05) or rejected (the reason in the push) → its status.
      return '/daily/proposals';

    case 'daily_proposal_day':
      // Today is my challenge → Today, its card.
      return '/(tabs)/today?source=push';

    case 'daily_proposal_result': {
      // How many completed my challenge → that day's sheet.
      const day = (data as { date?: string }).date;
      return day && /^\d{4}-\d{2}-\d{2}$/.test(day) ? `/daily/${day}?source=push` : '/daily/today?source=push';
    }

    case 'daily_twist_picked':
      // My Local Twist proposal was picked → its status screen.
      return '/daily/twist';

    case 'daily_first_vote':
    case 'daily_new_photo': {
      // My proof got its first vote (prompt 12), or someone just played → that photo.
      const { date, proofId } = data as { date?: string; proofId?: string };
      const day = date && /^\d{4}-\d{2}-\d{2}$/.test(date) ? date : 'today';
      // Today's photos on that photo, the others after (a photo of another day opens on its challenge).
      return proofId ? `/daily/photos?source=push&proof=${encodeURIComponent(proofId)}` : `/daily/${day}?source=push`;
    }

    case 'photo_comment':
    case 'photo_mention': {
      // A comment on a photo (mine, one I commented, or mentioning me) → the photo with its comments open on it.
      const { date, proofId, commentId } = data as { date?: string; proofId?: string; commentId?: number };
      const day = date && /^\d{4}-\d{2}-\d{2}$/.test(date) ? date : 'today';
      return proofId ? `/daily/${day}?source=push&proof=${encodeURIComponent(proofId)}&comment=${commentId ?? ''}` : '/notifications';
    }

    // Someone checked my profile (one or several, 2026-12-20): Profile visitors, never only the last one.
    case 'profile_view':
      return '/profile-visitors?source=notification';

    case 'daily_vote':
    case 'daily_twist_completed': {
      // Someone liked my photo / did my Local Twist → that photo.
      const day = data.date && /^\d{4}-\d{2}-\d{2}$/.test(data.date) ? data.date : 'today';
      return data.proofId ? `/daily/${day}?source=push&proof=${encodeURIComponent(data.proofId)}` : '/notifications';
    }

    case 'daily_admin':
      // The admin's "New photo published": a Daily photo opens on it (older pushes: the inbox).
      return data.proofId ? `/daily/photos?source=push&proof=${encodeURIComponent(data.proofId)}` : '/notifications';

    case 'daily_result':
      // Yesterday's results → Ranks › Photos › Yesterday.
      return serverLink(data) ?? '/ranks?tab=photos&period=yesterday&source=push';

    case 'daily_rank':
      // A rank-up → this season's players (the server's link has the period, scope and city).
      return serverLink(data) ?? '/ranks?tab=players&period=season&source=push';

    // Scoring v2: the season's end and results → its players; the rewards → the Passport.
    case 'daily_season_ending':
      return '/ranks?tab=players&period=season&source=push';
    case 'daily_season_result':
      return '/ranks?tab=players&period=alltime&source=push';
    case 'daily_perfect_week':
      return '/(tabs)/passport?focus=week';
    // A photo a moderator removed (2026-12-21) → the Photo rules page.
    case 'daily_photo_removed':
      return '/photo-rules?source=notification';
    // A player poll (2026-12-21): Hi World, the poll on top.
    case 'hilads_poll':
      return '/(tabs)/chat?scope=world&poll=1';
    // The invite steps → "Bring your crew" (the friends and their status).
    case 'daily_friend_signed_up':
    case 'daily_friend_joined':
    case 'daily_crew_bonus':
      return '/invite';

    case 'daily_local_pass':
      // A new stamp → the Passport.
      return '/(tabs)/passport';

    case 'city_here':
    case 'world_arrival':
      // @here in my city / a friend landed somewhere → the chat.
      return '/(tabs)/chat';

    case 'join_request_accepted':
      if (data.topicId) return `/topic/${data.topicId}`;
      return serverLink(data) ?? '/notifications';

    // Friends today (2026-12-23): a friend's photo (side by side once I posted, else "post yours to see theirs").
    case 'friend_posted':
    case 'friend_posted_group':
    case 'friend_nudge':
    case 'friend_streaks_ending': {
      track('friend_posted_push_opened', { type: data.type });
      const actor = (data as { actorId?: string }).actorId;
      if (data.type === 'friend_posted' && typeof actor === 'string' && /^[a-f0-9]{32}$/.test(actor)) return `/friend-today/${actor}?source=push`;
      return '/(tabs)/today';
    }

    case 'daily_digest': {
      // The digest can arrive the day after (cap reached) → its own date.
      const date = (data as { date?: string }).date;
      return date && /^\d{4}-\d{2}-\d{2}$/.test(date) ? `/daily/${date}?source=push` : '/daily/today?source=push';
    }

    default:
      // Any other challenge_* notification that carries a challengeId still
      // opens the challenge rather than dead-ending.
      if (data.challengeId) return `/challenge/${data.challengeId}`;
      // Admin push broadcast with a "Deep link" path (no typed id) → open it; else the server's
      // in-app link (the inbox's), else the inbox itself: a tap never just reopens the app where it was.
      return deepLinkRoute(data) ?? serverLink(data) ?? '/notifications';
  }
}

// ── Component ─────────────────────────────────────────────────────────────────

export function NotificationHandler() {
  const { booting, account, activeDmId, activeEventId } = useApp();
  const pendingRoute = useRef<string | null>(null);

  // Keep module-level state in sync with React context
  // (runs on every render, which is intentional - no useEffect needed)
  activeScreen.dmId      = activeDmId;
  activeScreen.eventId   = activeEventId;
  activeScreen.accountId = account?.id ?? null;

  // Ref so the tap listener (set up once in useEffect([])) can read the current
  // booting value without a stale closure. Needed for background→foreground taps
  // where booting is already false by the time the notification is tapped.
  const bootingRef = useRef(booting);
  useEffect(() => { bootingRef.current = booting; }, [booting]);

  // On mount: set up channel + register cold-start route as fallback
  // (useAppBoot handles the actual navigation for returning users;
  //  this covers new-user / geo-flow paths where boot doesn't redirect)
  useEffect(() => {
    setupNotificationChannel();
    setupNotificationCategories();

    consumeColdStart().then(route => {
      if (route) {
        console.log('[push-nav] cold-start route stored in pendingRoute:', route);
        pendingRoute.current = route;
      }
    });

    // Foreground received listener - logs incoming notifications while app is open
    const receivedSub = Notifications.addNotificationReceivedListener(notification => {
      const data = notification.request.content.data as NotifData;
      // A new photo, vote, comment or result while the app is open: the lists it belongs to fetch again.
      if (isContentPush(data.type)) requestFresh('push');
      const sentByMe = !!data.senderUserId && data.senderUserId === activeScreen.accountId;
      console.log('[notif] foreground notification received:',
        notification.request.content.title,
        '| type:', data.type ?? '(none)',
        '| sentByMe:', sentByMe,
        '| suppress:', sentByMe || (
          (data.type === 'dm_message'    && !!data.conversationId && data.conversationId === activeScreen.dmId) ||
          (data.type === 'event_message' && !!data.eventId        && data.eventId        === activeScreen.eventId)
        ),
      );
    });

    // Live tap listener (background → foreground, or foreground tap)
    // IMPORTANT: reads bootingRef.current (not the closed-over `booting`) so
    // background→foreground taps correctly see booting=false and navigate directly.
    const sub = Notifications.addNotificationResponseReceivedListener(response => {
      const data  = response.notification.request.content.data as NotifData;
      notePushOpened();
      if (data.type === 'daily_photo_removed') blockReview('removed_photo');
      // Tapped from the background: the lists behind the screen it opens fetch again too (Today's
      // photos, the sheets, the ranks), so going back never shows the old list.
      if (isContentPush(data.type)) requestFresh('push');

      // Action button tapped (Join / Accept / Decline) → run its side-effect,
      // then navigate to the route it returns (Join → event, Accept → hangout).
      const actionId = response.actionIdentifier;
      if (actionId === 'accept' || actionId === 'decline' || actionId === 'join' || actionId === 'ignore') {
        const actionRoute = handleNotificationAction(data, actionId);
        if (actionRoute) {
          if (bootingRef.current) pendingRoute.current = actionRoute;
          else router.push(actionRoute as Parameters<typeof router.push>[0]);
        }
        return;
      }

      console.log('[push-nav] notification tapped | type:', data.type ?? '(none)',
        '| conversationId:', data.conversationId ?? '-',
        '| eventId:', data.eventId ?? '-');
      if (openAdminAlert(data)) return;
      const route = resolveRoute(data);
      console.log('[push-nav] resolved route:', route ?? 'none - ignoring');
      if (!route) return;
      trackOpened(data, false);
      if (bootingRef.current) {
        console.log('[push-nav] app still booting - storing route for deferred navigation:', route);
        pendingRoute.current = route;
      } else {
        console.log('[push-nav] navigating to:', route);
        router.push(route as Parameters<typeof router.push>[0]);
      }
    });

    return () => { receivedSub.remove(); sub.remove(); };
   
  }, []);

  // Execute deferred navigation once boot completes
  useEffect(() => {
    if (!booting && pendingRoute.current) {
      const route = pendingRoute.current;
      pendingRoute.current = null;
      setTimeout(() => {
        router.push(route as Parameters<typeof router.push>[0]);
      }, 100);
    }
  }, [booting]);

  return null;
}
