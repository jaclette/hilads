// Reading /api/geo's answer: no imports beyond types, so node --test can load it (geoParse.test.mjs).
import type { City } from '@/types';

export type IpDetectFailure = 'timeout' | 'offline' | 'error';

export interface IpDetectResult {
  city: City | null;
  /** How the city was found: within 50 km ('city_matched') or the nearest one in the visitor's country. */
  match?: 'city_matched' | 'country_matched';
  /** Present only when city is null, for the first_launch_ip_detection_failed reason. */
  failure?: IpDetectFailure;
}

/**
 * The answer of /api/geo → a city, or null for "unknown". Since the web geolocation fix the edge
 * also answers 'country_matched' (the nearest Hilads city in the visitor's country, never a
 * default city); the app used to treat that as unknown and show the picker.
 */
export function parseGeo(json: any): IpDetectResult {
  const state = json?.state;
  if ((state === 'city_matched' || state === 'country_matched') && json.channelId) {
    const name: string = json.city ?? '';
    return {
      match: state,
      city: {
        channelId: String(json.channelId),
        name,
        country: json.country ?? '',
        timezone: json.timezone ?? 'UTC',
        slug: name.toLowerCase().replace(/\s+/g, '-'),
      },
    };
  }
  // Valid response, but no confident match → unknown (not a failure).
  return { city: null };
}
