import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, Modal, Pressable, Text, TouchableOpacity, View, StyleSheet, useWindowDimensions } from 'react-native';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Spacing, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { TranslateLink } from '@/features/chat/TranslateLink';
import { HoldText, useTextMenu } from '@/features/chat/TextMenu';
import { shortCityName } from '@/i18n/cityName';
import { openDirections } from '@/lib/directions';
import { fetchSpot, type SpotDetail, type SpotPhoto } from '@/api/spots';
import { themeName } from '@/features/daily/themes';
import { compactPrice } from '@/features/today/format';
import { Button, Chip, CityName, IconButton, Photo, ScreenHeader, SectionTitle } from '@/ui';
import { ShareSheet } from '@/features/share/ShareSheet';
import { spotShare, type ShareContent } from '@/features/share/content';
import { PhotoCredit } from '@/features/map/PhotoCredit';
import { GoodToKnow, PickBadge } from '@/features/map/PickBadge';
import { mediumUrl } from '@/lib/imageThumb';

/**
 * A spot (SPEC 9.5): its proofs' photos, themes, price range paid, proof
 * count, votes, "validated by a local", dish tags, its city ranking ("Top voted
 * this week in Saigon"), the latest captions, Directions and "See on the map".
 * Readable without an account. Photos carry a date, never a time of day.
 */
