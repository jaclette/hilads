import { useEffect, useState } from 'react';
import { ActivityIndicator, ScrollView, Text, TouchableOpacity, View, StyleSheet, useWindowDimensions } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Spacing, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchMyDailyPhotos, fetchUserDaily } from '@/api/daily';
import { Photo, PhotoTime, ScreenHeader } from '@/ui';
import { themeName } from '@/features/daily/themes';
import { shortCityName } from '@/i18n/cityName';
import { themeColor } from '@/ui/joy';
import { StampArt } from '@/features/passport/StampArt';
import { STAMP_LEVELS, type DailyLocalPassProgress, type DailyProof, type DailyThemeKey } from '@/types';

const COLUMNS = 3;
const GAP = 4;

/**
 * One stamp, opened (2026-12-03, a full screen, not a modal): the big stamp at its level, "12 times in Saigon",
 * "First stamped Oct 27", "Level 3 of 5", the bar to the next level, the five-step ladder, then my photos for that
 * theme in that city (a tap opens one). Read only.
 */
export default function PassportStampScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('me');
  const router = useRouter();
  const { width } = useWindowDimensions();
  const { account } = useApp();
  const { city: cityParam, theme: themeParam } = useLocalSearchParams<{ city: string; theme: string }>();
  const theme = String(themeParam ?? '') as DailyThemeKey;
  const [page, setPage] = useState<DailyLocalPassProgress | null | undefined>(undefined);
  const [photos, setPhotos] = useState<DailyProof[]>([]);

  useEffect(() => {
    if (!account) { router.replace('/auth-gate' as never); return; }
    fetchUserDaily(account.id).then(s => setPage(s.localPassProgress?.find(p => String(p.city.id) === String(cityParam)) ?? null)).catch(() => setPage(null));
    fetchMyDailyPhotos().then(all => setPhotos(all.filter(p => String(p.city?.id ?? '') === String(cityParam) && p.context?.theme?.key === theme))).catch(() => {});
  }, [account, cityParam, theme, router]);

  const city = page?.city?.name ? shortCityName(page.city.name) : '';
  const name = themeName(theme, { city });
  const lv = page?.levels?.stamps[theme] ?? null;
  const first = page?.stamps?.[theme]?.date ?? null;
  const tc = themeColor(theme);
  const ink = mode === 'dark' ? tc.textDark : tc.textLight;
  const size = (width - Spacing.md * 2 - GAP * (COLUMNS - 1)) / COLUMNS;
  const prev = lv && lv.level > 0 ? STAMP_LEVELS[lv.level - 1] : 0;
  const nextAt = lv && lv.level < 5 ? STAMP_LEVELS[lv.level] : null;
  const pct = lv && nextAt ? Math.min(1, (lv.plays - prev) / (nextAt - prev)) : 1;

  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      <ScreenHeader title={name} testID="passport-stamp-screen" />
      {page === undefined ? <View style={styles.center}><ActivityIndicator color={colors.primary} /></View> : !lv ? null : (
        <ScrollView contentContainerStyle={styles.content}>
          <View style={styles.card}>
            <View style={styles.big}><StampArt theme={theme} level={lv.level} size={112} /></View>
            <Text style={styles.title} accessibilityRole="header">{t('passport.levels.timesIn', { count: lv.plays, city })}</Text>
            {first && <Text style={styles.muted}>{t('passport.levels.firstStamped', { date: new Date(`${first}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', timeZone: 'UTC' }) })}</Text>}
            <View style={[styles.levelChip, { backgroundColor: tc.fill }]}><Text style={[styles.levelText, { color: tc.onFill }]}>{t('passport.levels.level', { level: lv.level })}</Text></View>
            <View style={styles.progress}>
              <View style={styles.bar}><View style={[styles.barFill, { width: `${Math.round(pct * 100)}%`, backgroundColor: ink }]} /></View>
              <Text style={styles.muted}>{nextAt ? `${t('passport.levels.toNext', { count: lv.toNext, level: lv.level + 1 })} · ${lv.plays} / ${nextAt}` : t('passport.levels.topLevel')}</Text>
            </View>
            {/* The five-step ladder: each level's stamp and the plays it takes. */}
            <View style={styles.ladder}>
              {STAMP_LEVELS.map((need, i) => (
                <View key={need} style={[styles.step, i + 1 > lv.level && styles.todo]}>
                  <StampArt theme={theme} level={i + 1} size={40} />
                  <Text style={styles.stepN} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} maxFontSizeMultiplier={1.3}>{t('passport.levels.times', { count: need })}</Text>
                </View>
              ))}
            </View>
          </View>
          {photos.length > 0 && (
            <>
              <Text style={styles.section} accessibilityRole="header">{t('passport.levels.yourPhotos', { theme: name })}</Text>
              <View style={styles.grid}>
                {photos.map(p => (
                  <TouchableOpacity key={p.id} onPress={() => router.push(`/daily/${p.date}?proof=${p.id}` as never)} accessibilityRole="button"
                                    accessibilityLabel={[p.date, p.caption].filter(Boolean).join(', ')}>
                    <Photo thumb={p.thumbUrl} full={p.photoUrl} hash={p.thumbHash} style={[styles.photo, { width: size, height: size }]} contentFit="cover" />
                    <PhotoTime time={p.localTime} small />
                  </TouchableOpacity>
                ))}
              </View>
            </>
          )}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container: { flex: 1, backgroundColor: c.bg },
  center:    { flex: 1, alignItems: 'center', justifyContent: 'center' },
  content:   { padding: Spacing.md, gap: Space.md, paddingBottom: Spacing.xl },
  card:      { backgroundColor: c.bg2, borderRadius: Radius.hero, borderWidth: 1, borderColor: c.line, padding: Space.lg, alignItems: 'center', gap: Space.sm },
  big:       { paddingVertical: Space.md },
  title:     { ...Type.title, fontSize: 22, color: c.text, textAlign: 'center' },
  muted:     { ...Type.caption, fontSize: 13, color: c.muted, textAlign: 'center' },
  levelChip: { borderRadius: Radius.control, paddingHorizontal: Space.md, paddingVertical: 4 },
  levelText: { ...Type.caption, fontSize: 13, fontWeight: '800' },
  progress:  { alignSelf: 'stretch', gap: Space.xs, marginTop: Space.sm },
  bar:       { height: 8, borderRadius: 4, backgroundColor: c.bg3, overflow: 'hidden' },
  barFill:   { height: 8, borderRadius: 4 },
  ladder:    { flexDirection: 'row', justifyContent: 'space-between', alignSelf: 'stretch', marginTop: Space.md },
  step:      { flex: 1, alignItems: 'center', gap: 2 },
  todo:      { opacity: 0.4 },
  stepN:     { ...Type.caption, fontSize: 13, fontWeight: '700', color: c.text, marginTop: Space.xs, textAlign: 'center' },
  section:   { ...Type.label, fontSize: 17, color: c.text, marginTop: Space.sm },
  grid:      { flexDirection: 'row', flexWrap: 'wrap', gap: GAP },
  photo:     { borderRadius: 10, backgroundColor: c.bg3 },
});
