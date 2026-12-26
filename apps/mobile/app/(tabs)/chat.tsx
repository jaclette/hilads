/**
 * City channel screen - faithful port of the web "ready" state.
 *
 * Web source: App.jsx (status === 'ready'), index.css (.chat-header, .messages, .input-bar)
 *
 * Header mirrors web renderCityHero() on mobile:
 *   Logo icon → city name + flag → online count pill ("N hanging out" / "live now")
 *
 * Messages mirror web feed: system pills, regular messages with avatar + author + grouped bubbles.
 * Input mirrors web .input-bar: pill input, image button, send button.
 */

import { useCallback, useRef, useEffect, useState, useMemo } from 'react';
import {
  View, Text, FlatList, ActivityIndicator,
  StyleSheet, Keyboard, Platform,
  TouchableOpacity, Animated, Alert, ScrollView,
} from 'react-native';
import { thumbUrl } from '@/lib/imageThumb';
import { formatSmartTime , isSameDay, formatDateLabel, toMs } from '@/lib/messageTime';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useRouter, useFocusEffect, useLocalSearchParams, useSegments } from 'expo-router';
import { consumeCityFeedRefresh } from '@/lib/cityFeedRefresh';
import { consumeWorldScopeOpen } from '@/lib/worldScopeOpen';
import { useScope } from '@/context/ScopeContext';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { useApp } from '@/context/AppContext';
import { canAccessProfile } from '@/lib/profileAccess';
import { localizeCityName, shortCityName } from '@/i18n/cityName';
import { useMessages } from '@/hooks/useMessages';
import { fetchMessages, sendMessage, sendImageMessage, toggleChannelReaction } from '@/api/channels';
import { fetchWorldMessages, sendWorldMessage, toggleWorldReaction, fetchWorldArrivals, markChannelRead, fetchUnreadState, type WorldArrival } from '@/api/world';
import { liveBadgeTab, markerIndex } from '@/features/hi/unread';
import { fetchCityEvents, fetchCanCreateEvent } from '@/api/events';
import type { HiladsEvent , Message, ReplyRef, MentionRef } from '@/types';
import { socket } from '@/lib/socket';
import { track } from '@/services/analytics';
import { reactionEmitter, EMOJI_TO_TYPE } from '@/lib/reactionEmitter';
import { ChatMessage } from '@/features/chat/ChatMessage';
import { ChatInput } from '@/features/chat/ChatInput';
import { MessageActionSheet } from '@/features/chat/MessageActionSheet';
import { ArrivalsSheet } from '@/features/chat/ArrivalsSheet';
import * as Clipboard from 'expo-clipboard';
import { useDailyToday } from '@/hooks/useDaily';
import { isDailyCard } from '@/lib/dailyEvents';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { Space, Border, FontSizes, Spacing, Radius, buildCityUrl, type ThemeColors } from '@/constants';
import { Avatar, Banner, Button, EmptyState, IconButton, ListRow, Screen, ScreenHeader, Segmented, Sheet, SheetFlatList, SheetTitle, SpeechBubble, BubbleText, BubbleFlag, HelloLine } from '@/ui';
import { cityGreeting } from '@/i18n/greetings';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { shareLink } from '@/lib/shareLink';
import { KeyboardAvoidingView } from 'react-native-keyboard-controller';
import { useEventFeature } from '@/features/event/seasonal';
import { openReactions } from '@/features/chat/ReactionsSheet';
import { NextPlanRow, PlanLine, QuestionCard, ScrollToLatest, UnreadMarker, WinnerNewsLine } from '@/features/chat/HiRows';
import { HiWorldPhotoCard } from '@/features/chat/HiWorldPhotoCard';
import { HiButton } from '@/features/hi/HiButton';
import { MuteButton } from '@/features/hi/MuteButton';
import { openHi } from '@/features/hi/open';
import type { HiHeader } from '@/api/channels';
import { StackedFaces } from '@/features/members/StackedFaces';
import { PollCard } from '@/features/hi/PollCard';
import { fetchActivePoll, type Poll } from '@/api/polls';
import { answerStarted, isFirstDay, questionSeen, type AnswerEntry } from '@/features/hi/questionEvents';

// ── EventBannerStrip - ephemeral overlay above the input ─────────────────────
// Appears when a new event is broadcast via WS. Auto-dismissed after 10 s.
// Throttled: max once every 2 minutes per session.

interface BannerProps {
  title:     string;
  eventId:   string;
  onDismiss: () => void;
}

function EventBannerStrip({ title, eventId, onDismiss }: BannerProps) {
  const styles  = useThemedStyles(makeStyles);
  const router  = useRouter();
  const { t }   = useTranslation('chat');
  const opacity = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    Animated.timing(opacity, { toValue: 1, duration: 220, useNativeDriver: true }).start();
  }, [opacity]);

  function handleJoin() {
    onDismiss();
    router.push(`/event/${eventId}`);
  }

  return (
    <Animated.View style={[styles.notice, { opacity }]}>
      <Banner icon="calendar-outline" text={t('bannerNewEvent', { title })} action={{ label: t('join'), onPress: handleJoin }}
              onClose={onDismiss} closeLabel={t('close', { ns: 'common' })} />
    </Animated.View>
  );
}

// ── Flag emoji - mirrors web cityFlag() ──────────────────────────────────────

function cityFlag(countryCode?: string): string {
  if (!countryCode || countryCode.length !== 2) return '';
  return [...countryCode.toUpperCase()]
    .map(c => String.fromCodePoint(0x1F1E6 + c.charCodeAt(0) - 65))
    .join('');
}


// ── Screen ────────────────────────────────────────────────────────────────────
// Tab bar is in-flow (flex-column sibling), so the screen content area ends
// exactly at the tab bar top. No paddingBottom needed on the SafeAreaView.
// ChatInput uses elevation: 30 to render above the tab bar's upward shadow.

