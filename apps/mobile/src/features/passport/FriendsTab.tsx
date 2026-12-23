import { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Animated, Easing, Modal, Pressable, StyleSheet, Text, View } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Haptics from 'expo-haptics';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Radius, Space, Spacing, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { Avatar, Button, Sheet, SheetTitle, Tappable } from '@/ui';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { Confetti, FlagSticker } from '@/ui/joy';
import { thumbUrl } from '@/lib/imageThumb';
import { shortCityName } from '@/i18n/cityName';
import { useCelebrationTurn } from '@/lib/celebrationQueue';
import { countryName } from '@/features/compare/HomeCityPicker';
import { track } from '@/services/analytics';
import {
  fetchCountrySuggestion, fetchFriendCountries, recordPlusInterest,
  type CountrySuggestion, type FindCountry, type FriendCountries, type FriendStamp,
} from '@/api/friendsToday';
import { addSuggestion, useSuggestionSent } from '@/features/friends/today';

let cache: FriendCountries | null = null;
// The Plus chips when "Find one" has fewer than four countries.
const PLUS_FALLBACK = ['JP', 'ES', 'BR', 'DE', 'US', 'MX'];

/**
 * Passport › Friends (2026-12-23, docs/mockups/friends-ranking-countries.html): "You have friends in N countries",
 * N of M countries where Hilads is played, one stamp per country (stamped once we both posted the same day), up to 4
 * empty "Find one" stamps, "Next stamp: [country]". An empty stamp opens "Find a friend in [country]" (one free
 * suggestion a day) and, behind Admin's switch, the Plus interest box (no price, no payment).
 */
export function FriendsTab({ userId }: { userId: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('misc');
  const [data, setData] = useState<FriendCountries | null>(cache);
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState<FindCountry | null>(null);
  const [fresh, setFresh] = useState<FriendStamp | null>(null);
  const opened = useRef(false);
  const load = useCallback(() => {
    fetchFriendCountries().then(d => { cache = d; setData(d); setFailed(false); }).catch(() => setFailed(true));
  }, []);
  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (!data || opened.current) return;
    opened.current = true;
    track('passport_friends_opened', { stamps: data.stamped, countries: data.countries });
  }, [data]);
  // A stamp this phone hasn't seen yet: the celebration (the first look only records them).
  useEffect(() => {
    if (!data) return;
    const key = `hilads_friend_stamps_v1_${userId}`;
    const have = data.stamps.filter(s => s.stamped).map(s => s.country);
    AsyncStorage.getItem(key).then(prev => {
      AsyncStorage.setItem(key, JSON.stringify(have)).catch(() => {});
      if (prev === null) return;
      const seen = new Set<string>(JSON.parse(prev) as string[]);
      const next = data.stamps.find(s => s.stamped && !seen.has(s.country));
      if (next) { setFresh(next); track('friend_stamp_new', { country: next.country }); }
    }).catch(() => {});
  }, [data, userId]);

  if (!data) {
    return failed
      ? <View style={styles.empty}><Text style={styles.muted}>{t('friendCountries.failed')}</Text><Button variant="secondary" label={t('retry', { ns: 'common' })} onPress={load} /></View>
      : <View style={styles.empty}><ActivityIndicator /></View>;
  }
  const ratio = data.played > 0 ? Math.min(1, data.countries / data.played) : 0;
  const tapEmpty = (f: FindCountry) => { track('friend_stamp_empty_tapped', { country: f.country }); setOpen(f); };
  return (
    <View style={styles.card} testID="passport-friends">
      <Text style={styles.kicker}>{t('friendCountries.kicker')}</Text>
      <Text style={styles.title} accessibilityRole="header">{data.countries === 0 ? t('friendCountries.titleNone') : t('friendCountries.title', { count: data.countries })}</Text>
      <View style={styles.track} accessible accessibilityRole="progressbar" accessibilityValue={{ min: 0, max: data.played, now: data.countries }}>
        <View style={[styles.fill, { width: `${Math.round(ratio * 100)}%` }]} />
      </View>
      <Text style={styles.sub}>{t('friendCountries.played', { n: data.countries, count: data.played })}</Text>
      <View style={styles.grid}>
        {data.stamps.map(s => <Stamp key={s.country} stamp={s} locale={i18n.language} />)}
        {data.find.map(f => (
          <Tappable key={f.country} style={styles.cell} accessibilityRole="button" testID={`find-${f.country}`}
                    accessibilityLabel={`${f.name}, ${t('friendCountries.findOne')}`} onPress={() => tapEmpty(f)}>
            <View style={styles.emptyStamp}><Ionicons name="add" size={22} color={styles.muted.color} /></View>
            <Text style={[styles.cellName, styles.muted]} numberOfLines={1}>{f.name}</Text>
            <Text style={styles.findOne} numberOfLines={1}>{t('friendCountries.findOne')}</Text>
          </Tappable>
        ))}
      </View>
      {!!data.next && (
        <Tappable onPress={() => tapEmpty(data.next!)} accessibilityRole="button" style={styles.next}>
          <Text style={styles.nextText}>
            <Text style={styles.bold}>{t('friendCountries.next', { country: data.next.name })}</Text>{' '}
            {t('friendCountries.nextPlayers', { count: data.next.postedToday })}
          </Text>
        </Tappable>
      )}
      <FindSheet country={open} plus={data.plus} myCountry={data.myCountry} find={data.find} onClose={() => setOpen(null)}
                 onPlus={() => { if (cache) { cache = { ...cache, plus: { ...cache.plus, interested: true } }; setData(cache); } }} />
      <NewStamp stamp={fresh} onClose={() => setFresh(null)} />
    </View>
  );
}

