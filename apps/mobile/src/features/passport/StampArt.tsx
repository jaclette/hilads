import { View, type StyleProp, type ViewStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTheme } from '@/context/ThemeContext';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor, tint } from '@/ui/joy';

/**
 * A theme stamp at its level (2026-12-03, docs/mockups/hilads_stamp_levels_mockup.html), in the theme's colour:
 * level 1 the inked stamp as before (tinted, dashed inner ring); 2 filled; 3 and 4 a double rim; 4 a star on top;
 * 5 a gold rim and a gold star. 0: not earned, a dashed outline. Readable by day and at night (the ring takes the
 * theme's light shade on the dark ground; the rim's gap takes the card's colour).
 */
export function StampArt({ theme, level, size = 58, highlight = false, rotate = 0, style }: {
  theme: string; level: number; size?: number; highlight?: boolean; rotate?: number; style?: StyleProp<ViewStyle>;
}) {
  const { colors, theme: mode } = useTheme();
  const dark = mode === 'dark';
  const tc = themeColor(theme);
  const ring = dark ? tc.textDark : tc.line ?? tc.fill;
  const ink = dark ? tc.textDark : tc.textLight;
  const icon = Math.round(size * 0.38);
  if (level <= 0) {
    return (
      <View style={[{ width: size, height: size, borderRadius: size / 2, borderWidth: 2, borderStyle: 'dashed', borderColor: highlight ? ring : colors.line,
                      alignItems: 'center', justifyContent: 'center' }, style]}>
        <ThemeIcon theme={theme} size={icon} color={highlight ? ink : colors.mutedDim} />
      </View>
    );
  }
  const filled = level >= 2;
  const gold = colors.medalGold;
  const rim = level >= 3;
  const rimColor = level >= 5 ? gold : ring;
  const gap = Math.max(2, Math.round(size * 0.05));
  const outer = rim ? size + gap * 2 + 4 : size;
  return (
    <View style={[{ width: outer, height: outer, alignItems: 'center', justifyContent: 'center', transform: [{ rotate: `${rotate}deg` }] }, style]}>
      {rim && <View style={{ position: 'absolute', width: outer, height: outer, borderRadius: outer / 2, borderWidth: level >= 5 ? 3 : 2, borderColor: rimColor }} />}
      <View style={{ width: size, height: size, borderRadius: size / 2, borderWidth: 2.5, borderColor: ring,
                     backgroundColor: filled ? tc.fill : tint(tc.fill, 0.22), alignItems: 'center', justifyContent: 'center' }}>
        <View style={{ width: size - 12, height: size - 12, borderRadius: (size - 12) / 2, borderWidth: 1.5, borderStyle: 'dashed',
                       borderColor: filled ? 'rgba(255,255,255,0.7)' : ring, alignItems: 'center', justifyContent: 'center' }}>
          <ThemeIcon theme={theme} size={icon} color={filled ? tc.onFill : ink} />
        </View>
      </View>
      {level >= 4 && (
        <View style={{ position: 'absolute', top: -2, alignSelf: 'center', width: Math.round(size * 0.34), height: Math.round(size * 0.34), borderRadius: size,
                       backgroundColor: level >= 5 ? gold : tc.fill, borderWidth: 2, borderColor: colors.bg2, alignItems: 'center', justifyContent: 'center' }}>
          <Ionicons name="star" size={Math.round(size * 0.18)} color={level >= 5 ? '#2A1C13' : tc.onFill} />
        </View>
      )}
    </View>
  );
}

/** Five pips: the stamp's level out of 5, in its colour. */
export function LevelPips({ theme, level }: { theme: string; level: number }) {
  const { colors, theme: mode } = useTheme();
  const tc = themeColor(theme);
  const on = mode === 'dark' ? tc.textDark : tc.fill;
  return (
    <View style={{ flexDirection: 'row', gap: 3 }} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {[1, 2, 3, 4, 5].map(i => <View key={i} style={{ width: 6, height: 6, borderRadius: 3, backgroundColor: i <= level ? on : colors.line }} />)}
    </View>
  );
}
