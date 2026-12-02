import type { ComponentProps } from 'react';
import { Text, View, StyleSheet, useWindowDimensions } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Button, Tappable } from '@/ui';
import { themeColor } from '@/ui/joy';

type IconName = ComponentProps<typeof Ionicons>['name'];
export interface MineCounts { photos: number | null; spots: number | null; friends: number | null; proposals: number | null; inReview: number }

/**
 * Passport › Mine (2026-12-01): four tiles with their counts (My photos, My spots, Friends, My
 * proposals), "Propose a challenge" (outlined) and "View as others see me". A count of zero says
 * "None yet"; a count still loading shows a dash.
 */
export function MineTab({ counts, onOpen, onPropose, onViewAsOthers }: {
  counts: MineCounts;
  onOpen: (to: 'photos' | 'spots' | 'friends' | 'proposals') => void;
  onPropose: () => void;
  onViewAsOthers: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  // Large text (2026-12-02 critique): one tile per row, so "Meine Vorschläge" keeps its words.
  const { fontScale } = useWindowDimensions();
  const oneColumn = fontScale >= 1.3;
  const tiles: { key: 'photos' | 'spots' | 'friends' | 'proposals'; icon: IconName; theme: string; title: string; n: number | null; sub?: string }[] = [
    { key: 'photos',    icon: 'images-outline',   theme: 'taste',      title: t('passport.myPhotos'),    n: counts.photos },
    { key: 'spots',     icon: 'location-outline', theme: 'sip',        title: t('passport.mySpots'),     n: counts.spots },
    { key: 'friends',   icon: 'people-outline',   theme: 'night_out',  title: t('passport.friends'),     n: counts.friends },
    { key: 'proposals', icon: 'bulb-outline',     theme: 'local_find', title: t('passport.myProposals'), n: counts.proposals,
      sub: counts.inReview > 0 ? t('passport.inReview', { count: counts.inReview }) : undefined },
  ];
  return (
    <View style={styles.wrap}>
      <View style={styles.grid}>
        {tiles.map(x => {
          const tc = themeColor(x.theme);
          const sub = x.sub ?? (x.n === 0 ? t('passport.noneYet') : null);
          return (
            <Tappable key={x.key} style={[styles.tile, oneColumn && styles.tileWide]} onPress={() => onOpen(x.key)} accessibilityRole="button" testID={`passport-mine-${x.key}`}
                      accessibilityLabel={[x.title, x.n ?? '', sub ?? ''].filter(Boolean).join(', ')}>
              <View style={[styles.disc, { backgroundColor: tc.tint }]}>
                <Ionicons name={x.icon} size={20} color={tc.tone} />
              </View>
              <View style={styles.body}>
                <Text style={styles.n}>{x.n ?? '–'}</Text>
                <Text style={styles.title} numberOfLines={2}>{x.title}</Text>
                {!!sub && <Text style={styles.sub} numberOfLines={2}>{sub}</Text>}
              </View>
            </Tappable>
          );
        })}
      </View>
      <Button variant="secondary" icon="add-circle-outline" label={t('propose.cta', { ns: 'daily' })} onPress={onPropose} testID="passport-propose" />
      <Button variant="link" icon="eye-outline" label={t('passport.viewAsOthers')} onPress={onViewAsOthers} style={styles.center} testID="passport-view-as-others" />
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:   { gap: Space.md },
  grid:   { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  tile:   { flexGrow: 1, flexBasis: '45%', flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm, minHeight: 88, padding: Space.md,
            borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  tileWide:{ flexBasis: '100%' },
  disc:   { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center' },
  body:   { flex: 1, gap: 2, minWidth: 0 },
  n:      { ...Type.title, color: c.text },
  title:  { ...Type.caption, fontWeight: '700', color: c.text },
  sub:    { ...Type.caption, color: c.muted },
  center: { alignSelf: 'center' },
});
