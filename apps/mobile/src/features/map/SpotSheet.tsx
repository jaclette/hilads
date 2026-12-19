import { Text, TouchableOpacity, View, StyleSheet } from 'react-native';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { themeName } from '@/features/daily/themes';
import { compactPrice, distance } from '@/features/today/format';
import { ThemeIcon } from '@/ui/ThemeIcon';
import type { Spot } from '@/api/spots';
import { Button, Chip, IconButton } from '@/ui';
import { CommentButton } from '@/features/daily/CommentButton';
import { shortCityName } from '@/i18n/cityName';
import { PhotoCredit } from './PhotoCredit';
import { PickBadge } from './PickBadge';
import { useSwipeDown } from '@/ui/useSwipeDown';
import { mediumUrl } from '@/lib/imageThumb';

/**
 * The selected spot's card at the bottom of the map (map.html): photo, name,
 * theme, distance, price paid, "Validated by a local", proofs and votes, the
 * cover caption, then Open spot, Directions and Share (SPEC 9.14).
 */
export function SpotSheet({ spot, distanceM, onOpen, onShare, onClose }: {
  spot: Spot; distanceM: number | null; onOpen: () => void; onShare: () => void; onClose: () => void;
}) {
  // Closes like every sheet: the grabber, a swipe down, Android back (the map's useBackClose).
  const swipe = useSwipeDown(onClose, { capture: true });
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const theme = spot.themes[0] ?? null;
  const price = spot.priceRange
    ? (spot.priceRange.min === spot.priceRange.max
        ? compactPrice(spot.priceRange.min, spot.priceRange.currency, i18n.language)
        : `${compactPrice(spot.priceRange.min, spot.priceRange.currency, i18n.language)}–${compactPrice(spot.priceRange.max, spot.priceRange.currency, i18n.language)}`)
    : null;

  // The cover is the pick's own photo (no player's photo has taken its place): "Picked by Hilads" and its credit.
  const pickCover = !!spot.pick && !spot.cover.by;

  return (
    <View style={styles.sheet} accessibilityLabel={t('map.selected', { name: spot.name })} testID="spot-sheet" {...swipe}>
      <TouchableOpacity style={styles.grabZone} onPress={onClose} accessibilityRole="button" accessibilityLabel={t('map.closeSpot')}>
        <View style={styles.grabber} />
      </TouchableOpacity>
      <TouchableOpacity style={styles.top} onPress={onOpen} activeOpacity={0.85} accessibilityRole="button">
        {spot.cover.thumbUrl || spot.cover.photoUrl
          ? <Image source={{ uri: mediumUrl(spot.cover.photoUrl ?? spot.cover.thumbUrl) }} style={styles.photo} contentFit="cover" />
          : (
            // No photo (a pick can have none): a calm Hilads ground with the pick's star, never a broken image.
            <View style={[styles.photo, styles.noPhoto]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
              <Ionicons name={spot.pick ? 'star' : 'image-outline'} size={28} color={spot.pick ? colors.gold : colors.muted} />
            </View>
          )}
        <View style={styles.info}>
          <Text style={styles.name} numberOfLines={2}>{spot.name}</Text>
          <View style={styles.line}>
            {theme && (
              <View style={styles.inline}>
                <ThemeIcon theme={theme} size={14} color={colors.muted} />
                <Text style={styles.meta}>{themeName(theme)}</Text>
              </View>
            )}
            {distanceM !== null && <Text style={styles.meta}>{distance(distanceM, i18n.language)}</Text>}
          </View>
          {price && <Text style={styles.meta}>{t('map.pricePaid', { price })}</Text>}
          {!!spot.pioneerCity && <Chip icon="flag" label={t('represent.spotOne', { city: shortCityName(spot.pioneerCity) })} style={styles.pioneer} />}
          {/* A Hilads pick: its badge where a player's spot says "Validated by a local". */}
          {!!spot.pick && <PickBadge />}
          {spot.validatedByLocal && (
            <View style={styles.badge}>
              <Ionicons name="checkmark-circle-outline" size={14} color={colors.localText} />
              <Text style={styles.badgeText}>{t('map.validated')}</Text>
            </View>
          )}
          {/* A pick alone has no answers to count. */}
          {/* No zero counts: the likes only once there are some. */}
          {spot.proofCount > 0 && <Text style={styles.meta}>{[t('map.proofs', { count: spot.proofCount }), spot.votes > 0 ? t('today.votes', { count: spot.votes }) : null].filter(Boolean).join(' · ')}</Text>}
        </View>
      </TouchableOpacity>
      {!!spot.cover.caption && <Text style={styles.caption} numberOfLines={2}>“{spot.cover.caption}”</Text>}
      {/* The photo's credit, then its comments ("Comment", "3 comments": the bare bubble said nothing) and share. */}
      <View style={styles.social}>
        {/* A pick: one line; its photo's full attribution (author, licence, source) is under the photo on the spot screen. */}
        {pickCover
          ? <Text style={[styles.pickedBy, styles.socialCredit]} numberOfLines={1}>{t('pick.pickedBy', { ns: 'common' })}</Text>
          : <PhotoCredit by={spot.cover.by} credit={spot.cover.credit} style={[styles.credit, styles.socialCredit]} />}
        {!!spot.cover.proofId && <CommentButton target={{ proofId: spot.cover.proofId, thumbUrl: spot.cover.thumbUrl ?? spot.cover.photoUrl }} variant="pill" />}
        <IconButton icon="share-social-outline" label={t('share.title')} onPress={onShare} style={styles.share} />
      </View>
    </View>
  );
}

/**
 * The selected spot's actions (Play here today, Open spot, Directions), pinned at the bottom of the map sheet,
 * under its card: always in view, even when a long card scrolls (owner, 2026-12-19).
 */
export function SpotActions({ onOpen, onDirections, onPlayToday }: {
  onOpen: () => void; onDirections: () => void;
  /** The spot fits today's theme and I haven't played: "Play here today" (the camera). */
  onPlayToday?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  return (
    <View style={styles.footer}>
      {onPlayToday && <Button icon="camera-outline" label={t('map.playHere')} onPress={onPlayToday} testID="spot-play-today" />}
      <View style={styles.actions}>
        <Button variant={onPlayToday ? 'secondary' : 'primary'} label={t('map.openSpot')} onPress={onOpen} style={styles.btn} testID="spot-open" />
        <Button variant="secondary" icon="navigate-outline" label={t('map.directions')} onPress={onDirections} style={styles.btn} />
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  sheet:        { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line, borderRadius: Radius.sheet, paddingHorizontal: Space.lg, paddingBottom: Space.lg, gap: Space.md },
  grabZone:     { alignItems: 'center', paddingTop: Space.md, paddingBottom: Space.xxs },
  grabber:      { width: 36, height: 4, borderRadius: Radius.full, backgroundColor: c.line },
  top:          { flexDirection: 'row', gap: Space.md },
  photo:        { width: 92, height: 92, borderRadius: 14, backgroundColor: c.primaryTint },
  info:         { flex: 1, gap: Space.xs },
  name:         { fontSize: FontSizes.md, fontWeight: '800', color: c.text },
  line:         { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', columnGap: Space.md },
  inline:       { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  meta:         { fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  badge:        { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.xs, borderRadius: Radius.full, backgroundColor: c.localBg },
  badgeText:    { fontSize: FontSizes.tiny, fontWeight: '700', color: c.localText },
  caption:      { fontSize: FontSizes.sm, fontStyle: 'italic', color: c.text },
  credit:       { marginTop: 0 },
  noPhoto:      { alignItems: 'center', justifyContent: 'center', backgroundColor: c.goldTint },
  pickedBy:     { fontSize: FontSizes.xs, lineHeight: 17, fontWeight: '600', color: c.muted },
  actions:      { flexDirection: 'row', gap: Space.md },
  footer:       { gap: Space.md, paddingHorizontal: Space.lg, paddingTop: Space.md, paddingBottom: Space.md, backgroundColor: c.bg2,
                  borderTopWidth: 1, borderTopColor: c.line },
  social:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  socialCredit: { flex: 1 },
  btn:          { flex: 1 },
  share:        { alignSelf: 'center' },
  pioneer:      { alignSelf: 'flex-start' },
});
