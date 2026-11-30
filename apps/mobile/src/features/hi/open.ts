import type { useRouter } from 'expo-router';

type Router = ReturnType<typeof useRouter>;

/**
 * Where the header Hi button goes. Phase 1 (2026-11-30): members → their conversations, guests →
 * the city chat (they can talk there). Phase 2 replaces both with the Hi screen.
 */
export function openHi(router: Router, member: boolean): void {
  router.push((member ? '/messages' : '/(tabs)/chat') as never);
}
