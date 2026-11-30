import { Redirect, useLocalSearchParams } from 'expo-router';

/**
 * Members moved into Hi › People (2026-11-30). This address stays for older links: it opens Hi on
 * People, in the same scope.
 */
export default function MembersRedirect() {
  const { scope, filterCity } = useLocalSearchParams<{ scope?: string; filterCity?: string }>();
  return <Redirect href={{ pathname: '/chats', params: { view: 'people', scope: scope === 'world' ? 'world' : 'city', ...(filterCity ? { filterCity } : {}) } } as never} />;
}
