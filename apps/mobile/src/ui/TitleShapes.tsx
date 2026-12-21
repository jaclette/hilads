import { useEffect, type ReactNode } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import Animated, { useAnimatedStyle, useReducedMotion, useSharedValue, withSequence, withSpring, withTiming } from 'react-native-reanimated';
import { Space, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { helloLine } from '@/i18n/greetings';
import { CityFlag } from './CityName';

/**
 * Screen titles shaped like their object (owner, 2026-12-21, docs/mockups/screen-titles.html): a speech
 * bubble for the chats, an ink stamp for the Passport. Decorative: the header gives screen readers the
 * plain title (ScreenHeader `titleArt`).
 */

/** The bubbles' colours, the same in both themes (kept coloured at night): the Hi list's city and World rows. */
export const BUBBLE = {
  city:  { face: '#E8642A', edge: '#B8461A' },
  world: { face: '#0F6660', edge: '#094541' },
} as const;

/** Rounded, one squared corner bottom-left, a darker bottom edge; pops once when the screen opens (never with reduced motion). */
export function SpeechBubble({ tone, size = 'md', children }: { tone: keyof typeof BUBBLE; size?: 'md' | 'lg'; children: ReactNode }) {
  const styles = useThemedStyles(makeStyles);
  const reduced = useReducedMotion();
  const scale = useSharedValue(reduced ? 1 : 0.82);
  useEffect(() => {
    if (!reduced) scale.value = withSequence(withTiming(0.82, { duration: 0 }), withSpring(1, { damping: 9, stiffness: 220 }));
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const pop = useAnimatedStyle(() => ({ transform: [{ scale: scale.value }] }));
  const c = BUBBLE[tone];
  return (
    <Animated.View style={[styles.bubbleEdge, { backgroundColor: c.edge }, pop]}>
      <View style={[styles.bubble, size === 'lg' ? styles.bubbleLg : styles.bubbleMd, { backgroundColor: c.face }]}>{children}</View>
    </Animated.View>
  );
}

/** The bubble's words: white, bold, on one line; a long one shrinks, then ends in "…" (never pushes the buttons off). */
export function BubbleText({ children, size = 'md' }: { children: string; size?: 'md' | 'lg' }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <Text style={[styles.bubbleText, size === 'lg' ? styles.bubbleTextLg : null]} numberOfLines={1} ellipsizeMode="tail"
          adjustsFontSizeToFit minimumFontScale={0.72} maxFontSizeMultiplier={1.2}>{children}</Text>
  );
}

/** A city's flag in a white circle, at the start of its bubble. */
export function BubbleFlag({ country }: { country: string | null | undefined }) {
  const styles = useThemedStyles(makeStyles);
  return <View style={styles.flagDisc}><CityFlag country={country} size={16} /></View>;
}

/** "Hola Halo Salut Kumusta Hello": the app language's hello first and bold, one line. */
export function HelloLine({ size = 'md' }: { size?: 'sm' | 'md' }) {
  const styles = useThemedStyles(makeStyles);
  const [mine, ...rest] = helloLine();
  return (
    // Whole words only: the ones that don't fit on the line are left out, never cut.
    <View style={styles.helloRow} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {[mine, ...rest].map((w, i) => (
        <Text key={w} style={[styles.hello, size === 'sm' && styles.helloSm, i === 0 && styles.helloMine]} maxFontSizeMultiplier={1.2}>{w}</Text>
      ))}
    </View>
  );
}

/** The green dot and "N here now". */
export function HereNow({ label }: { label: string }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={styles.hereRow}>
      <View style={styles.hereDot} />
      <Text style={styles.hereText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{label}</Text>
    </View>
  );
}

/** The Passport's ink stamp: a double border, slightly turned, "PASSPORT" in spaced capitals and "HILADS · CITY · YEAR". */
export function InkStamp({ title, line }: { title: string; line: string }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const ink = colors.primaryText;
  return (
    <View style={[styles.stampOuter, { borderColor: ink }]}>
      <View style={[styles.stampInner, { borderColor: ink }]}>
        <Text style={[styles.stampTitle, { color: ink }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.2}>{title}</Text>
        <Text style={[styles.stampLine, { color: ink }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.2}>{line}</Text>
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // The darker edge is the bubble's own colour 4 pt below it (the mockup's box-shadow 0 4px 0).
  bubbleEdge:   { borderTopLeftRadius: 18, borderTopRightRadius: 18, borderBottomRightRadius: 18, borderBottomLeftRadius: 6, paddingBottom: 4, flexShrink: 1, minWidth: 0 },
  bubble:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: 14,
                  borderTopLeftRadius: 18, borderTopRightRadius: 18, borderBottomRightRadius: 18, borderBottomLeftRadius: 6, minWidth: 0 },
  bubbleMd:     { height: 48 },
  bubbleLg:     { height: 52, paddingHorizontal: 16 },
  bubbleText:   { flexShrink: 1, fontSize: 24, fontWeight: '800', color: '#FFFFFF' },
  bubbleTextLg: { fontSize: 30 },
  flagDisc:     { width: 26, height: 26, borderRadius: 13, backgroundColor: '#FFFFFF', alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  helloRow:     { flexDirection: 'row', flexWrap: 'wrap', columnGap: Space.sm, height: 20, overflow: 'hidden' },
  hello:        { fontSize: 13.5, lineHeight: 20, fontWeight: '600', color: c.muted },
  helloSm:      { fontSize: 13 },
  helloMine:    { fontWeight: '800', color: c.text },
  hereRow:      { flexDirection: 'row', alignItems: 'center', gap: 5, marginTop: 3 },
  hereDot:      { width: 8, height: 8, borderRadius: 4, backgroundColor: c.green },
  hereText:     { fontSize: 12, fontWeight: '700', color: c.muted },
  stampOuter:   { transform: [{ rotate: '-4deg' }], borderWidth: 2.5, borderRadius: 12, padding: 3, alignSelf: 'flex-start' },
  stampInner:   { borderWidth: 1.5, borderRadius: 8, paddingVertical: 5, paddingHorizontal: 12 },
  stampTitle:   { fontSize: 23, lineHeight: 26, fontWeight: '800', letterSpacing: 3 },
  stampLine:    { fontSize: 9.5, fontWeight: '800', letterSpacing: 2, marginTop: 4 },
});
