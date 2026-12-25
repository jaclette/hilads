import { useEffect, useMemo, useState, useSyncExternalStore } from 'react';
import { noteProfileSource } from '@/lib/profileSource';
import { ActivityIndicator, Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { shortCityName } from '@/i18n/cityName';
import { Avatar, CityFlag, Sheet, SheetScrollView, SheetTitle, Tappable } from '@/ui';
import { fetchDailyLikers, type DailyLikers } from '@/api/daily';
import { WaveButton } from '@/features/members/WaveButton';
import { setWaveStates } from '@/features/members/wave';
import { canAccessProfile } from '@/lib/profileAccess';
import { track } from '@/services/analytics';

/**
 * Who liked a photo (2026-12-21: every photo, mine or not; was my own only): the total at the top, then one row per
 * person, newest first: avatar, name, flag and city, "You" on my own like, and Wave on people I haven't waved at
 * (as Profile visitors). A row opens that player's profile. Opened with `openLikes` from any like count; mounted
 * once per layer like the comments sheet (root, and each photo viewer shown as a native modal).
 */
export type LikesSurface = 'viewer' | 'stories' | 'today' | 'hi_card' | 'tile' | 'ranks_row' | 'ranks_podium' | 'profile' | 'rivals' | 'notification';

type Open = { proofId: string; surface: LikesSurface; own: boolean };

let current: Open | null = null;
const hosts: number[] = [];
let hostSeq = 0;
const listeners = new Set<() => void>();
let version = 0;
const notify = () => { version++; listeners.forEach(l => l()); };
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };

// The likes card's photo (2026-12-25): its new likers lead the list, marked new, while the viewer it opened is up.
let newLikers: { proofId: string; ids: Set<string> } | null = null;
export function setNewLikers(proofId: string | null, ids: string[] = []): void {
  newLikers = proofId && ids.length ? { proofId, ids: new Set(ids) } : null;
}
/** New likers first (each group keeps its newest-first order). Pure; exported for tests. */
export function newFirst<T extends { id: string }>(items: T[], ids: Set<string> | null): T[] {
  if (!ids || ids.size === 0) return items;
  return [...items.filter(v => ids.has(v.id)), ...items.filter(v => !ids.has(v.id))];
}

/** Open the list of who liked `proofId` (a count of 0 never calls it). */
export function openLikes(proofId: string, surface: LikesSurface, own = false) {
  Haptics.selectionAsync().catch(() => {});
  current = { proofId, surface, own };
  notify();
}

export function closeLikes() {
  current = null;
  notify();
}

/** True while the likes sheet is open (a story viewer pauses). */
export function useLikesOpen(): boolean {
  useSyncExternalStore(subscribe, () => version);
  return current !== null;
}

/** Mount once per layer that can open the likes list (the root, and each native-modal photo viewer). */
export function LikesHost() {
  const id = useMemo(() => ++hostSeq, []);
  useEffect(() => {
    hosts.push(id);
    notify();
    return () => {
      // The layer showing the sheet goes away: the sheet goes with it, never left over the screen underneath.
      const top = hosts[hosts.length - 1] === id;
      hosts.splice(hosts.indexOf(id), 1);
      if (top) current = null;
      notify();
    };
  }, [id]);
  useSyncExternalStore(subscribe, () => version);
  const mine = current !== null && hosts[hosts.length - 1] === id;
  return <LikesSheet open={mine ? current : null} />;
}

