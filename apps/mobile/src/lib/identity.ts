import AsyncStorage from '@react-native-async-storage/async-storage';
import type { City, GuestIdentity } from '@/types';
import { API_URL } from '@/constants';
import { appHeaders } from '@/lib/appVersion';
import { loadGuestKey, setGuestKey } from '@/lib/guestKey';

const STORAGE_KEY = 'hilads_guest_identity';

// ── UUID generation ───────────────────────────────────────────────────────────
// Produces a 32-char hex string (no dashes), matching the backend's format.

function generateHex(length: number): string {
  const chars = '0123456789abcdef';
  let result = '';
  for (let i = 0; i < length; i++) {
    result += chars[Math.floor(Math.random() * 16)];
  }
  return result;
}

export function generateGuestId(): string {
  return generateHex(32);
}

/** UUID v4 for per-session presence tracking (not persisted). */
export function generateSessionId(): string {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
  });
}

// ── Nickname generation ───────────────────────────────────────────────────────
// Mirrors the web NicknameGenerator pattern.

const ADJECTIVES = [
  'Urban', 'Night', 'City', 'Neon', 'Wild', 'Fast', 'Cool', 'Electric',
  'Velvet', 'Cosmic', 'Atomic', 'Solar', 'Lunar', 'Misty', 'Golden',
  'Silent', 'Brave', 'Sharp', 'Sleek', 'Bold',
];

const NOUNS = [
  'Fox', 'Owl', 'Wolf', 'Hawk', 'Bear', 'Tiger', 'Lynx', 'Raven',
  'Falcon', 'Viper', 'Rider', 'Drifter', 'Nomad', 'Ranger', 'Scout',
  'Spark', 'Flash', 'Storm', 'Blaze', 'Ghost',
];

export function generateNickname(): string {
  const adj  = ADJECTIVES[Math.floor(Math.random() * ADJECTIVES.length)];
  const noun = NOUNS[Math.floor(Math.random() * NOUNS.length)];
  return `${adj}${noun}`;
}

// ── Storage ───────────────────────────────────────────────────────────────────

/**
 * The guest's identity. Security audit C1: identity.guestId is the PUBLIC id (what every payload shows, what "is it
 * mine" compares); the KEY that proves it is in the Keychain (lib/guestKey). A device without a key gets one from
 * POST /guest/session; a device still on its own 32-hex id (every install before this version) exchanges it once
 * (legacyGuestId): the server moves its rows to the new identity and retires the old id. Offline, the device keeps its
 * old id (sent in bodies, as older builds do) and exchanges at the next launch.
 */
export async function loadOrCreateIdentity(): Promise<GuestIdentity> {
  let stored: GuestIdentity | null = null;
  try {
    const raw = await AsyncStorage.getItem(STORAGE_KEY);
    if (raw) {
      const parsed = JSON.parse(raw) as GuestIdentity;
      if (parsed.guestId && parsed.nickname) stored = parsed;
    }
  } catch {
    // Corrupted storage - create fresh identity
  }
  const key = await loadGuestKey();
  if (stored && key) return stored;

  // No key yet: exchange the old id (or start fresh), within a few seconds.
  const session = await requestGuestSession(stored?.nickname ?? null, stored && !key ? stored.guestId : null);
  if (session) {
    await setGuestKey(session.guestKey);
    const identity: GuestIdentity = {
      ...(stored ?? { mode: 'exploring' as const }),
      guestId:  session.guestId,
      nickname: stored?.nickname ?? session.nickname,
    };
    await saveIdentity(identity);
    return identity;
  }
  if (stored) return stored;

  const identity: GuestIdentity = {
    guestId:  generateGuestId(),
    nickname: generateNickname(),
    mode:     'exploring',
  };

  await saveIdentity(identity);
  return identity;
}

interface GuestSession { guestId: string; guestKey: string; nickname: string; rotated?: boolean }

/** POST /guest/session (4 s at most): a key and its public id; legacyGuestId exchanges an older install's own id. */
async function requestGuestSession(nickname: string | null, legacyGuestId: string | null): Promise<GuestSession | null> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 4000);
  try {
    const res = await fetch(`${API_URL}/guest/session`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', ...appHeaders() },
      body: JSON.stringify({ ...(nickname ? { nickname } : {}), ...(legacyGuestId ? { legacyGuestId } : {}) }),
      signal: controller.signal,
    });
    if (!res.ok) return null;
    const data = (await res.json()) as GuestSession;
    return /^gk1_[a-f0-9]{64}$/.test(data.guestKey ?? '') && /^[a-f0-9]{32}$/.test(data.guestId ?? '') ? data : null;
  } catch {
    return null;
  } finally {
    clearTimeout(timer);
  }
}

/**
 * A fresh guest identity after signing out (2026-12-01): a new key and public id, and a new auto nickname, so the
 * next person on this device doesn't inherit the previous account's guest id (Arrivals showed the old account) or
 * its name. The city and the mode stay. Offline: a local id, exchanged for a key at the next launch.
 */
export async function renewGuestIdentity(current: GuestIdentity | null): Promise<GuestIdentity> {
  const nickname = generateNickname();
  await setGuestKey(null);
  const session = await requestGuestSession(nickname, null);
  if (session) await setGuestKey(session.guestKey);
  const identity: GuestIdentity = {
    ...(current ?? { mode: 'exploring' as const }),
    guestId:  session?.guestId ?? generateGuestId(),
    nickname: session?.nickname ?? nickname,
  };
  await saveIdentity(identity);
  return identity;
}

export async function saveIdentity(identity: GuestIdentity): Promise<void> {
  await AsyncStorage.setItem(STORAGE_KEY, JSON.stringify(identity));
}

export async function clearIdentity(): Promise<void> {
  await AsyncStorage.removeItem(STORAGE_KEY);
  await setGuestKey(null);
}

// ── Detected (geo) city persistence ──────────────────────────────────────────
// Stored separately from the session identity so that "Back to my location"
// is immediately available on app start, before the background geo resolves.

const DETECTED_CITY_KEY = 'hilads_detected_city';

export async function loadDetectedCity(): Promise<City | null> {
  try {
    const raw = await AsyncStorage.getItem(DETECTED_CITY_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as City;
    return parsed?.channelId ? parsed : null;
  } catch {
    return null;
  }
}
