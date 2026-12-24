import AsyncStorage from '@react-native-async-storage/async-storage';
import { postGuestWelcomeEvent, type GuestWelcomeData } from '@/api/guestWelcome';
import { track } from '@/services/analytics';

/**
 * The guest welcome (owner, 2026-12-24, docs/mockups/guest-welcome.html): a full screen for a guest who opens the app
 * again, to bring them to sign up. It replaces the guest reminder card on Today (1 tap for 84 views).
 *  - never on the very first launch; from the second, when the app opens (a cold start), once a day at most;
 *  - after three closes (X or "Maybe later"), never again (guest_welcome_stopped);
 *  - never for an account, nor over a deep link, an opened push, the first run or any screen but a tab (the host checks);
 *  - Admin's switch (GET /guest-welcome enabled).
 * The phone keeps its launch count, its last day shown and its closes.
 */
const KEY = 'hilads_guest_welcome_v1';
const MAX_CLOSES = 3;

interface Prefs { launches: number; lastDay: string | null; closes: number; stopped: boolean }

let prefs: Prefs | null = null;
/** The screen's content and context while it is open (set by the host just before it opens the route). */
let open: { data: GuestWelcomeData; launch: number; guessed: boolean } | null = null;
/** "I'm in" was tapped: the next account created in this app session counts as created from the screen. */
let signupPending = false;

const today = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

async function load(): Promise<Prefs> {
  if (prefs) return prefs;
  try {
    const raw = await AsyncStorage.getItem(KEY);
    prefs = raw ? { launches: 0, lastDay: null, closes: 0, stopped: false, ...JSON.parse(raw) } : null;
  } catch { prefs = null; }
  return prefs ?? { launches: 0, lastDay: null, closes: 0, stopped: false };
}

function save(p: Prefs) {
  prefs = p;
  AsyncStorage.setItem(KEY, JSON.stringify(p)).catch(() => {});
}

/**
 * Counts this cold start, once. A phone that ran the app before this version had no count: it is not a first launch
 * (newInstall false), so it starts at 2.
 */
export async function countLaunch(newInstall: boolean): Promise<number> {
  const p = await load();
  const launches = (p.launches > 0 ? p.launches : (newInstall ? 0 : 1)) + 1;
  save({ ...p, launches });
  return launches;
}

/** May the screen show now (the phone's side: second launch or later, not today yet, fewer than three closes)? */
export async function mayShow(): Promise<boolean> {
  const p = await load();
  return !p.stopped && p.closes < MAX_CLOSES && p.launches >= 2 && p.lastDay !== today();
}

export function setOpen(data: GuestWelcomeData, launch: number, guessed: boolean): void {
  open = { data, launch, guessed };
}

export function currentWelcome() { return open; }

/** The screen is on: today is used. */
export async function markShown(): Promise<void> {
  const p = await load();
  save({ ...p, lastDay: today() });
  if (!open) return;
  const props = { launch: open.launch, guessed: open.guessed, players: open.data.countries, faces: open.data.faces.length,
                  trip_count: open.data.trip?.count ?? null };
  track('guest_welcome_shown', props);
  postGuestWelcomeEvent('shown', { launch: open.launch, guessed: open.guessed });
}

export function markTapped(): void {
  signupPending = true;
  track('guest_welcome_tapped', { launch: open?.launch ?? null, guessed: open?.guessed ?? null });
  postGuestWelcomeEvent('tapped', { launch: open?.launch, guessed: open?.guessed });
}

/** Closed by the X or "Maybe later": the third close stops it for good. */
export async function markClosed(how: 'x' | 'later'): Promise<void> {
  const p = await load();
  const closes = p.closes + 1;
  const stopped = closes >= MAX_CLOSES;
  save({ ...p, closes, stopped });
  track('guest_welcome_closed', { how, closes, launch: open?.launch ?? null, guessed: open?.guessed ?? null });
  postGuestWelcomeEvent('closed', { launch: open?.launch, guessed: open?.guessed });
  if (stopped) {
    track('guest_welcome_stopped', { closes });
    postGuestWelcomeEvent('stopped', { launch: open?.launch, guessed: open?.guessed });
  }
}

/** An account appeared in this app session: counted once if "I'm in" was tapped on the screen. */
export function accountCreated(): void {
  if (!signupPending) return;
  signupPending = false;
  track('guest_welcome_account_created', { launch: open?.launch ?? null, guessed: open?.guessed ?? null });
  postGuestWelcomeEvent('created', { launch: open?.launch, guessed: open?.guessed });
}

/** The players' own hello, by their app language, for the speech bubbles. */
export const HELLO: Record<string, string> = {
  en: 'Hello!', fr: 'Salut !', vi: 'Xin chào!', es: '¡Hola!', it: 'Ciao!', 'pt-br': 'Oi!', 'pt-pt': 'Olá!', de: 'Hallo!',
  nl: 'Hoi!', 'zh-hans': '你好！', 'zh-hant': '你好！', ja: 'こんにちは！', ko: '안녕하세요!', fil: 'Kumusta!', th: 'สวัสดี!',
  id: 'Halo!', hi: 'नमस्ते!', ru: 'Привет!', ar: 'مرحبا!',
};

/** Two hellos in two of the faces' languages (different words), or fewer when the faces share one. */
export function twoHellos(faces: GuestWelcomeData['faces']): string[] {
  const out: string[] = [];
  for (const f of faces) {
    const h = HELLO[f.locale];
    if (h && !out.includes(h)) out.push(h);
    if (out.length === 2) break;
  }
  return out;
}
