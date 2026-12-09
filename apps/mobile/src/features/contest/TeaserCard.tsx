import { type ReactNode } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { TeaserPhotos, TeaserThumb } from './teaserPhotos';

/**
 * The guessing teaser's card (2026-12-10): ONE design in two sizes, the same object on Today and on the Trip screen.
 * Large: the three photos (the three options, a "?" on each) over a sunset-orange band with the headline, the line
 * under it and the action in words. Small: the triptych as a thumbnail, the same orange, the same worded action.
 * Fixed colors (a printed object): the same in light and dark. No picture of one destination alone, ever.
 */
export const TEASER_ORANGE = ['#FF8A3D', '#E8532A'] as const;

export function TeaserCard({ size, height, bandHeight, tag, test, title, sub, action, progress, stamp, testID }: {
  /** height: a fixed card (Today). bandHeight instead: the photos at that height and the card as tall as its text (the Trip header). */
  size: 'large' | 'small'; height?: number; bandHeight?: number; tag?: string | null; test?: string | null; title: string; sub?: string | null;
  /** The start-date postmark (StartStamp), on the photos' top-right corner (large only). */
  stamp?: ReactNode;
  action?: ReactNode; progress?: number | null; testID?: string;
}) {
  const bandH = size === 'large' ? (bandHeight ?? Math.max(72, (height ?? 168) - 74)) : 0;
  const auto = size === 'large' && bandHeight !== undefined;
  return (
    <View style={[styles.card, size === 'small' ? styles.small : null, auto ? null : { height }]} testID={testID}>
      <LinearGradient colors={TEASER_ORANGE} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={StyleSheet.absoluteFill} />
      {size === 'large' ? (
        <>
          <View style={{ height: bandH }}>
            <TeaserPhotos height={bandH} chip={bandH > 110 ? 30 : 24} />
            {!!stamp && <View style={styles.stampAt} pointerEvents="none">{stamp}</View>}
            {(!!tag || !!test) && (
              <View style={styles.tagRow} pointerEvents="none">
                {!!tag && <Text style={styles.tag} numberOfLines={1}>{tag.toUpperCase()}</Text>}
                {!!test && <Text style={styles.test}>{test}</Text>}
              </View>
            )}
          </View>
          <View style={[styles.text, auto && styles.textAuto]}>
            <View style={{ flex: 1 }}>
              <Text style={styles.title} numberOfLines={2} maxFontSizeMultiplier={1.25}>{title}</Text>
              {!!sub && <Text style={styles.sub} numberOfLines={auto ? 4 : 1} maxFontSizeMultiplier={1.25}>{sub}</Text>}
            </View>
            {action}
          </View>
        </>
      ) : (
        <>
          <View style={styles.thumb}><TeaserThumb size={48} /></View>
          <View style={{ flex: 1 }}>
            <Text style={styles.smallTitle} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.85} maxFontSizeMultiplier={1.2}>{title}</Text>
            {!!sub && <Text style={styles.smallSub} numberOfLines={1} maxFontSizeMultiplier={1.2}>{sub}</Text>}
          </View>
          {!!test && <Text style={styles.test}>{test}</Text>}
          {action}
        </>
      )}
      {progress != null && (
        <View style={styles.bar} pointerEvents="none">
          <View style={{ width: `${Math.round(Math.max(0, Math.min(1, progress)) * 100)}%`, height: '100%', backgroundColor: '#FFD84A' }} />
        </View>
      )}
    </View>
  );
}

/** The card's action: a white pill with the action in words (both sizes). */
export function TeaserPill({ label, onPress, testID }: { label: string; onPress: () => void; testID?: string }) {
  return (
    <Pressable onPress={onPress} hitSlop={6} accessibilityRole="button" accessibilityLabel={label} testID={testID}
               style={({ pressed }) => [styles.pill, pressed && { opacity: 0.85 }]}>
      <Text style={styles.pillText} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.8} maxFontSizeMultiplier={1.2}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card:   { borderRadius: 22, overflow: 'hidden' },
  small:  { borderRadius: 18, flexDirection: 'row', alignItems: 'center', gap: 10, paddingLeft: 8, paddingRight: 8 },
  stampAt:{ position: 'absolute', top: 6, right: 8 },
  tagRow: { position: 'absolute', top: 8, left: 10, flexDirection: 'row', gap: 6 },
  tag:    { backgroundColor: '#FFD84A', color: '#2B1A12', fontSize: 10.5, fontWeight: '900', letterSpacing: 0.3, borderRadius: 7, overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 3 },
  test:   { backgroundColor: '#2B1A12', color: '#FFFFFF', fontSize: 10, fontWeight: '900', borderRadius: 6, overflow: 'hidden', paddingHorizontal: 6, paddingVertical: 2 },
  text:   { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingBottom: 6 },
  textAuto: { flex: 0, paddingTop: 10, paddingBottom: 14 },
  title:  { fontSize: 17, lineHeight: 20, fontWeight: '900', color: '#FFFFFF' },
  sub:    { fontSize: 12.5, lineHeight: 16, fontWeight: '700', color: '#FFF1E6', marginTop: 2, fontVariant: ['tabular-nums'] },
  thumb:  { width: 48, height: 48, borderRadius: 12, overflow: 'hidden' },
  smallTitle: { fontSize: 14, lineHeight: 18, fontWeight: '900', color: '#FFFFFF' },
  smallSub:   { fontSize: 12, lineHeight: 16, fontWeight: '700', color: '#FFF1E6', fontVariant: ['tabular-nums'] },
  pill:   { backgroundColor: '#FFFFFF', borderRadius: 999, paddingHorizontal: 16, minHeight: 40, justifyContent: 'center', maxWidth: 140 },
  pillText: { fontSize: 15, fontWeight: '900', color: '#C2410C' },
  bar:    { position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, backgroundColor: 'rgba(255,255,255,0.28)' },
});
