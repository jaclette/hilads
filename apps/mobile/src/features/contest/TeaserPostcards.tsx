import { useEffect, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { Image } from 'expo-image';
import Animated, { useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withSequence, withSpring, withTiming } from 'react-native-reanimated';
import { TEASER_PHOTOS } from './teaserPhotos';

/**
 * The guessing teaser's three postcards (2026-12-10, owner: direction A), in the options' order (a, b, c = Vietnam,
 * Japan, Mexico), the same size and the same range of tilt so none stands out: tilted, overlapping, each with a "?"
 * sticker. They wobble in when they appear; a tap on a "?" flips it to that option's flag (flags given) and back.
 * Nothing moves with reduce motion (the flip swaps at once). Fixed colors: a printed object, the same in every theme.
 */
const TILT = [-9, 5, -3];
const LEFT = [0, 0.3, 0.6];
const TOP = [6, 0, 10];

export function TeaserPostcards({ width, height, flags, mini = false, onLoad }: {
  width: number; height: number;
  /** The options' flags (emoji), a b c; given: a "?" flips to its flag on tap. */
  flags?: string[] | null;
  /** The slim card's thumbnail: three small cards, no stickers. */
  mini?: boolean;
  onLoad?: () => void;
}) {
  const w = width * 0.4;
  const h = height - Math.max(...TOP) - (mini ? 2 : 4);
  let left = 3;
  const loaded = () => { left -= 1; if (left === 0) onLoad?.(); };
  return (
    <View style={{ width, height }} pointerEvents="box-none">
      {[0, 2, 1].map(i => (
        <Card key={i} i={i} src={TEASER_PHOTOS[i]} left={LEFT[i] * width} top={TOP[i]} w={w} h={h} mini={mini}
              flag={flags?.[i] ?? null} onLoad={loaded} />
      ))}
    </View>
  );
}

function Card({ i, src, left, top, w, h, mini, flag, onLoad }: {
  i: number; src: number; left: number; top: number; w: number; h: number; mini: boolean; flag: string | null; onLoad: () => void;
}) {
  const reduced = useReducedMotion();
  const p = useSharedValue(reduced ? 1 : 0);
  useEffect(() => {
    if (reduced) { p.value = 1; return; }
    p.value = withDelay(i * 80, withSpring(1, { damping: 7, stiffness: 120, mass: 0.8 }));
  }, [reduced, i, p]);
  const st = useAnimatedStyle(() => ({
    opacity: Math.min(1, p.value * 2),
    transform: [{ translateY: (1 - p.value) * 14 }, { scale: 0.9 + 0.1 * p.value }, { rotate: `${TILT[i] + (1 - p.value) * 8}deg` }],
  }));
  const pad = mini ? 2 : 4;
  return (
    <Animated.View style={[styles.card, { left, top, width: w, height: h, padding: pad, paddingBottom: mini ? 5 : 12, zIndex: i === 1 ? 2 : 1 }, st]}>
      <Image source={src} style={styles.photo} contentFit="cover" transition={0} onLoad={onLoad} onError={onLoad} />
      {/* The first card's sticker on its left corner: the middle card covers the first one's right edge (2026-12-10). */}
      {!mini && <Sticker size={Math.max(22, Math.min(30, w * 0.26))} tilt={[6, 4, -3][i]} flag={flag} left={i === 0} />}
    </Animated.View>
  );
}

/** The "?" sticker; with a flag, a tap flips it (a quick squeeze on X, none with reduce motion). */
function Sticker({ size, tilt, flag, left = false }: { size: number; tilt: number; flag: string | null; left?: boolean }) {
  const reduced = useReducedMotion();
  const [open, setOpen] = useState(false);
  const sx = useSharedValue(1);
  const st = useAnimatedStyle(() => ({ transform: [{ rotate: `${tilt}deg` }, { scaleX: sx.value }] }));
  const flip = () => {
    if (!flag) return;
    if (reduced) { setOpen(o => !o); return; }
    sx.value = withSequence(withTiming(0, { duration: 140 }), withTiming(1, { duration: 160 }));
    setTimeout(() => setOpen(o => !o), 140);
  };
  const body = (
    <Animated.View style={[styles.sticker, { width: size * 0.82, height: size, borderRadius: size * 0.22 }, st]}>
      <Text style={[styles.q, { fontSize: open ? size * 0.55 : size * 0.64, lineHeight: size * 0.82 }]} allowFontScaling={false}>{open ? flag : '?'}</Text>
    </Animated.View>
  );
  const at = { position: 'absolute' as const, bottom: 2, ...(left ? { left: -size * 0.22 } : { right: -size * 0.22 }) };
  return flag
    ? <Pressable onPress={flip} hitSlop={8} style={at} accessibilityRole="button" accessibilityLabel={open ? flag : '?'}>{body}</Pressable>
    : <View style={at} pointerEvents="none">{body}</View>;
}

const styles = StyleSheet.create({
  card:    { position: 'absolute', backgroundColor: '#FFFFFF', borderRadius: 4,
             shadowColor: '#2A1406', shadowOpacity: 0.28, shadowRadius: 7, shadowOffset: { width: 0, height: 4 }, elevation: 5 },
  photo:   { flex: 1, borderRadius: 2, backgroundColor: '#E9DDD0' },
  sticker: { backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center',
             shadowColor: '#000', shadowOpacity: 0.3, shadowRadius: 2, shadowOffset: { width: 0, height: 1 }, elevation: 3 },
  q:       { fontWeight: '900', color: '#2B1A12', textAlign: 'center' },
});
