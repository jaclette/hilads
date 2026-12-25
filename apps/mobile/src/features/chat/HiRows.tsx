import { useCallback, useEffect, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { useApp } from '@/context/AppContext';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag } from '@/ui';
import { LinearGradient } from 'expo-linear-gradient';
import { INK } from '@/ui/joy';
import { CITY_CARD, WORLD_CARD } from '@/features/hi/HiQuestionCard';
import { fetchEventParticipants, toggleEventParticipation } from '@/api/events';
import { api } from '@/api/client';
import { track } from '@/services/analytics';
import type { EventParticipant, HiladsEvent, Message } from '@/types';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { Image } from 'expo-image';
import { countryToFlag } from '@/lib/countryFlag';
import { winnerDay } from '@/features/winner/WinnerCard';

/**
 * The Hi chat's own rows (docs/mockups/hilads_hi_chat_mockup.html): the question of the day
 * (a dashed card posted by Hilads, "Answer" replies to it), the "🎉 maxime created a plan"
 * line, the unread marker, the next plan in one row, and the scroll-to-latest button.
 */

/** The question of the day: answers count and an Answer button (a reply to it, composer focused). */
export function QuestionCard({ message, world, onAnswer }: { message: Message; world: boolean; onAnswer: () => void }) {
  // The same card as on Hi (critique fix 3): the city's warm ground or World's teal, the question in white, icons.
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('chat');
  const { city } = useApp();
  const answers = Number((message.payload as { answers?: number } | null)?.answers ?? 0);
  const count = answers > 0 ? t('hi.answers', { count: answers }) : t('hi.firstAnswer');
  return (
    <LinearGradient colors={[...(world ? WORLD_CARD : CITY_CARD)]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.question}
                    accessible accessibilityLabel={`${t('hi.question')}. ${message.content ?? ''}. ${count}`}>
      <View style={styles.questionPill}>
        {world || !city?.country ? <Ionicons name="globe-outline" size={14} color={INK} /> : <CityFlag country={city.country} size={14} />}
        <Text style={styles.questionKicker}>{t('hi.question')}</Text>
      </View>
      <Text style={styles.questionText}>{message.content}</Text>
      <View style={styles.questionRow}>
        <Ionicons name="chatbubbles-outline" size={16} color="#FFFFFF" />
        <Text style={styles.questionCount}>{count}</Text>
        <Pressable onPress={onAnswer} style={styles.answerBtn} accessibilityRole="button" accessibilityLabel={t('hi.answer')} hitSlop={6}>
          <Text style={styles.answerText}>{t('hi.answer')}</Text>
        </Pressable>
      </View>
    </LinearGradient>
  );
}

/** "🎉 maxime created a plan · Coffee at Cheo Leo, Sat 10:00", opening the plan. */
export function PlanLine({ message }: { message: Message }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('chat');
  const router = useRouter();
  const p = (message.payload ?? {}) as { eventId?: string; title?: string; startsAt?: number };
  const when = p.startsAt ? new Date(p.startsAt * 1000).toLocaleString(i18n.language, { weekday: 'short', hour: 'numeric', minute: '2-digit' }) : '';
  const text = t('hi.planCreated', { name: message.nickname, title: p.title ?? message.content ?? '', when });
  return (
    <Pressable style={styles.planLine} disabled={!p.eventId} accessibilityRole="button" accessibilityLabel={text}
               onPress={() => { if (p.eventId) { track('plan_opened', { source: 'hi_line' }); router.push({ pathname: '/event/[id]', params: { id: p.eventId } }); } }}>
      <Ionicons name="calendar-outline" size={15} style={styles.planLineText} />
      {/* A quiet event line (2026-12-02 critique): no fill, wraps at whole words (three lines at most at large text). */}
      <Text style={styles.planLineText} numberOfLines={3} maxFontSizeMultiplier={1.5}>{text}</Text>
    </Pressable>
  );
}

type WinnerNews = {
  kind?: 'win' | 'live'; user?: { id?: string; username?: string | null; displayName?: string | null };
  city?: string | null; country?: string | null; likes?: number; winDate?: string; targetDate?: string; date?: string;
  proofId?: string; thumbUrl?: string | null; textI18n?: Record<string, string>;
};

