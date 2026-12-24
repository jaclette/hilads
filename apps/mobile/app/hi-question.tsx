import { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, BackHandler, ScrollView, StyleSheet, Text, View, type ViewInstance } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { captureRef } from 'react-native-view-shot';
import RNShare from 'react-native-share';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Avatar, Button, CityFlag, IconButton, Tappable, TextField } from '@/ui';
import { countryName } from '@/features/compare/HomeCityPicker';
import { postHiQuestionEvent } from '@/api/hi';
import {
  answerWords, choiceLabel, fetchHiAnswers, fetchHiQuestion, postHiAnswer, postHiReaction,
  type HiQAnswer, type HiQChoice, type HiQScreen, type HiReactionKind,
} from '@/api/hiQuestion';
import { track } from '@/services/analytics';

/**
 * The Hi question, new format (owner, 2026-12-24, docs/mockups/hi-question-world.html), a full screen opened from the
 * question's Answer (the Hi card, the question card in a chat). Three steps on one screen:
 * 1 answer: the quick answers (comparable) or the text field (local tip), optional words, "Answer for [city]";
 *   "Same question in N countries today" with a blurred preview from 3 countries;
 * 2 react: "Your answer is in", the others' answers (the one nobody reacted to yet first; never mine, blocked or
 *   internal), Same here / No way! / I want that, Skip; first of the day: we'll tell you when the world answers;
 * 3 the world board (comparable, from 2 countries): one line per country, the comparison sentence, share, read.
 * Nothing on it is ever made up: every line, answer and count is a real player's.
 */

const REACTIONS: { kind: HiReactionKind; key: string }[] = [
  { kind: 'same', key: 'hiq.react.same' }, { kind: 'noway', key: 'hiq.react.noway' }, { kind: 'want', key: 'hiq.react.want' },
];

type Step = 'answer' | 'react' | 'board' | 'read';

