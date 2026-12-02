import { useEffect, useRef, useState } from 'react';
import { ScrollView, Text, View, StyleSheet, type ScrollViewInstance, type LayoutChangeEvent, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useReducedMotion } from 'react-native-reanimated';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Avatar, CityFlag, Tappable } from '@/ui';
import { INK } from '@/ui/joy';
import { shortCityName } from '@/i18n/cityName';
import type { HiChannel } from '@/api/hi';
import { track } from '@/services/analytics';
import { useApp } from '@/context/AppContext';
import { lastHiCard, rememberHiCard } from './session';
import { shareLink } from '@/lib/shareLink';
import { BASE_URL, buildCityUrl } from '@/constants';
import { SlideToAnswer } from './SlideToAnswer';

/**
 * Hi › Chats, the question of the day (docs/mockups/hilads_hi_screen_v2_mockup.html, option B): one large card per
 * chat (my city, World), swiped sideways, the dots under it tappable too. Today's question in full, one real answer
 * and "+N", then Answer (the chat opens with the keyboard up and the question quoted). I already answered: my answer
 * and See answers. No question today: the chat's latest message and Open chat, never an empty card. The chats'
 * unread markers live on their bubbles, not here. The card shown is remembered for the session (my city first).
 */
// The cards' grounds, the same in both themes (white text passes as large text on both; the small text sits on white).
export const CITY_CARD = ['#E8642A', '#B8461A'] as const;
export const WORLD_CARD = ['#178C82', '#0F6660'] as const;

export type QuestionAction = 'answer' | 'see_answers' | 'open_chat' | 'preview';

export function HiQuestionCard({ channels, onOpen, waiting = false }: {
  channels: HiChannel[];
  /** Something waits in Conversations (unread, a wave): the cards shrink to one line + Answer so it shows. */
  waiting?: boolean;
  /** Opens the chat: at the question (answer: with the reply started), or at the bottom. */
  onOpen: (c: HiChannel, action: QuestionAction) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const reduced = useReducedMotion();
  const scroller = useRef<ScrollViewInstance>(null);
  const [width, setWidth] = useState(0);
  const start = Math.max(0, channels.findIndex(c => c.kind === lastHiCard()));
  const [page, setPage] = useState(start);
  // The slide control's knob is held: the pager stops scrolling (the drag starts on the knob only).
  const [held, setHeld] = useState(false);
  const pageRef = useRef(start);

  const go = (i: number, via: 'swipe' | 'dot') => {
    if (i === pageRef.current || !channels[i]) return;
    pageRef.current = i;
    setPage(i);
    rememberHiCard(channels[i].kind);
    track('hi_question_swipe', { to: channels[i].kind, via });
    if (via === 'dot') scroller.current?.scrollTo({ x: i * width, animated: !reduced });
  };
  // The remembered card, once the width is known.
  useEffect(() => {
    if (width > 0 && start > 0) scroller.current?.scrollTo({ x: start * width, animated: false });
  }, [width]); // eslint-disable-line react-hooks/exhaustive-deps

  const onEnd = (e: NativeSyntheticEvent<NativeScrollEvent>) => {
    if (width > 0) go(Math.round(e.nativeEvent.contentOffset.x / width), 'swipe');
  };

  return (
    <View onLayout={(e: LayoutChangeEvent) => setWidth(e.nativeEvent.layout.width)} testID="hi-question">
      {width > 0 && (
        <ScrollView ref={scroller} horizontal pagingEnabled showsHorizontalScrollIndicator={false} onMomentumScrollEnd={onEnd} scrollEnabled={!held}
                    style={styles.pager} contentContainerStyle={styles.pages}>
          {channels.map(c => (
            // One height for both cards, whatever their state (2026-12-02): the pages stretch to the tallest and each
            // card fills its page, its buttons at the bottom. Only something waiting in Conversations shrinks them,
            // both together, to one line (an answered card no longer shrinks alone and left a hole under it).
            <View key={c.id} style={[styles.page, { width }]}>
              {waiting
                ? <CompactCard c={c} onOpen={a => onOpen(c, a)} />
                : <Card c={c} onOpen={a => onOpen(c, a)} onDragging={setHeld} />}
            </View>
          ))}
        </ScrollView>
      )}
      {channels.length > 1 && (
        <View style={styles.dots}>
          {channels.map((c, i) => {
            const name = c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '');
            return (
              <Tappable key={c.id} onPress={() => go(i, 'dot')} style={styles.dotHit} accessibilityRole="button"
                        accessibilityState={{ selected: i === page }} accessibilityLabel={t('hiHub.cardA11y', { name })} testID={`hi-question-dot-${c.kind}`}>
                <View style={[styles.dot, i === page && styles.dotOn]} />
              </Tappable>
            );
          })}
        </View>
      )}
    </View>
  );
}

