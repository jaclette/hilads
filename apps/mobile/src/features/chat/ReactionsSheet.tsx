import { useEffect, useMemo, useState, useSyncExternalStore } from 'react';
import { ActivityIndicator, Pressable, Text, View, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Border, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { shortCityName } from '@/i18n/cityName';
import { Avatar, CityFlag, Sheet, SheetScrollView, SheetTitle, Tappable } from '@/ui';
import { fetchReactors, type Reactors } from '@/api/reactions';
import { canAccessProfile } from '@/lib/profileAccess';
import { noteProfileSource } from '@/lib/profileSource';
import { track } from '@/services/analytics';

/**
 * Who reacted to a chat message (owner, 2026-12-23), the same sheet as who liked a photo (DailyVotersSheet): "N
 * reactions", a summary line (❤️ 4 · 😂 2: tap one to filter, again for everyone), then one row per person, newest
 * first: avatar, name, flag and city, and at the right every emoji they used. A row opens the profile (guests have
 * none). Opened by a long press on a reaction pill, the heart under a question-of-the-day answer, or "See reactions"
 * in the message menu.
 */
export type ReactionsPlace = 'world' | 'city' | 'hi_answer' | 'dm' | 'chat' | 'photo';
// kind 'photo' (2026-12-26): a Daily photo's 🔥 😍 😂, messageId = the photo's id.
type Open = { kind: 'chat' | 'dm' | 'photo'; messageId: string; place: ReactionsPlace; from: 'pill' | 'menu' | 'heart' };
let hostSeq = 0;
const hosts: number[] = [];

let current: Open | null = null;
let version = 0;
const listeners = new Set<() => void>();
const notify = () => { version++; listeners.forEach(l => l()); };
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };

export function openReactions(o: Open) {
  Haptics.selectionAsync().catch(() => {});
  current = o;
  notify();
}
export function closeReactions() { current = null; notify(); }

/** Mounted once, at the root. */
/** Mount once per layer that can open it (the root, and each native-modal photo viewer): the top one shows it. */
export function ReactionsHost() {
  const id = useMemo(() => ++hostSeq, []);
  useEffect(() => {
    hosts.push(id);
    notify();
    return () => {
      const top = hosts[hosts.length - 1] === id;
      hosts.splice(hosts.indexOf(id), 1);
      if (top) current = null;
      notify();
    };
  }, [id]);
  useSyncExternalStore(subscribe, () => version);
  return <ReactionsSheet open={current !== null && hosts[hosts.length - 1] === id ? current : null} />;
}