export default function ChatTab() {
  const styles = useThemedStyles(makeStyles);
  const inTabs = useSegments()[0] === '(tabs)';
  const { colors } = useTheme();
  // Hi's question card (2026-12-01): ?question=<message id> opens the chat on today's question; &answer=1 also
  // starts the reply to it (the keyboard comes up, the question quoted above the composer).
  // ?scope=city|world: the chat was picked on Hi (a bubble, the card, search): no automatic switch to World.
  const linkParams = useLocalSearchParams<{ question?: string; answer?: string; scope?: string; message?: string; poll?: string; from?: string }>();

  const router = useRouter();
  const { t, i18n } = useTranslation('chat');
  const {
    city, identity, sessionId, account,
    unreadDMs, setUnreadDMs,
    clearEventChatCounts,
    bootstrapData,
  } = useApp();
  const nickname = account?.display_name ?? identity?.nickname ?? '';
  // The Hi chat (2026-11-23 rebuild): the header's live counts, the unread marker, scroll-to-latest.
  const [hiCounts, setHiCounts] = useState<HiHeader | null>(null);
  const [unreadMark, setUnreadMark] = useState(0);
  // The first unread message (the server's), where the marker goes and the chat opens.
  const [markerAt, setMarkerAt] = useState<string | null>(null);
  const firstUnread = useRef<{ city: string | null; world: string | null }>({ city: null, world: null });
  const [awayFromLatest, setAwayFromLatest] = useState(false);
  const [newBelow, setNewBelow] = useState(0);

  // Online count - fallback "live now" until presence data arrives.
  //   presenceSnapshot   → sent only to US when we (re)join the room (initial value)
  //   onlineCountUpdated → sent to EXISTING members when someone else joins/leaves
  // We must listen to BOTH: snapshot alone never updates once we're in the room,
  // so the count would freeze at our join value until an app restart.
  const [, setOnlineCount] = useState<number | null>(null);

  useEffect(() => {
    const cid = city?.channelId;
    if (!cid) return;
    // Server echoes cityId as an integer (e.g. 1); native channelId is a string
    // ("1"). Coerce + match so we ignore events for other cities the socket may
    // still be in before server-side cleanup.
    const matches = (d: Record<string, unknown>) =>
      String(d.cityId) === cid || String(d.channelId) === cid;

    const offSnap = socket.on('presenceSnapshot', (data: Record<string, unknown>) => {
      if (!matches(data)) return;
      const next = typeof data.count === 'number' ? data.count
                 : Array.isArray(data.users) ? data.users.length
                 : null;
      if (next !== null) setOnlineCount(next);
    });
    const offCount = socket.on('onlineCountUpdated', (data: Record<string, unknown>) => {
      if (!matches(data)) return;
      if (typeof data.count === 'number') setOnlineCount(data.count);
    });
    return () => { offSnap(); offCount(); };
  }, [city?.channelId]);

  const channelId = city?.channelId ?? '';

  // ── World channel (global companion channel) ──
  // channelScope toggles the FEED between the city and the global World channel.
  // City presence/typing stay on the city (channelId unchanged); World is an
  // overlay feed on activeChannelId. Unread badges are symmetric.
  // App-wide scope (header selector, SPEC 9.1): shared with Today and Map.
  const { scope: channelScope, setScope: setChannelScope } = useScope();
  const [worldUnread,  setWorldUnread]  = useState(0);
  const [cityUnread,   setCityUnread]   = useState(0);
  // Total city members - gates the header pill: with <2 nearby we show a
  // "N members" pill instead, and hide it entirely for empty cities (<2 members).
  const [worldArrivals, setWorldArrivals] = useState<WorldArrival[]>([]);
  const [showWorldArrivals, setShowWorldArrivals] = useState(false);
  const activeChannelId = channelScope === 'world' ? 'world' : channelId;
  // Today's Daily Challenge: one fetch shared by the city hero card, the World
  // pin and the live-city flag (which channel opens first, twists on cards).
  const daily = useDailyToday(city?.channelId);
  const dailyLive = !!daily.data?.city?.isLive;

  // ── Typing indicators ─────────────────────────────────────────────────────
  // Server broadcasts typingUsers to the city room whenever typingStart/Stop fires.
  // We filter out our own session so we never show "you are typing".

  type TypingUser = { sessionId: string; nickname: string };
  const [typingUsers, setTypingUsers] = useState<TypingUser[]>([]);

  useEffect(() => {
    const off = socket.on('typingUsers', (data: Record<string, unknown>) => {
      // Server echoes cityId as integer (e.g. 1); native channelId is a string ("1").
      // Without this guard, typing in any city the socket is still in (e.g. via a
      // stale membership before server-side cleanup) would leak into the active
      // chat - that was the data-leak between HCMC and Berlin reported in #ws-leak.
      if (String(data.cityId) !== channelId) return;
      const users = (data.users as TypingUser[] | undefined) ?? [];
      setTypingUsers(users);
    });
    // Clear on channel switch so stale indicators don't bleed across cities
    return () => { off(); setTypingUsers([]); };
  }, [channelId]);

  const typingLabel = useMemo<string | null>(() => {
    const others = typingUsers.filter(u => u.sessionId !== sessionId);
    if (others.length === 0) return null;
    if (others.length === 1) return t('typingOne', { name: others[0].nickname });
    if (others.length === 2) return t('typingTwo', { a: others[0].nickname, b: others[1].nickname });
    return t('typingMany', { name: others[0].nickname, count: others.length - 1 });
  }, [typingUsers, sessionId, t]);

  const handleTypingStart = useCallback(() => {
    if (!city?.channelId || !sessionId) return;
    socket.typingStart(city.channelId, sessionId, nickname);
  }, [city?.channelId, sessionId, nickname]);

  const handleTypingStop = useCallback(() => {
    if (!city?.channelId || !sessionId) return;
    socket.typingStop(city.channelId, sessionId);
  }, [city?.channelId, sessionId]);

  // ── Ephemeral event banners ────────────────────────────────────────────────
  // New events arrive via WS and show as temporary strips above the input.
  // Up to 3 banners shown simultaneously; each auto-expires independently.
  // No global throttle - every new event in this channel gets a banner.

  // ── Event feed synthesis state - declared before WS effect that uses it ─────
  const seenEventIds   = useRef(new Set<string>());
  const [, setEventFeedItems] = useState<Message[]>([]);

  type BannerEntry = { id: string; title: string };
  const [eventBanners, setEventBanners] = useState<BannerEntry[]>([]);
  // Per-banner timers keyed by event id
  const bannerTimers = useRef<Map<string, ReturnType<typeof setTimeout>>>(new Map());

  const dismissBanner = useCallback((id: string) => {
    const t = bannerTimers.current.get(id);
    if (t) { clearTimeout(t); bannerTimers.current.delete(id); }
    setEventBanners(prev => prev.filter(b => b.id !== id));
    console.log('[event-banners] dismissed banner', id);
  }, []);

  // ── Events: initial synthesis + a SINGLE new_event subscription ─────────────
  // Was two separate effects both subscribed to 'new_event' (one for banners,
  // one for feed pills) - every event ran both handlers. They're merged here so
  // there's one subscription that does banner + feed-pill + auto-expire, plus
  // the one-time fetchCityEvents synthesis of already-live events. Feed +
  // banners reset on channel change (they're per-city).
  useEffect(() => {
    if (!channelId) return;
    const timers = bannerTimers.current; // the same Map for the screen's life
    seenEventIds.current.clear();
    setEventFeedItems([]);
    setEventBanners([]);

    // One-time: synthesize feed pills for events already live in this city.
    fetchCityEvents(channelId).then(evts => {
      const now = Date.now() / 1000;
      const fresh: Message[] = [];
      for (const e of evts) {
        if (!seenEventIds.current.has(e.id)) {
          seenEventIds.current.add(e.id);
          fresh.push({ id: `event-msg-${e.id}`, type: 'event', eventId: e.id,
                       content: e.title, nickname: '', createdAt: now });
        }
      }
      if (fresh.length > 0) setEventFeedItems(prev => [...prev, ...fresh]);
    }).catch(() => {});

    // Live: a new event in this city → banner + feed pill + 20s auto-expire.
    const off = socket.on('new_event', (data: { hiladsEvent?: HiladsEvent; channelId?: string | number }) => {
      // String coercion handles server sending channelId as number vs string.
      if (!data.hiladsEvent || String(data.channelId) !== String(channelId)) return;
      const { id, title } = data.hiladsEvent;

      setEventBanners(prev => {
        if (prev.some(b => b.id === id)) return prev;
        return [{ id, title }, ...prev].slice(0, 3); // cap at 3
      });

      if (!seenEventIds.current.has(id)) {
        seenEventIds.current.add(id);
        setEventFeedItems(prev => [{
          id:        `event-msg-${id}`,
          type:      'event',
          eventId:   id,
          content:   title,
          nickname:  '',
          createdAt: Date.now() / 1000,
        }, ...prev]);
      }

      // Per-banner 20s auto-expire timer.
      if (timers.has(id)) clearTimeout(timers.get(id)!);
      const t = setTimeout(() => {
        setEventBanners(prev => prev.filter(b => b.id !== id));
        timers.delete(id);
      }, 20_000);
      timers.set(id, t);
    });

    return () => {
      off();
      timers.forEach(t => clearTimeout(t));
      timers.clear();
    };
  }, [channelId]);

  // While the keyboard is up, collapse the top chrome (header + city row +
  // challenges hero + secondary pills) so the conversation gets full height -
  // only the feed and the composer remain. iOS gets the smoother will* events.
  const [keyboardUp, setKeyboardUp] = useState(false);
  // The feed scrolled into history: the pinned challenge shrinks to a slim pill.
  const [pinCompact, setPinCompact] = useState(false);
  // A quick-start chip tapped: its text fills the composer.
  const [prefill, setPrefill] = useState<{ text: string; key: number } | null>(null);
  // The player poll pinned at the top of Hi World (2026-12-21, Polls.php): signed-in players, while one is on.
  // Fetched when World shows (and again on each return); slim while the keyboard is up or the feed is in history,
  // unless the slim line was tapped.
  const [poll, setPoll] = useState<Poll | null>(null);
  const [pollOpen, setPollOpen] = useState(false);
  const loadPoll = useCallback(() => {
    if (!account) { setPoll(null); return; }
    fetchActivePoll().then(setPoll).catch(() => {});
  }, [account]);
  useFocusEffect(useCallback(() => { if (channelScope === 'world') loadPoll(); }, [channelScope, loadPoll]));
  // From the poll push (?poll=1): the card open on top.
  useEffect(() => { if (linkParams.poll === '1') { setPollOpen(true); loadPoll(); } }, [linkParams.poll]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    const showEvt = Platform.OS === 'ios' ? 'keyboardWillShow' : 'keyboardDidShow';
    const hideEvt = Platform.OS === 'ios' ? 'keyboardWillHide' : 'keyboardDidHide';
    const onShow = Keyboard.addListener(showEvt, () => setKeyboardUp(true));
    const onHide = Keyboard.addListener(hideEvt, () => setKeyboardUp(false));
    return () => { onShow.remove(); onHide.remove(); };
  }, []);

  const loadFn = useCallback(
    (opts?: { beforeId?: string }) =>
      (channelScope === 'world' ? fetchWorldMessages({ ...opts, city: channelId || null }) : fetchMessages(channelId, opts)).then(r => {
        if (!opts?.beforeId && r.hi) setHiCounts(r.hi);
        return r;
      }),
    [channelId, channelScope],
  );

  const postTextFn = useCallback(
    (content: string, replyToId?: string | null, mentions?: MentionRef[]): Promise<Message> => {
      if (!identity || !sessionId) return Promise.reject(new Error('Not ready'));
      if (channelScope === 'world') return sendWorldMessage(identity.guestId, nickname, content, mentions, replyToId);
      return sendMessage(channelId, sessionId, identity.guestId, nickname, content, replyToId, mentions);
    },
    [channelId, channelScope, identity, sessionId, nickname],
  );

  const postImageFn = useCallback(
    (imageUrl: string): Promise<Message> => {
      if (!identity || !sessionId) return Promise.reject(new Error('Not ready'));
      return sendImageMessage(channelId, sessionId, identity.guestId, nickname, imageUrl);
    },
    [channelId, identity, sessionId, nickname],
  );

  // Use pre-loaded data from the bootstrap endpoint if available for the current channel.
  // Only for the city scope - World has no bootstrap payload.
  const chatBootstrap = channelScope === 'city' && bootstrapData?.channelId === channelId ? bootstrapData : undefined;
  // The header's counts from the boot payload when the first page came from it.
  useEffect(() => { if (chatBootstrap?.hi) setHiCounts(h => h ?? chatBootstrap.hi ?? null); }, [chatBootstrap]);

  const { messages, loading, loadingOlder, hasMore, sending, error, clearError, sendText, sendImage, loadOlder, setMessageReactions, editMessage, deleteMessage, reload } = useMessages({
    channelId: activeChannelId,
    loadFn,
    postTextFn,
    postImageFn,
    initialData: chatBootstrap ? { messages: chatBootstrap.messages, hasMore: chatBootstrap.hasMore } : undefined,
  });

  // Toggle the feed between the city and the global World channel. The scope is
  // app-wide (header selector too), so what entering a scope does runs in the
  // effect below, whoever switched it.
  const switchScope = useCallback((scope: 'city' | 'world') => {
    setChannelScope(scope);
  }, [setChannelScope]);
  const firstScope = useRef(true);
  useEffect(() => {
    if (firstScope.current) { firstScope.current = false; return; }
    const scope = channelScope;
    // Where the unread ones start, until the next switch (and the chat scrolls there).
    setUnreadMark(scope === 'world' ? worldUnread : cityUnread);
    const startAt = (scope === 'world' ? worldUnread : cityUnread) > 0 ? (scope === 'world' ? firstUnread.current.world : firstUnread.current.city) : null;
    setMarkerAt(startAt);
    if (startAt) pendingScroll.current = startAt;
    if (scope === 'world') firstUnread.current.world = null; else firstUnread.current.city = null;
    setHiCounts(null);
    if (scope === 'world') {
      track('world_channel_viewed');
      setWorldUnread(0);
      fetchWorldArrivals().then(setWorldArrivals).catch(() => {});
      if (identity?.guestId) markChannelRead('world', identity.guestId);
    } else {
      setCityUnread(0);
      if (identity?.guestId && channelId) markChannelRead(channelId, identity.guestId);
    }
  }, [channelScope]); // eslint-disable-line react-hooks/exhaustive-deps

  // A city chat always opens on its city (2026-12-02): the old rule that sent every city that isn't live
  // to World on the first open is gone (the hidden chat tab ran it too and flipped the app-wide scope, so
  // a Berlin bubble landed on World). A link that names a scope (Hi, a push, hilads://channel?scope=) wins.
  useEffect(() => {
    const want = linkParams.scope;
    if ((want === 'city' || want === 'world') && want !== channelScope) switchScope(want);
  }, [linkParams.scope]); // eslint-disable-line react-hooks/exhaustive-deps

  // Hi: the chat I'm looking at is read when I open it and when I leave it (what arrived while I
  // watched is seen), so the header icon's dot clears (2026-11-30). The other scope keeps its unread.
  useFocusEffect(useCallback(() => {
    const target = channelScope === 'world' ? 'world' : channelId;
    // Opened (from Hi, a badge, a push): the unread state first, so the marker and the scroll land on the first unread
    // message, then this chat is marked read (2026-12-25; the read used to land first and wipe it).
    const gid = identity?.guestId;
    if (gid && channelId) {
      fetchUnreadState([channelId, 'world'], gid).then(({ unread: u, first }) => {
        setCityUnread(Math.min(u[String(channelId)] ?? 0, 999));
        setWorldUnread(Math.min(u.world ?? 0, 999));
        setUnreadMark(m => m || Math.min((channelScope === 'world' ? u.world : u[String(channelId)]) ?? 0, 999));
        // Where each chat's unread starts (2026-12-25): the marker goes there and the chat opens scrolled to it.
        firstUnread.current = { city: first[String(channelId)] ?? null, world: first.world ?? null };
        const here = channelScope === 'world' ? firstUnread.current.world : firstUnread.current.city;
        if (here && !pendingScroll.current) { setMarkerAt(here); pendingScroll.current = here; }
      }).catch(() => {}).finally(() => {
        if (target) markChannelRead(String(target), gid);
        // This tab is now read: its count and start go (the marker on screen stays until the next open).
        if (channelScope === 'world') { setWorldUnread(0); firstUnread.current.world = null; }
        else { setCityUnread(0); firstUnread.current.city = null; }
      });
    } else if (gid && target) markChannelRead(String(target), gid);
    return () => { if (identity?.guestId && target) markChannelRead(String(target), identity.guestId); };
  }, [channelScope, channelId, identity?.guestId])); // eslint-disable-line react-hooks/exhaustive-deps

  // Keep World pills (online / arrivals) fresh - the aggregate is server-cached,
  // so a single fetch on entry can be stale. Re-poll every 30s while viewing World.
  // (Only while the Hi tab is shown: a tab you left stays mounted.)
  useFocusEffect(useCallback(() => {
    if (channelScope !== 'world') return;
    const id = setInterval(() => {
      fetchWorldArrivals().then(setWorldArrivals).catch(() => {});
    }, 30000);
    return () => clearInterval(id);
  }, [channelScope]));

  // Join the World room on mount (additive - keeps the city room) + seed badges.
  useEffect(() => {
    if (!sessionId || !identity?.guestId || !channelId) return;
    socket.joinWorld(sessionId);
    // Badges are seeded each time the chat is opened (below, before it is marked read).
  }, [sessionId, identity?.guestId, channelId]);

  // Unread badge for the channel the user is NOT currently viewing (useMessages
  // handles the active one). Only while on the chat tab, which is where badges show.
  useEffect(() => {
    return socket.on('newMessage', (data: { channelId?: string | number; message?: Message }) => {
      const cid = String(data?.channelId ?? '');
      const m = data?.message;
      if (!m) return;
      const mine = (!!identity?.guestId && m.guestId === identity.guestId) || (!!account?.id && m.userId === account.id);
      // Broadcast DTOs omit `type` for plain text (set only for non-text); treat an
      // absent type as text or the World/City unread badges never bump for chat.
      const isChat = m.type == null || m.type === 'text' || m.type === 'image';
      if (!isChat || mine) return;
      // A shared answer or reply reaches both rooms: it counts once, on the tab where it was written (2026-12-25).
      const room = cid === 'world' ? 'world' : (cid === String(channelId) || cid === `city_${channelId}`) ? 'city' : null;
      const tab = room ? liveBadgeTab(room, m) : null;
      if (tab === 'world' && channelScope !== 'world') setWorldUnread(u => Math.min(u + 1, 999));
      else if (tab === 'city' && channelScope === 'world') setCityUnread(u => Math.min(u + 1, 999));
    });
  }, [channelScope, channelId, identity?.guestId, account?.id]);

  // After a "share to my city" from another screen, the message was posted
  // out-of-band so this already-mounted tab never saw it - reload on focus.
  useFocusEffect(
    useCallback(() => {
      if (consumeCityFeedRefresh()) {
        // A "share to my city" (from an event / challenge / topic) posted into the
        // CITY channel. The chat tab is persistent, so it may still be on World -
        // force CITY scope so the user lands on their own city, not World. Switching
        // scope reloads the city feed; if already on city, reload to show the new msg.
        if (channelScope !== 'city') switchScope('city');
        else reload();
      }
      // A World-channel mention push deep-links here - switch to World scope so
      // the user lands on the exact channel they were mentioned in.
      if (consumeWorldScopeOpen()) switchScope('world');
    }, [reload, switchScope, channelScope]),
  );

  // ── System feed prompts + ambient activity messages ────────────────────────
  // Mirrors web App.jsx schedulePrompts() + scheduleActivity().
  // Injected locally after join; never sent to the server.

  const [promptItems,    setPromptItems]    = useState<Message[]>([]);
  const promptsShownRef  = useRef(new Set<string>());
  const isActiveRef      = useRef(false);
  const messagesRef      = useRef(messages);
  messagesRef.current    = messages;          // updated every render - safe to read in timers
  const activityTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const promptTimersRef  = useRef<ReturnType<typeof setTimeout>[]>([]);
  const pickImageRef     = useRef<(() => void) | null>(null);
  const flatListRef      = useRef<FlatList<Message>>(null);
  const [replyingTo,       setReplyingTo]       = useState<ReplyRef | null>(null);
  const replyingToRef    = useRef<ReplyRef | null>(null);
  replyingToRef.current  = replyingTo;
  const [highlightedMsgId, setHighlightedMsgId] = useState<string | null>(null);
  const [actionSheetMsg,   setActionSheetMsg]   = useState<Message | null>(null);
  // Edit mode - null when not editing. ChatInput consumes this via `editing`.
  const [editingMsg,       setEditingMsg]       = useState<{ id: string; content: string } | null>(null);
  // Guest self-mention: when an online guest is @mentioned by someone else, give
  // a real-time in-app signal (highlight + discreet signup nudge). No push.
  const [mentionNudge,     setMentionNudge]     = useState(false);
  const seenMsgIdsRef      = useRef<Set<string>>(new Set());
  const mentionInitedRef   = useRef(false);

  // Reset the self-mention tracking when switching cities.
  useEffect(() => { mentionInitedRef.current = false; seenMsgIdsRef.current = new Set(); }, [channelId]);

  // Watch for a fresh incoming message that @mentions me (a live guest). On the
  // first pass we just seed the seen-set so message history doesn't nudge. Guests
  // only - members are handled by the existing push path.
  useEffect(() => {
    if (!mentionInitedRef.current) {
      for (const m of messages) if (m.id) seenMsgIdsRef.current.add(m.id);
      mentionInitedRef.current = true;
      return;
    }
    if (account) return;
    const myGuestId = identity?.guestId;
    if (!myGuestId) return;
    for (const m of messages) {
      if (!m.id || seenMsgIdsRef.current.has(m.id)) continue;
      seenMsgIdsRef.current.add(m.id);
      const mine = m.guestId === myGuestId;
      if (!mine && Array.isArray(m.mentions) && m.mentions.some(x => x.guestId === myGuestId)) {
        setHighlightedMsgId(m.id);
        setTimeout(() => setHighlightedMsgId(null), 2500);
        setMentionNudge(true);
        setTimeout(() => setMentionNudge(false), 7000);
      }
    }
  }, [messages, account, identity]);

  const handleAutoDismiss = useCallback((id: string) => {
    setPromptItems(prev => prev.some(p => p.id === id) ? prev.filter(p => p.id !== id) : prev);
  }, []);

  const handlePromptCta = useCallback(async (subtype: string) => {
    setPromptItems(prev => prev.filter(p => p.subtype !== subtype));
    if (subtype === 'photo') {
      pickImageRef.current?.();
    } else if (subtype === 'create-event') {
      // Preflight the 1-event-per-day rule; fall through to the form on
      // transient failure (server still enforces on POST).
      try {
        if (city) {
          const r = await fetchCanCreateEvent(city.channelId, identity?.guestId);
          if (!r.canCreate) { router.push('/event/limit-reached' as never); return; }
        }
      } catch { /* fall through */ }
      router.push('/event/create');
    } else if (subtype === 'explore') {
      router.navigate('/(tabs)/events');
    }
  }, [city, identity?.guestId, router]);

  // Start scheduling when the channel becomes active; cancel on channel change or unmount.
  useEffect(() => {
    if (!channelId) return;
    isActiveRef.current = true;
    promptsShownRef.current = new Set();
    setPromptItems([]);
    promptTimersRef.current.forEach(clearTimeout);
    promptTimersRef.current = [];

    // The Hi chat is a pure chat since 2026-11-23: no local prompts or ambient lines (the
    // question of the day and the quick replies above the composer get a quiet chat going).

    return () => {
      isActiveRef.current = false;
      promptTimersRef.current.forEach(clearTimeout);
      if (activityTimerRef.current) clearTimeout(activityTimerRef.current);
    };
  }, [channelId]); // eslint-disable-line react-hooks/exhaustive-deps

  const reduceMotion = useReducedMotion();

  // Arrivals - extracted from the same `messages` stream and shown in the
  // people row / ArrivalsSheet, NOT in the main feed. Newest-first
  // to match the sheet's display order.
  const arrivals = useMemo<Message[]>(
    () => messages.filter(m => m.type === 'system' && m.event === 'join'),
    [messages],
  );
  const [arrivalsSheetOpen, setArrivalsSheetOpen] = useState(false);

  // Unified feed - weather, joins, AND city-activity pills excluded.
  // Weather renders in the header; joins render in the people row; the
  // events / hangouts / challenges that used to appear-and-disappear as
  // inline cards are now folded into a single persistent count pill
  // above the feed (see CityActivityCountPill below). Tapping that pill
  // navigates to /(tabs)/now where the full lists live.
  //
  // Sorted newest-first for the inverted FlatList:
  //   index 0 = bottom of screen (newest message, near input)
  //   high index = top of screen (oldest, user scrolls up)
  // Nobody wrote in the city today (a plain text message, type absent = text): the quick-start chips show.
  // Event mode: the event's chat chips (Halloween: Boo!, Happy Halloween…).
  const chatEvent = useEventFeature('chatChips');
  const quietToday = useMemo(() => {
    const dayStart = new Date(); dayStart.setHours(0, 0, 0, 0);
    const at = (v: number | string) => (typeof v === 'number' ? v * 1000 : Date.parse(v));
    return !messages.some(m => (!m.type || m.type === 'text') && !!m.createdAt && at(m.createdAt) >= dayStart.getTime());
  }, [messages]);

  const allMessages = useMemo<Message[]>(() => {
    const chat = messages.filter(m =>
      // 'new_user' = World "X from City just joined" arrivals; the arrivals pill
      // already surfaces these, so keep them out of the conversation.
      !(m.type === 'system' && (m.event === 'weather' || m.event === 'join' || m.event === 'new_user'))
      // Deleted messages disappear from city and World (no "Message deleted"
      // placeholder; private conversations keep it).
      && !m.deletedAt
    );
    const sorted = chat.sort((a, b) => toMs(b.createdAt) - toMs(a.createdAt));
    // The unread marker right below the first unread message as drawn (the server's, 2026-12-25), else above the
    // newest unread ones by count (an older server). A local row, never sent.
    const byId = markerIndex(sorted, markerAt);
    if (byId > 0) {
      sorted.splice(byId, 0, { type: 'unread_marker', localId: 'unread-marker', content: String(unreadMark || 1),
                               createdAt: sorted[byId - 1]?.createdAt } as unknown as Message);
    } else if (!markerAt && unreadMark > 0 && unreadMark < sorted.length) {
      sorted.splice(unreadMark, 0, { type: 'unread_marker', localId: 'unread-marker', content: String(unreadMark),
                                     createdAt: sorted[unreadMark - 1]?.createdAt } as unknown as Message);
    }
    return sorted;
  }, [messages, unreadMark, markerAt]);
  const allRef = useRef<Message[]>([]);
  allRef.current = allMessages;

  // Hi questions shared in World (2026-12-20): the replies under a shared answer, drawn indented under it (both
  // chats), oldest first; a reply whose answer isn't loaded stays in the feed as a normal reply.
  const threads = useMemo(() => {
    const ids = new Set(allMessages.filter(m => m.hiAnswer && m.id).map(m => m.id as string));
    const map = new Map<string, Message[]>();
    for (const m of allMessages) {
      if (m.threadOf && ids.has(m.threadOf)) map.set(m.threadOf, [m, ...(map.get(m.threadOf) ?? [])]);
    }
    return map;
  }, [allMessages]);

  // Open on a message (a like or a reply notification, "Also shared in World"): once it is loaded.
  const pendingScroll = useRef<string | null>(null);
  useEffect(() => {
    if (typeof linkParams.message === 'string' && linkParams.message) pendingScroll.current = linkParams.message;
  }, [linkParams.message]);
  useEffect(() => {
    const id = pendingScroll.current;
    if (!id) return;
    const m = allMessages.find(x => x.id === id);
    if (!m) return;
    pendingScroll.current = null;
    setTimeout(() => scrollToMessage(m.threadOf ?? id), 300);
  }, [allMessages]); // eslint-disable-line react-hooks/exhaustive-deps
  // New messages while scrolled up: counted on the scroll-to-latest button.
  const newestId = messages[messages.length - 1]?.id;
  const prevNewest = useRef<string | undefined>(undefined);
  useEffect(() => {
    if (prevNewest.current && newestId && newestId !== prevNewest.current && awayFromLatest) setNewBelow(n => n + 1);
    prevNewest.current = newestId;
  }, [newestId]); // eslint-disable-line react-hooks/exhaustive-deps

  // Counts that feed the persistent activity pills. Pulled from the
  // same state arrays we used to inject pills into the feed - we keep
  // the fetches + WS handlers untouched so the counters tick up in
  // real time when a new event / challenge lands. Hangouts (topics)
  // continue to be tracked for the NOW screen but no longer have a
  // dedicated city-chat pill (per spec - only events + challenges
  // got the split treatment).

  // ── Reply callbacks ───────────────────────────────────────────────────────────

  const scrollToMessage = useCallback((id: string) => {
    const idx = allMessages.findIndex(m => m.id === id);
    if (idx < 0 || idx >= allMessages.length) return;
    // Highlight first so the parent flashes even if the scroll can't run.
    setHighlightedMsgId(id);
    setTimeout(() => setHighlightedMsgId(null), 1500);
    // scrollToIndex can THROW synchronously (the "scrollToIndex out of range"
    // invariant) - and that's NOT caught by onScrollToIndexFailed, so in a
    // release build it crashes the whole app. Wrap it. Off-screen-but-valid
    // targets still resolve via onScrollToIndexFailed (a no-op).
    try {
      flatListRef.current?.scrollToIndex({ index: idx, animated: true, viewPosition: 0.5 });
    } catch { /* not measured / transient out-of-range - highlight already applied */ }
  }, [allMessages]);

  const handleMessageLongPress = useCallback((msg: Message) => {
    // City channel messages arrive from the PHP API without a `type` field
    // (undefined at runtime). We only block local/optimistic placeholders -
    // the type guard is unnecessary here because ChatMessage's own early-return
    // branches ensure only text/image bubbles get a Pressable with this handler.
    if (!msg.id || msg.id.startsWith('local-')) return;
    setActionSheetMsg(msg);
  }, []);

  // entry (2026-12-23): where the reply box was opened from, for "answer started" on the question of the day.
  const handleReply = useCallback((msg: Message, entry: AnswerEntry = 'other') => {
    if (!msg.id) return; // id-less system rows can't be replied to
    const question = msg.type === 'system' && msg.event === 'hi_question';
    if (question) answerStarted(msg.id, channelScope === 'world' ? 'world_chat' : 'city_chat', entry, account ? null : identity?.guestId);
    // The new question format (2026-12-24): a question with a type opens its own screen (quick answers, react, board).
    // Posted with Admin's switch off, it has none: the reply box as before.
    if (question && typeof (msg.payload as { kind?: unknown } | null | undefined)?.kind === 'string') {
      const m = /^city_(\d+)$/.exec(String(msg.channelId ?? ''));
      const pc = (msg.payload as { cityId?: number } | null | undefined)?.cityId;
      const qCity = pc ? String(pc) : m ? m[1] : String(city?.channelId ?? '').replace(/^city_/, '');
      router.push({ pathname: '/hi-question', params: { cityId: qCity, entry } } as never);
      return;
    }
    setReplyingTo({
      id:       msg.id,
      nickname: msg.nickname,
      content:  question ? questionText(msg, i18n.language) : (msg.content ?? ''),
      type:     msg.type ?? 'text',
      // Hi questions shared in World (2026-12-20): an answer goes to World too, said before sending.
      note:     question ? t('hi.sharedNote') : undefined,
    });
  }, [i18n.language, t, channelScope, account, identity, city, router]);

  // Owner check mirrors backend MessageRepository::findOwned: a registered
  // user owns by userId, a guest owns by guestId.
  const isOwnMessage = useCallback((msg: Message): boolean => {
    if (account?.id && msg.userId === account.id) return true;
    if (identity?.guestId && msg.guestId === identity.guestId) return true;
    return false;
  }, [account, identity]);

  const handleEdit = useCallback((msg: Message) => {
    if (!msg.id || !msg.content) return;
    setReplyingTo(null);  // edit and reply are mutually exclusive
    setEditingMsg({ id: msg.id, content: msg.content });
  }, []);

  const submitEdit = useCallback(async (text: string) => {
    if (!editingMsg) return;
    const id = editingMsg.id;
    setEditingMsg(null);  // close banner immediately - optimistic patch already in flight
    try {
      await editMessage(id, text);
    } catch (e) {
      console.warn('[chat] edit failed:', e);
      Alert.alert(t('editFailed'));
    }
  }, [editingMsg, editMessage, t]);

  const handleDelete = useCallback((msg: Message) => {
    if (!msg.id) return;
    Alert.alert(
      t('deleteConfirmTitle'),
      t('deleteConfirmBody'),
      [
        { text: t('deleteConfirmCancel'), style: 'cancel' },
        {
          text:    t('deleteConfirmCta'),
          style:   'destructive',
          onPress: async () => {
            try { await deleteMessage(msg.id!); }
            catch (e) { console.warn('[chat] delete failed:', e); Alert.alert(t('deleteFailed')); }
          },
        },
      ],
    );
  }, [deleteMessage, t]);

  // Wraps useMessages sendText to inject the current replyingTo before clearing it.
  const handleSendText = useCallback((text: string, mentions?: MentionRef[]) => {
    const reply = replyingToRef.current;
    setReplyingTo(null);
    if (reply) {
      const to = allRef.current.find(m => m.id === reply.id);
      if (to?.type === 'system' && to.event === 'hi_question') {
        // first_day (2026-12-23): the account was created on the question's challenge day.
        const day = ((to.payload ?? {}) as { date?: string }).date ?? null;
        track('hi_answer_posted', { source: channelScope, first_day: isFirstDay(account?.signup_day, day), day });
      }
      else if (to?.hiAnswer || to?.threadOf) track('hi_answer_reply', { where: channelScope });
    }
    sendText(text, reply ? { id: reply.id, nickname: reply.nickname, content: reply.content, type: reply.type } : reply, mentions);
  }, [sendText, channelScope, account]);

  const handleReact = useCallback(async (msg: Message, emoji: string) => {
    if (!msg.id || !identity) return;
    if (msg.hiAnswer && emoji === '❤️' && !msg.reactions?.find(r => r.emoji === '❤️')?.self) track('hi_answer_like', { where: channelScope });
    // Fire local animation + broadcast to other clients
    const type = EMOJI_TO_TYPE[emoji];
    const isWorld = channelScope === 'world';
    if (type) {
      reactionEmitter.emit(msg.id, type);
      socket.sendReaction(type, msg.id, isWorld ? 'world' : String(channelId), account?.id ?? null);
    }
    try {
      const reactions = isWorld
        ? await toggleWorldReaction(msg.id, emoji, identity.guestId)
        : await toggleChannelReaction(String(channelId), msg.id, emoji, identity.guestId);
      setMessageReactions(msg.id, reactions);
    } catch (e) {
      console.warn('[chat] reaction failed:', e);
    }
  }, [channelId, channelScope, identity, account, setMessageReactions]);

  // Stable renderItem so a presence/WS re-render of this screen doesn't recreate
  // the row closure (which, with non-memoized rows, re-rendered the whole
  // visible list + re-ran linkify/mention regex per row). Deps exclude anything
  // that changes on a presence tick - only message-list / highlight / handler
  // changes recompute it.
  // The newest Question of the day in the feed (newest first): the only one shown as a card.
  const linkedQuestion = useRef<string | null>(null);
  useEffect(() => {
    const qid = typeof linkParams.question === 'string' ? linkParams.question : null;
    if (!qid || linkedQuestion.current === qid + (linkParams.answer ?? '')) return;
    const msg = allMessages.find(m => m.id === qid);
    if (!msg) return;   // not loaded yet: runs again when the messages arrive
    linkedQuestion.current = qid + (linkParams.answer ?? '');
    // Hi's reply card (2026-12-26) opens here on the message with the reply ready, as a question bar does.
    if (linkParams.answer === '1') handleReply(msg, linkParams.from === 'reply_card' ? 'reply_card' : 'hi_bar');
    setTimeout(() => scrollToMessage(qid), 300);
  }, [linkParams.question, linkParams.answer, allMessages, handleReply, scrollToMessage]);

  // Every question of the day in the feed: a reply to one shows a short tag, not the whole question again (fix 3).
  const questionIds = useMemo(
    () => new Set(allMessages.filter(m => m.type === 'system' && m.event === 'hi_question' && m.id).map(m => m.id as string)), [allMessages]);
  const newestQuestionId = useMemo(
    () => allMessages.find(m => m.type === 'system' && m.event === 'hi_question')?.id ?? null, [allMessages]);
  // The question card really on screen (2026-12-23): half of it visible counts as "seen" (questionEvents, once a day).
  const seenCtx = useRef({ newest: null as string | null, place: 'city_chat' as 'city_chat' | 'world_chat', guestId: null as string | null });
  seenCtx.current = { newest: newestQuestionId, place: channelScope === 'world' ? 'world_chat' : 'city_chat', guestId: account ? null : identity?.guestId ?? null };
  const onViewableItemsChanged = useRef(({ viewableItems }: { viewableItems: { item: Message }[] }) => {
    const ctx = seenCtx.current;
    for (const v of viewableItems) {
      const m = v.item;
      if (m?.type === 'system' && m.event === 'hi_question' && m.id && m.id === ctx.newest) questionSeen(m.id, ctx.place, ctx.guestId);
    }
  }).current;
  const viewabilityConfig = useRef({ itemVisiblePercentThreshold: 50 }).current;
  const renderMessage = useCallback(({ item, index }: { item: Message; index: number }) => {
    // The Hi chat's own rows: the question of the day, a plan created, the unread marker.
    if ((item.type as string) === 'unread_marker') return <UnreadMarker count={Number(item.content ?? 0)} />;
    if (item.type === 'system' && item.event === 'hi_question') {
      // Only today's (the newest) question is a card; earlier days' questions are not shown.
      if (item.id !== newestQuestionId) return null;
      return <QuestionCard message={{ ...item, content: questionText(item, i18n.language) }} world={channelScope === 'world'}
                           onAnswer={() => { handleReply(item, 'question_card'); track('hi_question_answer', { scope: channelScope }); }} />;
    }
    if (item.type === 'system' && item.event === 'winner_news') return <WinnerNewsLine message={item} />;
    if (item.type === 'system' && item.event === 'plan_created') {
      // The same person's same plan announced again right after (2026-12-02 critique): one line, the newest.
      // The next newer row the feed actually shows: past joins and earlier days' questions (never drawn).
      let n: Message | undefined;
      for (let j = index - 1; j >= 0; j--) {
        const m = allMessages[j];
        const hidden = m.type === 'system' && (m.event === 'join' || (m.event === 'hi_question' && m.id !== newestQuestionId));
        if (!hidden) { n = m; break; }
      }
      const title = (m: Message) => ((m.payload ?? {}) as { title?: string }).title ?? m.content ?? '';
      if (n && n.type === 'system' && n.event === 'plan_created' && n.nickname === item.nickname && title(n) === title(item)) return null;
      return <PlanLine message={item} />;
    }
    // A reply under a loaded shared answer: drawn under the answer, not here.
    if (item.threadOf && threads.has(item.threadOf)) return null;
    const olderMsg = allMessages[index + 1]; // older (higher index in inverted list)
    const newerMsg = allMessages[index - 1]; // newer (lower index)
    const isGrouped =
      !!olderMsg &&
      olderMsg.guestId === item.guestId &&
      olderMsg.type !== 'system' &&
      olderMsg.type !== 'event' &&
      olderMsg.type !== 'topic' &&
      olderMsg.type !== 'activity' &&
      olderMsg.type !== 'prompt' &&
      item.type !== 'system' &&
      item.type !== 'event' &&
      item.type !== 'topic' &&
      item.type !== 'activity' &&
      item.type !== 'prompt';
    // The time once, under the last bubble of a run (2026-12-02 critique): a run is one person's messages with no
    // pause of 5 minutes or more; the time alone, the date separators carry the day.
    const showTime =
      item.type !== 'system' && item.type !== 'event' && item.type !== 'topic' &&
      item.type !== 'activity' && item.type !== 'prompt' && (
        !newerMsg ||
        newerMsg.guestId !== item.guestId ||
        newerMsg.type === 'system' ||
        toMs(newerMsg.createdAt) - toMs(item.createdAt) >= 5 * 60_000
      );
    // Anchor the date separator to the nearest OLDER item that actually has a
    // timestamp. Interleaved system/activity/prompt rows can lack one, and
    // isSameDay returns true when a side is absent - which suppressed the
    // separator and made a new-day message render under the PREVIOUS day's
    // header (e.g. a Jul 13 message shown under "Jul 9").
    let olderDated: Message | undefined;
    for (let j = index + 1; j < allMessages.length; j++) {
      if (toMs(allMessages[j].createdAt) > 0) { olderDated = allMessages[j]; break; }
    }
    const dateLabel =
      item.type !== 'event' && item.type !== 'topic' &&
      item.type !== 'activity' && item.type !== 'prompt' &&
      toMs(item.createdAt) > 0 &&
      (!olderDated || !isSameDay(item.createdAt, olderDated.createdAt))
        ? formatDateLabel(item.createdAt)
        : undefined;
    // A photo of the day shared in Hi World (2026-12-26): the photo card in place of the bubble, World only.
    const photoMine = !!item.dailyPhoto && ((!!account?.id && item.userId === account.id) || (!!identity?.guestId && item.guestId === identity.guestId));
    const photoCard = item.dailyPhoto && channelScope === 'world' && !item.deletedAt ? <HiWorldPhotoCard message={item} mine={photoMine} /> : null;
    const thread = item.hiAnswer && item.id ? threads.get(item.id) ?? [] : [];
    const replies = item.hiAnswer ? Math.max(item.hiAnswer.replies, thread.length) : 0;
    const mine = !!item.hiAnswer && ((!!account?.id && item.userId === account.id) || (!!identity?.guestId && item.guestId === identity.guestId));
    const likes = item.reactions?.find(r => r.emoji === '❤️')?.count ?? 0;
    const row = (
      <ChatMessage
        message={item}
        myGuestId={identity?.guestId}
        worldScope={channelScope === 'world'}
        photoCard={photoCard}
        hiCard={item.hiAnswer && channelScope === 'world' ? {
          label: t('hi.cardLabel', { city: item.hiAnswer.city ?? '' }),
          question: item.hiAnswer.questionI18n?.[i18n.language] ?? item.hiAnswer.question,
          replies, onReply: () => handleReply(item),
        } : null}
        sharedLine={item.hiAnswer && channelScope === 'city' && mine ? {
          text: t('hi.sharedLine', { likes: t('hi.likes', { count: likes }), replies: t('hi.replies', { count: replies }) }),
          onPress: () => { pendingScroll.current = item.id ?? null; switchScope('world'); track('hi_shared_line_opened'); },
        } : null}
        dailyLive={channelScope === 'city' && dailyLive}
        index={index}
        isGrouped={isGrouped}
        showTime={showTime}
        clockOnly
        dateLabel={dateLabel}
        onPromptCta={handlePromptCta}
        onLongPress={handleMessageLongPress}
        onReplyQuotePress={scrollToMessage}
        questionReply={!!item.replyTo?.id && questionIds.has(item.replyTo.id)}
        // The "Question of the day" tag once per run (2026-12-02 critique): not again on the next answer from the same person.
        questionTag={!(isGrouped && !!olderMsg?.replyTo?.id && questionIds.has(olderMsg.replyTo.id))}
        isHighlighted={highlightedMsgId === item.id}
        onReact={handleReact}
        autoDismiss={
          item.type === 'event'
          || item.type === 'topic'
          || item.type === 'challenge'
          || item.type === 'challenge_validated'
          || item.type === 'prompt'
          || item.type === 'activity'
        }
        onAutoDismiss={handleAutoDismiss}
        reduceMotion={reduceMotion}
      />
    );
    if (thread.length === 0) return row;
    // The replies under it, indented (the mockup), oldest first.
    return (
      <View>
        {row}
        <View style={styles.thread}>
          {thread.map(r => (
            <ChatMessage key={r.id} message={r} myGuestId={identity?.guestId} worldScope={channelScope === 'world'} threadChild
                         showTime clockOnly onLongPress={handleMessageLongPress} isHighlighted={highlightedMsgId === r.id}
                         onReact={handleReact} reduceMotion={reduceMotion} />
          ))}
        </View>
      </View>
    );
  }, [allMessages, newestQuestionId, questionIds, identity?.guestId, channelScope, dailyLive, highlightedMsgId, handlePromptCta,
      handleMessageLongPress, scrollToMessage, handleReact, handleAutoDismiss, reduceMotion, threads, account?.id, t, i18n.language,
      handleReply, switchScope]);

  // No city yet - prompt to pick one
  if (!city) {
    return (
      <Screen>
        <View style={styles.center}>
          <EmptyState icon="location-outline" title={t('noCityTitle')} body={t('noCitySub')}
                      action={<Button label={t('browseCities')} onPress={() => router.push('/switch-city' as never)} />} />
        </View>
      </Screen>
    );
  }

  return (
    // Opened as the hidden tab, the tab bar sits under the composer; opened from Hi (/channel, a pushed screen) nothing
    // does, so the bottom safe area is the screen's (Android's 3-button bar drew over the composer, 2026-12-02). The
    // keyboard view then lifts the composer right onto the keyboard, as the private chats do.
    <SafeAreaView style={styles.container} edges={inTabs ? ['top'] : ['top', 'bottom']}>

      {/* ── Header - 3-section redesign. Hidden while typing so the
          conversation + composer get the full screen. ── */}
      {!keyboardUp && (
      <View style={styles.header}>

        {/* ── Header: "Hi" with a back button (a screen of the city since the UX audit, opened
            from Today; back returns there), share the city, private messages. ── */}
        {/* "Hi Saigon 👋" with the live presence ("12 here now · 348 members"), back, the DM inbox. */}
        <ScreenHeader
          title={channelScope === 'world' ? t('hi.titleWorld') : t('hi.title', { city: shortCityName(city.name) })}
          // The title is a speech bubble (owner, 2026-12-21): teal with the globe for the World, the city's colour with its
          // flag and a hello in its language for a city; under it, the hellos (World) or what the chat is (city).
          titleArt={channelScope === 'world' ? (
            <SpeechBubble tone="world">
              <Ionicons name="globe-outline" size={22} color="#FFFFFF" />
              <BubbleText>{t('hi.titleWorld')}</BubbleText>
            </SpeechBubble>
          ) : (
            <SpeechBubble tone="city">
              <BubbleFlag country={city.country} />
              <BubbleText>{cityGreeting(city.country, shortCityName(city.name))}</BubbleText>
            </SpeechBubble>
          )}
          below={channelScope === 'world' ? <HelloLine /> : <Text style={styles.cityLine} numberOfLines={2} maxFontSizeMultiplier={1.3}>{t('hi.cityLine')}</Text>}
          subtitle={hiCounts ? [
            (hiCounts.here ?? 0) > 0 ? t('hi.here', { count: hiCounts.here }) : null,
            (hiCounts.members ?? 0) > 0 ? t('hi.members', { count: hiCounts.members }) : null,
            // No "· N cities" any more (2026-12-02 critique): it wrapped the World's line onto two lines with the chevron
            // floating; the members screen keeps the cities.
          ].filter(Boolean).join(' · ') || undefined : undefined}
          // The members line opens Members (a real screen): stacked faces + chevron make it visibly tappable.
          subtitleLead={hiCounts?.avatars?.length ? <StackedFaces faces={hiCounts.avatars} /> : undefined}
          // The members line opens Hi › People, scoped to this channel (2026-11-30).
          onSubtitlePress={hiCounts ? () => router.push({ pathname: '/chats', params: { view: 'people', scope: channelScope === 'world' ? 'world' : 'city' } } as never) : undefined}
          subtitleA11y={t('hi.openMembers', { ns: 'members' })}
          right={
            <View style={styles.headerButtons} testID="hi-messages">
              <MuteButton target={channelScope === 'world' ? 'world' : channelId ? `city_${channelId}` : null} />
              {/* Opened from Hi (?scope=): no Hi icon here, back returns to Hi (fix 3: no loop). */}
              {!linkParams.scope && <HiButton onPress={() => openHi(router, !!account)} />}
            </View>
          } />

        {/* ── City / World switch (the app-wide scope). Tapping the active city
            changes city. Symmetric unread badges. ── */}
        <View style={styles.inset}>
          <Segmented
            options={[
              // Something new on the other tab: a dot on it (2026-12-25; was a number that could count a shared answer twice).
              { key: 'city' as const, label: shortCityName(city.name), flag: city.country, dot: channelScope === 'world' && cityUnread > 0, picker: true },
              { key: 'world' as const, label: t('world.tab'), icon: 'globe-outline', dot: channelScope !== 'world' && worldUnread > 0 },
            ]}
            value={channelScope === 'world' ? 'world' : 'city'}
            onChange={k => (k === 'world' ? switchScope('world') : channelScope === 'world' ? switchScope('city') : router.push('/switch-city' as never))}
          />
        </View>

        {/* The city's next plan in one row ("+N more" opens the plans list). */}
        {channelScope === 'city' && channelId ? (
          <View style={styles.inset}><NextPlanRow channelId={String(channelId)} guestId={identity?.guestId ?? null} nickname={nickname} /></View>
        ) : null}

      </View>
      )}

      {/* Error banner */}
      {error && (
        <TouchableOpacity style={styles.errorBanner} onPress={clearError} activeOpacity={0.8} accessibilityRole="alert">
          <Ionicons name="alert-circle-outline" size={18} color={colors.red} />
          <Text style={styles.errorBannerText}>{t('dismissHint', { error })}</Text>
        </TouchableOpacity>
      )}

      {/* ── Messages - web: .messages ── */}
      <KeyboardAvoidingView
        style={styles.flex}
        behavior="padding"
      >
        {/* Hi is a pure chat: no challenge pin, no quiet-city card (the question of the day keeps it going). */}
        {channelScope === 'world' && poll && !loading && (
          <View style={styles.pollWrap}>
            <PollCard poll={poll} compact={keyboardUp || (awayFromLatest && !pollOpen)} onChange={setPoll}
                      onExpand={() => { setPollOpen(true); flatListRef.current?.scrollToOffset({ offset: 0, animated: true }); }}
                      onTellMore={() => setPrefill({ text: '', key: Date.now() })} />
          </View>
        )}
        {loading ? (
          <View style={styles.center}>
            <ActivityIndicator color={colors.primary} />
          </View>
        ) : (
          <View style={styles.flex}>
          <FlatList
            ref={flatListRef}
            data={allMessages}
            keyExtractor={(m, idx) => m.id ?? m.localId ?? (m.guestId || m.createdAt ? `${m.guestId ?? ''}:${m.createdAt ?? ''}` : String(idx))}
            // Reply-quote taps call scrollToIndex on the parent message; on iOS
            // that throws (crashing JS) if the target is currently virtualized
            // off-screen. Silent no-op matches the other surfaces (city-chat,
            // dm, event): no crash, no jump if the message isn't laid out.
            onScrollToIndexFailed={() => {}}
            renderItem={renderMessage}
            onViewableItemsChanged={onViewableItemsChanged}
            viewabilityConfig={viewabilityConfig}
            inverted
            // Virtualization budget: render fewer rows per batch / keep a smaller
            // window mounted so a busy feed doesn't mount dozens of heavy bubbles.
            windowSize={9}
            maxToRenderPerBatch={8}
            initialNumToRender={12}
            removeClippedSubviews
            contentContainerStyle={styles.listContent}
            onScroll={e => {
              const y = e.nativeEvent.contentOffset.y;
              const away = y > 600;
              setAwayFromLatest(v => (v === away ? v : away));
              if (!away) setNewBelow(0);
            }}
            scrollEventThrottle={100}
            keyboardShouldPersistTaps="handled"
            onEndReached={hasMore ? loadOlder : undefined}
            onEndReachedThreshold={0.2}
            ListFooterComponent={
              loadingOlder ? (
                <View style={styles.loadingOlderWrap}>
                  <ActivityIndicator size="small" color={colors.muted} />
                </View>
              ) : (!hasMore && !loading && messages.length > 0) ? (
                <View style={styles.loadingOlderWrap}>
                  <Text style={styles.beginningText}>{t('beginning')}</Text>
                </View>
              ) : undefined
            }
            ListEmptyComponent={
              <View style={styles.emptyWrap}>
                <EmptyState icon="chatbubbles-outline" title={t('emptyTitle')} body={t('emptySub')} />
              </View>
            }
          />
          {awayFromLatest && (
            <ScrollToLatest count={newBelow} onPress={() => { flatListRef.current?.scrollToOffset({ offset: 0, animated: true }); setNewBelow(0); }} />
          )}
          {/* Soft fade at the list's top edge, so a bubble cut by the scroll
              (only its timestamp left) reads as "more above". */}
          <View pointerEvents="none" style={styles.topFade}>
            {TOP_FADE.map(o => <View key={o} style={[styles.topFadeStrip, { opacity: o }]} />)}
          </View>
          </View>
        )}

        {/* ── Ephemeral event banners - slide in above input, auto-dismissed ── */}

        {/* ── Guest @mention nudge - discreet, non-blocking signup prompt ── */}
        {mentionNudge && !account && (
          <View style={styles.notice}>
            <Banner icon="at-outline" text={t('mentionNudge')}
                    action={{ label: t('signUp', { ns: 'common' }), onPress: () => { setMentionNudge(false); router.push('/auth-gate'); } }}
                    onClose={() => setMentionNudge(false)} closeLabel={t('close', { ns: 'common' })} />
          </View>
        )}

        {/* ── Typing indicator bar ── */}
        {typingLabel && (
          <View style={styles.typingBar}>
            <Text style={styles.typingText}>{typingLabel}</Text>
          </View>
        )}

        {/* A quiet city chat today: three ways to start, prefilled in the composer. An event's day
            (its chat chips on) shows its own, in any city chat. */}
        {!keyboardUp && !loading && (quietToday || (channelScope === 'city' && !!chatEvent)) && (
          <QuickStart city={city?.name ? shortCityName(city.name) : null} themeKey={daily.data?.challenge?.theme?.key ?? null}
                      eventKey={channelScope === 'world' ? null : chatEvent?.key ?? null} world={channelScope === 'world'}
                      onPick={text => setPrefill({ text, key: Date.now() })} />
        )}

        {/* ── Input - web: .input-bar ── */}
        <ChatInput
          prefill={prefill}
          sending={sending}
          mentionContext={channelScope === 'world' ? 'world' : 'city'}
          mentionChannelId={channelScope === 'world' ? 'world' : channelId}
          // Drop the keyboard on send so the collapsed header + tab bar
          // re-appear (keyboardDidHide resets the focus-mode state).
          dismissOnSend
          onSendText={handleSendText}
          onSendImage={sendImage}
          placeholder={i18n.t(channelScope === 'world' ? 'composer.placeholderWorld' : 'composer.placeholderCity', { ns: 'common' })}
          pickImageRef={pickImageRef}
          onTypingStart={handleTypingStart}
          onTypingStop={handleTypingStop}
          replyingTo={replyingTo}
          onCancelReply={() => setReplyingTo(null)}
          editing={editingMsg}
          onSubmitEdit={submitEdit}
          onCancelEdit={() => setEditingMsg(null)}
          // "+" menu (SPEC 9.6): creating a Hi plan / a Hi now lives here (city Chat).
          onCreatePlan={channelScope === 'city' ? () => router.push((account ? '/event/create' : '/auth-gate?reason=create_event&returnTo=%2Fevent%2Fcreate') as never) : undefined}
          onHiNow={channelScope === 'city' ? () => router.push((account ? '/topic/create' : '/auth-gate?reason=create_hangout&returnTo=%2Ftopic%2Fcreate') as never) : undefined}
        />
      </KeyboardAvoidingView>

      <MessageActionSheet
        visible={actionSheetMsg !== null}
        reactions={actionSheetMsg?.reactions ?? []}
        onReact={emoji => { if (actionSheetMsg) handleReact(actionSheetMsg, emoji); }}
        onReply={actionSheetMsg ? () => handleReply(actionSheetMsg, 'reply_menu') : undefined}
        onCopy={actionSheetMsg?.content ? () => { Clipboard.setStringAsync(actionSheetMsg.content!).catch(() => {}); } : undefined}
        translateText={actionSheetMsg?.content}
        // Edit is text-only (no image/location edits); Delete works for any owned bubble.
        onEdit={actionSheetMsg && isOwnMessage(actionSheetMsg) && actionSheetMsg.type === 'text' && !actionSheetMsg.deletedAt && actionSheetMsg.content && !actionSheetMsg.content.startsWith('📍')
          ? () => handleEdit(actionSheetMsg) : undefined}
        onDelete={actionSheetMsg && isOwnMessage(actionSheetMsg) && !actionSheetMsg.deletedAt && !isDailyCard(actionSheetMsg)
          ? () => handleDelete(actionSheetMsg) : undefined}
        message={actionSheetMsg}
        onClose={() => setActionSheetMsg(null)}
        onSeeReactions={actionSheetMsg?.id ? (() => { const m = actionSheetMsg; return () => openReactions({ kind: 'chat', messageId: m.id!, place: channelScope === 'world' ? 'world' : 'city', from: 'menu' }); })() : undefined}
      />

      <ArrivalsSheet
        visible={arrivalsSheetOpen}
        arrivals={arrivals}
        onClose={() => setArrivalsSheetOpen(false)}
      />

      {/* World arrivals sheet - global "who just landed", each with city + flag. */}
      <Sheet visible={showWorldArrivals} onClose={() => setShowWorldArrivals(false)} closeLabel={t('close', { ns: 'common' })} style={styles.waSheet}>
        <SheetTitle>{t('world.arrivalsTitle')}</SheetTitle>
        {worldArrivals.length === 0 ? (
          <EmptyState body={t('world.arrivalsEmpty')} />
        ) : (
          <SheetFlatList
            data={worldArrivals}
            keyExtractor={(a, i) => `${a.guestId ?? a.userId ?? a.nickname}-${a.createdAt}-${i}`}
            renderItem={({ item: a, index }) => (
              <ListRow
                divider={index > 0}
                style={styles.waRow}
                leading={<Avatar uri={a.thumbAvatarUrl ? thumbUrl(a.thumbAvatarUrl) : null} name={a.nickname ?? '?'} size={36} fallback="color" />}
                title={a.nickname ?? ''}
                value={`${cityFlag(a.country ?? undefined)} ${a.city ?? ''} · ${formatSmartTime(a.createdAt)}`}
                chevron={false}
                onPress={() => {
                  // Tap → open the arriver's profile (guard guests behind auth gate).
                  if (a.userId) {
                    if (!canAccessProfile(account)) { setShowWorldArrivals(false); router.push('/auth-gate'); return; }
                    setShowWorldArrivals(false);
                    router.push({ pathname: '/user/[id]', params: { id: a.userId } });
                  } else if (a.guestId) {
                    setShowWorldArrivals(false);
                    router.push({ pathname: '/user/guest', params: { guestId: a.guestId, nickname: a.nickname ?? '' } });
                  }
                }}
              />
            )}
          />
        )}
      </Sheet>
    </SafeAreaView>
  );
}

