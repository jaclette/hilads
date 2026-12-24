import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Linking, Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import Animated, { useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withSequence, withTiming } from 'react-native-reanimated';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Space, Gutter, Radius, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { Button } from '@/ui';
import { track } from '@/services/analytics';
import { dayMonth, guessContest, type ContestOverview } from './contest';
import { setContestOverview } from './useContestTab';
import { useTripNotify } from './useTripNotify';
import { CountdownBoard } from './Countdown';
import { TeaserCard } from './TeaserCard';
import { StartStamp } from './StartStamp';
import { longDateYear } from './stampDate';
import { Confetti } from '@/ui/joy';
import { ShareSheet } from '@/features/share/ShareSheet';
import { AccountSheet } from './AccountSheet';
import { useAccountRequest, type AccountRequestSource } from './accountRequest';
import { PendingEmailCard } from './ConfirmEmailSheet';
import { SignupCelebration } from './SignupCelebration';
import { InviteProgress } from './InviteProgress';
import { holdPlacedBanner } from '@/components/PlacedCityBanner';
import { takeCarriedGuess } from './carriedGuess';
import { endFirstRun, firstRunMode, firstRunToGuess } from './firstRun';
import type { ShareContent } from '@/features/share/content';

/**
 * The guessing teaser (2026-12-09), the Trip tab until the reveal: 1. the question and three big options, one tap;
 * 2. how everyone guessed (only once I guessed), the countdown to the answer; 3. "I'm in" (the pre-registration) on the
 * same screen, then "You're in", the Early player stamp and "Invite a friend". The guess can change until the reveal.
 * Worded as a guess: it never chooses the prize. The right answer is never on this phone before the reveal.
 */
// Signing up swaps the guest's screen for the account's (a remount): what the sheet just did is kept here, per season.
let signedUpSeason: number | null = null;
let pendingInSeason: number | null = null;
// The after-sign-up celebration (2026-12-17): only for an account created from the sheet, once; its "Notify me" asks for
// push, so the account's own "I'm in" then registers without the system prompt.
let celebrateSeason: number | null = null;

