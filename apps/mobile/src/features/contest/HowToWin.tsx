import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { contestDate, fallbackOf, type ContestSeason } from './contest';

/**
 * "How to win" (2026-12-07, the owner's three steps, the same as /join): 1. Play every day (the points). 2. Qualify for the final
 * week: post N photos before its start (only when the season has a final-week photo requirement). 3. Finish first: the trip,
 * with what it includes (the season's prize subtitle, never more). Then two boxes of the same size: the players' goal with what
 * the winner gets below it, and, while it's still possible, "Join by {{date}} to be able to win." Every number, date and prize
 * comes from the season (GET /contest).
 */
export function HowToWin({ season: s, goal = null, reached = false }: { season: ContestSeason; condition?: string | null; goal?: number | null; reached?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const min = s.finalWeekMinPhotos ?? 0;
  const d = (x: string) => contestDate(x, i18n.language);
  const p = s.points;
  const dest = s.tab?.destination?.trim() || '';
  let summary = (s.prize?.subtitle ?? '').trim();
  if (summary && !/[.!?。！？]$/.test(summary)) summary += '.';
  const steps = [
    { icon: 'camera-outline' as const, title: t('trip.how.playTitle'),
      text: t('trip.how.playText', { play: p?.play ?? 10, top1: p?.podium?.[0] ?? 30, top2: p?.podium?.[1] ?? 20, top3: p?.podium?.[2] ?? 10 }), win: false },
    min > 0 ? { icon: 'images-outline' as const, title: t('trip.how.qualifyTitle'),
      text: t('trip.how.qualifyText', { photos: t('trip.how.photos', { count: min }), date: d(s.finalWeekStart) }).replace(/\.\.$/, '.'), win: false } : null,
    { icon: 'trophy-outline' as const, title: t('trip.how.winTitle'),
      text: dest ? (summary ? t('trip.how.winText', { destination: dest, summary }) : t('trip.how.winTextShort', { destination: dest })) : '', win: true },
  ].filter((x): x is NonNullable<typeof x> => x !== null);
  const fallback = fallbackOf(s);
  const unlock = goal === null ? null : reached ? t('trip.unlock.reached')
    : fallback ? t('trip.how.unlockBox', { goal, prize: fallback }) : t('trip.how.unlockBoxShort', { goal });
  const today = s.today ?? null;
  const joinBy = min > 0 && s.lastJoinDate && (!today || today <= s.lastJoinDate) && s.phase !== 'final' ? t('contest.joinBy', { date: d(s.lastJoinDate) }) : null;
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
            {!!st.text && <Text style={styles.text}>{st.text}</Text>}
          </View>
        </View>
      ))}
      {!!unlock && (
        <View style={styles.joinBy}>
          <Ionicons name={reached ? 'lock-open-outline' : 'lock-closed-outline'} size={IconSize.sm} color={colors.primaryOnTint} />
          <Text style={styles.joinByText}>{unlock}</Text>
        </View>
      )}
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
  wrap:       { gap: Space.sm },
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
  text:       { ...Type.body, color: c.muted },
  joinBy:     { flexDirection: 'row', alignItems: 'flex-start', gap: Space.xs, backgroundColor: c.primaryTint, borderRadius: 12, padding: Space.sm },
  joinByText: { ...Type.label, color: c.primaryOnTint, flex: 1 },
});