function Stamp({ stamp, locale }: { stamp: FriendStamp; locale: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  const name = stamp.name || countryName(stamp.country, locale);
  return (
    <View style={styles.cell} accessible
          accessibilityLabel={`${name}, ${stamp.stamped ? t('friendCountries.friends', { count: stamp.friends }) : t('friendCountries.pending', { count: stamp.friends })}`}>
      {stamp.stamped ? (
        <View style={styles.stamp}><View style={styles.stampInner}><FlagSticker country={stamp.country} size={28} /></View></View>
      ) : (
        <View style={[styles.stamp, styles.stampPending]}><View style={[styles.stampInner, styles.stampInnerPending]}><FlagSticker country={stamp.country} size={24} /></View></View>
      )}
      <Text style={styles.cellName} numberOfLines={1}>{name}</Text>
      <Text style={styles.cellSub} numberOfLines={2}>
        {stamp.stamped || stamp.friends === 0 ? t('friendCountries.friends', { count: stamp.friends }) : t('friendCountries.pending', { count: stamp.friends })}
      </Text>
    </View>
  );
}

/** "Find a friend in [country]": one free suggestion a day, then the Plus box when Admin shows it. */
function FindSheet({ country, plus, myCountry, find, onClose, onPlus }: {
  country: FindCountry | null; plus: FriendCountries['plus']; myCountry: string | null; find: FindCountry[]; onClose: () => void; onPlus: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('misc');
  const router = useRouter();
  const sent = useSuggestionSent();
  const [s, setS] = useState<CountrySuggestion | null>(null);
  const [loading, setLoading] = useState(false);
  const [thanks, setThanks] = useState(plus.interested);
  useEffect(() => { setThanks(plus.interested); }, [plus.interested]);
  useEffect(() => {
    if (!country) return;
    setS(null); setLoading(true);
    fetchCountrySuggestion(country.country).then(setS).catch(() => setS(null)).finally(() => setLoading(false));
    if (plus.shown) { track('plus_shown', { where: 'find_sheet' }); recordPlusInterest('shown').catch(() => {}); }
  }, [country, plus.shown]);
  const chips = [...find.map(f => f.country), ...PLUS_FALLBACK].filter((c, i, a) => c !== myCountry && a.indexOf(c) === i).slice(0, 4);
  const who = s?.suggestion;
  const done = !!who && (who.sent || !!sent[who.user.id]);
  return (
    <Sheet visible={!!country} onClose={onClose} closeLabel={t('close', { ns: 'common' })}>
      {!!country && (
        <View style={styles.sheet} testID="find-sheet">
          <View style={styles.sheetHead}>
            <FlagSticker country={country.country} size={34} />
            <View style={{ flex: 1 }}>
              <SheetTitle>{t('friendCountries.findTitle', { country: country.name })}</SheetTitle>
              <Text style={styles.sub}>{t('friendCountries.nextPlayers', { count: s?.postedToday ?? country.postedToday })}</Text>
            </View>
          </View>
          <Text style={styles.free}>{t('friendCountries.free')}</Text>
          {loading ? <ActivityIndicator style={{ marginVertical: Space.md }} /> : who ? (
            <View style={styles.who}>
              <Tappable style={styles.whoTap} accessibilityRole="button" accessibilityLabel={who.user.displayName}
                        onPress={() => { onClose(); router.push({ pathname: '/user/[id]', params: { id: who.user.id, source: 'stamp_suggestion' } } as never); }}>
                <Avatar uri={who.user.photo ? thumbUrl(who.user.photo) : null} name={who.user.displayName} size={42} />
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Text style={styles.whoName} numberOfLines={1}>{who.user.displayName}</Text>
                  <Text style={[styles.cellSub, { textAlign: 'auto' }]} numberOfLines={1}>
                    {[who.user.cityName ? shortCityName(who.user.cityName) : null, t('friendCountries.postedRecently')].filter(Boolean).join(' · ')}
                  </Text>
                </View>
              </Tappable>
              <Tappable style={[styles.add, done ? styles.addDone : ctaSurface(colors)]} disabled={done} accessibilityRole="button"
                        testID="find-sheet-add" onPress={() => addSuggestion(who.user.id, 'passport_stamp', 'posted_there')}>
                {!done && <CtaFill />}
                <Text style={[styles.addText, { color: done ? colors.primaryOnTint : colors.onCtaFill }]} maxFontSizeMultiplier={1.3}>
                  {done ? t('friendsToday.sent') : t('friendsToday.add')}
                </Text>
              </Tappable>
            </View>
          ) : (
            <Text style={styles.nobody}>{t('friendCountries.nobody')}</Text>
          )}
          {plus.shown && (
            <View style={styles.plus} testID="plus-box">
              <View style={styles.plusHead}>
                <Text style={styles.plusTitle}>{t('friendCountries.plusTitle')}</Text>
                <View style={styles.plusBadge}><Ionicons name="sparkles" size={11} color={colors.onGold} /><Text style={styles.plusBadgeText}>PLUS</Text></View>
              </View>
              <Text style={styles.plusBody}>{t('friendCountries.plusBody')}</Text>
              <View style={styles.chips}>
                {chips.map(c => (
                  <Tappable key={c} style={styles.chip} accessibilityRole="button"
                            onPress={() => { track('plus_chip_tapped', { country: c }); recordPlusInterest('chip', c).catch(() => {}); Haptics.selectionAsync().catch(() => {}); }}>
                    <FlagSticker country={c} size={18} />
                    <Text style={styles.chipText} numberOfLines={1}>{countryName(c, i18n.language)}</Text>
                  </Tappable>
                ))}
              </View>
              {thanks ? (
                <View style={styles.thanks}><Ionicons name="checkmark-circle" size={18} color={colors.green} /><Text style={styles.thanksText}>{t('friendCountries.plusThanks')}</Text></View>
              ) : (
                <Tappable style={styles.plusBtn} accessibilityRole="button" testID="plus-button"
                          onPress={() => { setThanks(true); onPlus(); track('plus_button_tapped', {}); recordPlusInterest('button').catch(() => {}); }}>
                  <Text style={styles.plusBtnText}>{t('friendCountries.plusButton')}</Text>
                </Tappable>
              )}
            </View>
          )}
        </View>
      )}
    </Sheet>
  );
}

/** A new country stamp: the stamp lands, confetti, one haptic (as the theme stamps). */
function NewStamp({ stamp, onClose }: { stamp: FriendStamp | null; onClose: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  const reduced = useReducedMotion();
  const anim = useRef(new Animated.Value(0)).current;
  const turn = useCelebrationTurn('friend_stamp', stamp !== null);
  useEffect(() => {
    if (!stamp || !turn) return;
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    anim.setValue(reduced ? 1 : 0);
    if (!reduced) Animated.timing(anim, { toValue: 1, duration: 420, easing: Easing.out(Easing.back(1.6)), useNativeDriver: true }).start();
  }, [stamp, turn, reduced, anim]);
  if (!stamp || !turn) return null;
  const scale = anim.interpolate({ inputRange: [0, 1], outputRange: [1.8, 1] });
  const rotate = anim.interpolate({ inputRange: [0, 1], outputRange: ['-24deg', '-6deg'] });
  return (
    <Modal visible transparent animationType="fade" onRequestClose={onClose}>
      <Pressable style={styles.scrim} onPress={onClose} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
        <View style={styles.celebrate} accessibilityRole="alert" accessibilityLabel={t('friendCountries.newStamp', { country: stamp.name })}>
          <Animated.View style={[styles.bigStamp, { opacity: anim, transform: [{ scale }, { rotate }] }]}>
            <View style={styles.bigInner}><FlagSticker country={stamp.country} size={56} /></View>
          </Animated.View>
          <Text style={styles.title}>{t('friendCountries.newStamp', { country: stamp.name })}</Text>
          <Text style={[styles.sub, { textAlign: 'center' }]}>{t('friendCountries.newStampBody')}</Text>
          <Button label={t('friendCountries.ok')} onPress={onClose} style={{ alignSelf: 'stretch' }} />
          <Confetti run={!reduced} />
        </View>
      </Pressable>
    </Modal>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { borderWidth: 1.5, borderColor: c.line, borderRadius: 24, backgroundColor: c.elevated, padding: 16 },
  empty:    { alignItems: 'center', justifyContent: 'center', padding: Spacing.lg, gap: Space.md },
  muted:    { color: c.muted },
  bold:     { fontWeight: '800' },
  kicker:   { fontSize: 11, fontWeight: '800', letterSpacing: 1.2, color: c.primaryText },
  title:    { fontSize: 21, lineHeight: 26, fontWeight: '800', color: c.text, marginTop: 4 },
  track:    { height: 10, borderRadius: 999, backgroundColor: c.line, overflow: 'hidden', marginTop: 8 },
  fill:     { height: '100%', backgroundColor: c.ctaTop, borderRadius: 999 },
  sub:      { fontSize: 13, color: c.muted, marginTop: 6 },
  grid:     { flexDirection: 'row', flexWrap: 'wrap', rowGap: 14, marginTop: 16 },
  cell:     { width: '25%', alignItems: 'center', gap: 4, paddingHorizontal: 2 },
  stamp:    { width: 68, height: 68, borderRadius: 34, borderWidth: 2.5, borderColor: c.primaryText, padding: 3, transform: [{ rotate: '-6deg' }] },
  stampInner: { flex: 1, borderRadius: 999, borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.primaryText, backgroundColor: c.primaryTint,
                alignItems: 'center', justifyContent: 'center' },
  stampPending: { borderColor: c.line, transform: [] },
  stampInnerPending: { borderColor: c.line, backgroundColor: c.elevated, opacity: 0.7 },
  emptyStamp: { width: 68, height: 68, borderRadius: 34, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
  cellName: { fontSize: 13, fontWeight: '800', color: c.text, maxWidth: '100%' },
  cellSub:  { fontSize: 11, lineHeight: 14, color: c.muted, textAlign: 'center' },
  findOne:  { fontSize: 11, fontWeight: '800', color: c.primaryText },
  next:     { marginTop: 16, borderRadius: 14, backgroundColor: c.primaryTint, paddingVertical: 10, paddingHorizontal: 12, minHeight: 44, justifyContent: 'center' },
  nextText: { fontSize: 14, lineHeight: 19, color: c.primaryOnTint },
  sheet:    { gap: 4, paddingBottom: Space.md },
  sheetHead:{ flexDirection: 'row', alignItems: 'center', gap: 10 },
  free:     { fontSize: 12, fontWeight: '800', letterSpacing: 1, color: c.muted, marginTop: 16, marginBottom: 2 },
  who:      { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 10, borderTopWidth: 1, borderTopColor: c.line },
  whoTap:   { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 10, minWidth: 0 },
  whoName:  { fontSize: 15, fontWeight: '800', color: c.text },
  nobody:   { fontSize: 14, color: c.muted, paddingVertical: 12, borderTopWidth: 1, borderTopColor: c.line },
  add:      { minHeight: 36, borderRadius: Radius.control, paddingHorizontal: 16, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  addDone:  { backgroundColor: c.primaryTint },
  addText:  { fontSize: 13, fontWeight: '800' },
  plus:     { marginTop: 14, borderWidth: 2, borderColor: c.gold, borderRadius: 20, backgroundColor: c.goldTint, padding: 14 },
  plusHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  plusTitle:{ flex: 1, fontSize: 16, fontWeight: '800', color: c.text },
  plusBadge:{ flexDirection: 'row', alignItems: 'center', gap: 3, height: 22, borderRadius: 999, backgroundColor: c.gold, paddingHorizontal: 8 },
  plusBadgeText: { fontSize: 11, fontWeight: '800', letterSpacing: 0.5, color: c.onGold },
  plusBody: { fontSize: 13, lineHeight: 18, color: c.muted, marginTop: 4 },
  chips:    { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 10 },
  chip:     { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 38, borderRadius: 999, borderWidth: 1.5, borderColor: c.line,
              backgroundColor: c.elevated, paddingHorizontal: 12 },
  chipText: { fontSize: 14, fontWeight: '700', color: c.text },
  plusBtn:  { minHeight: 48, marginTop: 12, borderRadius: 999, backgroundColor: c.text, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 16 },
  plusBtnText: { fontSize: 15, fontWeight: '800', color: c.bg },
  thanks:   { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 12, minHeight: 48, justifyContent: 'center' },
  thanksText: { fontSize: 15, fontWeight: '800', color: c.text },
  scrim:    { flex: 1, backgroundColor: c.scrim, alignItems: 'center', justifyContent: 'center', padding: Spacing.lg },
  celebrate:{ alignSelf: 'stretch', backgroundColor: c.elevated, borderRadius: Radius.ticket, padding: Spacing.lg, alignItems: 'center', gap: Space.md, overflow: 'hidden' },
  bigStamp: { width: 150, height: 150, borderRadius: 75, borderWidth: 4, borderColor: c.primaryText, padding: 8 },
  bigInner: { flex: 1, borderRadius: 999, borderWidth: 2, borderStyle: 'dashed', borderColor: c.primaryText, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
});
