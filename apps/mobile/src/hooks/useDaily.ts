import { useCallback, useEffect, useRef, useState } from 'react';
import i18n from '@/i18n';
import { useFocusEffect } from 'expo-router';
import { useIsFocused } from 'expo-router/react-navigation';
import { readOffline, writeOffline } from '@/lib/offlineCache';
import { fetchDailyArchive, fetchDailyBoard, fetchDailyCalendar, fetchDailySheet, fetchDailyToday } from '@/api/daily';
import { useApp } from '@/context/AppContext';
import { onDailyDropped } from '@/lib/dailyEvents';
import { onFresh } from '@/lib/freshness';
import { isGpsCity } from '@/lib/gpsCityCorrection';
import { seedProofs, seedVotesLeft } from '@/features/daily/votes';
import { setSeasonalEvent } from '@/features/event/seasonal';
import type { DailyArchiveItem, DailyCalendar, DailyProof, DailySheet, DailyToday } from '@/types';
import { refreshFriendsToday } from '@/features/friends/today';

// Daily Challenge data hooks. Same plain useState/useEffect pattern as the rest
// of the app (no query library). Today's data refreshes on screen focus, when
// the app comes back to the foreground, and when the countdown reaches the
// next drop.

/**
 * Seconds until `nextDropAt`. Uses the server clock (serverTime at fetch) so a wrong phone
 * clock never shows a wrong countdown. It only wakes when the text changes: over an hour the
 * countdown shows hours and minutes, so once a minute; in the last hour, every second. It
 * stops while its screen isn't the one shown (a tab you left) and catches up when it is.
 */
export function useCountdown(nextDropAt: number | null | undefined, serverTime: number | null | undefined): number | null {
  const offset = useRef(0);
  const [left, setLeft] = useState<number | null>(null);
  const focused = useIsFocused();

  useEffect(() => {
    if (!nextDropAt) { setLeft(null); return; }
    offset.current = serverTime ? serverTime - Math.floor(Date.now() / 1000) : 0;
    if (!focused) return;
    let id: ReturnType<typeof setTimeout> | null = null;
    const tick = () => {
      const l = Math.max(0, nextDropAt - (Math.floor(Date.now() / 1000) + offset.current));
      setLeft(l);
      if (l <= 0) return;
      id = setTimeout(tick, l > 3600 ? ((l % 60) || 60) * 1000 : 1000);
    };
    tick();
    return () => { if (id) clearTimeout(id); };
  }, [nextDropAt, serverTime, focused]);

  return left;
}

/** The countdown turns to the warning color in the last 3 hours before the drop (SPEC 8.4). */
export const COUNTDOWN_WARNING_SECONDS = 3 * 3600;

export function isFinalHours(seconds: number | null): boolean {
  return seconds !== null && seconds <= COUNTDOWN_WARNING_SECONDS;
}

/** "6h 12m" / "12m" / "45s" - compact, locale-neutral. */
/**
 * A countdown in the app's language: hours and minutes ("20h 43m", FR
 * "20 h 43"), minutes and seconds in the last hour ("42m 07s").
 */
