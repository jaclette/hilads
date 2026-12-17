import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { Button, Card } from '@/ui';
import type { InviteBonus } from './contest';

/**
 * The invite bonus on Trip (2026-12-17, owner): the rule (Admin's values) and, for an account, its progress: one slot per
 * friend up to the cap (the last carries the crew bonus), "2 of 5 friends · 20 points", the friends credited who don't
 * count yet, and the last day a friend can be credited. A guest sees the rule and a sign-up button.
 */
export function InviteProgress({ bonus: b, lastDay, signedIn, onInvite }: {
  bonus: InviteBonus; lastDay: string; signedIn: boolean;
  /** The share button's action; absent = no button (the invite screen has its own). */
  onInvite?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const friends = b.friends ?? 0;
  return (
    <View testID="invite-progress"><Card style={styles.card}>
      <Text style={styles.title} accessibilityRole="header">{t('trip.inviteBonus.title')}</Text>
      <Text style={styles.text}>{t('trip.inviteBonus.rule', { n: b.points, cap: b.cap, crew: b.crewPoints, max: b.max })}</Text>
      {signedIn && (
        <>
          <View style={styles.slots} accessible accessibilityLabel={t('trip.inviteBonus.progress', { friends, cap: b.cap, points: b.earned ?? 0 })}>
            {Array.from({ length: b.cap }).map((_, i) => {
              const ok = i < friends;
              return (
                <View key={i} style={[styles.slot, ok && styles.slotOn]}>
                  {ok ? <Ionicons name="checkmark" size={18} color={colors.green} />
                    : i === b.cap - 1 && b.crewPoints > 0 ? <Text style={styles.slotBonus}>+{b.crewPoints}</Text>
                    : <Ionicons name="add" size={16} color={colors.muted} />}
                </View>
              );
            })}
          </View>
          <Text style={styles.progress} testID="invite-progress-line">{t('trip.inviteBonus.progress', { friends, cap: b.cap, points: b.earned ?? 0 })}</Text>
          {(b.pending ?? 0) > 0 && <Text style={styles.muted}>{t('trip.inviteBonus.pending', { n: b.pending ?? 0 })}</Text>}
        </>
      )}
      <Text style={styles.muted}>{b.open ? t('trip.inviteBonus.until', { date: lastDay }) : t('trip.inviteBonus.closed')}</Text>
      {!!onInvite && b.open && (signedIn ? friends < b.cap : true) && (
        <Button variant="secondary" icon="share-outline" size="sm" testID="invite-progress-share"
                label={t(signedIn ? 'trip.celebrate.inviteShare' : 'trip.friends.locked')} onPress={onInvite} />
      )}
    </Card></View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { padding: Space.md, gap: Space.sm },
  title:     { ...Type.label, color: c.text },
  text:      { ...Type.body, color: c.text },
  progress:  { ...Type.body, fontWeight: '800', color: c.text },
  muted:     { ...Type.caption, color: c.muted },
  slots:     { flexDirection: 'row', gap: Space.xs },
  slot:      { flex: 1, height: 38, borderRadius: 12, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
  slotOn:    { borderStyle: 'solid', borderColor: c.green, backgroundColor: c.localBg },
  slotBonus: { ...Type.caption, fontWeight: '900', color: c.primaryText },
});
