import { Text, View, StyleSheet } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';

/**
 * The guessing teaser's art (2026-12-09): three tilted "?" cards on a dark ground, in place of the prize photo or the
 * prize drawing (no imagery of any destination before the reveal). Fixed colors, like the campaign's postcard.
 */
export function TeaserArt({ size = 'full' }: { size?: 'full' | 'card' | 'thumb' }) {
  const thumb = size === 'thumb';
  const card = size === 'card';
  return (
    <LinearGradient colors={['#2B1A12', '#5A3420']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={StyleSheet.absoluteFill}>
      <View style={[styles.row, thumb ? styles.rowThumb : styles.rowFull, card && { gap: 4 }]} pointerEvents="none">
        {(thumb ? [0] : [-8, 4, -3]).map((r, i) => (
          <View key={i} style={[thumb ? styles.cardThumb : card ? styles.cardSmall : styles.card, { transform: [{ rotate: `${r}deg` }] }]}>
            <Text style={thumb || card ? styles.qThumb : styles.q}>?</Text>
          </View>
        ))}
      </View>
    </LinearGradient>
  );
}

const styles = StyleSheet.create({
  row:      { position: 'absolute', flexDirection: 'row', gap: 6 },
  rowFull:  { top: 12, right: 14 },
  rowThumb: { top: 0, left: 0, right: 0, bottom: 0, alignItems: 'center', justifyContent: 'center' },
  card:     { width: 26, height: 34, borderRadius: 6, backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center' },
  cardSmall:{ width: 20, height: 26, borderRadius: 5, backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center' },
  cardThumb:{ width: 24, height: 30, borderRadius: 5, backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center' },
  q:        { fontSize: 18, lineHeight: 22, fontWeight: '900', color: '#2B1A12' },
  qThumb:   { fontSize: 16, lineHeight: 20, fontWeight: '900', color: '#2B1A12' },
});
