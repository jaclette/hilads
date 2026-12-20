import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Alert, FlatList, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Gutter, Radius, Space, Type, Border, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Avatar, Button, CityFlag, EmptyState, Screen, ScreenHeader, Tappable } from '@/ui';
import { fetchProfileVisitors, savePrivacy, type ProfileVisitor } from '@/api/members';
import { WaveButton } from '@/features/members/WaveButton';
import { setWaveStates } from '@/features/members/wave';
import { relativeTime } from '@/features/notifications/NotifRow';
import { shortCityName } from '@/i18n/cityName';
import { canAccessProfile } from '@/lib/profileAccess';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';

/**
 * Profile visitors (owner, 2026-12-20, docs/mockups/profile-visitors.html): who checked my profile in the last 30 days,
 * one row per person (their latest visit), by period: Today · Earlier this week · Earlier. Wave (or Message when we
 * already talk); the rest of the row opens the profile. Opened from every "checked your profile" notification and
 * from the Passport's "{n} profile visitors this week". GET /me/profile-visitors, a page at a time.
 */
type Row = { kind: 'head'; key: string; title: string } | { kind: 'visitor'; key: string; v: ProfileVisitor };

export default function ProfileVisitorsScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('members');
  const router = useRouter();
  const { account, setAccount } = useApp();
  const { source } = useLocalSearchParams<{ source?: string }>();
  const [items, setItems] = useState<ProfileVisitor[] | null>(null);
  const [week, setWeek] = useState(0);
  const [hidden, setHidden] = useState(false);
  const [next, setNext] = useState<number | null>(null);
  const [failed, setFailed] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const loadingMore = useRef(false);
  const list = useRef<FlatList<Row>>(null);

  useEffect(() => { track('profile_visitors_opened', { source: source === 'profile_row' ? 'profile_row' : 'notification' }); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const load = useCallback(async () => {
    setFailed(false);
    try {
      const r = await fetchProfileVisitors(0);
      setWaveStates(Object.fromEntries(r.items.map(v => [v.id, v.wave])));
      setItems(r.items); setWeek(r.week ?? 0); setHidden(r.hidden); setNext(r.nextOffset);
      list.current?.scrollToOffset({ offset: 0, animated: false });
    } catch { setFailed(true); setItems(i => i ?? []); }
  }, []);
  useEffect(() => { load(); }, [load]);

  const more = async () => {
    if (next === null || loadingMore.current) return;
    loadingMore.current = true;
    try {
      const r = await fetchProfileVisitors(next);
      setWaveStates(Object.fromEntries(r.items.map(v => [v.id, v.wave])));
      setItems(prev => [...(prev ?? []), ...r.items.filter(v => !(prev ?? []).some(p => p.id === v.id))]);
      setNext(r.nextOffset);
    } catch { /* the end of the list stays */ }
    loadingMore.current = false;
  };

  // Today (since my midnight), earlier this week (7 days), earlier (30 days); empty sections hidden.
  const rows = useMemo<Row[]>(() => {
    const midnight = new Date(); midnight.setHours(0, 0, 0, 0);
    const todayFrom = midnight.getTime() / 1000;
    const weekFrom = Date.now() / 1000 - 7 * 86400;
    const parts: [string, ProfileVisitor[]][] = [
      ['today', (items ?? []).filter(v => v.viewedAt >= todayFrom)],
      ['week', (items ?? []).filter(v => v.viewedAt < todayFrom && v.viewedAt >= weekFrom)],
      ['earlier', (items ?? []).filter(v => v.viewedAt < weekFrom)],
    ];
    return parts.flatMap(([k, vs]) => vs.length === 0 ? [] : [
      { kind: 'head' as const, key: `h-${k}`, title: t(`visitors.section.${k}`, { count: vs.length }) },
      ...vs.map(v => ({ kind: 'visitor' as const, key: v.id, v })),
    ]);
  }, [items, t]);

  const turnOn = () => {
    if (!account) return;
    const prev = account;
    setAccount({ ...account, showProfileViews: true });
    track('privacy_profile_views_changed', { on: true, source: 'visitors_screen' });
    savePrivacy({ showProfileViews: true }).then(() => { setItems(null); load(); })
      .catch(() => { setAccount(prev); Alert.alert(t('hub.saveFailed', { ns: 'me' })); });
  };

  const open = (v: ProfileVisitor) => {
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push({ pathname: '/user/[id]', params: { id: v.id, name: v.displayName } } as never);
  };

  const header = !hidden && (items?.length ?? 0) > 0 ? (
    <View style={styles.summary} accessible accessibilityLabel={t('visitors.summaryA11y', { count: week })}>
      <View style={styles.summaryIcon}><Ionicons name="eye-outline" size={22} color={colors.primaryOnTint} /></View>
      <Text style={styles.summaryN} maxFontSizeMultiplier={1.3}>{week}</Text>
      <Text style={styles.summaryText} maxFontSizeMultiplier={1.3}>{t('visitors.summary', { count: week })}</Text>
    </View>
  ) : undefined;

  return (
    <Screen>
      <ScreenHeader title={t('visitors.title')} testID="profile-visitors" />
      {items === null ? (
        <View style={styles.center}><ActivityIndicator color={colors.primary} /></View>
      ) : hidden ? (
        <EmptyState icon="eye-off-outline" title={t('visitors.hiddenTitle')} body={t('visitors.hiddenBody')}
                    action={<Button label={t('visitors.turnOn')} onPress={turnOn} testID="visitors-turn-on" />} />
      ) : failed && items.length === 0 ? (
        <EmptyState icon="cloud-offline-outline" title={t('errorTitle')} body={t('errorBody')}
                    action={<Button variant="secondary" label={t('retry')} onPress={load} />} />
      ) : items.length === 0 ? (
        <EmptyState icon="eye-outline" body={t('visitors.empty')}
                    action={<Button label={t('visitors.emptyCta')} onPress={() => router.navigate('/(tabs)/today' as never)} testID="visitors-today" />} />
      ) : (
        <FlatList
          ref={list}
          data={rows}
          keyExtractor={r => r.key}
          ListHeaderComponent={header}
          contentContainerStyle={styles.list}
          onEndReached={more}
          onEndReachedThreshold={0.6}
          refreshControl={<RefreshControl refreshing={refreshing} tintColor={colors.primary}
                                          onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
          renderItem={({ item }) => item.kind === 'head'
            ? <Text style={styles.section} accessibilityRole="header">{item.title}</Text>
            : <VisitorRow v={item.v} onOpen={open} onMessage={() => router.push({ pathname: '/dm/[id]', params: { id: item.v.id, name: item.v.displayName } } as never)} />}
        />
      )}
    </Screen>
  );
}

function VisitorRow({ v, onOpen, onMessage }: { v: ProfileVisitor; onOpen: (v: ProfileVisitor) => void; onMessage: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('members');
  const city = v.cityName ? shortCityName(v.cityName) : null;
  const when = relativeTime(String(v.viewedAt));
  return (
    <View style={styles.row}>
      <Tappable style={styles.open} onPress={() => onOpen(v)} accessibilityRole="button"
                accessibilityLabel={[v.displayName, v.isNew ? t('newTag') : null, city, when].filter(Boolean).join(', ')} testID="visitor-row">
        <Avatar uri={v.photo ? thumbUrl(v.photo) : null} name={v.displayName} size={48} fallback="color" />
        <View style={styles.body}>
          <View style={styles.nameLine}>
            <Text style={styles.name} numberOfLines={1}>{v.displayName}</Text>
            {v.isNew && <Text style={styles.newPill} maxFontSizeMultiplier={1.2}>{t('newTag')}</Text>}
          </View>
          <View style={styles.subLine}>
            {!!v.country && <CityFlag country={v.country} size={14} />}
            <Text style={styles.sub} numberOfLines={1}>{[city, when].filter(Boolean).join(' · ')}</Text>
          </View>
        </View>
      </Tappable>
      {/* We already talk: Message; else the wave and its state (Waved, Wave back…). */}
      {v.dm && (v.wave === 'none' || v.wave === 'sent')
        ? <Button size="sm" variant="secondary" label={t('wave.message')} onPress={onMessage} />
        : <WaveButton user={{ id: v.id, displayName: v.displayName }} initial={v.wave} source="profile" testID="visitor-wave"
                      onSent={() => track('profile_visitors_wave', { new: v.isNew })} />}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  center:      { flex: 1, alignItems: 'center', justifyContent: 'center' },
  list:        { paddingHorizontal: Gutter, paddingBottom: Space.xxl },
  summary:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.lg, marginTop: Space.sm,
                 borderRadius: Radius.card, borderWidth: Border, borderColor: c.ticketLine ?? c.line, backgroundColor: c.primaryTint },
  summaryIcon: { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center', backgroundColor: c.bg2 },
  summaryN:    { ...Type.title, fontSize: 28, fontWeight: '800', color: c.primaryOnTint },
  summaryText: { ...Type.body, fontWeight: '700', color: c.primaryOnTint, flex: 1 },
  section:     { ...Type.label, fontSize: 15, fontWeight: '800', color: c.muted, marginTop: Space.lg, marginBottom: Space.sm },
  row:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingVertical: Space.sm },
  open:        { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 56 },
  body:        { flex: 1, minWidth: 0, gap: 2 },
  nameLine:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  name:        { ...Type.label, fontSize: 16, fontWeight: '800', color: c.text, flexShrink: 1 },
  newPill:     { overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 1, borderRadius: 999, backgroundColor: c.gold,
                 color: c.white, fontSize: 10, fontWeight: '800' },
  subLine:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  sub:         { ...Type.caption, color: c.muted, flexShrink: 1 },
});
