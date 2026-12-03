import { StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { useTheme } from '@/context/ThemeContext';

/**
 * The primary button's fill (DESIGN.md "Buttons", option B, 2026-12-03): a vertical gradient, ctaTop to ctaBottom,
 * under white text. Drop it as the first child of a button whose style is `ctaSurface(colors)`: it fills the pill
 * behind the label; the pill's own bottom border is the warm 3D lip. One fill for every primary CTA in the app.
 */
export function CtaFill({ radius = 999, style }: { radius?: number; style?: StyleProp<ViewStyle> }) {
  const { colors } = useTheme();
  return <LinearGradient pointerEvents="none" colors={[colors.ctaTop, colors.ctaBottom]} start={{ x: 0, y: 0 }} end={{ x: 0, y: 1 }}
                         style={[StyleSheet.absoluteFill, { borderRadius: radius }, style]} />;
}

/** The pill around a CtaFill (give the fill the same radius): the 3D lip under it and the warm shadow. */
export function ctaSurface(c: { ctaBottom: string; ctaEdge: string; shadow: string }) {
  return {
    backgroundColor: c.ctaBottom, borderBottomWidth: 3, borderBottomColor: c.ctaEdge,
    shadowColor: c.shadow, shadowOpacity: 0.18, shadowRadius: 8, shadowOffset: { width: 0, height: 4 }, elevation: 3,
  };
}
