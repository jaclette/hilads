import { useEffect, useMemo, type ReactNode } from 'react';
import { Dimensions, Pressable, Text, View, StyleSheet, type StyleProp, type TextStyle, type ViewStyle } from 'react-native';
import Animated, { Easing, useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withTiming } from 'react-native-reanimated';
import Svg, { Path } from 'react-native-svg';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useTheme } from '@/context/ThemeContext';
import { Space, Spacing, FontSizes, Highlight } from '@/constants';
import { FLAGS } from './flags';
import { countryToFlag } from '@/lib/countryFlag';
import { ThemeIcon } from './ThemeIcon';

/**
 * The joyful layer (docs/daily-challenge/DESIGN.md): theme colors, flag
 * stickers, answer bubbles, highlighted key words, the tangerine button,
 * stamps, the dashed route, confetti and the official wordmark. Reading
 * surfaces stay cream and ink; every text here keeps 4.5:1.
 */

const LOGO = require('../../assets/logo/hilads-icon.svg');

export const INK = '#2A1C13';
export const TANGERINE = '#FF7A3D';
export const TANGERINE_TEXT = '#B2552A';   // tangerine as text on cream (4.6:1)

/**
 * One colour pair per theme (2026-12-01, All challenges): a light `tint` (chip and band grounds, with the tone as text)
 * and a dark `tone` (fills, stamps, tags, with white text). Both reach 4.5:1 (tone on tint, white on tone, tone on
 * cream); `textDark` is the theme as text on the night ground (8:1+). `fill`/`onFill`/`textLight`/`line` are the
 * names the rest of the app reads, all derived from the pair. A theme is never told by colour alone: its icon or
 * name always sits beside it.
 */
type ThemeColor = { tint: string; tone: string; fill: string; onFill: string; textLight: string; textDark: string; line?: string };
export const THEME_COLORS: Record<string, ThemeColor> = {
  hidden_gem: { tint: '#D3EFEB', tone: '#1D6E66', fill: '#1D6E66', onFill: '#FFFFFF', textLight: '#1D6E66', textDark: '#6FD3C6', line: '#1D6E66' },
  taste:      { tint: '#FDE2D2', tone: '#B0461A', fill: '#B0461A', onFill: '#FFFFFF', textLight: '#B0461A', textDark: '#FF9A6B', line: '#B0461A' },
  get_around: { tint: '#DDE6FC', tone: '#2C52C4', fill: '#2C52C4', onFill: '#FFFFFF', textLight: '#2C52C4', textDark: '#93AEFF', line: '#2C52C4' },
  local_find: { tint: '#FBEAC2', tone: '#835600', fill: '#835600', onFill: '#FFFFFF', textLight: '#835600', textDark: '#F2C35A', line: '#835600' },
  night_out:  { tint: '#E4E1FB', tone: '#4B3EC0', fill: '#4B3EC0', onFill: '#FFFFFF', textLight: '#4B3EC0', textDark: '#ABA3FF', line: '#4B3EC0' },
  sip:        { tint: '#FBDCE8', tone: '#AD2860', fill: '#AD2860', onFill: '#FFFFFF', textLight: '#AD2860', textDark: '#FF8DBB', line: '#AD2860' },
  only_here:  { tint: '#DDEDD2', tone: '#3B6A20', fill: '#3B6A20', onFill: '#FFFFFF', textLight: '#3B6A20', textDark: '#9BD27A', line: '#3B6A20' },
  special:    { tint: '#FFD2C2', tone: '#963C18', fill: '#963C18', onFill: '#FFFFFF', textLight: '#963C18', textDark: '#FF9A6B', line: '#963C18' },
};
export const ACCENTS = ['#FFC93C', '#FF6F61', '#1FB5A8', '#3D9BF0', '#FF7EB0', '#FF7A3D'];

export function themeColor(key: string | null | undefined): ThemeColor {
  return THEME_COLORS[key ?? ''] ?? THEME_COLORS.special;
}