export default function SpotScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { id } = useLocalSearchParams<{ id: string }>();
  const { account, identity } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const { width } = useWindowDimensions();
  const [data, setData]       = useState<SpotDetail | null>(null);
  const [photos, setPhotos]   = useState<SpotPhoto[]>([]);
  const [next, setNext]       = useState<number | null>(null);
  const [failed, setFailed]   = useState(false);
  const [viewing, setViewing] = useState<SpotPhoto | null>(null);
  const [share, setShare]     = useState<ShareContent | null>(null);

  useEffect(() => {
    let alive = true;
    fetchSpot(String(id), 0, guestId)
      .then(d => { if (!alive) return; setData(d); setPhotos(d.photos.items); setNext(d.photos.nextOffset); })
      .catch(() => { if (alive) setFailed(true); });
    return () => { alive = false; };
  }, [id, guestId]);

  const more = useCallback(() => {
    if (next === null || !data) return;
    const offset = next;
    setNext(null);
    fetchSpot(data.spot.id, offset, guestId)
      .then(d => { setPhotos(p => [...p, ...d.photos.items]); setNext(d.photos.nextOffset); })
      .catch(() => setNext(offset));
  }, [next, data, guestId]);

  const nav = <ScreenHeader compact title={data?.spot.name ?? ''} testID="spot-screen" />;

  if (failed) {
    return <SafeAreaView style={styles.container} edges={['top']}>{nav}<View style={styles.center}><Text style={styles.muted}>{t('spot.notFound')}</Text></View></SafeAreaView>;
  }
  if (!data) {
    return <SafeAreaView style={styles.container} edges={['top']}>{nav}<View style={styles.center}><ActivityIndicator color={colors.primary} /></View></SafeAreaView>;
  }

  const { spot, ranking, captions } = data;
  const cityName = ranking?.cityName ? shortCityName(ranking.cityName) : spot.city?.name ? shortCityName(spot.city.name) : '';
  const rankLine = ranking?.week === 1 ? t('spot.rankWeekFirst', { city: cityName })
    : ranking?.week ? t('spot.rankWeek', { rank: ranking.week, city: cityName })
    : ranking?.alltime === 1 ? t('spot.rankAlltimeFirst', { city: cityName })
    : ranking?.alltime ? t('spot.rankAlltime', { rank: ranking.alltime, city: cityName })
    : null;
  const price = spot.priceRange
    ? [spot.priceRange.min, spot.priceRange.max].filter((v, i, a) => a.indexOf(v) === i)
        .map(v => compactPrice(v, spot.priceRange!.currency, i18n.language)).join('–')
    : null;
  const tile = (width - Spacing.md * 2 - 8 * 2) / 3;

  const header = (
    <View style={styles.header}>
      {!!spot.cover.photoUrl && (
        <View>
          <Image source={{ uri: mediumUrl(spot.cover.photoUrl) }} style={styles.cover} contentFit="cover" />
          {/* A player's photo: "Photo by @user" on it. A Hilads pick's photo: its full attribution (author, licence, source)
              under it, every word readable (the map card only says "Picked by Hilads"). */}
          {!spot.cover.credit && <PhotoCredit by={spot.cover.by} overlay style={styles.coverCredit} />}
        </View>
      )}
      {!!spot.cover.photoUrl && !!spot.cover.credit && <PhotoCredit by={null} credit={spot.cover.credit} style={styles.coverCreditFull} />}
      <Text style={styles.name}>{spot.name}</Text>
      {!!spot.city?.name && <CityName name={spot.city.name} country={spot.city.country} style={styles.muted} />}
      {rankLine && (
        <View style={styles.rank}>
          <Ionicons name="trophy-outline" size={16} color={colors.primaryOnTint} />
          <Text style={styles.rankText}>{rankLine}</Text>
        </View>
      )}
      {!!spot.pick && <PickBadge />}
      <View style={styles.chips}>
        {spot.themes.map(k => <Chip key={k} theme={k} label={themeName(k)} />)}
        {!!spot.pioneerCity && <Chip icon="flag" label={t('represent.spotOne', { city: shortCityName(spot.pioneerCity) })} />}
        {spot.validatedByLocal && <Chip tone="local" icon="checkmark-circle-outline" label={t('map.validated')} />}
      </View>
      {/* A pick alone has no answers to count. */}
      {(spot.proofCount > 0 || !!price) && (
        <Text style={styles.stats}>
          {[spot.proofCount > 0 ? `${t('map.proofs', { count: spot.proofCount })} · ${t('today.votes', { count: spot.votes })}` : null,
            price ? t('map.pricePaid', { price }) : null].filter(Boolean).join(' · ')}
        </Text>
      )}
      <GoodToKnow note={spot.pick?.note} />
      {spot.tags.length > 0 && (
        <View style={styles.chips}>
          {spot.tags.map(tag => <Chip key={tag} variant="outline" label={tag} />)}
        </View>
      )}
      <View style={styles.actions}>
        <Button icon="navigate-outline" label={t('map.directions')} onPress={() => openDirections(spot.lat, spot.lng)} style={styles.btn} />
        <Button variant="secondary" icon="map-outline" label={t('spot.seeOnMap')} onPress={() => router.navigate(`/(tabs)/map?spot=${spot.id}&source=spot` as never)} style={styles.btn} />
        <IconButton icon="share-social-outline" label={t('share.title')} onPress={() => setShare(spotShare(spot))} style={styles.share} />
      </View>
      {captions.length > 0 && (
        <View style={styles.captions}>
          <SectionTitle title={t('spot.captions')} style={styles.section} />
          {captions.map((c, i) => (
            <Text key={i} style={styles.caption}>“{c.text}”{c.username ? <Text style={styles.muted}>  @{c.username}</Text> : null}</Text>
          ))}
        </View>
      )}
      <SectionTitle title={t('spot.photos')} style={styles.section} />
    </View>
  );

  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      {nav}
      <FlatList
        data={photos}
        keyExtractor={p => p.id}
        numColumns={3}
        ListHeaderComponent={header}
        columnWrapperStyle={styles.row}
        contentContainerStyle={styles.list}
        onEndReached={more}
        onEndReachedThreshold={0.5}
        renderItem={({ item }) => (
          <TouchableOpacity onPress={() => setViewing(item)} accessibilityRole="button" accessibilityLabel={item.caption ?? item.user.username ?? ''}>
            <Photo thumb={item.thumbUrl} full={item.photoUrl} style={[styles.tile, { width: tile, height: tile }]} contentFit="cover" />
          </TouchableOpacity>
        )}
      />
      <PhotoViewer photo={viewing} onClose={() => setViewing(null)} />
      <ShareSheet content={share} source="spot_screen" onClose={() => setShare(null)} />
    </SafeAreaView>
  );
}

