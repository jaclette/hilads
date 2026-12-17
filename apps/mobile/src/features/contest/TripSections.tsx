import { useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Radius, Type, IconSize, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { Avatar, Button, Card, Crown } from '@/ui';
import { api } from '@/api/client';
import type { Crew } from '@/features/invites/invite';
import { contestDate, contestGoal, fallbackOf, phaseDay, type ContestMeJoined, type ContestMeNotJoined, type ContestOverview, type ContestRanking,
         type ContestPoints, type ContestRow, type ContestSeason } from './contest';
import { shortLeft, useNow } from './Countdown';
import { Podium } from './RankingParts';
import { ordinal } from '@/lib/ordinal';
import { SouvenirLine } from './SouvenirLine';
import { LS } from './HalongArt';
import { BoardingRow, BoardingSheet, LockedPass, showBoardingRow, TripTicket } from './Boarding';
import { FinalQualify } from './FinalQualify';
import { HowToWin } from './HowToWin';
import type { ShareContent } from '@/features/share/content';
import { useTripNotify } from './useTripNotify';
import { CountryGateCard, useCountryGate } from './CountryGate';
import { needsConfirm, PendingEmailCard } from './ConfirmEmailSheet';
import { countryName } from '@/features/compare/HomeCityPicker';
import { PlayCard, BonusDivider, BonusCard, PointsNotes } from '@/features/scoring/PointsCards';
import { openUrl } from '@/lib/openUrl';

/**
 * The Trip tab's four sections (app/(tabs)/trip.tsx). Plain language, every number from the server:
 * the campaign's dates and goal (Admin › Launch Season), the regular Hilads points (config/scoring.php),
 * my friends (GET /me/invite, the regular invite rule).
 */
export const SECTIONS = ['overview', 'ranking', 'friends', 'rules'] as const;
export type TripSection = typeof SECTIONS[number];
type Cta = (name: string, extra?: Record<string, unknown>) => void;

const isOver = (s: ContestSeason) => s.phase === 'over' || s.phase === 'ended';
/** The day after the end date: the winner's day. */
function dayAfter(date: string): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + 1);
  return d.toISOString().slice(0, 10);
}
function dayBefore(date: string): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() - 1);
  return d.toISOString().slice(0, 10);
}

// ── Overview ──────────────────────────────────────────────────────────────────

export function TripOverview({ data, ranking, crew, onSection, onCta, onShareBoarding, buildShare }: {
  data: ContestOverview; ranking: ContestRanking | null; crew: Crew | null; onSection: (s: TripSection) => void; onCta: Cta; onShareBoarding: () => void;
  buildShare: () => Promise<ShareContent | null>;
}) {
  const s = data.season!;
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  const { account } = useApp();
  const [sheet, setSheet] = useState(false);
  // Excluded countries (2026-12-09): "not available in your country" instead of the join / "I'm in" buttons.
  const gate = useCountryGate(data);
  return (
    <View style={styles.stack}>
      {s.isTest && (
        <View style={styles.testNote} accessibilityRole="alert">
          <Ionicons name="flask-outline" size={IconSize.sm} color="#FFFFFF" />
          <Text style={styles.testNoteText}>{t('trip.testNote')}</Text>
        </View>
      )}
      {/* Created on its address alone (2026-12-17): the code card (recovery, then photos); else the link card (H3). */}
      {needsConfirm(account) ? <PendingEmailCard />
        : data.me?.joined === true && (data.me as ContestMeJoined).emailVerified === false && <ConfirmEmailCard />}
      {isOver(s) && <WinnerCard data={data} ranking={ranking} />}
      <PhaseTimeline season={s} />
      {data.counter && (
        <>
          {showBoardingRow(s, data.counter) && <BoardingRow season={s} counter={data.counter} onOpen={() => { onCta('boarding_open'); setSheet(true); }}
                       onInvite={() => { onCta('boarding_share'); onShareBoarding(); }} />}
          <BoardingSheet visible={sheet} season={s} counter={data.counter} me={data.me ?? null} buildShare={() => buildShare()}
                         onClose={() => setSheet(false)} />
        </>
      )}
      {!isOver(s) && gate.gated && gate.country && <CountryGateCard country={gate.country} onElsewhere={() => { onCta('country_elsewhere'); gate.liveElsewhere(); }} />}
      {!isOver(s) && !gate.gated && data.counter && <TicketBlock data={data} onCta={onCta} onOpen={() => { onCta('ticket'); setSheet(true); }} />}
      {!isOver(s) && <FinalQualify data={data} />}
      {!isOver(s) && <MyStatus data={data} />}
      {(isOver(s) || !gate.gated) && <PrimaryCta data={data} crew={crew} onSection={onSection} onCta={onCta} />}
    </View>
  );
}

/** Where "Grab my seat" leads: sign-up, then the race's join form once it's on (else back to the Trip). */
export function grabSeatPath(s: ContestSeason): string {
  return `/auth-gate?reason=contest&returnTo=${encodeURIComponent(s.phase === 'upcoming' ? '/trip' : '/contest-join')}`;
}

/**
 * The boarding pass on the overview. A guest: the ticket waiting for its passenger, "🎟️ Grab my seat"
 * (sign-up → the join form → back to Trip, the invite code kept), the honest helper line, and before
 * the start "🔔 Remind me when it starts" (outlined). A member: the same ticket as my boarding pass
 * (my handle, my city, my seat, my photos); joining / notify stay in the primary button below.
 */
