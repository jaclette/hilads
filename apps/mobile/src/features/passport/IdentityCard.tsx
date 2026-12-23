import { useEffect } from 'react';
import { Platform, Pressable, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors, type ThemeName } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, AvatarSize, CityFlag, Tappable } from '@/ui';
import { tint } from '@/ui/joy';
import { LogoHat } from '@/features/event/SeasonalArt';
import { thumbUrl } from '@/lib/imageThumb';
import { breakableHandle } from '@/lib/handleBreak';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import Animated, { FadeOut, ZoomIn } from 'react-native-reanimated';

/**
 * The Passport's identity card (2026-12-01 redesign). By day (2026-12-02): the peach of highlighted cards
 * (primaryTint, the Local Twist card) with the warm hairline, dark ink, the stats on the lighter cream; the dark
 * brown clashed with the cream page. At night (and on the seasonal palette, a dark one): the raised surface
 * with a gold hairline, so it still reads as a card on the dark ground.
 * "HILADS PASSPORT" and Share, the photo, @username, "Local of <city>", "Since <month year>",
 * photos / likes / cities, then one decorative machine-readable line (hidden from screen readers).
 */
export function IdentityCard({ name, photo, local, cityName, country, since, early = null, guessedIt = null, stats, friends = null, mrz, onShare, onEdit, completeMark = false, onCompleteShown, compact = false }: {
  name: string;
  photo: string | null;
  local: boolean;
  cityName: string | null;
  country: string | null;
  /** "March 2026" (formatted). */
  since: string | null;
  /** "Early player · joined before {season}": the first real season's name, else null (no points, a mark only). */
  early?: string | null;
  /** "Guessed it · {season}" (2026-12-10): my teaser guess was the answer. */
  guessedIt?: string | null;
  stats: { photos: number | null; likes: number | null; cities: number | null } | null;
  /** The fourth tile (2026-12-23): my friends, "+N" while requests wait; it opens the Friends screen. */
  friends?: { n: number | null; pending: number; onPress: () => void } | null;
  /** The decorative line's username and city (raw); no line when either can't be written in Latin capitals. */
  mrz: { username: string | null; city: string | null };
  onShare: () => void;
  /** The Profile edit screen (2026-12-19): the photo and the Edit button; `from` says which (analytics). */
  onEdit: (from: 'avatar' | 'button') => void;
  /** "Passport complete": once, the first time the photo and the bio are both there (a mark only, no points). */
  completeMark?: boolean;
  onCompleteShown?: () => void;
  /** Progress and Mine (2026-12-02 critique): a slim strip (photo, handle, city, Share) so the tab starts in view; Stamps keeps the full card. */
  compact?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const ink = cardInk(colors, mode);
  const line = mrzLine(mrz.username, mrz.city);
  // The mark shows for a moment, then is remembered as shown.
  useEffect(() => {
    if (!completeMark) return;
    const id = setTimeout(() => onCompleteShown?.(), 4000);
    return () => clearTimeout(id);
  }, [completeMark]); // eslint-disable-line react-hooks/exhaustive-deps
  // No photo: the camera badge says the photo is the thing to add (as on the Profile edit screen).
  const camera = (size: number) => !photo && (
    <View style={[styles.camBadge, { width: size, height: size, borderRadius: size / 2, borderColor: mode === 'dark' ? colors.bg3 : colors.primaryTint }]}>
      <Ionicons name="camera" size={Math.round(size * 0.5)} color={colors.onCtaFill} />
    </View>
  );
  if (compact) {
    return (
      <View style={[styles.card, styles.strip, mode === 'dark' ? styles.cardNight : styles.cardDay]}>
        <Pressable onPress={() => onEdit('avatar')} accessibilityRole="button" accessibilityLabel={t('passport.editA11y')} hitSlop={4}>
          <Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={AvatarSize.md} ring />
          {camera(20)}
        </Pressable>
        <View style={styles.whoBody}>
          <Text style={[styles.stripName, { color: ink.text }]} numberOfLines={1} accessibilityLabel={name}>{name}</Text>
          {!!cityName && (
            <View style={styles.cityRow}>
              {country ? <CityFlag country={country} size={14} /> : <Ionicons name="location-outline" size={14} color={ink.muted} />}
              <Text style={[styles.city, { color: ink.text }]} numberOfLines={1}>{t(local ? 'passport.localOf' : 'passport.exploring', { city: cityName })}</Text>
            </View>
          )}
        </View>
        <Tappable onPress={onShare} style={styles.shareIcon} hitSlop={4} accessibilityRole="button" accessibilityLabel={t('passport.share')} testID="passport-share">
          <CtaFill />
          <Ionicons name="share-social-outline" size={18} color={colors.onCtaFill} />
        </Tappable>
      </View>
    );
  }
  // Likes only once there are some: "0 likes" read as a headline failure (2026-12-02 critique).
  const cells = stats ? ([['photos', stats.photos], ['likes', stats.likes], ['cities', stats.cities]] as const).filter(([k, n]) => k !== 'likes' || (n ?? 0) > 0) : [];
  return (
    <View style={[styles.card, mode === 'dark' ? styles.cardNight : styles.cardDay]}>
      <View style={styles.top}>
        <Text style={[styles.kicker, { color: mode === 'dark' ? colors.gold : colors.primaryOnTint }]} maxFontSizeMultiplier={1.3}>{t('passport.cardTitle')}</Text>
        <Tappable onPress={() => onEdit('button')} style={[styles.edit, { borderColor: mode === 'dark' ? colors.gold : colors.primaryOnTint }]} hitSlop={6}
                  accessibilityRole="button" accessibilityLabel={t('passport.editA11y')} testID="passport-edit">
          <Ionicons name="pencil" size={14} color={mode === 'dark' ? colors.gold : colors.primaryOnTint} />
          <Text style={[styles.editText, { color: mode === 'dark' ? colors.gold : colors.primaryOnTint }]} maxFontSizeMultiplier={1.3}>{t('passport.edit')}</Text>
        </Tappable>
        <Tappable onPress={onShare} style={styles.share} hitSlop={6} accessibilityRole="button" accessibilityLabel={t('passport.share')} testID="passport-share">
          <CtaFill />
          <Ionicons name="share-social-outline" size={16} color={colors.onCtaFill} />
          <Text style={styles.shareText} maxFontSizeMultiplier={1.3}>{t('passport.shareShort')}</Text>
        </Tappable>
      </View>
      <View style={styles.who}>
        {/* A seasonal event's live day: the passport photo wears the hat. */}
        {/* The photo opens the Profile edit screen (2026-12-19; it used to open the photo full screen). */}
        <Pressable onPress={() => onEdit('avatar')} accessibilityRole="button" accessibilityLabel={t('passport.editA11y')} testID="passport-avatar">
          <Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={AvatarSize.lg} ring /><LogoHat logoSize={AvatarSize.lg} />
          {camera(26)}
        </Pressable>
        <View style={styles.whoBody}>
          {/* The handle wraps at its own . _ - (never cut, never split mid-word), on two lines at most. */}
          <Text style={[styles.name, { color: ink.text }]} numberOfLines={2} accessibilityLabel={name}>{breakableHandle(name)}</Text>
          {!!cityName && (
            <View style={styles.cityRow}>
              {country ? <CityFlag country={country} size={14} /> : <Ionicons name="location-outline" size={14} color={ink.muted} />}
              <Text style={[styles.city, { color: ink.text }]} numberOfLines={2}>
                {t(local ? 'passport.localOf' : 'passport.exploring', { city: cityName })}
              </Text>
            </View>
          )}
          {!!since && <Text style={[styles.since, { color: ink.muted }]} numberOfLines={1}>{t('passport.sinceDate', { date: since })}</Text>}
        </View>
      </View>
      {!!early && (
        <View style={[styles.early, { backgroundColor: mode === 'dark' ? tint(colors.gold, 0.14) : colors.bg }]} testID="passport-early">
          <Ionicons name="sparkles" size={14} color={mode === 'dark' ? colors.gold : colors.primaryOnTint} />
          <Text style={[styles.earlyText, { color: ink.text }]} numberOfLines={2}>{t('passport.earlyPlayer', { season: early })}</Text>
        </View>
      )}
      {!!guessedIt && (
        <View style={[styles.early, { backgroundColor: mode === 'dark' ? tint(colors.gold, 0.14) : colors.bg }]} testID="passport-guessed">
          <Ionicons name="checkmark-circle" size={14} color={mode === 'dark' ? colors.gold : colors.primaryOnTint} />
          <Text style={[styles.earlyText, { color: ink.text }]} numberOfLines={2}>{t('passport.guessedIt', { season: guessedIt })}</Text>
        </View>
      )}
      {stats && (
        <View style={styles.stats}>
          {cells.map(([k, n]) => (
            <View key={k} style={[styles.stat, { backgroundColor: mode === 'dark' ? tint(ink.hex, 0.08) : colors.bg }]} accessible
                  accessibilityLabel={`${n ?? 0} ${t(`passportStats.${k}`, { count: n ?? 0 })}`}>
              <Text style={[styles.statN, { color: ink.text }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} maxFontSizeMultiplier={1.4}>{n ?? '–'}</Text>
              <Text style={[styles.statLabel, { color: ink.muted }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.75} maxFontSizeMultiplier={1.4}>{t(`passportStats.${k}`, { count: n ?? 0 })}</Text>
            </View>
          ))}
          {friends && (
            <Tappable onPress={friends.onPress} style={[styles.stat, { backgroundColor: mode === 'dark' ? tint(ink.hex, 0.08) : colors.bg }]} accessibilityRole="button"
                      accessibilityLabel={`${friends.n ?? 0} ${t('passportStats.friends', { count: friends.n ?? 0 })}${friends.pending ? `, +${friends.pending}` : ''}`} testID="passport-friends-tile">
              <View style={styles.statTop}>
                <Text style={[styles.statN, { color: ink.text, flexShrink: 1 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} maxFontSizeMultiplier={1.4}>{friends.n ?? '–'}</Text>
                {friends.pending > 0 && (
                  <Text style={[styles.statPlus, { color: colors.onCta, backgroundColor: colors.cta }]} maxFontSizeMultiplier={1.2}>+{friends.pending}</Text>
                )}
              </View>
              <Text style={[styles.statLabel, { color: ink.muted }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.75} maxFontSizeMultiplier={1.4}>{t('passportStats.friends', { count: friends.n ?? 0 })}</Text>
            </Tappable>
          )}
        </View>
      )}
      {completeMark && (
        <Animated.View entering={ZoomIn.springify().damping(12)} exiting={FadeOut.duration(400)} pointerEvents="none"
                       style={[styles.complete, { borderColor: mode === 'dark' ? colors.gold : colors.primaryOnTint }]}
                       accessibilityLiveRegion="polite" accessibilityRole="text" testID="passport-complete">
          <Ionicons name="checkmark-circle" size={16} color={mode === 'dark' ? colors.gold : colors.primaryOnTint} />
          <Text style={[styles.completeText, { color: mode === 'dark' ? colors.gold : colors.primaryOnTint }]} maxFontSizeMultiplier={1.3}>{t('completion.done')}</Text>
        </Animated.View>
      )}
      {/* Decoration only: one line, never wrapping, cut at the card's edge; hidden from screen readers. */}
      {line && (
        <View style={styles.mrzClip} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <Text style={[styles.mrz, { color: mode === 'dark' ? ink.muted : tint(colors.primaryOnTint, 0.72) }]} numberOfLines={1} allowFontScaling={false}>{line}</Text>
        </View>
      )}
    </View>
  );
}

/** The card's text colours: the dark ink and the muted tone on the peach by day (muted 5:1 on it), the night text at night. */
function cardInk(c: ThemeColors, mode: ThemeName) {
  if (mode === 'dark') return { hex: c.text, text: c.text, muted: tint(c.text, 0.74) };
  return { hex: c.text, text: c.text, muted: c.muted };
}

/**
 * "HILADS<<JACLETTE<<SAIGON<<<<…": the username and the city in Latin capitals, accents dropped
 * (Hồ Chí Minh → HO<CHI<MINH), anything else (spaces, dots, dashes) as "<". Null when either has a
 * letter that isn't Latin (Cyrillic, Thai, CJK…) or is missing: then no line at all.
 */
export function mrzLine(username: string | null, city: string | null): string | null {
  const latin = (s: string | null) => {
    if (!s) return null;
    const a = s.normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[đĐ]/g, 'D').replace(/[øØ]/g, 'O').replace(/[ßẞ]/g, 'SS')
      .replace(/[łŁ]/g, 'L').replace(/[æÆ]/g, 'AE').toUpperCase();
    if (/[^A-Z0-9 ._\-'’]/.test(a)) return null;
    const out = a.replace(/[^A-Z0-9]+/g, '<').replace(/^<+|<+$/g, '');
    return out || null;
  };
  const u = latin(username);
  const c = latin(city);
  if (!u || !c) return null;
  return `HILADS<<${u}<<${c}`.padEnd(88, '<');
}

const MONO = Platform.select({ ios: 'Menlo', default: 'monospace' });

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { padding: Space.lg, gap: Space.md, borderRadius: Radius.hero, overflow: 'hidden' },
  cardDay:   { backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.ticketLine },
  // At night the card is the raised surface with a gold hairline: a passport cover's foil edge.
  cardNight: { backgroundColor: c.bg3, borderWidth: 1.5, borderColor: tint(c.gold, 0.55) },
  top:       { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm },
  kicker:    { ...Type.caption, fontSize: 12, fontWeight: '800', letterSpacing: 1.6, flexShrink: 1 },
  share:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 36, paddingHorizontal: Space.md, borderRadius: Radius.full, ...ctaSurface(c), borderBottomWidth: 2 },
  shareText: { ...Type.caption, fontWeight: '800', color: c.onCtaFill },
  edit:      { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 36, paddingHorizontal: Space.md, borderRadius: Radius.full,
               borderWidth: 1.5, backgroundColor: c.bg2, marginLeft: 'auto' },
  editText:  { ...Type.caption, fontWeight: '800' },
  camBadge:  { position: 'absolute', right: -4, bottom: -4, backgroundColor: c.ctaTop, borderWidth: 2, alignItems: 'center', justifyContent: 'center' },
  // "Passport complete": an ink stamp, tilted like the city stamps.
  complete:  { position: 'absolute', top: Space.lg + 40, right: Space.lg, flexDirection: 'row', alignItems: 'center', gap: Space.xs,
               paddingHorizontal: Space.md, paddingVertical: Space.xs, borderWidth: 2.5, borderRadius: Radius.card,
               backgroundColor: c.bg2, transform: [{ rotate: '-8deg' }] },
  completeText: { ...Type.caption, fontWeight: '900', letterSpacing: 1, textTransform: 'uppercase' },
  who:       { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  whoBody:   { flex: 1, gap: Space.xxs, minWidth: 0 },
  name:      { ...Type.title },
  strip:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingVertical: Space.sm, paddingHorizontal: Space.md, borderRadius: Radius.card },
  stripName: { ...Type.label },
  shareIcon: { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center', ...ctaSurface(c), borderBottomWidth: 2 },
  cityRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  city:      { ...Type.caption, fontWeight: '600', flexShrink: 1 },
  since:     { ...Type.caption, fontWeight: '500' },
  early:     { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', gap: Space.xs, paddingVertical: Space.xs, paddingHorizontal: Space.sm, borderRadius: Radius.full, maxWidth: '100%' },
  earlyText: { ...Type.caption, fontWeight: '700', flexShrink: 1 },
  stats:     { flexDirection: 'row', gap: Space.sm },
  stat:      { flex: 1, minWidth: 0, alignItems: 'center', paddingVertical: Space.sm, paddingHorizontal: 2, borderRadius: Radius.card, gap: 2 },
  statTop:   { flexDirection: 'row', alignItems: 'center', gap: 3, maxWidth: '100%' },
  statPlus:  { fontSize: 11, lineHeight: 15, fontWeight: '800', paddingHorizontal: 5, borderRadius: 8, overflow: 'hidden' },
  statN:     { ...Type.title },
  statLabel: { ...Type.caption },
  mrzClip:   { overflow: 'hidden' },
  // A fixed width wider than any card: the line never wraps, the card's edge cuts it.
  mrz:       { fontFamily: MONO, fontSize: 12, letterSpacing: 1.2, width: 1200 },
});
