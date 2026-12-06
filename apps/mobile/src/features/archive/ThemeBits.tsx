import { Text, View, StyleSheet } from 'react-native';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Tappable } from '@/ui';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor } from '@/ui/joy';
import { themeName } from '@/features/daily/themes';

/**
 * All challenges' theme pieces (2026-12-01): every theme shows in its own pair (THEME_COLORS tint + tone), always
 * with its icon or name beside the colour (never colour alone).
 */

/** A theme tag: the tint ground, the icon and the name in the tone. */
export function ThemeTag({ theme, special, label, small = false }: { theme: string | null | undefined; special?: string | null; label?: string; small?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const tc = themeColor(theme);
  return (
    <View style={[styles.tag, small && styles.tagSmall, { backgroundColor: tc.tint }]}>
      <ThemeIcon theme={theme} special={special} size={small ? 13 : 15} color={tc.tone} />
      <Text style={[styles.tagText, small && styles.tagTextSmall, { color: tc.tone }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>
        {label ?? themeName(theme)}
      </Text>
    </View>
  );
}

/** A filter chip: All, or a theme (its tint, the tone filled when selected). 44 pt tall. */
export function ThemeChip({ theme, label, selected, onPress }: { theme: string | null; label: string; selected: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const tc = theme ? themeColor(theme) : null;
  const ground = tc ? (selected ? tc.tone : tc.tint) : undefined;
  const ink = tc ? (selected ? '#FFFFFF' : tc.tone) : undefined;
  return (
    <Tappable onPress={onPress} style={[styles.chip, !tc && (selected ? styles.allOn : styles.all), tc && { backgroundColor: ground }]}
              accessibilityRole="button" accessibilityState={{ selected }} accessibilityLabel={label}>
      {!!theme && <ThemeIcon theme={theme} size={15} color={ink as string} />}
      <Text style={[styles.chipText, !tc && (selected ? styles.allTextOn : styles.allText), tc && { color: ink }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{label}</Text>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  tag:          { flexDirection: 'row', alignItems: 'center', gap: Space.xs, alignSelf: 'flex-start', borderRadius: Radius.control,
                  paddingHorizontal: Space.sm, paddingVertical: 3 },
  tagSmall:     { paddingHorizontal: 7, paddingVertical: 2 },
  tagText:      { ...Type.caption, fontSize: 13, fontWeight: '800' },
  tagTextSmall: { fontSize: 13, fontWeight: '800' },   // repeated: a variant without its weight turns Regular on small phones (scaling.ts)
  chip:         { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 44, paddingHorizontal: Space.md, borderRadius: Radius.control },
  chipText:     { ...Type.caption, fontSize: 14, fontWeight: '800' },
  all:          { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
  allOn:        { backgroundColor: c.selected },
  allText:      { color: c.text },
  allTextOn:    { color: c.onSelected },
});
