import { useEffect, useState } from 'react';
import { View, StyleSheet } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useScope } from '@/context/ScopeContext';
import { useDailyToday } from '@/hooks/useDaily';
import { track } from '@/services/analytics';
import { Screen, ScreenHeader, Segmented } from '@/ui';
import { ArchiveCards } from '@/features/archive/ArchiveCards';
import { ArchiveMonth } from '@/features/archive/ArchiveMonth';

/**
 * All challenges (2026-12-01, was "Past challenges"): one screen, two views. Cards (default): today's challenge and
 * the past ones by week, paged as I scroll. Month: my stamps, one light request per month. The view is remembered on
 * the device. In the app's scope: World, or a live city's photos. Readable without an account (no Played states).
 * Past challenges stay closed: a card opens the comparison, read-only.
 */
type View_ = 'cards' | 'month';
const VIEW_KEY = 'hilads.allChallenges.view';

export default function DailyArchiveScreen() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const { city } = useApp();
  const { scope } = useScope();
  const want: 'world' | 'city' = scope === 'city' && city ? 'city' : 'world';
  const today = useDailyToday(city?.channelId ?? null);
  const [view, setView] = useState<View_>('cards');

  useEffect(() => {
    AsyncStorage.getItem(VIEW_KEY).then(v => { if (v === 'month' || v === 'cards') setView(v); }).catch(() => {});
  }, []);
  const choose = (v: View_) => {
    setView(v);
    AsyncStorage.setItem(VIEW_KEY, v).catch(() => {});
    track('archive_view', { view: v });
  };

  return (
    <Screen>
      <ScreenHeader title={t('today.archiveTitle')} testID="archive-screen" />
      <View style={styles.switch}>
        <Segmented options={[{ key: 'cards' as const, label: t('all.cards') }, { key: 'month' as const, label: t('all.month') }]}
                   value={view} onChange={choose} />
      </View>
      {view === 'cards'
        ? <ArchiveCards want={want} cityId={city?.channelId ?? null} today={today.data ?? null} />
        : <ArchiveMonth want={want} cityId={city?.channelId ?? null} today={today.data ?? null} />}
    </Screen>
  );
}

const makeStyles = (_c: ThemeColors) => StyleSheet.create({
  switch: { paddingHorizontal: Gutter, paddingBottom: Space.sm },
});
