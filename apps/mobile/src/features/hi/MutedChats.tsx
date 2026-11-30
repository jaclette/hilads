import { useEffect, useState } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, CityFlag } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { api } from '@/api/client';
import { setChatMute } from '@/api/hi';
import { refreshHi } from './counts';

type Mute = { target: string; kind: 'city' | 'world' | 'plan' | 'dm'; name: string | null; country?: string | null };

/** Notification settings: the chats I muted (city, World, plans, private chats), each with Unmute. */
export function MutedChats() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const { account, identity } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const [mutes, setMutes] = useState<Mute[] | null>(null);
  useEffect(() => {
    api.get<{ mutes: Mute[] }>(`/hi/mutes${guestId ? `?guestId=${encodeURIComponent(guestId)}` : ''}`).then(r => setMutes(r.mutes)).catch(() => setMutes([]));
  }, [guestId]);
  const unmute = (m: Mute) => {
    setMutes(list => list?.filter(x => x.target !== m.target) ?? list);
    setChatMute(m.target, false, guestId).then(() => refreshHi()).catch(() => setMutes(list => (list ? [...list, m] : [m])));
  };
  const name = (m: Mute) => (m.kind === 'world' ? t('scope.world') : m.kind === 'city' ? shortCityName(m.name ?? '') : m.name ?? '');

  return (
    <View style={styles.card} testID="prefs-muted">
      <Text style={styles.title}>{t('hiHub.mutedChats')}</Text>
      <Text style={styles.sub}>{t('hiHub.mutedChatsSub')}</Text>
      {mutes?.length === 0 && <Text style={styles.sub}>{t('hiHub.noMutedChats')}</Text>}
      {mutes?.map(m => (
        <View key={m.target} style={styles.row}>
          {m.kind === 'city' ? <CityFlag country={m.country ?? null} size={16} />
            : <Ionicons name={m.kind === 'world' ? 'globe-outline' : m.kind === 'plan' ? 'calendar-outline' : 'person-outline'} size={IconSize.sm} color={colors.text} />}
          <Text style={styles.name} numberOfLines={1}>{name(m)}</Text>
          <Button size="sm" variant="secondary" label={t('hiHub.unmuteShort')} onPress={() => unmute(m)} />
        </View>
      ))}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:  { backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1.5, borderColor: c.line, padding: 14, gap: Space.xs },
  title: { ...Type.label, fontSize: 16, color: c.text },
  sub:   { ...Type.caption, color: c.muted },
  row:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48 },
  name:  { ...Type.body, color: c.text, flex: 1 },
});