export function TeaserScreen({ data }: { data: ContestOverview }) {
  const styles = useThemedStyles(makeStyles);
  const insets = useSafeAreaInsets();
  const router = useRouter();
  const { t, i18n } = useTranslation('me');
  const { account, city } = useApp();
  // Today's challenge, for the celebration after sign-up (read above its camera button, 2026-12-24); the same
  // shared entry as the Today tab (one request for both).
  const today = useDailyToday(city?.channelId);
  const s = data.season!;
  const tz = data.teaser!;
  const notify = useTripNotify(data);
  const [changing, setChanging] = useState(false);
  const [shareContent, setShareContent] = useState<ShareContent | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [burst, setBurst] = useState(0);
  // "Your account in 10 seconds" (2026-12-12): a guest's "I'm in" opens the sign-up sheet; once the account exists it
  // registers as the account's "I'm in", and the bar says "You're in ✓ · We'll tell you the answer on …".
  const [sheet, setSheet] = useState(false);
  // Asked from the Today reminder or the Admin push (2026-12-21): the sheet now with a guess, else right after it.
  const request = useAccountRequest();
  const sheetFrom = useRef<AccountRequestSource | null>(null);
  const afterGuess = useRef(false);
  useEffect(() => {
    if (!request.source) return;
    const src = request.take();
    if (account || !src) return;
    sheetFrom.current = src;
    if (tz.myGuess) setSheet(true); else afterGuess.current = true;
  }, [request.source]); // eslint-disable-line react-hooks/exhaustive-deps
  const [, rerender] = useState(0);
  const signedUp = signedUpSeason === s.id;
  // The burst is gone once it has fallen (2026-12-10): the layer is removed, nothing stays on the page.
  useEffect(() => { if (!burst) return undefined; const id = setTimeout(() => setBurst(0), 2000); return () => clearTimeout(id); }, [burst]);
  const guessed = !!tz.myGuess && !changing;
  // The early guess bonus (2026-12-14): nothing at all while Admin has it off (null).
  const gb = data.guessBonus ?? null;
  // The invite bonus (2026-12-17): its rule and my progress; nothing while Admin has it off (null).
  const ib = data.inviteBonus ?? null;

  const viewed = useRef(false);
  useEffect(() => { if (!viewed.current) { viewed.current = true; track('teaser_viewed', { guessed: !!tz.myGuess, test: s.isTest }); } }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const resultsSeen = useRef(false);
  useEffect(() => { if (guessed && !resultsSeen.current) { resultsSeen.current = true; track('teaser_results_viewed', { option: tz.myGuess }); } }, [guessed, tz.myGuess]);

  const guess = async (option: string) => {
    if (busy) return;
    setBusy(option);
    try {
      const res = await guessContest(s.id, option, i18n.language);
      setContestOverview(res);
      void Haptics.selectionAsync();
      // A guess made: a confetti burst (none with reduce motion), not when changing an earlier one.
      if (res.result === 'new') setBurst(b => b + 1);
      track('teaser_guess', { option, changed: res.result === 'changed', surface: 'app', first_run: firstRunMode() ?? undefined });
      setChanging(false);
      // The first run (2026-12-17, owner): the guess first, then the account sheet, for a guest.
      if (firstRunMode() === 'guess' && !account && !notify.notified) setSheet(true);
      if (afterGuess.current && !account) { afterGuess.current = false; setSheet(true); }
    } catch { /* stays tappable */ } finally { setBusy(null); }
  };
  const imIn = () => { if (notify.notified) return; track('teaser_in', { guest: !account, surface: 'app' }); void notify.notify(); };
  const openSheet = () => { track('teaser_in_open', { guest: true, surface: 'app' }); setSheet(true); };
  // The account's own "I'm in", once the new session is in place (account set on the next render).
  useEffect(() => {
    if (pendingInSeason !== s.id || !account) return;
    pendingInSeason = null;
    if (!notify.notified) { track('teaser_in', { guest: false, surface: 'app', via: 'signup_sheet' }); void notify.notify({ prompt: celebrateSeason !== s.id }); }
  }, [account, notify, s.id]);
  const celebrating = celebrateSeason === s.id && !!account;
  // The "We placed you in …" banner waits while the account sheet is open (the celebration holds it too).
  useEffect(() => (sheet ? holdPlacedBanner('account-sheet') : undefined), [sheet]);
  // Android: a guess made on the web before the install (Play's install referrer) is placed here, then the sheet
  // opens for a guest (2026-12-12). Once per install; never over a guess already made.
  useEffect(() => {
    let live = true;
    void takeCarriedGuess(s.id, tz.options.map(o => o.key)).then(async carried => {
      if (!live) return;
      if (!carried) { firstRunToGuess(); return; }
      track('teaser_carried', { option: carried, had_guess: !!tz.myGuess, guest: !account });
      if (!tz.myGuess) await guess(carried);
      if (live && !account && !notify.notified) setSheet(true);
    });
    return () => { live = false; };
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const revealAt = tz.revealAt ? Date.parse(tz.revealAt) : NaN;
  // Dates written out ("February 1"), as the season's own words (2026-12-10).
  const longDate = (d: string) => dayMonth(d, i18n.language, 'long');
  const answerDate = tz.revealAt ? longDate(tz.revealAt.slice(0, 10)) : '';
  const startDate = s.startDate ? longDate(s.startDate) : '';
  const startYear = s.startDate ? longDateYear(s.startDate, i18n.language) : '';

  // The clues (2026-12-10): the ones out, numbered, then the next one's date; nothing before the first.
  const shortDay = (d: string) => dayMonth(d, i18n.language, 'short');
  const clues = !tz.clues?.length && !tz.nextClue ? null : (
    <View style={styles.clues} testID="teaser-clues">
      <View style={styles.cluesHead}>
        <Text style={styles.howTitle}>{t('trip.teaser.cluesTitle')}</Text>
        {tz.newClue && <Text style={styles.newClue}>{t('trip.teaser.newToday')}</Text>}
      </View>
      {tz.clues?.length ? tz.clues.map(c => (
        <View key={c.n} accessible>
          <Text style={styles.clueMeta}>{t('trip.teaser.clueN', { n: c.n, date: shortDay(c.date) })}</Text>
          <Text style={styles.clueText}>{c.text}</Text>
        </View>
      )) : <Text style={styles.nextText}>{t('trip.teaser.cluesFirst')}</Text>}
      {!!tz.nextClue && <Text style={styles.clueNext}>{t('trip.teaser.nextClue', { date: shortDay(tz.nextClue) })}</Text>}
    </View>
  );

  // "Answer on January 1", secondary, next to the question (2026-12-10).
  const answerLine = tz.comingSoon || !answerDate ? t('trip.bn.answerSoon') : t('trip.teaser.answerOn', { date: answerDate });

  return (
    <View style={styles.screen}>
    <ScrollView style={styles.screen} contentContainerStyle={[styles.body, { paddingTop: insets.top + Space.md }]} testID="teaser-screen">
      {/* Under the headline (2026-12-10): the contest's start, the prize and its condition; February 1 as the stamp. */}
      {/* The first mention of the start date carries its year (2026-12-10). */}
      <TeaserCard size="large" bandHeight={176} title={tz.headline} marked={tz.headlineMarked} flags={tz.options.map(o => o.emoji)}
                  stamp={s.startDate ? <StartStamp date={s.startDate} /> : null}
                  sub={s.goalPlayers ? t('trip.teaser.line', { date: startYear, count: s.goalPlayers }) : t('trip.teaser.lineNoGoal', { date: startYear })} />

      {!guessed ? (
        <View style={styles.block} testID="teaser-guess">
          {/* How it works (2026-12-10): what the guess is for; dates and the goal from the season, no destination, no prize. */}
          <View style={styles.how} testID="teaser-how">
            <Text style={styles.howTitle}>{t('trip.teaser.howTitle')}</Text>
            {/* Three steps, then the condition as a note (2026-12-10). */}
            {[startDate ? t('trip.teaser.how1', { date: startDate }) : t('trip.teaser.how1Soon'), t('trip.teaser.how2'), t('trip.teaser.how3')].map((line, i) => (
              <View key={i} style={styles.howRow}>
                <View style={styles.howNum}><Text style={styles.howNumText}>{i + 1}</Text></View>
                <Text style={styles.howText}>{line}</Text>
              </View>
            ))}
            <Text style={styles.howNote}>{s.goalPlayers ? t('trip.teaser.how4', { count: s.goalPlayers }) : t('trip.teaser.how4NoGoal')}</Text>
          </View>
          {clues}
          <View>
            <Text style={styles.question} accessibilityRole="header">{tz.question}</Text>
            <Text style={styles.answerSub}>{answerLine}</Text>
            {!!gb?.open && !!account && !tz.myGuess && (
              <Text style={styles.bonusLine} testID="teaser-bonus-guess">{t('trip.teaser.bonusGuess', { n: gb.points, date: longDate(gb.deadline.slice(0, 10)) })}</Text>
            )}
          </View>
          <Text style={styles.tap}>{t('trip.teaser.tapAnswer')}</Text>
          {tz.options.map((o, i) => (
            <TeaserOption key={o.key} index={i} emoji={o.emoji} label={o.label} testID={`teaser-option-${o.key}`}
                          mine={tz.myGuess === o.key} busy={busy === o.key} disabled={!!busy} onPress={() => guess(o.key)} styles={styles} />
          ))}
          <Text style={styles.muted} testID="teaser-next">
            {t('trip.teaser.note')}{tz.results?.many ? ` ${t('trip.teaser.total', { count: tz.results.total })}` : ''}
          </Text>
        </View>
      ) : (
        <View style={styles.block} testID="teaser-results">
          <Text style={styles.kicker}>{t('trip.teaser.resultsTitle')}</Text>
          {!!gb?.banked && !!account && (
            <View style={styles.stamp} testID="teaser-bonus-banked"><Text style={styles.stampText}>{t('trip.teaser.bonusBanked', { n: gb.points })}</Text></View>
          )}
          {tz.options.map(o => {
            const mine = tz.myGuess === o.key;
            const pct = tz.results?.pct?.[o.key];
            return (
              <View key={o.key} style={[styles.result, mine && styles.resultMine]}
                    accessible accessibilityLabel={`${o.label}${mine ? `, ${t('trip.teaser.yourGuess')}` : ''}${pct != null ? `, ${pct}%` : ''}`}>
                {pct != null && <View style={[styles.fill, mine && styles.fillMine, { width: `${pct}%` }]} />}
                <Text style={styles.resultLabel} numberOfLines={1}>{o.emoji} {o.label}{mine ? ` · ${t('trip.teaser.yourGuess')}` : ''}</Text>
                {pct != null ? <Text style={styles.pct}>{pct}%</Text> : <Text style={styles.pctNone} accessibilityElementsHidden>–</Text>}
              </View>
            );
          })}
          {/* Below the threshold (2026-12-10): three empty bars and "Results unlock at 20 guesses · 15 to go"; then the
              percentages, and the count from MANY guesses. 20 = the server's MIN_FOR_PCT when an older server doesn't say. */}
          {tz.results && !tz.results.pct ? (
            <Text style={styles.muted} testID="teaser-unlock">
              {t('trip.teaser.unlockAt', { n: tz.results.unlockAt ?? 20, left: tz.results.left ?? Math.max(0, (tz.results.unlockAt ?? 20) - tz.results.total) })}
            </Text>
          ) : tz.results?.many ? <Text style={styles.muted}>{t('trip.teaser.total', { count: tz.results.total })}</Text> : null}
          {/* Share my guess (2026-12-10): the card with my guess and "Where do you think?", the link to /join. Right under the
              results, so it shows without scrolling (on a short phone it sat under the "I'm in" block). */}
          <Button variant="secondary" icon="share-outline" label={t('trip.teaser.shareBtn')} testID="teaser-share"
                  onPress={() => {
                    const mine = tz.options.find(o => o.key === tz.myGuess);
                    track('teaser_share', { option: tz.myGuess });
                    setShareContent({ type: 'teaser', photoUrl: null, theme: null, city: null, text: tz.headline,
                                      guess: mine ? `${mine.emoji} ${mine.label}` : null, answer: null, right: null, date: null });
                  }} />
          <Pressable onPress={() => setChanging(true)} hitSlop={8} accessibilityRole="button" testID="teaser-change">
            <Text style={styles.link}>{t('trip.teaser.change')}</Text>
          </Pressable>
          {clues}
          {tz.comingSoon || !Number.isFinite(revealAt)
            ? <Text style={styles.answer}>{t('trip.bn.answerSoon')}</Text>
            : <CountdownBoard target={{ at: revealAt, label: 'cdAnswer' }} />}

          {notify.notified && !!account && <View style={styles.stamp}><Text style={styles.stampText}>{t('trip.teaser.early')}</Text></View>}
        </View>
      )}
      {/* An account created on its address alone (2026-12-17): confirm it, or it cannot be recovered. */}
      {!!account && <PendingEmailCard />}
      {/* The invite bonus (2026-12-17): the rule, and for an account its progress (friends counted out of the cap, points). */}
      {!!ib && <InviteProgress bonus={ib} lastDay={longDate(ib.lastDay)} signedIn={!!account}
                               onInvite={() => { track('trip_invite_progress_tapped', { friends: ib.friends ?? 0, surface: 'teaser' });
                                                 router.push((account ? '/invite' : '/auth-gate?reason=invite&returnTo=%2Ftrip') as never); }} />}
      {/* The rules, reachable during the teaser (2026-12-14, App Review 5.3): the notice, the bonus clause, the store statement. */}
      {!!s.rulesUrl && (
        <Pressable hitSlop={8} accessibilityRole="link" testID="teaser-rules" style={styles.rulesLink}
                   onPress={() => { track('teaser_rules_open', { surface: 'app' });
                     Linking.openURL(i18n.language && i18n.language !== 'en' ? s.rulesUrl.replace('hilads.live/', `hilads.live/${i18n.language.toLowerCase()}/`) : s.rulesUrl).catch(() => {}); }}>
          <Text style={styles.link}>{t('trip.rules.full')}</Text>
        </Pressable>
      )}
    </ScrollView>
    {/* "I'm in for February 1", always there, guess or not (2026-12-10): then "You're in ✓ · See you on February 1" + Invite. */}
    <View style={styles.bar} testID={notify.notified ? 'teaser-in-done' : 'teaser-in'}>
      {notify.notified || signedUp ? (
        signedUp && answerDate ? (
        <View style={styles.barCol}>
          <Text style={styles.barDoneFull} numberOfLines={2} testID="teaser-signed-up">
            {gb?.banked && startDate ? t('trip.account.doneBonus', { n: gb.points, date: startDate }) : t('trip.account.done', { date: answerDate })}</Text>
          <View style={styles.barRow}>
            <Button variant="secondary" label={t('trip.account.today')} size="sm" testID="teaser-see-today" style={styles.barBtn}
                    onPress={() => { track('signup_done_today', { source: 'teaser' }); router.push('/(tabs)/today' as never); }} />
            <Button variant="secondary" icon="person-add-outline" label={t('trip.bn.act.inviteShort')} size="sm" testID="teaser-invite"
                    onPress={() => router.push('/invite' as never)} />
          </View>
        </View>
        ) : (
        <View style={styles.barRow}>
          <Text style={styles.barDone} numberOfLines={2}>{t('trip.teaser.inFor', { date: startDate })}</Text>
          <Button icon="person-add-outline" label={t('trip.bn.act.inviteShort')} testID="teaser-invite" size="sm"
                  onPress={() => router.push((account ? '/invite' : '/auth-gate?reason=contest&returnTo=%2Ftrip') as never)} />
        </View>
        )
      ) : (
        <>
          {account
            ? <Button icon="notifications-outline" label={t('trip.teaser.imInFor', { date: startDate })} loading={notify.busy} onPress={imIn} testID="teaser-imin" />
            : <Button icon="person-add-outline" label={t('trip.account.cta')} loading={notify.busy} onPress={openSheet} testID="teaser-imin" />}
          {/* The answer first (2026-12-12, owner: "We'll tell you the answer on January 1"); the consent line for accounts. */}
          <Text style={styles.barNote} numberOfLines={3}>{account || !answerDate ? t(account ? 'trip.teaser.consent' : 'trip.teaser.consentGuest') : t('trip.account.ctaLine', { date: answerDate })}</Text>
        </>
      )}
    </View>
    {burst > 0 && <Confetti key={burst} run />}
    <ShareSheet content={shareContent} source="teaser" onClose={() => setShareContent(null)} />
    <AccountSheet visible={sheet} source={sheetFrom.current ?? 'teaser'} answerDate={answerDate} bonusPoints={gb?.open && tz.myGuess ? gb.points : null} onClose={() => { setSheet(false); endFirstRun(); sheetFrom.current = null; }}
                  onNotNow={() => { setSheet(false); endFirstRun(); imIn(); sheetFrom.current = null; }}
                  onDone={created => {
                    if (sheetFrom.current) track('guest_reminder_account_created', { source: sheetFrom.current, created });
                    sheetFrom.current = null;
                    setSheet(false); endFirstRun(); pendingInSeason = s.id; signedUpSeason = s.id;
                    if (created) celebrateSeason = s.id; else setBurst(b => b + 1);
                    rerender(n => n + 1);
                  }} />
    <SignupCelebration visible={celebrating} answerDate={answerDate} startDate={startDate}
                       guess={tz.options.find(o => o.key === tz.myGuess)?.label ?? null}
                       bonus={gb?.banked ? gb.points : null}
                       onClose={() => { celebrateSeason = null; rerender(n => n + 1); }}
                       challenge={celebrating ? (today.data?.challenge?.isActive ? (today.data.challenge.headline || today.data.challenge.text) : null) : null}
                       onPlay={() => { celebrateSeason = null; rerender(n => n + 1); router.push('/daily/proof?from=celebration' as never); }}
                       invitePoints={ib?.open ? ib.points : null}
                       onShare={() => { celebrateSeason = null; rerender(n => n + 1); router.push('/invite' as never); }}
                       onWhatsHilads={() => { celebrateSeason = null; rerender(n => n + 1); router.push('/whats-hilads?source=celebration' as never); }} />
    </View>
  );
}

/**
 * One option that reads as a button (2026-12-12, owner): the flag and the name on the left, an orange arrow in a
 * circle on the right, a darker bottom edge and a soft shadow; a lift one after the other on load (none with reduce
 * motion); pressed in and orange with white text once tapped; a spinner in the arrow's place after half a second.
 */
function TeaserOption({ index, emoji, label, mine, busy, disabled, onPress, testID, styles }: {
  index: number; emoji: string; label: string; mine: boolean; busy: boolean; disabled: boolean; onPress: () => void; testID: string;
  styles: ReturnType<typeof makeStyles>;
}) {
  const { colors } = useTheme();
  const reduced = useReducedMotion();
  const lift = useSharedValue(0);
  useEffect(() => {
    if (reduced) return;
    lift.value = withDelay(350 + index * 150, withSequence(withTiming(-5, { duration: 150 }), withTiming(0, { duration: 150 })));
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const liftStyle = useAnimatedStyle(() => ({ transform: [{ translateY: lift.value }] }));
  const [slow, setSlow] = useState(false);
  useEffect(() => {
    if (!busy) return;
    const id = setTimeout(() => setSlow(true), 500);
    return () => { clearTimeout(id); setSlow(false); };
  }, [busy]);
  return (
    <Animated.View style={liftStyle}>
      <Pressable onPress={onPress} disabled={disabled} accessibilityRole="button" accessibilityState={{ selected: mine, busy }} testID={testID}
                 style={({ pressed }) => [styles.option, mine && styles.optionMine, (pressed || busy) && styles.optionOn]}>
        {({ pressed }) => {
          const on = pressed || busy;
          return (
            <>
              <Text style={styles.emoji}>{emoji}</Text>
              <Text style={[styles.optionLabel, on && styles.optionLabelOn]}>{label}</Text>
              <View style={[styles.go, on && styles.goOn]}>
                {busy && slow ? <ActivityIndicator size="small" color={colors.onPrimary} />
                  : <Ionicons name="arrow-forward" size={18} color={on ? colors.onPrimary : colors.ctaTop} />}
              </View>
            </>
          );
        }}
      </Pressable>
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  screen:  { flex: 1, backgroundColor: c.bg },
  body:    { paddingHorizontal: Gutter, paddingBottom: 120, gap: Space.md },
  howNote: { ...Type.caption, color: c.muted, marginTop: 2 },
  answerSub: { ...Type.caption, fontWeight: '700', color: c.muted, marginTop: -4 },
  bar:     { paddingHorizontal: Gutter, paddingTop: Space.sm, paddingBottom: Space.sm, gap: 4, backgroundColor: c.bg, borderTopWidth: 1, borderTopColor: c.line },
  barRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  barCol:  { gap: Space.sm },
  barBtn:  { flex: 1 },
  barDone: { ...Type.body, fontWeight: '800', color: c.text, flex: 1 },
  barDoneFull: { ...Type.body, fontWeight: '800', color: c.text },
  barNote: { ...Type.caption, fontSize: 11, lineHeight: 14, color: c.muted, textAlign: 'center' },
  how:     { gap: 8, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  howTitle:{ ...Type.body, fontWeight: '900', color: c.text },
  howRow:  { flexDirection: 'row', gap: 10, alignItems: 'flex-start' },
  howNum:  { width: 22, height: 22, borderRadius: 11, backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center', marginTop: 1 },
  howNumText: { fontSize: 12, fontWeight: '900', color: '#2B1A12' },
  howText: { ...Type.body, fontSize: 14, lineHeight: 19, color: c.text, flex: 1 },
  clues:   { gap: 8, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  cluesHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  newClue: { fontSize: 11, fontWeight: '900', color: '#FFFFFF', backgroundColor: '#E8532A', borderRadius: 999, overflow: 'hidden', paddingHorizontal: 8, paddingVertical: 2 },
  clueMeta:{ ...Type.caption, fontWeight: '800', color: c.muted },
  clueText:{ ...Type.body, fontWeight: '700', color: c.text },
  clueNext:{ ...Type.caption, color: c.muted },
  nextText:  { ...Type.caption, color: c.muted },
  block:   { gap: Space.sm },
  kicker:  { ...Type.label, color: c.primaryText, fontWeight: '900' },
  question:{ fontSize: 28, lineHeight: 33, fontWeight: '900', color: c.text, letterSpacing: -0.3, marginBottom: Space.xs },
  option:  { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 60, paddingLeft: Space.md, paddingRight: Space.sm, borderRadius: Radius.card,
             backgroundColor: c.bg2, borderWidth: 2, borderBottomWidth: 5, borderColor: c.line,
             shadowColor: c.shadow, shadowOpacity: 0.12, shadowRadius: 10, shadowOffset: { width: 0, height: 4 }, elevation: 2 },
  optionMine: { borderColor: c.cta, backgroundColor: c.primaryTint },
  optionOn:   { backgroundColor: c.ctaTop, borderColor: c.ctaTop, borderBottomWidth: 2, transform: [{ translateY: 3 }], shadowOpacity: 0.06, elevation: 1 },
  optionLabelOn: { color: c.onPrimary },
  go:      { width: 32, height: 32, borderRadius: 16, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  goOn:    { backgroundColor: 'rgba(255,255,255,0.22)' },
  tap:     { ...Type.body, fontWeight: '800', color: c.primaryText, marginTop: -Space.xs },
  emoji:   { fontSize: 30 },
  optionLabel: { ...Type.title, fontSize: 19, color: c.text, flex: 1 },
  result:  { minHeight: 54, borderRadius: Radius.control, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line, overflow: 'hidden',
             flexDirection: 'row', alignItems: 'center', paddingHorizontal: Space.md },
  resultMine: { borderWidth: 2, borderColor: c.cta },
  fill:    { position: 'absolute', left: 0, top: 0, bottom: 0, backgroundColor: c.bg3 },
  fillMine:{ backgroundColor: c.primaryTint },
  resultLabel: { ...Type.body, fontWeight: '800', color: c.text, flex: 1 },
  pct:     { ...Type.body, fontWeight: '900', color: c.text, fontVariant: ['tabular-nums'] },
  pctNone: { ...Type.body, fontWeight: '900', color: c.muted },
  muted:   { ...Type.caption, color: c.muted },
  bonusLine: { ...Type.caption, fontWeight: '800', color: c.primary, marginTop: Space.xs },
  rulesLink: { alignSelf: 'center', marginTop: Space.md },
  link:    { ...Type.label, fontWeight: '800', color: c.primaryText, textDecorationLine: 'underline', paddingVertical: Space.xs },
  answer:  { ...Type.body, fontWeight: '800', color: c.text },
  stamp:   { alignSelf: 'flex-start', borderWidth: 2, borderColor: c.green, borderRadius: Radius.inner, paddingHorizontal: Space.sm, paddingVertical: 4, transform: [{ rotate: '-3deg' }] },
  stampText: { ...Type.caption, fontWeight: '900', color: c.green },
});
