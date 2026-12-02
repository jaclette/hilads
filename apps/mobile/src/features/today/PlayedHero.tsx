import { useEffect, useState } from 'react';
import { Animated, Easing, Text, View, StyleSheet } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Button } from '@/ui';
import { Photo } from '@/ui/Photo';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { tint } from '@/ui/joy';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { RankMedal } from '@/features/daily/RankMedal';
import { DailyStatusChip } from '@/features/daily/DailyStatusChip';
import type { DailyProof, DailyStanding } from '@/types';

/**
 * Today, once I played (2026-12-03, docs/mockups/hilads_today_played_v2_mockup.html): the block talks about me,
 * briefly. My photo as a small tilted polaroid with a round "Played" stamp in the day's theme colour (it lands once,
 * the first time I see it, off with reduce motion), the theme and "+10 points", then one headline by state, from the
 * same order as the World podium (DailyStanding): on the podium ("2nd in the world right now", the leader or the next
 * one, what holding it pays), off it ("2 likes to reach the podium"), alone ("You're the first today"). One action:
 * Share my photo (Share the challenge when I'm alone). My photo in review or rejected: the same block, its status,
 * no points, no ranking. The grid under it stays the way to the world (the old "See the world" went to the same screen).
 */
export function PlayedHero({ proof, standing, theme, themeLabel, tone, secondsLeft, formatTime, onShare }: {
  proof: DailyProof;
  standing: DailyStanding | null;
  theme: string | null;
  themeLabel: string;
  /** The day's theme colour pair. */
  tone: { fill: string; onFill: string; tone: string; textDark: string };
  secondsLeft: number;
  formatTime: (s: number) => string;
  onShare: (what: 'photo' | 'challenge', state: string) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t } = useTranslation('daily');
  const dark = mode === 'dark';
  const ink = dark ? tone.textDark : tone.tone;
  const approved = proof.status === 'approved';
  const s = approved ? standing : null;

  // One headline, by state.
  const alone = !!s && s.total <= 1;
  const state = !approved ? proof.status : !s ? 'unknown' : alone ? 'first' : s.onPodium ? `podium${s.rank}` : 'off';
  const podiumPoints = s ? [s.points.top1, s.points.top2, s.points.top3][s.rank - 1] ?? 0 : 0;
  let headline: string | null = null;
  let sub: string | null = null;
  if (s && alone) {
    headline = t('heroPlayed.first');
    sub = t('heroPlayed.subFirst');
  } else if (s && s.onPodium) {
    headline = t(`heroPlayed.now${s.rank}`);
    sub = s.rank > 1 && s.leader
      ? (s.leader.city ? t('heroPlayed.subLead', { count: s.likes, city: s.leader.city, leader: s.leader.likes, points: podiumPoints })
        : t('heroPlayed.subHold', { count: s.likes, points: podiumPoints }))
      : s.next && s.next.city ? t('heroPlayed.subNext', { count: s.likes, city: s.next.city, next: s.next.likes, points: podiumPoints })
      : t('heroPlayed.subHold', { count: s.likes, points: podiumPoints });
  } else if (s) {
    headline = t('heroPlayed.toPodium', { count: s.toPodium });
    sub = t('heroPlayed.subOff', { count: s.likes, points: s.points.top1 });
  }
  const shareWhat: 'photo' | 'challenge' = approved && !alone ? 'photo' : 'challenge';

  // The stamp lands once per photo (scale + fade), then stays still; reduce motion: still from the start.
  const reduced = useReducedMotion();
  const [land] = useState(() => new Animated.Value(1));
  useEffect(() => {
    if (reduced) return;
    const key = `hilads.heroStamp.${proof.id}`;
    let alive = true;
    AsyncStorage.getItem(key).then(seen => {
      if (!alive || seen) return;
      land.setValue(0);
      Animated.timing(land, { toValue: 1, duration: 420, easing: Easing.out(Easing.back(2.2)), useNativeDriver: true }).start();
      AsyncStorage.setItem(key, '1').catch(() => {});
    }).catch(() => {});
    return () => { alive = false; };
  }, [proof.id, reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const stampStyle = { opacity: land, transform: [{ scale: land.interpolate({ inputRange: [0, 1], outputRange: [1.8, 1] }) }, { rotate: '-12deg' }] };

  return (
    <View style={styles.card} testID="today-hero-played">
      <View style={styles.top}>
        <View style={styles.polaroid} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <Photo thumb={proof.thumbUrl} full={proof.photoUrl} hash={proof.thumbHash} style={styles.photo} contentFit="cover" transition={150} />
          <Animated.View style={[styles.stamp, { borderColor: ink, backgroundColor: dark ? tint(colors.bg2, 0.94) : 'rgba(255,255,255,0.94)' }, stampStyle]}>
            <View style={[styles.stampInner, { borderColor: ink }]}>
              <Ionicons name="checkmark" size={16} color={ink} />
              <Text style={[styles.stampText, { color: ink }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} allowFontScaling={false}>
                {t('heroPlayed.stamp').toUpperCase()}
              </Text>
            </View>
          </Animated.View>
        </View>
        <View style={styles.body}>
          <View style={styles.chips}>
            <View style={[styles.tag, { backgroundColor: tone.fill }]}>
              <ThemeIcon theme={theme} size={13} color={tone.onFill} />
              <Text style={[styles.tagText, { color: tone.onFill }]} numberOfLines={1} maxFontSizeMultiplier={1.4}>{themeLabel}</Text>
            </View>
            {approved && s && <View style={styles.points}><Text style={[styles.pointsText, dark && { color: colors.gold }]} maxFontSizeMultiplier={1.4}>{t('heroPlayed.points', { points: s.points.proof })}</Text></View>}
          </View>
          {!approved && <DailyStatusChip status={proof.status} />}
          {!!headline && (
            <View style={styles.headRow} accessibilityRole="header">
              {s?.onPodium && !alone && <RankMedal rank={s.rank} podium size={24} />}
              <Text style={styles.headline} maxFontSizeMultiplier={1.6}>{headline}</Text>
            </View>
          )}
          {!!sub && <Text style={styles.sub} maxFontSizeMultiplier={1.6}>{sub}</Text>}
        </View>
      </View>
      <Button icon="share-outline" label={shareWhat === 'photo' ? t('heroPlayed.share') : t('heroPlayed.shareChallenge')}
              onPress={() => onShare(shareWhat, state)} testID="today-hero-share" />
      <Text style={styles.next} maxFontSizeMultiplier={1.6}>{t('heroPlayed.next', { time: formatTime(secondsLeft) })}</Text>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { backgroundColor: c.bg2, borderRadius: Radius.hero, padding: Space.lg, paddingTop: Space.lg + 2, gap: Space.md, borderWidth: 1, borderColor: c.line },
  top:       { flexDirection: 'row', alignItems: 'center', gap: Space.lg, paddingLeft: Space.xs },
  polaroid:  { backgroundColor: '#FFFFFF', paddingTop: 4, paddingHorizontal: 4, paddingBottom: 15, borderRadius: 5, transform: [{ rotate: '-5deg' }],
               shadowColor: '#5A3418', shadowOpacity: 0.25, shadowRadius: 8, shadowOffset: { width: 0, height: 5 }, elevation: 4, marginBottom: Space.sm },
  photo:     { width: 78, height: 78, borderRadius: 2, backgroundColor: c.bg3 },
  stamp:     { position: 'absolute', left: -14, bottom: -16, width: 54, height: 54, borderRadius: 27, borderWidth: 2.5, alignItems: 'center', justifyContent: 'center' },
  stampInner:{ width: 46, height: 46, borderRadius: 23, borderWidth: 1.2, borderStyle: 'dashed', alignItems: 'center', justifyContent: 'center', paddingHorizontal: 3 },
  stampText: { fontSize: 8, fontWeight: '800', letterSpacing: 0.4 },
  body:      { flex: 1, minWidth: 0, gap: Space.xs },
  chips:     { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: Space.xs },
  tag:       { flexDirection: 'row', alignItems: 'center', gap: 4, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3, maxWidth: '100%' },
  tagText:   { ...Type.caption, fontSize: 13, fontWeight: '800', flexShrink: 1 },
  points:    { borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3, backgroundColor: c.goldTint },
  pointsText:{ ...Type.caption, fontSize: 13, fontWeight: '800', color: c.onGold },
  headRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs, marginTop: 2 },
  headline:  { ...Type.title, fontSize: 19, lineHeight: 24, color: c.text, flexShrink: 1 },
  sub:       { ...Type.caption, fontSize: 13, lineHeight: 18, color: c.muted },
  next:      { ...Type.caption, fontSize: 13, color: c.muted, textAlign: 'center', marginTop: -Space.xs },
});
