import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import i18n from '@/i18n';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Card } from '@/ui';
import { track } from '@/services/analytics';
import { dayMonth } from './contest';
import { useContestOverview } from './useContestTab';
import { requestAccountSheet } from './accountRequest';

const HIDDEN_UNTIL = 'hilads_guest_reminder_hidden_until';
const DAY_MS = 24 * 3600 * 1000;
/** The 10 points line goes on January 1, 14:00 UTC (owner), whatever the bonus deadline says. */
const BONUS_LINE_UNTIL = Date.parse('2027-01-01T14:00:00Z');

/**
 * The guest reminder (2026-12-21, owner): an install with no account, while the guessing teaser runs, sees this card on
 * Today. "Your guess is waiting" (a guess made) or "Guess the destination" (none yet: the guess first, then the
 * account sheet, on Trip). The 10 points sentence shows while the early guess bonus can still be earned and before
 * January 1, 14:00 UTC. "Not now" hides it for 24 hours on this phone.
 * Events: guest_reminder_shown / tapped / dismissed {guessed}; guest_reminder_account_created on Trip.
 */
export function GuestReminderCard() {
  const { t } = useTranslation('me');
  const styles = useThemedStyles(makeStyles);
  const router = useRouter();
  const { account } = useApp();
  const data = useContestOverview();
  const [hidden, setHidden] = useState<boolean | null>(null);
  const shown = useRef(false);

  useEffect(() => {
    AsyncStorage.getItem(HIDDEN_UNTIL).then(v => setHidden(!!v && Number(v) > Date.now())).catch(() => setHidden(false));
  }, []);

  const s = data?.season;
  const tz = data?.teaser;
  const live = !account && hidden === false && !!s && s.phase === 'teaser' && !!tz && s.tab?.entrances !== false;
  const guessed = !!tz?.myGuess;

  useEffect(() => {
    if (live && !shown.current) { shown.current = true; track('guest_reminder_shown', { guessed }); }
  }, [live, guessed]);

  if (!live) return null;

  const gb = data?.guessBonus ?? null;
  const now = Date.now();
  const bonus = !!gb?.open && now < BONUS_LINE_UNTIL && now < Date.parse(gb.deadline);
  const body = bonus
    ? t('trip.reminder.bodyBonus', { date: dayMonth(gb!.deadline.slice(0, 10), i18n.language, 'long'), n: gb!.points })
    : t('trip.reminder.body');

  const open = () => {
    track('guest_reminder_tapped', { guessed });
    requestAccountSheet('reminder');
    router.push('/(tabs)/trip' as never);
  };
  const notNow = () => {
    track('guest_reminder_dismissed', { guessed });
    setHidden(true);
    AsyncStorage.setItem(HIDDEN_UNTIL, String(Date.now() + DAY_MS)).catch(() => {});
  };

  return (
    <Card variant="ticket" style={styles.card}>
      <View style={styles.texts} testID="guest-reminder">
        <Text style={styles.title} accessibilityRole="header">{t(guessed ? 'trip.reminder.title' : 'trip.reminder.titleGuess')}</Text>
        <Text style={styles.body}>{body}</Text>
      </View>
      <Button label={t(guessed ? 'trip.reminder.cta' : 'trip.reminder.ctaGuess')} onPress={open} testID="guest-reminder-cta" />
      <Button label={t('trip.reminder.notNow')} variant="link" size="sm" onPress={notNow} style={styles.notNow} testID="guest-reminder-not-now" />
    </Card>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:   { padding: Space.lg, gap: Space.md },
  texts:  { gap: Space.xs },
  title:  { ...Type.title, color: c.text },
  body:   { ...Type.body, color: c.muted },
  notNow: { alignSelf: 'center', marginTop: -Space.xs },
});
