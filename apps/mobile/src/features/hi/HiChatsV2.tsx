import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, Type, Radius, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, FlagBadge, Tappable } from '@/ui';
import { tint } from '@/ui/joy';
import { shortCityName } from '@/i18n/cityName';
import type { HiChannel, HiRowPerson } from '@/api/hi';
import { CITY_CARD, WORLD_CARD, type QuestionAction } from './HiQuestionCard';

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

/** Today's questions: one compact bar per chat that has one (city first), the whole bar and its button do the same. */
export function QuestionBars({ channels, onOpen }: { channels: HiChannel[]; onOpen: (c: HiChannel, a: QuestionAction) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const withQ = channels.filter(c => !!c.question);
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
export function GroupRow({ c, first, onPress }: { c: HiChannel; first: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const world = c.kind === 'world';
  const tone = world ? WORLD_CARD[1] : CITY_CARD[1];
  const title = world ? t('hiHub.worldChat') : t('hiHub.cityChat', { city: shortCityName(c.name ?? '') });
  const people = t('hiHub.peopleCount', { count: c.members ?? 0 });
  // The latest message, or "Tap to join" when the chat is silent or I never opened it (older server: its line).
  const latest = c.latest !== undefined ? c.latest : (c.line?.kind === 'latest' ? { nickname: c.line.nickname, text: c.line.text, image: false } : null);
  const join = !latest || c.opened === false;
  const sub = join ? t('hiHub.tapToJoin') : `${latest!.nickname}: ${latest!.image ? t('hiHub.photo') : latest!.text}`;
  const unread = !c.muted && c.unread > 0;
  return (
    <Tappable style={[styles.group, { backgroundColor: world ? tint(WORLD_CARD[0], 0.14) : colors.primaryTint }, !first && styles.line]} onPress={onPress}
              accessibilityRole="button" testID={`hi-group-${c.kind}`}
              accessibilityLabel={[t('hiHub.groupA11y', { name: title }), people, sub,
                c.muted ? t('hiHub.muted') : c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : unread ? t('hiHub.newMessages') : null].filter(Boolean).join(', ')}>
      <View style={styles.groupIcon}>
        {world ? <Ionicons name="globe-outline" size={24} color={tone} /> : <CityFlag country={c.country} size={26} />}
      </View>
      <View style={styles.groupBody}>
        <View style={styles.groupHead}>
          <Text style={[styles.groupTitle, unread && styles.bold]} numberOfLines={1}>{title}</Text>
          <Text style={[styles.groupPill, { backgroundColor: tone }]} maxFontSizeMultiplier={1.2}>{t('hiHub.groupTag')}</Text>
        </View>
        <Text style={[styles.groupSub, unread && styles.subUnread]} numberOfLines={1}>{`${people} · ${sub}`}</Text>
      </View>
      {c.muted ? <Ionicons name="notifications-off-outline" size={IconSize.sm} color={colors.muted} />
        : c.mentions > 0 ? <Text style={styles.count} maxFontSizeMultiplier={1.3}>{c.mentions > 99 ? '99+' : c.mentions}</Text>
        : unread ? <View style={styles.dot} /> : null}
      <Ionicons name="chevron-forward" size={20} color={tone} />
    </Tappable>
  );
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
  bars:       { gap: Space.sm },
  bar:        { borderRadius: 18, paddingVertical: 10, paddingHorizontal: 12, flexDirection: 'row', alignItems: 'center', gap: 10 },
  barIcon:    { width: 34, height: 34, borderRadius: 17, backgroundColor: WHITE, alignItems: 'center', justifyContent: 'center' },
  barBody:    { flex: 1, minWidth: 0 },
  barTag:     { fontSize: 10.5, lineHeight: 14, fontWeight: '800', letterSpacing: 1.2, color: WHITE, textTransform: 'uppercase' },
  barText:    { fontSize: 14, lineHeight: 18, fontWeight: '800', color: WHITE },
  barBtn:     { minHeight: 36, borderRadius: 999, backgroundColor: WHITE, paddingHorizontal: 13, justifyContent: 'center' },
  barBtnText: { fontSize: 13, fontWeight: '800' },
  group:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingVertical: Space.sm, paddingHorizontal: Space.md },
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



