/**
 * Hi chat unread, in the app (owner, 2026-12-25). Pure (no imports), so it runs under `node --test` (unread.test.ts).
 */
type Row = { id?: string; threadOf?: string | null; worldThread?: string | null; writtenIn?: string | null };

/**
 * Where the "new messages" marker goes in the chat's newest-first list: right below (older side of) the first unread
 * message as drawn. A reply under a shared answer is drawn inside its answer, so the marker goes with the answer.
 * -1 when the message isn't loaded.
 */
export function markerIndex(sorted: Row[], firstUnreadId: string | null | undefined): number {
  if (!firstUnreadId) return -1;
  const m = sorted.find(x => x.id === firstUnreadId);
  if (!m) return -1;
  const drawn = m.threadOf && sorted.some(x => x.id === m.threadOf) ? m.threadOf : firstUnreadId;
  return sorted.findIndex(x => x.id === drawn) + 1;
}

/** The message the chat scrolls to when it opens on its first unread one (the answer holding a new reply). */
export function scrollTarget(sorted: Row[], firstUnreadId: string | null | undefined): string | null {
  const at = markerIndex(sorted, firstUnreadId);
  return at > 0 ? (sorted[at - 1].id ?? null) : null;
}

/**
 * A live message for the tab I'm not on: which tab's badge it lights, or null. A shared answer or reply is broadcast
 * to both rooms; it counts once, on the tab where it was written (no writtenIn from an older server: its own room).
 */
export function liveBadgeTab(room: 'world' | 'city', m: Row): 'world' | 'city' | null {
  if (!m.worldThread) return room;
  const written = m.writtenIn === 'world' ? 'world' : m.writtenIn === 'city' ? 'city' : null;
  if (written === null) return room;
  return written === room ? room : null;
}
