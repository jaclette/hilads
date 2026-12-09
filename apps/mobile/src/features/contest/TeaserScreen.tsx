import { useEffect, useRef, useState } from 'react';
import { Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Space, Gutter, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button } from '@/ui';
import { track } from '@/services/analytics';
import { guessContest, type ContestOverview } from './contest';
import { setContestOverview } from './useContestTab';
import { useTripNotify } from './useTripNotify';
import { CountdownBoard } from './Countdown';
import { TeaserCard } from './TeaserCard';
import { ShareSheet } from '@/features/share/ShareSheet';
import type { ShareContent } from '@/features/share/content';

/**
 * The guessing teaser (2026-12-09), the Trip tab until the reveal: 1. the question and three big options, one tap;
 * 2. how everyone guessed (only once I guessed), the countdown to the answer; 3. "I'm in" (the pre-registration) on the
 * same screen, then "You're in", the Early player stamp and "Invite a friend". The guess can change until the reveal.
 * Worded as a guess: it never chooses the prize. The right answer is never on this phone before the reveal.
 */
export function TeaserScreen({ data }: { data: ContestOverview }) {
  const styles = useThemedStyles(makeStyles);
  const insets = useSafeAreaInsets();
  const router = useRouter();
  const { t, i18n } = useTranslation('me');
  const { account } = useApp();
  const s = data.season!;
  const tz = data.teaser!;
  const notify = useTripNotify(data);
  const [changing, setChanging] = useState(false);
  const [shareContent, setShareContent] = useState<ShareContent | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const guessed = !!tz.myGuess && !changing;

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
      track('teaser_guess', { option, changed: res.result === 'changed' });
      setChanging(false);
    } catch { /* stays tappable */ } finally { setBusy(null); }
  };
  const imIn = () => { if (notify.notified) return; track('teaser_in', { guest: !account }); void notify.notify(); };
  const revealAt = tz.revealAt ? Date.parse(tz.revealAt) : NaN;
  // Dates written out ("February 1"), as the season's own words (2026-12-10).
  const longDate = (d: string) => new Date(`${d}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'long', timeZone: 'UTC' });
  const answerDate = tz.revealAt ? longDate(tz.revealAt.slice(0, 10)) : '';
  const startDate = s.startDate ? longDate(s.startDate) : '';
  const answerLine = tz.comingSoon || !answerDate ? t('trip.bn.answerSoon') : t('trip.teaser.answerOn', { date: answerDate });

  // The clues (2026-12-10): the ones out, numbered, then the next one's date; nothing before the first.
  const shortDay = (d: string) => new Date(`${d}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', timeZone: 'UTC' });
  const Clues = () => !tz.clues?.length && !tz.nextClue ? null : (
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

  return (
    <>
    <ScrollView style={styles.screen} contentContainerStyle={[styles.body, { paddingTop: insets.top + Space.md }]} testID="teaser-screen">
      <TeaserCard size="large" height={196} title={tz.headline} sub={answerLine} />

      {!guessed ? (
        <View style={styles.block} testID="teaser-guess">
          {/* How it works (2026-12-10): what the guess is for; dates and the goal from the season, no destination, no prize. */}
          <View style={styles.how} testID="teaser-how">
            <Text style={styles.howTitle}>{t('trip.teaser.howTitle')}</Text>
            {[startDate ? t('trip.teaser.how1', { date: startDate }) : t('trip.teaser.how1Soon'), t('trip.teaser.how2'), t('trip.teaser.how3'),
              s.goalPlayers ? t('trip.teaser.how4', { count: s.goalPlayers }) : t('trip.teaser.how4NoGoal')].map((line, i) => (
              <View key={i} style={styles.howRow}>
                <View style={styles.howNum}><Text style={styles.howNumText}>{i + 1}</Text></View>
                <Text style={styles.howText}>{line}</Text>
              </View>
            ))}
            <Text style={styles.howFirst}>{tz.comingSoon || !answerDate ? t('trip.teaser.howFirstSoon') : t('trip.teaser.howFirst', { date: answerDate })}</Text>
          </View>
          <Clues />
          <Text style={styles.question} accessibilityRole="header">{tz.question}</Text>
          {tz.options.map(o => (
            <Pressable key={o.key} onPress={() => guess(o.key)} disabled={!!busy} accessibilityRole="button" accessibilityState={{ selected: tz.myGuess === o.key }}
                       testID={`teaser-option-${o.key}`}
                       style={({ pressed }) => [styles.option, tz.myGuess === o.key && styles.optionMine, (pressed || busy === o.key) && { opacity: 0.8 }]}>
              <Text style={styles.emoji}>{o.emoji}</Text>
              <Text style={styles.optionLabel}>{o.label}</Text>
            </Pressable>
          ))}
          <Text style={styles.muted}>{t('trip.teaser.note')}</Text>
          {/* Under the options: how many guessed (from 50, the guesses count), else the next step's preview. */}
          <View style={styles.next} testID="teaser-next">
            {tz.results?.many
              ? <><Text style={styles.nextTitle}>{t('trip.teaser.total', { count: tz.results.total })}</Text><Text style={styles.nextText}>{t('trip.teaser.afterTap')}</Text></>
              : <><Text style={styles.nextTitle}>{t('trip.teaser.nextTitle', { label: t('trip.cta.notify') })}</Text>
                  <Text style={styles.nextText}>{tz.comingSoon || !answerDate ? t('trip.teaser.nextTextSoon') : t('trip.teaser.nextText', { date: answerDate })}</Text></>}
          </View>
        </View>
      ) : (
        <View style={styles.block} testID="teaser-results">
          <Text style={styles.kicker}>{t('trip.teaser.resultsTitle')}</Text>
          {tz.options.map(o => {
            const mine = tz.myGuess === o.key;
            const pct = tz.results?.pct?.[o.key];
            return (
              <View key={o.key} style={[styles.result, mine && styles.resultMine]}
                    accessible accessibilityLabel={`${o.label}${mine ? `, ${t('trip.teaser.yourGuess')}` : ''}${pct != null ? `, ${pct}%` : ''}`}>
                {pct != null && <View style={[styles.fill, mine && styles.fillMine, { width: `${pct}%` }]} />}
                <Text style={styles.resultLabel} numberOfLines={1}>{o.emoji} {o.label}{mine ? ` · ${t('trip.teaser.yourGuess')}` : ''}</Text>
                {pct != null && <Text style={styles.pct}>{pct}%</Text>}
              </View>
            );
          })}
          <Text style={styles.muted}>
            {tz.results?.many ? t('trip.teaser.total', { count: tz.results.total }) : t('trip.teaser.first')}
            {tz.results && !tz.results.pct ? ` ${t('trip.teaser.pctLater')}` : ''}
          </Text>
          <Pressable onPress={() => setChanging(true)} hitSlop={8} accessibilityRole="button" testID="teaser-change">
            <Text style={styles.link}>{t('trip.teaser.change')}</Text>
          </Pressable>
          <Clues />
          {tz.comingSoon || !Number.isFinite(revealAt)
            ? <Text style={styles.answer}>{t('trip.bn.answerSoon')}</Text>
            : <CountdownBoard target={{ at: revealAt, label: 'cdAnswer' }} />}

          <View style={styles.inCard} testID={notify.notified ? 'teaser-in-done' : 'teaser-in'}>
            {notify.notified ? (
              <>
                <Text style={styles.inTitle}>{t('trip.teaser.inTitle')}</Text>
                <Text style={styles.text}>{tz.comingSoon || !answerDate ? t('trip.teaser.inTextSoon') : t('trip.teaser.inText', { date: answerDate })}</Text>
                {!!account && <View style={styles.stamp}><Text style={styles.stampText}>{t('trip.teaser.early')}</Text></View>}
                <Button icon="person-add-outline" label={t('trip.cta.invite')} testID="teaser-invite"
                        onPress={() => router.push((account ? '/invite' : '/auth-gate?reason=contest&returnTo=%2Ftrip') as never)} />
              </>
            ) : (
              <>
                <Button icon="notifications-outline" label={t('trip.cta.notify')} loading={notify.busy} onPress={imIn} testID="teaser-imin" />
                <Text style={styles.muted}>{t(account ? 'trip.teaser.consent' : 'trip.teaser.consentGuest')}</Text>
              </>
            )}
          </View>
          {/* Share my guess (2026-12-10): the card with my guess and "Where do you think?", the link to /join. */}
          <Button variant="secondary" icon="share-outline" label={t('trip.teaser.shareBtn')} testID="teaser-share"
                  onPress={() => {
                    const mine = tz.options.find(o => o.key === tz.myGuess);
                    track('teaser_share', { option: tz.myGuess });
                    setShareContent({ type: 'teaser', photoUrl: null, theme: null, city: null, text: tz.headline,
                                      guess: mine ? `${mine.emoji} ${mine.label}` : null, answer: null, right: null, date: null });
                  }} />
        </View>
      )}
    </ScrollView>
    <ShareSheet content={shareContent} source="teaser" onClose={() => setShareContent(null)} />
    </>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  screen:  { flex: 1, backgroundColor: c.bg },
  body:    { paddingHorizontal: Gutter, paddingBottom: 120, gap: Space.md },
  how:     { gap: 8, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  howTitle:{ ...Type.body, fontWeight: '900', color: c.text },
  howRow:  { flexDirection: 'row', gap: 10, alignItems: 'flex-start' },
  howNum:  { width: 22, height: 22, borderRadius: 11, backgroundColor: '#FFD84A', alignItems: 'center', justifyContent: 'center', marginTop: 1 },
  howNumText: { fontSize: 12, fontWeight: '900', color: '#2B1A12' },
  howText: { ...Type.body, fontSize: 14, lineHeight: 19, color: c.text, flex: 1 },
  howFirst:{ ...Type.body, fontSize: 14, lineHeight: 19, fontWeight: '800', color: c.text, marginTop: 4 },
  clues:   { gap: 8, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  cluesHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  newClue: { fontSize: 11, fontWeight: '900', color: '#FFFFFF', backgroundColor: '#E8532A', borderRadius: 999, overflow: 'hidden', paddingHorizontal: 8, paddingVertical: 2 },
  clueMeta:{ ...Type.caption, fontWeight: '800', color: c.muted },
  clueText:{ ...Type.body, fontWeight: '700', color: c.text },
  clueNext:{ ...Type.caption, color: c.muted },
  next:    { borderRadius: Radius.card, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line, padding: Space.md, gap: 2 },
  nextTitle: { ...Type.body, fontWeight: '800', color: c.text },
  nextText:  { ...Type.caption, color: c.muted },
  block:   { gap: Space.sm },
  kicker:  { ...Type.label, color: c.primaryText, fontWeight: '900' },
  question:{ fontSize: 28, lineHeight: 33, fontWeight: '900', color: c.text, letterSpacing: -0.3, marginBottom: Space.xs },
  option:  { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingHorizontal: Space.md, borderRadius: Radius.card,
             backgroundColor: c.bg2, borderWidth: 2, borderColor: c.line },
  optionMine: { borderColor: c.cta, backgroundColor: c.primaryTint },
  emoji:   { fontSize: 30 },
  optionLabel: { ...Type.title, fontSize: 19, color: c.text, flex: 1 },
  result:  { minHeight: 54, borderRadius: Radius.control, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line, overflow: 'hidden',
             flexDirection: 'row', alignItems: 'center', paddingHorizontal: Space.md },
  resultMine: { borderWidth: 2, borderColor: c.cta },
  fill:    { position: 'absolute', left: 0, top: 0, bottom: 0, backgroundColor: c.bg3 },
  fillMine:{ backgroundColor: c.primaryTint },
  resultLabel: { ...Type.body, fontWeight: '800', color: c.text, flex: 1 },
  pct:     { ...Type.body, fontWeight: '900', color: c.text, fontVariant: ['tabular-nums'] },
  muted:   { ...Type.caption, color: c.muted },
  text:    { ...Type.body, color: c.text },
  link:    { ...Type.label, fontWeight: '800', color: c.primaryText, textDecorationLine: 'underline', paddingVertical: Space.xs },
  answer:  { ...Type.body, fontWeight: '800', color: c.text },
  inCard:  { gap: Space.sm, marginTop: Space.sm },
  inTitle: { ...Type.title, color: c.text },
  stamp:   { alignSelf: 'flex-start', borderWidth: 2, borderColor: c.green, borderRadius: Radius.inner, paddingHorizontal: Space.sm, paddingVertical: 4, transform: [{ rotate: '-3deg' }] },
  stampText: { ...Type.caption, fontWeight: '900', color: c.green },
});
