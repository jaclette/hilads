import { fetchChannels } from '@/api/channels';
import type { City } from '@/types';
import { deviceTimezone } from './deviceTimezone';

/**
 * A supported city on the phone's own timezone (2026-12-17, owner): the first launch's fallback when the IP lookup
 * fails or answers unknown, before the city picker. Same zone only (Asia/Jakarta → Jakarta, never a neighbour's
 * capital); among several, the busiest, as /channels ranks them. Null when none or the list can't be loaded.
 */
export async function cityForTimezone(): Promise<City | null> {
  const tz = deviceTimezone();
  if (!tz || tz === 'UTC' || tz.startsWith('Etc/')) return null;
  const list = await fetchChannels();
  return pickByTimezone(list, tz);
}

/** Pure: the first city of the list on that zone, else null. */
export function pickByTimezone(list: City[], tz: string): City | null {
  return list.find(c => c.timezone === tz) ?? null;
}
