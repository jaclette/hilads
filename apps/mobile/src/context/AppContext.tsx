import React, {
  createContext,
  useContext,
  useState,
  useCallback,
  useMemo,
  useRef,
  useEffect,
  type ReactNode,
} from 'react';
import type { GuestIdentity, City, Message, User, OnlineUser, EventChatPreview } from '@/types';
import { setOnlineUsers as setPresence } from '@/lib/presenceStore';
import { authLogout } from '@/api/auth';
import { joinChannel } from '@/api/channels';
import { generateSessionId, renewGuestIdentity } from '@/lib/identity';
import { clearToken } from '@/services/session';
import { clearOffline, writeOffline } from '@/lib/offlineCache';
import { unregisterPushToken } from '@/services/push';
import { socket } from '@/lib/socket';
import { track, resetAnalytics } from '@/services/analytics';
import { EMPTY_BLOCKED_SET, type BlockedSet } from '@/lib/blockFilter';

// Pre-loaded data returned by POST /channels/{id}/bootstrap.
// Consumed once by chat (messages) tab on first render.
// Events and topics are fetched separately via GET /channels/{id}/now.
export interface BootstrapData {
  channelId:            string;
  messages:             Message[];
  hasMore:              boolean;
  hasUnreadDMs:         boolean | null;
  unreadNotifications:  number | null;
  /** The Hi header's live counts (here, members). */
  hi?:                  { here?: number; members?: number; cities?: number } | null;
}

// Matches web geoState values exactly:
// 'pending'   → permission dialog showing ("› requesting location...")
// 'resolving' → coords acquired, calling /location/resolve ("› locating...")
// 'resolved'  → city known, show city card
// 'denied'    → user denied permission
// 'error'     → GPS unavailable / API failure
export type GeoState = 'pending' | 'resolving' | 'resolved' | 'denied' | 'error';

interface AppState {
  booting:              boolean;
  bootError:            string | null;
  identity:             GuestIdentity | null;
  sessionId:            string | null;   // UUID v4, per-session, not persisted
  account:              User | null;
  city:                 City | null;
  wsConnected:          boolean;
  unreadDMs:            number;
  unreadNotifications:  number;
  eventChatPreviews:    Record<string, EventChatPreview>; // per event-id unread state
  activeEventId:        string | null;   // event/[id] screen currently mounted
  activeDmId:           string | null;   // dm/[id] screen currently mounted
  geoState:             GeoState;
  detectedCity:         City | null;     // geo-resolved city, shown on landing screen
  justPlacedCity:       City | null;     // IP-auto-placed city (first launch) → one-shot banner
  joined:               boolean;         // true once user has joined a city (or auto-rejoined)
  bootstrapData:        BootstrapData | null; // pre-loaded from /bootstrap, consumed once by tabs
  showAccountWelcome:   boolean;         // one-time congrats screen shown right after signup
  // Monotonic counter bumped when a chat reminder card auto-dismisses; the tab
  // bar watches it to pulse the NOW icon once. Throttled so a burst = one pulse.
  nowPulse:             number;
  // Outgoing block set (users / guests this account has blocked). Hydrated once
  // on boot via fetchMyBlocks() and patched optimistically on each block /
  // unblock action so the UI removes content instantly without a refetch.
  // The reverse direction (blocked-by-others) is server-side only.
  blockedSet:           BlockedSet;
}

