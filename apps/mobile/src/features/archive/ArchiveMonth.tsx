import { useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, ScrollView, Text, View, StyleSheet } from 'react-native';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Gutter, Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchDailyArchive, fetchDailyCalendar } from '@/api/daily';
import { THEME_KEYS, addDays, themeName } from '@/features/daily/themes';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import { Tappable } from '@/ui';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor } from '@/ui/joy';
import type { DailyArchiveItem, DailyCalendar, DailyToday } from '@/types';
import { ThemeTag } from './ThemeBits';

/**
 * All challenges › Month (2026-12-01): the month's stamps, Monday first. One light request per month
 * (GET /daily/calendar: per day the theme, whether it's published, my status). A played day is filled with its theme's
 * tone, a day I missed is a dashed ring, no challenge or a future day is empty; today is ringed. A day tapped shows its
 * challenge in a card under the calendar (one archive item). The current month ends with tomorrow's theme.
 */
type Day = DailyCalendar['days'][number];
const pad = (n: number) => String(n).padStart(2, '0');
const lastDay = (y: number, m: number) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate();   // m: 0-11

export function ArchiveMonth({ want, cityId, today }: { want: 'world' | 'city'; cityId: string | null; today: DailyToday | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const dark = mode === 'dark';
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const signedIn = !!account;
  const todayDate = today?.challenge?.date ?? new Date().toISOString().slice(0, 10);
  const [ym, setYm] = useState(() => ({ y: Number(todayDate.slice(0, 4)), m: Number(todayDate.slice(5, 7)) - 1 }));
  const [cal, setCal] = useState<DailyCalendar | null>(null);
  const [selected, setSelected] = useState<string | null>(null);
  const [item, setItem] = useState<DailyArchiveItem | null>(null);
  const [itemLoading, setItemLoading] = useState(false);

  const first = `${ym.y}-${pad(ym.m + 1)}-01`;
  const last = `${ym.y}-${pad(ym.m + 1)}-${pad(lastDay(ym.y, ym.m))}`;
  const isCurrent = todayDate.slice(0, 7) === first.slice(0, 7);
  useEffect(() => {
    let alive = true;
    setCal(null);
    fetchDailyCalendar(first, last).then(c => { if (alive) setCal(c); }).catch(() => {});
    return () => { alive = false; };
  }, [first, last]);

  // The tapped day's challenge: one archive item (the newest before the next day).
  useEffect(() => {
    if (!selected) { setItem(null); return; }
    let alive = true;
    setItemLoading(true);
    fetchDailyArchive({ scope: want, cityId: want === 'city' ? cityId : null, guestId: account ? null : identity?.guestId ?? null,
                        before: addDays(selected, 1), limit: 1 })
      .then(a => { if (alive) setItem(a.items[0]?.challenge.date === selected ? a.items[0] : null); })
      .catch(() => { if (alive) setItem(null); })
      .finally(() => { if (alive) setItemLoading(false); });
    return () => { alive = false; };
  }, [selected, want, cityId, account, identity?.guestId]);

  const byDate = useMemo(() => new Map((cal?.days ?? []).map(d => [d.date, d])), [cal]);
  const lead = (new Date(`${first}T12:00:00Z`).getUTCDay() + 6) % 7;   // Monday = 0
  const cells: (string | null)[] = [...Array(lead).fill(null),
    ...Array.from({ length: lastDay(ym.y, ym.m) }, (_, i) => `${first.slice(0, 8)}${pad(i + 1)}`)];
  while (cells.length % 7) cells.push(null);
  const past = (d: Day | undefined, date: string) => !!d?.published && date <= todayDate;
  const days = cells.filter((date): date is string => !!date && past(byDate.get(date), date)).length;
  const stamps = cells.filter(date => !!date && byDate.get(date)?.myStatus === 'approved').length;
  const monthName = new Date(Date.UTC(ym.y, ym.m, 15)).toLocaleDateString(i18n.language, { month: 'long', year: 'numeric', timeZone: 'UTC' });
  const tomorrow = byDate.get(addDays(todayDate, 1))?.theme ?? today?.tomorrow?.theme ?? null;
  const go = (delta: number) => {
    const m = ym.m + delta;
    const next = { y: ym.y + Math.floor(m / 12), m: ((m % 12) + 12) % 12 };
    setYm(next); setSelected(null);
    track('archive_month_nav', { month: `${next.y}-${pad(next.m + 1)}` });
  };
  const canNext = !isCurrent;

  const tap = (date: string, d: Day | undefined) => {
    if (date === todayDate) { router.push('/daily/today?source=archive_month' as never); return; }
    setSelected(s => (s === date ? null : date));
    track('archive_month_day', { date, played: d?.myStatus === 'approved' });
  };

  return (
    <ScrollView contentContainerStyle={styles.list}>
      <View style={styles.head}>
        <View style={styles.flex}>
          <Text style={styles.month} accessibilityRole="header">{monthName}</Text>
          {signedIn && !!cal && <Text style={styles.count}>{t('all.stamps', { n: stamps, days })}</Text>}
        </View>
        <Tappable style={styles.nav} onPress={() => go(-1)} accessibilityRole="button" accessibilityLabel={t('all.prevMonth')} testID="archive-prev">
          <Ionicons name="chevron-back" size={20} color={colors.text} />
        </Tappable>
        <Tappable style={[styles.nav, !canNext && styles.navOff]} onPress={() => canNext && go(1)} disabled={!canNext} accessibilityRole="button"
                  accessibilityLabel={t('all.nextMonth')} accessibilityState={{ disabled: !canNext }} testID="archive-next">
          <Ionicons name="chevron-forward" size={20} color={canNext ? colors.text : colors.mutedDim} />
        </Tappable>
      </View>

      <View style={styles.calendar}>
        {/* The weekdays, Monday first (2026-12-02 critique: the icons alone left the days to count): each day's short
            name over its theme's icon on the theme's tint, read as "Monday, Hidden gem". */}
        <View style={styles.weekRow}>
          {THEME_KEYS.map((k, i) => {
            const tc = themeColor(k);
            // 2026-01-05 is a Monday: weekday i (0 = Monday) is that date + i days.
            const day = new Date(2026, 0, 5 + i, 12);
            const short = day.toLocaleDateString(i18n.language, { weekday: 'short' }).replace('.', '');
            const long = day.toLocaleDateString(i18n.language, { weekday: 'long' });
            return (
              <View key={k} style={[styles.cell, styles.headCell]} accessible accessibilityLabel={`${long}, ${themeName(k)}`}>
                <Text style={styles.dayName} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.2}>{short}</Text>
                <View style={[styles.themeHead, { backgroundColor: tc.tint }]}><ThemeIcon theme={k} size={15} color={tc.tone} /></View>
              </View>
            );
          })}
        </View>
        {!cal ? <ActivityIndicator color={colors.primary} style={styles.loading} /> : (
          Array.from({ length: cells.length / 7 }, (_, w) => (
            <View key={w} style={styles.weekRow}>
              {cells.slice(w * 7, w * 7 + 7).map((date, i) => {
                if (!date) return <View key={i} style={styles.cell} />;
                const d = byDate.get(date);
                if (!past(d, date)) return <View key={i} style={styles.cell} />;   // no challenge, or a future day: nothing
                const key = d?.special ? 'special' : d?.theme?.key;
                const tc = themeColor(key);
                // A ring and number on the ground: the tone by day, the theme's light shade at night (8:1+).
                const ringInk = dark ? tc.textDark : tc.tone;
                const played = d?.myStatus === 'approved';
                const isToday = date === todayDate;
                const on = selected === date;
                const label = isToday ? t('all.dayToday', { date, theme: themeName(d?.theme?.key, { special: d?.special }) })
                  : t(played ? 'all.dayPlayed' : 'all.dayNot', { date, theme: themeName(d?.theme?.key, { special: d?.special }) });
                return (
                  <View key={i} style={styles.cell}>
                    <Tappable onPress={() => tap(date, d)} accessibilityRole="button" accessibilityLabel={label} accessibilityState={{ selected: on }}
                              style={[styles.stamp,
                                played ? { backgroundColor: tc.tone, borderColor: tc.tone }
                                  : signedIn ? { borderColor: ringInk, borderStyle: 'dashed', backgroundColor: on ? (dark ? colors.bg3 : tc.tint) : 'transparent' }
                                  : { backgroundColor: tc.tint, borderColor: tc.tint },
                                isToday && styles.stampToday, on && styles.stampOn]}
                              testID={`archive-day-${date}`}>
                      <Text style={[styles.dayNum, { color: played ? '#FFFFFF' : signedIn ? ringInk : tc.tone }]} maxFontSizeMultiplier={1.2}>{Number(date.slice(8))}</Text>
                    </Tappable>
                  </View>
                );
              })}
            </View>
          ))
        )}
        {signedIn && (
          <View style={styles.legend}>
            <View style={styles.legendItem}><View style={[styles.legendDot, { backgroundColor: colors.text }]} /><Text style={styles.legendText}>{t('all.legendPlayed')}</Text></View>
            <View style={styles.legendItem}><View style={[styles.legendDot, styles.legendDashed]} /><Text style={styles.legendText}>{t('all.legendNot')}</Text></View>
            <Text style={[styles.legendText, styles.legendRight]}>{t('all.legendTheme')}</Text>
          </View>
        )}
      </View>

      {/* The tapped day's challenge. */}
      {!!selected && (itemLoading ? <ActivityIndicator color={colors.primary} style={styles.loading} /> : item && (
        <DayCard item={item} signedIn={signedIn} onCompare={() => router.push(`/daily/${item.challenge.date}?source=archive_month` as never)} />
      ))}

      {isCurrent && !!tomorrow && (
        <View style={[styles.tomorrow, { backgroundColor: themeColor(tomorrow.key).tint }]}>
          <View style={styles.tomorrowIcon}><ThemeIcon theme={tomorrow.key} size={18} color={themeColor(tomorrow.key).tone} /></View>
          <View style={styles.flex}>
            <Text style={[styles.tomorrowTitle, { color: themeColor(tomorrow.key).tone }]}>{t('today.tomorrow', { theme: themeName(tomorrow.key) })}</Text>
            <Text style={[styles.tomorrowSub, { color: themeColor(tomorrow.key).tone }]}>{t('all.tomorrowSub')}</Text>
          </View>
        </View>
      )}
    </ScrollView>
  );
}

