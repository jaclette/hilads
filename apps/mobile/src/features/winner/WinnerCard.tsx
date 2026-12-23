import { useEffect, useRef, useState } from 'react';
import { Text, View, StyleSheet, Pressable } from 'react-native';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import i18n from '@/i18n';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { Button } from '@/ui';
import { Photo } from '@/ui/Photo';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { track } from '@/services/analytics';
import { ShareSheet } from '@/features/share/ShareSheet';
import { todayShare, type ShareContent } from '@/features/share/content';
import { useWinner } from './useWinner';
import type { DailyToday } from '@/types';

/** "Saturday, December 26" in the app's language. */
export function winnerDay(ymd: string): string {
  try {
    return new Date(`${ymd}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' });
  } catch {
    return ymd;
  }
}

/** Hours left, at least 1 (the card says "22 hours left to send it"). */
function hoursLeft(deadline: number | null): number {
  if (!deadline) return 0;
  return Math.max(1, Math.ceil((deadline * 1000 - Date.now()) / 3600000));
}

/**
 * The day's winner's card at the top of Today (2026-12-22, docs/mockups/winner-challenge.html):
 * - the right (open / redo): "You won the day.", the photo, the prize, Write my challenge, the hours left;
 * - sent: "Sent. We'll tell you when it's scheduled."; scheduled: "Your challenge is scheduled for <day>";
 * - the live day: "Your challenge is live", photos and countries so far, See them all, Share.
 * Gold ground in light, gold tint at night (tokens only). Nothing for anyone else.
 */
export function WinnerCard({ today }: { today: DailyToday | null | undefined }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account } = useApp();
  const state = useWinner(account?.id ?? null);
  const [share, setShare] = useState<ShareContent | null>(null);
  const liveTracked = useRef<string | null>(null);

  const live = state?.live ?? null;
  const right = state?.right ?? null;
  useEffect(() => {
    if (!live || liveTracked.current === live.challengeId) return;
    liveTracked.current = live.challengeId;
    track('winner_live_card_shown', { photos: live.photos, countries: live.countries });
  }, [live]);

  if (!account) return null;

  if (live) {
    const challenge = today?.challenge?.id === live.challengeId ? today.challenge : null;
    const onShare = () => {
      if (!challenge) return;
      track('winner_share_tapped', { photos: live.photos, countries: live.countries });
      const name = account.username ? `@${account.username}` : (account.display_name ?? '');
      setShare({
        ...todayShare(challenge, today?.city ?? null),
        byline: `${t('winner.challengeBy', { name })} · ${t('winner.photosSoFar', { count: live.photos })}`,
      } as ShareContent);
    };
    return (
      <View style={styles.card} testID="winner-live-card">
        <Text style={styles.kicker}>{t('winner.liveKicker')}</Text>
        <Text style={styles.title}>{t('winner.photosSoFar', { count: live.photos })}</Text>
        {live.countries > 0 && <Text style={styles.body}>{t('winner.fromCountries', { count: live.countries })}</Text>}
        <View style={styles.row}>
          <Button label={t('winner.seeAll')} onPress={() => router.push(`/daily/${live.date}` as never)} style={styles.flex} />
          {challenge && <Button variant="secondary" icon="share-outline" label={t('winner.share')} onPress={onShare} style={styles.flex} />}
        </View>
        <ShareSheet content={share} source="winner_live" onClose={() => setShare(null)} />
      </View>
    );
  }

  if (!right) return null;

  if (right.status === 'sent' || right.status === 'approved') {
    return (
      <View style={styles.card} testID="winner-card">
        <Text style={styles.kicker}>{t('winner.kicker')}</Text>
        <Text style={styles.title}>
          {right.status === 'approved' ? t('winner.scheduledTitle', { day: winnerDay(right.targetDate) }) : t('winner.sentTitle')}
        </Text>
        {!!right.text && <Text style={styles.quote} numberOfLines={3}>“{right.text}”</Text>}
        {right.status === 'sent' && <Text style={styles.body}>{t('winner.sentBody')}</Text>}
      </View>
    );
  }

  const hours = hoursLeft(right.deadline);
  return (
    <Pressable style={styles.card} onPress={() => router.push('/daily/winner?from=card' as never)} accessibilityRole="button" testID="winner-card">
      <View style={styles.head}>
        <View style={styles.headText}>
          <Text style={styles.kicker}>{t(right.place === 1 ? 'winner.kicker' : 'winner.kickerRunnerUp')}</Text>
          <Text style={styles.title}>{t(right.place === 1 ? 'winner.title' : 'winner.titleRunnerUp')}</Text>
        </View>
        {right.photo?.thumbUrl ? (
          <Photo thumb={right.photo.thumbUrl} style={styles.thumb} contentFit="cover" accessibilityIgnoresInvertColors />
        ) : (
          <View style={styles.coin}><Ionicons name="trophy" size={22} color={colors.onGold} /></View>
        )}
      </View>
      <Text style={styles.body}>
        {right.status === 'redo' ? t('winner.againBody') : t('winner.prize', { day: winnerDay(right.targetDate) })}
      </Text>
      <Button label={t(right.status === 'redo' ? 'winner.writeAgain' : 'winner.write')} onPress={() => router.push('/daily/winner?from=card' as never)} />
      <Text style={styles.left}>{t('winner.hoursLeft', { count: hours })}</Text>
    </Pressable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { padding: Space.lg, gap: Space.sm, borderRadius: Radius.card,
              backgroundColor: c.goldTint, borderWidth: 1.5, borderColor: c.gold },
  head:     { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  headText: { flex: 1, gap: Space.xxs },
  kicker:   { fontSize: FontSizes.xs, fontWeight: '800', letterSpacing: 1, textTransform: 'uppercase', color: c.text, opacity: 0.75 },
  title:    { fontSize: FontSizes.lg, fontWeight: '800', color: c.text },
  body:     { fontSize: FontSizes.sm, fontWeight: '500', color: c.text },
  quote:    { fontSize: FontSizes.sm, fontWeight: '700', fontStyle: 'italic', color: c.text },
  left:     { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted, textAlign: 'center' },
  thumb:    { width: 56, height: 70, borderRadius: Radius.inner, borderWidth: 2, borderColor: c.gold },
  coin:     { width: 48, height: 48, borderRadius: 24, backgroundColor: c.medalGold, alignItems: 'center', justifyContent: 'center' },
  row:      { flexDirection: 'row', gap: Space.sm },
  flex:     { flex: 1 },
});
