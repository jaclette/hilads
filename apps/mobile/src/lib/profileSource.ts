/**
 * Where a profile was opened from (2026-12-22): sent with a friend request so Admin › Friends can say from which
 * screen people add friends. A sheet that opens a profile (the likes list) names itself with noteProfileSource just
 * before; otherwise it is the screen under the profile in the navigation stack (a tab: tab_today, tab_map…), or
 * 'link' when the profile is the first screen (a push or a link). Short lower-case keys only, as the server keeps.
 */
type NavState = { index?: number; routes?: { name: string; state?: NavState }[] } | undefined;

let noted: { source: string; at: number } | null = null;

/** A sheet or card opening a profile names itself (kept a few seconds, read once). */
export function noteProfileSource(source: string): void {
  noted = { source, at: Date.now() };
}

function clean(name: string): string {
  return name.replace(/\[[^\]]*\]/g, '').replace(/[()]/g, '').replace(/[^a-zA-Z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '').toLowerCase().slice(0, 40);
}

/** The source for the profile now on screen; call once when it opens. */
export function takeProfileSource(state: NavState): string {
  if (noted && Date.now() - noted.at < 5000) {
    const s = noted.source;
    noted = null;
    return s;
  }
  noted = null;
  const routes = state?.routes ?? [];
  const i = state?.index ?? routes.length - 1;
  const below = i > 0 ? routes[i - 1] : undefined;
  if (!below) return 'link';
  if (below.name === '(tabs)') {
    const tabs = below.state;
    const tab = tabs?.routes?.[tabs.index ?? 0]?.name;
    return tab ? `tab_${clean(tab)}` : 'tab_today';
  }
  const key = clean(below.name);
  if (key === 'user' || key.startsWith('user_')) return 'profile';
  return key || 'link';
}
