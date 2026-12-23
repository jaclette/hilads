import FriendsScreen from './friends';

/**
 * Friend requests (pushes and old links open /friend-requests): since 2026-12-23 the Friends screen on its Requests
 * tab (Requests and Sent live there, next to Friends).
 */
export default function FriendRequestsScreen() {
  return <FriendsScreen initialTab="requests" />;
}
