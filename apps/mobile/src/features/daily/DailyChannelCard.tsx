import type { ReactNode } from 'react';
import { Alert, Text, TouchableOpacity, View, StyleSheet } from 'react-native';
import { Image } from 'expo-image';
import { useRouter } from 'expo-router';
import { FlagBadge } from '@/ui/FlagBadge';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { shortCityName } from '@/i18n/cityName';
import { canAccessProfile } from '@/lib/profileAccess';
import { formatSmartTime } from '@/lib/messageTime';
import { track } from '@/services/analytics';
import { dailyErrorCode, fetchDailyProofsByIds, reportDailyProof, type DailyReportReason } from '@/api/daily';
import { openPhotoFeed } from './openFeed';
import { ReactionPills } from '@/features/chat/ReactionPills';
import { LikeCount } from './LikeCount';
import { DailyVoteButton } from './DailyVoteButton';
import { LocalPassBadge } from './LocalPassBadge';
import { EarlyBadge } from './EarlyBadge';
import { RankMedal } from './RankMedal';
import { BrandMark, CityFlag, CityName, DualPhoto, Photo } from '@/ui';
import { selfieOf } from '@/features/daily/selfie';
import { themeColor } from '@/ui/joy';
import { getLastToday } from '@/hooks/useDaily';
import { useVoteState } from './votes';
import { OriginalToggle, useOriginal } from './OriginalToggle';
import { ThemeIcon } from '@/ui/ThemeIcon';
import type { DailyPerson, DailyThemeKey, DailyTwist, Message } from '@/types';
import { themeName } from '@/features/daily/themes';
import { proofUrl } from '@/features/share/content';
import { shareLink } from '@/lib/shareLink';
import { CommentButton } from './CommentButton';
import { CommentPreview } from './CommentPreview';
import type { CommentsTarget } from './PhotoCommentsSheet';
import { useSeasonalLive } from '@/features/event/seasonal';
import { EVENT_CARD } from '@/features/event/EventFrame';
import { thumbUrl } from '@/lib/imageThumb';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';

type TopProof = {
  rank: number; proofId: string; thumbUrl: string | null; user: DailyPerson;
  city: { id: number; name: string; country?: string | null } | null; isLocal: boolean; voteCount: number;
};
type ChallengePayload = {
  challengeId: string; date: string; text: string; context: string | null;
  twist: DailyTwist | null;
  yesterday?: { date: string; text: string } | null;   // World card only
  yesterdayTop3?: TopProof[];
  /** The founder's translations by locale (English is text/context/twist). */
  translations?: Record<string, { text?: string; context?: string; twist?: string }>;
  /** The user whose proposal became this challenge (V2-05). */
  proposedBy?: { user: DailyPerson; city: { id: number; name: string | null; country?: string | null } | null; kind?: 'player' | 'winner' } | null;
};
type ProofPayload = {
  proofId: string; challengeId: string; date: string; challengeText: string;
  user: DailyPerson; isLocal: boolean; city: { id: number; name: string; country?: string | null } | null;
  photoUrl: string; thumbUrl: string | null; caption: string | null;
  /** Dual photo (absent on older cards and single photos). */
  selfieUrl?: string | null; selfieThumbUrl?: string | null; thumbHash?: string | null; selfieThumbHash?: string | null;
  isEarly?: boolean;
  /** V3-09 (absent on older cards). */
  theme?: { key: DailyThemeKey; name: string } | null;
  spot?:  { id: string; name: string } | null;
};

const REPORT_REASONS: DailyReportReason[] = ['inappropriate', 'person_without_consent', 'dangerous', 'spam', 'other'];

interface Props {
  message:      Message;
  isLive:       boolean;   // city channel of a live city (shows the twist)
  onLongPress?: (msg: Message) => void;
  onReact?:     (msg: Message, emoji: string) => void;
}

/**
 * Daily Challenge cards in World and city chats (system messages):
 *   daily_challenge - the day's challenge (+ the Local Twist in live cities;
 *                     yesterday's top 3 on the World card)
 *   daily_proof_group - flood control (V2-08): the hour's extra proofs in one card
 *                     (photo strip, count, cities), opening a gallery of exactly those
 *   daily_proof     - an approved proof: photo, author with Local/Traveler, city,
 *                     caption, live vote count / my vote / local badge (votes store)
 * Tap opens the challenge sheet; long-press opens the usual action sheet
 * (react, reply); reactions show under the card like on any message.
 */