interface AppActions {
  setIdentity:             (identity: GuestIdentity) => void;
  setSessionId:            (id: string) => void;
  setAccount:              (account: User | null) => void;
  setCity:                 (city: City) => void;
  setBooting:              (booting: boolean) => void;
  setBootError:            (error: string | null) => void;
  setWsConnected:          (connected: boolean) => void;
  setUnreadDMs:            (count: number | ((prev: number) => number)) => void;
  setUnreadNotifications:  (count: number | ((prev: number) => number)) => void;
  setEventChatPreview:     (eventId: string, preview: EventChatPreview) => void;
  removeEventChatPreview:  (eventId: string) => void;
  clearEventChatCounts:    () => void;
  setActiveEventId:        (id: string | null) => void;
  setActiveDmId:           (id: string | null) => void;
  setGeoState:             (state: GeoState) => void;
  setDetectedCity:         (city: City | null) => void;
  setJustPlacedCity:       (city: City | null) => void;
  setJoined:               (joined: boolean) => void;
  setOnlineUsers:          (users: OnlineUser[]) => void;
  setBootstrapData:        (data: BootstrapData | null) => void;
  setShowAccountWelcome:   (show: boolean) => void;
  /** Signal the NOW tab to pulse once (e.g. a chat reminder faded). Throttled. */
  pulseNow:                () => void;
  setBlockedSet:           (set: BlockedSet) => void;
  /** Optimistic add - call right before submitBlock() so UI updates instantly. */
  addBlocked:              (target: { userId?: string | null; guestId?: string | null }) => void;
  /** Optimistic remove - call right before unblock so the row disappears instantly. */
  removeBlocked:           (target: { userId?: string | null; guestId?: string | null }) => void;
  logout:                  () => Promise<void>;
  /** After signing in or up on a device already in a city: a new presence session and join, so the account arrives. */
  arriveAsAccount:         (nickname: string, userId: string) => Promise<void>;
}

const AppContext = createContext<(AppState & AppActions) | null>(null);

// Max event-chat previews kept in memory at once (newest by previewAt win).
const EVENT_PREVIEW_CAP = 40;