function DayCard({ item, signedIn, onCompare }: { item: DailyArchiveItem; signedIn: boolean; onCompare: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const c = item.challenge;
  const tc = themeColor(c.special ? 'special' : c.theme?.key);
  const played = item.myStatus === 'approved';
  const photos = (item.photos ?? []).slice(0, 2);
  const date = new Date(`${c.date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
  return (
    <View style={styles.dayCard} testID="archive-day-card">
      <View style={[styles.dayBand, { backgroundColor: tc.tint }]}>
        <ThemeTag theme={c.theme?.key} special={c.special?.icon} label={themeName(c.theme?.key, { special: c.special })} small />
        <Text style={[styles.dayBandDate, { color: tc.tone }]} numberOfLines={1}>{date}</Text>
      </View>
      <View style={styles.dayBody}>
        <Text style={styles.dayText}>{c.text}</Text>
        {photos.length > 0 && (
          <View style={styles.photos}>
            {photos.map(p => <Image key={p.proofId} source={{ uri: thumbUrl(p.thumbUrl) ?? undefined }} style={styles.photo} contentFit="cover" />)}
          </View>
        )}
        <View style={styles.dayFoot}>
          {played && (
            <View style={styles.played}><Ionicons name="checkmark" size={13} color={colors.localText} /><Text style={styles.playedText}>{t('all.played')}</Text></View>
          )}
          {/* No "Not in your collection" (2026-12-02 critique): the dashed day disc says it; the card says what's there. */}
          <Text style={styles.muted}>{t('today.proofs', { count: item.counts.world })}</Text>
          <View style={styles.flex} />
          <Tappable onPress={onCompare} style={styles.compare} accessibilityRole="button" testID="archive-compare">
            <Text style={styles.compareText}>{t('all.compare')}</Text>
            <Ionicons name="arrow-forward" size={16} color={colors.primaryText} />
          </Tappable>
        </View>
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  flex:          { flex: 1 },
  list:          { paddingHorizontal: Gutter, paddingBottom: Space.xxl, gap: Space.lg },
  head:          { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginTop: Space.sm },
  month:         { ...Type.title, fontSize: 20, color: c.text, textTransform: 'capitalize' },
  count:         { ...Type.caption, fontSize: 13, color: c.muted },
  nav:           { width: 44, height: 44, borderRadius: 22, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  navOff:        { opacity: 0.5 },
  calendar:      { padding: Space.sm, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2, gap: 4 },
  weekRow:       { flexDirection: 'row' },
  cell:          { flex: 1, alignItems: 'center', justifyContent: 'center', minHeight: 48 },
  themeHead:     { width: 30, height: 30, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  headCell:      { gap: 4, paddingBottom: Space.xs },
  dayName:       { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.text },
  stamp:         { width: 44, height: 44, borderRadius: 22, borderWidth: 2, alignItems: 'center', justifyContent: 'center' },
  stampToday:    { borderWidth: 3, borderStyle: 'solid', borderColor: c.text },
  stampOn:       { transform: [{ scale: 1.06 }] },
  dayNum:        { fontSize: 15, fontWeight: '800' },
  legend:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, flexWrap: 'wrap', paddingTop: Space.sm, paddingHorizontal: Space.xs },
  legendItem:    { flexDirection: 'row', alignItems: 'center', gap: 5 },
  legendDot:     { width: 12, height: 12, borderRadius: 6 },
  legendDashed:  { borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.muted },
  legendText:    { ...Type.caption, fontSize: 13, color: c.muted },
  legendRight:   { marginLeft: 'auto' },
  loading:       { marginVertical: Space.lg },
  dayCard:       { borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2, overflow: 'hidden' },
  dayBand:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  dayBandDate:   { ...Type.caption, fontSize: 13, fontWeight: '800', marginLeft: 'auto' },
  dayBody:       { padding: Space.md, gap: Space.md },
  dayText:       { ...Type.title, fontSize: 18, lineHeight: 24, color: c.text },
  photos:        { flexDirection: 'row', gap: Space.sm },
  photo:         { flex: 1, aspectRatio: 4 / 3, borderRadius: 12, backgroundColor: c.bg3 },
  dayFoot:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, flexWrap: 'wrap' },
  played:        { flexDirection: 'row', alignItems: 'center', gap: 3, backgroundColor: c.localBg, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 2 },
  playedText:    { fontSize: 13, fontWeight: '800', color: c.localText },
  muted:         { ...Type.caption, fontSize: 13, color: c.muted },
  compare:       { flexDirection: 'row', alignItems: 'center', gap: 4, minHeight: 44 },
  compareText:   { ...Type.label, fontSize: 15, color: c.primaryText },
  tomorrow:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.md, borderRadius: Radius.card },
  tomorrowIcon:  { width: 40, height: 40, borderRadius: 20, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  tomorrowTitle: { ...Type.label, fontSize: 16 },
  tomorrowSub:   { ...Type.caption, fontSize: 13 },
});