export function DailyChannelCard({ message, isLive, onLongPress, onReact }: Props) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { city } = useApp();
  const [showOriginal, toggleOriginal] = useOriginal();
  const seasonal = useSeasonalLive();
  const time = message.createdAt ? formatSmartTime(message.createdAt) : null;
  const longPress = onLongPress ? () => onLongPress(message) : undefined;
  const reactions = message.reactions && message.reactions.length > 0 && onReact
    ? <ReactionPills reactions={message.reactions} onReact={e => onReact(message, e)} isMine={false} />
    : null;

  if (message.event === 'daily_challenge') {
    const p = (message.payload ?? {}) as Partial<ChallengePayload>;
    if (!p.date || !p.text) return null;
    const tr = showOriginal ? undefined : p.translations?.[i18n.language];
    const translated = !!p.translations?.[i18n.language];
    const open = () => {
      track('daily_challenge_viewed', { source: 'channel_card', challenge_date: p.date ?? null, city: city?.name ?? null });
      router.push(`/daily/${p.date}` as never);
    };
    // Today's drop wears today's theme color (an older card keeps the ticket line).
    const today = getLastToday()?.challenge;
    // An event's live day (its skin on): the event's accent (Halloween: pumpkin orange).
    const accent = today && today.date === p.date
      ? (seasonal && EVENT_CARD[seasonal.key] ? { fill: EVENT_CARD[seasonal.key].accent, line: EVENT_CARD[seasonal.key].accent }
        : themeColor(today.special ? 'special' : today.theme?.key)) : null;
    return (
      <View style={styles.wrap}>
        {/* The daily drop comes from Hilads: its "Hi" avatar and name, like a friendly bot. */}
        <View style={styles.from}>
          <BrandMark size="sm" />
          <Text style={styles.fromName}>Hilads</Text>
        </View>
        <TouchableOpacity style={[styles.card, styles.challengeCard, accent && { borderColor: accent.line ?? accent.fill, borderLeftWidth: 5 }]}
                          onPress={open} onLongPress={longPress} activeOpacity={0.85} accessibilityRole="button">
          <View style={styles.kickerRow}>
            <Ionicons name="flame-outline" size={16} color={colors.primaryText} />
            <Text style={styles.kicker}>{t('kicker')}</Text>
          </View>
          <Text style={styles.challengeText}>{tr?.text ?? p.text}</Text>
          {!!p.context && <Text style={styles.context} numberOfLines={3}>{tr?.context ?? p.context}</Text>}
          <OriginalToggle translated={translated} showingOriginal={showOriginal} onPress={toggleOriginal} />
          {p.proposedBy && <ProposedBy credit={p.proposedBy} />}
          {isLive && p.twist && (
            <View style={styles.twist}>
              <View style={styles.twistHead}>
                <CityFlag country={city?.country} />
                <Text style={styles.twistLabel}>{t('twistIn', { city: shortCityName(city?.name ?? '') })}</Text>
              </View>
              <Text style={styles.twistText}>{tr?.twist ?? p.twist.text}</Text>
            </View>
          )}
          <View style={styles.cta}><CtaFill radius={Radius.button} /><Text style={styles.ctaText}>{t('cta')}</Text></View>
          {p.yesterday && p.yesterdayTop3 && p.yesterdayTop3.length > 0 && (
            <View style={styles.top3}>
              <View style={styles.top3Head}>
                <Ionicons name="trophy-outline" size={14} color={colors.muted} />
                <Text style={styles.top3Title}>{t('results.yesterdayTop3')}</Text>
              </View>
              {p.yesterdayTop3.map(r => (
                <TouchableOpacity key={r.proofId} style={styles.topRow} onPress={() => router.push(`/daily/${p.yesterday!.date}?proof=${r.proofId}` as never)} accessibilityRole="button">
                  <RankMedal rank={r.rank} size={24} />
                  {r.thumbUrl ? <Image source={{ uri: thumbUrl(r.thumbUrl) }} style={styles.topThumb} contentFit="cover" /> : <View style={[styles.topThumb, styles.avatarEmpty]} />}
                  <View style={styles.topWho}>
                    <Text style={styles.topName} numberOfLines={1}>{r.user.displayName || r.user.username}</Text>
                    {r.city && <CityName name={r.city.name} country={r.city.country} short style={styles.sub} size={14} />}
                  </View>
                  <LikeCount proofId={r.proofId} count={r.voteCount} surface="hi_card" style={[styles.topVotesRow, styles.topVotesHit]}>
                    <Ionicons name="heart" size={12} color={colors.muted} />
                    <Text style={styles.topVotes}>{r.voteCount}</Text>
                  </LikeCount>
                </TouchableOpacity>
              ))}
            </View>
          )}
        </TouchableOpacity>
        {reactions}
        {time && <Text style={styles.time}>{time}</Text>}
      </View>
    );
  }

  if (message.event === 'daily_proof_group') {
    return <GroupCard message={message} reactions={reactions} time={time} longPress={longPress} />;
  }

  return <ProofCard message={message} reactions={reactions} time={time} longPress={longPress} />;
}

