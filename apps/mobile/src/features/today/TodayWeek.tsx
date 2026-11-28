import { useEffect, useRef, useState, type ComponentProps, type ReactNode } from 'react';
import { Animated, Pressable, Text, TouchableOpacity, View, StyleSheet } from 'react-native';
import * as Haptics from 'expo-haptics';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { track } from '@/services/analytics';
import { useDailyCalendar } from '@/hooks/useDaily';
import { addDays, ymd, themeName } from '@/features/daily/themes';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { isEventDay, useSeasonal } from '@/features/event/seasonal';
import { PumpkinIcon, SeasonalDayIcon } from '@/features/event/SeasonalArt';
import { Confetti, themeColor, tint } from '@/ui/joy';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import type { DailyCalendar, DailyToday } from '@/types';
import { RowGroup } from '@/ui';
import { useScoringPoints } from '@/features/scoring/points';

type Day = DailyCalendar['days'][number];
type State = 'done' | 'pending' | 'missed' | 'today' | 'tomorrow' | 'later' | 'none';

/** The streak last shown on Today (this run of the app): a higher one bumps the flame. */
let shownStreak: number | null = null;

/**
 * "Your week" (SPEC 9.3, V3 polish 3.1), one card: the streak (it bumps, with
 * a small burst, when it grows after a photo) and tomorrow's theme in its own
 * color, then Monday to Sunday with each day's status: done, missed (an empty slot), today,
 * tomorrow, each in its theme's color (DESIGN.md: a done day is filled with it,
 * today ringed with it); "Play today to keep your streak" when a streak of 2+
 * waits for today's photo. A past day opens its sheet; the streak opens the
 * calendar. Guests see the week's themes without statuses. A live city's local
 * still finds tomorrow's Local Twist at the bottom.
 */
