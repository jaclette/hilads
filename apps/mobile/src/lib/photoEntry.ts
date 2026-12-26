/**
 * Where each photo button goes (owner, 2026-12-26, "once and for all"):
 * - the player has the challenge in front of them (Today's "Snap it", the Daily challenge screen's "Play for [city]",
 *   "Snap yours" in This week and on All challenges' today card): the photo screen directly, "How it works" the first
 *   time (features/today/useHowItWorks) as before 24 December;
 * - the player has not read the challenge yet (the welcome screen after sign-up, the next-step card): the Daily
 *   challenge screen first, one tap from there to the photo screen;
 * - never the system camera on its own: every route ends on our photo screen (app/daily/proof.tsx), challenge text on it.
 * A guest goes to sign-up first, then to the photo screen.
 */
export type PhotoEntry = 'today_hero' | 'challenge_screen' | 'week_button' | 'archive_snap' | 'welcome' | 'next_step';

export const PHOTO_ENTRY: Record<PhotoEntry, 'photo' | 'challenge'> = {
  today_hero: 'photo',
  challenge_screen: 'photo',
  week_button: 'photo',
  archive_snap: 'photo',
  welcome: 'challenge',
  next_step: 'challenge',
};

export const PROOF_ROUTE = '/daily/proof';
export const AUTH_TO_PROOF = '/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof';

/** The route a photo button opens. */
export function photoRoute(entry: PhotoEntry, signedIn: boolean): string {
  if (PHOTO_ENTRY[entry] === 'challenge') return `/daily/today?source=${entry}`;
  return signedIn ? PROOF_ROUTE : AUTH_TO_PROOF;
}

/** Does the first-time "How it works" sheet come before the photo screen? (signed in, a direct entry). */
export function asksHowItWorks(entry: PhotoEntry, signedIn: boolean): boolean {
  return signedIn && PHOTO_ENTRY[entry] === 'photo';
}
