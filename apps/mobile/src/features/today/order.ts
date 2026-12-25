/**
 * The order of Today's blocks (owner, 2026-12-25).
 *
 * No photo today (or not loaded yet), for every account: today's challenge and its button, with the "Today's winner
 * sets the challenge" line ('ticket'); the friends bar for a player with friends ('friends'); the day's photos
 * ("N cities played today", 'countries'); the trip card while a campaign runs ('season') and "New here? What's
 * Hilads?" ('whats'); then the rest: past days (the likes card, While you were away, results, the day's winner), the
 * next-step card, the notifications ask and a seasonal countdown.
 *
 * Once posted today (unchanged): the cards lead (the likes card first), the challenge (now my photo) follows, then the
 * notifications ask, What's Hilads, the running campaign, the seasonal countdown and the day's photos; an ended
 * campaign sits below the day's photos in both states.
 * Pure (no imports), so it runs under `node --test` (order.test.ts).
 */
export type TodayBlock =
  | 'ticket' | 'friends' | 'nextStep' | 'winner' | 'likes' | 'away' | 'results'
  | 'countries' | 'season' | 'whats' | 'push' | 'teaser';

export function todayOrder(postedToday: boolean, campaignOver = false): TodayBlock[] {
  if (postedToday) {
    return campaignOver
      ? ['likes', 'nextStep', 'friends', 'winner', 'away', 'results', 'ticket', 'push', 'whats', 'teaser', 'countries', 'season']
      : ['likes', 'nextStep', 'friends', 'winner', 'away', 'results', 'ticket', 'push', 'whats', 'season', 'teaser', 'countries'];
  }
  return ['ticket', 'friends', 'countries', 'season', 'whats', 'likes', 'away', 'results', 'winner', 'nextStep', 'push', 'teaser'];
}

/**
 * A player who has never posted (owner, 2026-12-25): Today shows no next-step card (its step 1 says what the
 * challenge button right above says) and no "Add a friend to start a streak" (from the first photo on). The Passport's
 * list stays complete. `firstPhotoDone` null = not known yet: treated as never posted, so nothing flashes in.
 */
export function neverPosted(signedIn: boolean, postedToday: boolean, firstPhotoDone: boolean | null): boolean {
  return signedIn && !postedToday && firstPhotoDone !== true;
}