function TicketBlock({ data, onCta, onOpen }: { data: ContestOverview; onCta: Cta; onOpen: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const router = useRouter();
  const { t } = useTranslation('me');
  const { account } = useApp();
  const notify = useTripNotify(data);
  const s = data.season!;
  const me = data.me;
  const grab = () => { onCta('grab_seat'); router.push(grabSeatPath(s) as never); };
  if (!account) {
    return (
      <View style={styles.ticketBlock}>
        <TripTicket season={s} counter={data.counter!} me={null} onPress={grab} />
        <Button label={t('trip.ticket.grab')} onPress={grab} testID="trip-cta" />
        <Text style={styles.ticketHelp}>{t('trip.ticket.helper')}</Text>
        {s.phase === 'upcoming' && (
          <Button variant="secondary" label={t(notify.notified ? 'trip.ticket.remindOn' : 'trip.ticket.remind')} loading={notify.busy}
                  onPress={() => { if (!notify.notified) { onCta('notify', { guest: true }); notify.notify(); } }} testID="trip-remind" />
        )}
        {s.phase === 'upcoming' && notify.notified && <Text style={styles.ticketHelp}>{t('trip.cta.notifyOnLine')}</Text>}
      </View>
    );
  }
  const joinable = me?.joined === false && me.canJoin;
  return (
    <TripTicket season={s} counter={data.counter!} me={me ?? null}
                onPress={joinable ? () => { onCta('join'); router.push('/contest-join' as never); } : onOpen} />
  );
}

/**
 * The race → Final week → Winner, with their dates (Admin › Launch Season), the current one
 * highlighted with "Now · day 2 of 2". Before the start, nothing is highlighted (the header counts down).
 */
function PhaseTimeline({ season: s }: { season: ContestSeason }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const d = (x: string) => contestDate(x, i18n.language);
  const now = s.phase === 'season' ? 0 : s.phase === 'final' ? 1 : isOver(s) ? 2 : -1;
  const raceEnd = dayBefore(s.finalWeekStart);
  const steps = [
    { icon: 'flag-outline' as const, title: t('trip.phases.race'), when: raceEnd >= s.startDate ? `${d(s.startDate)} – ${d(raceEnd)}` : d(s.startDate), from: s.startDate, to: raceEnd },
    { icon: 'flash-outline' as const, title: t('trip.phases.final'), when: `${d(s.finalWeekStart)} – ${d(s.endDate)}`, from: s.finalWeekStart, to: s.endDate },
    { icon: 'trophy-outline' as const, title: t('trip.phases.winner'), when: d(dayAfter(s.endDate)), from: null, to: null },
  ];
  return (
    <View style={styles.timeline}>
      {steps.map((st, i) => {
        const on = i === now, done = i < now;
        const day = on && st.from && st.to ? phaseDay(s.today, st.from, st.to) : null;
        const nowText = day ? t('trip.phases.nowDay', { day: day.day, days: day.days }) : t('trip.phases.now');
        return (
          <View key={i} style={[styles.phase, on && styles.phaseOn, done && styles.phaseDone]} accessible
                accessibilityLabel={`${st.title}, ${st.when}${on ? `, ${nowText}` : done ? `, ${t('trip.phases.done')}` : ''}`}>
            <Ionicons name={done ? 'checkmark-circle' : st.icon} size={20} color={on ? colors.onCta : done ? colors.green : colors.primaryText} />
            <Text style={[styles.phaseTitle, on && { color: colors.onCta }]} numberOfLines={2} maxFontSizeMultiplier={1.3}>{st.title}</Text>
            <Text style={[styles.phaseWhen, on && { color: colors.onCta, opacity: 0.85 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.8} maxFontSizeMultiplier={1.3}>{st.when}</Text>
            {on && <Text style={styles.phaseNow} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.75} maxFontSizeMultiplier={1.3}>{nowText}</Text>}
          </View>
        );
      })}
    </View>
  );
}

/** My place: rank tag, points, the gap to the next rank; "Play to enter the race" before my first points (never "#1" with 0). */
function MyStatus({ data }: { data: ContestOverview }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('me');
  const { account } = useApp();
  const s = data.season!;
  const me = data.me;
  // No account: how to win, in one line (critique 2026-11-29); the ticket block above has the sign-up.
  if (!account) {
    return (
      <View style={styles.board}>
        <Text style={styles.boardTitle}>{t('trip.me.joinTitle')}</Text>
        <Text style={styles.boardMuted}>{t('trip.me.guestHow')}</Text>
      </View>
    );
  }
  if (s.phase === 'upcoming') {
    return (
      <View style={styles.board}>
        <Text style={styles.boardTitle}>{t('trip.me.upcomingTitle')}</Text>
        <Text style={styles.boardMuted}>{t('trip.me.upcomingText', { date: contestDate(s.startDate, i18n.language) })}</Text>
      </View>
    );
  }
  if (!me) {
    return (
      <View style={styles.board}>
        <Text style={styles.boardTitle}>{t('trip.me.joinTitle')}</Text>
        <Text style={styles.boardMuted}>{t('trip.me.joinText')}</Text>
      </View>
    );
  }
  if (me.joined === false) {
    const why = (me as ContestMeNotJoined).reason;
    return (
      <View style={styles.board}>
        <Text style={styles.boardTitle}>{t('trip.me.joinTitle')}</Text>
        <Text style={styles.boardMuted}>{me.canJoin ? t('trip.me.joinText') : why === 'closed' ? t('trip.me.closed') : t('trip.me.cantJoin')}</Text>
      </View>
    );
  }
  const j = me as ContestMeJoined;
  if (j.disqualified) return <View style={styles.board}><Text style={styles.boardMuted}>{t('contest.dq')}</Text></View>;
  if (j.excluded) {
    // The country they declared was excluded after they joined (2026-12-09): one line, no push.
    return <View style={styles.board}><Text style={styles.boardMuted}>{j.excludedCountry
      ? t('trip.countryOut', { country: countryName(j.excludedCountry, i18n.language) }) : t('contest.excluded')}</Text></View>;
  }
  const race = j.race;
  if (race?.part === 'final' && j.finalEligible === false) return null;
  if (!race || race.rank === null || race.points <= 0) {
    return (
      <View style={styles.board} accessible accessibilityLabel={`${t('trip.me.notScored')}. ${t('trip.me.notScoredText')}`}>
        <View style={styles.boardTop}>
          <View style={styles.rankTagEmpty}><Ionicons name="flag-outline" size={20} color={LS.board} /></View>
          <View style={{ flex: 1 }}>
            <Text style={styles.boardTitle}>{t('trip.me.notScored')}</Text>
            <Text style={styles.boardMuted}>{t(race?.part === 'final' ? 'trip.me.notScoredFinal' : 'trip.me.notScoredText')}</Text>
          </View>
        </View>
      </View>
    );
  }
  const moved = race.prevRank != null ? race.prevRank - race.rank : null;
  const final = race.part === 'final';
  const line = race.rank === 1 ? t('trip.me.leading')
    : race.gap === 0 ? t('trip.me.tie', { rank: race.rank - 1 })
    : t('trip.me.gap', { count: race.gap ?? 0, rank: race.rank - 1 });
  const above = race.gap != null ? race.points + race.gap : race.points;
  const pct = race.rank === 1 ? 1 : Math.max(0.04, Math.min(1, race.points / Math.max(1, above)));
  return (
    <View style={styles.board} accessible
          accessibilityLabel={`${t('trip.me.rank', { rank: race.rank })}. ${t('contest.pts', { count: race.points })}. ${line}`}>
      <View style={styles.boardTop}>
        <Text style={styles.rankTag}>{race.rank}</Text>
        <View style={{ flex: 1 }}>
          {final && <Text style={styles.boardKicker}>{t('trip.me.finalLive')}</Text>}
          <Text style={styles.boardTitle}>{t('trip.me.rank', { rank: race.rank })}</Text>
          <Text style={styles.boardMuted}>{t('contest.pts', { count: race.points })} · {line}</Text>
        </View>
        {moved !== null && moved !== 0 && (
          <Text style={[styles.move, { color: moved > 0 ? '#7FD9A4' : '#FF9C8A' }]}>{moved > 0 ? `▲${moved}` : `▼${-moved}`}</Text>
        )}
      </View>
      <View style={styles.boardBar}><View style={[styles.boardBarFill, { width: `${pct * 100}%` }]} /></View>
      {final && race.headstart > 0 && <Text style={styles.boardMuted}>{t('trip.me.headstart', { count: race.headstart })}</Text>}
    </View>
  );
}

/** The one primary action of the moment. */
function PrimaryCta({ data, crew, onSection, onCta }: { data: ContestOverview; crew: Crew | null; onSection: (s: TripSection) => void; onCta: Cta }) {
  const styles = useThemedStyles(makeStyles);
  const router = useRouter();
  const { t } = useTranslation('me');
  const { account, city } = useApp();
  const daily = useDailyToday(city?.channelId);
  const notify = useTripNotify(data);
  const s = data.season!;
  const me = data.me;
  if (isOver(s)) {
    return <Button variant="secondary" icon="podium-outline" label={t('trip.cta.ranking')} onPress={() => { onCta('see_ranking'); onSection('ranking'); }} testID="trip-cta" />;
  }
  if (!account) return null;   // guests: "Grab my seat" and "Remind me" sit under the ticket
  if (s.phase === 'upcoming') {
    // "I'm in" (push permission asked on the tap).
    // "I'm in": before the tap, the consent line for the one start-day email; after it, the promise.
    return (
      <View style={styles.played}>
        <Button icon={notify.notified ? 'checkmark-circle-outline' : 'notifications-outline'} variant={notify.notified ? 'secondary' : 'primary'} loading={notify.busy}
                label={t(notify.notified ? 'trip.cta.notifyOn' : 'trip.cta.notify')} testID="trip-cta"
                onPress={() => { if (!notify.notified) { onCta('notify', { guest: !account }); notify.notify(); } }} />
        <Text style={styles.ticketHelp}>{t(notify.notified ? 'trip.cta.notifyOnLine' : 'trip.cta.notifyConsent')}</Text>
      </View>
    );
  }
  if (!me) return null;
  if (me.joined === false) {
    return me.canJoin
      ? <Button icon="rocket-outline" label={t('trip.cta.join')} onPress={() => { onCta('join'); router.push('/contest-join' as never); }} testID="trip-cta" />
      : null;
  }
  if ((me as ContestMeJoined).disqualified || (me as ContestMeJoined).excluded) return null;
  const played = !!daily.data?.myProof;
  if (!played) {
    return <Button icon="camera-outline" label={t('trip.cta.play')} onPress={() => { onCta('play'); router.navigate('/(tabs)/today' as never); }} testID="trip-cta" />;
  }
  return (
    <View style={styles.played}>
      <View style={styles.playedRow}>
        <Ionicons name="checkmark-circle" size={IconSize.md} color={styles.playedText.color as string} />
        <Text style={styles.playedText}>{t('trip.cta.played')}</Text>
      </View>
      <Button icon="person-add-outline" label={t('trip.cta.invite')} testID="trip-cta"
              onPress={() => { onCta('invite', { friends: crew?.count ?? null }); onSection('friends'); }} />
    </View>
  );
}

/**
 * Security audit H3: a participant's points count once their email is confirmed. The link opens on the web
 * (hilads.live/verify-email); this card sends a new one.
 */
function ConfirmEmailCard() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  const [state, setState] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const send = async () => {
    setState('sending');
    try {
      await api.post('/auth/verify-email/send');
      setState('sent');
    } catch {
      setState('error');
    }
  };
  return (
    <Card style={styles.card} accessibilityRole="alert">
      <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.confirmEmail.title')}</Text>
      <Text style={styles.text}>{t('trip.confirmEmail.text')}</Text>
      {state === 'sent' ? <Text style={styles.muted}>{t('trip.confirmEmail.sent')}</Text>
        : <Button label={t('trip.confirmEmail.send')} onPress={send} loading={state === 'sending'} />}
      {state === 'error' && <Text style={styles.muted}>{t('trip.confirmEmail.error')}</Text>}
    </Card>
  );
}

/** Over: results being checked (the provisional top 3), then the winner once confirmed. */
function WinnerCard({ data, ranking }: { data: ContestOverview; ranking: ContestRanking | null }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  const s = data.season!;
  const reached = contestGoal(data.counter) === null || (data.counter?.reached ?? false);
  const me = data.me?.joined === true ? (data.me as ContestMeJoined) : null;
  const w = s.winner;
  const name = w ? (w.username ? '@' + w.username : w.displayName ?? '') : '';
  const now = useNow(30_000);
  const announceAt = s.resultsAt ? Date.parse(s.resultsAt) : NaN;
  const announceLeft = !w && Number.isFinite(announceAt) && announceAt > now ? announceAt - now : null;
  return (
    <Card style={[styles.card, styles.cardReached, { alignItems: 'center' }]}>
      {w ? (
        <>
          <Crown size={34} />
          <Avatar uri={w.photoUrl} name={w.displayName ?? w.username ?? ''} size={88} />
          <Text style={[styles.cardTitle, { textAlign: 'center' }]} accessibilityRole="header">{t('trip.over.winnerTitle', { name })}</Text>
          <Text style={[styles.text, { textAlign: 'center' }]}>
            {reached ? t('trip.over.winnerTrip', { name, prize: s.prize?.title || s.name }) : fallbackOf(s) ? t('trip.over.winnerFallback', { name, prize: fallbackOf(s) }) : null}
          </Text>
        </>
      ) : (
        <>
          <Ionicons name="hourglass-outline" size={34} color={styles.cardTitle.color as string} />
          <Text style={[styles.cardTitle, { textAlign: 'center' }]} accessibilityRole="header">{t('trip.over.title')}</Text>
          <Text style={[styles.muted, { textAlign: 'center' }]}>{t('trip.over.text')}</Text>
          {/* The announcement time (Admin), while it is still to come; past it without a winner: "checking", no countdown. */}
          {announceLeft !== null && <Text style={[styles.text, { textAlign: 'center', fontWeight: '700' }]}>{t('trip.over.announceIn', { time: shortLeft(announceLeft, t) })}</Text>}
          {s.provisional === true && <Text style={styles.provisional}>{t('trip.over.provisional')}</Text>}
          {ranking && ranking.rows.length > 0 && <View style={{ alignSelf: 'stretch' }}><Podium rows={ranking.rows.slice(0, 3)} meId={me ? ranking.me?.userId ?? null : null} /></View>}
        </>
      )}
      {me?.finalRank ? <Text style={styles.youFinished}>{t('trip.over.yourRank', { rank: me.finalRank })}</Text> : null}
    </Card>
  );
}

// ── Ranking ───────────────────────────────────────────────────────────────────

/** The head start a place in the race would earn at the final week: (N - rank + 1) x per rank, 0 outside the top N (Contest::headstartPoints). */
export const headstartFor = (rank: number | null | undefined, topN: number, perRank = 1): number =>
  rank != null && rank >= 1 && rank <= topN ? (topN - rank + 1) * Math.max(1, perRank) : 0;

/** The season's head start: the top N, the points per rank, the most (#1) and the least (#N). */
export function headstartOf(s: ContestSeason): { topN: number; per: number; max: number; min: number } {
  const topN = s.rules.headstartTopN;
  const per = Math.max(1, s.rules.headstartPerRank ?? 1);
  return { topN, per, max: topN * per, min: per };
}

export function TripRanking({ season: s, ranking, meId, passPhotos = 0, onRules }: {
  season: ContestSeason; ranking: ContestRanking | null; meId: string | null;
  /** Photos before the final week to play it (Admin); 0 = no "qualified" marker. */
  passPhotos?: number;
  /** The legend leads to Rules (the final week). */
  onRules?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const final = ranking?.phase === 'final';
  const { topN: hs, per, max, min } = headstartOf(s);
  const mine = ranking?.me ?? null;
  const rows = ranking?.rows ?? [];
  const meInList = !!mine && rows.some(r => r.userId === mine.userId);
  // The race before the final week: the head-start zone, like qualification places in a football table (2026-11-30).
  const race = !final && s.phase === 'season' && hs > 0;
  const fewer = rows.length <= hs;
  const zoneRows = race ? rows.slice(0, hs) : [];
  const restRows = race ? rows.slice(hs) : rows.slice(3);
  // Qualified for the final week (the server's finalEligible): a check mark, its legend under the title.
  const hasPass = (r: ContestRow) => passPhotos > 0 && r.finalEligible === true;
  const bonus = (r: ContestRow) => (final ? r.headstart : race ? headstartFor(r.rank, hs, per) : 0);
  return (
    <View style={styles.stack}>
      <View style={styles.rowBetween}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t(final ? 'trip.ranking.final' : 'trip.ranking.before')}</Text>
        {s.phase === 'final' && (
          <View style={styles.livePill} accessible accessibilityLabel={t('trip.ranking.live')}>
            <View style={styles.liveDot} /><Text style={styles.liveText}>{t('trip.ranking.live')}</Text>
          </View>
        )}
        {/* After the close, until the winner is announced (2026-12-09). */}
        {s.provisional === true && <Text style={styles.provisional}>{t('trip.over.provisional')}</Text>}
      </View>
      {race && rows.length > 0 && (
        <Pressable style={styles.legend} onPress={onRules} disabled={!onRules} accessibilityRole={onRules ? 'button' : undefined}
                   accessibilityHint={onRules ? t('trip.ranking.legendHint') : undefined} testID="trip-zone-legend">
          <View style={styles.legendLine}>
            <View style={styles.swatch} />
            <Text style={styles.legendText}>{fewer ? t('trip.ranking.zoneAll', { count: hs }) : t('trip.ranking.zone', { count: hs, max, min, first: ordinal(1, i18n.language), last: ordinal(hs, i18n.language) })}</Text>
            {onRules && <Ionicons name="chevron-forward" size={IconSize.sm} color={colors.muted} />}
          </View>
          {passPhotos > 0 && (
            <View style={styles.legendLine}>
              <Ionicons name="checkmark-circle" size={IconSize.sm} color={colors.green} />
              <Text style={styles.legendText}>{t('trip.ranking.passLegend')}</Text>
            </View>
          )}
        </Pressable>
      )}
      {mine && mine.rank && (
        <View style={styles.pinned}>
          <Text style={styles.pinnedLabel}>{t('trip.ranking.you')}</Text>
          <RaceRow row={mine} me bonus={bonus(mine)} pass={hasPass(mine)} chip={race} />
        </View>
      )}
      {!ranking ? <Text style={styles.muted}>…</Text> : rows.length === 0 ? (
        <Card style={styles.card}>
          <Text style={styles.text}>{s.phase === 'upcoming' ? t('trip.ranking.emptyUpcoming', { date: contestDate(s.startDate, i18n.language) }) : t('trip.ranking.empty')}</Text>
        </Card>
      ) : (
        <Card style={styles.card}>
          {race ? (
            <>
              <View style={styles.zone} testID="trip-zone">
                <Podium rows={zoneRows.slice(0, 3)} meId={meId} bonusFor={bonus} />
                <View style={{ marginTop: Space.sm }}>
                  {zoneRows.slice(3).map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} bonus={bonus(r)} pass={hasPass(r)} chip />)}
                </View>
              </View>
              {!fewer && (
                <View style={styles.cut} accessibilityRole="text" accessibilityLabel={t('trip.ranking.cutLine')}>
                  <View style={styles.cutDash} /><Text style={styles.cutText}>{t('trip.ranking.cutLine')}</Text><View style={styles.cutDash} />
                </View>
              )}
              {restRows.map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} pass={hasPass(r)} />)}
            </>
          ) : (
            <>
              <Podium rows={rows.slice(0, 3)} meId={meId} bonusFor={bonus} />
              <View style={{ marginTop: Space.sm }}>
                {restRows.map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} bonus={bonus(r)} pass={hasPass(r)} />)}
              </View>
            </>
          )}
          {mine && mine.rank && !meInList && <Text style={[styles.muted, { textAlign: 'center' }]}>…</Text>}
        </Card>
      )}
      <View style={styles.note}>
        <Ionicons name="flag-outline" size={IconSize.md} color={colors.primaryOnTint} />
        <Text style={styles.noteText}>
          {final ? t('trip.ranking.noteFinal', { date: contestDate(s.finalWeekStart, i18n.language), count: hs, max, end: contestDate(s.endDate, i18n.language) })
            : t('trip.ranking.noteBefore', { date: contestDate(s.finalWeekStart, i18n.language), count: hs, max })}
          {' '}{t('trip.ranking.ties')}
        </Text>
      </View>
      {/* Same "pts" as World, different totals: said here (critique 2026-11-29). */}
      <Text style={styles.muted}>{t('trip.ranking.ptsNote', { world: t('scope.world', { ns: 'common' }) })}</Text>
    </View>
  );
}