/** The text color on a highlight or theme fill: the theme's own (white on indigo, brown on peach), else ink. */
export function onFillOf(fill: string): string {
  if (fill === Highlight.bg) return Highlight.text;
  return Object.values(THEME_COLORS).find(c => c.fill === fill)?.onFill ?? INK;
}

/** A 16% tint of a fill, for a chip or highlight ground (ink text on it). */
export function tint(hex: string, alpha = 0.16): string {
  const n = parseInt(hex.slice(1), 16);
  return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
}

/** A city's flag as a round sticker: white border, soft shadow. Decorative. */
export function FlagSticker({ country, size = 28, style }: { country: string | null | undefined; size?: number; style?: StyleProp<ViewStyle> }) {
  const source = country ? FLAGS[country.toUpperCase()] : undefined;
  if (!source) {
    // No bundled flag (2026-12-26): its emoji flag, never an empty space.
    const emoji = countryToFlag(country);
    return emoji ? <Text style={[{ fontSize: size * 0.8, lineHeight: size }, style as StyleProp<TextStyle>]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">{emoji}</Text> : null;
  }
  const border = Math.max(2, Math.round(size / 14));
  return (
    <View style={[styles.sticker, { width: size, height: size, borderRadius: size / 2, borderWidth: border }, style]}
          accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Image source={source} style={{ width: size * 1.34, height: size }} contentFit="cover" />
    </View>
  );
}

/** The value given to the day's question, in a speech bubble (white with ink; on dark grounds the card color). */
export function AnswerBubble({ text, tail = 'left', onPhoto = false, size = 'md', style }: {
  text: string; tail?: 'left' | 'right' | 'none'; onPhoto?: boolean; size?: 'sm' | 'md' | 'lg'; style?: StyleProp<ViewStyle>;
}) {
  const { colors, theme } = useTheme();
  const bg = onPhoto || theme !== 'dark' ? '#FFFFFF' : '#3A2F26';   // dark: a step above the card
  const fg = onPhoto || theme !== 'dark' ? INK : colors.text;
  const fs = size === 'sm' ? 13 : size === 'lg' ? 20 : 15;
  return (
    <View style={[styles.bubbleWrap, style]}>
      <View style={[styles.bubble, { backgroundColor: bg, paddingHorizontal: fs * 0.75, paddingVertical: fs * 0.4, borderRadius: fs }]}>
        <Text style={[styles.bubbleText, { color: fg, fontSize: fs, lineHeight: fs * 1.25 }]} numberOfLines={1}>{text}</Text>
      </View>
      {tail !== 'none' && (
        <View style={[styles.tail, { backgroundColor: bg, width: fs * 0.7, height: fs * 0.7, bottom: -fs * 0.22 },
                      tail === 'left' ? { left: fs * 0.9 } : { right: fs * 0.9 }]} />
      )}
    </View>
  );
}

/**
 * A title whose key word (marked "*word*" in the copy) sits on a colored
 * block (the peach highlight by default, else a theme's fill with its own text
 * color), as on the store captions. No mark: plain text.
 */
export function HighlightText({ text, color = Highlight.bg, style, accessibilityLabel }: {
  text: string; color?: string; style?: StyleProp<TextStyle>; accessibilityLabel?: string;
}) {
  const parts = text.split('*');
  const onColor = onFillOf(color);
  return (
    <Text style={style} accessibilityRole="header" accessibilityLabel={accessibilityLabel ?? plain(text)}>
      {parts.map((p, i) => (i % 2 === 1
        ? <Text key={i} style={[styles.hl, { backgroundColor: color, color: onColor }]}>{`\u2009${p}\u2009`}</Text>
        : p))}
    </Text>
  );
}

/** A marked title without its marks ("Today around the *world*" -> "Today around the world"), for labels and plain text. */
export function plain(text: string): string {
  return text.replace(/\*/g, '');
}

/** The primary action (DESIGN.md proposal): tangerine with ink text; `onPhoto`: solid white. 52 px, radius 16. */
export function JoyButton({ label, onPress, icon, onPhoto = false, style }: {
  label: string; onPress?: () => void; icon?: React.ComponentProps<typeof Ionicons>['name']; onPhoto?: boolean; style?: StyleProp<ViewStyle>;
}) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" accessibilityLabel={label}
               style={({ pressed }) => [styles.btn, { backgroundColor: onPhoto ? '#FFFFFF' : TANGERINE, transform: [{ scale: pressed ? 0.97 : 1 }] }, style]}>
      {icon && <Ionicons name={icon} size={20} color={onPhoto ? TANGERINE_TEXT : INK} />}
      <Text style={styles.btnText}>{label}</Text>
    </Pressable>
  );
}