function ReactionsSheet({ open }: { open: Open | null }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('chat');
  const router = useRouter();
  const { account, identity } = useApp();
  const [data, setData] = useState<Reactors | null>(null);
  const [failed, setFailed] = useState(false);
  const [filter, setFilter] = useState<string | null>(null);
  const key = open ? `${open.kind}:${open.messageId}` : null;

  useEffect(() => {
    if (!open) return;
    let live = true;
    setData(null); setFailed(false); setFilter(null);
    fetchReactors(open.kind, open.messageId, account ? null : identity?.guestId ?? null)
      .then(d => {
        if (!live) return;
        setData(d);
        track('reactions_list_opened', { place: open.place, from: open.from, message_id: open.messageId, count: d.total });
      })
      .catch(() => { if (live) setFailed(true); });
    return () => { live = false; };
  }, [key]); // eslint-disable-line react-hooks/exhaustive-deps

  const rows = useMemo(() => (data?.items ?? []).filter(r => !filter || r.emojis.includes(filter)), [data, filter]);

  const openUser = (id: string, name: string) => {
    const o = open;
    closeReactions();
    track('reactions_list_profile_opened', { place: o?.place, message_id: o?.messageId });
    noteProfileSource('reactions');
    setTimeout(() => {
      if (!canAccessProfile(account)) router.push('/auth-gate?reason=view_profile' as never);
      else router.push({ pathname: '/user/[id]', params: { id, name } } as never);
    }, 250);
  };

  return (
    <Sheet visible={!!open} onClose={closeReactions} closeLabel={t('reactions.close')} style={styles.sheet}>
      <SheetTitle>{data ? t('reactions.title', { count: data.total }) : t('reactions.loading')}</SheetTitle>
      {data && data.summary.length > 0 && (
        <View style={styles.summary} accessibilityRole="tablist">
          {data.summary.map(s => {
            const on = filter === s.emoji;
            return (
              <Pressable key={s.emoji} onPress={() => setFilter(on ? null : s.emoji)} style={[styles.chip, on && styles.chipOn]} hitSlop={6}
                         accessibilityRole="tab" accessibilityState={{ selected: on }} accessibilityLabel={`${s.emoji} ${s.count}`}>
                <Text style={styles.chipEmoji}>{s.emoji}</Text>
                <Text style={[styles.chipCount, on && styles.chipCountOn]}>{s.count}</Text>
              </Pressable>
            );
          })}
        </View>
      )}
      {failed ? <Text style={styles.empty}>{t('reactions.error')}</Text>
        : data === null ? <ActivityIndicator color={colors.primary} style={styles.loading} />
        : rows.length === 0 ? <Text style={styles.empty}>{t('reactions.empty')}</Text>
        : (
          <SheetScrollView style={styles.list} testID="reactions-list">
            {rows.map((r, i) => {
              const name = r.username || r.displayName || t('reactions.guest');
              const city = r.city ? shortCityName(r.city) : null;
              const body = (
                <>
                  <Avatar uri={r.photoUrl ?? undefined} name={name} size={40} />
                  <View style={styles.text}>
                    <View style={styles.nameLine}>
                      <Text style={styles.name} numberOfLines={1}>{name}</Text>
                      {r.isMe && <Text style={styles.you} maxFontSizeMultiplier={1.2}>{t('reactions.you')}</Text>}
                    </View>
                    {(!!city || !!r.country) && (
                      <View style={styles.cityLine}>
                        <CityFlag country={r.country} size={14} />
                        {!!city && <Text style={styles.city} numberOfLines={1}>{city}</Text>}
                      </View>
                    )}
                  </View>
                  <Text style={styles.emojis} accessibilityLabel={r.emojis.join(' ')}>{r.emojis.join(' ')}</Text>
                </>
              );
              return r.id ? (
                <Tappable key={r.id} style={styles.row} onPress={() => openUser(r.id!, name)} accessibilityRole="button"
                          accessibilityLabel={[name, city, r.emojis.join(' ')].filter(Boolean).join(', ')} testID="reactor-row">{body}</Tappable>
              ) : (
                <View key={`g${i}`} style={styles.row} accessible accessibilityLabel={[name, r.emojis.join(' ')].join(', ')}>{body}</View>
              );
            })}
          </SheetScrollView>
        )}
    </Sheet>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  sheet:      { maxHeight: '75%' },
  list:       { flexGrow: 0 },
  loading:    { marginVertical: Space.xl },
  empty:      { fontSize: FontSizes.sm, color: c.muted, marginVertical: Space.md },
  summary:    { flexDirection: 'row', flexWrap: 'wrap', gap: Space.xs, marginBottom: Space.sm },
  chip:       { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 36, paddingHorizontal: Space.md, borderRadius: Radius.full,
                borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  chipOn:     { backgroundColor: c.primaryTint, borderColor: c.primary },
  chipEmoji:  { fontSize: 15 },
  chipCount:  { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
  chipCountOn:{ color: c.primaryOnTint },
  row:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 56, borderBottomWidth: 1, borderBottomColor: c.line },
  text:       { flex: 1, minWidth: 0, gap: 2 },
  nameLine:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  name:       { fontSize: FontSizes.sm, fontWeight: '700', color: c.text, flexShrink: 1 },
  you:        { overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 1, borderRadius: 999,
                backgroundColor: c.primaryTint, color: c.primaryOnTint, fontSize: 11, fontWeight: '800' },
  cityLine:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  city:       { fontSize: FontSizes.xs, color: c.muted, flexShrink: 1 },
  emojis:     { fontSize: 18, letterSpacing: 2 },
});
