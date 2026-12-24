import { Linking, Platform } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Notifications from 'expo-notifications';
import { hasPushPermission, requestAndRegisterPush } from '@/services/push';
import { track } from '@/services/analytics';

/**
 * Asking for notifications again (owner, 2026-12-24), at three moments: right after the first photo is posted
 * ('first_photo'), when the first like on my photos is seen ('first_like'), and on Today from day 2 ('day2', a card
 * for players with no device token). Our own card always comes first; the system request only follows a yes, so it
 * is never spent on a no. A permission refused for good opens the phone's settings instead.
 * Rules, per account on this phone: one card a day at most (any moment), never again after three refusals,
 * first_photo and first_like once each. Nothing when notifications are already allowed.
 * Events: push_ask_shown / _accepted / _refused / _system_shown / _granted / _denied / _settings_opened {moment, platform}.
 */
export type PushMoment = 'first_photo' | 'first_like' | 'day2';
export type PushAskChoice = 'yes' | 'no';

const MAX_REFUSALS = 3;
interface AskState { day: string | null; refusals: number; done: PushMoment[] }

const key = (accountId: string) => `hilads_push_ask_v1_${accountId}`;
const localDay = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

async function read(accountId: string): Promise<AskState> {
  try {
    const raw = await AsyncStorage.getItem(key(accountId));
    const s = raw ? JSON.parse(raw) as Partial<AskState> : {};
    return { day: s.day ?? null, refusals: Number(s.refusals) || 0, done: Array.isArray(s.done) ? s.done : [] };
  } catch {
    return { day: null, refusals: 0, done: [] };
  }
}
const write = (accountId: string, s: AskState) => AsyncStorage.setItem(key(accountId), JSON.stringify(s)).catch(() => {});

/** May this moment's card show now? (already allowed, a card today, three refusals, a one-time moment done: no) */
export async function canAskPush(accountId: string | null | undefined, moment: PushMoment): Promise<boolean> {
  if (!accountId) return false;
  if (await hasPushPermission()) return false;
  const s = await read(accountId);
  if (s.refusals >= MAX_REFUSALS || s.day === localDay()) return false;
  return moment === 'day2' || !s.done.includes(moment);
}

/** The card is on screen: it counts for today (and for good, for a one-time moment). */
export async function markPushAskShown(accountId: string, moment: PushMoment): Promise<void> {
  const s = await read(accountId);
  await write(accountId, { ...s, day: localDay(), done: moment === 'day2' || s.done.includes(moment) ? s.done : [...s.done, moment] });
  track('push_ask_shown', { moment, platform: Platform.OS });
}

/** The system already said no for good: our card's yes goes to the phone's settings. */
export async function pushBlocked(): Promise<boolean> {
  const p = await Notifications.getPermissionsAsync().catch(() => null);
  return !!p && p.status === 'denied' && p.canAskAgain === false;
}

/** The player's answer on our card: a no counts toward the three; a yes asks the system (or opens Settings). */
export async function answerPushAsk(accountId: string, moment: PushMoment, choice: PushAskChoice): Promise<void> {
  const base = { moment, platform: Platform.OS };
  if (choice === 'no') {
    const s = await read(accountId);
    await write(accountId, { ...s, refusals: s.refusals + 1 });
    track('push_ask_refused', base);
    return;
  }
  track('push_ask_accepted', base);
  if (await pushBlocked()) {
    track('push_ask_settings_opened', base);
    Linking.openSettings().catch(() => {});
    return;
  }
  track('push_ask_system_shown', base);
  await requestAndRegisterPush(null, { prompt: true }).catch(() => null);
  track((await hasPushPermission()) ? 'push_ask_granted' : 'push_ask_denied', base);
}

// ── The card host (first_photo, first_like): one sheet for the whole app ──────

export interface PushAskRequest { moment: Exclude<PushMoment, 'day2'>; name?: string | null; resolve: () => void }
type Listener = (r: PushAskRequest | null) => void;
let current: PushAskRequest | null = null;
const listeners = new Set<Listener>();

export function onPushAsk(fn: Listener): () => void {
  listeners.add(fn);
  fn(current);
  return () => { listeners.delete(fn); };
}
export function finishPushAsk(): void {
  const r = current;
  current = null;
  listeners.forEach(fn => fn(null));
  r?.resolve();
}

/** Show the card for a moment if the rules allow it; resolves once it is closed (or at once when it doesn't show). */
export async function askPush(accountId: string | null | undefined, moment: Exclude<PushMoment, 'day2'>, name?: string | null): Promise<void> {
  if (current || !(await canAskPush(accountId, moment))) return;
  await new Promise<void>(resolve => {
    current = { moment, name: name ?? null, resolve };
    listeners.forEach(fn => fn(current));
  });
}
