import { useEffect } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { CityFlag, Tappable } from '@/ui';
import { Photo } from '@/ui/Photo';
import { useCastVote } from '@/features/daily/DailyVoteButton';
import { seedComments, useCommentSummary } from '@/features/daily/comments';
import { commentsTargetOf, openPhotoComments } from '@/features/daily/PhotoCommentsSheet';
import { openPhotoFeed } from '@/features/daily/openFeed';
import { shortCityName } from '@/i18n/cityName';
import { ordinal } from '@/lib/ordinal';
import { track } from '@/services/analytics';
import type { Message } from '@/types';

/**
 * A player's photo of the day shared in Hi World (2026-12-26, docs/mockups/played-share-hi-world.html, panel 3): the
 * city and the challenge, the rank when it was shared, the photo (opens full screen), the caption, Like and Comment.
 * Like and Comment are the photo's own (the shared vote and comment stores, the same counts as everywhere; a like
 * counts for the ranking like any other). "See the N cities that played today" goes to Today.
 */
export function HiWorldPhotoCard({ message, mine }: { message: Message; mine: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('chat');
  const { t: td } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const dp = message.dailyPhoto!;
  const proof = dp.proof;
  const lang = i18n.language;

  // The live state (counts, my like, whether voting is still open) comes from the shared vote store's own request.
  useEffect(() => { seedComments(proof.id, proof.commentCount); }, [proof.id]); // eslint-disable-line react-hooks/exhaustive-deps
  const vote = useCastVote({ proofId: proof.id, date: proof.date, cityName: proof.city?.name ?? null, source: 'hi_world' });
  const comments = useCommentSummary(proof.id, account ? null : identity?.guestId ?? null);
  const likes = vote.state?.voteCount ?? proof.voteCount ?? 0;
  const liked = !!vote.state?.myVote;
  const commentCount = comments.count || proof.commentCount || 0;

  const city = proof.city?.name ? shortCityName(proof.city.name) : null;
  const challenge = dp.challengeI18n[lang] ?? dp.challengeI18n[lang.toLowerCase()] ?? dp.challengeI18n.en ?? Object.values(dp.challengeI18n)[0] ?? '';
  const place = [city, challenge].filter(Boolean).join(' · ');
  const rank = dp.rank !== null && (dp.total ?? 0) > 1 ? td('cardPlayed.rank', { rank: ordinal(dp.rank, lang) }) : null;
  const caption = (proof.caption ?? '').trim();
  const name = message.nickname ?? '';

  const like = async () => {
    const on = !liked;
    const ok = await vote.press();
    if (ok || !on) track('hi_world_photo_liked', { on });
  };

  return (
    <View style={styles.card} testID="hi-world-photo">
      <View style={styles.head}>
        <View style={styles.place}>
          {!!proof.city?.country && <CityFlag country={proof.city.country} size={14} />}
          <Text style={styles.placeText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{place}</Text>
        </View>
        {!!rank && <View style={styles.rank}><Text style={styles.rankText} numberOfLines={1} maxFontSizeMultiplier={1.2}>{rank}</Text></View>}
      </View>
      <Tappable onPress={() => { track('hi_world_photo_opened', {}); openPhotoFeed([proof], proof.id, 'hi_world'); }}
                accessibilityRole="imagebutton" accessibilityLabel={t('hi.photoA11y', { name, place })}>
        <Photo thumb={proof.thumbUrl} full={proof.photoUrl} hash={proof.thumbHash} style={styles.photo} contentFit="cover" transition={150} />
      </Tappable>
      <View style={styles.body}>
        {!!caption && <Text style={styles.caption} maxFontSizeMultiplier={1.5}>{caption}</Text>}
        <View style={styles.actions}>
          <Tappable style={[styles.btn, styles.btnLike, liked && styles.btnLiked, !vote.canVote && !liked && styles.btnQuiet]}
                    onPress={() => void like()} disabled={!vote.state || (vote.state.isMine && !!account)}
                    accessibilityRole="button" accessibilityState={{ selected: liked }}
                    accessibilityLabel={`${td('comments.like')} · ${likes}`} testID="hi-world-photo-like">
            <Ionicons name={liked || mine ? 'heart' : 'heart-outline'} size={17} color={colors.onCtaFill} />
            <Text style={styles.btnLikeText} maxFontSizeMultiplier={1.3}>{`${td('comments.like')} · ${likes}`}</Text>
          </Tappable>
          <Tappable style={[styles.btn, styles.btnComment]} accessibilityRole="button" testID="hi-world-photo-comment"
                    onPress={() => { track('hi_world_photo_comment', {}); openPhotoComments(commentsTargetOf(proof)); }}>
            <Ionicons name="chatbubble-outline" size={16} color={colors.text} />
            <Text style={styles.btnCommentText} maxFontSizeMultiplier={1.3} numberOfLines={1}>
              {commentCount > 0 ? `${td('comments.comment')} · ${commentCount}` : td('comments.comment')}
            </Text>
          </Tappable>
        </View>
        {dp.citiesToday > 0 && (
          <Tappable style={styles.cities} accessibilityRole="link" hitSlop={6}
                    onPress={() => { track('hi_world_photo_cities', {}); router.navigate('/(tabs)/today' as never); }}>
            <Text style={styles.citiesText} maxFontSizeMultiplier={1.4}>{t('hi.photoCities', { count: dp.citiesToday })}</Text>
            <Ionicons name="chevron-forward" size={14} color={colors.primaryText} />
          </Tappable>
        )}
      </View>
      {mine && <Text style={styles.rule} maxFontSizeMultiplier={1.4}>{t('hi.photoRule')}</Text>}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { width: 280, maxWidth: '100%', borderRadius: Radius.card, borderWidth: 1.5, borderColor: c.primary, backgroundColor: c.bg2, overflow: 'hidden' },
  head:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.sm + 2, paddingTop: Space.sm + 2, paddingBottom: Space.sm },
  place:    { flex: 1, minWidth: 0, flexDirection: 'row', alignItems: 'center', gap: 6 },
  placeText: { ...Type.caption, fontSize: 12.5, fontWeight: '800', color: c.text, flexShrink: 1 },
  rank:     { borderRadius: 999, backgroundColor: c.gold, paddingHorizontal: Space.sm, paddingVertical: 3, flexShrink: 0, maxWidth: 130 },
  rankText: { ...Type.caption, fontSize: 11.5, fontWeight: '800', color: c.onGold },
  photo:    { width: '100%', aspectRatio: 4 / 3, backgroundColor: c.bg3 },
  body:     { padding: Space.sm + 2, gap: Space.sm + 2 },
  caption:  { ...Type.body, fontSize: 15, lineHeight: 20, color: c.text },
  actions:  { flexDirection: 'row', gap: Space.sm },
  btn:      { flex: 1, minHeight: 44, borderRadius: 999, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingHorizontal: Space.sm },
  btnLike:  { backgroundColor: c.ctaBottom },
  btnLiked: { backgroundColor: c.primary },
  btnQuiet: { opacity: 0.85 },
  btnLikeText: { ...Type.label, fontSize: 14.5, fontWeight: '800', color: c.onCtaFill },
  btnComment: { borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2 },
  btnCommentText: { ...Type.label, fontSize: 14.5, fontWeight: '800', color: c.text, flexShrink: 1 },
  cities:   { flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-start', minHeight: 32 },
  citiesText: { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.primaryText },
  rule:     { ...Type.caption, fontSize: 12, color: c.muted, paddingHorizontal: Space.sm + 2, paddingBottom: Space.sm + 2, marginTop: -Space.xs },
});
