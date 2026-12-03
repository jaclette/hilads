import { StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { useTheme } from '@/context/ThemeContext';

/**
 * The primary button's fill (DESIGN.md "Buttons", option A, 2026-12-03): one flat orange (ctaTop = ctaBottom; the
 * gradient call stays so a palette may still shade it) under white text. Drop it as the first child of a button whose style is `ctaSurface(colors)`: it fills the pill
 * behind the label; the pill's own bottom border is the warm 3D lip. One fill for every primary CTA in the app.
 */
export function CtaFill({ radius = 999, style }: { radius?: number; style?: StyleProp<ViewStyle> }) {
  const { colors } = useTheme();
  return <LinearGradient pointerEvents="none" colors={[colors.ctaTop, colors.ctaBottom]} start={{ x: 0, y: 0 }} end={{ x: 0, y: 1 }}
                         style={[StyleSheet.absoluteFill, { borderRadius: radius }, style]} />;
}

/**
 * The pill around a CtaFill (give the fill the same radius). Option A (2026-12-03): flat, no ledge, only a soft
 * diffuse shadow in the orange (CSS 0 6px 16px rgba(226,99,28,.32); black on the night ground).
 */
export function ctaSurface(c: { ctaBottom: string; ctaEdge: string; shadow: string }) {
  return {
    backgroundColor: c.ctaBottom,
    shadowColor: c.ctaEdge, shadowOpacity: 0.32, shadowRadius: 16, shadowOffset: { width: 0, height: 6 }, elevation: 4,
  };
}