export function AppProvider({ children }: { children: ReactNode }) {
  const [booting,      setBooting]      = useState(true);
  const [bootError,    setBootError]    = useState<string | null>(null);
  const [identity,     setIdentityRaw]  = useState<GuestIdentity | null>(null);
  const [sessionId,    setSessionId]    = useState<string | null>(null);
  const [account,      setAccount]      = useState<User | null>(null);
  // The signed-in account, kept on the phone: a launch while the API can't be reached
  // (a deploy, no network) still opens signed in (useAppBoot). Cleared on sign-out only.
  useEffect(() => { if (account) writeOffline('account', account); }, [account]);
  const [city,         setCity]         = useState<City | null>(null);
  const [wsConnected,             setWsConnected]             = useState(false);
  const [unreadDMs,               setUnreadDMs]               = useState(0);
  const [unreadNotifications,     setUnreadNotifications]     = useState(0);
  const [eventChatPreviews,       setEventChatPreviewsRaw]    = useState<Record<string, EventChatPreview>>({});
  const [activeEventId,           setActiveEventId]           = useState<string | null>(null);
  const [activeDmId,              setActiveDmId]              = useState<string | null>(null);
  const [geoState,                setGeoState]                = useState<GeoState>('pending');
  const [detectedCity, setDetectedCity] = useState<City | null>(null);
  const [justPlacedCity, setJustPlacedCity] = useState<City | null>(null);
  const [joined,         setJoined]         = useState(false);
  const [bootstrapData,  setBootstrapData]  = useState<BootstrapData | null>(null);
  const [showAccountWelcome, setShowAccountWelcome] = useState(false);
  const [nowPulse,       setNowPulse]       = useState(0);
  const lastPulseAtRef   = useRef(0);
  const [blockedSet,     setBlockedSetRaw]  = useState<BlockedSet>(EMPTY_BLOCKED_SET);

  // Bump nowPulse, but at most once per 1.5s so a burst of card dismissals
  // (e.g. several event pills fading together) triggers a single tab pulse.
  const pulseNow = useCallback(() => {
    const now = Date.now();
    if (now - lastPulseAtRef.current < 1500) return;
    lastPulseAtRef.current = now;
    setNowPulse(n => n + 1);
  }, []);

  const setBlockedSet = useCallback((next: BlockedSet) => setBlockedSetRaw(next), []);

  const addBlocked = useCallback((target: { userId?: string | null; guestId?: string | null }) => {
    setBlockedSetRaw(prev => {
      const userIds  = new Set(prev.userIds);
      const guestIds = new Set(prev.guestIds);
      if (target.userId)  userIds.add(target.userId);
      if (target.guestId) guestIds.add(target.guestId);
      return { userIds, guestIds };
    });
  }, []);

  const removeBlocked = useCallback((target: { userId?: string | null; guestId?: string | null }) => {
    setBlockedSetRaw(prev => {
      const userIds  = new Set(prev.userIds);
      const guestIds = new Set(prev.guestIds);
      if (target.userId)  userIds.delete(target.userId);
      if (target.guestId) guestIds.delete(target.guestId);
      return { userIds, guestIds };
    });
  }, []);

  const setIdentity = useCallback((id: GuestIdentity) => setIdentityRaw(id), []);

  // Bounded: this Record was only ever cleared on logout, so it grew per
  // event-chat across every city for the whole session (and the spread made
  // each context update heavier). Cap to the newest N by previewAt.
  const setEventChatPreview = useCallback((eventId: string, preview: EventChatPreview) => {
    setEventChatPreviewsRaw(prev => {
      const next = { ...prev, [eventId]: preview };
      const keys = Object.keys(next);
      if (keys.length > EVENT_PREVIEW_CAP) {
        keys.sort((a, b) => (next[a].previewAt < next[b].previewAt ? -1 : 1));
        for (let i = 0; i < keys.length - EVENT_PREVIEW_CAP; i++) delete next[keys[i]];
      }
      return next;
    });
  }, []);

  const removeEventChatPreview = useCallback((eventId: string) => {
    setEventChatPreviewsRaw(prev => {
      if (!prev[eventId]) return prev;
      const next = { ...prev };
      delete next[eventId];
      return next;
    });
  }, []);

  const clearEventChatCounts = useCallback(() => {
    setEventChatPreviewsRaw(prev => {
      const next: Record<string, EventChatPreview> = {};
      for (const [id, p] of Object.entries(prev)) next[id] = { ...p, count: 0 };
      return next;
    });
  }, []);

  // The latest identity / city / session, for the callbacks below (stable, so they read refs).
  const identityRef = useRef(identity);
  const cityRef = useRef(city);
  useEffect(() => { identityRef.current = identity; }, [identity]);
  useEffect(() => { cityRef.current = city; }, [city]);

  const arriveAsAccount = useCallback(async (nickname: string, userId: string) => {
    const c = cityRef.current;
    const id = identityRef.current;
    if (!c || !id) return;
    // A new presence session: the server records an arrival only for a session it hasn't seen in this city.
    const sid = generateSessionId();
    setSessionId(sid);
    await joinChannel(c.channelId, sid, id.guestId, nickname, undefined, 'saved').catch(() => {});
    socket.joinCity(c.channelId, sid, nickname, userId, id.guestId);
  }, []);

  const logout = useCallback(async () => {
    track('auth_logout');
    resetAnalytics();
    // Tear down the WS first so its reconnect timer doesn't replay
    // joinRoom/joinUser against a session the server is about to reject -
    // that produces a 1006 reconnect loop after sign-out. resetPending()
    // also drops any cached pendingCity / pendingUser so a future reconnect
    // doesn't silently re-join the signed-out account's rooms.
    socket.disconnect();
    socket.resetPending();
    await unregisterPushToken().catch(() => {}); // remove device token before clearing auth
    await authLogout();
    await clearToken();
    clearOffline('account');
    setAccount(null);
    setUnreadDMs(0);
    setUnreadNotifications(0);
    setEventChatPreviewsRaw({});
    setBlockedSetRaw(EMPTY_BLOCKED_SET);
    // A fresh guest (new key, id and nickname): the next person on this device inherits neither the account's guest
    // id nor its name; a new presence session goes with it.
    const fresh = await renewGuestIdentity(identityRef.current).catch(() => null);
    if (fresh) setIdentityRaw(fresh);
    setSessionId(generateSessionId());
    // Reconnect as guest so sign-in.tsx's later joinCity isn't silently
    // dropped against a closed socket.
    socket.connect();
  }, []);

  // Stable wrappers (hoisted out of the value object so the value can be
  // memoized below - hooks can't run inside useMemo).
  const setSessionIdCb          = useCallback((id: string) => setSessionId(id), []);
  const setCityCb               = useCallback((c: City) => setCity(c), []);
  const setActiveEventIdCb      = useCallback((id: string | null) => setActiveEventId(id), []);
  const setActiveDmIdCb         = useCallback((id: string | null) => setActiveDmId(id), []);
  const setGeoStateCb           = useCallback((s: GeoState) => setGeoState(s), []);
  const setDetectedCityCb       = useCallback((c: City | null) => setDetectedCity(c), []);
  const setJoinedCb             = useCallback((j: boolean) => setJoined(j), []);
  // Presence lives in its own store (lib/presenceStore): it changes too often for the context.
  const setOnlineUsersCb        = useCallback((u: OnlineUser[]) => setPresence(u), []);
  const setBootstrapDataCb      = useCallback((d: BootstrapData | null) => setBootstrapData(d), []);
  const setShowAccountWelcomeCb = useCallback((s: boolean) => setShowAccountWelcome(s), []);

  // Memoize the context value. Without this a NEW object was created on every
  // provider render, so every WS-driven state tick (presence, online users,
  // unread counts) re-rendered ALL useApp() consumers - and a city switch,
  // which bursts several such ticks, felt heavy. Every callback below is stable
  // (useState setters / useCallback []), so the value only changes when real
  // state changes.
  const value = useMemo(() => ({
    booting, bootError, identity, sessionId, account, city, wsConnected,
    unreadDMs, unreadNotifications, eventChatPreviews, activeEventId, activeDmId,
    geoState, detectedCity, justPlacedCity, joined, bootstrapData, showAccountWelcome, nowPulse, blockedSet,
    setBooting, setBootError,
    setIdentity,
    setSessionId:            setSessionIdCb,
    setAccount,
    setCity:                 setCityCb,
    setWsConnected,
    setUnreadDMs,
    setUnreadNotifications,
    setEventChatPreview,
    removeEventChatPreview,
    clearEventChatCounts,
    setActiveEventId:        setActiveEventIdCb,
    setActiveDmId:           setActiveDmIdCb,
    setGeoState:             setGeoStateCb,
    setDetectedCity:         setDetectedCityCb,
    setJustPlacedCity,
    setJoined:               setJoinedCb,
    setOnlineUsers:          setOnlineUsersCb,
    setBootstrapData:        setBootstrapDataCb,
    setShowAccountWelcome:   setShowAccountWelcomeCb,
    pulseNow,
    setBlockedSet,
    addBlocked,
    removeBlocked,
    logout,
    arriveAsAccount,
  }), [
    booting, bootError, identity, sessionId, account, city, wsConnected,
    unreadDMs, unreadNotifications, eventChatPreviews, activeEventId, activeDmId,
    geoState, detectedCity, justPlacedCity, joined, bootstrapData, showAccountWelcome, nowPulse, blockedSet,
    setIdentity, setSessionIdCb, setAccount, setCityCb, setEventChatPreview,
    removeEventChatPreview, clearEventChatCounts, setActiveEventIdCb, setActiveDmIdCb,
    setGeoStateCb, setDetectedCityCb, setJoinedCb, setOnlineUsersCb, setBootstrapDataCb,
    setShowAccountWelcomeCb, pulseNow, setBlockedSet, addBlocked,
    removeBlocked, logout, arriveAsAccount,
  ]);

  return (
    <AppContext.Provider value={value}>
      {children}
    </AppContext.Provider>
  );
}

export function useApp() {
  const ctx = useContext(AppContext);
  if (!ctx) throw new Error('useApp must be used inside AppProvider');
  return ctx;
}
