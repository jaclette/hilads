import { useEffect, useState } from 'react';
import { Alert, Text, TouchableOpacity, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import * as Haptics from 'expo-haptics';
import { useTranslation } from 'react-i18next';
import { Space, Border, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { shortCityName } from '@/i18n/cityName';
import { track } from '@/services/analytics';
import { setVoteViewer, toggleVote, useVoteState } from './votes';
import { openLikes, type LikesSurface } from './DailyVotersSheet';
import { LikeCount } from './LikeCount';

interface Props {
  proofId:   string;
  date:      string;             // the proof's challenge date (tracking)
  cityName?: string | null;      // the proof's city ("Vote for Lisbon", tracking)
  cityId?:   number | null;      // the proof's city: mine says "Vote"
  /** vote_cast source: strip_city, strip_world, hi_card, viewer, sheet_tile. */
  source?:   string;
  variant?:  'card' | 'tile' | 'viewer' | 'strip';
  /** My own photo with votes: the tap lists who voted. */
  onShowVoters?: () => void;
}

/**
 * Vote for a proof: heart, "Vote for Lisbon" on another city's answer ("Vote"
 * on my own city's), the vote count, and my votes left while voting is open.
 * Tap again to withdraw. Disabled on my own proof and once the challenge
 * closed (count only). Guests go to the sign-up gate ("Sign up to vote for
 * Lisbon"). On my own photo, `onShowVoters` turns it into the list of who voted.
 */
export function DailyVoteButton({ proofId, date, cityName = null, cityId = null, source = 'card', variant = 'card', onShowVoters }: Props) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const { account } = useApp();
  const { state, canVote, voteLabel, press } = useCastVote({ proofId, date, cityName, cityId, source });

  const onDark = variant === 'viewer';
  const iconColor = state?.myVote ? colors.primaryText : onDark ? colors.white : colors.muted;
  const showVoters = !!onShowVoters && !!state?.isMine && state.voteCount > 0;

  const onPress = () => {
    if (showVoters) { onShowVoters!(); return; }
    // My own photo: the heart can't like it; with likes it lists who did.
    if (state?.isMine) { if (state.voteCount > 0) openLikes(proofId, surfaceOf(variant), true); return; }
    press();
  };

  const count = state ? state.voteCount : null;
  const sub = state?.isMine ? t('vote.yours') : null;
  const small = variant === 'tile' || variant === 'strip';
  // "Vote for Lisbon · 3": the label on the heart's side, the number on its own (2026-12-21: the number lists who liked it).
  // The strip's narrow card says "Vote" alone (never cut in any locale) until voted.
  const label = variant !== 'tile' && !state?.myVote && !state?.isMine && state?.votingOpen
    ? (variant === 'strip' ? t('vote.vote') : `${voteLabel} ·`) : null;
  const showCount = count !== null && !(variant === 'strip' && label !== null);
  const countStyle = [styles.count, variant === 'tile' && styles.countTile, variant === 'strip' && styles.countStrip, onDark && styles.white];

  return (
    <View style={[styles.btn, variant === 'tile' && styles.btnTile, variant === 'strip' && styles.btnStrip, onDark && styles.btnDark, state?.myVote && styles.btnOn]}>
      <TouchableOpacity
        style={[styles.part, styles.partVote, variant === 'tile' && styles.partVoteTile, variant === 'strip' && styles.partVoteStrip, !showCount && styles.partAlone]}
        onPress={onPress}
        disabled={!state || (!!account && !canVote && !state.isMine)}
        hitSlop={{ top: small ? 12 : 8, bottom: small ? 12 : 8, left: 8, right: showCount ? 0 : 8 }}
        activeOpacity={0.7}
        accessibilityRole="button"
        accessibilityState={{ selected: !!state?.myVote, disabled: !canVote && !state?.isMine }}
        accessibilityLabel={state?.isMine ? t('vote.votersTitle') : state?.myVote ? t('vote.withdraw') : voteLabel}
      >
        <Ionicons name={state?.myVote ? 'heart' : 'heart-outline'} size={variant === 'tile' ? 15 : 18} color={iconColor} />
        {label !== null && (
          <Text style={countStyle} numberOfLines={1} adjustsFontSizeToFit={variant === 'strip'} minimumFontScale={0.8}>{label}</Text>
        )}
        {!!sub && !small && (
          <View style={styles.subWrap}><Text style={[styles.sub, onDark && styles.subDark]} numberOfLines={1}>{sub}</Text></View>
        )}
      </TouchableOpacity>
      {showCount && (
        <LikeCount proofId={proofId} count={count!} surface={surfaceOf(variant)} own={!!state?.isMine}
                   style={[styles.part, styles.partCount, variant === 'tile' && styles.partCountTile, variant === 'strip' && styles.partCountStrip]}
                   hitSlop={{ top: small ? 12 : 8, bottom: small ? 12 : 8, right: 8, left: 0 }}>
          <Text style={countStyle} numberOfLines={1}>{count}</Text>
          {state?.isMine && count! > 0 && !small && (
            <Ionicons name="chevron-forward" size={14} color={onDark ? colors.onCaramelMuted : colors.muted} />
          )}
        </LikeCount>
      )}
    </View>
  );
}

const surfaceOf = (variant: Props['variant']): LikesSurface =>
  variant === 'tile' ? 'tile' : variant === 'viewer' ? 'viewer' : variant === 'strip' ? 'today' : 'hi_card';

/**
 * Casting a vote on a proof, shared by the vote button and Today's photos:
 * the vote state, whether I can vote, the label ("Vote for Lisbon", "Vote"
 * on my own city's), and `press` (vote, or withdraw with `withdraw`). Guests
 * go to the sign-up gate; errors show an alert. Resolves true once voted.
 */
export function useCastVote({ proofId, date, cityName = null, cityId = null, source = 'card' }: {
  proofId: string; date: string; cityName?: string | null; cityId?: number | null; source?: string;
}) {
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity, city } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;

  useEffect(() => { setVoteViewer(account?.id ?? (guestId ? `g:${guestId}` : null)); }, [account?.id, guestId]);
  const state = useVoteState(proofId, guestId);
  const [busy, setBusy] = useState(false);

  const canVote = !!state && state.votingOpen && !state.isMine;
  const myCityId = city?.channelId ? Number(String(city.channelId).replace(/^city_/, '')) : null;
  const ownCity = cityId !== null && cityId === myCityId;
  const short = cityName ? shortCityName(cityName) : null;
  // "Vote for Lisbon" on another city's answer, "Vote" on my own city's.
  const voteLabel = !ownCity && short ? t('vote.voteFor', { city: short }) : t('vote.vote');

  /** `withdraw` false: a vote only (a double tap never takes a vote back). */
  const press = async ({ withdraw = true }: { withdraw?: boolean } = {}): Promise<boolean> => {
    if (!state || busy) return false;
    if (!account) {
      router.push(`/auth-gate?reason=daily_vote${short ? `&city=${encodeURIComponent(short)}` : ''}` as never);
      return false;
    }
    if (!canVote || (state.myVote && !withdraw)) return false;
    setBusy(true);
    const action = state.myVote ? 'unvote' : 'vote';
    const res = await toggleVote(proofId);
    setBusy(false);
    if (res.error) {
      Alert.alert(t(`vote.errors.${res.error}`, { defaultValue: t('errors.generic') }));
      return false;
    }
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    // One event per vote (2026-12-04): daily_vote_cast duplicated it; is_local rides here.
    track('vote_cast', { action, source, challenge_date: date, city: cityName, own_city: ownCity, is_local: account.mode === 'local' });
    return res.voted;
  };

  return { state, canVote, voteLabel, press };
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // The pill: the heart side likes, the number side lists who liked it (two targets, side by side, never overlapping).
  btn:       { flexDirection: 'row', alignItems: 'stretch', alignSelf: 'flex-start', minHeight: 36, borderRadius: Radius.full, borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  btnTile:   { minHeight: 0 },
  btnStrip:  { alignSelf: 'stretch', minHeight: 40, marginTop: Space.xs, borderRadius: 14 },
  btnDark:   { backgroundColor: c.photoControl, borderColor: c.photoControl },
  btnOn:     { borderColor: c.primary, backgroundColor: c.primaryTint },
  part:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingVertical: Space.sm },
  partVote:  { flexShrink: 1, paddingLeft: Space.md, paddingRight: Space.xs },
  partVoteTile:  { paddingLeft: Space.sm, paddingVertical: Space.xs, gap: Space.xs },
  partVoteStrip: { flex: 1, justifyContent: 'center', paddingLeft: Space.sm, gap: Space.xs },
  partAlone: { paddingRight: Space.md },
  partCount: { minWidth: 36, paddingLeft: Space.xs, paddingRight: Space.md, gap: Space.xxs },
  partCountTile:  { minWidth: 28, paddingRight: Space.sm, paddingVertical: Space.xs },
  partCountStrip: { paddingRight: Space.sm },
  count:     { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.text },
  countTile: { fontSize: FontSizes.xs },
  countStrip: { fontSize: FontSizes.xs, lineHeight: 16, fontWeight: '700', textAlign: 'center' },
  white:     { color: c.white },
  subWrap:   { flexShrink: 1 },
  sub:       { fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  subDark:   { color: c.onCaramelMuted },
});