export default function HiQuestionScreen() {
  const { t, i18n } = useTranslation('chat');
  const lang = i18n.language;
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const params = useLocalSearchParams<{ cityId?: string; entry?: string }>();
  const { account, identity, city } = useApp();
  const cityId = Number(params.cityId ?? String(city?.channelId ?? '').replace(/^city_/, '')) || 0;
  const guestId = account ? null : identity?.guestId ?? null;
  const nickname = account?.display_name ?? identity?.nickname ?? '';

  const [data, setData] = useState<HiQScreen | null>(null);
  const [failed, setFailed] = useState(false);
  const [step, setStep] = useState<Step>('answer');
  const [choice, setChoice] = useState<string | null>(null);
  const [words, setWords] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [changing, setChanging] = useState(false);
  const [readCountry, setReadCountry] = useState<string | null>(null);
  const [read, setRead] = useState<HiQAnswer[] | null>(null);
  const boardRef = useRef<ViewInstance | null>(null);
  const seen = useRef(false);
  const reactShown = useRef(false);

  const q = data?.question ?? null;
  const cityName = city?.name ?? '';
  const event = useCallback((kind: 'seen' | 'react_shown' | 'react_skipped' | 'board_opened' | 'board_shared') => {
    if (!q) return;
    void postHiQuestionEvent({ questionId: q.messageId, kind: kind as 'seen', place: 'question_screen' }, guestId).catch(() => {});
  }, [q, guestId]);

  const load = useCallback(async () => {
    if (!cityId) { setFailed(true); return; }
    try {
      const d = await fetchHiQuestion(cityId, guestId);
      setData(d);
      if (!d.question) return;
      if (d.mine) {
        setStep(s => (s === 'answer' && !changing ? 'react' : s));
        setChoice(d.mine.choice);
        setWords(d.question.kind === 'comparable' ? answerWords(d.mine.content) : d.mine.content);
      }
    } catch {
      setFailed(true);
    }
  }, [cityId, guestId, changing]);
  useEffect(() => { void load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // The old format today (the Admin switch is off): back to the chat, which opens its reply box as before.
  useEffect(() => { if (data && !data.question) router.back(); }, [data, router]);
  useEffect(() => {
    if (!q || seen.current) return;
    seen.current = true;
    event('seen');
    track('hi_q_seen', { kind: q.kind, answered: !!data?.mine, entry: params.entry ?? 'other' });
  }, [q]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (step !== 'react' || reactShown.current || !data?.react) return;
    reactShown.current = true;
    event('react_shown');
    track('hi_q_react_shown', { kind: q?.kind, answers: data.react.answers.length, first: data.react.first, own_country_only: data.react.ownCountryOnly });
  }, [step, data]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => {
      if (step === 'board' || step === 'read') { setStep(step === 'read' && data?.board ? 'board' : 'react'); return true; }
      return false;
    });
    return () => sub.remove();
  }, [step, data]);

  const label = (key: string | null | undefined) => choiceLabel(q?.choices.find(c => c.key === key), lang);
  const questionText = q ? (q.questionI18n[lang] ?? q.questionI18n[lang.split('-')[0]] ?? q.text) : '';

  const send = async () => {
    if (!q || sending) return;
    if (!identity?.guestId) { setError(t('hiq.error')); return; }
    if (q.kind === 'comparable' && !choice) return;
    if (q.kind === 'tip' && words.trim() === '') return;
    setSending(true);
    setError(null);
    try {
      const d = await postHiAnswer({ cityId, questionId: q.messageId, choice: q.kind === 'comparable' ? choice : null,
                                     words: words.trim(), guestId: identity.guestId, nickname, locale: lang });
      track('hi_q_answer_sent', { kind: q.kind, words: words.trim() !== '', changed: !!data?.mine, choice: choice ?? undefined });
      setData(d);
      setChanging(false);
      setStep('react');
    } catch (e) {
      const code = (e as { code?: string })?.code;
      setError(code === 'moderation_blocked' ? t('hiq.moderation') : code === 'closed' ? t('hiq.closed') : t('hiq.error'));
    } finally {
      setSending(false);
    }
  };

  const react = async (a: HiQAnswer, kind: HiReactionKind) => {
    if (!account) { router.push('/sign-up' as never); return; }
    const next = a.myReaction === kind ? null : kind;
    const patch = (x: HiQAnswer): HiQAnswer => {
      if (x.messageId !== a.messageId) return x;
      const r = { ...(x.reactions ?? { same: 0, noway: 0, want: 0 }) };
      if (x.myReaction) r[x.myReaction] = Math.max(0, r[x.myReaction] - 1);
      if (next) r[next] += 1;
      return { ...x, reactions: r, myReaction: next };
    };
    setData(d => (d?.react ? { ...d, react: { ...d.react, answers: d.react.answers.map(patch) } } : d));
    setRead(r => (r ? r.map(patch) : r));
    if (next) track('hi_q_reaction_sent', { kind: next, changed: !!a.myReaction, same_country: a.country === data?.mine?.country });
    try {
      await postHiReaction(a.messageId, next);
    } catch { /* the next load shows the truth */ }
  };

  const openBoard = () => {
    setStep('board');
    event('board_opened');
    track('hi_q_board_opened', { countries: data?.board?.length ?? 0 });
  };
  const skip = () => {
    event('react_skipped');
    track('hi_q_react_skipped', { kind: q?.kind });
    if (data?.board) openBoard(); else openRead(null);
  };
  const openRead = (country: string | null) => {
    setStep('read');
    setReadCountry(country);
    setRead(null);
    if (country) track('hi_q_country_opened', { country });
    void fetchHiAnswers(country, guestId).then(r => setRead(r.answers.filter(x => x.messageId !== data?.mine?.messageId))).catch(() => setRead([]));
  };
  const share = async () => {
    try {
      if (!boardRef.current) return;
      const file = await captureRef(boardRef.current, { format: 'jpg', quality: 0.92, result: 'tmpfile' });
      event('board_shared');
      track('hi_q_board_shared', { countries: data?.board?.length ?? 0 });
      await RNShare.open({ url: file, type: 'image/jpeg', message: questionText, failOnCancel: false });
    } catch { /* cancelled */ }
  };

  const close = () => router.back();

  if (failed) {
    return (
      <View style={[styles.root, styles.center, { paddingTop: insets.top }]}>
        <Text style={styles.muted}>{t('hiq.error')}</Text>
        <Button label={t('hiq.close')} variant="secondary" onPress={close} style={{ marginTop: Space.lg }} />
      </View>
    );
  }
  if (!q) return <View style={[styles.root, styles.center]}><ActivityIndicator color={colors.primary} /></View>;

  const answered = !!data?.mine && !changing;
  const header = (
    <View style={[styles.header, { paddingTop: insets.top + Space.sm }]}>
      <IconButton icon={step === 'answer' || step === 'react' ? 'close' : 'chevron-back'} onPress={() => {
        if (step === 'board' || step === 'read') setStep(step === 'read' && data?.board ? 'board' : 'react');
        else if (changing) { setChanging(false); setStep('react'); }
        else close();
      }} label={t('hiq.close')} />
      <Text style={styles.headerTitle} numberOfLines={1}>{step === 'board' || step === 'read' ? t('hiq.world') : cityName}</Text>
      <View style={{ width: 40 }} />
    </View>
  );

  return (
    <View style={styles.root}>
      {header}
      <ScrollView contentContainerStyle={[styles.body, { paddingBottom: insets.bottom + Space.xxl }]} keyboardShouldPersistTaps="handled">
        {(!answered || step === 'answer') && (
          <AnswerStep q={q} questionText={questionText} cityName={cityName} choice={choice} setChoice={c => { setChoice(c); track('hi_q_choice_tapped', { choice: c }); }}
                      words={words} setWords={setWords} sending={sending} error={error} onSend={send} countries={data?.countries ?? 0}
                      teaserFrom={data?.teaserFrom ?? 3} lang={lang} styles={styles} />
        )}
        {answered && step === 'react' && data?.react && (
          <>
            <View style={styles.band}>
              <Ionicons name="checkmark-circle" size={22} color={colors.primaryText} />
              <View style={{ flex: 1 }}>
                <Text style={styles.bandTitle}>{t('hiq.in', { answer: q.kind === 'comparable' ? label(data.mine?.choice) : data.mine?.content })}</Text>
                {!data.react.first && <Text style={styles.bandLine}>{t('hiq.reactLine')}</Text>}
              </View>
            </View>
            {data.react.first ? (
              <View style={styles.firstBox}>
                <Text style={styles.firstTitle}>{t('hiq.first')}</Text>
              </View>
            ) : (
              <>
                {data.react.ownCountryOnly && data.mine?.country && (
                  <Text style={styles.note}>{t('hiq.ownCountryOnly', { country: countryName(data.mine.country, lang) })}</Text>
                )}
                {data.react.answers.slice(0, 8).map((a, i) => (
                  <AnswerCard key={a.messageId} a={a} big={i === 0} q={q} lang={lang} onReact={k => react(a, k)} styles={styles} t={t} />
                ))}
              </>
            )}
            <View style={styles.row}>
              {data.board
                ? <Button label={t('hiq.seeBoard', { count: data.board.length })} onPress={openBoard} style={{ flex: 1 }} />
                : !data.react.first && <Button label={t('hiq.readAll')} variant="secondary" onPress={() => openRead(null)} style={{ flex: 1 }} />}
            </View>
            {!data.react.first && <Button label={t('hiq.skip')} variant="link" onPress={skip} />}
            <Button label={t('hiq.change')} variant="link" onPress={() => { setChanging(true); setStep('answer'); }} />
          </>
        )}
        {answered && step === 'board' && data?.board && (
          <>
            <View ref={boardRef} collapsable={false} style={styles.boardCard}>
              <Text style={styles.kicker}>{t('hiq.boardKicker', { count: data.board.length })}</Text>
              <Text style={styles.boardQ}>{questionText}</Text>
              <Text style={styles.muted}>{t('hiq.boardHint')}</Text>
              {data.board.map(l => (
                <Tappable key={l.country} onPress={() => openRead(l.country)} style={[styles.line, l.mine && styles.lineMine]}
                          accessibilityLabel={`${countryName(l.country, lang)}, ${label(l.choice)}`}>
                  <CityFlag country={l.country} size={20} />
                  <View style={{ flex: 1 }}>
                    <Text style={[styles.lineName, l.mine && styles.lineNameMine]} numberOfLines={1}>
                      {l.mine ? t('hiq.you', { country: countryName(l.country, lang) }) : countryName(l.country, lang)}
                    </Text>
                    {l.sorted && <View style={styles.barTrack}><View style={[styles.bar, l.mine && styles.barMine, { width: `${Math.round(100 * (l.index + 1) / Math.max(1, q.choices.filter(c => c.sort).length))}%` }]} /></View>}
                  </View>
                  <View style={{ alignItems: 'flex-end' }}>
                    <Text style={styles.lineValue}>{label(l.choice)}</Text>
                    {l.total === 1 && <Text style={styles.lineCount}>{t('hiq.oneAnswer')}</Text>}
                  </View>
                </Tappable>
              ))}
              {data.sentence && <Text style={styles.sentence}>{sentence(data.sentence, t, lang, label)}</Text>}
            </View>
            <View style={styles.row}>
              <Button label={t('hiq.share')} icon="share-outline" onPress={share} style={{ flex: 1 }} />
              <Button label={t('hiq.read')} variant="secondary" onPress={() => openRead(null)} style={{ flex: 1 }} />
            </View>
          </>
        )}
        {answered && step === 'read' && (
          <>
            <Text style={styles.readTitle}>{readCountry ? countryName(readCountry, lang) : t('hiq.allAnswers')}</Text>
            {data?.board && (
              <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.filters}>
                <FilterChip label={t('hiq.all')} on={readCountry === null} onPress={() => openRead(null)} styles={styles} />
                {data.board.map(l => <FilterChip key={l.country} country={l.country} label={countryName(l.country, lang)} on={readCountry === l.country} onPress={() => openRead(l.country)} styles={styles} />)}
              </ScrollView>
            )}
            {read === null ? <ActivityIndicator color={colors.primary} style={{ marginTop: Space.xl }} />
              : read.length === 0 ? <Text style={styles.muted}>{t('hiq.noAnswers')}</Text>
              : read.map(a => <AnswerCard key={a.messageId} a={a} q={q} lang={lang} onReact={k => react(a, k)} styles={styles} t={t} />)}
          </>
        )}
      </ScrollView>
    </View>
  );
}

