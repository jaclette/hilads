import { Pressable, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';

/**
 * "Your passport is missing a photo" (owner, 2026-12-19, docs/mockups/passport-incomplete.html): at the top of
 * the Passport tab while the profile has no photo or no bio. Two rows, checked when done: Add your photo (opens
 * the photo picker), Write a few words (opens About me, ready to type). The close hides it (useProfileCompletion).
 */
export function CompletionCard({ hasUsername = true, hasPhoto, hasBio, onUsername, onPhoto, onBio, onClose }: {
  hasUsername?: boolean; hasPhoto: boolean; hasBio: boolean; onUsername?: () => void; onPhoto: () => void; onBio: () => void; onClose: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const row = (done: boolean, label: string, onPress: () => void, last: boolean, testID: string) => (
    <Pressable onPress={onPress} style={({ pressed }) => [styles.row, !last && styles.rowLine, pressed && styles.pressed]}
               accessibilityRole="button" accessibilityState={{ checked: done }} accessibilityLabel={label} testID={testID}>
      <View style={[styles.check, done && styles.checkDone]}>
        {done && <Ionicons name="checkmark" size={15} color={colors.onCtaFill} />}
      </View>
      <Text style={[styles.rowText, done && styles.rowDone]} maxFontSizeMultiplier={1.5}>{label}</Text>
      {!done && <Ionicons name="chevron-forward" size={18} color={colors.primaryOnTint} />}
    </Pressable>
  );
  return (
    <View style={styles.card} testID="completion-card">
      <Pressable onPress={onClose} style={styles.close} hitSlop={8} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })} testID="completion-close">
        <Ionicons name="close" size={16} color={colors.muted} />
      </Pressable>
      <Text style={styles.title} accessibilityRole="header" maxFontSizeMultiplier={1.4}>{t(!hasPhoto ? 'completion.titlePhoto' : !hasBio ? 'completion.titleBio' : 'completion.pickUsername')}</Text>
      <Text style={styles.why} maxFontSizeMultiplier={1.5}>{t('completion.why')}</Text>
      {/* Pick your username (2026-12-21): only while it's still the generated one, above photo and bio. */}
      {!hasUsername && onUsername && row(false, t('completion.pickUsername'), onUsername, false, 'completion-username')}
      {row(hasPhoto, t('completion.addPhoto'), onPhoto, false, 'completion-photo')}
      {row(hasBio, t('completion.writeWords'), onBio, true, 'completion-bio')}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { backgroundColor: c.bg2, borderWidth: 2, borderColor: c.primaryOnTint, borderRadius: Radius.card, paddingTop: Space.md, paddingHorizontal: Space.md, paddingBottom: Space.xs },
  close:     { position: 'absolute', top: Space.sm, right: Space.sm, width: 32, height: 32, borderRadius: 16, backgroundColor: c.bg, alignItems: 'center', justifyContent: 'center', zIndex: 1 },
  title:     { ...Type.label, fontSize: 17, fontWeight: '800', color: c.text, paddingRight: 40 },
  why:       { ...Type.caption, color: c.muted, marginTop: Space.xs, marginBottom: Space.xs },
  row:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 44, paddingVertical: Space.sm },
  rowLine:   { borderBottomWidth: 1, borderBottomColor: c.line },
  pressed:   { opacity: 0.7 },
  check:     { width: 24, height: 24, borderRadius: 12, borderWidth: 2, borderColor: c.primaryOnTint, alignItems: 'center', justifyContent: 'center' },
  checkDone: { backgroundColor: c.ctaTop, borderColor: c.ctaTop },
  rowText:   { ...Type.body, fontWeight: '700', color: c.text, flex: 1 },
  rowDone:   { color: c.muted, textDecorationLine: 'line-through' },
});
