import { useEffect, useState, useSyncExternalStore } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useApp } from '@/context/AppContext';
import { track } from '@/services/analytics';

/**
 * Profile completion (owner, 2026-12-19, docs/mockups/passport-incomplete.html). A profile is incomplete
 * without a photo, without a bio, or with the generated username (2026-12-21; Local/Exploring don't count). While it is, the Passport
 * tab shows a card at the top and its icon a dot, until dismissed: the first close hides them for
 * DISMISS_DAYS, they come back once, the second close hides them for good. Both go the moment the
 * profile is complete. The first time it becomes complete, the Passport card shows "Passport complete"
 * once (a mark only: no points). Kept on the device, per account.
 */
const DISMISS_DAYS = 7;
const KEY = (id: string) => `hilads.profileCompletion.${id}`;

interface Saved { dismissedAt: number | null; dismissals: number; sawIncomplete: boolean; celebrated: boolean }
const EMPTY: Saved = { dismissedAt: null, dismissals: 0, sawIncomplete: false, celebrated: false };

let current: { id: string | null; saved: Saved; loaded: boolean } = { id: null, saved: EMPTY, loaded: false };
const listeners = new Set<() => void>();
const emit = () => listeners.forEach(l => l());
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };
const snapshot = () => current;

function save(patch: Partial<Saved>) {
  const id = current.id;
  if (!id) return;
  current = { ...current, saved: { ...current.saved, ...patch } };
  AsyncStorage.setItem(KEY(id), JSON.stringify(current.saved)).catch(() => {});
  emit();
}

function load(id: string | null) {
  if (current.id === id) return;
  current = { id, saved: EMPTY, loaded: !id };
  emit();
  if (!id) return;
  AsyncStorage.getItem(KEY(id)).then(raw => {
    if (current.id !== id) return;
    let saved = EMPTY;
    try { if (raw) saved = { ...EMPTY, ...JSON.parse(raw) }; } catch { /* a broken value starts over */ }
    current = { id, saved, loaded: true };
    emit();
  }).catch(() => { if (current.id === id) { current = { ...current, loaded: true }; emit(); } });
}

export interface ProfileCompletion {
  /** A username of their own (not the generated "tinycrab63"); true for older servers. */
  hasUsername: boolean;
  hasPhoto: boolean;
  hasBio: boolean;
  incomplete: boolean;
  /** The Passport card and the tab's dot: incomplete and not dismissed. */
  show: boolean;
  /** "Passport complete", once, the first time it gets complete. */
  celebrate: boolean;
  dismiss: () => void;
  celebrated: () => void;
}

export function useProfileCompletion(): ProfileCompletion {
  const { account } = useApp();
  const id = account?.id ?? null;
  useEffect(() => { load(id); }, [id]);
  const state = useSyncExternalStore(subscribe, snapshot, snapshot);
  const hasPhoto = !!account?.profile_photo_url;
  const hasBio = !!account?.about_me?.trim();
  const hasUsername = !account?.username_generated;
  const incomplete = !!account && (!hasPhoto || !hasBio || !hasUsername);
  const ready = state.loaded && state.id === id;
  const s = state.saved;
  // The moment the screen mounted: enough to tell whether a dismissal's 7 days are over.
  const [now] = useState(() => Date.now());
  // Remember it was incomplete once: only that makes its completion a moment worth showing.
  useEffect(() => { if (ready && incomplete && !s.sawIncomplete) save({ sawIncomplete: true }); }, [ready, incomplete, s.sawIncomplete]);
  const snoozed = s.dismissals >= 2 || (s.dismissals === 1 && s.dismissedAt !== null && now - s.dismissedAt < DISMISS_DAYS * 86_400_000);
  return {
    hasUsername, hasPhoto, hasBio, incomplete,
    show: ready && incomplete && !snoozed,
    celebrate: ready && !incomplete && !!account && s.sawIncomplete && !s.celebrated,
    dismiss: () => {
      track('profile_completion_dismissed', { username: hasUsername, photo: hasPhoto, bio: hasBio, times: s.dismissals + 1 });
      save({ dismissedAt: Date.now(), dismissals: s.dismissals + 1 });
    },
    celebrated: () => save({ celebrated: true }),
  };
}

/** Where the Profile edit screen was opened from (analytics: profile_edit_opened). */
export type ProfileEditSource = 'passport_avatar' | 'passport_edit_button' | 'completion_card' | 'notification' | 'settings' | 'own_profile';
