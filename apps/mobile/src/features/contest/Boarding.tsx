import { useEffect, useRef, useState } from 'react';
import { AccessibilityInfo, Animated, Easing, Platform, Pressable, Share, Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import * as Haptics from 'expo-haptics';
import { BASE_URL, Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Avatar, Button, Card, Sheet, SheetScrollView, SheetTitle } from '@/ui';
import { fetchCrew } from '@/features/invites/invite';
import { track } from '@/services/analytics';
import { SharePanel } from '@/features/share/SharePanel';
import type { ShareContent } from '@/features/share/content';
import { campaignName, contestDate, contestGoal, fallbackOf, unlockLine, type ContestMeJoined, type ContestOverview, type ContestSeason } from './contest';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';

/**
 * The players' goal on the Trip's Overview, one row: the latest players' avatars, "186 players"
 * (below the server's showFrom: "Be one of the first players", never a count near 0) and Invite.
 * With a players' goal (Admin › Launch Season, may be empty), one short line under it: "Trip unlocks
 * at 500 players · details". The row opens the sheet: the goal and its progress, my place in the race,
 * what happens if it isn't reached, and the invite share right there. Without a goal, nothing says
 * "unlock": the prize is unconditional. Plain words since 2026-12-07 (no flight metaphor), and never the
 * photo number here: a player counts from their first photo; the final week's photos have their own card.
 */
type Counter = NonNullable<ContestOverview['counter']>;
const isOver = (s: ContestSeason) => s.phase === 'over' || s.phase === 'ended';

export function boardingState(counter: Counter) {
  const goal = contestGoal(counter);
  const reached = goal === null || (counter.reached ?? counter.players >= goal);
  const showCount = counter.players > 0 && (counter.players >= (counter.showFrom ?? 0) || (goal !== null && reached));
  return { goal, reached, showCount };
}

/**
 * The boarding row only while boarding still means something (critique 2026-11-29): never after the end
 * (the winner card says how it went), nor in the final week while the players' goal isn't reached
 * (no more "be among the first to board" when the trip won't take off).
 */
export function showBoardingRow(s: ContestSeason, counter: Counter): boolean {
  if (isOver(s)) return false;
  return !(s.phase === 'final' && !boardingState(counter).reached);
}

export function BoardingRow({ season: s, counter, onOpen, onInvite }: {
  season: ContestSeason; counter: Counter; onOpen: () => void; onInvite: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const { goal, reached, showCount } = boardingState(counter);
  const status = showCount ? t('trip.board.onBoard', { count: counter.players }) : t('trip.board.first');
  const faces = (counter.recent ?? []).slice(0, 4);
  return (
    <Card style={styles.card}>
      <Pressable onPress={onOpen} style={({ pressed }) => [styles.row, pressed && { opacity: 0.85 }]} accessibilityRole="button"
                 accessibilityLabel={status} accessibilityHint={t('trip.board.a11yOpen')} testID="trip-boarding">
        {faces.length > 0 && showCount ? (
          <View style={[styles.faces, { width: 28 + (faces.length - 1) * 18 }]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            {faces.map((f, i) => (
              <View key={f.userId} style={[styles.face, { left: i * 18, zIndex: 10 - i }]}>
                <Avatar uri={f.photoUrl} name={f.name ?? ''} size={28} />
              </View>
            ))}
          </View>
        ) : (
          <View style={styles.planeDot}><Ionicons name="people" size={16} color={colors.onCtaFill} /></View>
        )}
        <Text style={[styles.status, !showCount && { color: colors.primaryText }]} numberOfLines={2} maxFontSizeMultiplier={1.4}>{status}</Text>
        <Pressable onPress={() => { Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {}); onInvite(); }}
                   style={({ pressed }) => [styles.invite, pressed && { opacity: 0.8 }]} accessibilityRole="button" hitSlop={6} testID="trip-boarding-invite">
          <CtaFill />
          <Ionicons name="person-add-outline" size={IconSize.sm} color={colors.onCtaFill} />
          <Text style={styles.inviteText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('trip.board.invite')}</Text>
        </Pressable>
      </Pressable>
      {goal !== null && !isOver(s) && (
        <Pressable onPress={onOpen} accessibilityRole="button" hitSlop={4} style={styles.unlock} testID="trip-unlock-line">
          <Ionicons name={reached ? 'lock-open' : 'lock-closed-outline'} size={14} color={reached ? colors.green : colors.muted} />
          <Text style={styles.unlockText} numberOfLines={1} maxFontSizeMultiplier={1.3}>
            {unlockLine(counter, t)}
            <Text style={styles.unlockLink}>{' · '}{t('trip.board.details')}</Text>
          </Text>
        </Pressable>
      )}
    </Card>
  );
}

/** The Boarding sheet: the explanation, then my invite share (the Boarding card and the targets). */
export function BoardingSheet({ visible, season: s, counter, me, buildShare, onClose }: {
  visible: boolean; season: ContestSeason; counter: Counter; me: ContestOverview['me'] | null;
  buildShare: () => Promise<ShareContent | null>; onClose: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const router = useRouter();
  const { account } = useApp();
  const { goal, reached, showCount } = boardingState(counter);
  const [content, setContent] = useState<ShareContent | null>(null);
  useEffect(() => {
    if (!visible) return;
    buildShare().then(setContent).catch(() => {});
  }, [visible]);   // eslint-disable-line react-hooks/exhaustive-deps

  const pct = goal === null ? 1 : reached ? 1 : showCount ? Math.min(1, counter.players / Math.max(1, goal)) : 0;
  // The players' goal as a shared goal (2026-12-07, the owner's texts, same as /join): "N players to go" from the season's
  // "show the count from", else "Be one of the first players"; "Unlocked! The trip is on." once reached.
  const remaining = goal === null ? 0 : Math.max(0, goal - counter.players);
  const status = goal !== null && reached ? t('trip.unlock.reached')
    : !showCount ? t('trip.board.first')
    : goal !== null ? t(remaining === 1 ? 'trip.unlock.toGoOne' : 'trip.unlock.toGo', { remaining }) : t('trip.board.onBoard', { count: counter.players });
  // The fallback prize only once Admin has set it (critique 2026-11-29).
  const fallback = fallbackOf(s);
  const signUp = () => { onClose(); router.push(`/auth-gate?reason=contest&returnTo=${encodeURIComponent(s.phase === 'upcoming' ? '/trip' : '/contest-join')}` as never); };
  const destination = s.tab?.destination?.trim() || '';
  const friendPts = s.points?.friend ?? null;

  return (
    <Sheet visible={visible} onClose={onClose} closeLabel={t('back', { ns: 'daily' })}>
      <SheetScrollView contentContainerStyle={styles.sheet} testID="trip-boarding-sheet">
        <SheetTitle>{unlockLine(counter, t) ?? t('trip.board.title')}</SheetTitle>
        {/* The title says where we are; below it the bar once the count is shown, else "Be one of the first players". */}
        {(goal === null || (!showCount && !reached)) && <Text style={showCount || reached ? styles.seats : styles.seatsFirst}>{status}</Text>}
        {goal !== null && (showCount || reached) && <Track pct={pct} reached={reached} />}
        <Text style={styles.muted}>
          {goal === null ? t('trip.board.noGoalText') : reached ? t('trip.board.fullText') : t('trip.unlock.line', { destination })}
        </Text>

        {/* My place in the race, or the one a guest would get. */}
        {!isOver(s) && <TripTicket season={s} counter={counter} me={me} onPress={account ? () => {} : signUp} />}

        {goal !== null && !reached && !!fallback && (
          <View style={styles.fallback}>
            <Ionicons name="gift-outline" size={IconSize.sm} color={colors.primaryOnTint} />
            <Text style={styles.fallbackText}>
              {isOver(s) ? t('trip.board.notFullText', { prize: fallback }) : t('trip.unlock.below', { prize: fallback })}
            </Text>
          </View>
        )}

        {goal !== null && !isOver(s) && <InviteFriends season={s} reached={reached} goal={goal} destination={destination} />}
        {goal !== null && !isOver(s) && !!account && friendPts !== null && <Text style={styles.note}>{t('trip.unlock.note', { points: friendPts })}</Text>}
        {goal === null && (
          <>
            <Text style={[styles.inviteTitle]} accessibilityRole="header">{t('trip.board.inviteTitle')}</Text>
            <Text style={styles.muted}>{account ? t('trip.board.inviteText') : t('trip.board.inviteTextGuest', { name: campaignName(s, t) })}</Text>
          </>
        )}
        {content ? <SharePanel content={content} source="trip_boarding" compact previewHeight={250} /> : <View style={{ height: 120 }} />}
      </SheetScrollView>
    </Sheet>
  );
}

/**
 * "Invite your friends" (2026-12-07, the owner's texts, same as /join): the phone's share sheet. A member shares their
 * invite link (a friend's first photo = friend points for them), a guest the /join page (utm share/join). The trip's length
 * only from the season's itinerary (one entry a day), its destination from Admin; the goal sentence until it's reached.
 */
function InviteFriends({ season: s, reached, goal, destination }: { season: ContestSeason; reached: boolean; goal: number; destination: string }) {
  const { t, i18n } = useTranslation('me');
  const { account } = useApp();
  const days = (s.itinerary?.length ?? 0) >= 2 ? s.itinerary!.length : null;
  const trip = destination ? (days ? t('trip.unlock.tripDays', { days, destination }) : t('trip.unlock.tripNoDays', { destination })) : null;
  if (!trip) return null;
  const go = async () => {
    const props = { surface: 'trip_app', signed_in: !!account, platform: Platform.OS };
    track('join_share_clicked', props);
    let link = '';
    if (account) { try { link = (await fetchCrew()).link; } catch { /* the page's link below */ } }
    if (!link) {
      const lang = i18n.language && i18n.language !== 'en' ? `/${i18n.language.toLowerCase()}` : '';
      link = `${BASE_URL}${lang}/join?utm_source=share&utm_medium=join`;
    }
    const text = account && link.includes('ref=')
      ? t(reached ? 'trip.unlock.shareMemberOn' : 'trip.unlock.shareMember', { trip, goal })
      : t(reached ? 'trip.unlock.shareVisitorOn' : 'trip.unlock.shareVisitor', { trip, goal });
    try {
      const r = await Share.share(Platform.OS === 'ios' ? { message: text, url: link } : { message: `${text} ${link}` });
      if (r.action === Share.sharedAction) track('join_share_completed', props);
    } catch { /* closed */ }
  };
  return <Button variant="secondary" icon="person-add-outline" label={t('trip.unlock.invite')} onPress={go} testID="trip-invite-friends" />;
}

/**
 * My place in the race (2026-12-07, was the boarding-pass ticket): "Player no. 12", the order players joined, and
 * the start date. A guest or a member who hasn't joined: the number they would get, the card leads to joining.
 * Never a photo count: the final week's photos have their own card (FinalQualify).
 */
export function TripTicket({ season: s, counter, me, onPress }: {
  season: ContestSeason; counter: Counter; me: ContestOverview['me'] | null; onPress: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const { account } = useApp();
  const joined = account && me?.joined === true && !(me as ContestMeJoined).excluded && !(me as ContestMeJoined).disqualified ? (me as ContestMeJoined) : null;
  const n = joined?.seat ?? counter.seatNext ?? null;
  const started = s.phase !== 'upcoming';
  const date = t(started ? 'trip.place.started' : 'trip.place.starts', { date: contestDate(s.startDate, i18n.language) });
  const big = n === null ? null : joined ? t('trip.place.player', { n }) : t('trip.place.next', { n });
  return (
    <Pressable onPress={onPress} style={({ pressed }) => [styles.place, pressed && { opacity: 0.85 }]} accessibilityRole="button"
               accessibilityLabel={n !== null ? t('trip.place.a11y', { n, date }) : t('trip.place.title')} testID="trip-ticket">
      <View style={styles.placeIcon}><Ionicons name={joined ? 'flag' : 'flag-outline'} size={20} color={colors.primaryText} /></View>
      <View style={{ flex: 1, gap: 2 }}>
        <Text style={styles.placeKicker}>{t('trip.place.title')}</Text>
        {!!big && <Text style={styles.placeBig} maxFontSizeMultiplier={1.4}>{big}</Text>}
        <Text style={styles.muted}>{date}</Text>
      </View>
      {!joined && <Ionicons name="chevron-forward" size={18} color={colors.primaryText} />}
    </Pressable>
  );
}

/** "Create your account to join the race": the friendly locked card for people without an account. */
export function LockedPass({ onPress, text }: { onPress: () => void; text?: string }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  return (
    <Pressable onPress={onPress} style={({ pressed }) => [styles.locked, pressed && { opacity: 0.85 }]} accessibilityRole="button" testID="trip-locked">
      <View style={styles.lockedIcon}><Ionicons name="flag-outline" size={20} color={colors.primaryText} /></View>
      <View style={{ flex: 1, gap: 2 }}>
        <Text style={styles.lockedTitle}>{text ?? t('trip.board.locked')}</Text>
        <Text style={styles.muted}>{t('trip.board.lockedText')}</Text>
      </View>
      <Ionicons name="chevron-forward" size={18} color={colors.primaryText} />
    </Pressable>
  );
}

function Track({ pct, reached }: { pct: number; reached: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const [width, setWidth] = useState(0);
  const pos = useRef(new Animated.Value(0)).current;
  useEffect(() => {
    if (!width) return;
    const to = pct * width;
    AccessibilityInfo.isReduceMotionEnabled().then(still => {
      if (still) { pos.setValue(to); return; }
      Animated.timing(pos, { toValue: to, duration: 1200, easing: Easing.out(Easing.cubic), useNativeDriver: true }).start();
    }).catch(() => pos.setValue(to));
  }, [width, pct, pos]);
  return (
    <View style={styles.track} onLayout={e => setWidth(e.nativeEvent.layout.width)} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <View style={styles.trackBg} />
      <View style={[styles.trackFill, { width: `${pct * 100}%` }]} />
      <Animated.View style={[styles.trackDot, { transform: [{ translateX: pos }] }]} />
      <View style={styles.trackGift}><Ionicons name="gift" size={22} color={reached ? colors.medalGold : colors.muted} /></View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:       { paddingVertical: Space.sm, paddingHorizontal: Space.md, gap: Space.xs },
  row:        { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48 },
  faces:      { height: 32 },
  face:       { position: 'absolute', top: 0, borderRadius: 16, borderWidth: 2, borderColor: c.bg2, overflow: 'hidden' },
  planeDot:   { width: 32, height: 32, borderRadius: 16, backgroundColor: c.ctaTop, alignItems: 'center', justifyContent: 'center' },
  status:     { ...Type.label, fontSize: 16, color: c.text, flex: 1, fontVariant: ['tabular-nums'] },
  invite:     { flexDirection: 'row', alignItems: 'center', gap: 4, ...ctaSurface(c), borderBottomWidth: 2, borderRadius: Radius.control, paddingHorizontal: Space.md, minHeight: 38 },
  inviteText: { ...Type.caption, fontWeight: '800', color: c.onCtaFill },
  unlock:     { flexDirection: 'row', alignItems: 'center', gap: 6, paddingTop: Space.xs, borderTopWidth: 1, borderTopColor: c.line, minHeight: 32 },
  unlockText: { ...Type.caption, color: c.muted, flex: 1 },
  unlockLink: { fontWeight: '800', color: c.primaryText },
  sheet:      { gap: Space.sm, paddingBottom: Space.lg },
  seats:      { ...Type.title, color: c.text, fontVariant: ['tabular-nums'] },
  seatsFirst: { ...Type.title, color: c.primaryText },
  muted:      { ...Type.caption, color: c.muted },
  inviteTitle:{ ...Type.label, color: c.text, marginTop: Space.sm },
  locked:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, padding: Space.md, borderRadius: Radius.card,
                borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.primaryText, backgroundColor: c.primaryTint, minHeight: 64 },
  lockedIcon: { width: 40, height: 40, borderRadius: 12, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center', transform: [{ rotate: '-4deg' }] },
  lockedTitle:{ ...Type.label, fontSize: 15, color: c.primaryOnTint },
  track:      { height: 34, justifyContent: 'center', marginRight: 26 },
  trackBg:    { position: 'absolute', left: 0, right: 0, height: 12, borderRadius: 6, backgroundColor: c.primaryTint },
  trackFill:  { position: 'absolute', left: 0, height: 12, borderRadius: 6, backgroundColor: c.cta },
  trackDot:   { position: 'absolute', left: -9, top: 8, width: 18, height: 18, borderRadius: 9, backgroundColor: c.cta, borderWidth: 3, borderColor: c.bg2 },
  trackGift:  { position: 'absolute', right: -28, top: 5 },
  place:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, padding: Space.md, borderRadius: Radius.card,
                borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2, minHeight: 72 },
  placeIcon:  { width: 40, height: 40, borderRadius: 20, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  placeKicker:{ ...Type.caption, fontWeight: '800', color: c.muted },
  placeBig:   { ...Type.title, color: c.text, fontVariant: ['tabular-nums'] },
  fallback:   { flexDirection: 'row', gap: Space.xs, alignItems: 'flex-start', backgroundColor: c.primaryTint, borderRadius: Radius.inner, padding: Space.sm },
  fallbackText: { ...Type.body, color: c.primaryOnTint, flex: 1 },
  note:       { ...Type.caption, color: c.muted, textAlign: 'center' },
});
