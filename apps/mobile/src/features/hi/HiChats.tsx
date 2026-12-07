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
import { track } from '@/services/analytics';
import type { HiChannel, HiDm, HiHub, HiNearbyPlan, HiPlan, HiWave } from '@/api/hi';
import i18n from '@/i18n';
import { hiTime, planWhen, repeatWhen } from './time';
import { INK } from '@/ui/joy';
import { HiBubbles } from './HiBubbles';
import { markNewOpened, useOpenedNew } from './openedNew';
import { HiQuestionCard, type QuestionAction } from './HiQuestionCard';

/**
 * Hi › Chats (docs/mockups/hilads_hi_hub_mockup.html): who's around (→ People), the two channels
 * pinned (my city, World), the plans I joined (else plans near me), my private chats with the
 * waves I got. Never empty: a new member sees people here now to wave at. Every count and name is
 * real data (GET /hi).
 */
export function HiChats({ hub, onPeople, onPeopleWorld, onJoinPlan, guestGate, onNeedAccount }: {
  hub: HiHub;
  onPeople: () => void;
  /** "+N new": People › World (its Just landed list). */
  onPeopleWorld?: () => void;
  /** Guests: a person or New in the bubbles row asks for an account (the existing sign-up card). */
  onNeedAccount: (reason: 'send_dm' | 'wave') => void;
  onJoinPlan: (p: HiNearbyPlan) => void;
  /** Guests: what stands in place of private messages (the sign-up card). */
  guestGate?: React.ReactNode;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const router = useRouter();
  const { account } = useApp();
  const { setScope } = useScope();
  const p = hub.people;

  const openChannel = (c: HiChannel) => {
    setScope(c.kind);
    track(c.kind === 'world' ? 'hi_world_opened' : 'hi_city_opened', { source: 'hi', unread: c.unread, mentions: c.mentions });
    router.push({ pathname: '/channel', params: { scope: c.kind } } as never);
  };
  // The question card (2026-12-01): the chat at today's question; Answer also starts the reply (keyboard up).
  const openQuestion = (c: HiChannel, action: QuestionAction) => {
    setScope(c.kind);
    track('hi_question_answer_tap', { scope: c.kind, state: action });
    const q = c.question;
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
  // The bubbles row (2026-12-07): here now as before, then the new players from every city (the server's order: my city
  // first, newest first), the ones I opened on this phone or welcomed after the others, without NEW; 8 at most, then "+N new".
  // An older server (no 'fresh'): its own list, unchanged.
  const opened = useOpenedNew();
  const freshAll = p.bubbles?.fresh;
  const rowHere = freshAll ? (p.bubbles?.list ?? []).filter(b => b.here) : p.bubbles?.list ?? [];
  const hereIds = new Set(rowHere.map(b => b.id));
  const ordered = (freshAll ?? []).filter(f => !hereIds.has(f.id)).map(f => ({ ...f, seen: f.welcomed || !!opened[f.id] }));
  const rowFreshAll = [...ordered.filter(f => !f.seen), ...ordered.filter(f => f.seen)];
  const cap = p.bubbles?.freshMax ?? 8;
  const rowFresh = freshAll ? rowFreshAll.slice(0, cap) : undefined;
  const freshTotal = Math.max(p.bubbles?.freshTotal ?? 0, rowFreshAll.length);
  const freshMore = freshAll ? Math.max(0, freshTotal - (rowFresh?.length ?? 0) - (freshAll.length - ordered.length)) : 0;
  // Something waits for me in Conversations: the question card shrinks so it shows (critique fix 1).
  const waiting = convs.some(c => c.kind === 'wave' || (c.kind === 'plan' ? c.plan.unread > 0 && !c.plan.muted : c.dm.unread > 0 && !c.dm.muted));

  return (
    <View style={styles.stack}>
      {/* 1. The bubbles: New, my city, World, people here now and just landed (2026-12-01). */}
      <HiBubbles channels={hub.channels} people={rowHere} more={p.bubbles?.fresh ? false : p.bubbles?.more ?? false}
                 fresh={rowFresh} freshMore={freshMore}
                 onMoreNew={() => { track('hi_bubble_tap', { type: 'more_new', count: freshMore }); (onPeopleWorld ?? onPeople)(); }}
                 onNew={() => { track('hi_bubble_tap', { type: 'new' }); if (!account) { onNeedAccount('send_dm'); return; } onPeople(); }}
                 onChannel={c => { track('hi_bubble_tap', { type: c.kind }); openChannel(c); }}
                 onPerson={b => {
                   track('hi_bubble_tap', { type: 'person', here: b.here });
                   if (!account) { onNeedAccount('wave'); return; }
                   if (!b.here && p.bubbles?.fresh) markNewOpened(b.id);
                   router.push({ pathname: '/user/[id]', params: { id: b.id, name: b.name ?? '' } } as never);
                 }}
                 onSeeAll={() => { track('hi_bubble_tap', { type: 'see_all' }); onPeople(); }} />

      {/* 2. The channels, pinned: my city, World. */}
      {/* 2. The question of the day: my city, World, swiped sideways. */}
      <HiQuestionCard channels={hub.channels} onOpen={openQuestion} waiting={waiting} />

      {/* 3. One list (2026-12-01): the plans I joined, my private chats and the waves I got, latest activity first. */}
      {convs.length > 0 && (
        <>
          <Section title={t('hiHub.conversations')} />
          <View style={styles.card} testID="hi-conversations">
            {convs.map((c, i) => c.kind === 'plan'
              ? <PlanRow key={`p${c.plan.channelId}`} plan={c.plan} first={i === 0} onPress={() => openPlan(c.plan.channelId)} />
              : c.kind === 'dm'
                ? <DmRow key={`d${c.dm.conversationId}`} dm={c.dm} first={i === 0} onPress={() => openDm(c.dm)} />
                : (
                  <View key={`w${c.wave.userId}`} style={[styles.row, i > 0 && styles.rowLine]}>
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
        </>
      )}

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
      {guestGate ?? (noConvs ? (<><Section title={t('hiHub.conversations')} /><NewUser hub={hub} /></>) : null)}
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
        <Text style={[styles.rowTitle, dm.unread > 0 && !dm.muted && styles.bold]} numberOfLines={1}>{dm.name}</Text>
        <Text style={[styles.rowSub, dm.unread > 0 && !dm.muted && styles.subUnread]} numberOfLines={1}>{last}</Text>
      </View>
      <Meta at={dm.last?.at ?? null} unread={dm.muted ? 0 : dm.unread} muted={dm.muted} />
    </Tappable>
  );
}

function Meta({ at, unread, muted }: { at: number | null; unread: number; muted: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  return (
    <View style={styles.meta}>
      {!!at && <Text style={styles.time} maxFontSizeMultiplier={1.3}>{hiTime(at)}</Text>}
      {muted ? <Ionicons name="notifications-off-outline" size={IconSize.sm} color={colors.muted} />
        : unread > 0 ? <Text style={styles.count} maxFontSizeMultiplier={1.3}>{unread > 99 ? '99+' : unread}</Text> : null}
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
