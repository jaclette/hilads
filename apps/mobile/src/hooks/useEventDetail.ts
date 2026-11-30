import { useState, useEffect, useCallback } from 'react';
import { fetchEventById, toggleEventParticipation } from '@/api/events';
import { useApp } from '@/context/AppContext';
import { router } from 'expo-router';
import type { HiladsEvent } from '@/types';

interface Result {
  event:            HiladsEvent | null;
  cityName:         string | null;
  loading:          boolean;
  error:            string | null;
  /** true when the backend returned 410 Gone - the event was deleted (vs never found). */
  removed:          boolean;
  toggling:         boolean;
  isOwner:          boolean;
  toggleParticipation: () => Promise<void>;
  reload:           () => void;
}

export function useEventDetail(eventId: string): Result {
  const { identity, account } = useApp();
  // Use guestId (persistent across restarts) not sessionId (ephemeral per boot).
  // Participation keyed by guestId survives app restarts correctly.
  const guestId  = identity?.guestId;
  const nickname = account?.display_name ?? identity?.nickname ?? '';

  const [event,    setEvent]    = useState<HiladsEvent | null>(null);
  const [cityName, setCityName] = useState<string | null>(null);
  const [loading,  setLoading]  = useState(true);
  const [error,    setError]    = useState<string | null>(null);
  const [removed,  setRemoved]  = useState(false);
  const [toggling, setToggling] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    setRemoved(false);
    try {
      // Pass guestId so the backend embeds is_participating + participant_count
      // directly in the event object - no secondary fetch needed, no race condition.
      const res = await fetchEventById(eventId, guestId ?? undefined);
      if (res && 'removed' in res) {
        // 410 Gone - the event was deleted. Surface a distinct "removed" state
        // so the screen shows a friendly message instead of "Event not found".
        setEvent(null);
        setRemoved(true);
      } else {
        setEvent(res?.event ?? null);
        setCityName(res?.cityName ?? null);
      }
    } catch {
      setError('Failed to load event');
    } finally {
      setLoading(false);
    }
  }, [eventId, guestId]);

  useEffect(() => { load(); }, [load]);

  const toggleParticipation = useCallback(async () => {
    if (!guestId || !event || toggling) return;
    // Joining a plan needs an account (Hi, 2026-11-30): a guest gets the sign-up card, then comes back here.
    if (!account && !event.is_participating) {
      router.push(`/auth-gate?reason=join_plan&returnTo=${encodeURIComponent(`/event/${event.id}`)}` as never);
      return;
    }
    setToggling(true);
    try {
      const { count, isIn } = await toggleEventParticipation(event.id, guestId, nickname);
      console.log('[event] toggle →', { isIn, count, eventId: event.id, guestId: guestId.slice(0, 8) });
      setEvent(prev => prev ? { ...prev, participant_count: count, is_participating: isIn } : prev);
    } catch (err) {
      console.error('[event] toggle failed:', err);
      // Re-fetch event to get true server state after a failure
      fetchEventById(event.id, guestId).then(res => {
        if (res && 'event' in res) setEvent(res.event);
      });
    } finally {
      setToggling(false);
    }
  }, [event, guestId, nickname, toggling, account]);

  // Ownership match - registered users match by account.id (stable across
  // devices / re-installs), guests by persistent guestId. The guest_id check
  // alone broke when a registered user opened an event from a device other
  // than the one that created it (different identity.guestId, same account):
  // the Edit CTA disappeared even though they own the event.
  const isOwner = Boolean(
    (account?.id && event?.created_by && event.created_by === account.id) ||
    (identity?.guestId && event?.guest_id && event.guest_id === identity.guestId),
  );

  return { event, cityName, loading, error, removed, toggling, isOwner, toggleParticipation, reload: load };
}
