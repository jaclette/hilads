import { useEffect, useRef, useState } from 'react';
import { AppState, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Type, Radius, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Sheet } from '@/ui';
import { socket } from '@/lib/socket';
import { useCelebrationTurn } from '@/lib/celebrationQueue';
import { fetchFirstLike } from '@/api/notifications';
import {
  answerPushAsk, askPush, canAskPush, finishPushAsk, markPushAskShown, onPushAsk, pushBlocked, type PushAskRequest,
} from './pushAsk';

/**
 * Our own card before the system's notification request (owner, 2026-12-24): "Want to know when someone likes your
 * photo?" after the first photo, "[name] liked your photo. Get told next time?" once a first like is there. Yes asks
 * the system (or opens the phone's settings when it already said no for good); Not now counts as a refusal.
 * Mounted once at the root; the moments call askPush (pushAsk.ts).
 */
export function PushAskHost() {
  const { t } = useTranslation('common');
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { account } = useApp();
  const [req, setReq] = useState<PushAskRequest | null>(null);
  const [blocked, setBlocked] = useState(false);
  const answered = useRef(false);

  useEffect(() => onPushAsk(r => {
    setReq(r);
    answered.current = false;
    if (r && account?.id) {
      void markPushAskShown(account.id, r.moment);
      void pushBlocked().then(setBlocked);
    }
  }), [account?.id]);

  const answer = async (choice: 'yes' | 'no') => {
    if (!req || answered.current) return;
    answered.current = true;
    const moment = req.moment;
    setReq(null);
    // The sheet goes first: the system dialog never opens over a closing sheet.
    await new Promise(r => setTimeout(r, 350));
    if (account?.id) await answerPushAsk(account.id, moment, choice);
    finishPushAsk();
  };

  const title = req?.moment === 'first_like'
    ? t('pushAsk.firstLikeTitle', { name: req.name ?? '' })
    : t('pushAsk.firstPhotoTitle');

  return (
    <Sheet visible={!!req} onClose={() => { void answer('no'); }} closeLabel={t('pushAsk.notNow')}>
      <View style={styles.body} testID="push-ask">
        <View style={styles.icon}><Ionicons name={req?.moment === 'first_like' ? 'heart' : 'notifications'} size={26} color={colors.primaryOnTint} /></View>
        <Text style={styles.title} accessibilityRole="header">{title}</Text>
        {blocked && <Text style={styles.note}>{t('pushAsk.blockedNote')}</Text>}
        <Button label={blocked ? t('pushAsk.openSettings') : t('pushAsk.yes')} onPress={() => { void answer('yes'); }} style={styles.wide} testID="push-ask-yes" />
        <Button label={t('pushAsk.notNow')} variant="link" size="sm" onPress={() => { void answer('no'); }} testID="push-ask-no" />
      </View>
    </Sheet>
  );
}

/**
 * The first like (2026-12-24): looked for when Today opens, when the app comes back, and when a like notification
 * arrives while the app is open; the card then waits its turn behind other popups (celebrationQueue). Mounted on Today.
 */
export function FirstLikeAsk() {
  const { account } = useApp();
  const [name, setName] = useState<string | null>(null);
  const busy = useRef(false);
  const id = account?.id ?? null;

  useEffect(() => {
    if (!id) return undefined;
    const look = async () => {
      if (busy.current) return;
      busy.current = true;
      try {
        if (!(await canAskPush(id, 'first_like'))) return;
        const like = await fetchFirstLike().catch(() => null);
        if (like?.name) setName(like.name);
      } finally { busy.current = false; }
    };
    void look();
    const sub = AppState.addEventListener('change', st => { if (st === 'active') void look(); });
    const onNotif = (data: Record<string, unknown>) => { if (data.type === 'daily_vote') void look(); };
    const off1 = socket.on('notification', onNotif);
    const off2 = socket.on('newNotification', onNotif);
    return () => { sub.remove(); off1(); off2(); };
  }, [id]);

  const turn = useCelebrationTurn('push_first_like', !!name);
  useEffect(() => {
    if (!turn || !name) return;
    void askPush(id, 'first_like', name).then(() => setName(null));
  }, [turn]); // eslint-disable-line react-hooks/exhaustive-deps
  return null;
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  body:  { alignItems: 'center', gap: Space.md, paddingHorizontal: Space.lg, paddingTop: Space.sm, paddingBottom: Space.lg },
  icon:  { width: 56, height: 56, borderRadius: Radius.full, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  title: { ...Type.title, color: c.text, textAlign: 'center' },
  note:  { ...Type.body, color: c.muted, textAlign: 'center' },
  wide:  { alignSelf: 'stretch' },
});
