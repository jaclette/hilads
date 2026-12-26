import { useEffect, useRef, useState, type ComponentProps } from 'react';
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
import { addDays, ymd, themeName, isPlaceTheme } from '@/features/daily/themes';
import { useHowItWorks } from './useHowItWorks';
import { photoRoute } from '@/lib/photoEntry';
import { useSeasonal } from '@/features/event/seasonal';
import { PumpkinIcon } from '@/features/event/SeasonalArt';
import { Confetti, themeColor, tint } from '@/ui/joy';
import { Highlight } from '@/constants';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import type { DailyCalendar, DailyToday } from '@/types';
import { Button, RowGroup } from '@/ui';
import { Image } from 'expo-image';
import { fetchDailyArchive } from '@/api/daily';
import { thumbUrl } from '@/lib/imageThumb';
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
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { account } = useApp();
  const router = useRouter();
  // Snap yours: the photo screen directly, How it works the first time (owner, 2026-12-26).
  const how = useHowItWorks({ source: 'week_button' }, isPlaceTheme(today?.challenge?.theme?.key));
  const snap = () => { if (how.intercept()) return; router.push(photoRoute('week_button', !!account) as never); };
  const now = ymd(new Date());
  const cal = useDailyCalendar(addDays(now, -8), addDays(now, 8));
  const reduced = useReducedMotion();
  const bump = useRef(new Animated.Value(1)).current;
  const [burst, setBurst] = useState(false);
  // A seasonal event (teaser, live, recap): its days show its icon (Halloween: a pumpkin).
  const seasonal = useSeasonal();
  const points = useScoringPoints();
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
    if (state === 'tomorrow' || state === 'later' || (date < current && !byDate.get(date)?.published)) return;
    track('daily_week_strip_used', { action: 'day', date, status: state });
    router.push((state === 'today' ? '/daily/today?source=week' : `/daily/${date}`) as never);
  };

  return (
    <>
      {how.sheet(() => router.push(photoRoute('week_button', true) as never))}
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
        {/* What the week is for (2026-12-01): the Perfect week bonus, its real value from the scoring settings. */}
        {!!account && !!points.v2 && (
          <View style={styles.badge}><Text style={styles.badgeText} maxFontSizeMultiplier={1.3}>{t('week.perfectBadge', { points: points.perfectWeek ?? 30 })}</Text></View>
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
          const dotColor = state === 'done' ? { backgroundColor: tc.fill }
            : state === 'pending' ? { backgroundColor: tint(tc.fill, 0.24) }
            : state === 'today' ? { borderColor: tc.tone, backgroundColor: tc.tint } : null;
          return (
            <TouchableOpacity key={date} style={styles.day} onPress={() => open(date, state)}
                              disabled={state === 'later' || state === 'tomorrow'} accessibilityRole="button" accessibilityLabel={label}>
              <Text style={[styles.weekday, state === 'today' && styles.weekdayToday]} numberOfLines={1}>{weekday}</Text>
              <View style={[styles.dot, styles[state], dotColor]}>
                {state === 'done' && <Ionicons name="checkmark" size={20} color={tc.onFill} />}
                {state === 'pending' && <Ionicons name="time-outline" size={18} color={colors.text} />}
                {/* No theme icons (2026-12-01): a check when played, a ring on today, a plain dot otherwise. */}
              </View>
            </TouchableOpacity>
          );
        })}
      </View>
      {!!account && (
        <Text style={styles.progress}>
          {t('week.progress', { n: week.filter(date => byDate.get(date)?.myStatus === 'approved').length })}
        </Text>
      )}
      {/* A real button (2026-12-01): today's challenge, until I've played it. */}
      {!!account && !today?.myProof && !!today?.challenge?.isActive && (
        <Button label={(streak ?? 0) > 0 ? t('week.keep') : t('all.snap')} icon="camera-outline" size="sm"
                onPress={() => { track('today_week_play', { streak: streak ?? 0 }); snap(); }}
                testID="today-week-play" />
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
    </View>
    <AllChallengesCard />
    </>
  );
}