/** A theme chip in its color (fill + its text color), with the theme icon. */
export function ThemeChipJoy({ theme, label }: { theme: string; label: string }) {
  const c = themeColor(theme);
  return (
    <View style={[styles.chip, { backgroundColor: c.fill }]}>
      <ThemeIcon theme={theme} size={15} color={c.onFill} />
      <Text style={[styles.chipText, { color: c.onFill }]}>{label}</Text>
    </View>
  );
}

/** A passport stamp: round, dashed border in the theme color; earned stamps are filled with a tint. */
export function Stamp({ theme, label, earned = true, size = 72 }: { theme: string; label?: string; earned?: boolean; size?: number }) {
  const { theme: mode } = useTheme();
  const c = themeColor(theme);
  // Earned: the theme's tone by day, its light shade at night (the dark tones fade on the night ground, 2026-12-01).
  const line = earned ? (mode === 'dark' ? c.textDark : c.line ?? c.fill) : mode === 'dark' ? '#4A3E34' : '#D9CBBD';
  return (
    <View style={{ alignItems: 'center', gap: Space.xs, width: size + 8 }}>
      <View style={[styles.stamp, { width: size, height: size, borderRadius: size / 2, borderColor: line, backgroundColor: earned ? tint(c.fill, 0.18) : 'transparent',
                                    transform: [{ rotate: earned ? '-8deg' : '0deg' }] }]}>
        <ThemeIcon theme={theme} size={size * 0.4} color={earned ? (mode === 'dark' ? c.textDark : c.textLight) : line} />
      </View>
      {!!label && <Text style={[styles.stampLabel, { color: mode === 'dark' ? '#F3EAE0' : INK }]} numberOfLines={2}>{label}</Text>}
    </View>
  );
}

/** The dashed route motif behind a header (decorative, 30% opacity). */
export function DashedRoute({ width, height, color, style }: { width: number; height: number; color?: string; style?: StyleProp<ViewStyle> }) {
  const { colors } = useTheme();
  return (
    <Svg width={width} height={height} style={[{ position: 'absolute' }, style]} pointerEvents="none">
      <Path d={`M 4 ${height * 0.8} C ${width * 0.25} ${height * 0.1}, ${width * 0.45} ${height * 1.1}, ${width * 0.7} ${height * 0.4} S ${width - 10} ${height * 0.2}, ${width - 4} ${height * 0.5}`}
            fill="none" stroke={color ?? colors.text} strokeOpacity={0.3} strokeWidth={1.5} strokeDasharray="6 6" strokeLinecap="round" />
    </Svg>
  );
}

/** The official lockup: the app icon mark and the "hilads" wordmark (ExtraBold, the logo's orange; white on dark grounds), never plain UI text. */
export function Wordmark({ height = 28, onDark = false, mark = true }: { height?: number; onDark?: boolean; mark?: boolean }) {
  const { theme } = useTheme();
  return (
    <View style={styles.lockup} accessibilityRole="header" accessibilityLabel="Hilads">
      {mark && <Image source={LOGO} style={{ width: height, height }} contentFit="contain" />}
      {/* A logo, not text: it keeps its size like the mark beside it (never scaled by the font size setting). */}
      <Text allowFontScaling={false} style={[styles.word, { fontSize: height * 1.02, lineHeight: height * 1.1, color: onDark ? '#FFFFFF' : theme === 'dark' ? '#FF8A50' : '#BF4E34' }]}>hilads</Text>
    </View>
  );
}

