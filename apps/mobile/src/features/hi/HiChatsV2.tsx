import { useEffect, useRef } from 'react';
import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, Type, Radius, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, FlagBadge, Tappable } from '@/ui';
import { tint } from '@/ui/joy';
import { shortCityName } from '@/i18n/cityName';
import type { HiChannel, HiNewcomer, HiRowPerson } from '@/api/hi';
import { useWave } from '@/features/members/wave';
import { welcomedOne } from './counts';
import { CITY_CARD, WORLD_CARD, type QuestionAction } from './HiQuestionCard';
import { useApp } from '@/context/AppContext';
import { questionSeen } from './questionEvents';
import { hiTime } from './time';

/**
 * Hi › Chats v2 (owner, 2026-12-19, docs/mockups/hi-chats.html): "Say hi to someone" (New chat, then people only),
 * today's questions as two stacked bars (city, World; no carousel), and the two group chats pinned on top of
 * Conversations. Only the entry points changed: the taps open the same chat, answer flow and conversation as before.
 */

const PERSON = 52;

/** Say hi to someone: New chat, then people (DMs first, then my city, then the world), one line each. */
export function PeopleRow({ people, onNew, onPerson }: {
  people: HiRowPerson[];
  onNew: () => void;
  onPerson: (p: HiRowPerson) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.scroll} contentContainerStyle={styles.row} testID="hi-bubbles">
      <Tappable style={styles.person} onPress={onNew} accessibilityRole="button" accessibilityLabel={t('hiHub.newMessageA11y')} testID="hi-bubble-new">
        <View style={[styles.face, styles.newFace]}><Ionicons name="add" size={24} color={colors.primaryText} /></View>
        <Text style={[styles.name, { color: colors.primaryText }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('hiHub.newChat')}</Text>
      </Tappable>
      {people.map(p => (
        <Tappable key={p.id} style={styles.person} onPress={() => onPerson(p)} accessibilityRole="button"
                  accessibilityLabel={t('hiHub.messageA11y', { name: p.name ?? '' })} testID="hi-bubble-person">
          <View style={styles.face}>
            <Avatar uri={p.photoUrl} name={p.name ?? ''} size={PERSON} />
            <FlagBadge country={p.country} />
          </View>
          <Text style={styles.name} numberOfLines={1} ellipsizeMode="tail" maxFontSizeMultiplier={1.3}>{p.name}</Text>
        </Tappable>
      ))}
    </ScrollView>
  );
}

/**
 * Newcomers first (owner, 2026-12-20, docs/mockups/hi-newcomers.html): "Just landed · {n} new" in place of "Say hi to
 * someone" while there are new players I haven't welcomed. Each: a gold ring, NEW, the flag, the name, the city and a
 * small "Hi" (the People tab's welcome, sent at once; then a green "Done", the bubble stays until I leave). Up to 8,
 * then "+k See all" (People › New); New chat moves to the end.
 */