/** "Most answers from A say X. One answer from B says Y. You said Z." (the owner's wording, no arithmetic). */
function sentence(s: NonNullable<HiQScreen['sentence']>, t: (k: string, o?: Record<string, unknown>) => string, lang: string, label: (k: string | null) => string): string {
  const part = (p: { country: string; choice: string; one: boolean }) =>
    t(p.one ? 'hiq.sentenceOne' : 'hiq.sentenceMost', { country: countryName(p.country, lang), answer: label(p.choice) });
  return [part(s.low), part(s.high), s.mine ? t('hiq.sentenceYou', { answer: label(s.mine) }) : ''].filter(Boolean).join(' ');
}

function AnswerStep({ q, questionText, cityName, choice, setChoice, words, setWords, sending, error, onSend, countries, teaserFrom, lang, styles }: {
  q: NonNullable<HiQScreen['question']>; questionText: string; cityName: string; choice: string | null; setChoice: (c: string) => void;
  words: string; setWords: (w: string) => void; sending: boolean; error: string | null; onSend: () => void; countries: number;
  teaserFrom: number; lang: string; styles: ReturnType<typeof makeStyles>;
}) {
  const { t } = useTranslation('chat');
  const comparable = q.kind === 'comparable';
  const ready = comparable ? !!choice : words.trim() !== '';
  return (
    <>
      <Text style={styles.kicker}>{t('hiq.kicker', { city: cityName })}</Text>
      <Text style={styles.question}>{questionText}</Text>
      {comparable && (
        <View style={styles.chips}>
          {q.choices.map((c: HiQChoice) => {
            const on = choice === c.key;
            return (
              <Tappable key={c.key} onPress={() => setChoice(c.key)} style={[styles.chip, on && styles.chipOn]} accessibilityRole="radio"
                        accessibilityState={{ selected: on }} accessibilityLabel={choiceLabel(c, lang)}>
                <Text style={[styles.chipText, on && styles.chipTextOn]}>{choiceLabel(c, lang)}</Text>
              </Tappable>
            );
          })}
        </View>
      )}
      <TextField value={words} onChangeText={setWords} maxLength={500} multiline={!comparable}
                 placeholder={comparable ? t('hiq.wordsPlaceholder') : t('hiq.tipPlaceholder')}
                 style={!comparable ? { minHeight: 96, textAlignVertical: 'top' } : undefined} />
      {error && <Text style={styles.error}>{error}</Text>}
      <Button label={t('hiq.send', { city: cityName })} onPress={onSend} loading={sending} disabled={!ready} style={{ marginTop: Space.md }} />
      {countries >= teaserFrom && (
        <View style={styles.teaser}>
          <Text style={styles.teaserTitle}>{t('hiq.teaser', { count: countries })}</Text>
          <Text style={styles.muted}>{t('hiq.teaserLine', { city: cityName })}</Text>
          {/* A blurred look at the board: shapes only, no answer behind them. */}
          <View style={styles.blur} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            {[0.9, 0.7, 0.55, 0.8].map((w, i) => (
              <View key={i} style={styles.blurRow}><View style={styles.blurDot} /><View style={[styles.blurBar, { width: `${w * 70}%` }]} /></View>
            ))}
          </View>
        </View>
      )}
    </>
  );
}