function Card({ c, onOpen, onDragging }: { c: HiChannel; onOpen: (a: QuestionAction) => void; onDragging: (held: boolean) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { account } = useApp();   // a guest can answer too: the hint says so (critique fix 6)
  const { t } = useTranslation('common');
  const world = c.kind === 'world';
  const place = world ? t('scope.world') : shortCityName(c.name ?? '');
  const q = c.question ?? null;
  const latest = !q && c.line?.kind === 'latest' ? c.line : null;

  if (q?.mine) return <AnsweredCard c={c} q={q} place={place} onOpen={onOpen} />;
  return (
    <LinearGradient colors={[...(world ? WORLD_CARD : CITY_CARD)]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={[styles.card, styles.fill]}>
      <Ionicons name="help" size={150} style={styles.mark} />
      <View style={styles.top}>
        <View style={styles.pill}>
          {world ? <Ionicons name="globe-outline" size={16} color={INK} /> : <CityFlag country={c.country} size={16} />}
          <Text style={styles.pillText} numberOfLines={2}>{q ? t('hiHub.questionOf', { place }) : t('hiHub.chatA11y', { name: place })}</Text>
        </View>
      </View>

      {q ? (
        <>
          <Text style={styles.question} accessibilityRole="header">{q.text}</Text>
          {(
            // A quiet line under the question (2026-12-02): who answered and how many, or an invitation as plain text
            // (the white box looked like a text field and wasn't one).
            <Tappable style={styles.quiet} onPress={() => onOpen(q.answers > 0 ? 'preview' : 'answer')} accessibilityRole="button"
                      accessibilityLabel={q.answers > 0 ? t('hiHub.answersSoFar', { count: q.answers }) : t('hiHub.beFirst')}>
              {q.preview && (
                <View style={styles.faces}>
                  <View style={styles.face}><Avatar uri={q.preview.photoUrl} name={q.preview.name} size={24} /></View>
                </View>
              )}
              <Text style={styles.quietText} numberOfLines={1}>{q.answers > 0 ? t('hiHub.answersSoFar', { count: q.answers }) : t('hiHub.beFirst')}</Text>
            </Tappable>
          )}
          <View style={styles.fill} />
          {(
            <SlideToAnswer label={t('hiHub.slideToAnswer')} a11yLabel={account ? t('hiHub.answerA11y') : `${t('hiHub.answerA11y')}. ${t('hiHub.writeAnswerGuest')}`}
                           ink={world ? WORLD_CARD[1] : TERRA} onAnswer={() => onOpen('answer')} onDragging={onDragging} testID={`hi-answer-${c.kind}`} />
          )}
        </>
      ) : (
        <>
          {latest ? (
            <View style={styles.box}>
              <Text style={styles.boxLabel} numberOfLines={1}>{latest.nickname}</Text>
              <Text style={styles.boxText} numberOfLines={3}>{latest.text}</Text>
            </View>
          ) : (
            <View style={styles.box}><Text style={styles.boxText}>{t('hiHub.beFirst')}</Text></View>
          )}
          <View style={styles.fill} />
          <Tappable style={styles.button} onPress={() => onOpen('open_chat')} accessibilityRole="button" testID={`hi-open-chat-${c.kind}`}>
            <Text style={styles.buttonText} maxFontSizeMultiplier={1.4}>{t('hiHub.openChat')}</Text>
          </Tappable>
        </>
      )}
    </LinearGradient>
  );
}

/** One line, cut at a whole word (the bubble keeps numberOfLines={1} as a safety net). */
function wordCut(text: string, max = 44): string {
  const t = text.replace(/\s+/g, ' ').trim();
  if (t.length <= max) return t;
  const cut = t.slice(0, max);
  const space = cut.lastIndexOf(' ');
  return `${(space > 12 ? cut.slice(0, space) : cut).replace(/[,.;:!?-]+$/, '')}…`;
}

/**
 * The card once I answered (2026-12-02): full size like the other, the question smaller, a check mark in the corner,
 * then up to three real answers as chat bubbles (World: the flag, the city and the name, "Same question. Different
 * worlds."; my city: the name), mine on the right in pale yellow, and a footer: "N cities answered" (World) or
 * "N answers" (city) + See answers. I'm the only one so far: my bubble, "First answer in <city> today", "Who else
 * knows the city?" and Ask a friend (the share sheet: the question and the city's link). A bubble or See answers
 * opens the chat at the question. Nothing invented: only answers from the server, blocked people already left out.
 */
function AnsweredCard({ c, q, place, onOpen }: { c: HiChannel; q: NonNullable<HiChannel['question']>; place: string; onOpen: (a: QuestionAction) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const world = c.kind === 'world';
  const bubbles = q.sample?.length ? q.sample : [{ name: null, text: q.mine?.text ?? '', mine: true, city: null, country: null }];
  const alone = q.answers <= 1;
  const ask = () => {
    track('hi_question_ask_friend', { scope: c.kind });
    const url = !world && c.slug ? buildCityUrl(c.slug) : BASE_URL;
    shareLink({ title: q.text, message: t('hiHub.shareQuestion', { question: q.text }), url }).catch(() => {});
  };
  return (
    <LinearGradient colors={[...(world ? WORLD_CARD : CITY_CARD)]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={[styles.card, styles.fill]}>
      <Ionicons name="help" size={150} style={styles.mark} />
      <View style={styles.top}>
        <View style={styles.pill}>
          {world ? <Ionicons name="globe-outline" size={16} color={INK} /> : <CityFlag country={c.country} size={16} />}
          <Text style={styles.pillText} numberOfLines={2}>{t('hiHub.questionOf', { place })}</Text>
        </View>
        <View style={styles.check} accessible accessibilityLabel={t('hiHub.answeredA11y')}><Ionicons name="checkmark" size={14} color={WHITE} /></View>
      </View>
      <Text style={styles.questionSmall} accessibilityRole="header">{q.text}</Text>
      <View style={styles.bubbles}>
        {bubbles.map((b, i) => {
          const who = b.mine ? t('hiHub.youLabel') : (b.name ?? '');
          const where = world ? (b.city ?? null) : null;
          const head = [where, who].filter(Boolean).join(' · ');
          return (
            <Tappable key={i} style={[styles.bubble, b.mine && styles.bubbleMine]} onPress={() => onOpen('see_answers')} accessibilityRole="button"
                      accessibilityLabel={`${head}: ${b.text}`} testID={b.mine ? `hi-bubble-mine-${c.kind}` : undefined}>
              <View style={styles.bubbleHead}>
                {world && b.country ? <CityFlag country={b.country} size={12} /> : null}
                <Text style={styles.bubbleWho} numberOfLines={1} maxFontSizeMultiplier={1.3}>{head}</Text>
              </View>
              <Text style={styles.bubbleText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{wordCut(b.text)}</Text>
            </Tappable>
          );
        })}
      </View>
      <View style={styles.fill} />
      {alone ? (
        <View style={styles.alone}>
          <View style={styles.aloneBody}>
            <Text style={styles.aloneTitle} numberOfLines={2}>{world ? t('hiHub.firstAnswerWorld') : t('hiHub.firstAnswerCity', { city: place })}</Text>
            <Text style={styles.aloneSub} numberOfLines={2}>{world ? t('hiHub.whoElseWorld') : t('hiHub.whoElseCity')}</Text>
          </View>
          <Tappable style={styles.smallBtn} onPress={ask} accessibilityRole="button" testID={`hi-ask-friend-${c.kind}`}>
            <Ionicons name="share-outline" size={16} color={TERRA} />
            <Text style={styles.buttonText} maxFontSizeMultiplier={1.3}>{t('hiHub.askFriend')}</Text>
          </Tappable>
        </View>
      ) : (
        <View style={styles.footer}>
          <Text style={styles.footerText} numberOfLines={2}>{world ? t('hiHub.citiesAnswered', { count: q.cities ?? 1 }) : t('hiHub.answers', { count: q.answers })}</Text>
          <Tappable style={styles.smallBtn} onPress={() => onOpen('see_answers')} accessibilityRole="button" testID={`hi-see-answers-${c.kind}`}>
            <Text style={styles.buttonText} maxFontSizeMultiplier={1.3}>{t('hiHub.seeAnswers')}</Text>
          </Tappable>
        </View>
      )}
    </LinearGradient>
  );
}

/**
 * The card at one line (2026-12-01, Hi critique fix 1): when a conversation waits (both cards together), the question
 * keeps one or two lines and its button, so the conversations show on a small phone. It grows back when all is read.
 */
function CompactCard({ c, onOpen }: { c: HiChannel; onOpen: (a: QuestionAction) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const world = c.kind === 'world';
  const q = c.question ?? null;
  const latest = !q && c.line?.kind === 'latest' ? c.line : null;
  const text = q ? q.text : latest ? `${latest.nickname}: ${latest.text}` : t('hiHub.beFirst');
  const action: QuestionAction = q ? (q.mine ? 'see_answers' : 'answer') : 'open_chat';
  const label = q ? (q.mine ? t('hiHub.seeAnswers') : t('hiHub.answer')) : t('hiHub.openChat');
  return (
    <LinearGradient colors={[...(world ? WORLD_CARD : CITY_CARD)]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={[styles.compact, styles.fill]}>
      <View style={styles.compactIcon}>
        {world ? <Ionicons name="globe-outline" size={18} color={INK} /> : <CityFlag country={c.country} size={18} />}
      </View>
      <Text style={styles.compactText} numberOfLines={2}>{text}</Text>
      <Tappable style={styles.compactBtn} onPress={() => onOpen(action)} accessibilityRole="button"
                accessibilityLabel={`${label}: ${text}`} testID={`hi-compact-${c.kind}`}>
        <Text style={styles.buttonText} maxFontSizeMultiplier={1.4}>{label}</Text>
      </Tappable>
    </LinearGradient>
  );
}

const WHITE = '#FFFFFF';
const TERRA = '#8A3A12';   // deep terracotta text on the white boxes (the light theme's on-selected)
const MINE = '#FFF1C4';    // my answer's bubble: pale yellow, the same in both themes (the card grounds are)
const makeStyles = (c: ThemeColors) => StyleSheet.create({
  pager:       { flexGrow: 0 },
  pages:       { alignItems: 'stretch' },
  page:        { alignSelf: 'stretch' },
  fill:        { flexGrow: 1 },
  card:        { borderRadius: Radius.hero, padding: Space.lg, gap: Space.md, overflow: 'hidden' },
  mark:        { position: 'absolute', right: -24, top: -18, color: WHITE, opacity: 0.12 },
  top:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, justifyContent: 'space-between' },
  pill:        { flexDirection: 'row', alignItems: 'center', gap: Space.xs, flexShrink: 1, backgroundColor: WHITE, borderRadius: Radius.control,
                 paddingHorizontal: Space.sm + 2, paddingVertical: Space.xs },
  pillText:    { ...Type.caption, fontSize: 13, fontWeight: '800', color: INK, flexShrink: 1 },
  compact:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, borderRadius: Radius.card, paddingVertical: Space.sm,
                 paddingLeft: Space.sm, paddingRight: Space.sm },
  compactIcon: { width: 36, height: 36, borderRadius: 18, backgroundColor: WHITE, alignItems: 'center', justifyContent: 'center' },
  compactText: { ...Type.label, fontSize: 16, lineHeight: 21, color: WHITE, flex: 1 },
  compactBtn:  { minHeight: 44, justifyContent: 'center', paddingHorizontal: Space.md, borderRadius: Radius.control, backgroundColor: WHITE },
  question:    { ...Type.title, fontSize: 24, lineHeight: 30, color: WHITE },
  box:         { backgroundColor: WHITE, borderRadius: Radius.card - 4, paddingHorizontal: Space.md, paddingVertical: Space.sm + 2, gap: Space.xxs },
  boxLabel:    { ...Type.caption, fontSize: 13, fontWeight: '800', color: TERRA },
  boxText:     { ...Type.body, fontSize: 15, color: INK },
  check:       { width: 26, height: 26, borderRadius: 13, backgroundColor: 'rgba(255,255,255,0.24)', alignItems: 'center', justifyContent: 'center' },
  questionSmall:{ ...Type.label, fontSize: 18, lineHeight: 23, color: WHITE },
  bubbles:     { gap: Space.xs },
  bubble:      { alignSelf: 'flex-start', maxWidth: '88%', backgroundColor: WHITE, borderRadius: 16, borderBottomStartRadius: 4,
                 paddingHorizontal: Space.md, paddingVertical: Space.xs + 2, gap: 1 },
  bubbleMine:  { alignSelf: 'flex-end', backgroundColor: MINE, borderBottomStartRadius: 16, borderBottomEndRadius: 4 },
  bubbleHead:  { flexDirection: 'row', alignItems: 'center', gap: 4 },
  bubbleWho:   { ...Type.caption, fontSize: 12, fontWeight: '800', color: TERRA, flexShrink: 1 },
  bubbleText:  { ...Type.body, fontSize: 14, color: INK },
  footer:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  footerText:  { ...Type.caption, fontSize: 14, fontWeight: '700', color: WHITE, flex: 1 },
  smallBtn:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 44, paddingHorizontal: Space.md, borderRadius: Radius.control, backgroundColor: WHITE },
  alone:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  aloneBody:   { flex: 1, gap: 2 },
  aloneTitle:  { ...Type.label, fontSize: 15, color: WHITE },
  aloneSub:    { ...Type.caption, fontSize: 13, fontWeight: '600', color: WHITE, opacity: 0.9 },
  quiet:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 32, alignSelf: 'flex-start' },
  faces:       { flexDirection: 'row' },
  face:        { borderWidth: 2, borderColor: WHITE, borderRadius: 14 },
  quietText:   { ...Type.caption, fontSize: 14, fontWeight: '700', color: WHITE, flexShrink: 1 },
  button:      { minHeight: 48, alignItems: 'center', justifyContent: 'center', borderRadius: Radius.control, backgroundColor: WHITE, paddingHorizontal: Space.md },
  buttonText:  { ...Type.label, fontSize: 16, color: TERRA },
  dots:        { flexDirection: 'row', justifyContent: 'center' },
  dotHit:      { width: 44, height: 32, alignItems: 'center', justifyContent: 'center' },
  dot:         { width: 8, height: 8, borderRadius: 4, backgroundColor: c.line },
  dotOn:       { width: 22, backgroundColor: c.primary },
});