/** Hilads's World lines about the day's winner (2026-12-23, WinnerAnnounce): the win (photo, likes, the day they
 *  set) and, on that day, "Today's challenge is set by…" with a Today button. The name opens the profile. */
export function WinnerNewsLine({ message }: { message: Message }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('chat');
  const router = useRouter();
  const { colors } = useTheme();
  const p = (message.payload ?? {}) as WinnerNews;
  const name = p.user?.username || p.user?.displayName || '';
  const flag = countryToFlag(p.country);
  const place = [flag, p.city].filter(Boolean).join(' ') || '🌍';
  const lang = i18n.language;
  const weekday = (ymd?: string) => { try { return ymd ? new Date(`${ymd}T12:00:00Z`).toLocaleDateString(lang, { weekday: 'long', timeZone: 'UTC' }) : ''; } catch { return ymd ?? ''; } };
  const text = p.kind === 'live'
    ? t('hi.winnerLive', { name, place, text: p.textI18n?.[lang] ?? p.textI18n?.[lang.toLowerCase()] ?? p.textI18n?.en ?? '' })
    : t('hi.winnerWin', { name, place, count: Number(p.likes ?? 0), day: weekday(p.winDate), target: p.targetDate ? winnerDay(p.targetDate) : '' });
  const parts = text.split(/<name>(.*?)<\/name>/);
  const openProfile = () => { if (p.user?.id) { track('winner_news_profile', { kind: p.kind }); router.push({ pathname: '/user/[id]', params: { id: p.user.id } }); } };
  const plain = parts.join('');
  return (
    <View style={styles.winnerNews} testID={`winner-news-${p.kind}`}>
      {p.kind === 'win' && p.thumbUrl ? (
        <Pressable onPress={() => { track('winner_news_photo', {}); router.push(`/daily/photos?source=winner_news&proof=${encodeURIComponent(p.proofId ?? '')}` as never); }}
                   accessibilityRole="imagebutton" accessibilityLabel={plain} hitSlop={4}>
          <Image source={{ uri: p.thumbUrl }} style={styles.winnerNewsPhoto} contentFit="cover" />
        </Pressable>
      ) : (
        <View style={styles.winnerNewsIcon}><Ionicons name="trophy" size={18} color={colors.primaryOnTint} /></View>
      )}
      <View style={styles.winnerNewsBody}>
        <Text style={styles.winnerNewsText} maxFontSizeMultiplier={1.5}>
          {parts.map((s, i) => i % 2 === 1
            ? <Text key={i} style={styles.winnerNewsName} onPress={openProfile} accessibilityRole="link">{s}</Text>
            : s)}
        </Text>
        {p.kind === 'live' && (
          <Pressable style={styles.winnerNewsBtn} accessibilityRole="button" accessibilityLabel={t('hi.winnerToday')}
                     onPress={() => { track('winner_news_today', {}); router.navigate('/(tabs)/today' as never); }}>
            <CtaFill />
            <Text style={styles.winnerNewsBtnText}>{t('hi.winnerToday')}</Text>
          </Pressable>
        )}
      </View>
    </View>
  );
}

/** "New messages": where the unread ones start. */
export function UnreadMarker({ count }: { count: number }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('chat');
  return (
    <View style={styles.marker} accessibilityRole="header">
      <View style={styles.markerLine} />
      <Text style={styles.markerText}>{t('hi.unread', { count })}</Text>
      <View style={styles.markerLine} />
    </View>
  );
}

