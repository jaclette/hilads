import { Redirect } from 'expo-router';

/**
 * The Messages list moved into Hi › Chats (2026-11-30): private chats, plans, the city and World
 * chats in one place. This address stays for older links and pushes.
 */
export default function MessagesRedirect() {
  return <Redirect href={{ pathname: '/chats', params: { view: 'chats' } } as never} />;
}
