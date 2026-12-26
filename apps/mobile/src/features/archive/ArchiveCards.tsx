import { useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, FlatList, ScrollView, Text, View, StyleSheet, useWindowDimensions } from 'react-native';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Gutter, Radius, Space, Type, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyArchive } from '@/hooks/useDaily';
import { fetchDailyTodayProofs } from '@/api/daily';
import { THEME_KEYS, addDays, themeName, ymd, isPlaceTheme } from '@/features/daily/themes';
import { useHowItWorks } from '@/features/today/useHowItWorks';
import { photoRoute } from '@/lib/photoEntry';
import { shortCityName } from '@/i18n/cityName';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import { Button, EmptyState, Tappable } from '@/ui';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor, tint } from '@/ui/joy';
import type { DailyArchiveItem, DailyProof, DailyThemeKey, DailyToday } from '@/types';
import { ThemeChip, ThemeTag } from './ThemeBits';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';

/**
 * All challenges › Cards (2026-12-01): the intro, my collection (signed in), theme chips in their colours, today's
 * challenge as a large card, then the past ones by week, two per row: photo (or the theme's colour and icon), theme
 * tag, date, text, photo count, Played (or a dashed card "Not in your collection"). Paged as I scroll (14 per page,
 * GET /daily/archive with my statuses). A card opens the challenge's comparison.
 */
type Row = { kind: 'week'; key: string; label: string; first: boolean } | { kind: 'pair'; key: string; items: DailyArchiveItem[] };

const mondayOf = (date: string) => addDays(date, -((new Date(`${date}T12:00:00Z`).getUTCDay() + 6) % 7));

