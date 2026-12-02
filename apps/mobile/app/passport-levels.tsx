import { useEffect, useState } from 'react';
import { ActivityIndicator, ScrollView, Text, View, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Spacing, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchUserDaily } from '@/api/daily';
import { ScreenHeader } from '@/ui';
import { tint } from '@/ui/joy';
import { LOCAL_PASS_TIERS, type DailyLocalPassProgress } from '@/types';

/** Local Pass levels (2026-12-03): the five tiers, what each takes, mine marked ("You're here"). Status only. */
export default function PassportLevelsScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const router = useRouter();
  const { account } = useApp();
  const { city: cityParam } = useLocalSearchParams<{ city: string }>();
  const [page, setPage] = useState<DailyLocalPassProgress | null | undefined>(undefined);
  useEffect(() => {
    if (!account) { router.replace('/auth-gate' as never); return; }
    fetchUserDaily(account.id).then(s => setPage(s.localPassProgress?.find(p => String(p.city.id) === String(cityParam)) ?? null)).catch(() => setPage(null));
  }, [account, cityParam, router]);
  const tier = page?.levels?.tier ?? 0;
  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      <ScreenHeader title={t('passport.levels.passLevels')} testID="passport-levels-screen" />
      {page === undefined ? <View style={styles.center}><ActivityIndicator color={colors.primary} /></View> : (
        <ScrollView contentContainerStyle={styles.content}>
          <Text style={styles.intro}>{t('passport.levels.passLevelsIntro')}</Text>
          <View style={styles.list}>
            {LOCAL_PASS_TIERS.map((key, i) => {
              const n = i + 1;
              const mine = n === tier;
              const reached = n <= tier;
              return (
                <View key={key} style={[styles.row, i > 0 && styles.rowLine, mine && styles.rowMine]} accessible
                      accessibilityLabel={`${t(`passport.levels.tier.${key}`)}, ${n === 1 ? t('passport.levels.tierRuleFirst') : t('passport.levels.tierRule', { level: n })}${mine ? `, ${t('passport.levels.youAreHere')}` : ''}`}>
                  <View style={[styles.seal, reached && styles.sealOn]}>
                    <Ionicons name={reached ? 'ribbon' : 'ribbon-outline'} size={22} color={reached ? colors.gold : colors.mutedDim} />
                  </View>
                  <View style={styles.body}>
                    <Text style={[styles.name, !reached && styles.off]}>{t(`passport.levels.tier.${key}`)}</Text>
                    <Text style={styles.rule}>{n === 1 ? t('passport.levels.tierRuleFirst') : t('passport.levels.tierRule', { level: n })}</Text>
                  </View>
                  {mine && <View style={styles.here}><Text style={styles.hereText} maxFontSizeMultiplier={1.4}>{t('passport.levels.youAreHere')}</Text></View>}
                </View>
              );
            })}
          </View>
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container: { flex: 1, backgroundColor: c.bg },
  center:    { flex: 1, alignItems: 'center', justifyContent: 'center' },
  content:   { padding: Spacing.md, gap: Space.md, paddingBottom: Spacing.xl },
  intro:     { ...Type.body, color: c.muted },
  list:      { backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, overflow: 'hidden' },
  row:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.md, minHeight: 64 },
  rowLine:   { borderTopWidth: 1, borderTopColor: c.line },
  rowMine:   { backgroundColor: tint(c.medalGold, 0.14) },
  seal:      { width: 40, height: 40, borderRadius: 20, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
  sealOn:    { borderStyle: 'solid', borderColor: c.gold, backgroundColor: tint(c.medalGold, 0.2) },
  body:      { flex: 1, gap: 2 },
  name:      { ...Type.label, fontSize: 16, color: c.text },
  off:       { color: c.muted },
  rule:      { ...Type.caption, fontSize: 13, color: c.muted },
  here:      { borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3, backgroundColor: c.primaryTint },
  hereText:  { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.primaryOnTint },
});
