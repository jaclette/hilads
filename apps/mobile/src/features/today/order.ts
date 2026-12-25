/**
 * The order of Today's top blocks (owner, 2026-12-25). No photo today (or not loaded yet), for every account:
 * today's challenge and its button first, then the reasons to post today (the friends bar or suggestions, with the
 * streaks banner), then everything about past days (the likes card, While you were away, results, the day's winner),
 * then the next-step card.
 * Once posted today: the cards lead (the likes card first) and the challenge, now my photo, follows.
 * Pure (no imports), so it runs under `node --test` (order.test.ts).
 */
export type TodayBlock = 'ticket' | 'friends' | 'nextStep' | 'winner' | 'likes' | 'away' | 'results';

export function todayOrder(postedToday: boolean): TodayBlock[] {
  return postedToday
    ? ['likes', 'nextStep', 'friends', 'winner', 'away', 'results', 'ticket']
    : ['ticket', 'friends', 'likes', 'away', 'results', 'winner', 'nextStep'];
}
