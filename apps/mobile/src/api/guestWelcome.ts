import { api } from './client';

/** GET /guest-welcome (2026-12-24): the returning guest's full screen. */
export interface GuestWelcomeData {
  enabled: boolean;
  /** Five faces of players who posted today (a profile photo, one per country first). */
  faces: { photoUrl: string | null; country: string | null; locale: string }[];
  /** The countries that posted today. */
  countries: number;
  /** Before the start: saidIn ("N people already said I'm in"), count null. From the start: count = the unlock counter. */
  trip: { count: number | null; saidIn?: number | null; goal: number | null; phase: string; started: boolean; reached: boolean; startDate: string } | null;
}

export type GuestWelcomeKind = 'shown' | 'tapped' | 'closed' | 'stopped' | 'created';

export function fetchGuestWelcome(): Promise<GuestWelcomeData> {
  return api.get<GuestWelcomeData>('/guest-welcome');
}

/** For Admin › Dashboard; never throws. */
export function postGuestWelcomeEvent(kind: GuestWelcomeKind, props: { launch?: number; guessed?: boolean } = {}): void {
  api.post('/guest-welcome/event', { kind, ...props }).catch(() => {});
}