function LikesSheet({ open }: { open: Open | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const [data, setData] = useState<DailyLikers | null>(null);
  const [failed, setFailed] = useState(false);
  const proofId = open?.proofId ?? null;
  const fresh = proofId && newLikers?.proofId === proofId ? newLikers.ids : null;
  const tMisc = useTranslation('misc').t;

  useEffect(() => {
    if (!open) return;
    let live = true;
    setData(null);
    setFailed(false);
    fetchDailyLikers(open.proofId, account ? null : identity?.guestId ?? null)
      .then(d => {
        if (!live) return;
        setWaveStates(Object.fromEntries(d.items.filter(v => !v.isMe).map(v => [v.id, v.wave])));
        setData(d);
        track('likes_list_opened', { surface: open.surface, own: open.own, count: d.total });
      })
      .catch(() => { if (live) setFailed(true); });
    return () => { live = false; };
  }, [proofId]); // eslint-disable-line react-hooks/exhaustive-deps

  const openUser = (userId: string, name: string) => {
    const surface = open?.surface;
    closeLikes();
    track('likes_list_profile_opened', { surface, own: !!open?.own });
    noteProfileSource('likes');
    setTimeout(() => {
      if (!canAccessProfile(account)) router.push('/auth-gate?reason=view_profile' as never);
      else router.push({ pathname: '/user/[id]', params: { id: userId, name } } as never);
    }, 250);
  };

  return (
    <Sheet visible={!!open} onClose={closeLikes} closeLabel={t('back')} style={styles.sheet}>
      <SheetTitle>{data ? t('a11y.likes', { count: data.total }) : t('vote.votersTitle')}</SheetTitle>
      {failed ? <Text style={styles.empty}>{t('errors.generic')}</Text>
        : data === null ? <ActivityIndicator color={colors.primary} style={styles.loading} />
        : data.items.length === 0 ? <Text style={styles.empty}>{t('vote.likersEmpty')}</Text>
        : (
          <SheetScrollView style={styles.list} testID="voters-list">
            {newFirst(data.items, fresh).map(v => {
              const name = v.username || v.displayName || '';
              const city = v.city ? shortCityName(v.city) : null;
              // Wave on people I haven't waved at (none, or they waved first); never on me, never for a guest.
              const wave = !!account && !v.isMe && (v.wave === 'none' || v.wave === 'received');
              return (
                <View key={v.id} style={styles.row}>
                  <Tappable style={styles.open} onPress={() => openUser(v.id, name)} accessibilityRole="button"
                            accessibilityLabel={[name, v.isMe ? t('vote.likedYou') : null, fresh?.has(v.id) ? tMisc('friendsToday.new') : null, city].filter(Boolean).join(', ')} testID="voter-row">
                    <Avatar uri={v.photoUrl} name={name} size={40} />
                    <View style={styles.text}>
                      <View style={styles.nameLine}>
                        <Text style={styles.name} numberOfLines={1}>{name}</Text>
                        {v.isMe && <Text style={styles.you} maxFontSizeMultiplier={1.2}>{t('vote.likedYou')}</Text>}
                        {!!fresh?.has(v.id) && <Text style={styles.fresh} maxFontSizeMultiplier={1.2} testID="voter-new">{tMisc('friendsToday.new')}</Text>}
                      </View>
                      {(!!city || !!v.country) && (
                        <View style={styles.cityLine}>
                          <CityFlag country={v.country} size={14} />
                          {!!city && <Text style={styles.city} numberOfLines={1}>{city}</Text>}
                        </View>
                      )}
                    </View>
                  </Tappable>
                  {wave && (
                    <WaveButton user={{ id: v.id, displayName: name }} initial={v.wave} source="likes" testID="voter-wave"
                                onSent={() => track('likes_list_wave', { surface: open?.surface, own: !!open?.own })} />
                  )}
                </View>
              );
            })}
          </SheetScrollView>
        )}
    </Sheet>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  sheet:    { maxHeight: '75%' },
  list:     { flexGrow: 0 },
  loading:  { marginVertical: Space.xl },
  empty:    { fontSize: FontSizes.sm, color: c.muted, marginVertical: Space.md },
  row:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 56, borderBottomWidth: 1, borderBottomColor: c.line },
  open:     { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 56 },
  text:     { flex: 1, minWidth: 0, gap: 2 },
  nameLine: { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  name:     { fontSize: FontSizes.sm, fontWeight: '700', color: c.text, flexShrink: 1 },
  you:      { ...Type.caption, overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 1, borderRadius: 999,
              backgroundColor: c.primaryTint, color: c.primaryOnTint, fontSize: 11, fontWeight: '800' },
  fresh:    { ...Type.caption, overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 1, borderRadius: 999,
              backgroundColor: c.primary, color: c.onPrimary, fontSize: 11, fontWeight: '800' },
  cityLine: { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  city:     { fontSize: FontSizes.xs, color: c.muted, flexShrink: 1 },
});