function AnswerCard({ a, big = false, q, lang, onReact, styles, t }: {
  a: HiQAnswer; big?: boolean; q: NonNullable<HiQScreen['question']>; lang: string; onReact: (k: HiReactionKind) => void;
  styles: ReturnType<typeof makeStyles>; t: (k: string, o?: Record<string, unknown>) => string;
}) {
  const c = q.choices.find(x => x.key === a.choice);
  const words = c ? answerWords(a.content) : a.content;
  return (
    <View style={[styles.card, big && styles.cardBig]}>
      <View style={styles.cardHead}>
        <Avatar uri={a.avatar} name={a.nickname} size={big ? 40 : 32} />
        <View style={{ flex: 1 }}>
          <Text style={styles.cardName} numberOfLines={1}>{a.nickname}</Text>
          <View style={styles.cardWhere}>{a.country && <CityFlag country={a.country} size={14} />}<Text style={styles.muted} numberOfLines={1}>{a.city ?? (a.country ? countryName(a.country, lang) : '')}</Text></View>
        </View>
        {c && <View style={styles.valuePill}><Text style={styles.valueText}>{choiceLabel(c, lang)}</Text></View>}
      </View>
      {words !== '' && <Text style={[styles.words, big && styles.wordsBig]}>{words}</Text>}
      <View style={styles.reacts}>
        {REACTIONS.map(r => {
          const on = a.myReaction === r.kind;
          const n = a.reactions?.[r.kind] ?? 0;
          return (
            <Tappable key={r.kind} onPress={() => onReact(r.kind)} style={[styles.react, on && styles.reactOn]} accessibilityRole="button"
                      accessibilityState={{ selected: on }} accessibilityLabel={t(r.key)}>
              <Text style={[styles.reactText, on && styles.reactTextOn]}>{t(r.key)}{n > 0 ? ` ${n}` : ''}</Text>
            </Tappable>
          );
        })}
      </View>
    </View>
  );
}

