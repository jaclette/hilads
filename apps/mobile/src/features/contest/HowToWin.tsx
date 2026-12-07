import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { contestDate, type ContestSeason } from './contest';

/** The day before a challenge date (the last day photos count before the final week). */
function dayBefore(date: string): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() - 1);
  return d.toISOString().slice(0, 10);
}

/**
 * "How to win" (2026-12-07, the owner's wording): 1. Play the daily photo challenge. 2. Post {{photos}} photos to play the
 * final week. 3. Finish first in the final week. 4. The trip unlocks at {{goal}} players. Then, while it's still possible,
 * "Join by {{date}} to be able to win." Steps 2 and 4 only when the season has them (Admin). Every number and date comes from
 * the season (GET /contest).
 */
export function HowToWin({ season: s, goal = null }: { season: ContestSeason; condition?: string | null; goal?: number | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const r = s.rules;
  const min = s.finalWeekMinPhotos ?? 0;
  const d = (x: string) => contestDate(x, i18n.language);
  const steps = [
    { icon: 'camera-outline' as const, title: t('contest.step1Title', { play: (s.points ?? { play: 10 }).play, top1: s.points?.podium?.[0] ?? 30, top2: s.points?.podium?.[1] ?? 20, top3: s.points?.podium?.[2] ?? 10 }), text: t('trip.rules.how1'), win: false },
    min > 0 ? { icon: 'images-outline' as const, title: t('contest.step2Title', { count: min }), text: t('trip.rules.how2', { date: d(dayBefore(s.finalWeekStart)) }), win: false } : null,
    { icon: 'trophy-outline' as const, title: t('contest.step3Title'), text: t('trip.rules.how3', { count: r.headstartTopN }), win: true },
    goal !== null ? { icon: 'lock-open-outline' as const, title: t('contest.step4Title', { count: goal }), text: t('trip.rules.how4'), win: false } : null,
  ].filter((x): x is NonNullable<typeof x> => x !== null);
  const today = s.today ?? null;
  const joinBy = s.lastJoinDate && (!today || today <= s.lastJoinDate) && s.phase !== 'final' ? t('contest.joinBy', { date: d(s.lastJoinDate) }) : null;
  return (
    <View style={styles.wrap}>
      {steps.map((st, i) => (
        <View key={i} style={styles.step} accessible accessibilityLabel={`${i + 1}. ${st.title}. ${st.text}`}>
          <View style={styles.rail}>
            <View style={[styles.num, st.win && styles.numWin]}><Text style={[styles.numText, st.win && styles.numTextWin]}>{i + 1}</Text></View>
            {i < steps.length - 1 && <View style={styles.line} />}
          </View>
          <View style={styles.body}>
            <View style={styles.head}>
              <Ionicons name={st.icon} size={IconSize.sm} color={colors.primaryText} />
              <Text style={styles.title}>{st.title}</Text>
            </View>
            <Text style={styles.text}>{st.text}</Text>
          </View>
        </View>
      ))}
      {!!joinBy && (
        <View style={styles.joinBy}>
          <Ionicons name="calendar-outline" size={IconSize.sm} color={colors.primaryOnTint} />
          <Text style={styles.joinByText}>{joinBy}</Text>
        </View>
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:       { gap: 0 },
  step:       { flexDirection: 'row', gap: Space.sm },
  rail:       { alignItems: 'center', width: 32 },
  num:        { width: 30, height: 30, borderRadius: 15, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  numWin:     { backgroundColor: c.medalGold },
  numText:    { ...Type.label, fontWeight: '900', color: c.primaryOnTint },
  numTextWin: { color: c.onMedal },
  line:       { flex: 1, width: 2, backgroundColor: c.line, marginVertical: 2, minHeight: 12 },
  body:       { flex: 1, paddingBottom: Space.md, gap: 2 },
  head:       { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 30 },
  title:      { ...Type.label, fontWeight: '800', color: c.text, flexShrink: 1 },
  text:       { ...Type.body, color: c.text },
  joinBy:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs, backgroundColor: c.primaryTint, borderRadius: 12, padding: Space.sm },
  joinByText: { ...Type.label, color: c.primaryOnTint, flex: 1 },
});