export function formatCountdown(seconds: number | null): string {
  if (seconds === null) return '';
  const s = Math.max(0, Math.floor(seconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const pad = (n: number) => String(n).padStart(2, '0');
  return h > 0
    ? i18n.t('countdown.hm', { ns: 'daily', h, m: pad(m) })
    : i18n.t('countdown.ms', { ns: 'daily', m, s: pad(s % 60) });
}

// Where I am, as Today last said: the sheet and the world tour's "Answer for [city]" use it.
let lastHere: DailyToday['here'] = null;
const hereListeners = new Set<() => void>();
function setLastHere(here: DailyToday['here']) {
  lastHere = here ?? null;
  hereListeners.forEach(l => l());
}
/** My own city (not the browsed one), from Today's last fetch: null when unknown. */
export function useHere(): DailyToday['here'] {
  const [here, setHere] = useState(lastHere);
  useEffect(() => {
    const l = () => setHere(lastHere);
    hereListeners.add(l);
    l();
    return () => { hereListeners.delete(l); };
  }, []);
  return here;
}

// Today's last answer and the sheets already loaded (Today prefetches today's), so the
// challenge sheet opens instantly from the hero: its top from Today, the rest from the
// cache, refreshed in the background.
let lastToday: DailyToday | null = null;

// Today's last answer kept on the phone, while its challenge still runs (before nextDropAt),
// its server clock moved on by the time it was kept (the countdown stays right).
async function keptToday(cityId: string | null | undefined): Promise<DailyToday | null> {
  const kept = await readOffline<{ at: number; data: DailyToday }>(`today:${cityId ?? ''}`);
  if (!kept || kept.data.nextDropAt * 1000 <= Date.now()) return null;
  return { ...kept.data, serverTime: kept.data.serverTime + Math.floor((Date.now() - kept.at) / 1000) };
}
export function getLastToday(): DailyToday | null { return lastToday; }
const sheetCache = new Map<string, DailySheet>();
const sheetKey = (date: string, scope: string, cityId: string | null | undefined) => `${date}|${scope}|${cityId ?? ''}|${i18n.language}`;
export function cachedSheet(date: string, scope: 'world' | 'city', cityId: string | null | undefined): DailySheet | null {
  return sheetCache.get(sheetKey(date, scope, cityId)) ?? null;
}
const prefetchedAt = new Map<string, number>();
/** Load a sheet into the cache (Today, once its challenge is known), at most once a minute. Errors are silent. */
export function prefetchSheet(date: string, scope: 'world' | 'city', cityId: string | null | undefined, guestId: string | null): void {
  const key = sheetKey(date, scope, cityId);
  if (Date.now() - (prefetchedAt.get(key) ?? 0) < 60_000) return;
  prefetchedAt.set(key, Date.now());
  fetchDailySheet(date, { scope, cityId, guestId })
    .then(s => { sheetCache.set(sheetKey(date, scope, cityId), s); })
    .catch(() => {});
}

// ── Today's data: one shared store per city (stale-while-revalidate) ─────────────
// Today, Map, Passport, Hi, the photo feed… all show today's challenge. They share one
// answer per city: a screen opened again shows it at once, and it's fetched again only when
// it's older than FRESH_MS (on focus), when the app comes back to the foreground, when the
// challenge drops, or on pull to refresh. (Each screen used to fetch its own on every focus
// and tick its own countdown every second, even from a tab you had left.)
const FRESH_MS = 30_000;
type TodayState = { data: DailyToday | null; loading: boolean; error: boolean };
type TodayEntry = {
  state: TodayState;
  listeners: Set<() => void>;
  inflight: Promise<void> | null;
  fetchedAt: number;
  failures: number;
  retry: ReturnType<typeof setTimeout> | null;
  drop: ReturnType<typeof setTimeout> | null;
  ctx: { cityId: string | null | undefined; hereId: string | null; hereGps: boolean; guestId: string | null; account: boolean };
};
const todayStores = new Map<string, TodayEntry>();

function todayEntry(key: string, ctx: TodayEntry['ctx']): TodayEntry {
  let e = todayStores.get(key);
  if (!e) {
    e = { state: { data: null, loading: true, error: false }, listeners: new Set(), inflight: null, fetchedAt: 0, failures: 0, retry: null, drop: null, ctx };
    todayStores.set(key, e);
    const entry = e;
    // Instant: today's last answer kept on the phone, while its challenge still runs.
    keptToday(ctx.cityId).then(kept => { if (kept && !entry.state.data) setTodayState(entry, { data: kept }); }).catch(() => {});
  }
  return e;
}

function setTodayState(e: TodayEntry, patch: Partial<TodayState>) {
  e.state = { ...e.state, ...patch };
  e.listeners.forEach(l => l());
}

function loadToday(e: TodayEntry, force: boolean): Promise<void> {
  if (e.inflight) return e.inflight;
  if (!force && e.state.data && Date.now() - e.fetchedAt < FRESH_MS) return Promise.resolve();
  const { cityId, hereId, hereGps } = e.ctx;
  e.inflight = (async () => {
    try {
      const d = await fetchDailyToday(cityId, hereId ? { cityId: hereId, gps: hereGps } : null);
      e.fetchedAt = Date.now();
      e.failures = 0;
      if (e.retry) { clearTimeout(e.retry); e.retry = null; }
      setTodayState(e, { data: d, loading: false, error: false });
      lastToday = d;
      setLastHere(d.here);
      setSeasonalEvent(d.event);
      // The sheet's photos and the Compare board, so the hero's tap opens them ready.
      const guestId = e.ctx.account ? null : e.ctx.guestId;
      if (d.challenge) {
        prefetchSheet(d.challenge.date, 'world', cityId, guestId);
        const boardKey = `board|${d.challenge.date}`;
        if (d.challenge.compare && Date.now() - (prefetchedAt.get(boardKey) ?? 0) > 60_000) {
          prefetchedAt.set(boardKey, Date.now());
          fetchDailyBoard(d.challenge.date, guestId).catch(() => {});
        }
      }
      if (d.challenge?.isActive) seedVotesLeft(d.myVotes?.left ?? null);
      writeOffline(`today:${cityId ?? ''}`, { at: Date.now(), data: d });
      // A new challenge drops when the countdown ends: fetch again a few seconds after.
      if (e.drop) clearTimeout(e.drop);
      const wait = (d.nextDropAt - d.serverTime + 5) * 1000;
      e.drop = wait > 0 && wait < 2 ** 31 - 1 ? setTimeout(() => { e.drop = null; if (e.listeners.size) loadToday(e, true); }, wait) : null;
    } catch (err) {
      console.warn('[daily] today failed:', String(err));
      // Unreachable (a deploy, no network): keep what's shown, else today's last answer kept on
      // the phone, and ask again on its own (5 s, 10 s, 20 s… at most a minute apart).
      const kept = e.state.data ? null : await keptToday(cityId);
      setTodayState(e, { loading: false, error: true, ...(kept && !e.state.data ? { data: kept } : null) });
      if (e.retry) clearTimeout(e.retry);
      e.retry = setTimeout(() => { e.retry = null; if (e.listeners.size) loadToday(e, true); }, Math.min(5000 * 2 ** e.failures++, 60_000));
    } finally {
      e.inflight = null;
    }
  })();
  return e.inflight;
}

/** Fetch Today again everywhere it is shown (closing the post's success screen: my photo is in). */
export function refreshToday(): void {
  todayStores.forEach(e => { e.fetchedAt = 0; if (e.listeners.size) void loadToday(e, true); });
  // My photo is in: the friends bar shows it, and my friends' photos open side by side (2026-12-23).
  void refreshFriendsToday();
}

// The app back in the foreground, a push about new content, or a drop announced (realtime): every city
// on screen fetches again (what's shown stays until the answer: stale-while-revalidate).
let todayWatchers = 0;
let offTodayGlobal: (() => void) | null = null;
function watchTodayGlobal() {
  if (todayWatchers++ > 0) return;
  const reloadAll = () => todayStores.forEach(e => { if (e.listeners.size) loadToday(e, true); });
  const offFresh = onFresh(reloadAll);
  const offDrop = onDailyDropped(reloadAll);
  offTodayGlobal = () => { offFresh(); offDrop?.(); };
}
function unwatchTodayGlobal() {
  if (--todayWatchers > 0) return;
  offTodayGlobal?.();
  offTodayGlobal = null;
}

/**
 * Today's challenge for a city (shared, see above). `countdown`: also the seconds until the
 * next drop (Today's ticket), ticking only while that screen is shown.
 */
export function useDailyToday(cityId: string | null | undefined, opts?: { countdown?: boolean }) {
  const { account, detectedCity, identity } = useApp();
  // A guest's own city: where the app placed them (GPS, else the IP guess). An account's comes from the server.
  const hereId  = account ? null : detectedCity?.channelId ?? null;
  const hereGps = isGpsCity(hereId);
  const key = `${cityId ?? ''}|${hereId ?? ''}|${hereGps ? 1 : 0}|${i18n.language}`;
  const entry = todayEntry(key, { cityId, hereId, hereGps, guestId: null, account: false });
  entry.ctx.guestId = identity?.guestId ?? null;
  entry.ctx.account = !!account;
  const [, rerender] = useState(0);

  useEffect(() => {
    const l = () => rerender(n => n + 1);
    entry.listeners.add(l);
    watchTodayGlobal();
    loadToday(entry, false);
    l();
    return () => { entry.listeners.delete(l); unwatchTodayGlobal(); };
  }, [entry]);
  useFocusEffect(useCallback(() => { loadToday(entry, false); }, [entry]));

  const { data, loading, error } = entry.state;
  const left = useCountdown(opts?.countdown ? data?.nextDropAt : null, data?.serverTime);
  const reload = useCallback(() => loadToday(entry, true), [entry]);
  return { data, loading, error, reload, secondsLeft: opts?.countdown ? left : null };
}

/**
 * The challenge sheet of one date: header + approved proofs (paged) + practical
 * info. `scope` switches World / City; `setMyProof` lets the screen reflect an
 * edit or delete without a refetch.
 */
export function useDailySheet(date: string, scope: 'world' | 'city', cityId: string | null | undefined) {
  const { identity, account } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  // Instant: the cached sheet (Today prefetched it), refreshed below.
  const [sheet, setSheet]           = useState<DailySheet | null>(() => cachedSheet(date, scope, cityId));
  const [loading, setLoading]       = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError]           = useState<'not_found' | 'failed' | null>(null);

  const load = useCallback(async () => {
    try {
      const s = await fetchDailySheet(date, { scope, cityId, guestId });
      seedSheet(s);
      sheetCache.set(sheetKey(date, scope, cityId), s);
      setSheet(s);
      setError(null);
    } catch (err) {
      const status = (err as { status?: number })?.status;
      setError(status === 404 ? 'not_found' : 'failed');
    } finally {
      setLoading(false);
    }
  }, [date, scope, cityId, guestId]);

  useEffect(() => {
    const cached = cachedSheet(date, scope, cityId);
    if (cached) { seedSheet(cached); setSheet(cached); }
    setLoading(true);
    load();
  }, [load]); // eslint-disable-line react-hooks/exhaustive-deps
  useFocusEffect(useCallback(() => { load(); }, [load]));
  // Back in the foreground, or a push about new content: fetch again (the list stays on screen meanwhile).
  const loadRef = useRef(load);
  loadRef.current = load;
  useEffect(() => onFresh(() => { loadRef.current(); }), []);

  const loadMore = useCallback(async () => {
    if (!sheet?.hasMore || loadingMore || sheet.nextBefore === null) return;
    setLoadingMore(true);
    try {
      const next = await fetchDailySheet(date, { scope, cityId, guestId, before: sheet.nextBefore });
      seedProofs(next.proofs, !!next.challenge?.isActive);
      setSheet(prev => prev ? {
        ...prev,
        proofs:     [...prev.proofs, ...next.proofs.filter(p => !prev.proofs.some(q => q.id === p.id))],
        hasMore:    next.hasMore,
        nextBefore: next.nextBefore,
      } : next);
    } catch (err) {
      console.warn('[daily] load more failed:', String(err));
    } finally {
      setLoadingMore(false);
    }
  }, [sheet, loadingMore, date, scope, cityId, guestId]);

  const setMyProof = useCallback((proof: DailyProof | null) => {
    setSheet(prev => prev ? { ...prev, myProof: proof } : prev);
  }, []);

  return { sheet, loading, loadingMore, error, reload: load, loadMore, setMyProof };
}

/** Share a sheet's vote state with every proof card (votes store). */
function seedSheet(s: DailySheet) {
  const open = !!s.challenge?.isActive;
  seedProofs([...s.proofs, s.myProof, ...(s.results?.world ?? []), ...(s.results?.cities ?? []), s.results?.cityBest], open);
  if (open) seedVotesLeft(s.myVotes?.left ?? null);
}

/**
 * Past challenges, newest first, paged by date: a live city's (World for a
 * dead city) or, with want = 'world', every city's; `theme` filters.
 */
export function useDailyArchive(cityId: string | null | undefined, theme: string | null = null, want: 'world' | 'city' = 'city', pageSize = 10) {
  const { identity, account } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const [items, setItems]     = useState<DailyArchiveItem[]>([]);
  const [scope, setScope]     = useState<'world' | 'city'>('city');
  const [hasMore, setHasMore] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  // First page, signed in: how many challenges I played (All challenges' collection banner).
  const [collection, setCollection] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const a = await fetchDailyArchive({ scope: want, cityId: want === 'city' ? cityId : null, guestId, theme, limit: pageSize });
      setItems(a.items);
      if (a.collection) setCollection(a.collection.played);
      setScope(a.scope);
      setHasMore(a.hasMore);
    } catch (err) {
      console.warn('[daily] archive failed:', String(err));
    } finally {
      setLoading(false);
    }
  }, [cityId, guestId, theme, want, pageSize]);

  useEffect(() => { setLoading(true); setItems([]); load(); }, [load]);

  const loadMore = useCallback(async () => {
    const last = items[items.length - 1];
    if (!hasMore || loadingMore || !last) return;
    setLoadingMore(true);
    try {
      const a = await fetchDailyArchive({ scope: want, cityId: want === 'city' ? cityId : null, guestId, theme, limit: pageSize, before: last.challenge.date });
      setItems(prev => [...prev, ...a.items.filter(i => !prev.some(p => p.challenge.id === i.challenge.id))]);
      setHasMore(a.hasMore);
    } catch (err) {
      console.warn('[daily] archive more failed:', String(err));
    } finally {
      setLoadingMore(false);
    }
  }, [items, hasMore, loadingMore, cityId, guestId, theme, want, pageSize]);

  return { items, scope, hasMore, loading, loadingMore, loadMore, reload: load, collection };
}

/**
 * Days from..to (Y-m-d, at most 62) with my status, and my streak. Refreshed on
 * focus. The response's `today` is the server's challenge date.
 */
export function useDailyCalendar(from: string, to: string) {
  const { account } = useApp();
  const [data, setData]       = useState<DailyCalendar | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    try {
      setData(await fetchDailyCalendar(from, to));
    } catch (err) {
      console.warn('[daily] calendar failed:', String(err));
    } finally {
      setLoading(false);
    }
  // account: my statuses change when I sign in or out
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [from, to, account?.id]);

  useEffect(() => { setLoading(true); load(); }, [load]);
  useFocusEffect(useCallback(() => { load(); }, [load]));
  return { data, loading, reload: load };
}

