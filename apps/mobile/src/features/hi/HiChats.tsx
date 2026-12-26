import { useEffect, useRef, useState } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, IconSize, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useScope } from '@/context/ScopeContext';
import { Avatar, Button, Tappable } from '@/ui';
import { MemberRow } from '@/features/members/MemberRow';
import { WaveButton } from '@/features/members/WaveButton';
import { useWavedKey } from '@/features/members/wave';
import { track } from '@/services/analytics';
import type { HiChannel, HiDm, HiHub, HiNearbyPlan, HiNewcomer, HiPlan, HiRowPerson, HiWave } from '@/api/hi';
import i18n from '@/i18n';
import { hiTime, planWhen, repeatWhen } from './time';
import { INK } from '@/ui/joy';
import type { QuestionAction } from './HiQuestionCard';
import { GroupRow, NewcomersRow, PeopleRow, QuestionBars, groupTone } from './HiChatsV2';
import { HiReplyCard } from './HiReplyCard';
import { shortCityName } from '@/i18n/cityName';
import { canAccessProfile } from '@/lib/profileAccess';
import { peopleCount } from './counts';

/**
 * Hi › Chats (docs/mockups/hilads_hi_hub_mockup.html): who's around (→ People), the two channels
 * pinned (my city, World), the plans I joined (else plans near me), my private chats with the
 * waves I got. Never empty: a new member sees people here now to wave at. Every count and name is
 * real data (GET /hi).
 */
