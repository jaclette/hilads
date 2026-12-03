import { useEffect, useState } from 'react';
import { ActivityIndicator, ScrollView, View, StyleSheet } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { EmptyState, Screen, ScreenHeader } from '@/ui';
import { fetchUserDaily } from '@/api/daily';
import { shortCityName } from '@/i18n/cityName';
import { CityPage } from '@/features/passport/CityPage';
import { SpecialStamps } from '@/features/passport/SpecialStamps';
import type { DailyUserStats } from '@/types';

/** A player's stamps, the full page (from the profile's stamp strip): each city page at its levels, then the special stamps. */
export default function UserStampsScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('publicProfile');
  const router = useRouter();
  const { id } = useLocalSearchParams<{ id: string }>();
  const [stats, setStats] = useState<DailyUserStats | null | undefined>(undefined);
  useEffect(() => { if (id) fetchUserDaily(id).then(setStats).catch(() => setStats(null)); }, [id]);
  const pages = [...(stats?.localPassProgress ?? [])].filter(p => p.done > 0).sort((a, b) => Number(b.earned) - Number(a.earned) || b.done - a.done);
  return (
    <Screen edges={['top']}>
      <ScreenHeader title={t('p2.stamps')} testID="user-stamps-screen" />
      {stats === undefined ? <ActivityIndicator style={styles.loading} color={colors.primary} />
        : pages.length === 0 ? <EmptyState icon="ribbon-outline" body={t('loadError')} /> : (
        <ScrollView contentContainerStyle={styles.list}>
          {pages.map(p => (
            <CityPage key={p.city.id} cityName={shortCityName(p.city.name ?? '')} country={p.city.country} themes={p.themes} stamps={p.stamps}
                      total={p.total} earned={p.earned} todayTheme={null} tomorrowTheme={null} levels={p.levels ?? null} nearHint={false}
                      onStamp={s => router.push(`/daily/${s.date}?proof=${s.proofId}` as never)} />
          ))}
          {(stats?.specialStamps?.length ?? 0) > 0 && <View><SpecialStamps stamps={stats!.specialStamps!} /></View>}
        </ScrollView>
      )}
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  loading: { marginTop: Space.xl },
  list:    { paddingHorizontal: Gutter, paddingBottom: Space.xl, gap: Space.md, backgroundColor: c.bg },
});
