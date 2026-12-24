import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Card, IconButton } from '@/ui';
import { answerPushAsk, canAskPush, markPushAskShown, pushBlocked } from './pushAsk';

/**
 * Today, from the day after sign-up (owner, 2026-12-24: "day 2"): a small card for an account whose notifications
 * are not on (no device token), our own ask before the system's. Yes asks the system (or opens Settings when it
 * already said no for good); Not now or the cross closes it and counts as a refusal. One card a day, three refusals
 * at most, shared with the other moments (pushAsk.ts). `today`: the challenge day shown (YYYY-MM-DD).
 */
export function PushAskTodayCard({ today }: { today: string | null }) {
  const { t } = useTranslation('common');
  const styles = useThemedStyles(makeStyles);
  const { account } = useApp();
  const [show, setShow] = useState(false);
  const [blocked, setBlocked] = useState(false);
  const checked = useRef<string | null>(null);
  const id = account?.id ?? null;
  const day2 = !!id && !!today && !!account?.signup_day && today > account.signup_day;

  useEffect(() => {
    if (!day2 || !id || checked.current === `${id}|${today}`) return;
    checked.current = `${id}|${today}`;
    void (async () => {
      if (!(await canAskPush(id, 'day2'))) return;
      setBlocked(await pushBlocked());
      await markPushAskShown(id, 'day2');
      setShow(true);
    })();
  }, [day2, id, today]);

  if (!show || !id) return null;
  const answer = (choice: 'yes' | 'no') => { setShow(false); void answerPushAsk(id, 'day2', choice); };

  return (
    <Card variant="ticket" style={styles.card}>
      <View style={styles.head} testID="push-ask-today">
        <View style={styles.texts}>
          <Text style={styles.title} accessibilityRole="header">{t('pushAsk.day2Title')}</Text>
          <Text style={styles.body}>{blocked ? t('pushAsk.blockedNote') : t('pushAsk.day2Body')}</Text>
        </View>
        <IconButton icon="close" label={t('pushAsk.notNow')} onPress={() => answer('no')} testID="push-ask-today-close" />
      </View>
      <Button label={blocked ? t('pushAsk.openSettings') : t('pushAsk.day2Yes')} onPress={() => answer('yes')} testID="push-ask-today-yes" />
    </Card>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:  { padding: Space.lg, gap: Space.md },
  head:  { flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm },
  texts: { flex: 1, gap: Space.xs },
  title: { ...Type.title, color: c.text },
  body:  { ...Type.body, color: c.muted },
});
