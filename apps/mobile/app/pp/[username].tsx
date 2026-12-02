import { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { canAccessProfile } from '@/lib/profileAccess';
import { track } from '@/services/analytics';
import { api } from '@/api/client';

// A shared passport link (2026-12-03, the passport share card): hilads.live/pp/{username} and hilads://pp/{username}
// → the player's profile for a member; someone new (a guest) gets the sign-up gate, their "Start your passport".
// A passport that isn't public (hidden, deleted, unknown) → Today.
export default function PassportLink() {
  const { username, utm_source: utm } = useLocalSearchParams<{ username: string; utm_source?: string }>();
  const router = useRouter();
  const { account } = useApp();
  const { colors } = useTheme();
  useEffect(() => {
    track('link_opened', { content_type: 'passport', content_id: username, utm_source: utm ?? null });
    api.get<{ user: { id: string } }>(`/passport/${encodeURIComponent(String(username))}`)
      .then(d => router.replace((canAccessProfile(account) ? `/user/${d.user.id}` : '/auth-gate') as never))
      .catch(() => router.replace('/daily/today?source=link' as never));
  }, [username]); // eslint-disable-line react-hooks/exhaustive-deps
  return <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}><ActivityIndicator color={colors.primary} /></View>;
}
