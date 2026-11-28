import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Wordmark } from '@/ui/joy';

/**
 * Today's brand line (SPEC 9.3 / 9.9, DESIGN.md): the official "hilads"
 * wordmark (the logo's own orange, never UI text; the mark is the header's
 * logo just above) and "Play local. Compare global." in muted Medium, in the
 * header under the logo row, so it stays on screen while the content scrolls.
 * For everyone, guests and signed in. The tagline wraps by whole words when it
 * doesn't fit (long locales, large text), its scaling capped at 1.4x like a screen subtitle.
 */
export function BrandLine() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  return (
    <View style={styles.row} accessible accessibilityRole="header" accessibilityLabel={`Hilads. ${t('firstLaunch')}`}>
      <Wordmark height={16} mark={false} />
      <Text style={styles.tagline} maxFontSizeMultiplier={1.4}>{t('firstLaunch')}</Text>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  row:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginTop: 0, marginBottom: Space.sm },
  tagline: { flexShrink: 1, ...Type.caption, fontWeight: '500', color: c.muted },
});