/**
 * Today's door to All challenges (2026-12-01), its own card under the week: three overlapping photos of the latest
 * challenge, "All challenges", "See how every city answered".
 */
function AllChallengesCard() {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const [photos, setPhotos] = useState<string[]>([]);
  useEffect(() => {
    let alive = true;
    fetchDailyArchive({ scope: 'world', limit: 1 })
      .then(a => { if (alive) setPhotos((a.items[0]?.photos ?? []).map(p => p.thumbUrl).filter((u): u is string => !!u).slice(0, 3)); })
      .catch(() => {});
    return () => { alive = false; };
  }, []);
  return (
    <Pressable style={({ pressed }) => [styles.allCard, mode === 'dark' && styles.allCardNight, pressed && styles.allPressed]} accessibilityRole="button"
               accessibilityLabel={`${t('today.allPast')}. ${t('all.cardSub')}`} testID="today-archive"
               onPress={() => { track('today_all_challenges'); router.push('/daily/archive?source=today_week' as never); }}>
      {photos.length > 0 && (
        <View style={[styles.stack, { width: 52 + (photos.length - 1) * 16 }]}>
          {photos.map((u, i) => (
            <Image key={u} source={{ uri: thumbUrl(u) ?? undefined }} contentFit="cover"
                   style={[styles.stackPhoto, { left: i * 16, transform: [{ rotate: `${(i - 1) * 6}deg` }], zIndex: i }]} />
          ))}
        </View>
      )}
      <View style={styles.allBody}>
        <Text style={styles.allTitle}>{t('today.allPast')}</Text>
        <Text style={styles.allSub}>{t('all.cardSub')}</Text>
      </View>
      <View style={styles.allArrow}><Ionicons name="arrow-forward" size={20} color={colors.onCtaFill} /></View>
    </Pressable>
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
  head:         { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm },
  streak:       { minHeight: 32, justifyContent: 'center' },
  streakInner:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  badge:        { borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3, backgroundColor: Highlight.bg },
  badgeText:    { ...Type.caption, fontSize: 13, fontWeight: '800', color: Highlight.text },
  progress:     { ...Type.caption, fontSize: 14, color: c.muted },
  // All challenges, its own card under the week (2026-12-01): the ink ground, photos, title, line.
  // By day the peach of highlighted cards (2026-12-02; was the dark ink, which also turned off-white at night);
  // at night the raised surface with the gold hairline of the Passport card.
  allCard:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 80, marginTop: Space.md, padding: Space.md, borderRadius: Radius.card,
                  backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.ticketLine },
  allCardNight: { backgroundColor: c.bg3, borderColor: tint(c.gold, 0.55) },
  allArrow:     { width: 36, height: 36, borderRadius: 18, backgroundColor: c.ctaTop, alignItems: 'center', justifyContent: 'center' },
  allPressed:   { opacity: 0.9 },
  stack:        { height: 60 },
  stackPhoto:   { position: 'absolute', top: 4, width: 52, height: 52, borderRadius: 10, borderWidth: 2, borderColor: c.bg2, backgroundColor: c.bg3 },
  allBody:      { flex: 1, gap: 2 },
  allTitle:     { ...Type.label, fontSize: 17, color: c.text },
  allSub:       { ...Type.caption, fontSize: 13, color: c.muted },
  streakText:   { ...Type.label, color: c.text },
  row:          { flexDirection: 'row', justifyContent: 'space-between', gap: Space.xs },
  day:          { flex: 1, alignItems: 'center', gap: Space.sm, minHeight: 44 },
  weekday:      { ...Type.caption, color: c.muted },
  weekdayToday: { fontWeight: '800', color: c.text },
  dot:          { width: DOT, height: DOT, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center' },
  done:         {},
  pending:      {},
  missed:       { borderWidth: 1.5, borderColor: c.line, opacity: 0.6 },
  today:        { borderWidth: 2.5 },
  tomorrow:     { borderWidth: 1, borderColor: c.line, backgroundColor: c.bg3 },
  later:        { borderWidth: 1, borderColor: c.line, backgroundColor: c.bg3 },
  none:         { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
});
