import { PixelRatio, Pressable, Text, View, StyleSheet, useWindowDimensions } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Spacing, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { CityFlag, Photo, PhotoTime } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { answerText } from '@/features/compare/format';
import { useTextMenu } from '@/features/chat/TextMenu';
import type { DailyCityGroup, DailyProof } from '@/types';

/** How many city cards the grid shows; the rest behind "See all N cities". */
const SHOWN = 6;

export type WorldCity = {
  city: { id: number; name: string; country: string };
  /** The city's photo: mine in my city once it's published, else its top (most liked, first posted on a tie). */
  photo: DailyProof | null;
  /** Its photos, best first (opened in the viewer). */
  ids: string[];
  mine: boolean;
};

/**
 * Past challenges' "The world, in photos" (2026-12-03, docs/mockups/hilads_challenge_detail_mockup.html, layout B):
 * a 2-column grid of city cards, the city's photo with its flag, name and, on a compare challenge, its answer
 * ("Saigon · 0 steps"). My city first, outlined, "You". One column at large text sizes. Only published photos
 * (the server's countries endpoint: approved, no suggestion, blocked authors left out).
 */
export function worldCities(groups: DailyCityGroup[] | undefined, myCityId: number | null, myProof: DailyProof | null): WorldCity[] {
  const list = (groups ?? []).map<WorldCity>(g => ({ city: g.city, photo: g.top, ids: g.ids, mine: g.city.id === myCityId }));
  const mineIdx = list.findIndex(c => c.mine);
  if (mineIdx > 0) list.unshift(...list.splice(mineIdx, 1));
  const mine = list[0]?.mine ? list[0] : null;
  if (mine && myProof && myProof.status === 'approved') {
    mine.photo = myProof;
    mine.ids = [myProof.id, ...mine.ids.filter(id => id !== myProof.id)];
  }
  return list;
}

export function WorldPhotos({ cities, total, withAnswer, onOpen, onSeeAll, onPlay, myCity }: {
  cities: WorldCity[];
  /** Cities that played (cityCount). */
  total: number;
  /** A compare challenge: the answer under each photo. */
  withAnswer: boolean;
  onOpen: (c: WorldCity) => void;
  onSeeAll: () => void;
  /** Open challenge and my city hasn't played: a "Play this" card first. */
  onPlay?: () => void;
  myCity?: { name: string; country: string | null } | null;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const oneColumn = PixelRatio.getFontScale() > 1.35;
  // Two equal columns (an odd last card keeps its width, never stretched across).
  const { width } = useWindowDimensions();
  const colW = oneColumn ? width - Spacing.md * 2 : (width - Spacing.md * 2 - Space.md) / 2;
  const shown = cities.slice(0, onPlay ? SHOWN - 1 : SHOWN);
  // Long-press on a card with an answer: Translate + Copy (2026-12-21).
  const menu = useTextMenu('world');
  const label = (c: WorldCity) => {
    const a = withAnswer && c.photo?.answer && !c.photo.backHome ? answerText(c.photo.answer, i18n.language) : null;
    return { city: shortCityName(c.city.name), answer: a };
  };
  return (
    <View style={styles.wrap}>
      {menu.sheet}
      <View>
        <Text style={styles.title} accessibilityRole="header">{t('worldSays.photosTitle')}</Text>
        {total > 0 && <Text style={styles.sub}>{t('worldSays.citiesPlayed', { count: total })}</Text>}
      </View>
      <View style={styles.grid}>
        {onPlay && (
          <Pressable style={[styles.card, { width: colW }, styles.playCard]} onPress={onPlay} accessibilityRole="button" testID="world-photos-play">
            <View style={[styles.photo, styles.playPhoto]}><Ionicons name="camera-outline" size={30} color={colors.primaryText} /></View>
            <View style={styles.caption}>
              {myCity && <CityFlag country={myCity.country} />}
              <Text style={[styles.capText, styles.playText]}>{t('worldSays.playThis')}</Text>
            </View>
          </Pressable>
        )}
        {shown.map(c => {
          const l = label(c);
          return (
            <Pressable key={c.city.id} style={[styles.card, { width: colW }, c.mine && styles.mine]} onPress={() => onOpen(c)}
                       onLongPress={l.answer ? () => menu.open(l.answer, 'answer') : undefined} delayLongPress={350}
                       accessibilityRole="imagebutton" testID="world-photos-city"
                       accessibilityLabel={[l.city, l.answer, c.mine ? t('worldSays.you') : null].filter(Boolean).join(', ')}>
              {c.photo?.photoUrl ? (
                <View>
                  <Photo thumb={c.photo.thumbUrl} full={c.photo.photoUrl} hash={c.photo.thumbHash} style={styles.photo} contentFit="cover" />
                  <PhotoTime time={c.photo.localTime} small />
                  {c.mine && <View style={styles.you}><Text style={styles.youText} maxFontSizeMultiplier={1.4}>{t('worldSays.you')}</Text></View>}
                </View>
              ) : null}
              <View style={styles.caption}>
                <CityFlag country={c.city.country} />
                <Text style={styles.capText}>{l.answer ? `${l.city} · ${l.answer}` : l.city}</Text>
              </View>
            </Pressable>
          );
        })}
      </View>
      {total > 0 && (
        <Pressable onPress={onSeeAll} accessibilityRole="button" style={styles.seeAll} testID="world-photos-see-all">
          <Text style={styles.seeAllText}>{t('worldSays.seeAllCities', { count: total })}</Text>
          <Ionicons name="arrow-forward" size={16} color={colors.primaryText} />
        </Pressable>
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:      { gap: Space.md },
  title:     { ...Type.title, fontSize: 20, color: c.text },
  sub:       { ...Type.caption, fontSize: 13, color: c.muted, marginTop: 2 },
  grid:      { flexDirection: 'row', flexWrap: 'wrap', gap: Space.md },
  card:      { backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, overflow: 'hidden' },
  mine:      { borderWidth: 2.5, borderColor: c.cta },
  photo:     { width: '100%', aspectRatio: 1, backgroundColor: c.bg3 },
  you:       { position: 'absolute', top: Space.sm, left: Space.sm, backgroundColor: c.cta, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 2 },
  youText:   { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.onCta },
  caption:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.sm, minHeight: 44 },
  capText:   { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.text, flexShrink: 1 },
  playCard:  { borderStyle: 'dashed', borderWidth: 2, borderColor: c.primaryText, backgroundColor: c.primaryTint },
  playPhoto: { alignItems: 'center', justifyContent: 'center', backgroundColor: 'transparent' },
  playText:  { color: c.primaryOnTint },
  seeAll:    { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs, minHeight: 44 },
  seeAllText:{ ...Type.label, fontSize: 15, color: c.primaryText },
});
