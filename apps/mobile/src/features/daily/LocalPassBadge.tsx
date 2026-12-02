import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';

/**
 * The Local Pass mark next to an author's name (proofs, chat messages in that
 * city): a gold ticket, with "Local Pass" spelled out when `label` is set.
 */
export function LocalPassBadge({ label = false, onDark = false, tier = null }: { label?: boolean; onDark?: boolean;
  /** The Local Pass tier (2026-12-03): its short word ("Insider") next to the mark, never a sentence. */
  tier?: string | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const tierWord = tier ? t(`passport.levels.tier.${tier}`, { ns: 'me' }) : null;
  return (
    <View style={[styles.pill, onDark && styles.pillDark]} accessible accessibilityLabel={tierWord ? `${t('localPass.badgeA11y')}: ${tierWord}` : t('localPass.badgeA11y')}>
      <Ionicons name={tierWord ? 'ribbon' : 'ticket'} size={11} color={onDark ? colors.white : colors.gold} />
      {(label || tierWord) && <Text style={[styles.text, onDark && styles.textDark]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{tierWord ?? t('localPass.name')}</Text>}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  pill:     { alignSelf: 'center', flexDirection: 'row', alignItems: 'center', gap: Space.xs, borderRadius: Radius.full, borderWidth: 1,
              borderColor: c.gold, paddingHorizontal: Space.sm, paddingVertical: 1 },
  pillDark: { backgroundColor: c.photoControl, borderColor: c.photoControl },
  text:     { fontSize: FontSizes.tiny, fontWeight: '800', color: c.gold },
  textDark: { color: c.white },
});