export function TodayWeek({ today }: { today: DailyToday | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { account } = useApp();
  const router = useRouter();
  const now = ymd(new Date());
  const cal = useDailyCalendar(addDays(now, -8), addDays(now, 8));
  const [peek, setPeek] = useState(false);
  const reduced = useReducedMotion();
  const bump = useRef(new Animated.Value(1)).current;
  const [burst, setBurst] = useState(false);
  // A seasonal event (teaser, live, recap): its days show its icon (Halloween: a pumpkin).
  const seasonal = useSeasonal();
  const points = useScoringPoints();
  const dayIcon = (date: string, size: number, color: string, fallback: ReactNode) =>
    (isEventDay(seasonal, date) ? <SeasonalDayIcon themeKey={seasonal!.key} size={size} color={color} /> : fallback);
  const current = cal.data?.today ?? today?.challenge?.date ?? null;
  const streakNow = today?.streak ?? cal.data?.streak?.current ?? null;
  // The streak grew since Today last showed it (a photo just went in): bump the flame and the number.
  useEffect(() => {
    if (streakNow === null) return;
    const grew = shownStreak !== null && streakNow > shownStreak;
    shownStreak = streakNow;
    if (!grew) return;
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    if (reduced) return;
    bump.setValue(1);
    Animated.sequence([
      Animated.timing(bump, { toValue: 1.35, duration: 160, useNativeDriver: true }),
      Animated.spring(bump, { toValue: 1, friction: 3, useNativeDriver: true }),
    ]).start();
    setBurst(true);
    const id = setTimeout(() => setBurst(false), 1600);
    return () => clearTimeout(id);
  }, [streakNow]); // eslint-disable-line react-hooks/exhaustive-deps
  if (!current) return null;

  const dow = (new Date(`${current}T12:00:00Z`).getUTCDay() + 6) % 7;   // Monday = 0
  const monday = addDays(current, -dow);
  const byDate = new Map((cal.data?.days ?? []).map(d => [d.date, d]));
  const week = Array.from({ length: 7 }, (_, i) => addDays(monday, i));
  const streak = streakNow;
  // Today not played yet and a streak worth keeping: say so under the week.
  const atRisk = !!account && !today?.myProof && !!today?.challenge?.isActive && (streak ?? 0) >= 2;
  // Scoring v2: Sunday, today not played yet and every other day of the week played (6 / 7):
  // "Play today to complete your Perfect week 🔥 +30".
  const perfectWeekNudge = !!account && !!points.v2 && dow === 6 && !today?.myProof && !!today?.challenge?.isActive
    && week.slice(0, 6).every(date => { const d = byDate.get(date); return !d?.published || d.myStatus === 'approved'; })
    && week.slice(0, 6).some(date => byDate.get(date)?.myStatus === 'approved');
  const tomorrowColor = themeColor(today?.tomorrow?.special ? 'special' : (today?.tomorrow?.theme?.key ?? byDate.get(addDays(current, 1))?.theme?.key));
  const tomorrowTheme = today?.tomorrow?.theme ?? byDate.get(addDays(current, 1))?.theme ?? null;
  const tomorrowSpecial = today?.tomorrow?.special ?? byDate.get(addDays(current, 1))?.special ?? null;

  const stateOf = (date: string, d: Day | undefined): State => {
    if (date === current) return 'today';
    if (date === addDays(current, 1)) return 'tomorrow';
    if (date > current) return 'later';
    if (!account) return 'none';   // statuses only signed in; the themes show for everyone
    if (d?.myStatus === 'approved') return 'done';
    if (d?.myStatus === 'pending') return 'pending';
    return d?.published && cal.data?.streak ? 'missed' : 'none';
  };

  // A past day opens its sheet (read-only once closed); tomorrow only shows its theme.
  const open = (date: string, state: State) => {
    if (state === 'tomorrow') { setPeek(p => !p); return; }
    if (state === 'later' || (date < current && !byDate.get(date)?.published)) return;
    track('daily_week_strip_used', { action: 'day', date, status: state });
    router.push((state === 'today' ? '/daily/today?source=week' : `/daily/${date}`) as never);
  };

  return (
    <View style={styles.wrap} testID="today-week">
      <Confetti run={burst} count={18} />
      <View style={styles.head}>
        <TouchableOpacity style={styles.streak} onPress={() => router.push('/daily/calendar' as never)} accessibilityRole="button" hitSlop={6}>
          <Animated.View style={[styles.streakInner, { transform: [{ scale: bump }] }]}>
            {/* The event's day (Halloween): the flame is a jack-o'-lantern. */}
            {seasonal?.event.phase === 'live' && seasonal.key === 'halloween'
              ? <PumpkinIcon size={19} color={streak ? colors.primaryText : colors.text} />
              : <Ionicons name={streak ? 'flame' : 'flame-outline'} size={19} color={streak ? colors.primaryText : colors.text} />}
            <Text style={styles.streakText}>{streak ? t('streak', { count: streak }) : t('week.title')}</Text>
          </Animated.View>
        </TouchableOpacity>
        {!!tomorrowTheme && (
          <View style={styles.tomorrowRow}>
            {dayIcon(addDays(current, 1), 15, mode === 'dark' ? tomorrowColor.textDark : tomorrowColor.textLight,
                     <ThemeIcon theme={tomorrowTheme.key} special={tomorrowSpecial?.icon} size={15}
                                color={mode === 'dark' ? tomorrowColor.textDark : tomorrowColor.textLight} />)}
            <Text style={[styles.tomorrowText, { color: mode === 'dark' ? tomorrowColor.textDark : tomorrowColor.textLight }]} numberOfLines={1}>
              {t('today.tomorrow', { theme: themeName(tomorrowTheme.key, { special: tomorrowSpecial }) })}
            </Text>
          </View>
        )}
      </View>
      <View style={styles.row}>
        {week.map(date => {
          const d = byDate.get(date);
          const state = stateOf(date, d);
          const weekday = new Date(`${date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', timeZone: 'UTC' });
          const label = `${weekday}: ${themeName(d?.theme?.key, { special: d?.special })}, ${t(`today.day.${state}`)}`;
          // The day's theme color: a fill (done), a ring (today, tomorrow), a tint (in review), the icon's color.
          const tc = themeColor(d?.special ? 'special' : d?.theme?.key);
          const iconColor = mode === 'dark' ? tc.textDark : tc.textLight;
          const dotColor = state === 'done' ? { backgroundColor: tc.fill }
            : state === 'pending' ? { backgroundColor: tint(tc.fill, 0.24) }
            : state === 'today' ? { borderColor: tc.line ?? tc.fill, backgroundColor: tint(tc.fill, 0.14) }
            : state === 'tomorrow' ? { borderColor: tc.line ?? tc.fill } : null;
          return (
            <TouchableOpacity key={date} style={styles.day} onPress={() => open(date, state)}
                              disabled={state === 'later'} accessibilityRole="button" accessibilityLabel={label}
                              accessibilityState={state === 'tomorrow' ? { expanded: peek } : undefined}>
              <Text style={[styles.weekday, state === 'today' && styles.weekdayToday]} numberOfLines={1}>{weekday}</Text>
              <View style={[styles.dot, styles[state], dotColor]}>
                {state === 'done' && <Ionicons name="checkmark" size={20} color={tc.onFill} />}
                {state === 'pending' && <Ionicons name="time-outline" size={18} color={colors.text} />}
                {/* A missed day is an empty stamp slot (its theme, faded), never a cross: the week only celebrates. */}
                {(state === 'today' || state === 'tomorrow' || state === 'none' || state === 'later' || state === 'missed') && !!d?.theme && (
                  dayIcon(date, 18, state === 'later' || state === 'missed' ? colors.mutedDim : iconColor,
                          <ThemeIcon theme={d.theme.key} special={d.special?.icon} size={18} color={state === 'later' || state === 'missed' ? colors.mutedDim : iconColor} />)
                )}
              </View>
            </TouchableOpacity>
          );
        })}
      </View>
      {peek && !!tomorrowTheme && (
        <View style={styles.peek} accessibilityLiveRegion="polite">
          {dayIcon(addDays(current, 1), 16, colors.text,
                   <ThemeIcon theme={tomorrowTheme.key} special={tomorrowSpecial?.icon} size={16} color={colors.text} />)}
          <Text style={styles.peekText}>{t('today.tomorrow', { theme: themeName(tomorrowTheme.key, { special: tomorrowSpecial }) })}</Text>
        </View>
      )}
      {perfectWeekNudge ? (
        <View style={styles.risk} accessibilityLiveRegion="polite">
          <Ionicons name="flame" size={15} color={colors.primaryText} />
          <Text style={styles.riskText}>{t('week.perfectNudge', { points: points.perfectWeek ?? 30 })}</Text>
        </View>
      ) : atRisk && (
        <View style={styles.risk}>
          <Ionicons name="flame" size={15} color={colors.primaryText} />
          <Text style={styles.riskText}>{t('week.keep')}</Text>
        </View>
      )}
      {/* Locals of a live city only: tomorrow's Local Twist, until its deadline in their local time. */}
      {today?.twistProposal && (today.twistProposal.open || today.twistProposal.status) && (
        <RowGroup style={styles.links}>
          <LinkRow icon="leaf-outline" accent={ACCENT_TEAL} title={t('today.links.twistTitle')}
                   sub={today.twistProposal.status
                     ? t('twist.heroStatus', { status: t(`twist.status.${today.twistProposal.status}`) })
                     : t('today.links.twistSub', { time: new Date(today.twistProposal.closesAt * 1000).toLocaleTimeString(i18n.language, { hour: '2-digit', minute: '2-digit' }) })}
                   onPress={() => {
                     track('daily_proposal_started', { entry: 'twist_week', type: 'twist', city: today.city?.name ?? null });
                     router.push('/daily/twist' as never);
                   }} />
        </RowGroup>
      )}
      {/* Every past challenge (was under yesterday's card, now off Today). */}
      <TouchableOpacity style={styles.archive} onPress={() => router.push('/daily/archive?source=today_week' as never)}
                        accessibilityRole="button" hitSlop={6} testID="today-archive">
        <Ionicons name="calendar-outline" size={16} color={colors.primaryText} />
        <Text style={styles.archiveText}>{t('today.allPast')}</Text>
        <Ionicons name="chevron-forward" size={15} color={colors.primaryText} />
      </TouchableOpacity>
    </View>
  );
}

/** A Today link row: a circle tinted with its accent and the icon in ink, a bold title, a muted line, a chevron. */
function LinkRow({ icon, title, sub, onPress, accent, divider = false }: {
  icon: ComponentProps<typeof Ionicons>['name']; title: string; sub: string; onPress: () => void; accent: string; divider?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  return (
    <Pressable onPress={onPress} accessibilityRole="button" accessibilityLabel={`${title}. ${sub}`}
               style={({ pressed }) => [styles.linkRow, divider && styles.rowDivider, pressed && styles.rowPressed]}>
      <View style={[styles.rowIcon, { backgroundColor: tint(accent, 0.22) }]}><Ionicons name={icon} size={19} color={colors.text} /></View>
      <View style={styles.rowBody}>
        <Text style={styles.rowTitle} numberOfLines={1}>{title}</Text>
        <Text style={styles.rowSub} numberOfLines={2}>{sub}</Text>
      </View>
      <Ionicons name="chevron-forward" size={18} color={colors.muted} />
    </Pressable>
  );
}

const DOT = 40;
const ACCENT_TEAL = '#1FB5A8';

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // Today's quiet footer (critique 2026-11-28): hairline and card radius, flat (no elevation), under
  // the hero and the world's photos.
  wrap:         { gap: Space.md, padding: Space.lg, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  links:        { marginTop: Space.sm },
  linkRow:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingHorizontal: Space.lg, paddingVertical: Space.md },
  rowDivider:   { borderTopWidth: 1, borderTopColor: c.line },
  rowPressed:   { backgroundColor: c.bg3 },
  rowIcon:      { width: 38, height: 38, borderRadius: 19, backgroundColor: c.bg, alignItems: 'center', justifyContent: 'center' },
  rowBody:      { flex: 1, gap: 1 },
  rowTitle:     { ...Type.body, fontWeight: '700', color: c.text },
  rowSub:       { ...Type.caption, fontWeight: '500', color: c.muted },
  peek:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  peekText:     { ...Type.caption, fontWeight: '700', color: c.text },
  head:         { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm },
  streak:       { minHeight: 32, justifyContent: 'center' },
  streakInner:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  tomorrowRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.xs, flexShrink: 1 },
  // "All past challenges": a full 44 pt row (critique 2026-11-29).
  archive:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44 },
  archiveText:  { flex: 1, ...Type.caption, fontWeight: '800', color: c.primaryText },
  risk:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.md, paddingVertical: Space.sm, borderRadius: Radius.control, backgroundColor: c.primaryTint },
  riskText:     { flexShrink: 1, ...Type.caption, fontWeight: '700', color: c.primaryOnTint },
  streakText:   { ...Type.label, color: c.text },
  tomorrowText: { flexShrink: 1, ...Type.caption, fontWeight: '800', textAlign: 'right' },
  row:          { flexDirection: 'row', justifyContent: 'space-between', gap: Space.xs },
  day:          { flex: 1, alignItems: 'center', gap: Space.sm, minHeight: 44 },
  weekday:      { ...Type.caption, color: c.muted },
  weekdayToday: { fontWeight: '800', color: c.text },
  dot:          { width: DOT, height: DOT, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center' },
  done:         {},
  pending:      {},
  missed:       { borderWidth: 1.5, borderColor: c.line, opacity: 0.6 },
  today:        { borderWidth: 2.5 },
  tomorrow:     { borderWidth: 2, borderStyle: 'dashed' },
  later:        { borderWidth: 1, borderColor: c.line, backgroundColor: c.bg3 },
  none:         { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
});
