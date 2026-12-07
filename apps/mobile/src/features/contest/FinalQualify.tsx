import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { contestDate, contestGoal, type ContestMeJoined, type ContestOverview } from './contest';

/**
 * The final week's photos (2026-12-07): a player needs final_week_min_photos approved photos before the final week to
 * play it and win, one photo a day at most. One card, from the server's me.final:
 * - open: "Post 10 photos to play the final week" · "7 photos to go, 9 days left" + the bar;
 * - tight (photos to go = days left): the same, with "No day to miss";
 * - impossible: they can't make it anymore, their photos still count toward the players' goal;
 * - ok: "You're in the final week ✓";
 * - out (the final week started without them): they can't win this season.
 * Nothing without a requirement (state none), for players not in the race, or after the end.
 */
export function FinalQualify({ data }: { data: ContestOverview }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const s = data.season;
  const me = data.me?.joined === true ? (data.me as ContestMeJoined) : null;
  const f = me && !me.disqualified && !me.excluded ? me.final : undefined;
  if (!s || !f || f.state === 'none' || s.phase !== 'season' && s.phase !== 'final' && s.phase !== 'upcoming') return null;
  const goal = contestGoal(data.counter);

  if (f.state === 'ok') {
    return (
      <View style={[styles.card, styles.ok]} accessible accessibilityLabel={`${t('trip.qualify.ok')}. ${t('trip.qualify.okText', { date: contestDate(s.finalWeekStart, i18n.language) }).replace(/\.\.$/, '.')}`} testID="trip-qualify">
        <View style={[styles.icon, { backgroundColor: colors.bg3 }]}><Ionicons name="checkmark" size={20} color={colors.green} /></View>
        <View style={styles.body}>
          <Text style={styles.title}>{t('trip.qualify.ok')}</Text>
          {s.phase !== 'final' && <Text style={styles.muted}>{t('trip.qualify.okText', { date: contestDate(s.finalWeekStart, i18n.language) }).replace(/\.\.$/, '.')}</Text>}
        </View>
      </View>
    );
  }

  if (f.state === 'out' || f.state === 'impossible') {
    const text = f.state === 'out' ? t('trip.qualify.out', { photos: f.min })
      : goal !== null ? t('trip.qualify.impossible', { photos: f.min, goal }) : t('trip.qualify.impossibleNoGoal', { photos: f.min });
    return (
      <View style={styles.card} accessible accessibilityLabel={`${t('trip.qualify.title')}. ${text}`} testID="trip-qualify">
        <View style={styles.icon}><Ionicons name="information" size={20} color={colors.muted} /></View>
        <View style={styles.body}>
          <Text style={styles.kicker}>{t('trip.qualify.title')}</Text>
          <Text style={styles.text}>{text}</Text>
        </View>
      </View>
    );
  }

  // open / tight
  const tight = f.state === 'tight';
  const line = `${t('trip.qualify.toGo', { count: f.toGo })}, ${t('trip.qualify.daysLeft', { count: f.daysLeft })}`;
  const pct = Math.min(1, f.photos / Math.max(1, f.min));
  return (
    <View style={[styles.card, tight && styles.tight]} accessible
          accessibilityLabel={`${t('trip.qualify.rule', { photos: f.min })} ${t('trip.qualify.progress', { n: f.photos, photos: f.min })}. ${line}.${tight ? ` ${t('trip.qualify.tight')}` : ''}`}
          testID="trip-qualify">
      <View style={[styles.icon, tight && { backgroundColor: colors.goldTint }]}>
        <Ionicons name={tight ? 'alert' : 'camera-outline'} size={20} color={tight ? colors.warning : colors.primaryText} />
      </View>
      <View style={styles.body}>
        <Text style={styles.title}>{t('trip.qualify.rule', { photos: f.min })}</Text>
        <View style={styles.barRow}>
          <View style={styles.bar}><View style={[styles.barFill, tight && { backgroundColor: colors.warning }, { width: `${pct * 100}%` }]} /></View>
          <Text style={styles.count}>{f.photos} / {f.min}</Text>
        </View>
        <Text style={[styles.text, { fontWeight: '700' }]}>{line}</Text>
        {tight && <Text style={[styles.text, { color: colors.warning }]}>{t('trip.qualify.tight')}</Text>}
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:    { flexDirection: 'row', gap: Space.sm, padding: Space.md, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  ok:      { borderColor: c.green },
  tight:   { borderColor: c.warning },
  icon:    { width: 36, height: 36, borderRadius: 18, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  body:    { flex: 1, gap: Space.xs },
  kicker:  { ...Type.caption, fontWeight: '800', color: c.muted },
  title:   { ...Type.label, fontWeight: '800', color: c.text },
  text:    { ...Type.body, color: c.text },
  muted:   { ...Type.caption, color: c.muted },
  barRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  bar:     { flex: 1, height: 10, borderRadius: 5, backgroundColor: c.primaryTint, overflow: 'hidden' },
  barFill: { height: 10, borderRadius: 5, backgroundColor: c.cta },
  count:   { ...Type.caption, fontWeight: '800', color: c.text, fontVariant: ['tabular-nums'] },
});