export function ArchiveCards({ want, cityId, today }: { want: 'world' | 'city'; cityId: string | null; today: DailyToday | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { account } = useApp();
  // Snap yours on today's card: the photo screen directly, How it works the first time (owner, 2026-12-26).
  const how = useHowItWorks({ source: 'archive_snap' }, isPlaceTheme(today?.challenge?.theme?.key));
  const snapToday = () => { track('archive_today_opened', { source: 'archive_snap' }); if (how.intercept()) return; router.push(photoRoute('archive_snap', !!account) as never); };
  const [theme, setTheme] = useState<DailyThemeKey | null>(null);
  const archive = useDailyArchive(cityId, theme, want, 14);
  const signedIn = !!account;
  // Large text (2026-12-02 critique): one card per row, so a card's date and text keep their words.
  const { fontScale } = useWindowDimensions();
  const perRow = fontScale >= 1.3 ? 1 : 2;

  // Today's best photo so far (the world's, most voted first), for the large card.
  const [best, setBest] = useState<DailyProof | null>(null);
  const todayDate = today?.challenge?.date ?? null;
  useEffect(() => {
    if (!todayDate) return;
    let alive = true;
    fetchDailyTodayProofs({ scope: 'world', limit: 1 }).then(r => { if (alive) setBest(r.proofs[0] ?? null); }).catch(() => {});
    return () => { alive = false; };
  }, [todayDate]);

  const rows = useMemo<Row[]>(() => {
    // The week labels count from today's challenge date, else the device's date (no challenge today).
    const thisMonday = mondayOf(todayDate ?? ymd(new Date()));
    const out: Row[] = [];
    let week: string | null = null;
    let pair: DailyArchiveItem[] = [];
    const flush = () => { if (pair.length) { out.push({ kind: 'pair', key: `p${pair[0].challenge.id}`, items: pair }); pair = []; } };
    for (const item of archive.items) {
      const m = mondayOf(item.challenge.date);
      if (m !== week) {
        flush();
        week = m;
        const label = m === thisMonday ? t('all.thisWeek') : m === addDays(thisMonday, -7) ? t('all.lastWeek')
          : t('all.weekOf', { date: new Date(`${m}T12:00:00Z`).toLocaleDateString(i18n.language, { month: 'short', day: 'numeric', timeZone: 'UTC' }) });
        out.push({ kind: 'week', key: `w${m}`, label, first: out.length === 0 });
      }
      pair.push(item);
      if (pair.length === perRow) flush();
    }
    flush();
    return out;
  }, [archive.items, todayDate, t, i18n.language, perRow]);

  const open = (date: string) => { track('archive_card_opened', { date }); router.push(`/daily/${date}?source=archive` as never); };
  const openToday = (source: string) => { track('archive_today_opened', { source }); router.push(`/daily/today?source=${source}` as never); };
  const playedToday = !!today?.myProof;
  const todayTheme = today?.challenge?.theme?.key ?? null;
  const showToday = !!today?.challenge?.isActive && (theme === null || theme === todayTheme);

  const header = (
    <View style={styles.header}>
      {/* No eyebrow or intro any more (2026-12-02 critique): the live card leads, with my collection inside it.
          Without a live card (a theme filter, no challenge today), the collection stays on its own. */}
      {signedIn && archive.collection !== null && !showToday && (
        <Tappable style={[styles.collection, mode === 'dark' && styles.collectionNight]} onPress={() => openToday('archive_collection')} accessibilityRole="button"
                  accessibilityLabel={`${archive.collection} ${t('all.collection', { count: archive.collection })}${playedToday ? '' : `. ${t('all.collectionMore')}`}`}
                  testID="archive-collection">
          <View style={styles.collectionNum}><CtaFill /><Text style={styles.collectionNumText} maxFontSizeMultiplier={1.2}>{archive.collection}</Text></View>
          <View style={styles.flex}>
            <Text style={styles.collectionTitle}>{t('all.collection', { count: archive.collection })}</Text>
            {!playedToday && <Text style={styles.collectionSub}>{t('all.collectionMore')}</Text>}
          </View>
          <View style={styles.collectionArrow}><Ionicons name="arrow-forward" size={20} color={colors.onCtaFill} /></View>
        </Tappable>
      )}

      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips} style={styles.chipsScroll}>
        <ThemeChip theme={null} label={t('today.archiveAll')} selected={theme === null} onPress={() => setTheme(null)} />
        {THEME_KEYS.map(k => <ThemeChip key={k} theme={k} label={themeName(k)} selected={theme === k} onPress={() => { setTheme(k); track('archive_theme', { theme: k }); }} />)}
      </ScrollView>

      {showToday && today?.challenge && (
        <TodayCard today={today} best={best} played={playedToday} collection={signedIn ? archive.collection : null}
                   onOpen={() => (playedToday ? openToday('archive_world') : snapToday())} />
      )}
      {showToday && today?.challenge && !playedToday && (
        how.sheet(() => router.push(photoRoute('archive_snap', true) as never))
      )}
    </View>
  );

  return (
    <FlatList
      data={rows}
      keyExtractor={r => r.key}
      contentContainerStyle={styles.list}
      ListHeaderComponent={header}
      ListEmptyComponent={archive.loading
        ? <ActivityIndicator color={colors.primary} style={styles.loading} />
        : <EmptyState icon="calendar-outline" body={t('today.archiveEmpty')} />}
      ListFooterComponent={archive.loadingMore ? <ActivityIndicator color={colors.primary} style={styles.loading} /> : undefined}
      onEndReached={archive.loadMore}
      onEndReachedThreshold={0.6}
      renderItem={({ item: r }) => r.kind === 'week' ? (
        <View style={styles.weekRow}>
          <Text style={styles.weekTitle} accessibilityRole="header">{r.label}</Text>
          {r.first && <Text style={styles.weekHint}>{t('all.tapCompare')}</Text>}
        </View>
      ) : (
        <View style={styles.pair}>
          {r.items.map(it => <ArchiveCard key={it.challenge.id} item={it} signedIn={signedIn} want={want} onPress={() => open(it.challenge.date)} />)}
          {r.items.length === 1 && perRow === 2 && <View style={styles.flex} />}
        </View>
      )}
    />
  );
}

