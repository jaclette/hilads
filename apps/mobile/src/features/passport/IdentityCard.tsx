import { useRef, type RefObject } from 'react';
import { Platform, Pressable, Text, View, StyleSheet, type ViewInstance } from 'react-native';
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

/**
 * The Passport's identity card (2026-12-01 redesign). By day (2026-12-02): the peach of highlighted cards
 * (primaryTint, the Local Twist card) with the warm hairline, dark ink, the stats on the lighter cream; the dark
 * brown clashed with the cream page. At night (and on the seasonal palette, a dark one): the raised surface
 * with a gold hairline, so it still reads as a card on the dark ground.
 * "HILADS PASSPORT" and Share, the photo, @username, "Local of <city>", "Since <month year>",
 * photos / likes / cities, then one decorative machine-readable line (hidden from screen readers).
 */
export function IdentityCard({ name, photo, local, cityName, country, since, early = null, guessedIt = null, stats, mrz, onShare, onPhoto, compact = false }: {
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
  /** The decorative line's username and city (raw); no line when either can't be written in Latin capitals. */
  mrz: { username: string | null; city: string | null };
  onShare: () => void;
  /** My uploaded photo, full screen (the full card's photo only; no photo: not a button). */
  onPhoto?: (returnTo: RefObject<ViewInstance | null>) => void;
  /** Progress and Mine (2026-12-02 critique): a slim strip (photo, handle, city, Share) so the tab starts in view; Stamps keeps the full card. */
  compact?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const ink = cardInk(colors, mode);
  const line = mrzLine(mrz.username, mrz.city);
  const photoRef = useRef<ViewInstance>(null);
  if (compact) {
    return (
      <View style={[styles.card, styles.strip, mode === 'dark' ? styles.cardNight : styles.cardDay]}>
        <Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={AvatarSize.md} ring />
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
        <Tappable onPress={onShare} style={styles.share} hitSlop={6} accessibilityRole="button" accessibilityLabel={t('passport.share')} testID="passport-share">
          <CtaFill />
          <Ionicons name="share-social-outline" size={16} color={colors.onCtaFill} />
          <Text style={styles.shareText} maxFontSizeMultiplier={1.3}>{t('passport.shareShort')}</Text>
        </Tappable>
      </View>
      <View style={styles.who}>
        {/* A seasonal event's live day: the passport photo wears the hat. */}
        {photo && onPhoto ? (
          <Pressable ref={photoRef} onPress={() => onPhoto(photoRef)} accessibilityRole="imagebutton"
                     accessibilityLabel={t('photoViewer.open', { ns: 'common', name })} testID="passport-avatar">
            <Avatar uri={thumbUrl(photo)} name={name} size={AvatarSize.lg} ring /><LogoHat logoSize={AvatarSize.lg} />
          </Pressable>
        ) : <View><Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={AvatarSize.lg} ring /><LogoHat logoSize={AvatarSize.lg} /></View>}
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
              <Text style={[styles.statN, { color: ink.text }]} maxFontSizeMultiplier={1.4}>{n ?? '–'}</Text>
              <Text style={[styles.statLabel, { color: ink.muted }]} numberOfLines={1} maxFontSizeMultiplier={1.4}>{t(`passportStats.${k}`, { count: n ?? 0 })}</Text>
            </View>
          ))}
        </View>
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
  stat:      { flex: 1, alignItems: 'center', paddingVertical: Space.sm, borderRadius: Radius.card, gap: 2 },
  statN:     { ...Type.title },
  statLabel: { ...Type.caption },
  mrzClip:   { overflow: 'hidden' },
  // A fixed width wider than any card: the line never wraps, the card's edge cuts it.
  mrz:       { fontFamily: MONO, fontSize: 12, letterSpacing: 1.2, width: 1200 },
});