export function HiChats({ hub, onPeople, onPeopleWorld, onSeeNewcomers, onJoinPlan, guestGate, onNeedAccount }: {
  hub: HiHub;
  onPeople: () => void;
  /** "+N new": People › World (its Just landed list). */
  onPeopleWorld?: () => void;
  /** Newcomers first: "+k See all" → People › New (my city when the first ones are there). */
  onSeeNewcomers?: (scope: 'city' | 'world') => void;
  /** Guests: a person or New in the bubbles row asks for an account (the existing sign-up card). */
  onNeedAccount: (reason: 'send_dm' | 'wave') => void;
  onJoinPlan: (p: HiNearbyPlan) => void;
  /** Guests: what stands in place of private messages (the sign-up card). */
  guestGate?: React.ReactNode;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const router = useRouter();
  const { account, city } = useApp();
  const myCityId = city?.channelId ?? null;
  const { setScope } = useScope();
  const p = hub.people;

  // entry (2026-12-19, Chats v2): where the tap came from: 'pinned_row' (the group rows), 'bar' (a question bar).
  const openChannel = (c: HiChannel) => {
    setScope(c.kind);
    track(c.kind === 'world' ? 'hi_world_opened' : 'hi_city_opened', { source: 'hi', entry: 'pinned_row', unread: c.unread, mentions: c.mentions });
    track('hi_group_row_tapped', { scope: c.kind, unread: !c.muted && c.unread > 0, count: c.muted ? 0 : c.unread });
    router.push({ pathname: '/channel', params: { scope: c.kind } } as never);
  };
  // The question card (2026-12-01): the chat at today's question; Answer also starts the reply (keyboard up).
  const openQuestion = (c: HiChannel, action: QuestionAction) => {
    setScope(c.kind);
    track('hi_question_answer_tap', { scope: c.kind, state: action, entry: 'bar' });
    const q = c.question;
    // The new question format: Answer (and See answers once answered) opens the question screen.
    if (q?.kind && (action === 'answer' || action === 'see_answers')) {
      router.push({ pathname: '/hi-question', params: { cityId: String(c.kind === 'city' ? c.channelId : myCityId ?? '').replace(/^city_/, ''), entry: 'hi_bar' } } as never);
      return;
    }
    router.push((q && action !== 'open_chat'
      ? { pathname: '/channel', params: action === 'answer' ? { scope: c.kind, question: q.id, answer: '1' } : { scope: c.kind, question: q.id } }
      : { pathname: '/channel', params: { scope: c.kind } }) as never);
  };
  const openPlan = (id: string) => { track('plan_opened', { source: 'hi' }); router.push({ pathname: '/event/[id]', params: { id } } as never); };
  const openDm = (d: HiDm) => { track('dm_opened', { source: 'hi' }); router.push({ pathname: '/dm/[id]', params: { id: d.userId, name: d.name } } as never); };
  const convs: Conv[] = [
    ...hub.plans.map(plan => ({ kind: 'plan' as const, at: plan.last?.at ?? 0, plan })),
    ...hub.dms.map(dm => ({ kind: 'dm' as const, at: dm.last?.at ?? 0, dm })),
    ...hub.waves.map(wave => ({ kind: 'wave' as const, at: wave.at, wave })),
  ].sort((a, b) => b.at - a.at);
  const noConvs = !!account && convs.length === 0;
  // Say hi to someone (Chats v2): the server's row; an older server: my DMs, then its bubbles and new players.
  const rowPeople: HiRowPerson[] = p.row ?? (() => {
    const seen = new Set<string>(account ? [account.id] : []);
    const out: HiRowPerson[] = [];
    const add = (x: HiRowPerson) => { if (!seen.has(x.id) && out.length < 12) { seen.add(x.id); out.push(x); } };
    hub.dms.forEach(d => add({ id: d.userId, name: d.name, photoUrl: d.photoUrl, country: null, dm: true }));
    (p.bubbles?.list ?? []).forEach(b => add({ id: b.id, name: b.name, photoUrl: b.photoUrl, country: b.country ?? null, dm: false }));
    (p.bubbles?.fresh ?? []).forEach(f => add({ id: f.id, name: f.name, photoUrl: f.photoUrl, country: f.country, dm: false }));
    return out;
  })();
  const openPerson = (b: HiRowPerson) => {
    track('hi_bubble_tap', { type: 'person', dm: b.dm });
    if (!account) { onNeedAccount('send_dm'); return; }
    router.push({ pathname: '/dm/[id]', params: { id: b.id, name: b.name ?? '' } } as never);
  };
  const onNew = () => { track('hi_bubble_tap', { type: 'new' }); if (!account) { onNeedAccount('send_dm'); return; } onPeople(); };
  // Newcomers first: the server's list, and the ones I welcomed during this visit kept in place (with "Done") until I
  // leave Hi, even when the list reloads.
  const [kept, setKept] = useState<HiNewcomer[]>([]);
  const fromServer = p.newcomers?.list ?? [];
  const missing = fromServer.filter(n => !kept.some(k => k.id === n.id));
  if (missing.length > 0) setKept([...kept, ...missing]);
  const serverIds = new Set(fromServer.map(n => n.id));
  const wavedKey = useWavedKey(kept.map(k => k.id));
  const welcomedHere = new Set(wavedKey ? wavedKey.split(',') : []);
  const newcomers = kept.filter(n => serverIds.has(n.id) || welcomedHere.has(n.id)).slice(0, 8);
  // The server's total still counts the ones welcomed since its last answer (they are in its list): not those.
  const serverTotal = p.newcomers?.total ?? 0;
  const newcomersLeft = Math.max(0, serverTotal - newcomers.filter(n => welcomedHere.has(n.id) && serverIds.has(n.id)).length);
  const newcomersMore = Math.max(0, serverTotal - newcomers.filter(n => serverIds.has(n.id)).length);
  const openNewcomer = (n: HiNewcomer) => {
    track('hi_bubble_tap', { type: 'newcomer' });
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push({ pathname: '/user/[id]', params: { id: n.id, name: n.name ?? '' } } as never);
  };
  // City first, then World, always pinned on top of Conversations; a group with new messages first (2026-12-26).
  const fresh = (c: HiChannel) => !c.muted && c.unread > 0;
  const byKind = [...hub.channels].sort((a, b) => (a.kind === 'city' ? 0 : 1) - (b.kind === 'city' ? 0 : 1));
  const groups = [...byKind].sort((a, b) => (fresh(a) ? 0 : 1) - (fresh(b) ? 0 : 1));
  // Hi shown with unread groups (2026-12-26): which, and how many, once per visit.
  const unreadShown = useRef(false);
  useEffect(() => {
    const on = hub.channels.filter(fresh);
    if (unreadShown.current || on.length === 0) return;
    unreadShown.current = true;
    track('hi_unread_groups_shown', { groups: on.map(c => c.kind).join(','), city: on.find(c => c.kind === 'city')?.unread ?? 0,
                                      world: on.find(c => c.kind === 'world')?.unread ?? 0 });
  }, [hub.channels]); // eslint-disable-line react-hooks/exhaustive-deps
  // Someone replied to me or mentioned me (2026-12-26): the card, and where its buttons go.
  const card = hub.replyCard ?? null;
  const cardChannel = card ? hub.channels.find(c => c.kind === card.scope) ?? null : null;
  const cardChat = card ? (card.scope === 'world' ? t('hiHub.worldChat') : t('hiHub.cityChat', { city: shortCityName(cardChannel?.name ?? '') })) : '';
  const cardReply = () => {
    if (!card) return;
    track('hi_reply_card_reply', { kind: card.kind, scope: card.scope });
    setScope(card.scope);
    router.push({ pathname: '/channel', params: { scope: card.scope, question: card.id, answer: '1', from: 'reply_card' } } as never);
  };
  const cardOpen = () => {
    if (!card) return;
    track('hi_reply_card_open', { kind: card.kind, scope: card.scope });
    setScope(card.scope);
    router.push({ pathname: '/channel', params: { scope: card.scope, message: card.id } } as never);
  };
  const cardMore = () => {
    if (!card) return;
    track('hi_reply_card_more', { more: card.more });
    router.push('/notifications' as never);
  };

  return (
    <View style={styles.stack}>
      {/* 1. Newcomers first (2026-12-20): "Just landed · n new" while some wait for a hello; else Say hi to someone
          (New chat, then people only, 2026-12-19). */}
      {newcomers.length > 0 ? (
        <>
          <Section title={newcomersLeft > 0 ? t('hiHub.justLandedNew', { count: newcomersLeft, n: peopleCount(newcomersLeft) }) : i18n.t('members:landed.title')} />
          <NewcomersRow people={newcomers} more={newcomersMore} onNew={onNew}
                        onSeeAll={() => { track('hi_newcomers_see_all', { total: serverTotal }); onSeeNewcomers?.(newcomers[0]?.mine ? 'city' : 'world'); }}
                        onProfile={openNewcomer} />
        </>
      ) : (
        <>
          <Section title={t('hiHub.sayHi')} />
          <PeopleRow people={rowPeople} onPerson={openPerson} onNew={onNew} />
        </>
      )}

      {/* 2. Today's questions, stacked: my city, then World (no carousel). */}
      <QuestionBars channels={groups} onOpen={openQuestion} />

      {/* Someone replied to me or mentioned me: one card, the newest (2026-12-26). */}
      {card && <HiReplyCard key={card.id} card={card} chatName={cardChat} cityCountry={cardChannel?.country ?? null}
                            onReply={cardReply} onOpen={cardOpen} onMore={cardMore} />}

      {/* 3. Conversations: the two group chats pinned, then plans, private chats and waves, latest first. */}
      <Section title={t('hiHub.conversations')} />
      <View style={styles.card} testID="hi-conversations">
        {groups.map((c, i) => <GroupRow key={c.id} c={c} first={i === 0} onPress={() => openChannel(c)} />)}
        {convs.map(c => c.kind === 'plan'
          ? <PlanRow key={`p${c.plan.channelId}`} plan={c.plan} first={false} onPress={() => openPlan(c.plan.channelId)} />
          : c.kind === 'dm'
            ? <DmRow key={`d${c.dm.conversationId}`} dm={c.dm} first={false} onPress={() => openDm(c.dm)} />
            : (
              <View key={`w${c.wave.userId}`} style={[styles.row, styles.rowLine]}>
                <Tappable onPress={() => router.push({ pathname: '/user/[id]', params: { id: c.wave.userId, name: c.wave.name } } as never)} accessibilityRole="button" accessibilityLabel={c.wave.name}>
                  <Avatar uri={c.wave.photoUrl} name={c.wave.name} size={44} />
                </Tappable>
                <View style={styles.rowBody}>
                  <Text style={[styles.rowTitle, styles.bold]} numberOfLines={1}>{c.wave.name}</Text>
                  <Text style={styles.rowSub} numberOfLines={2}>{t('hiHub.wavedAtYou')}</Text>
                </View>
                <WaveButton user={{ id: c.wave.userId, displayName: c.wave.name }} initial="received" source="members" testID="hi-wave-back" />
              </View>
            ))}
      </View>

      {/* Plans near me, when I joined none. */}
      {hub.plans.length === 0 && hub.nearby.length > 0 && (
        <>
          <Section title={t('hiHub.plansNear')} />
          <View style={styles.card}>
            {hub.nearby.map((pl, i) => (
              <Tappable key={pl.channelId} style={[styles.row, i > 0 && styles.rowLine]} onPress={() => openPlan(pl.channelId)} accessibilityRole="button"
                        accessibilityLabel={`${pl.title}, ${pl.repeat ? repeatWhen(pl.repeat, pl.startsAt) : planWhen(pl.startsAt)}, ${t('hiHub.going', { count: pl.going })}`}>
                {pl.repeat ? <RepeatTile /> : <DateTile at={pl.startsAt} />}
                <View style={styles.rowBody}>
                  <Text style={styles.rowTitle} numberOfLines={2}>{pl.title}</Text>
                  <Text style={styles.rowSub} numberOfLines={2}>{[pl.repeat ? repeatWhen(pl.repeat, pl.startsAt) : planWhen(pl.startsAt), t('hiHub.going', { count: pl.going }), pl.place].filter(Boolean).join(' · ')}</Text>
                </View>
                <Button size="sm" label={t('hiHub.join')} onPress={() => onJoinPlan(pl)} maxFontSizeMultiplier={1.3} />
              </Tappable>
            ))}
          </View>
        </>
      )}

      {/* A guest: the sign-up card for private messages. A member with nothing yet: people here now to wave at. */}
      {guestGate ?? (noConvs ? <NewUser hub={hub} /> : null)}
    </View>
  );
}

function Section({ title }: { title: string }) {
  const styles = useThemedStyles(makeStyles);
  return <Text style={styles.section} accessibilityRole="header">{title}</Text>;
}

type Conv = { kind: 'plan'; at: number; plan: HiPlan } | { kind: 'dm'; at: number; dm: HiDm } | { kind: 'wave'; at: number; wave: HiWave };

/** A plan: its date tile (the next time it happens), its name, the Plan tag before the last message. */
function PlanRow({ plan, first, onPress }: { plan: HiPlan; first: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const unread = plan.unread > 0 && !plan.muted;
  const when = plan.nextAt ?? plan.startsAt;
  // A recurring plan (2026-12-02): "Every day · 6:00 PM" under its name and a repeat tile; the date tile is for one-off plans.
  const rule = plan.repeat ? repeatWhen(plan.repeat, when) : null;
  const last = plan.last ? `${plan.last.nickname}: ${plan.last.image ? t('hiHub.photo') : plan.last.content}` : t('hiHub.noMessage');
  return (
    <Tappable style={[styles.row, !first && styles.rowLine]} onPress={onPress} accessibilityRole="button" testID="hi-plan-row"
              accessibilityLabel={[t('hiHub.planTag'), plan.title, rule ?? planWhen(when), last, unread ? t('hiHub.unreadA11y', { count: plan.unread }) : null].filter(Boolean).join(', ')}>
      {rule ? <RepeatTile /> : <DateTile at={when} />}
      <View style={styles.rowBody}>
        <Text style={[styles.rowTitle, unread && styles.bold]} numberOfLines={2}>{plan.title}</Text>
        {rule && <Text style={styles.rowSub} numberOfLines={2}>{rule}</Text>}
        <View style={styles.planLine}>
          <Text style={styles.planTag} maxFontSizeMultiplier={1.3}>{t('hiHub.planTag')}</Text>
          <Text style={[styles.rowSub, styles.flexText, unread && styles.subUnread]} numberOfLines={1}>{last}</Text>
        </View>
      </View>
      <Meta at={plan.last?.at ?? null} unread={plan.muted ? 0 : plan.unread} muted={plan.muted} />
    </Tappable>
  );
}

/** A recurring plan's tile: the repeat icon (a date would read as a one-off). */
function RepeatTile() {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={styles.tile} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <View style={[styles.tileBody, styles.tileFull]}><Ionicons name="repeat" size={IconSize.md} style={styles.tileIcon} /></View>
    </View>
  );
}

/** Weekday on a tangerine band, the day number under it: the next time a plan happens. */
function DateTile({ at }: { at: number | null | undefined }) {
  const styles = useThemedStyles(makeStyles);
  if (!at) {
    return <View style={styles.tile}><View style={styles.tileBody}><Ionicons name="calendar-outline" size={IconSize.md} style={styles.tileIcon} /></View></View>;
  }
  const d = new Date(at * 1000);
  return (
    <View style={styles.tile} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Text style={styles.tileDay} numberOfLines={1} maxFontSizeMultiplier={1.2}>{d.toLocaleDateString(i18n.language, { weekday: 'short' }).replace('.', '')}</Text>
      <View style={styles.tileBody}><Text style={styles.tileNum} maxFontSizeMultiplier={1.2}>{d.getDate()}</Text></View>
    </View>
  );
}

function DmRow({ dm, first, onPress }: { dm: HiDm; first: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const last = dm.last ? (dm.last.mine ? t('hiHub.you', { text: dm.last.content }) : dm.last.content) : t('hiHub.noMessage');
  return (
    <Tappable style={[styles.row, !first && styles.rowLine]} onPress={onPress} accessibilityRole="button"
              accessibilityLabel={[dm.name, dm.online ? t('hiHub.online') : null, last, dm.unread > 0 && !dm.muted ? t('hiHub.unreadA11y', { count: dm.unread }) : null].filter(Boolean).join(', ')}>
      <View>
        <Avatar uri={dm.photoUrl} name={dm.name} size={44} />
        {dm.online && <View style={styles.online} />}
      </View>
      <View style={styles.rowBody}>
        <View style={styles.dmTitleLine}>
          <Text style={[styles.rowTitle, styles.dmTitle, dm.unread > 0 && !dm.muted && styles.bold]} numberOfLines={1}>{dm.name}</Text>
          {!!dm.tag && <Text style={styles.dmTag} numberOfLines={1} maxFontSizeMultiplier={1.3}>{dm.tag}</Text>}
        </View>
        <Text style={[styles.rowSub, dm.unread > 0 && !dm.muted && styles.subUnread]} numberOfLines={1}>{last}</Text>
      </View>
      <Meta at={dm.last?.at ?? null} unread={dm.muted ? 0 : dm.unread} muted={dm.muted} tone />
    </Tappable>
  );
}

function Meta({ at, unread, muted, tone }: { at: number | null; unread: number; muted: boolean; tone?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme } = useTheme();
  // A private chat with unread messages (2026-12-26): its time and count in the app's colour, as the group rows.
  const accent = tone && unread > 0 ? groupTone('city', theme) : null;
  return (
    <View style={styles.meta}>
      {!!at && <Text style={[styles.time, accent ? { color: accent, fontWeight: '800' } : null]} maxFontSizeMultiplier={1.3}>{hiTime(at)}</Text>}
      {muted ? <Ionicons name="notifications-off-outline" size={IconSize.sm} color={colors.muted} />
        : unread > 0 ? <Text style={[styles.count, accent ? { backgroundColor: accent } : null]} maxFontSizeMultiplier={1.3}>{unread > 99 ? '99+' : unread}</Text> : null}
    </View>
  );
}

/** A member with no conversation yet: never an empty screen, people here now to wave at. */
function NewUser({ hub }: { hub: HiHub }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const router = useRouter();
  const people = hub.people.suggest ?? [];
  return (
    <View style={styles.card}>
      <View style={styles.empty}>
        <Text style={styles.rowTitle}>{t('hiHub.emptyTitle')}</Text>
        <Text style={styles.rowSub}>{people.length ? t('hiHub.emptyBody') : t('hiHub.emptyBodyNobody')}</Text>
      </View>
      {people.map(m => (
        <View key={m.id} style={styles.suggest}>
          <MemberRow member={m} source="here_now" onPress={u => router.push({ pathname: '/user/[id]', params: { id: u.id, name: u.displayName } } as never)} />
        </View>
      ))}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  stack:       { gap: Space.sm },
  section:     { ...Type.label, color: c.muted, marginTop: Space.md, marginBottom: Space.xxs },
  card:        { borderRadius: Radius.card, backgroundColor: c.bg2, ...Elevation(c, 'rest'), overflow: 'hidden' },
  row:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingVertical: Space.sm, paddingHorizontal: Space.md },
  rowLine:     { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: c.line },
  rowBody:     { flex: 1, minWidth: 0, gap: Space.xxs },
  rowTitle:    { ...Type.label, fontSize: 15, color: c.text },
  dmTitleLine: { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minWidth: 0 },
  dmTitle:     { flexShrink: 1 },
  dmTag:       { fontSize: 11, fontWeight: '700', color: c.primaryOnTint, backgroundColor: c.primaryTint, borderRadius: 999, paddingHorizontal: 7, paddingVertical: 1, overflow: 'hidden' },
  bold:        { fontWeight: '800' },
  rowSub:      { ...Type.caption, color: c.muted },
  subUnread:   { color: c.text, fontWeight: '700' },
  flexText:    { flex: 1, minWidth: 0 },
  planLine:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  planTag:     { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.onSelected, backgroundColor: c.selected, borderRadius: Radius.control,
                 paddingHorizontal: Space.sm, overflow: 'hidden' },
  tile:        { width: 48, borderRadius: 14, overflow: 'hidden', backgroundColor: c.selected },
  tileDay:     { ...Type.caption, fontSize: 13, lineHeight: 18, fontWeight: '800', textAlign: 'center', color: INK, backgroundColor: c.cta, textTransform: 'uppercase' },
  tileBody:    { height: 30, alignItems: 'center', justifyContent: 'center' },
  tileNum:     { fontSize: 19, lineHeight: 24, fontWeight: '800', color: c.onSelected },
  tileIcon:    { color: c.onSelected },
  tileFull:    { height: 48 },
  online:      { position: 'absolute', right: 0, bottom: 0, width: 13, height: 13, borderRadius: 7, backgroundColor: c.green, borderWidth: 2.5, borderColor: c.bg2 },
  meta:        { alignItems: 'flex-end', gap: Space.xs, minWidth: 40 },
  time:        { ...Type.caption, color: c.muted },
  count:       { ...Type.caption, fontWeight: '800', color: c.bg, backgroundColor: c.red, minWidth: 20, textAlign: 'center',
                 borderRadius: 10, paddingHorizontal: Space.xs, overflow: 'hidden' },
  empty:       { padding: Space.md, gap: Space.xs },
  suggest:     { paddingHorizontal: Space.sm, paddingBottom: Space.sm },
});