/** A confetti burst for a victory moment; nothing with "reduce motion" (the caller shows a simple fade). */
export function Confetti({ run, count = 28 }: { run: boolean; count?: number }) {
  const reduced = useReducedMotion();
  const pieces = useMemo(() => Array.from({ length: count }, (_, i) => ({
    x: (i * 37) % 100, delay: (i * 53) % 300, color: ACCENTS[i % ACCENTS.length], rot: (i * 47) % 360, drift: ((i * 29) % 60) - 30,
  })), [count]);
  if (!run || reduced) return null;
  return (
    <View style={StyleSheet.absoluteFill} pointerEvents="none">
      {pieces.map((p, i) => <Piece key={i} {...p} />)}
    </View>
  );
}

function Piece({ x, delay, color, rot, drift }: { x: number; delay: number; color: string; rot: number; drift: number }) {
  const t = useSharedValue(0);
  // A burst of ~1.5 s: the pieces fall the screen's height and fade out completely (they used to
  // stop 420 pt down at 10 % opacity: a faded strip left behind the content).
  const fall = Dimensions.get('window').height;
  useEffect(() => { t.value = withDelay(delay, withTiming(1, { duration: 1500, easing: Easing.out(Easing.quad) })); }, [delay, t]);
  const st = useAnimatedStyle(() => ({
    opacity: t.value < 0.6 ? 1 : Math.max(0, (1 - t.value) / 0.4),
    transform: [{ translateY: -20 + t.value * fall }, { translateX: drift * t.value }, { rotate: `${rot + t.value * 360}deg` }],
  }));
  return <Animated.View style={[styles.piece, { left: `${x}%`, backgroundColor: color }, st]} />;
}

/** A sticker that pops in (scale 0.6 → 1, small bounce); a plain fade with "reduce motion". */
export function StickerPop({ children, play }: { children: ReactNode; play: boolean }) {
  const reduced = useReducedMotion();
  const s = useSharedValue(play ? 0 : 1);
  useEffect(() => {
    if (!play) return;
    s.value = 0;
    s.value = withTiming(1, { duration: reduced ? 150 : 420, easing: reduced ? Easing.linear : Easing.out(Easing.back(2.2)) });
  }, [play, reduced, s]);
  const st = useAnimatedStyle(() => (reduced ? { opacity: s.value } : { opacity: Math.min(1, s.value * 2), transform: [{ scale: 0.6 + s.value * 0.4 }] }));
  return <Animated.View style={st}>{children}</Animated.View>;
}

const styles = StyleSheet.create({
  sticker:    { overflow: 'hidden', alignItems: 'center', justifyContent: 'center', borderColor: '#FFFFFF', backgroundColor: '#FFFFFF',
                shadowColor: '#2A1406', shadowOpacity: 0.18, shadowRadius: 6, shadowOffset: { width: 0, height: 2 }, elevation: 3 },
  bubbleWrap: { alignSelf: 'flex-start' },
  bubble:     { shadowColor: '#2A1406', shadowOpacity: 0.12, shadowRadius: 6, shadowOffset: { width: 0, height: 2 }, elevation: 2 },
  bubbleText: { fontWeight: '800' },
  tail:       { position: 'absolute', transform: [{ rotate: '45deg' }], borderRadius: 2 },
  hl:         { fontWeight: '800', borderRadius: 6 },
  btn:        { height: 52, borderRadius: 16, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.sm, paddingHorizontal: Spacing.md },
  btnText:    { fontSize: FontSizes.body, fontWeight: '800', color: INK },
  chip:       { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.md, paddingVertical: Space.sm, borderRadius: 999 },
  chipText:   { fontSize: FontSizes.xs, fontWeight: '800' },
  stamp:      { borderWidth: 2.5, borderStyle: 'dashed', alignItems: 'center', justifyContent: 'center' },
  stampLabel: { fontSize: 11, fontWeight: '700', textAlign: 'center' },
  lockup:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  word:       { fontWeight: '800', letterSpacing: -0.9 },
  piece:      { position: 'absolute', top: 0, width: 9, height: 14, borderRadius: 2 },
});