type GroupPayload = {
  hour: string; proofIds: string[]; count: number; cities: string[];
  countries?: (string | null)[];   // same order as cities
  proofs: { proofId: string; date: string; thumbUrl: string | null; city: { id: number; name: string } | null }[];
};

/** The hour's extra proofs of a busy channel (V2-08): a photo strip, the count and cities; opens them in the photo feed. */
function GroupCard({ message, reactions, time, longPress }: {
  message: Message; reactions: ReactNode; time: string | null; longPress?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const { account, identity } = useApp();
  const p = (message.payload ?? {}) as Partial<GroupPayload>;
  if (!p.proofIds?.length || !p.proofs?.length) return null;
  const count  = p.count ?? p.proofIds.length;
  const cities = (p.cities ?? []).map(c => shortCityName(c));
  // Same rule as the server's fallback line: two cities, then "and N more" proofs.
  const named  = cities.slice(0, 2);
  const more   = count - named.length;
  const where  = named.length === 0 ? '' : more > 0 ? t('group.citiesMore', { cities: named.join(', '), n: more }) : named.join(', ');
  const shown  = p.proofs.slice(0, 4);
  // The hour's photos in the feed (the one viewer for a set of photos), from the first.
  const open = () => {
    fetchDailyProofsByIds(p.proofIds!, account ? null : identity?.guestId ?? null)
      .then(proofs => openPhotoFeed(proofs, null, 'chat_group'))
      .catch(() => {});
  };
  return (
    <View style={styles.wrap}>
      <TouchableOpacity style={styles.card} onPress={open} onLongPress={longPress} activeOpacity={0.9} accessibilityRole="button"
        accessibilityLabel={`${t('group.title', { n: count })}. ${where}`}>
        <View style={styles.kickerRow}>
          <Ionicons name="images-outline" size={15} color={colors.primaryText} />
          <Text style={styles.kicker}>{t('group.title', { n: count })}</Text>
        </View>
        {!!where && (
          <View style={styles.whereRow}>
            {(p.countries ?? []).slice(0, named.length).map((cc, i) => <CityFlag key={i} country={cc} size={14} />)}
            <Text style={[styles.sub, styles.flexShrink]} numberOfLines={1}>{where}</Text>
          </View>
        )}
        <View style={styles.strip}>
          {shown.map((e, i) => (
            <View key={e.proofId} style={styles.stripCell}>
              {e.thumbUrl ? <Image source={{ uri: thumbUrl(e.thumbUrl) }} style={styles.stripPhoto} contentFit="cover" transition={150} /> : <View style={styles.stripPhoto} />}
              {i === shown.length - 1 && count > shown.length && (
                <View style={styles.stripMore}><Text style={styles.stripMoreText}>+{count - shown.length + 1}</Text></View>
              )}
            </View>
          ))}
        </View>
      </TouchableOpacity>
      {reactions}
      {time && <Text style={styles.time}>{time}</Text>}
    </View>
  );
}

/**
 * "Proposed by <name> · <city>" (V2-05); the name opens the author's profile. ink: in the text colour (Today's card
 * keeps orange for its button only). A day's winner's challenge (kind 'winner', 2026-12-22): "Challenge by @username",
 * flag and city; onPhoto: a pill over the cover (Today's hero).
 */
export function ProposedBy({ credit, ink = false, onPhoto = false }: { credit: NonNullable<ChallengePayload['proposedBy']>; ink?: boolean; onPhoto?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account } = useApp();
  const name = credit.user.displayName || credit.user.username || '';
  const open = () => {
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push(`/user/${credit.user.id}` as never);
  };
  if (credit.kind === 'winner') {
    const handle = credit.user.username ? `@${credit.user.username}` : name;
    const city = credit.city?.name ? shortCityName(credit.city.name) : null;
    return (
      <TouchableOpacity onPress={open} hitSlop={{ top: 10, bottom: 10, left: 6, right: 6 }} accessibilityRole="button"
                        accessibilityLabel={t('winner.challengeBy', { name: handle }) + (city ? `, ${city}` : '')}
                        style={[styles.winnerBy, onPhoto && styles.winnerByOnPhoto]} testID="challenge-by">
        <Ionicons name="trophy" size={14} color={onPhoto ? colors.white : colors.primaryText} />
        <Text style={[styles.winnerByText, onPhoto && { color: colors.white }]} numberOfLines={1}>
          {t('winner.challengeBy', { name: handle })}
        </Text>
        {!!credit.city?.country && <FlagBadge country={credit.city.country} size={14} />}
        {!!city && <Text style={[styles.winnerByCity, onPhoto && { color: colors.onCaramelMuted }]} numberOfLines={1}>{city}</Text>}
      </TouchableOpacity>
    );
  }
  return (
    <TouchableOpacity onPress={open} hitSlop={{ top: 14, bottom: 14, left: 6, right: 6 }} accessibilityRole="button" style={styles.proposedBy}>
      <Ionicons name="bulb-outline" size={14} color={ink ? colors.text : colors.primaryText} />
      <Text style={[styles.proposedByText, ink && { color: colors.text }]} numberOfLines={1}>
        {credit.city?.name
          ? t('propose.proposedByCity', { name, city: shortCityName(credit.city.name) })
          : t('propose.proposedBy', { name })}
      </Text>
    </TouchableOpacity>
  );
}

function ProofCard({ message, reactions, time, longPress }: {
  message: Message; reactions: ReactNode; time: string | null; longPress?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const p = (message.payload ?? {}) as Partial<ProofPayload>;
  const vote = useVoteState(p.proofId, account ? null : identity?.guestId ?? null);
  if (!p.date || !p.proofId || !p.photoUrl) return null;
  const name = p.user?.displayName || p.user?.username || message.nickname || '';
  // Comments live on the photo, not on this message (one thread wherever it shows).
  const target: CommentsTarget = {
    proofId: p.proofId, thumbUrl: p.thumbUrl ?? p.photoUrl, selfieThumb: p.selfieThumbUrl ?? p.selfieUrl ?? null, author: p.user ?? null,
    city: p.city ?? null, theme: p.theme?.key ?? null, isMine: !!account && account.id === p.user?.id,
  };
  const share = () => { shareLink({ title: name, message: p.caption || p.challengeText || '', url: proofUrl(p.proofId!) }).catch(() => {}); };
  const open = () => router.push(`/daily/${p.date}?proof=${p.proofId}` as never);
  const openAuthor = () => {
    if (!p.user?.id) return;
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push(`/user/${p.user.id}` as never);
  };
  const report = () => {
    Alert.alert(t('report.title'), t('report.body'), [
      ...REPORT_REASONS.map(r => ({
        text: t(`report.reasons.${r}`),
        onPress: () => {
          reportDailyProof(p.proofId!, r, account ? null : identity?.guestId)
            .then(() => Alert.alert(t('report.thanks')))
            .catch(err => Alert.alert(dailyErrorCode(err) === 'already_reported' ? t('report.already') : t('errors.generic')));
        },
      })),
      { text: t('cancel'), style: 'cancel' as const },
    ]);
  };

  return (
    <View style={styles.wrap}>
      <TouchableOpacity style={styles.card} onPress={open} onLongPress={longPress} activeOpacity={0.9} accessibilityRole="button" accessibilityLabel={`${name}: ${p.caption ?? p.challengeText ?? ''}`}>
        <View style={styles.authorRow}>
          <TouchableOpacity style={styles.author} onPress={openAuthor} accessibilityRole="button">
            {p.user?.photoUrl
              ? <Image source={{ uri: thumbUrl(p.user.photoUrl) }} style={styles.avatar} />
              : <View style={[styles.avatar, styles.avatarEmpty]}><Text style={styles.avatarLetter}>{name.slice(0, 1).toUpperCase()}</Text></View>}
            <View style={styles.flex}>
              <View style={styles.nameRow}>
                <Text style={styles.name} numberOfLines={1}>{name}</Text>
                <View style={[styles.modeChip, p.isLocal ? styles.modeLocal : styles.modeTraveler]}>
                  <Text style={[styles.modeText, p.isLocal ? styles.modeLocalText : styles.modeTravelerText]}>{p.isLocal ? t('local') : t('traveler')}</Text>
                </View>
                {p.user?.localPass && <LocalPassBadge />}
              </View>
              {!!p.city && <CityName name={p.city.name} country={p.city.country} style={styles.sub} size={14} />}
            </View>
          </TouchableOpacity>
          <TouchableOpacity style={styles.more} onPress={report} accessibilityRole="button" accessibilityLabel={t('report.title')}>
            <Ionicons name="ellipsis-horizontal" size={18} color={colors.muted} />
          </TouchableOpacity>
        </View>
        {/* Dual photo: tap the selfie inset to swap (the rest of the card opens the photo). */}
        {p.selfieUrl
          ? <DualPhoto card main={{ uri: p.photoUrl, thumb: p.thumbUrl, hash: p.thumbHash }} selfie={selfieOf(p)} style={styles.photo} />
          : <Photo thumb={p.thumbUrl} full={p.photoUrl} hash={p.thumbHash} style={styles.photo} contentFit="cover" transition={150} />}
        {!!p.caption && <Text style={styles.caption}>{p.caption}</Text>}
        {!!p.spot && (
          <TouchableOpacity style={styles.spot} onPress={() => router.navigate(`/(tabs)/map?spot=${p.spot!.id}&source=chat` as never)} accessibilityRole="button" hitSlop={{ top: 13, bottom: 13, left: 6, right: 6 }}>
            <Ionicons name="location-outline" size={14} color={colors.primaryText} />
            <Text style={styles.spotText} numberOfLines={1}>{p.spot.name}</Text>
          </TouchableOpacity>
        )}
        <View style={styles.voteRow}>
          {p.theme ? (
            <View style={styles.themeChip}>
              <ThemeIcon theme={p.theme.key} size={13} color={colors.primaryOnTint} />
              <Text style={styles.themeText}>{themeName(p.theme.key)}</Text>
            </View>
          ) : <View />}
          <View style={styles.voteRight}>
            {vote?.validatedByLocal && <Ionicons name="checkmark-circle" size={18} color={colors.localText} accessibilityLabel={t('validatedByLocal')} />}
            {p.isEarly && <EarlyBadge />}
            <DailyVoteButton proofId={p.proofId} date={p.date} cityName={p.city?.name ?? null} cityId={p.city?.id ?? null} source="hi_card" />
            <CommentButton target={target} variant="inline" />
            <TouchableOpacity style={styles.share} onPress={share} hitSlop={6} accessibilityRole="button" accessibilityLabel={t('share.title')}>
              <Ionicons name="share-outline" size={19} color={colors.text} />
            </TouchableOpacity>
          </View>
        </View>
        <CommentPreview target={target} />
        <Text style={styles.proofOf} numberOfLines={1}>{t('kicker')} · {p.challengeText}</Text>
      </TouchableOpacity>
      {reactions}
      {time && <Text style={styles.time}>{time}</Text>}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:          { paddingHorizontal: Space.md, marginVertical: Space.sm, alignItems: 'stretch' },
  flex:          { flex: 1 },
  card:          { backgroundColor: c.bg2, borderRadius: Radius.ticket, borderWidth: 1.5, borderColor: c.line, padding: Space.lg, gap: Space.sm },
  challengeCard: { borderColor: c.ticketLine },
  from:          { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginBottom: Space.xs, marginLeft: Space.xxs },
  fromName:      { fontSize: FontSizes.xs, fontWeight: '800', color: c.text },
  kickerRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  kicker:        { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryText },
  challengeText: { fontSize: FontSizes.md, fontWeight: '800', color: c.text, lineHeight: 22 },
  context:       { fontSize: FontSizes.xs, color: c.muted },
  twist:         { backgroundColor: c.bg3, borderRadius: Radius.md, padding: Space.sm, gap: Space.xxs },
  twistHead:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  twistLabel:    { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
  twistText:     { fontSize: FontSizes.sm, color: c.text },
  // Not a Button: the whole card is the touch target, this is its visible call to action (the primary button's look).
  cta:           { alignSelf: 'flex-start', minHeight: 48, justifyContent: 'center', ...ctaSurface(c), borderRadius: Radius.button, paddingHorizontal: Space.lg },
  ctaText:       { color: c.onCtaFill, fontSize: FontSizes.md, fontWeight: '800' },
  authorRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  author:        { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  avatar:        { width: 30, height: 30, borderRadius: 15 },
  avatarEmpty:   { backgroundColor: c.bg3, alignItems: 'center', justifyContent: 'center' },
  avatarLetter:  { fontSize: FontSizes.xs, fontWeight: '800', color: c.text },
  nameRow:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  name:          { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.text },
  sub:           { fontSize: FontSizes.xs, color: c.muted },
  photo:         { width: '100%', aspectRatio: 4 / 3, borderRadius: 14, backgroundColor: c.bg3 },
  modeChip:      { paddingHorizontal: Space.sm, paddingVertical: Space.xxs, borderRadius: Radius.full },
  modeLocal:     { backgroundColor: c.primaryTint },
  modeTraveler:  { backgroundColor: c.travelerBg },
  modeText:      { fontSize: FontSizes.xs, fontWeight: '700' },
  modeLocalText: { color: c.primaryOnTint },
  modeTravelerText: { color: c.travelerText },
  spot:          { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  spotText:      { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryText },
  themeChip:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.xs, borderRadius: Radius.full, backgroundColor: c.primaryTint },
  themeText:     { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryOnTint },
  voteRight:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  share:         { minHeight: 32, paddingHorizontal: Space.xs, justifyContent: 'center' },
  caption:       { fontSize: FontSizes.sm, color: c.text },
  proofOf:       { fontSize: FontSizes.xs, color: c.muted },
  time:          { fontSize: FontSizes.xs, color: c.muted, marginTop: Space.xs, alignSelf: 'flex-start' },
  voteRow:       { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.md },
  strip:         { flexDirection: 'row', gap: Space.sm },
  stripCell:     { flex: 1, aspectRatio: 1 },
  stripPhoto:    { width: '100%', height: '100%', borderRadius: Radius.md, backgroundColor: c.bg3 },
  stripMore:     { ...StyleSheet.absoluteFill, borderRadius: Radius.md, backgroundColor: c.scrim, alignItems: 'center', justifyContent: 'center' },
  stripMoreText: { color: c.white, fontSize: FontSizes.md, fontWeight: '800' },
  proposedBy:    { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  proposedByText:{ flexShrink: 1, fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryText },
  winnerBy:      { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 32, maxWidth: '100%',
                   borderRadius: 999, paddingHorizontal: Space.sm, backgroundColor: c.goldTint, borderWidth: 1, borderColor: c.gold },
  winnerByOnPhoto: { backgroundColor: c.photoPill, borderColor: c.onPhotoLine },
  winnerByText:  { flexShrink: 1, fontSize: FontSizes.xs, fontWeight: '800', color: c.text },
  winnerByCity:  { flexShrink: 1, fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  top3:          { borderTopWidth: 1, borderTopColor: c.line, paddingTop: Space.sm, gap: Space.sm },
  top3Head:      { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  topVotesRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  more:          { width: 44, height: 44, marginRight: -10, marginTop: -10, alignItems: 'center', justifyContent: 'center' },
  top3Title:     { fontSize: FontSizes.xs, fontWeight: '800', color: c.muted, textTransform: 'uppercase', letterSpacing: 0.4 },
  topRow:        { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  topThumb:      { width: 32, height: 32, borderRadius: Radius.sm, backgroundColor: c.bg3 },
  topWho:        { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.sm, minWidth: 0 },
  topName:       { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.text },
  whereRow:      { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  flexShrink:    { flexShrink: 1 },
  topVotesHit:   { minWidth: 44, minHeight: 44, justifyContent: 'flex-end' },
  topVotes:      { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
});
