import { StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Radius, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Tappable } from '@/ui';
import type { FriendToday } from '@/api/friendsToday';
import { nudge } from './today';

/** "Nudge" a friend who hasn't posted today (one per friend per day); "Nudged" after. Nothing once they posted. */
export function NudgeButton({ friend, where, big = false }: { friend: FriendToday; where: string; big?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  if (friend.posted) return null;
  // Muted me, or turned these pushes off: no button at all (the server says canNudge false, never nudged).
  if (!friend.canNudge && !friend.nudged) return null;
  const done = friend.nudged;
  return (
    <Tappable style={[styles.nudge, big && styles.big, done && styles.done]} disabled={done} accessibilityRole="button"
              accessibilityState={{ disabled: done }} testID={`nudge-${friend.user.id}`} onPress={() => nudge(friend.user.id, where)}>
      {big && <Ionicons name={done ? 'checkmark' : 'notifications-outline'} size={17} color={styles.text.color} />}
      <Text style={[styles.text, big && styles.textBig]} numberOfLines={1} maxFontSizeMultiplier={1.3}>
        {done ? t('friendsToday.nudged') : t('friendsToday.nudge')}
      </Text>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  nudge:   { minHeight: 32, borderRadius: Radius.control, backgroundColor: c.primaryTint, paddingHorizontal: 12,
             alignItems: 'center', justifyContent: 'center', flexDirection: 'row', gap: 6 },
  big:     { minHeight: 46, paddingHorizontal: 18 },
  done:    { opacity: 0.65 },
  text:    { fontSize: 13, fontWeight: '800', color: c.primaryOnTint },
  textBig: { fontSize: 15 },
});
