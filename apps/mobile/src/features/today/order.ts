/**
 * The order of Today's blocks (owner, 2026-12-25).
 *
 * No photo today (or not loaded yet), for every account: today's challenge and its button, with the "Today's winner
 * sets the challenge" line ('ticket'); the friends bar for a player with friends ('friends'); the day's photos
 * ("N cities played today", 'countries'); the trip card while a campaign runs ('season') and "New here? What's
 * Hilads?" ('whats'); then the rest: past days (the likes card, While you were away, results, the day's winner), the
 * next-step card, the notifications ask and a seasonal countdown.
 *
 * "While you were away" ('away', owner 2026-12-26): back at the very top, above the challenge, in one slim line; never
 * for an account that has never posted (today.tsx leaves it out), so for them nothing comes before the challenge.
 *
 * Once posted today (owner, 2026-12-26): the slim band, then the played card ('ticket': my result and my likes in one,
 * the old likes card is gone from this state) with the winner's line, the friends bar, right after it the day's photos,
 * then the trip card and the rest; an ended campaign sits below the day's photos in both states.
 * Pure (no imports), so it runs under `node --test` (order.test.ts).
 */
export type TodayBlock =
  | 'ticket' | 'friends' | 'nextStep' | 'winner' | 'likes' | 'away' | 'results'
  | 'countries' | 'season' | 'whats' | 'push' | 'teaser';

export function todayOrder(postedToday: boolean, campaignOver = false): TodayBlock[] {
  if (postedToday) {
    return campaignOver
      ? ['away', 'ticket', 'friends', 'countries', 'winner', 'results', 'nextStep', 'push', 'whats', 'teaser', 'season', 'likes']
      : ['away', 'ticket', 'friends', 'countries', 'season', 'winner', 'results', 'nextStep', 'push', 'whats', 'teaser', 'likes'];
  }
  return ['away', 'ticket', 'friends', 'countries', 'season', 'whats', 'likes', 'results', 'winner', 'nextStep', 'push', 'teaser'];
}

/**
 * A player who has never posted (owner, 2026-12-25): Today shows no next-step card (its step 1 says what the
 * challenge button right above says) and no "Add a friend to start a streak" (from the first photo on). The Passport's
 * list stays complete. `firstPhotoDone` null = not known yet: treated as never posted, so nothing flashes in.
 */
export function neverPosted(signedIn: boolean, postedToday: boolean, firstPhotoDone: boolean | null): boolean {
  return signedIn && !postedToday && firstPhotoDone !== true;
}

/**
 * The challenge cover's height (2026-12-26): 4:5 of its width, or less when "While you were away" sits above it and the
 * room left on screen is smaller, so its button stays visible without scrolling on a small phone. `room`: the
 * scroll's height minus the band and the gaps (null: no band, or not measured yet). Never below HERO_MIN.
 */
export const HERO_MIN = 320;
export function heroHeight(width: number, room: number | null): number {
  const full = width * 5 / 4;
  if (room === null) return full;
  return Math.max(HERO_MIN, Math.min(full, Math.floor(room)));
}
