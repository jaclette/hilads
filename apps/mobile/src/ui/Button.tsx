import { ActivityIndicator, Text, StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Space, Border, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Tappable } from './Tappable';
import { CtaFill, ctaSurface } from './CtaFill';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

/**
 * Button (DESIGN.md "Buttons", option A, 2026-12-03): a pill. primary = one flat, lighter orange (#E86520) with a
 * white 19 px / 800 label and a soft orange shadow, no ledge (CtaFill + ctaSurface), one per screen; secondary = white (the card) with terracotta text, a thin peach outline
 * and the warm shadow; danger = red outline (delete); link = primary text. md 52 high, sm 44. Pressed: scale 0.97 +
 * haptic (Tappable); disabled 50%; loading = spinner in the label's color.
 */
export function Button({ label, onPress, variant = 'primary', size = 'md', icon, loading = false, disabled = false, style, accessibilityLabel, testID, maxFontSizeMultiplier }: {
  label: string;
  onPress: () => void;
  variant?: 'primary' | 'secondary' | 'danger' | 'link';
  size?: 'md' | 'sm';
  icon?: IconName;
  loading?: boolean;
  disabled?: boolean;
  style?: StyleProp<ViewStyle>;
  accessibilityLabel?: string;
  testID?: string;
  /** A cap on the label's text scaling, for a button in a tight row (a header: 1.3, like its other controls). */
  maxFontSizeMultiplier?: number;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const color = variant === 'primary' ? colors.onCtaFill : variant === 'secondary' ? colors.primaryText : variant === 'danger' ? colors.red : colors.primaryText;
  return (
    <Tappable
      style={[styles.base, variant !== 'link' && (size === 'sm' ? styles.sm : styles.md), styles[variant], disabled && styles.disabled, style]}
      onPress={onPress}
      disabled={disabled || loading}
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel}
      testID={testID}
      accessibilityState={{ disabled: disabled || loading, busy: loading }}
    >
      {variant === 'primary' && <CtaFill />}
      {loading ? <ActivityIndicator color={color} /> : (
        <>
          {icon && <Ionicons name={icon} size={IconSize.md} color={color} />}
          {/* A full-size button wraps its label on two lines rather than cutting it (the Whole Words rule, 2026-12-02); a small one stays on one. */}
          <Text style={[styles.label, size === 'sm' || variant === 'link' ? styles.labelSm : null, variant === 'primary' && styles.labelPrimary, { color }]} numberOfLines={size === 'sm' ? 1 : 2} maxFontSizeMultiplier={maxFontSizeMultiplier}>{label}</Text>
        </>
      )}
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  base:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.sm, minHeight: 44 },
  md:        { minHeight: 52, borderRadius: Radius.control, paddingHorizontal: Space.xl, paddingVertical: Space.xs },
  sm:        { minHeight: 44, borderRadius: Radius.control, paddingHorizontal: Space.lg },
  primary:   ctaSurface(c),
  // White, terracotta text, a thin peach outline, the warm shadow (rest) and a peach lip.
  secondary: { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.primaryTint, borderBottomWidth: 3, borderBottomColor: c.primaryTint,
               shadowColor: c.shadow, shadowOpacity: 0.07, shadowRadius: 10, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  danger:    { borderWidth: Border, borderColor: c.red },
  link:      {},
  disabled:  { opacity: 0.5 },
  label:     { ...Type.label, flexShrink: 1, textAlign: 'center' },
  labelSm:   { ...Type.body, fontWeight: '800' },
  // White on the flat orange is 3.33:1: AA only as large text (≥ 18.66 px bold), so the primary label is 19 px / 800.
  labelPrimary: { fontSize: 19, lineHeight: 24, fontWeight: '800' },
});
