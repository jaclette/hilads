import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, IconSize, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useScope } from '@/context/ScopeContext';
import { Avatar, Button, CityFlag, Tappable } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { StackedFaces } from '@/features/members/StackedFaces';
import { MemberRow } from '@/features/members/MemberRow';
import { WaveButton } from '@/features/members/WaveButton';
import { track } from '@/services/analytics';
import type { HiChannel, HiDm, HiHub, HiNearbyPlan, HiPlan } from '@/api/hi';
import { hiTime, planWhen } from './time';

/**
 * Hi › Chats (docs/mockups/hilads_hi_hub_mockup.html): who's around (→ People), the two channels
 * pinned (my city, World), the plans I joined (else plans near me), my private chats with the
 * waves I got. Never empty: a new member sees people here now to wave at. Every count and name is
 * real data (GET /hi).
 */
export function HiChats({ hub, onPeople, onJoinPlan, guestGate }: {
  hub: HiHub;
  onPeople: () => void;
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
    router.push('/channel' as never);
  };
  const openPlan = (id: string) => { track('plan_opened', { source: 'hi' }); router.push({ pathname: '/event/[id]', params: { id } } as never); };
  const openDm = (d: HiDm) => { track('dm_opened', { source: 'hi' }); router.push({ pathname: '/dm/[id]', params: { id: d.userId, name: d.name } } as never); };
  const noDms = account && hub.dms.length === 0 && hub.waves.length === 0;

  return (
    <View style={styles.stack}>
      {/* 1. Who's around → People. Hidden when nobody is here and nobody is new. */}
      {(p.here > 0 || p.new > 0) && (
        <Tappable style={styles.peopleRow} onPress={onPeople} accessibilityRole="button"
                  accessibilityLabel={[p.here > 0 ? t('hereCount', { ns: 'members', count: p.here }) : null, p.new > 0 ? t('hiHub.newCount', { count: p.new }) : null].filter(Boolean).join(', ')}
                  testID="hi-people-row">
          <StackedFaces faces={p.avatars.map(a => ({ photo: a.photoUrl, name: a.name ?? '' }))} size={26} />
          <Text style={styles.peopleText} numberOfLines={2}>
            {[p.here > 0 ? t('hereCount', { ns: 'members', count: p.here }) : null, p.new > 0 ? t('hiHub.newCount', { count: p.new }) : null].filter(Boolean).join(' · ')}
          </Text>
          <Text style={styles.link} maxFontSizeMultiplier={1.3}>{t('hiHub.people')}</Text>
          <Ionicons name="chevron-forward" size={IconSize.sm} style={styles.linkIcon} />
        </Tappable>
      )}

      {/* 2. The channels, pinned: my city, World. */}
      <Section title={t('hiHub.channels')} />
      {hub.channels.map(c => <ChannelCard key={c.id} c={c} onPress={() => openChannel(c)} />)}

      {/* 3. Plans I joined, else plans near me. */}
      {hub.plans.length > 0 ? (
        <>
          <Section title={t('hiHub.plans')} />
          <View style={styles.card}>
            {hub.plans.map((pl, i) => <PlanRow key={pl.channelId} plan={pl} first={i === 0} onPress={() => openPlan(pl.channelId)} />)}
          </View>
        </>
      ) : hub.nearby.length > 0 ? (
        <>
          <Section title={t('hiHub.plansNear')} />
          <View style={styles.card}>
            {hub.nearby.map((pl, i) => (
              <Tappable key={pl.channelId} style={[styles.row, i > 0 && styles.rowLine]} onPress={() => openPlan(pl.channelId)} accessibilityRole="button"
                        accessibilityLabel={`${pl.title}, ${planWhen(pl.startsAt)}, ${t('hiHub.going', { count: pl.going })}`}>
                <View style={styles.planIcon}><Ionicons name="calendar-outline" size={IconSize.md} style={styles.planIconGlyph} /></View>
                <View style={styles.rowBody}>
                  <Text style={styles.rowTitle} numberOfLines={2}>{[pl.title, planWhen(pl.startsAt)].filter(Boolean).join(' · ')}</Text>
                  <Text style={styles.rowSub} numberOfLines={2}>{[t('hiHub.going', { count: pl.going }), pl.place].filter(Boolean).join(' · ')}</Text>
                </View>
                <Button size="sm" label={t('hiHub.join')} onPress={() => onJoinPlan(pl)} maxFontSizeMultiplier={1.3} />
              </Tappable>
            ))}
          </View>
        </>
      ) : null}

      {/* 4. Private messages (members) or what a guest sees instead. */}
      <Section title={t('hiHub.dms')} />
      {guestGate ?? (noDms ? (
        <NewUser hub={hub} />
      ) : (
        <View style={styles.card}>
          {hub.waves.map((w, i) => (
            <View key={`w${w.userId}`} style={[styles.row, i > 0 && styles.rowLine]}>
              <Tappable onPress={() => router.push({ pathname: '/user/[id]', params: { id: w.userId, name: w.name } } as never)} accessibilityRole="button" accessibilityLabel={w.name}>
                <Avatar uri={w.photoUrl} name={w.name} size={44} />
              </Tappable>
              <View style={styles.rowBody}>
                <Text style={styles.rowTitle} numberOfLines={1}>{w.name}</Text>
                <Text style={styles.rowSub} numberOfLines={1}>{t('hiHub.wavedAtYou')}</Text>
              </View>
              <WaveButton user={{ id: w.userId, displayName: w.name }} initial="received" source="members" testID="hi-wave-back" />
            </View>
          ))}
          {hub.dms.map((d, i) => <DmRow key={d.conversationId} dm={d} first={i === 0 && hub.waves.length === 0} onPress={() => openDm(d)} />)}
        </View>
      ))}
    </View>
  );
}