/** Full-screen photo with its author, caption, price and date. */
function PhotoViewer({ photo, onClose }: { photo: SpotPhoto | null; onClose: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('daily');
  const { t: tc } = useTranslation('common');
  const insets = useSafeAreaInsets();
  const { account } = useApp();
  // Long-press on the caption: Translate + Copy (2026-12-21); a tap on it no longer closes the viewer.
  const menu = useTextMenu('spot');
  if (!photo) return null;
  const date = photo.date
    ? new Date(`${photo.date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
    : null;
  return (
    <Modal visible transparent animationType="fade" onRequestClose={onClose}>
      <Pressable style={styles.viewer} onPress={onClose} accessibilityRole="button" accessibilityLabel={t('map.closeSpot')}>
        <Image source={{ uri: mediumUrl(photo.photoUrl) }} style={styles.viewerImage} contentFit="contain" />
        {menu.sheet}
        <View style={[styles.viewerInfo, { paddingBottom: insets.bottom + 16 }]}>
          {/* A Hilads pick's photo: its credit, never votes. */}
          <Text style={styles.viewerUser}>
            {photo.pick ? tc('pick.credit', { credit: photo.credit ?? 'Hilads' })
              : `@${photo.user.username ?? photo.user.displayName ?? ''}${photo.isLocal ? ` · ${t('spot.local')}` : ''}`}
          </Text>
          {!!photo.caption && <HoldText onHold={() => menu.open(photo.caption, 'caption')}><Text style={styles.viewerCaption}>{photo.caption}</Text></HoldText>}
          {!photo.pick && <TranslateLink text={photo.caption} mine={!!account && photo.user.id === account.id} place="caption" ink style={styles.viewerTranslate} />}
          <Text style={styles.viewerMeta}>
            {[photo.pick ? null : date, photo.price ? compactPrice(photo.price.amount, photo.price.currency, i18n.language) : null,
              photo.pick ? null : t('today.votes', { count: photo.voteCount })].filter(Boolean).join(' · ')}
          </Text>
        </View>
      </Pressable>
    </Modal>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:     { flex: 1, backgroundColor: c.bg },
  center:        { flex: 1, alignItems: 'center', justifyContent: 'center', padding: Spacing.lg },
  list:          { paddingHorizontal: Spacing.md, paddingBottom: Spacing.xl },
  header:        { gap: Space.md, paddingBottom: Space.md },
  cover:         { height: 200, borderRadius: 22, backgroundColor: c.primaryTint },
  coverCreditFull: { marginTop: -4 },
  coverCredit:   { left: 10, bottom: 10 },
  name:          { fontSize: FontSizes.xl, fontWeight: '800', color: c.text },
  muted:         { fontSize: FontSizes.sm, color: c.muted },
  rank:          { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.sm, backgroundColor: c.primaryTint, borderRadius: Radius.full, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  rankText:      { fontSize: FontSizes.sm, fontWeight: '700', color: c.primaryOnTint },
  chips:         { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  stats:         { fontSize: FontSizes.sm, fontWeight: '600', color: c.muted },
  actions:       { flexDirection: 'row', gap: Space.md, marginTop: Space.xs },
  share:         { alignSelf: 'center' },
  btn:           { flex: 1 },
  captions:      { gap: Space.sm, marginTop: Space.xs },
  section:       { marginTop: Space.sm },
  caption:       { fontSize: FontSizes.sm, color: c.text },
  row:           { gap: Space.sm, marginBottom: Space.sm },
  tile:          { borderRadius: 12, backgroundColor: c.bg3 },
  viewer:        { flex: 1, backgroundColor: 'rgba(0,0,0,0.92)', justifyContent: 'center' },
  viewerImage:   { flex: 1 },
  viewerInfo:    { paddingHorizontal: Spacing.md, paddingTop: Space.md, gap: Space.xs },
  viewerUser:    { fontSize: FontSizes.sm, fontWeight: '700', color: '#FFFFFF' },
  viewerCaption: { fontSize: FontSizes.md, color: '#FFFFFF' },
  viewerTranslate: { marginTop: 4 },
  viewerMeta:    { fontSize: FontSizes.xs, color: 'rgba(255,255,255,0.75)' },
});