// ── Styles ────────────────────────────────────────────────────────────────────

const TOP_FADE = [0.9, 0.55, 0.25, 0.08];

/**
 * A quiet city chat (V3 polish 5): three quick-start chips above the
 * composer, "👋 Hi Saigon!", "Who's around tonight?" and one on today's theme;
 * a tap fills the composer (never sends).
 */
function QuickStart({ city, themeKey, eventKey, world = false, onPick }: {
  city: string | null; themeKey: string | null; eventKey: string | null; world?: boolean; onPick: (text: string) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('chat');
  // The World has its own: a hello from my city, and two questions for every city.
  const chips = world ? [
    city ? t('quick.world.hiFrom', { city }) : t('quick.world.hi'),
    t('quick.world.like'),
    t('quick.world.from'),
  ] : eventKey === 'halloween' ? [
    t('quick.halloween.boo'),
    city ? t('quick.halloween.happy', { city }) : t('quick.halloween.happyNoCity'),
    t('quick.halloween.tonight'),
  ] : [
    city ? t('quick.hi', { city }) : null,
    t('quick.tonight'),
    themeKey ? t(`quick.theme.${themeKey}`, { defaultValue: '' }) : null,
  ].filter((x): x is string => !!x);
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.quickRow} contentContainerStyle={styles.quick} keyboardShouldPersistTaps="handled">
      {chips.map(c => (
        <TouchableOpacity key={c} style={styles.quickChip} onPress={() => onPick(c)} accessibilityRole="button" testID="chat-quick">
          <Text style={styles.quickText} numberOfLines={1}>{c}</Text>
        </TouchableOpacity>
      ))}
    </ScrollView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // Replies under a shared Hi answer: indented, a thin line on their left (2026-12-20 mockup).
  thread: { marginLeft: 44, paddingLeft: 10, borderLeftWidth: 2, borderLeftColor: c.line, marginBottom: 6 },
  container:      { flex: 1, backgroundColor: c.bg },
  cityLine:       { fontSize: 13.5, lineHeight: 18, color: c.muted },
  flex:           { flex: 1 },
  topFade:        { position: 'absolute', top: 0, left: 0, right: 0 },
  topFadeStrip:   { height: 3, backgroundColor: c.bg },
  quickRow:       { flexGrow: 0, flexShrink: 0 },
  quick:          { gap: Space.sm, paddingHorizontal: Space.md, paddingBottom: Space.sm, alignItems: 'center' },
  quickChip:      { minHeight: 36, justifyContent: 'center', paddingHorizontal: Space.lg, borderRadius: 18, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2 },
  quickText:      { fontSize: FontSizes.sm, fontWeight: '700', color: c.text },
  header:         { gap: Space.md, paddingBottom: Space.sm, backgroundColor: c.bg },
  headerButtons:  { flexDirection: 'row', gap: Space.sm },
  inset:          { paddingHorizontal: Spacing.md },
  peopleChip:     { alignSelf: 'flex-start', minHeight: 44, justifyContent: 'center', paddingHorizontal: Space.lg, borderRadius: Radius.full,
                    borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  peopleChipText: { fontSize: FontSizes.sm, fontWeight: '600', color: c.text },
  errorBanner:    { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44, marginHorizontal: Spacing.md, marginBottom: Space.sm,
                    paddingHorizontal: Space.md, borderRadius: Radius.button, borderWidth: Border, borderColor: c.red, backgroundColor: c.bg2 },
  errorBannerText:{ flex: 1, fontSize: FontSizes.xs, fontWeight: '600', color: c.red },
  center:         { flex: 1, justifyContent: 'center', alignItems: 'center', padding: Spacing.lg },
  pollWrap:       { paddingTop: Space.sm, paddingBottom: Space.xs },
  listContent:    { paddingTop: 28, paddingBottom: 18 },
  loadingOlderWrap: { paddingVertical: Space.lg, alignItems: 'center' },
  beginningText:  { fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  emptyWrap:      { flex: 1, justifyContent: 'center', padding: Spacing.lg },
  notice:         { paddingHorizontal: Spacing.md, paddingBottom: Space.sm },
  typingBar:      { paddingHorizontal: Spacing.md, paddingVertical: Space.sm },
  typingText:     { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted, fontStyle: 'italic' },
  waSheet:        { maxHeight: '75%' },
  waRow:          { paddingHorizontal: 0 },
});

/** A question of the day in the reader's language (payload.questionI18n, 2026-12-20), else as posted. */
function questionText(m: Message, lang: string): string {
  const tr = ((m.payload ?? {}) as { questionI18n?: Record<string, string> }).questionI18n;
  return tr?.[lang] ?? m.content ?? '';
}
