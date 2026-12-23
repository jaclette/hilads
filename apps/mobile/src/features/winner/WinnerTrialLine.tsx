import { useEffect, useRef } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { track } from '@/services/analytics';
import { winnerDay } from './WinnerCard';

/**
 * The daily winner trial (owner, 2026-12-23): "Today's winner sets the challenge of [day]" under Today's challenge,
 * for everyone, every day of the trial. The server sends the day (challenge.winnerSets); nothing when it doesn't.
 */
export function WinnerTrialLine({ target }: { target: string | null | undefined }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const shown = useRef<string | null>(null);
  useEffect(() => {
    if (!target || shown.current === target) return;
    shown.current = target;
    track('winner_trial_line_shown', { target });
  }, [target]);
  if (!target) return null;
  return (
    <View style={styles.row} testID="winner-trial-line" accessible accessibilityRole="text">
      <Ionicons name="trophy-outline" size={15} color={colors.primaryText} />
      <Text style={styles.text}>{t('winner.trialLine', { day: winnerDay(target) })}</Text>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  row:  { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs, paddingHorizontal: Space.md, paddingTop: Space.sm },
  text: { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.primaryText, textAlign: 'center' },
});
