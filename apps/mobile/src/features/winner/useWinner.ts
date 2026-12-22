import { useEffect, useSyncExternalStore } from 'react';
import { AppState } from 'react-native';
import { fetchWinner, type WinnerState } from '@/api/daily';

/**
 * The day's winner sets a challenge (2026-12-22): my right and my live challenge, one shared copy for Today's gold
 * card, the celebration and the form. Loaded for an account, again when the app comes back and after a send.
 * Nothing for a guest; an error keeps what we had (the feature is an extra, never blocks Today).
 */
let state: WinnerState | null = null;
let owner: string | null = null;
let loading = false;
const listeners = new Set<() => void>();
const emit = () => listeners.forEach(fn => fn());

export async function refreshWinner(userId?: string | null): Promise<void> {
  const who = userId === undefined ? owner : userId;
  if (!who) { if (state) { state = null; emit(); } return; }
  if (who !== owner) { owner = who; state = null; emit(); }
  if (loading) return;
  loading = true;
  try {
    const next = await fetchWinner();
    if (owner === who) { state = next; emit(); }
  } catch { /* keep the last state */ } finally {
    loading = false;
  }
}

export function setWinnerState(next: WinnerState): void {
  state = next;
  emit();
}

export function useWinner(userId: string | null | undefined): WinnerState | null {
  useEffect(() => {
    void refreshWinner(userId ?? null);
    const sub = AppState.addEventListener('change', s => { if (s === 'active') void refreshWinner(userId ?? null); });
    return () => sub.remove();
  }, [userId]);
  return useSyncExternalStore(
    fn => { listeners.add(fn); return () => { listeners.delete(fn); }; },
    () => (userId && owner === userId ? state : null),
  );
}
