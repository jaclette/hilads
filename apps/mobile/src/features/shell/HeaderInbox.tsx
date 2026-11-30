import { View } from 'react-native';
import { useRouter } from 'expo-router';
import { Space } from '@/constants';
import { useApp } from '@/context/AppContext';
import { BellButton } from '@/features/notifications/BellButton';
import { HiButton } from '@/features/hi/HiButton';
import { openHi } from '@/features/hi/open';

/**
 * The Hi button and the bell, with their counts, for the tabs whose header isn't AppHeader
 * (Passport, Map, Trip): conversations stay one tap away from every tab. Guests get Hi too
 * (they can talk in the city and World chats); the bell is for members.
 */
export function HeaderInbox({ gap = Space.sm }: { gap?: number }) {
  const router = useRouter();
  const { account } = useApp();
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center', gap }}>
      <HiButton onPress={() => openHi(router, !!account)} />
      {account && <BellButton onPress={() => router.push('/notifications' as never)} />}
    </View>
  );
}