function FilterChip({ label, on, onPress, country, styles }: { label: string; on: boolean; onPress: () => void; country?: string; styles: ReturnType<typeof makeStyles> }) {
  return (
    <Tappable onPress={onPress} style={[styles.filter, on && styles.chipOn]} accessibilityRole="button" accessibilityState={{ selected: on }}>
      {country && <CityFlag country={country} size={14} />}
      <Text style={[styles.chipText, on && styles.chipTextOn]}>{label}</Text>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  root: { flex: 1, backgroundColor: c.bg },
  center: { alignItems: 'center', justifyContent: 'center', padding: Space.xl },
  header: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: Space.md, paddingBottom: Space.sm },
  headerTitle: { ...Type.label, color: c.text, flex: 1, textAlign: 'center' },
  body: { paddingHorizontal: Space.lg, gap: Space.md },
  kicker: { ...Type.caption, color: c.primaryText, textTransform: 'uppercase', letterSpacing: 0.6 },
  question: { ...Type.display, color: c.text },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  chip: { minHeight: 44, paddingHorizontal: Space.lg, borderRadius: Radius.control, borderWidth: 1, borderColor: c.line, backgroundColor: c.elevated, justifyContent: 'center' },
  chipOn: { backgroundColor: c.selected, borderColor: c.selected },
  chipText: { ...Type.body, fontWeight: '700', color: c.text },
  chipTextOn: { color: c.onSelected },
  error: { ...Type.caption, color: c.red },
  teaser: { marginTop: Space.lg, padding: Space.lg, borderRadius: Radius.card, backgroundColor: c.primaryTint, borderWidth: 1, borderColor: c.ticketLine, gap: Space.xs },
  teaserTitle: { ...Type.label, color: c.primaryOnTint },
  blur: { marginTop: Space.sm, gap: Space.sm, opacity: 0.35 },
  blurRow: { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  blurDot: { width: 18, height: 18, borderRadius: 9, backgroundColor: c.muted },
  blurBar: { height: 10, borderRadius: 5, backgroundColor: c.muted },
  band: { flexDirection: 'row', gap: Space.sm, alignItems: 'flex-start', padding: Space.lg, borderRadius: Radius.card, backgroundColor: c.primaryTint, borderWidth: 1, borderColor: c.ticketLine },
  bandTitle: { ...Type.label, color: c.primaryOnTint },
  bandLine: { ...Type.body, color: c.primaryOnTint, marginTop: Space.xxs },
  firstBox: { padding: Space.lg, borderRadius: Radius.card, backgroundColor: c.elevated, borderWidth: 1, borderColor: c.line },
  firstTitle: { ...Type.body, color: c.text },
  note: { ...Type.caption, color: c.muted },
  card: { padding: Space.md, borderRadius: Radius.card, backgroundColor: c.elevated, borderWidth: 1, borderColor: c.line, gap: Space.sm },
  cardBig: { padding: Space.lg, borderColor: c.ticketLine, borderWidth: 2 },
  cardHead: { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  cardName: { ...Type.label, color: c.text },
  cardWhere: { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  valuePill: { paddingHorizontal: Space.md, paddingVertical: Space.xs, borderRadius: Radius.control, backgroundColor: c.primaryTint, maxWidth: 150 },
  valueText: { ...Type.caption, color: c.primaryOnTint },
  words: { ...Type.body, color: c.text },
  wordsBig: { ...Type.label, fontWeight: '600' },
  reacts: { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  react: { minHeight: 40, paddingHorizontal: Space.md, borderRadius: Radius.control, borderWidth: 1, borderColor: c.line, justifyContent: 'center' },
  reactOn: { backgroundColor: c.selected, borderColor: c.selected },
  reactText: { ...Type.caption, color: c.text },
  reactTextOn: { color: c.onSelected },
  row: { flexDirection: 'row', gap: Space.sm, marginTop: Space.sm },
  muted: { ...Type.caption, color: c.muted },
  boardCard: { padding: Space.lg, borderRadius: Radius.hero, backgroundColor: c.elevated, borderWidth: 1, borderColor: c.line, gap: Space.sm },
  boardQ: { ...Type.title, color: c.text },
  line: { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingVertical: Space.sm, paddingHorizontal: Space.sm, borderRadius: Radius.inner, minHeight: 48 },
  lineMine: { backgroundColor: c.primaryTint },
  lineName: { ...Type.body, fontWeight: '700', color: c.text },
  lineNameMine: { color: c.primaryOnTint },
  barTrack: { height: 6, borderRadius: 3, backgroundColor: c.line, marginTop: Space.xs, overflow: 'hidden' },
  bar: { height: 6, borderRadius: 3, backgroundColor: c.muted },
  barMine: { backgroundColor: c.primary },
  lineValue: { ...Type.body, fontWeight: '800', color: c.text },
  lineCount: { ...Type.caption, color: c.muted },
  sentence: { ...Type.body, color: c.text, marginTop: Space.sm },
  readTitle: { ...Type.title, color: c.text },
  filters: { gap: Space.sm, paddingVertical: Space.xs },
  filter: { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 40, paddingHorizontal: Space.md, borderRadius: Radius.control, borderWidth: 1, borderColor: c.line, backgroundColor: c.elevated },
});