/** Back to the latest messages (shown once scrolled up), with the count of new ones. */
export function ScrollToLatest({ count, onPress }: { count: number; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('chat');
  return (
    <Pressable style={styles.latest} onPress={onPress} accessibilityRole="button"
               accessibilityLabel={count > 0 ? t('hi.newBelow', { count }) : t('hi.latest')} hitSlop={8}>
      <Ionicons name="arrow-down" size={IconSize.md} color={colors.text} />
      {count > 0 && <View style={styles.latestBadge}><Text style={styles.latestBadgeText}>{count > 9 ? '9+' : count}</Text></View>}
    </Pressable>
  );
}

/** The next plan in one row (stacked avatars, title, date, "22 going", Join) and "+N more" to the plans list. */
export function NextPlanRow({ channelId, guestId, nickname }: { channelId: string; guestId: string | null; nickname: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('chat');
  const router = useRouter();
  const [plans, setPlans] = useState<HiladsEvent[] | null>(null);
  const [people, setPeople] = useState<EventParticipant[]>([]);
  const [going, setGoing] = useState<{ count: number; isIn: boolean } | null>(null);
  const [busy, setBusy] = useState(false);
  const { account } = useApp();

  const load = useCallback(() => {
    // The city's plans of the next 7 days (not only today's).
    api.get<{ events: HiladsEvent[] }>(`/channels/${channelId}/events/upcoming`).then(r => r.events ?? []).then(evs => {
      const now = Date.now() / 1000;
      const next = evs.filter(e => (e.ends_at ?? e.starts_at + 3 * 3600) > now).sort((a, b) => a.starts_at - b.starts_at);
      setPlans(next);
      const first = next[0];
      if (first) {
        setGoing({ count: first.participant_count ?? 0, isIn: !!first.is_participating });
        fetchEventParticipants(first.id, guestId ?? undefined).then(r => { setPeople(r.participants.slice(0, 3)); setGoing({ count: r.count, isIn: !!r.isIn }); });
      }
    }).catch(() => setPlans([]));
  }, [channelId, guestId]);
  useEffect(() => { load(); }, [load]);

  const first = plans?.[0];
  if (!first) return null;
  const more = (plans?.length ?? 1) - 1;
  const when = new Date(first.starts_at * 1000).toLocaleString(i18n.language, { weekday: 'short', hour: 'numeric', minute: '2-digit' });
  const join = async () => {
    if (!guestId || busy) return;
    // Joining a plan needs an account: a guest gets the sign-up card, then comes back to the chat.
    if (!account) { router.push(`/auth-gate?reason=join_plan&returnTo=${encodeURIComponent('/channel')}` as never); return; }
    setBusy(true);
    try { const r = await toggleEventParticipation(first.id, guestId, nickname); setGoing(r); track('plan_opened', { source: 'hi_join' }); }
    catch { /* unchanged */ } finally { setBusy(false); }
  };
  return (
    <View style={styles.plan}>
      <Pressable style={styles.planMain} accessibilityRole="button" onPress={() => router.push({ pathname: '/event/[id]', params: { id: first.id } })}
                 accessibilityLabel={`${first.title}, ${when}${going && going.count > 0 ? `, ${t('hi.going', { count: going.count })}` : ''}`}>
        <View style={styles.stack}>
          {people.length > 0 ? people.map((p, i) => (
            <View key={p.id ?? i} style={[styles.stackItem, { marginLeft: i === 0 ? 0 : -10, zIndex: 3 - i }]}>
              <Avatar uri={p.thumbAvatarUrl ?? p.avatarUrl ?? null} name={p.displayName ?? ''} size={26} />
            </View>
          )) : <Ionicons name="calendar-outline" size={IconSize.md} color={styles.planMeta.color as string} />}
        </View>
        <View style={styles.planBody}>
          <Text style={styles.planTitle} numberOfLines={1}>{first.title}</Text>
          <Text style={styles.planMeta} numberOfLines={1}>
            {when}{going && going.count > 0 ? ` · ${t('hi.going', { count: going.count })}` : ''}
          </Text>
        </View>
      </Pressable>
      {more > 0 && (
        <Pressable onPress={() => router.navigate('/(tabs)/events' as never)} accessibilityRole="button" accessibilityLabel={t('hi.morePlans', { count: more })} hitSlop={6}>
          <Text style={styles.planMore}>+{more}</Text>
        </Pressable>
      )}
      <Pressable onPress={join} disabled={busy || !guestId} style={[styles.joinBtn, going?.isIn && styles.joinBtnOn]} accessibilityRole="button"
                 accessibilityState={{ selected: !!going?.isIn }} accessibilityLabel={going?.isIn ? t('hi.going', { count: going.count }) : t('hi.join')}>
        {!going?.isIn && <CtaFill />}
        <Text style={[styles.joinText, going?.isIn && styles.joinTextOn]}>{going?.isIn ? '✓' : t('hi.join')}</Text>
      </Pressable>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  question: { marginVertical: Space.sm, marginHorizontal: Space.xs, padding: Space.md, borderRadius: Radius.card, gap: Space.sm, overflow: 'hidden' },
  questionPill:  { flexDirection: 'row', alignItems: 'center', gap: Space.xs, alignSelf: 'flex-start', backgroundColor: '#FFFFFF', borderRadius: Radius.control, paddingHorizontal: Space.sm, paddingVertical: 2 },
  questionKicker: { ...Type.caption, fontSize: 13, fontWeight: '800', color: INK },
  questionText: { ...Type.label, fontSize: 18, lineHeight: 23, color: '#FFFFFF' },
  questionRow: { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  questionCount: { ...Type.caption, fontSize: 13, fontWeight: '700', color: '#FFFFFF', flex: 1 },
  answerBtn: { backgroundColor: '#FFFFFF', borderRadius: Radius.control, paddingHorizontal: Space.md, minHeight: 44, justifyContent: 'center' },
  answerText:    { ...Type.label, fontSize: 15, color: '#8A3A12' },
  winnerNews:      { flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm, marginHorizontal: Space.md, marginVertical: Space.xs, padding: Space.sm, borderRadius: Radius.card, backgroundColor: c.primaryTint, borderWidth: 1, borderColor: c.ticketLine },
  winnerNewsPhoto: { width: 56, height: 56, borderRadius: Radius.inner, backgroundColor: c.bg3 },
  winnerNewsIcon:  { width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center', backgroundColor: c.bg },
  winnerNewsBody:  { flex: 1, gap: Space.xs },
  winnerNewsText:  { ...Type.caption, fontSize: 14, lineHeight: 19, color: c.text },
  winnerNewsName:  { fontWeight: '800', color: c.primaryOnTint },
  winnerNewsBtn:   { ...ctaSurface(c), alignSelf: 'flex-start', borderBottomWidth: 2, borderRadius: Radius.control, paddingHorizontal: Space.md, minHeight: 36, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  winnerNewsBtnText: { ...Type.caption, fontWeight: '900', color: c.onCtaFill },
  planLine:      { alignSelf: 'center', maxWidth: '92%', paddingHorizontal: Space.md, paddingVertical: Space.xs, marginVertical: Space.xs, minHeight: 44, justifyContent: 'center', flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  planLineText:  { ...Type.caption, fontWeight: '600', color: c.muted, textAlign: 'center', flexShrink: 1 },
  marker:        { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginVertical: Space.sm, paddingHorizontal: Space.sm },
  markerLine:    { flex: 1, height: 1, backgroundColor: c.red },
  markerText:    { ...Type.caption, fontWeight: '800', color: c.red },
  latest:        { position: 'absolute', right: Space.md, bottom: Space.md, width: 44, height: 44, borderRadius: 22, backgroundColor: c.bg2,
                   borderWidth: 1, borderColor: c.line, alignItems: 'center', justifyContent: 'center', elevation: 3,
                   shadowColor: '#000', shadowOpacity: 0.12, shadowRadius: 6, shadowOffset: { width: 0, height: 2 } },
  latestBadge:   { position: 'absolute', top: -4, right: -4, minWidth: 20, height: 20, borderRadius: 10, backgroundColor: c.red, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 },
  latestBadgeText: { fontSize: 11, fontWeight: '800', color: c.white },
  plan:          { flexDirection: 'row', alignItems: 'center', gap: Space.sm, backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line,
                   paddingHorizontal: Space.md, paddingVertical: Space.sm, minHeight: 52 },
  planMain:      { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  stack:         { flexDirection: 'row', alignItems: 'center', minWidth: 26 },
  stackItem:     { borderWidth: 2, borderColor: c.bg2, borderRadius: 15 },
  planBody:      { flex: 1 },
  planTitle:     { ...Type.caption, fontWeight: '800', color: c.text },
  planMeta:      { ...Type.caption, color: c.muted },
  planMore:      { ...Type.caption, fontWeight: '800', color: c.primaryText },
  joinBtn:       { ...ctaSurface(c), borderBottomWidth: 2, borderRadius: Radius.control, paddingHorizontal: Space.md, minHeight: 36, minWidth: 56, alignItems: 'center', justifyContent: 'center' },
  joinBtnOn:     { backgroundColor: c.primaryTint, borderBottomWidth: 0, shadowOpacity: 0, elevation: 0 },
  joinText:      { ...Type.caption, fontWeight: '900', color: c.onCtaFill },
  joinTextOn:    { color: c.primaryOnTint },
});
