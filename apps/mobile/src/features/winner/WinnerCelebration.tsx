import { useEffect, useRef, useState } from 'react';
import { Modal, Text, View, StyleSheet, Pressable } from 'react-native';
import { useRouter } from 'expo-router';
import { requestStoreReview } from '@/features/review/review';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as Haptics from 'expo-haptics';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Spacing, Colors } from '@/constants';
import { Button } from '@/ui';
import { Photo } from '@/ui/Photo';
import { Confetti } from '@/ui/joy';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { useApp } from '@/context/AppContext';
import { track } from '@/services/analytics';
import { useCelebrationTurn } from '@/lib/celebrationQueue';
import { markWinnerSeen } from '@/api/daily';
import { refreshWinner, useWinner } from './useWinner';
import { winnerDay } from './WinnerCard';

/** "until tomorrow, 9:00": the deadline's time on the phone's clock. */
function untilLabel(deadline: number | null, lang: string): string {
  if (!deadline) return '';
  const d = new Date(deadline * 1000);
  const time = d.toLocaleTimeString(lang, { hour: 'numeric', minute: '2-digit' });
  const today = new Date();
  const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1);
  return d.toDateString() === tomorrow.toDateString() ? `tomorrow|${time}` : d.toDateString() === today.toDateString() ? `today|${time}` : `day|${time}`;
}

/**
 * The day's winner's celebration (2026-12-22, panel 1 of docs/mockups/winner-challenge.html): full screen and dark
 * in every theme (a night stage), once per right on the first open after the close (server `celebrate`, then seen).
 * "Write my challenge" opens the form; "Later" closes it, the gold card on Today stays.
 */
export function WinnerCelebration() {
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const reduceMotion = useReducedMotion();
  const { account } = useApp();
  const state = useWinner(account?.id ?? null);
  const right = state?.right ?? null;
  const [closed, setClosed] = useState<string | null>(null);
  const wants = !!right && right.celebrate && closed !== right.id;
  const turn = useCelebrationTurn('winner', wants);
  const shown = useRef<string | null>(null);

  useEffect(() => {
    if (!turn || !right || shown.current === right.id) return;
    shown.current = right.id;
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    if (!right.preview) track('winner_screen_shown', { place: right.place, status: right.status });
    markWinnerSeen(right.id).catch(() => {});
  }, [turn, right]);

  if (!wants || !turn || !right) return null;
  // After their own celebration, the store's review window may follow (features/review, 2026-12-24).
  const close = () => { setClosed(right.id); void refreshWinner(); if (!right.preview) setTimeout(() => void requestStoreReview('won_day'), 1200); };
  const write = () => { close(); router.push('/daily/winner?from=celebration' as never); };
  const [when, time] = untilLabel(right.deadline, i18n.language).split('|');
  const later = when === 'tomorrow' ? t('winner.laterTomorrow', { time }) : when === 'today' ? t('winner.laterToday', { time }) : t('winner.later');

  return (
    <Modal visible animationType={reduceMotion ? 'none' : 'fade'} statusBarTranslucent onRequestClose={close}>
      <View style={styles.stage}>
        <SafeAreaView style={styles.safe} edges={['top', 'bottom']}>
          <View style={styles.top}>
            <Text style={styles.kicker}>{t(right.place === 1 ? 'winner.kicker' : 'winner.kickerRunnerUp')}</Text>
            <Text style={styles.title} accessibilityRole="header">{t(right.place === 1 ? 'winner.title' : 'winner.titleRunnerUp')}</Text>
          </View>
          {right.photo?.thumbUrl && (
            <View style={styles.photoWrap}>
              <Photo thumb={right.photo.thumbUrl} style={styles.photo} contentFit="cover" accessibilityIgnoresInvertColors />
              {right.photo.voteCount > 0 && <Text style={styles.likes}>♥ {right.photo.voteCount}</Text>}
            </View>
          )}
          <View style={styles.prize}>
            <Text style={styles.prizeKicker}>{t('winner.prizeKicker')}</Text>
            <Text style={styles.prizeText}>{t('winner.prize', { day: winnerDay(right.targetDate) })}</Text>
          </View>
          <View style={styles.actions}>
            <Button label={t('winner.write')} onPress={write} testID="winner-write" />
            <Pressable onPress={close} accessibilityRole="button" hitSlop={12} style={styles.laterBtn}>
              <Text style={styles.later}>{later}</Text>
            </Pressable>
          </View>
        </SafeAreaView>
        {!reduceMotion && <Confetti run />}
      </View>
    </Modal>
  );
}

// A night stage in every theme, like the reward screen: the dark palette's tokens.
const C = Colors;
const styles = StyleSheet.create({
  stage:       { flex: 1, backgroundColor: C.bg },
  safe:        { flex: 1, padding: Spacing.lg, justifyContent: 'space-between', gap: Space.lg },
  top:         { alignItems: 'center', gap: Space.xs, marginTop: Space.lg },
  kicker:      { fontSize: FontSizes.xs, fontWeight: '800', letterSpacing: 1.5, textTransform: 'uppercase', color: C.gold },
  title:       { fontSize: 34, fontWeight: '900', color: C.text, textAlign: 'center' },
  photoWrap:   { alignSelf: 'center', width: '62%', aspectRatio: 4 / 5, borderRadius: Radius.card, borderWidth: 3, borderColor: C.medalGold, overflow: 'hidden' },
  photo:       { width: '100%', height: '100%' },
  likes:       { position: 'absolute', bottom: Space.sm, left: Space.sm, overflow: 'hidden', borderRadius: 999, paddingHorizontal: Space.sm, paddingVertical: 2,
                 backgroundColor: C.photoPill, color: C.white, fontWeight: '800', fontSize: FontSizes.xs },
  prize:       { borderRadius: Radius.card, borderWidth: 1.5, borderColor: C.gold, backgroundColor: C.goldTint, padding: Space.lg, gap: Space.xs },
  prizeKicker: { fontSize: FontSizes.xs, fontWeight: '800', letterSpacing: 1.5, textTransform: 'uppercase', color: C.gold },
  prizeText:   { fontSize: FontSizes.body, fontWeight: '700', color: C.text },
  actions:     { gap: Space.md },
  laterBtn:    { alignSelf: 'center', minHeight: 44, justifyContent: 'center' },
  later:       { fontSize: FontSizes.sm, fontWeight: '600', color: C.muted, textAlign: 'center' },
});
