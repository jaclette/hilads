import { useState } from 'react';
import { useApp } from '@/context/AppContext';
import { setChatMute } from '@/api/hi';
import { track } from '@/services/analytics';
import { refreshHi, useHiCounts } from './counts';

const kindOf = (t: string): 'city' | 'world' | 'plan' | 'dm' =>
  t === 'world' ? 'world' : t.startsWith('event:') ? 'plan' : t.startsWith('dm:') ? 'dm' : 'city';

/**
 * Mute one chat (the city, World, a plan, a private chat): it never lights the Hi icon and sends no
 * push. target: 'city_<n>' | 'world' | 'event:<channelId>' | 'dm:<conversationId>'; null while unknown.
 */
export function useChatMute(target: string | null): { muted: boolean; toggle: () => void } {
  const { account, identity } = useApp();
  const counts = useHiCounts();
  const [local, setLocal] = useState<{ target: string; muted: boolean } | null>(null);
  const muted = local && local.target === target ? local.muted : !!target && (counts.muted ?? []).includes(target);
  const toggle = () => {
    if (!target) return;
    const next = !muted;
    setLocal({ target, muted: next });
    track('chat_muted', { kind: kindOf(target), muted: next });
    setChatMute(target, next, account ? null : identity?.guestId)
      .then(() => refreshHi())
      .catch(() => setLocal({ target, muted: !next }));
  };
  return { muted, toggle };
}