function Section({ title }: { title: string }) {
  const styles = useThemedStyles(makeStyles);
  return <Text style={styles.section} accessibilityRole="header">{title}</Text>;
}

/** A pinned channel: the city (flag) or World (globe), who's here, the question of the day or the latest line, its unread marker. */
function ChannelCard({ c, onPress }: { c: HiChannel; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const name = c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '');
  const marker = c.muted ? null : c.mentions > 0 ? t('hiHub.mentions', { count: c.mentions }) : null;
  const a11y = [name, t('hereCount', { ns: 'members', count: c.here }),
    c.line ? (c.line.kind === 'question' ? `${t('hiHub.question')}: ${c.line.text}` : `${c.line.nickname}: ${c.line.text}`) : null,
    c.muted ? t('hiHub.muted') : c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : c.unread > 0 ? t('hiHub.newMessages') : null,
  ].filter(Boolean).join(', ');
  return (
    <Tappable style={[styles.card, styles.channel]} onPress={onPress} accessibilityRole="button" accessibilityLabel={a11y} testID={`hi-channel-${c.kind}`}>
      <View style={styles.channelTop}>
        {c.kind === 'world'
          ? <Ionicons name="globe-outline" size={IconSize.md} color={colors.text} />
          : <CityFlag country={c.country} size={18} />}
        <Text style={styles.channelName} numberOfLines={1}>{name}</Text>
        {c.muted && <Ionicons name="notifications-off-outline" size={IconSize.sm} color={colors.muted} />}
        <View style={styles.spacer} />
        {marker ? <Text style={styles.mention} maxFontSizeMultiplier={1.3}>{marker}</Text> : !c.muted && c.unread > 0 ? <View style={styles.dot} /> : null}
      </View>
      <View style={styles.hereLine}>
        {c.here > 0 && <View style={styles.liveDot} />}
        <Text style={styles.rowSub}>{t('hereCount', { ns: 'members', count: c.here })}</Text>
      </View>
      {c.line && (
        <View style={styles.lineBox}>
          <Text style={styles.lineLabel}>{c.line.kind === 'question' ? t('hiHub.question') : t('hiHub.latest')}</Text>
          <Text style={styles.lineText} numberOfLines={2}>
            {c.line.kind === 'latest' ? `${c.line.nickname}: ${c.line.text}` : c.line.text}
          </Text>
        </View>
      )}
    </Tappable>
  );
}

