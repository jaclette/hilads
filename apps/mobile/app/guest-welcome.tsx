import { useEffect, useRef } from 'react';
import { BackHandler, Pressable, StyleSheet, Text, View, useWindowDimensions } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import i18n from '@/i18n';
import { Elevation, Radius, Space, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { Avatar, Button, FlagBadge, IconButton } from '@/ui';
import { Confetti } from '@/ui/joy';
import { dayMonth } from '@/features/contest/contest';
import { requestAccountSheet } from '@/features/contest/accountRequest';
import { currentWelcome, markClosed, markShown, markTapped, twoHellos } from '@/features/guestWelcome/guestWelcome';

/**
 * The guest welcome (owner, 2026-12-24, docs/mockups/guest-welcome.html): a full screen for a returning guest, opened by
 * GuestWelcomeHost. Five faces of today's players with their flags and two hellos in their languages, "Come on in, the
 * world says hi", the countries that posted today, the trip band (the Trip tab's count), "I'm in" (the account sheet
 * on Trip while the teaser runs, else the sign-up screen), the X and "Maybe later" (both close: three closes stop it).
 */

// Where the faces sit on a 390 pt wide frame (the mockup): left, top, size, tilt. The first face is the big one.
const SPOTS = [
  { x: 146, y: 62, s: 96, r: 4 }, { x: 40, y: 100, s: 78, r: -8 }, { x: 268, y: 110, s: 74, r: 9 },
  { x: 226, y: 204, s: 70, r: -6 }, { x: 92, y: 198, s: 64, r: 6 },
];
const BUBBLES = [{ x: 186, y: 10, r: -3 }, { x: 40, y: 68, r: 5 }];
const AREA_H = 290;
/** "N people already said I'm in" from this many (a smaller number reads as an empty room). */
const SAID_IN_FROM = 10;

export default function GuestWelcomeScreen() {
  const { t } = useTranslation('common');
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const { width } = useWindowDimensions();
  const open = currentWelcome();
  const closed = useRef(false);

  useEffect(() => {
    if (!open) { router.back(); return; }
    void markShown();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const close = (how: 'x' | 'later') => {
    if (closed.current) return;
    closed.current = true;
    void markClosed(how);
    router.back();
  };
  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => { close('later'); return true; });
    return () => sub.remove();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  if (!open) return null;
  const { data, guessed } = open;
  const k = Math.min(1, width / 390);
  const hellos = twoHellos(data.faces);
  const line = data.countries >= 2
    ? t(guessed ? 'guestWelcome.lineGuessed' : 'guestWelcome.lineGuess', { count: data.countries })
    : t(guessed ? 'guestWelcome.worldGuessed' : 'guestWelcome.worldGuess');
  const trip = data.trip && data.trip.goal ? data.trip : null;
  const pct = trip ? Math.min(1, (trip.count ?? 0) / trip.goal!) : 0;

  const imIn = () => {
    if (closed.current) return;
    closed.current = true;
    markTapped();
    router.back();
    // While the guessing teaser runs, the account sheet lives on Trip (with the guess first for a guest who has none).
    if (data.trip?.phase === 'teaser') {
      requestAccountSheet('welcome');
      setTimeout(() => router.navigate('/(tabs)/trip' as never), 50);
    } else {
      setTimeout(() => router.push('/auth-gate?reason=contest&returnTo=%2Ftrip' as never), 50);
    }
  };

  return (
    <View style={[styles.root, { paddingTop: insets.top + Space.sm, paddingBottom: insets.bottom + Space.lg }]} testID="guest-welcome">
      <View style={styles.closeRow}>
        <IconButton icon="close" label={t('guestWelcome.close')} onPress={() => close('x')} testID="guest-welcome-close" />
      </View>

      <View style={{ height: AREA_H * k }} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {data.faces.length === 0 ? (
          <View style={styles.globe}><Ionicons name="earth" size={72} color={colors.onMedal} /></View>
        ) : data.faces.slice(0, 5).map((f, i) => {
          const p = SPOTS[i];
          return (
            <View key={i} style={[styles.face, { left: p.x * k, top: p.y * k, transform: [{ rotate: `${p.r}deg` }] }]}>
              <View style={styles.faceRing}><Avatar uri={f.photoUrl} name="" size={p.s * k} /></View>
              {!!f.country && <View style={styles.flag}><FlagBadge country={f.country} size={18} /></View>}
            </View>
          );
        })}
        {hellos.map((h, i) => (
          <View key={h} style={[styles.bubble, i === 0 ? styles.bubbleInk : styles.bubbleLocal,
                                { left: BUBBLES[i].x * k, top: BUBBLES[i].y * k, transform: [{ rotate: `${BUBBLES[i].r}deg` }] }]}>
            <Text style={[styles.bubbleText, i === 0 ? styles.bubbleInkText : styles.bubbleLocalText]} maxFontSizeMultiplier={1.3}>{h}</Text>
          </View>
        ))}
      </View>

      <View style={styles.texts}>
        <Text style={styles.title} accessibilityRole="header" maxFontSizeMultiplier={1.4}>{t('guestWelcome.title')}</Text>
        <Text style={styles.line} maxFontSizeMultiplier={1.5}>{line}</Text>
      </View>

      {trip && (
        <View style={styles.trip} testID="guest-welcome-trip">
          <View style={styles.tripHead}>
            <View style={styles.tripIcon}><Ionicons name="airplane" size={22} color={colors.onMedal} /></View>
            <View style={{ flex: 1 }}>
              <Text style={styles.tripLabel} maxFontSizeMultiplier={1.3}>{t('guestWelcome.tripLabel')}</Text>
              <Text style={styles.tripTitle} maxFontSizeMultiplier={1.4}>
                {trip.started ? t('guestWelcome.tripOn') : t('guestWelcome.tripStarts', { date: dayMonth(trip.startDate, i18n.language, 'long') })}
              </Text>
            </View>
          </View>
          {/* Before the start (owner, 2026-12-24): no bar, no "of 500": the "I'm in" count only (it doesn't move the counter). */}
          {!trip.started && (trip.saidIn ?? 0) >= SAID_IN_FROM && (
            <Text style={styles.tripCount} maxFontSizeMultiplier={1.4}>{t('guestWelcome.tripSaidIn', { count: trip.saidIn! })}</Text>
          )}
          {/* From the start: the unlock counter (players with their approved photo), the bar and "N of 500 players have posted". */}
          {trip.started && trip.count !== null && (
            <>
              <View style={styles.bar}><View style={[styles.barFill, { width: `${Math.round((trip.reached ? 1 : pct) * 100)}%` }]} /></View>
              <Text style={styles.tripCount} maxFontSizeMultiplier={1.4}>
                {trip.reached ? t('guestWelcome.tripReached', { goal: trip.goal })
                              : t('guestWelcome.tripPosted', { count: trip.count, goal: trip.goal })}
              </Text>
            </>
          )}
        </View>
      )}

      <View style={{ flex: 1 }} />
      <Button label={t('guestWelcome.cta')} onPress={imIn} testID="guest-welcome-cta" />
      <Text style={styles.note} maxFontSizeMultiplier={1.4}>{t('guestWelcome.note')}</Text>
      <Pressable onPress={() => close('later')} hitSlop={10} accessibilityRole="button" style={styles.laterWrap} testID="guest-welcome-later">
        <Text style={styles.later} maxFontSizeMultiplier={1.4}>{t('guestWelcome.later')}</Text>
      </Pressable>

      <Confetti run count={22} />
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  root:      { flex: 1, backgroundColor: c.bg, paddingHorizontal: Space.xl },
  closeRow:  { alignItems: 'flex-end', marginRight: -Space.sm },
  globe:     { alignSelf: 'center', marginTop: Space.xxl, width: 132, height: 132, borderRadius: 66, backgroundColor: c.medalGold,
               alignItems: 'center', justifyContent: 'center' },
  face:      { position: 'absolute', marginLeft: -Space.xl },
  faceRing:  { borderWidth: 4, borderColor: c.bg2, borderRadius: Radius.full, ...Elevation(c, 'float') },
  flag:      { position: 'absolute', right: -4, bottom: -2 },
  bubble:    { position: 'absolute', marginLeft: -Space.xl, paddingHorizontal: Space.md, paddingVertical: Space.sm - 1 },
  bubbleInk:   { backgroundColor: c.text, borderTopLeftRadius: 18, borderTopRightRadius: 18, borderBottomRightRadius: 18, borderBottomLeftRadius: 4 },
  bubbleLocal: { backgroundColor: c.localBg, borderTopLeftRadius: 18, borderTopRightRadius: 18, borderBottomLeftRadius: 18, borderBottomRightRadius: 4 },
  bubbleText:  { ...Type.label, fontSize: 15, lineHeight: 19 },
  bubbleInkText:   { color: c.bg },
  bubbleLocalText: { color: c.localText },
  texts:     { alignItems: 'center', gap: Space.sm, marginTop: Space.sm },
  title:     { ...Type.display, fontSize: 32, lineHeight: 37, color: c.text, textAlign: 'center' },
  line:      { ...Type.body, color: c.muted, textAlign: 'center' },
  trip:      { marginTop: Space.xl, backgroundColor: c.localBg, borderRadius: Radius.card, padding: Space.lg, gap: Space.sm,
               transform: [{ rotate: '-1.5deg' }], ...Elevation(c, 'rest') },
  tripHead:  { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  tripIcon:  { width: 44, height: 44, borderRadius: 14, backgroundColor: c.medalGold, alignItems: 'center', justifyContent: 'center' },
  tripLabel: { ...Type.caption, fontSize: 11, letterSpacing: 1.2, textTransform: 'uppercase', color: c.localText },
  tripTitle: { ...Type.label, color: c.localText },
  bar:       { height: 8, borderRadius: Radius.full, backgroundColor: c.line, overflow: 'hidden' },
  barFill:   { height: '100%', backgroundColor: c.medalGold, borderRadius: Radius.full },
  tripCount: { ...Type.caption, color: c.localText },
  note:      { ...Type.caption, color: c.muted, textAlign: 'center', marginTop: Space.md },
  laterWrap: { alignSelf: 'center', marginTop: Space.lg, paddingVertical: Space.xs },
  later:     { ...Type.label, fontSize: 15, color: c.muted },
});
