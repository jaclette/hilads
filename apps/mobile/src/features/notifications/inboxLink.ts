import type { InboxItem } from '@/api/notifications';

/**
 * Where a bell row opens (2026-12-20): a grouped row shows everyone behind it, never only the last one.
 * - profile_view (one or several): Profile visitors;
 * - daily_vote with several people: the photo with "Who voted" open (one like: the photo, as before);
 * - city_join / world_arrival with several: Hi, where the newcomers row is;
 * - anything else: the server's link (photo_comment opens the comments, event_join the plan and its people,
 *   daily_friend_signed_up "Bring your crew" with the friends list).
 */
export function inboxLink(item: InboxItem): string | null {
  if (item.type === 'profile_view') return '/profile-visitors?source=notification';
  if (item.type === 'daily_vote' && item.count > 1 && item.deep_link) return `${item.deep_link}${item.deep_link.includes('?') ? '&' : '?'}voters=1`;
  if ((item.type === 'city_join' || item.type === 'world_arrival') && item.count > 1) return '/chats?view=chats';
  return item.deep_link;
}
