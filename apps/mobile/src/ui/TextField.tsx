import { useRef, useState, type ReactNode } from 'react';
import { Text, TextInput, TouchableOpacity, View, StyleSheet, type TextInputProps } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Space, Border, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useNextField } from './keyboard';
import type { TextInputInstance } from 'react-native';

/**
 * Text input. "search": a pill with a search icon and a clear button (map).
 * "field": a labelled form field, primary border on focus, error line below;
 * `prefix` sits before the text ("@"), `right` after it (password eye, status).
 * A one-line field gets "Next" (the next field) or "Done" (the last one) unless
 * the screen sets its own return key (Send, Search...).
 */
export function TextField({ variant = 'field', label, error, onClear, clearLabel, prefix, right, ...input }: TextInputProps & {
  variant?: 'field' | 'search';
  label?: string;
  error?: string | null;
  onClear?: () => void;
  clearLabel?: string;
  prefix?: string;
  right?: ReactNode;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const [focused, setFocused] = useState(false);
  const ref = useRef<TextInputInstance>(null);
  const next = useNextField(ref);
  const auto = variant === 'field' && !input.multiline && input.returnKeyType === undefined;

  if (variant === 'search') {
    return (
      <View style={styles.search}>
        <Ionicons name="search-outline" size={20} color={colors.muted} />
        <TextInput style={styles.searchInput} placeholderTextColor={colors.muted} maxFontSizeMultiplier={1.3} {...input} />
        {!!input.value && onClear && (
          <TouchableOpacity onPress={onClear} hitSlop={10} accessibilityRole="button" accessibilityLabel={clearLabel}>
            <Ionicons name="close-circle" size={20} color={colors.muted} />
          </TouchableOpacity>
        )}
      </View>
    );
  }
  return (
    <View style={styles.fieldWrap}>
      {!!label && <Text style={styles.label}>{label}</Text>}
      <View style={[styles.field, input.multiline && styles.multiline, focused && styles.focused, !!error && styles.errorBorder]}>
        {!!prefix && <Text style={styles.prefix}>{prefix}</Text>}
        <TextInput
          ref={ref}
          style={[styles.input, input.multiline && styles.inputMultiline]}
          placeholderTextColor={colors.mutedDim}
          accessibilityLabel={input.accessibilityLabel ?? label}
          {...(auto ? next : null)}
          {...input}
          {...(auto ? { onSubmitEditing: (e: Parameters<NonNullable<TextInputProps['onSubmitEditing']>>[0]) => {
            // Done on the last field also submits the form when the screen asks for it.
            if (next.returnKeyType === 'done') input.onSubmitEditing?.(e);
            next.onSubmitEditing?.(e);
          } } : null)}
          onFocus={e => { setFocused(true); input.onFocus?.(e); }}
          onBlur={e => { setFocused(false); input.onBlur?.(e); }}
        />
        {right}
      </View>
      {!!error && <Text style={styles.error}>{error}</Text>}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  search:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, height: 48, paddingHorizontal: Space.lg, borderRadius: Radius.full,
                 borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  searchInput: { flex: 1, fontSize: FontSizes.body, fontWeight: '500', color: c.text, paddingVertical: 0 },
  fieldWrap:   { gap: Space.sm },
  label:       { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
  field:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48, paddingHorizontal: Space.lg, borderRadius: Radius.button,
                 borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  multiline:   { minHeight: 96, alignItems: 'flex-start' },
  prefix:      { fontSize: FontSizes.md, fontWeight: '600', color: c.muted },
  input:       { flex: 1, minHeight: 46, paddingVertical: Space.md, fontSize: FontSizes.md, fontWeight: '400', color: c.text },
  inputMultiline: { textAlignVertical: 'top' },
  focused:     { borderColor: c.primary },
  errorBorder: { borderColor: c.red },
  error:       { fontSize: FontSizes.xs, fontWeight: '600', color: c.red },
});
