import { useEffect, useState, type ReactNode } from 'react';
import { StyleSheet, View, type LayoutChangeEvent } from 'react-native';
import Animated, { cancelAnimation, Easing, useAnimatedStyle, useSharedValue, withDelay, withRepeat, withSequence, withTiming } from 'react-native-reanimated';
import { Ionicons } from '@expo/vector-icons';
import { useTheme } from '@/context/ThemeContext';

// The map's loading states (owner, 2026-12-19, docs/mockups/map-loading.html). Every loop stops with
// reduced motion (the text still changes) and when the component goes away.

/** The plane's turn around a tapped city bubble: one turn every 2.4 s. */
const ORBIT_MS = 2400;
export const ORBIT_SIZE = 140;
const PLANE = 28;

/**
 * A small yellow plane (the Trip tab's) circling the tapped bubble on a dashed orange ring. Shown in a
 * MarkerView at the bubble's coordinate, so it stays on the city while the map flies there.
 */
export function PlaneOrbit({ reduced }: { reduced: boolean }) {
  const { colors } = useTheme();
  const turn = useSharedValue(0);
  useEffect(() => {
    if (reduced) { cancelAnimation(turn); turn.value = 0; return; }
    turn.value = 0;
    turn.value = withRepeat(withTiming(1, { duration: ORBIT_MS, easing: Easing.linear }), -1, false);
    return () => cancelAnimation(turn);
  }, [reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const spin = useAnimatedStyle(() => ({ transform: [{ rotate: `${turn.value * 360}deg` }] }));
  return (
    <View style={styles.orbit} pointerEvents="none" accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <View style={[styles.ring, { borderColor: colors.primary }]} />
      <Animated.View style={[StyleSheet.absoluteFill, spin]}>
        {/* At the top of the ring, flying clockwise: its way is to the right, tangent to the ring, and the icon's nose
            already points right at 0° (2026-12-19: the quarter turn made it point at the centre). The ring turns it
            with the orbit, so it stays tangent all the way round. */}
        <View style={[styles.plane, { backgroundColor: colors.medalGold }]}>
          <Ionicons name="airplane" size={16} color={colors.onMedal} />
        </View>
      </Animated.View>
    </View>
  );
}

/** Three white dots bouncing after "Finding spots" (none with reduced motion: the text keeps its "…"). */
export function BouncingDots({ color }: { color: string }) {
  return (
    <View style={styles.dots} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {[0, 150, 300].map(d => <Dot key={d} delay={d} color={color} />)}
    </View>
  );
}

function Dot({ delay, color }: { delay: number; color: string }) {
  const y = useSharedValue(0);
  useEffect(() => {
    // 1.2 s: up and back in the first 0.72 s, then still (as the mockup's keyframes).
    y.value = withDelay(delay, withRepeat(withSequence(
      withTiming(1, { duration: 360, easing: Easing.out(Easing.quad) }),
      withTiming(0, { duration: 360, easing: Easing.in(Easing.quad) }),
      withTiming(0, { duration: 480 }),
    ), -1, false));
    return () => cancelAnimation(y);
  }, [delay]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ opacity: 0.45 + y.value * 0.55, transform: [{ translateY: -5 * y.value }] }));
  return <Animated.View style={[styles.dot, { backgroundColor: color }, st]} />;
}

/** A thin yellow line sweeping along the banner's top edge, left to right, every 1.4 s. */
export function Sweep({ color }: { color: string }) {
  const [w, setW] = useState(0);
  const x = useSharedValue(0);
  useEffect(() => {
    if (!w) return;
    x.value = 0;
    x.value = withRepeat(withTiming(1, { duration: 1400, easing: Easing.linear }), -1, false);
    return () => cancelAnimation(x);
  }, [w]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ translateX: -120 + x.value * (w + 120) }] }));
  return (
    <View style={styles.sweepTrack} pointerEvents="none" onLayout={(e: LayoutChangeEvent) => setW(e.nativeEvent.layout.width)}>
      <Animated.View style={[styles.sweep, { backgroundColor: color }, st]} />
    </View>
  );
}

/** Its child beats gently (scale 1 → 1.12, 1.1 s), unless `active` is false. */
export function Beat({ active, children }: { active: boolean; children: ReactNode }) {
  const s = useSharedValue(1);
  useEffect(() => {
    if (!active) { cancelAnimation(s); s.value = withTiming(1, { duration: 150 }); return; }
    s.value = withRepeat(withSequence(
      withTiming(1.12, { duration: 550, easing: Easing.inOut(Easing.quad) }),
      withTiming(1, { duration: 550, easing: Easing.inOut(Easing.quad) }),
    ), -1, false);
    return () => cancelAnimation(s);
  }, [active]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ scale: s.value }] }));
  return <Animated.View style={st}>{children}</Animated.View>;
}

const styles = StyleSheet.create({
  orbit:      { width: ORBIT_SIZE, height: ORBIT_SIZE },
  ring:       { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, borderWidth: 2, borderStyle: 'dashed', borderRadius: ORBIT_SIZE / 2, opacity: 0.55 },
  plane:      { position: 'absolute', top: -PLANE / 2, left: (ORBIT_SIZE - PLANE) / 2, width: PLANE, height: PLANE, borderRadius: PLANE / 2,
                alignItems: 'center', justifyContent: 'center' },
  dots:       { flexDirection: 'row', alignItems: 'flex-end', gap: 3, paddingBottom: 5, marginLeft: 2 },
  dot:        { width: 5, height: 5, borderRadius: 2.5 },
  sweepTrack: { position: 'absolute', left: 0, right: 0, top: 0, height: 3, overflow: 'hidden' },
  sweep:      { position: 'absolute', left: 0, top: 0, width: 120, height: 3, borderRadius: 1.5 },
});
