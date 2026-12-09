import { Text, View, StyleSheet } from 'react-native';
import { Image } from 'expo-image';

/**
 * The guessing teaser's three photos (2026-12-10, owner: real photos instead of the drawings), in the options' order
 * (a, b, c = Vietnam, Japan, Mexico), equal width, a "?" on each: nothing points at the answer. Wikimedia Commons,
 * free to use without attribution (assets/teaser/CREDITS.txt): Ha Giang rice terraces (public domain), Fushimi Inari
 * torii (CC0), Mazatlán houses (public domain; replaced Chichén Itzá 2026-12-09). Square crops; the web has the same files in public/teaser/.
 */
export const TEASER_PHOTOS = [require('../../../assets/teaser/vn.jpg'), require('../../../assets/teaser/jp.jpg'), require('../../../assets/teaser/mx.jpg')];

function Chip({ size }: { size: number }) {
  return (
    <View style={[styles.chip, { width: size * 0.8, height: size, borderRadius: size * 0.2 }]}>
      <Text style={[styles.q, { fontSize: size * 0.62, lineHeight: size * 0.8 }]}>?</Text>
    </View>
  );
}

/** The band: the three photos side by side, a "?" in each one's bottom-right corner (clear of the card's tag). onLoad: once all three have drawn. */
export function TeaserPhotos({ height, chip = 28, gap = 3, onLoad }: { height: number; chip?: number; gap?: number; onLoad?: () => void }) {
  let left = 3;
  const loaded = () => { left -= 1; if (left === 0) onLoad?.(); };
  return (
    <View style={[styles.row, { height, gap }]}>
      {TEASER_PHOTOS.map((src, i) => (
        <View key={i} style={styles.panel}>
          <Image source={src} style={StyleSheet.absoluteFill} contentFit="cover" transition={0} onLoad={loaded} onError={loaded} />
          <View style={[styles.chipAt, { bottom: chip * 0.3, right: chip * 0.3, transform: [{ rotate: `${[-6, 4, -3][i]}deg` }] }]}><Chip size={chip} /></View>
        </View>
      ))}
    </View>
  );
}

/** The thumbnail (the small strip): three slivers, one "?" in the middle. */
export function TeaserThumb({ size }: { size: number }) {
  return (
    <View style={{ width: size, height: size }}>
      <View style={[styles.row, { height: size, gap: 2 }]}>
        {TEASER_PHOTOS.map((src, i) => (
          <View key={i} style={styles.panel}><Image source={src} style={StyleSheet.absoluteFill} contentFit="cover" transition={0} /></View>
        ))}
      </View>
      <View style={[StyleSheet.absoluteFill, styles.center]} pointerEvents="none"><Chip size={size * 0.5} /></View>
    </View>
  );
}

const styles = StyleSheet.create({
  row:    { flexDirection: 'row', backgroundColor: '#FFF5EA' },
  panel:  { flex: 1, overflow: 'hidden', backgroundColor: '#E9DDD0' },
  chipAt: { position: 'absolute' },
  chip:   { backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center', shadowColor: '#000', shadowOpacity: 0.25, shadowRadius: 3, shadowOffset: { width: 0, height: 1 }, elevation: 2 },
  q:      { fontWeight: '900', color: '#2B1A12', textAlign: 'center' },
  center: { alignItems: 'center', justifyContent: 'center' },
});
