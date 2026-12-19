import { Text, View, StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Space, Border, FontSizes, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { ThemeIcon } from './ThemeIcon';
import { themeColor } from './joy';
import { Tappable } from './Tappable';

/**
 * Chip, always full radius.
 * - tint: a label on a tinted ground (theme, rank; `tone="local"` for "Validated by a local").
 * - filter: a tappable choice (map themes), as wide as its label; `selected` fills it with the shared peach (the One
 *   Peach Rule, owner decision 2026-12-01), a theme's icon keeping its own colour; `badge` adds a small tag ("Today").
 * - outline: a tag with a line border (dish tags).
 * `theme` shows a theme's icon (ThemeIcon) instead of `icon`.
 */
export function Chip({ label, variant = 'tint', tone = 'primary', icon, theme, special, selected = false, badge, dot = false, onPress, style }: {
  label: string;
  variant?: 'tint' | 'filter' | 'outline';
  tone?: 'primary' | 'local';
  icon?: React.ComponentProps<typeof Ionicons>['name'];
  theme?: string | null;
  /** A special day's icon (with theme "special"). */
  special?: string | null;
  selected?: boolean;
  badge?: string | null;
  /** A small orange dot after the label (filter chips: something new behind it). */
  dot?: boolean;
  onPress?: () => void;
  style?: StyleProp<ViewStyle>;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();

  if (variant === 'filter') {
    // Selected is peach for every filter; a theme's icon keeps its theme colour (the pins' colour on the Map).
    const tc = selected && theme && theme !== 'special' ? themeColor(theme) : null;
    return (
      <Tappable style={[styles.filter, selected && styles.filterOn, style]} onPress={onPress} hitSlop={{ top: 4, bottom: 4 }} accessibilityRole="button"
                accessibilityState={{ selected }}>
        {!!theme && <ThemeIcon theme={theme} special={special} size={IconSize.sm} color={tc ? (tc.line ?? tc.fill) : selected ? colors.onSelected : colors.primaryText} />}
        {/* Chrome: grows with the reading size up to 130% (at 200% a row of filters fit two and a half). */}
        <Text style={[styles.filterText, selected && styles.filterTextOn]} maxFontSizeMultiplier={1.3}>{label}</Text>
        {!!badge && <Text style={[styles.badge, selected && styles.badgeOn]} maxFontSizeMultiplier={1.3}>{badge}</Text>}
        {dot && !badge && <View style={styles.dot} />}
      </Tappable>
    );
  }
  if (variant === 'outline') {
    return <View style={[styles.outline, style]}><Text style={styles.outlineText}>{label}</Text></View>;
  }
  const local = tone === 'local';
  const color = local ? colors.localText : colors.primaryOnTint;
  return (
    <View style={[styles.tint, local && styles.tintLocal, style]}>
      {theme ? <ThemeIcon theme={theme} special={special} size={14} color={color} /> : icon && <Ionicons name={icon} size={14} color={color} />}
      <Text style={[styles.tintText, { color }]}>{label}</Text>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  dot:          { width: 8, height: 8, borderRadius: 4, backgroundColor: c.primary },
  tint:         { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 28, paddingHorizontal: Space.md, borderRadius: Radius.full, backgroundColor: c.primaryTint },
  tintLocal:    { backgroundColor: c.localBg },
  tintText:     { ...Type.caption, fontWeight: '700' },
  filter:       { height: 38, flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.lg, borderRadius: Radius.control,
                  borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  filterOn:     { backgroundColor: c.selected, borderColor: c.selected },
  filterText:   { ...Type.body, fontWeight: '600', color: c.text },
  filterTextOn: { fontWeight: '800', color: c.onSelected },
  // iOS draws no Text at all with a radius over half its height and overflow hidden: a fixed radius.
  badge:        { fontSize: FontSizes.tiny, fontWeight: '700', color: c.primaryOnTint, backgroundColor: c.primaryTint, borderRadius: 9,
                  paddingHorizontal: Space.sm, paddingVertical: Space.xxs, overflow: 'hidden' },
  badgeOn:      { color: c.onSelected, backgroundColor: c.bg2 },
  outline:      { borderWidth: Border, borderColor: c.line, borderRadius: Radius.full, paddingHorizontal: Space.md, paddingVertical: Space.xs },
  outlineText:  { ...Type.caption, color: c.text },
});