/** Where I stand in the race (pinned above the tab bar on Trip › Ranking, before the final week): from real data only. */
export type RaceStatus =
  | { kind: 'top'; rank: number; headstart: number }
  | { kind: 'chase'; rank: number; gap: number }
  | { kind: 'zero' }
  | { kind: 'out' };

export function raceStatus(s: ContestSeason, ranking: ContestRanking | null, joined: boolean): RaceStatus | null {
  if (s.phase !== 'season' || !ranking || ranking.phase === 'final') return null;
  if (!joined) return { kind: 'out' };
  const me = ranking.me;
  if (!me || !me.rank || me.points <= 0) return { kind: 'zero' };
  const { topN: hs, per } = headstartOf(s);
  if (me.rank <= hs) return { kind: 'top', rank: me.rank, headstart: headstartFor(me.rank, hs, per) };
  const last = ranking.rows[hs - 1];
  return { kind: 'chase', rank: me.rank, gap: Math.max(1, (last?.points ?? 0) - me.points) };
}

export function RaceStatusBubble({ status, onPress }: { status: RaceStatus; onPress?: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const text = status.kind === 'top' ? t('trip.ranking.statusTop', { place: ordinal(status.rank, i18n.language), count: status.headstart })
    : status.kind === 'chase' ? t('trip.ranking.statusChase', { place: ordinal(status.rank, i18n.language), count: status.gap })
    : status.kind === 'zero' ? t('trip.ranking.statusZero') : t('trip.ranking.statusOut');
  const icon = status.kind === 'top' ? 'flash' : status.kind === 'chase' ? 'trending-up' : status.kind === 'zero' ? 'camera-outline' : 'rocket-outline';
  return (
    <Pressable style={[styles.bubble, status.kind === 'top' && styles.bubbleTop]} onPress={onPress} disabled={!onPress}
               accessibilityRole={onPress ? 'button' : 'text'} accessibilityLabel={text} testID={`trip-status-${status.kind}`}>
      <Ionicons name={icon as never} size={IconSize.md} color={status.kind === 'top' ? colors.onGold : colors.onPrimary} />
      <Text style={[styles.bubbleText, status.kind === 'top' && styles.bubbleTextTop]} maxFontSizeMultiplier={1.4}>{text}</Text>
      {onPress && <Ionicons name="chevron-forward" size={IconSize.sm} color={status.kind === 'top' ? colors.onGold : colors.onPrimary} />}
    </Pressable>
  );
}

/** One ranked player: rank, avatar, name (+ You, + head-start), movement since yesterday, points. */
function RaceRow({ row, me, bonus = 0, pass = false, chip = false }: { row: ContestRow; me: boolean; bonus?: number; pass?: boolean; chip?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const router = useRouter();
  const name = row.username ? '@' + row.username : row.displayName ?? '';
  const moved = row.prevRank != null ? row.prevRank - row.rank : null;
  const move = moved === null ? (row.prevRank === null && row.rank ? t('trip.ranking.new') : null) : moved > 0 ? `▲${moved}` : moved < 0 ? `▼${-moved}` : null;
  const moveA11y = moved === null ? (move ? t('trip.ranking.new') : '') : moved > 0 ? t('trip.ranking.up', { count: moved }) : moved < 0 ? t('trip.ranking.down', { count: -moved }) : '';
  return (
    <Pressable style={[styles.raceRow, me && styles.raceRowMe]} onPress={() => router.push({ pathname: '/user/[id]', params: { id: row.userId } })}
               accessibilityRole="button" accessibilityLabel={`${ordinal(row.rank, i18n.language)}, ${name}${me ? `, ${t('contest.youLabel')}` : ''}, ${t('contest.pts', { count: row.points })}, ${t('contest.votesN', { count: (row.votes ?? row.likes ?? 0) })}${pass ? `, ${t('trip.ranking.passA11y')}` : ''}${chip && bonus > 0 ? `, ${t('trip.ranking.hsA11y', { count: bonus })}` : ''}${moveA11y ? `, ${moveA11y}` : ''}`}>
      <Text style={styles.raceNum}>{row.rank}</Text>
      <Avatar uri={row.photoUrl} name={row.displayName ?? row.username ?? ''} size={36} />
      <View style={{ flex: 1, gap: 2 }}>
        <View style={styles.nameRow}>
          <Text style={[styles.text, { fontWeight: '700', flexShrink: 1 }]} numberOfLines={1}>{me ? t('contest.youLabel') : name}</Text>
          {/* Qualified for the final week: a check mark, not a color (its legend is under the title). */}
          {pass && <Ionicons name="checkmark-circle" size={IconSize.sm} color={colors.green} accessibilityLabel={t('trip.ranking.passA11y')} />}
          {bonus > 0 && !chip && <Text style={styles.hs}>{t('contest.hsBadge', { count: bonus })}</Text>}
        </View>
        {/* Votes next to points (2026-12-07): most players tie on points, votes rank them. */}
        <Text style={styles.rowVotes} numberOfLines={1}>{t('contest.votesN', { count: (row.votes ?? row.likes ?? 0) })}</Text>
      </View>
      {move && <Text style={[styles.raceMove, { color: moved === null ? colors.primaryText : moved > 0 ? colors.green : colors.red }]}>{move}</Text>}
      <Text style={styles.racePts}>{row.points}</Text>
      {/* In the head-start zone: what this place would start the final week with. */}
      {chip && bonus > 0 && <Text style={styles.hsChip} maxFontSizeMultiplier={1.3} accessibilityLabel={t('trip.ranking.hsA11y', { count: bonus })}>+{bonus}</Text>}
    </Pressable>
  );
}

// ── Friends ───────────────────────────────────────────────────────────────────

export function TripFriends({ season: s, crew, onCta }: { season: ContestSeason; crew: Crew | null; onCta: Cta }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const router = useRouter();
  const { t } = useTranslation('me');
  const { account } = useApp();
  const pts = s.points;
  const friendPts = crew?.points.friend ?? pts?.friend ?? 10;
  const crewPts = crew?.points.crew ?? pts?.crew ?? 50;
  const max = crew?.max ?? pts?.friendsPerMonth ?? 5;
  // One share path (critique 2026-11-29): the invite screen, with its card, WhatsApp / Zalo / Messenger / Copy link.
  const share = () => {
    onCta('share_invite', { friends: crew?.count ?? null });
    router.push('/invite' as never);
  };
  const steps = [
    { icon: 'share-social-outline' as const, text: t('trip.friends.step1') },
    { icon: 'person-add-outline' as const, text: t('trip.friends.step2') },
    { icon: 'camera-outline' as const, text: t('trip.friends.step3', { points: friendPts }) },
  ];
  return (
    <View style={styles.stack}>
      <Card style={styles.card}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.friends.title', { points: friendPts })}</Text>
        <View style={styles.steps}>
          {steps.map((st, i) => (
            <View key={i} style={styles.stepBox} accessible accessibilityLabel={`${i + 1}. ${st.text}`}>
              <View style={styles.stepNum}><Text style={styles.stepNumText}>{i + 1}</Text></View>
              <Ionicons name={st.icon} size={26} color={colors.primaryText} />
              <Text style={styles.stepText} maxFontSizeMultiplier={1.4}>{st.text}</Text>
            </View>
          ))}
        </View>
      </Card>

      {!account ? (
        <LockedPass text={t('trip.friends.locked')} onPress={() => { onCta('sign_up'); router.push('/auth-gate?reason=invite&returnTo=%2Ftrip' as never); }} />
      ) : (
        <>
          <Card style={styles.card}>
            <View style={styles.slots} accessible accessibilityLabel={t('trip.friends.slots', { count: crew?.count ?? 0, max })}>
              {Array.from({ length: max }).map((_, i) => {
                const ok = i < (crew?.count ?? 0);
                const last = i === max - 1;
                return (
                  <View key={i} style={[styles.slot, ok && styles.slotOn]}>
                    {ok ? <Ionicons name="checkmark" size={20} color={colors.green} />
                      : last ? <Text style={styles.slotBonus}>+{crewPts}</Text>
                      : <Ionicons name="add" size={18} color={colors.muted} />}
                  </View>
                );
              })}
            </View>
            <Text style={styles.text}>{t('trip.friends.slots', { count: crew?.count ?? 0, max })}</Text>
            <Text style={styles.muted}>{crew?.bonus ? t('trip.friends.crewDone', { points: crewPts }) : t('trip.friends.crew', { size: max, points: crewPts })}</Text>
            {/* The monthly cap starts over during the race: said plainly. */}
            <Text style={styles.muted}>{t('trip.friends.resets')}</Text>
            <Button icon="share-outline" label={t('trip.friends.share')} onPress={share} testID="trip-share-invite" />
          </Card>
          <Card style={styles.card}>
            <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.friends.list')}</Text>
            {(crew?.clicks ?? 0) > 0 && (
              <View style={styles.friendRow} accessible>
                <Ionicons name="eye-outline" size={IconSize.md} color={colors.muted} />
                <Text style={[styles.text, { flex: 1 }]}>{t('invite.clicks', { count: crew?.clicks })}</Text>
              </View>
            )}
            {!crew || crew.friends.length === 0 ? <Text style={styles.muted}>{t('trip.friends.none')}</Text> : crew.friends.map(f => {
              const status = f.status ?? (f.credited ? 'credited' : 'joined');
              return (
                <View key={f.id} style={styles.friendRow}>
                  <Avatar uri={f.photoUrl} name={f.displayName ?? f.username ?? ''} size={36} />
                  <Text style={[styles.text, { flex: 1, fontWeight: '700' }]} numberOfLines={1}>{f.username ? '@' + f.username : f.displayName ?? ''}</Text>
                  {/* With the reason, as on the invite screen ("Played · no points (same phone or season limit)"). */}
                  <Text style={[styles.friendStatus, status === 'credited' && { color: colors.green, backgroundColor: colors.localBg }]} numberOfLines={2}>
                    {status === 'credited' ? t('invite.status.credited', { points: friendPts }) : t(`invite.status.${status === 'played' ? 'played' : 'joined'}`)}
                  </Text>
                </View>
              );
            })}
          </Card>
        </>
      )}
    </View>
  );
}

// ── Rules ─────────────────────────────────────────────────────────────────────

export function TripRules({ season: s, counter, onCta, onSection }: { season: ContestSeason; counter: ContestOverview['counter'] | null; onCta: Cta; onSection: (s: TripSection) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const d = (x: string) => contestDate(x, i18n.language);
  const p: ContestPoints = s.points ?? { play: 10, podium: [30, 20, 10], week: 30, friend: 10, crew: 50, crewSize: 5, friendsPerMonth: 5 };
  const { topN: hs, max, min } = headstartOf(s);
  const goal = contestGoal(counter);
  return (
    <View style={styles.stack}>
      <Card style={styles.card}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.rules.howTitle')}</Text>
        {/* The owner's three steps + the goal and "Join by" boxes (2026-12-07): the same component as the prize screen and /join. */}
        <HowToWin season={s} goal={goal} reached={!!counter?.reached || (goal !== null && (counter?.players ?? 0) >= goal)} />
      </Card>

      {/* How points are counted: the main card, then the friends bonus (the same split as "How Hilads works"). */}
      <Text style={styles.sectionLabel} accessibilityRole="header">{t('trip.rules.pointsTitle')}</Text>
      <PlayCard emoji="📸" title={t('trip.rules.playTitle')} sub={t('trip.rules.playSub')} podiumAfter={1}
                lines={[
                  { emoji: '🎯', title: t('trip.rules.playDaily'), sub: t('trip.rules.playDailySub'), value: `+${p.play}` },
                  { emoji: '👑', title: t('trip.rules.podiumLine'), sub: t('trip.rules.podiumSub') },
                ]}
                podium={p.podium.map((pts, i) => ({ rank: i + 1, label: t('trip.rules.place', { rank: i + 1 }), value: `+${pts}` }))} />
      {/* The day's places 4 to 10, only once the server pays them (the day's top 10). */}
      {!!p.top10 && <Text style={styles.muted}>{t('trip.rules.top10', { points: p.top10.points, photos: p.top10.minPhotos })}</Text>}
      <BonusDivider label={t('trip.rules.plusBonus')} />
      <BonusCard tag={t('trip.rules.bonusTag')} emoji="🎁" title={t('trip.rules.bonusTitle')} sub={t('trip.rules.bonusSub', { count: p.friendsPerMonth })}
                 lines={[
                   { emoji: '🤝', title: t('trip.rules.bonusFriend'), value: `+${p.friend}` },
                   { emoji: '🎉', title: t('trip.rules.bonusCrew', { count: p.crewSize }), value: `+${p.crew}` },
                 ]}
                 cta={t('trip.rules.bonusCta')} onCta={() => { onCta('rules_invite'); onSection('friends'); }} ctaTestID="trip-rules-invite" />
      <PointsNotes lines={[
        { emoji: '✅', text: t('trip.rules.note1') },
        { emoji: '📅', text: t('trip.rules.note2', { date: d(s.startDate) }) },
        { emoji: '🔥', text: t('trip.rules.note3') },
        { emoji: '🤝', text: t('trip.rules.friendsNotFinal') },
        { emoji: '⚖️', text: t('trip.rules.tiesVotes') },
        { emoji: '🚫', text: t('trip.rules.fairPlay') },
      ]} />

      <Card style={styles.card}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.rules.finalTitle')}</Text>
        {(s.finalWeekMinPhotos ?? 0) > 0 && <Text style={[styles.text, { fontWeight: '700' }]}>{t('trip.rules.final0', { photos: s.finalWeekMinPhotos })}</Text>}
        <Text style={styles.text}>{t('trip.rules.final1', { date: d(s.finalWeekStart) })}</Text>
        {hs > 0 && <Text style={styles.text}>{t('trip.rules.final2', { count: hs, max, min })}</Text>}
        {s.rules.finalVotesStrict === true && <Text style={styles.text}>{t('trip.rules.finalVotes')}</Text>}
        <Text style={styles.text}>{t('trip.rules.final3')}</Text>
        {!!s.resultsAt && <Text style={styles.text}>{t('trip.rules.provisional')}</Text>}
      </Card>

      <Card style={styles.card}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.rules.prizeTitle')}</Text>
        <Text style={[styles.text, { fontWeight: '800' }]}>{s.prize?.title || s.name}</Text>
        {!!s.prize?.subtitle && <Text style={styles.text}>{s.prize.subtitle}</Text>}
        {!!s.prize?.description && <Text style={styles.muted}>{s.prize.description}</Text>}
        <SouvenirLine souvenir={s.souvenir} />
      </Card>

      {/* The players' goal only when the campaign has one (Admin; empty = the prize is unconditional). */}
      {goal !== null && counter && (
        <Card style={styles.card}>
          <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.rules.goalTitle')}</Text>
          <Text style={styles.text}>{t('trip.rules.goalText', { players: goal })}</Text>
          <Text style={[styles.text, { fontWeight: '700' }]}>
            {(counter.reached ?? counter.players >= goal) ? t('trip.rules.goalReached', { goal }) : t('trip.rules.goalProgress', { players: counter.players, goal })}
          </Text>
          {!!fallbackOf(s) && <Text style={styles.text}>{t('trip.rules.fallbackText', { goal, date: d(s.endDate), prize: fallbackOf(s) })}</Text>}
        </Card>
      )}

      <Card style={styles.card}>
        <Text style={styles.cardTitle} accessibilityRole="header">{t('trip.rules.whoTitle')}</Text>
        {[t('trip.rules.who1'), t('trip.rules.who2'), t('trip.rules.who3'), t('trip.rules.who4'), t('trip.rules.who5')].map((line, i) => (
          <View key={i} style={styles.whoRow}>
            <Ionicons name="checkmark" size={IconSize.sm} color={colors.green} />
            <Text style={[styles.text, { flex: 1 }]}>{line}</Text>
          </View>
        ))}
      </Card>

      <Button variant="secondary" icon="document-text-outline" label={t('trip.rules.full')} testID="trip-rules-full"
              onPress={() => { onCta('rules_full'); openUrl(s.rulesUrl); }} />
    </View>
  );
}

// ── Styles ────────────────────────────────────────────────────────────────────

// The status card is a fixed dark "departure board" (LS) in every theme, like the share cards.
const makeStyles = (c: ThemeColors) => StyleSheet.create({
  stack:      { gap: Space.md },
  card:       { padding: Space.md, gap: Space.sm },
  cardReached:{ borderWidth: 2, borderColor: c.medalGold },
  cardTitle:  { ...Type.label, color: c.text },
  text:       { ...Type.body, color: c.text },
  muted:      { ...Type.caption, color: c.muted },
  rowBetween: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm },
  provisional:{ ...Type.caption, color: c.muted, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.5 },
  testNote:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs, backgroundColor: LS.lantern, borderRadius: Radius.inner, padding: Space.sm },
  testNoteText: { ...Type.caption, color: '#FFFFFF', flex: 1 },
  // Phase timeline.
  timeline:   { flexDirection: 'row', gap: Space.sm },
  phase:      { flex: 1, alignItems: 'center', gap: 2, paddingVertical: Space.sm, paddingHorizontal: Space.xs, borderRadius: 16, backgroundColor: c.primaryTint },
  phaseOn:    { backgroundColor: c.cta },
  phaseDone:  { opacity: 0.6 },
  phaseTitle: { ...Type.caption, fontWeight: '800', color: c.text, textAlign: 'center' },
  phaseWhen:  { ...Type.caption, fontSize: 11, lineHeight: 14, color: c.muted, textAlign: 'center' },
  phaseNow:   { ...Type.caption, fontSize: 11, lineHeight: 14, fontWeight: '900', color: c.onCta, backgroundColor: 'rgba(255,255,255,0.22)',
                borderRadius: Radius.control, paddingHorizontal: 7, paddingVertical: 1, overflow: 'hidden', marginTop: 2 },
  // My status (the dark board).
  board:      { backgroundColor: LS.board, borderRadius: Radius.card, padding: Space.md, gap: Space.sm },
  boardTop:   { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  boardTitle: { ...Type.label, color: LS.boardText },
  boardKicker:{ ...Type.caption, fontSize: 12, lineHeight: 15, fontWeight: '800', color: LS.mango },
  boardMuted: { ...Type.caption, color: LS.boardMuted },
  rankTag:    { ...Type.title, color: c.onMedal, backgroundColor: c.medalGold, borderRadius: 12, paddingHorizontal: 10, paddingVertical: 4, overflow: 'hidden',
                transform: [{ rotate: '-4deg' }], fontVariant: ['tabular-nums'] },
  rankTagEmpty: { width: 44, height: 44, borderRadius: 12, backgroundColor: LS.mango, alignItems: 'center', justifyContent: 'center', transform: [{ rotate: '-4deg' }] },
  move:       { ...Type.label, fontVariant: ['tabular-nums'] },
  boardBar:   { height: 8, borderRadius: 4, backgroundColor: LS.boardTile, overflow: 'hidden' },
  boardBarFill: { height: 8, borderRadius: 4, backgroundColor: c.medalGold },
  played:     { gap: Space.sm },
  playedRow:  { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs },
  playedText: { ...Type.label, fontSize: 15, color: c.green },
  youFinished:{ ...Type.label, color: c.primaryText },
  // Ranking.
  livePill:   { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: c.primaryTint, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3 },
  liveDot:    { width: 8, height: 8, borderRadius: 4, backgroundColor: c.red },
  liveText:   { ...Type.caption, fontWeight: '800', color: c.primaryOnTint },
  pinned:     { gap: Space.xs },
  legend:     { gap: Space.xs },
  legendLine: { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  legendText: { ...Type.caption, color: c.muted, flex: 1 },
  swatch:     { width: 16, height: 16, borderRadius: 4, backgroundColor: c.goldTint, borderWidth: 1, borderColor: c.gold },
  zone:       { backgroundColor: c.goldTint, borderRadius: Radius.inner, padding: Space.sm, marginHorizontal: -Space.xs },
  cut:        { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginVertical: Space.sm },
  cutDash:    { flex: 1, height: 0, borderTopWidth: 1.5, borderStyle: 'dashed', borderColor: c.gold },
  cutText:    { ...Type.caption, fontWeight: '800', color: c.text },
  hsChip:     { ...Type.caption, fontWeight: '800', color: c.onGold, backgroundColor: c.gold, borderRadius: Radius.control, paddingHorizontal: Space.sm,
                minWidth: 34, textAlign: 'center', overflow: 'hidden', fontVariant: ['tabular-nums'] },
  bubble:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingVertical: Space.md, paddingHorizontal: Space.lg, borderRadius: Radius.full,
                backgroundColor: c.primary, ...Elevation(c, 'float') },
  bubbleTop:  { backgroundColor: c.gold },
  bubbleText: { ...Type.label, fontSize: 15, color: c.onPrimary, flex: 1 },
  bubbleTextTop: { color: c.onGold },
  pinnedLabel:{ ...Type.caption, color: c.muted },
  raceRow:    { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingVertical: Space.sm, minHeight: 52, borderTopWidth: 1, borderTopColor: c.line },
  raceRowMe:  { backgroundColor: c.primaryTint, borderRadius: Radius.inner, paddingHorizontal: Space.sm, borderTopWidth: 0 },
  raceNum:    { ...Type.label, fontSize: 15, color: c.muted, width: 26, textAlign: 'center', fontVariant: ['tabular-nums'] },
  rowVotes:   { ...Type.caption, color: c.muted },
  raceMove:   { ...Type.caption, fontWeight: '800', fontVariant: ['tabular-nums'] },
  racePts:    { ...Type.label, fontSize: 16, color: c.text, minWidth: 40, textAlign: 'right', fontVariant: ['tabular-nums'] },
  nameRow:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs, flexWrap: 'wrap' },
  hs:         { ...Type.caption, fontSize: 11, lineHeight: 15, fontWeight: '800', color: c.text, backgroundColor: c.goldTint, borderRadius: Radius.control,
                paddingHorizontal: 7, paddingVertical: 1, overflow: 'hidden' },
  note:       { flexDirection: 'row', gap: Space.sm, alignItems: 'flex-start', backgroundColor: c.primaryTint, borderRadius: Radius.card, padding: Space.md },
  noteText:   { ...Type.body, color: c.primaryOnTint, flex: 1 },
  // Friends.
  steps:      { flexDirection: 'row', gap: Space.sm },
  stepBox:    { flex: 1, alignItems: 'center', gap: Space.xs, backgroundColor: c.bg, borderRadius: 16, padding: Space.sm, paddingTop: Space.md },
  stepNum:    { position: 'absolute', top: -8, width: 22, height: 22, borderRadius: 11, backgroundColor: c.cta, alignItems: 'center', justifyContent: 'center' },
  stepNumText:{ ...Type.caption, fontSize: 12, lineHeight: 15, fontWeight: '900', color: c.onCta },
  stepText:   { ...Type.caption, color: c.text, textAlign: 'center' },
  slots:      { flexDirection: 'row', gap: Space.xs },
  slot:       { flex: 1, height: 42, borderRadius: 12, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
  slotOn:     { borderStyle: 'solid', borderColor: c.green, backgroundColor: c.localBg },
  slotBonus:  { ...Type.caption, fontWeight: '900', color: c.primaryText },
  friendRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48 },
  friendStatus: { ...Type.caption, color: c.muted, backgroundColor: c.bg, borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 3, overflow: 'hidden', maxWidth: '50%' },
  // Rules.
  howRow:     { flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm },
  howNum:     { width: 26, height: 26, borderRadius: 13, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  howNumText: { ...Type.caption, fontWeight: '900', color: c.primaryOnTint },
  whoRow:     { flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm },
  ticketBlock:{ gap: Space.sm },
  sectionLabel:{ ...Type.caption, fontSize: 12, fontWeight: '900', letterSpacing: 0.6, color: c.muted, textTransform: 'uppercase', marginBottom: -Space.xs },
  ticketHelp: { ...Type.caption, color: c.muted, textAlign: 'center', fontWeight: '700' },
});