export function NewcomersRow({ people, more, onNew, onSeeAll, onProfile }: {
  people: HiNewcomer[];
  more: number;
  onNew: () => void;
  onSeeAll: () => void;
  onProfile: (p: HiNewcomer) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.scroll} contentContainerStyle={[styles.row, styles.ncRow]} testID="hi-newcomers">
      {people.map(p => {
        const city = p.cityName ? shortCityName(p.cityName) : null;
        return (
          <View key={p.id} style={styles.nc}>
            <Tappable onPress={() => onProfile(p)} style={styles.ncOpen} accessibilityRole="button"
                      accessibilityLabel={[p.name, city, t('hiHub.newPlayer')].filter(Boolean).join(', ')} testID="hi-newcomer">
              <View style={styles.ncRing}>
                <View style={styles.face}>
                  <Avatar uri={p.photoUrl} name={p.name ?? ''} size={PERSON} />
                  <FlagBadge country={p.country} />
                </View>
                <View style={styles.ncNewWrap} pointerEvents="none">
                  <Text style={styles.ncNew} maxFontSizeMultiplier={1.2}>{t('hiHub.newTag')}</Text>
                </View>
              </View>
              <Text style={[styles.name, styles.ncName]} numberOfLines={1} ellipsizeMode="tail" maxFontSizeMultiplier={1.3}>{p.name}</Text>
              {!!city && <Text style={styles.ncCity} numberOfLines={1} maxFontSizeMultiplier={1.3}>{city}</Text>}
            </Tappable>
            <SayHi person={p} />
          </View>
        );
      })}
      {more > 0 && (
        <Tappable style={styles.person} onPress={onSeeAll} accessibilityRole="button" accessibilityLabel={`+${more} ${t('hiHub.seeAll')}`} testID="hi-newcomers-all">
          <View style={[styles.face, styles.moreFace]}><Text style={styles.moreN} maxFontSizeMultiplier={1.2}>+{more > 99 ? '99' : more}</Text></View>
          <Text style={[styles.name, { color: colors.primaryText }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('hiHub.seeAll')}</Text>
        </Tappable>
      )}
      <Tappable style={styles.person} onPress={onNew} accessibilityRole="button" accessibilityLabel={t('hiHub.newMessageA11y')} testID="hi-bubble-new">
        <View style={[styles.face, styles.newFace]}><Ionicons name="add" size={24} color={colors.primaryText} /></View>
        <Text style={[styles.name, { color: colors.primaryText }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('hiHub.newChat')}</Text>
      </Tappable>
    </ScrollView>
  );
}

/** The bubble's "Hi": the welcome (a guest goes to the sign-up gate), then a green "Done". */
function SayHi({ person }: { person: HiNewcomer }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const { state, busy, wave } = useWave({ id: person.id, displayName: person.name ?? '' }, 'none', 'welcome', 'hi_row');
  const done = state === 'sent' || state === 'mutual';
  const prev = useRef(done);
  useEffect(() => { if (done && !prev.current) welcomedOne(); prev.current = done; }, [done]);
  return (
    <Tappable onPress={done ? undefined : wave} disabled={done || busy} style={[styles.hiBtn, done && styles.hiDone]} accessibilityRole="button"
              accessibilityState={{ disabled: done }}
              accessibilityLabel={done ? `${t('hiHub.done')}, ${person.name ?? ''}` : t('hiHub.sayHiTo', { name: person.name ?? '' })} testID="hi-newcomer-hi">
      {done ? <Ionicons name="checkmark" size={14} color={colors.white} /> : <Text style={styles.hiWave} accessibilityElementsHidden>👋</Text>}
      <Text style={styles.hiText} numberOfLines={1} maxFontSizeMultiplier={1.2}>{done ? t('hiHub.done') : t('hiHub.hi')}</Text>
    </Tappable>
  );
}

/** Today's questions: one compact bar per chat that has one (city first), the whole bar and its button do the same. */
export function QuestionBars({ channels, onOpen }: { channels: HiChannel[]; onOpen: (c: HiChannel, a: QuestionAction) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const { account, identity } = useApp();
  const withQ = channels.filter(c => !!c.question);
  // The bars are on screen (2026-12-23): each question "seen" in the Hi bar, once per day (questionEvents).
  const seenKey = withQ.map(c => c.question!.id).join(',');
  useEffect(() => {
    withQ.forEach(c => questionSeen(c.question!.id, 'hi_bar', account ? null : identity?.guestId));
  }, [seenKey]); // eslint-disable-line react-hooks/exhaustive-deps
  if (withQ.length === 0) return null;
  return (
    <View style={styles.bars} testID="hi-question">
      {withQ.map(c => {
        const q = c.question!;
        const world = c.kind === 'world';
        const place = world ? t('scope.world') : shortCityName(c.name ?? '');
        // Which button (unchanged logic): I answered → the answers, else Answer.
        const action: QuestionAction = q.mine ? 'see_answers' : 'answer';
        const label = q.mine ? t('hiHub.answersBtn') : t('hiHub.answer');
        const ground = world ? WORLD_CARD : CITY_CARD;
        return (
          <Tappable key={c.id} onPress={() => onOpen(c, action)} accessibilityRole="button" accessibilityLabel={q.text}
                    accessibilityHint={label} testID={`hi-compact-${c.kind}`}>
            <LinearGradient colors={[...ground]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.bar}>
              <View style={styles.barIcon} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
                {world ? <Ionicons name="globe-outline" size={18} color={ground[1]} /> : <CityFlag country={c.country} size={18} />}
              </View>
              <View style={styles.barBody}>
                <Text style={styles.barTag} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('hiHub.todaysQuestion', { place })}</Text>
                <Text style={styles.barText} numberOfLines={3} maxFontSizeMultiplier={1.3}>{q.text}</Text>
              </View>
              <View style={styles.barBtn} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
                <Text style={[styles.barBtnText, { color: ground[1] }]} maxFontSizeMultiplier={1.3}>{label}</Text>
              </View>
            </LinearGradient>
          </Tappable>
        );
      })}
    </View>
  );
}

/** A group chat pinned on top of Conversations: icon, "{City} chat" + GROUP, "{n} people · latest", its unread marker. */
/**
 * A group chat pinned on top of Conversations. With new messages (2026-12-26, docs/mockups/hi-new-messages.html):
 * an edge in the group's colour, the latest message in bold, its time in the group's colour with the unread count
 * under it, and who wrote since my last visit in place of "{n} people". Quiet otherwise.
 */
export function GroupRow({ c, first, onPress }: { c: HiChannel; first: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme } = useTheme();
  const { t } = useTranslation('common');
  const world = c.kind === 'world';
  const tone = groupTone(c.kind, theme);
  const title = world ? t('hiHub.worldChat') : t('hiHub.cityChat', { city: shortCityName(c.name ?? '') });
  const people = t('hiHub.peopleCount', { count: c.members ?? 0 });
  // The latest message, or "Tap to join" when the chat is silent or I never opened it (older server: its line).
  const latest = c.latest !== undefined ? c.latest : (c.line?.kind === 'latest' ? { nickname: c.line.nickname, text: c.line.text, image: false } : null);
  const join = !latest || c.opened === false;
  const fresh = !c.muted && c.unread > 0;
  const writers = fresh && c.writers && c.writers.list.length > 0 ? c.writers : null;
  const wrote = writers ? writersLine(writers, t) : null;
  const text = latest ? (latest.image ? t('hiHub.photo') : latest.text) : '';
  const at = latest?.at ?? null;
  return (
    <Tappable style={[styles.group, { backgroundColor: world ? tint(WORLD_CARD[0], 0.14) : colors.primaryTint, borderLeftColor: fresh ? tone : 'transparent' },
                      !first && styles.line]} onPress={onPress}
              accessibilityRole="button" testID={`hi-group-${c.kind}`}
              accessibilityLabel={[t('hiHub.groupA11y', { name: title }), join ? t('hiHub.tapToJoin') : `${latest!.nickname}: ${text}`, wrote ?? people,
                c.muted ? t('hiHub.muted') : fresh ? t('hiHub.unreadA11y', { count: c.unread }) : null,
                !c.muted && c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : null].filter(Boolean).join(', ')}>
      <View style={styles.groupIcon}>
        {world ? <Ionicons name="globe-outline" size={24} color={tone} /> : <CityFlag country={c.country} size={26} />}
      </View>
      <View style={styles.groupBody}>
        <View style={styles.groupHead}>
          <Text style={[styles.groupTitle, styles.bold]} numberOfLines={1}>{title}</Text>
          <Text style={[styles.groupPill, { backgroundColor: tone }]} maxFontSizeMultiplier={1.2}>{t('hiHub.groupTag')}</Text>
        </View>
        {join
          ? <Text style={styles.groupSub} numberOfLines={1}>{t('hiHub.tapToJoin')}</Text>
          : (
            <Text style={styles.groupSub} numberOfLines={1}>
              <Text style={styles.groupNick}>{`${latest!.nickname}: `}</Text>
              <Text style={fresh ? styles.groupTextNew : styles.groupText}>{text}</Text>
            </Text>
          )}
        {writers
          ? (
            <View style={styles.writers}>
              <View style={styles.faces}>
                {writers.list.slice(0, 3).map((w, k) => (
                  <View key={w.id} style={[styles.faceRing, { borderColor: world ? tint(WORLD_CARD[0], 0.14) : colors.primaryTint }, k > 0 && styles.faceOver]}>
                    <Avatar uri={w.photoUrl} name={w.name} size={24} />
                  </View>
                ))}
              </View>
              <Text style={styles.wrote} numberOfLines={1}>{wrote}</Text>
            </View>
          )
          : <Text style={styles.people} numberOfLines={1}>{people}</Text>}
      </View>
      <View style={styles.groupMeta}>
        {!!at && <Text style={[styles.groupTime, fresh && { color: tone, fontWeight: '800' }]} maxFontSizeMultiplier={1.3}>{hiTime(at)}</Text>}
        {c.muted ? <Ionicons name="notifications-off-outline" size={IconSize.sm} color={colors.muted} />
          : fresh ? <Text style={[styles.groupCount, { backgroundColor: tone }]} maxFontSizeMultiplier={1.3}>{c.unread > 99 ? '99+' : c.unread}</Text> : null}
      </View>
    </Tappable>
  );
}

/** The group's colour: the city's orange or World's green, the lighter one at night so text stays readable. */
export function groupTone(kind: 'city' | 'world', theme: string): string {
  const pair = kind === 'world' ? WORLD_CARD : CITY_CARD;
  return theme === 'dark' ? pair[0] : pair[1];
}

/** "kitty_3, maikaso and azu wrote" / "kitty_3 and 4 others wrote". */
export function writersLine(w: { list: { name: string }[]; total: number }, t: (k: string, o?: Record<string, unknown>) => string): string {
  const n = w.list.map(x => x.name);
  if (w.total > 3 || n.length === 0) return t('hiHub.wroteMany', { a: n[0] ?? '', count: Math.max(1, w.total - 1) });
  if (n.length === 1) return t('hiHub.wroteOne', { a: n[0] });
  if (n.length === 2) return t('hiHub.wroteTwo', { a: n[0], b: n[1] });
  return t('hiHub.wroteThree', { a: n[0], b: n[1], c: n[2] });
}

const WHITE = '#FFFFFF';
const makeStyles = (c: ThemeColors) => StyleSheet.create({
  scroll:     { marginHorizontal: -Gutter, flexGrow: 0 },
  row:        { paddingHorizontal: Gutter, gap: Space.sm, paddingTop: Space.xs, paddingBottom: Space.xs },
  person:     { width: 64, alignItems: 'center', gap: Space.xs },
  face:       { width: PERSON, height: PERSON },
  newFace:    { borderRadius: PERSON / 2, borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.primary, backgroundColor: c.bg2,
                alignItems: 'center', justifyContent: 'center' },
  name:       { ...Type.caption, fontSize: 12, fontWeight: '700', color: c.text, maxWidth: 64, textAlign: 'center' },
  // Newcomers first (2026-12-20).
  ncRow:      { paddingTop: Space.md },
  nc:         { width: 78, alignItems: 'center', gap: Space.xs },
  ncOpen:     { alignItems: 'center', gap: 2, width: 78 },
  ncRing:     { padding: 3, borderRadius: (PERSON + 11) / 2, borderWidth: 2.5, borderColor: c.gold },
  ncNewWrap:  { position: 'absolute', top: -9, left: 0, right: 0, alignItems: 'center' },
  ncNew:      { overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 1, borderRadius: 999, backgroundColor: c.gold,
                color: c.white, fontSize: 10, fontWeight: '800' },
  ncName:     { maxWidth: 78, marginTop: 2 },
  ncCity:     { ...Type.caption, fontSize: 11, color: c.muted, maxWidth: 78, textAlign: 'center' },
  hiBtn:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 3, minWidth: 56, height: 30, paddingHorizontal: Space.sm,
                borderRadius: 999, backgroundColor: c.primary },
  hiDone:     { backgroundColor: c.green },
  hiWave:     { fontSize: 12 },
  hiText:     { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.white },
  moreFace:   { borderRadius: PERSON / 2, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  moreN:      { ...Type.label, fontSize: 16, fontWeight: '800', color: c.primaryOnTint },
  bars:       { gap: Space.sm },
  bar:        { borderRadius: 18, paddingVertical: 10, paddingHorizontal: 12, flexDirection: 'row', alignItems: 'center', gap: 10 },
  barIcon:    { width: 34, height: 34, borderRadius: 17, backgroundColor: WHITE, alignItems: 'center', justifyContent: 'center' },
  barBody:    { flex: 1, minWidth: 0 },
  barTag:     { fontSize: 10.5, lineHeight: 14, fontWeight: '800', letterSpacing: 1.2, color: WHITE, textTransform: 'uppercase' },
  barText:    { fontSize: 14, lineHeight: 18, fontWeight: '800', color: WHITE },
  barBtn:     { minHeight: 36, borderRadius: 999, backgroundColor: WHITE, paddingHorizontal: 13, justifyContent: 'center' },
  barBtnText: { fontSize: 13, fontWeight: '800' },
  group:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingVertical: Space.sm, paddingHorizontal: Space.md,
                borderLeftWidth: 5 },
  groupNick:  { fontWeight: '800', color: c.text },
  groupText:  { color: c.muted },
  groupTextNew: { fontWeight: '700', color: c.text },
  people:     { ...Type.caption, fontSize: 12, color: c.muted },
  writers:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs, marginTop: 3, minWidth: 0 },
  faces:      { flexDirection: 'row' },
  faceRing:   { borderWidth: 2, borderRadius: 999 },
  faceOver:   { marginLeft: -9 },
  wrote:      { ...Type.caption, fontSize: 12.5, fontWeight: '700', color: c.text, flexShrink: 1 },
  groupMeta:  { alignItems: 'flex-end', gap: 5 },
  groupTime:  { ...Type.caption, fontSize: 12, color: c.muted },
  groupCount: { ...Type.caption, fontSize: 13, fontWeight: '800', color: WHITE, minWidth: 24, height: 24, lineHeight: 24, borderRadius: 12,
                textAlign: 'center', paddingHorizontal: 6, overflow: 'hidden' },
  line:       { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: c.line },
  groupIcon:  { width: 44, height: 44, borderRadius: 12, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  groupBody:  { flex: 1, minWidth: 0, gap: Space.xxs },
  groupHead:  { flexDirection: 'row', alignItems: 'center', gap: 6 },
  groupTitle: { ...Type.label, fontSize: 15, color: c.text, flexShrink: 1 },
  bold:       { fontWeight: '800' },
  groupPill:  { color: WHITE, fontSize: 10, lineHeight: 15, fontWeight: '800', borderRadius: Radius.control, paddingHorizontal: 7, overflow: 'hidden',
                textTransform: 'uppercase' },
  groupSub:   { ...Type.caption, color: c.text },
  subUnread:  { fontWeight: '700' },
  count:      { ...Type.caption, fontWeight: '800', color: c.bg, backgroundColor: c.red, minWidth: 20, textAlign: 'center',
                borderRadius: 10, paddingHorizontal: Space.xs, overflow: 'hidden' },
  dot:        { width: 10, height: 10, borderRadius: 5, backgroundColor: c.red },
});