function PlanRow({ plan, first, onPress }: { plan: HiPlan; first: boolean; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const last = plan.last ? `${plan.last.nickname}: ${plan.last.image ? t('hiHub.photo') : plan.last.content}` : t('hiHub.noMessage');
  const title = [plan.title, planWhen(plan.startsAt)].filter(Boolean).join(' · ');
  return (
    <Tappable style={[styles.row, !first && styles.rowLine]} onPress={onPress} accessibilityRole="button"
              accessibilityLabel={[title, last, plan.unread > 0 && !plan.muted ? t('hiHub.unreadA11y', { count: plan.unread }) : null].filter(Boolean).join(', ')}>
      <View style={styles.planIcon}><Ionicons name="calendar-outline" size={IconSize.md} style={styles.planIconGlyph} /></View>
      <View style={styles.rowBody}>
        <Text style={[styles.rowTitle, plan.unread > 0 && !plan.muted && styles.bold]} numberOfLines={2}>{title}</Text>
        <Text style={styles.rowSub} numberOfLines={1}>{last}</Text>
      </View>
      <Meta at={plan.last?.at ?? null} unread={plan.muted ? 0 : plan.unread} muted={plan.muted} />
    </Tappable>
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
        <Text style={styles.rowSub} numberOfLines={1}>{last}</Text>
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
  peopleRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 52, paddingHorizontal: Space.md, borderRadius: Radius.card,
                 backgroundColor: c.bg2, ...Elevation(c, 'rest') },
  peopleText:  { ...Type.body, fontWeight: '700', color: c.text, flex: 1 },
  link:        { ...Type.caption, fontWeight: '800', color: c.primaryText },
  linkIcon:    { color: c.primaryText },
  card:        { borderRadius: Radius.card, backgroundColor: c.bg2, ...Elevation(c, 'rest'), overflow: 'hidden' },
  channel:     { padding: Space.md, gap: Space.xs },
  channelTop:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  channelName: { ...Type.label, fontSize: 16, color: c.text, flexShrink: 1 },
  spacer:      { flex: 1 },
  mention:     { ...Type.caption, fontWeight: '800', color: c.onPrimary, backgroundColor: c.primary, borderRadius: Radius.control,
                 paddingHorizontal: Space.sm, overflow: 'hidden' },
  dot:         { width: 10, height: 10, borderRadius: 5, backgroundColor: c.red },
  hereLine:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  liveDot:     { width: 8, height: 8, borderRadius: 4, backgroundColor: c.green },
  lineBox:     { marginTop: Space.xs, padding: Space.sm, borderRadius: Radius.control, backgroundColor: c.bg3, gap: Space.xxs },
  lineLabel:   { ...Type.caption, fontWeight: '800', color: c.primaryText },
  lineText:    { ...Type.body, color: c.text },
  row:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 64, paddingVertical: Space.sm, paddingHorizontal: Space.md },
  rowLine:     { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: c.line },
  rowBody:     { flex: 1, minWidth: 0, gap: Space.xxs },
  rowTitle:    { ...Type.label, fontSize: 15, color: c.text },
  bold:        { fontWeight: '800' },
  rowSub:      { ...Type.caption, color: c.muted },
  planIcon:    { width: 44, height: 44, borderRadius: Radius.control, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  planIconGlyph: { color: c.primaryOnTint },
  online:      { position: 'absolute', right: 0, bottom: 0, width: 13, height: 13, borderRadius: 7, backgroundColor: c.green, borderWidth: 2.5, borderColor: c.bg2 },
  meta:        { alignItems: 'flex-end', gap: Space.xs, minWidth: 40 },
  time:        { ...Type.caption, color: c.muted },
  count:       { ...Type.caption, fontWeight: '800', color: c.bg, backgroundColor: c.red, minWidth: 20, textAlign: 'center',
                 borderRadius: 10, paddingHorizontal: Space.xs, overflow: 'hidden' },
  empty:       { padding: Space.md, gap: Space.xs },
  suggest:     { paddingHorizontal: Space.sm, paddingBottom: Space.sm },
});