/** Today's challenge, large: the theme band with "Live today", the text, the best photo so far, its city and caption, the CTA. */
function TodayCard({ today, best, played, collection, onOpen }: { today: DailyToday; best: DailyProof | null; played: boolean; collection: number | null; onOpen: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const c = today.challenge!;
  const tc = themeColor(c.special ? 'special' : c.theme?.key);
  const city = best?.city?.name ? shortCityName(best.city.name) : null;
  const caption = best?.caption?.trim() || null;
  return (
    <View style={styles.todayCard} testID="archive-today">
      <View style={[styles.band, { backgroundColor: tc.tint }]}>
        <ThemeIcon theme={c.theme?.key} special={c.special?.icon} size={16} color={tc.tone} />
        <Text style={[styles.bandText, { color: tc.tone }]} numberOfLines={1}>{themeName(c.theme?.key, { special: c.special })}</Text>
        <View style={[styles.live, { backgroundColor: tc.tone }]}><Text style={styles.liveText} maxFontSizeMultiplier={1.2}>{t('all.liveToday')}</Text></View>
      </View>
      <View style={styles.todayBody}>
        <Text style={styles.todayText}>{c.text}</Text>
        {best?.thumbUrl || best?.photoUrl ? (
          <Image source={{ uri: thumbUrl(best.thumbUrl ?? best.photoUrl) ?? undefined }} style={styles.todayPhoto} contentFit="cover"
                 accessibilityLabel={city ? t('all.answeredPhoto', { city }) : undefined} />
        ) : null}
        {!!city && (
          <Text style={styles.answered} numberOfLines={2}>{caption ? t('all.answered', { city, caption }) : t('all.answeredPhoto', { city })}</Text>
        )}
        {collection !== null && (
          <View style={styles.inCollection} accessible accessibilityLabel={`${collection} ${t('all.collection', { count: collection })}`} testID="archive-collection">
            <View style={styles.inCollectionNum}><Text style={styles.inCollectionNumText} maxFontSizeMultiplier={1.2}>{collection}</Text></View>
            <Text style={styles.inCollectionText}>{t('all.collection', { count: collection })}</Text>
          </View>
        )}
        <Button label={played ? t('all.seeWorld') : t('all.snap')} variant={played ? 'secondary' : 'primary'}
                icon={played ? 'earth-outline' : 'camera-outline'} onPress={onOpen} testID="archive-today-cta" />
      </View>
    </View>
  );
}

/** A past challenge: photo (or the theme colour + icon), tag, date, text, what's there (photos, countries), Played on mine; dashed when not mine. */
function ArchiveCard({ item, signedIn, want, onPress }: { item: DailyArchiveItem; signedIn: boolean; want: 'world' | 'city'; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const c = item.challenge;
  const key = c.special ? 'special' : c.theme?.key;
  const tc = themeColor(key);
  const played = item.myStatus === 'approved';
  const missed = signedIn && !played;
  const photo = item.bestProof?.thumbUrl ?? item.bestProof?.photoUrl ?? item.photos?.[0]?.thumbUrl ?? null;
  const count = want === 'city' ? item.counts.city ?? item.counts.world : item.counts.world;
  const date = new Date(`${c.date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
  // What's there, never what I missed (2026-12-02 critique): "24 photos · 9 countries" (the countries for the world
  // view only); the dashed border alone says it isn't in my collection.
  const countries = want === 'world' ? item.counts.countries ?? 0 : 0;
  const what = count > 0 ? [t('today.proofs', { count }), countries > 1 ? t('today.countries', { count: countries }) : null].filter(Boolean).join(' · ') : t('all.noPhotos');
  return (
    <Tappable style={[styles.card, missed && styles.cardMissed]} onPress={onPress} accessibilityRole="button"
              accessibilityLabel={[date, themeName(c.theme?.key, { special: c.special }), c.text, what, played ? t('all.played') : null].filter(Boolean).join(', ')}
              testID="archive-card">
      <View style={styles.cardMedia}>
        {photo ? <Image source={{ uri: thumbUrl(photo) ?? undefined }} style={StyleSheet.absoluteFill} contentFit="cover" />
          : <View style={[StyleSheet.absoluteFill, styles.noPhoto, { backgroundColor: tc.tint }]}>
              <ThemeIcon theme={c.theme?.key} special={c.special?.icon} size={40} color={tc.tone} />
            </View>}
        <View style={styles.cardTag}><ThemeTag theme={c.theme?.key} special={c.special?.icon} label={themeName(c.theme?.key, { special: c.special })} small /></View>
      </View>
      <View style={styles.cardBody}>
        <Text style={styles.cardDate} numberOfLines={2}>{date}</Text>
        <Text style={styles.cardText} numberOfLines={4}>{c.text}</Text>
        <View style={styles.cardFoot}>
          {(
            <>
              <Text style={styles.cardMuted} numberOfLines={2}>{what}</Text>
              {played && (
                <View style={styles.played}>
                  <Ionicons name="checkmark" size={13} color={colors.localText} />
                  <Text style={styles.playedText} maxFontSizeMultiplier={1.2}>{t('all.played')}</Text>
                </View>
              )}
            </>
          )}
        </View>
      </View>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  flex:             { flex: 1 },
  list:             { paddingHorizontal: Gutter, paddingBottom: Space.xxl, gap: Space.md },
  header:           { gap: Space.lg, marginBottom: Space.xs, marginTop: Space.sm },
  inCollection:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  inCollectionNum:  { minWidth: 32, height: 32, paddingHorizontal: Space.xs, borderRadius: 16, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  inCollectionNumText: { fontSize: 15, fontWeight: '800', color: c.primaryOnTint },
  inCollectionText: { ...Type.caption, fontSize: 14, fontWeight: '700', color: c.text, flex: 1 },
  // By day the peach of highlighted cards with the warm hairline (2026-12-02; was the dark ink, off-white at night);
  // at night the raised surface with the gold hairline (the Passport card).
  collection:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 72, padding: Space.md, borderRadius: Radius.card,
                      backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.ticketLine },
  collectionNight:  { backgroundColor: c.bg3, borderColor: tint(c.gold, 0.55) },
  collectionArrow:  { width: 36, height: 36, borderRadius: 18, backgroundColor: c.ctaTop, alignItems: 'center', justifyContent: 'center' },
  collectionNum:    { width: 48, height: 48, borderRadius: 24, ...ctaSurface(c), borderBottomWidth: 0, alignItems: 'center', justifyContent: 'center' },
  collectionNumText:{ fontSize: 20, fontWeight: '800', color: c.onCtaFill },
  collectionTitle:  { ...Type.label, fontSize: 16, color: c.text },
  collectionSub:    { ...Type.caption, fontSize: 13, color: c.muted },
  chipsScroll:      { marginHorizontal: -Gutter, flexGrow: 0 },
  chips:            { gap: Space.sm, paddingHorizontal: Gutter },
  todayCard:        { borderRadius: Radius.card, backgroundColor: c.bg2, overflow: 'hidden', borderWidth: 1, borderColor: c.line, ...Elevation(c, 'rest') },
  band:             { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  bandText:         { ...Type.caption, fontSize: 14, fontWeight: '800', flex: 1 },
  live:             { borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 2 },
  liveText:         { fontSize: 13, fontWeight: '800', color: '#FFFFFF', textTransform: 'uppercase', letterSpacing: 0.5 },
  todayBody:        { padding: Space.md, gap: Space.md },
  todayText:        { ...Type.title, fontSize: 19, lineHeight: 25, color: c.text },
  todayPhoto:       { width: '100%', aspectRatio: 4 / 3, borderRadius: Radius.card - 6, backgroundColor: c.bg3 },
  answered:         { ...Type.caption, fontSize: 14, color: c.muted },
  // The hint under the title (2026-12-02 critique): beside it, it squeezed and split words at large text.
  weekRow:          { gap: 2, marginTop: Space.sm },
  weekTitle:        { ...Type.label, fontSize: 18, color: c.text },
  weekHint:         { ...Type.caption, fontSize: 13, color: c.muted },
  pair:             { flexDirection: 'row', gap: Space.md },
  card:             { flex: 1, borderRadius: Radius.card, backgroundColor: c.bg2, overflow: 'hidden', borderWidth: 1, borderColor: c.line },
  cardMissed:       { borderStyle: 'dashed', borderWidth: 1.5, borderColor: c.mutedDim },
  cardMedia:        { height: 112, backgroundColor: c.bg3 },
  noPhoto:          { alignItems: 'center', justifyContent: 'center' },
  cardTag:          { position: 'absolute', left: Space.sm, top: Space.sm, right: Space.sm },
  cardBody:         { padding: Space.md, gap: Space.xs, flex: 1 },
  cardDate:         { ...Type.caption, fontSize: 13, color: c.muted },
  cardText:         { ...Type.label, fontSize: 15, lineHeight: 20, color: c.text, flex: 1 },
  cardFoot:         { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.xs, marginTop: Space.xs, minHeight: 24 },
  cardMuted:        { ...Type.caption, fontSize: 13, color: c.muted, flexShrink: 1 },
  played:           { flexDirection: 'row', alignItems: 'center', gap: 3, backgroundColor: c.localBg, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 2 },
  playedText:       { fontSize: 13, fontWeight: '800', color: c.localText },
  loading:          { marginVertical: Space.xl },
});
