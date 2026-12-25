import { useEffect, type ComponentProps } from 'react';
import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Border, Gutter, Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useScope } from '@/context/ScopeContext';
import { Button, Screen, ScreenHeader, Tappable } from '@/ui';
import { track } from '@/services/analytics';
import { openRoute } from '@/lib/nav';

type Icon = ComponentProps<typeof Ionicons>['name'];
export type WhatsHiladsSource = 'celebration' | 'settings' | 'today' | 'link';

/**
 * What's Hilads? (docs/mockups/whats-hilads.html, owner 2026-12-19): what the game is, for a newcomer that an ad brought
 * to the trip contest (which starts on February 1) and who was never told. How it works (3 steps), who you'll meet
 * (3 rows, each to the place in the app where it happens today), and also (the map, the Trip), then Play today's
 * challenge (Today). Never mentions the Passport. Opened from the sign-up celebration, Settings and Today (?source=).
 *
 * Where the rows lead (what exists today): Locals where you're going → Hi › People › World (its cities strip,
 * "See all" and search by city name find who is in a city, tagged local or traveler; a profile has Message);
 * Travelers in your city → Hi › People › my city, Travelers filter; Players everywhere → the World chat.
 */
export default function WhatsHiladsScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const router = useRouter();
  const { city } = useApp();
  const { setScope } = useScope();
  const params = useLocalSearchParams<{ source?: string }>();
  const source: WhatsHiladsSource = (['celebration', 'settings', 'today'] as const).find(s => s === params.source) ?? 'link';

  useEffect(() => { track('whats_hilads_shown', { source }); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const go = (target: string, to: object | string) => {
    track('whats_hilads_tap', { target, source });
    openRoute(to as Parameters<typeof openRoute>[0]);
  };
  const meet: { key: string; icon: Icon; ground: string; onPress: () => void }[] = [
    { key: 'locals', icon: 'paper-plane-outline', ground: colors.primaryTint,
      onPress: () => go('locals', { pathname: '/chats', params: { view: 'people', scope: 'world' } }) },
    { key: 'travelers', icon: 'home-outline', ground: colors.goldTint,
      onPress: () => go('travelers', { pathname: '/chats', params: city ? { view: 'people', scope: 'city', filter: 'travelers' } : { view: 'people', scope: 'world' } }) },
    { key: 'everywhere', icon: 'globe-outline', ground: colors.localBg,
      onPress: () => { setScope('world'); go('everywhere', { pathname: '/channel', params: { scope: 'world' } }); } },
  ];
  const also: { key: string; icon: Icon; ground: string; onPress: () => void }[] = [
    { key: 'map', icon: 'map-outline', ground: colors.bg3, onPress: () => go('map', '/(tabs)/map') },
    { key: 'trip', icon: 'paper-plane-outline', ground: colors.primaryTint, onPress: () => go('trip', '/(tabs)/trip') },
  ];
  const play = () => {
    track('whats_hilads_play', { source });
    router.navigate('/(tabs)/today' as never);
  };

  return (
    <Screen edges={['top', 'bottom']}>
      <ScreenHeader title={t('whatsHilads.title')} onBack={() => (router.canGoBack() ? router.back() : router.replace('/(tabs)/today' as never))}
                    testID="whats-hilads" />
      <ScrollView contentContainerStyle={styles.body}>
        <Text style={styles.headline} accessibilityRole="header">{t('whatsHilads.headline')}</Text>

        <Text style={styles.group} accessibilityRole="header">{t('whatsHilads.howTitle')}</Text>
        <View style={styles.steps}>
          {(['step1', 'step2', 'step3'] as const).map((k, i) => (
            <View key={k} style={styles.step} accessible accessibilityLabel={`${i + 1}. ${t(`whatsHilads.${k}`)}`}>
              <View style={styles.num}><Text style={styles.numText}>{i + 1}</Text></View>
              <Text style={styles.stepText}>{t(`whatsHilads.${k}`)}</Text>
            </View>
          ))}
        </View>

        <Text style={styles.group} accessibilityRole="header">{t('whatsHilads.meetTitle')}</Text>
        {meet.map(r => (
          <Tappable key={r.key} onPress={r.onPress} style={styles.row} accessibilityRole="button"
                    accessibilityLabel={`${t(`whatsHilads.${r.key}Title`)}. ${t(`whatsHilads.${r.key}Text`)}`} testID={`whats-hilads-${r.key}`}>
            <View style={[styles.rowIcon, { backgroundColor: r.ground }]}><Ionicons name={r.icon} size={23} color={colors.text} /></View>
            <View style={styles.rowBody}>
              <Text style={styles.rowTitle}>{t(`whatsHilads.${r.key}Title`)}</Text>
              <Text style={styles.rowText}>{t(`whatsHilads.${r.key}Text`)}</Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={colors.muted} />
          </Tappable>
        ))}

        <Text style={styles.group} accessibilityRole="header">{t('whatsHilads.alsoTitle')}</Text>
        <View style={styles.tiles}>
          {also.map(r => (
            <Tappable key={r.key} onPress={r.onPress} style={[styles.tile, { backgroundColor: r.ground }]} accessibilityRole="button"
                      accessibilityLabel={`${t(`whatsHilads.${r.key}Title`)}. ${t(`whatsHilads.${r.key}Text`)}`} testID={`whats-hilads-${r.key}`}>
              <Ionicons name={r.icon} size={24} color={colors.text} />
              <Text style={styles.tileTitle}>{t(`whatsHilads.${r.key}Title`)}</Text>
              <Text style={styles.tileText}>{t(`whatsHilads.${r.key}Text`)}</Text>
            </Tappable>
          ))}
        </View>

        <View style={styles.cta}>
          <Button label={t('whatsHilads.play')} onPress={play} testID="whats-hilads-play" />
        </View>
      </ScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  body:      { flexGrow: 1, paddingHorizontal: Gutter, paddingBottom: Space.lg, gap: Space.sm },
  headline:  { ...Type.display, color: c.text, marginTop: Space.xs },
  // The caps group label (Settings' group style).
  group:     { ...Type.caption, fontWeight: '800', letterSpacing: 1.2, textTransform: 'uppercase', color: c.muted, marginTop: Space.sm },
  steps:     { flexDirection: 'row', gap: Space.sm },
  step:      { flex: 1, minWidth: 0, backgroundColor: c.bg2, borderWidth: Border, borderColor: c.line, borderRadius: Radius.inner + 4,
               paddingVertical: Space.md, paddingHorizontal: Space.sm, gap: Space.sm },
  num:       { width: 30, height: 30, borderRadius: 15, backgroundColor: c.medalGold, alignItems: 'center', justifyContent: 'center' },
  numText:   { ...Type.caption, fontSize: 15, fontWeight: '800', color: c.onMedal },
  stepText:  { ...Type.caption, fontSize: 14, lineHeight: 18, fontWeight: '800', color: c.text },
  row:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 68, backgroundColor: c.bg2, borderWidth: Border,
               borderColor: c.line, borderRadius: Radius.card, paddingVertical: Space.md, paddingHorizontal: Space.md },
  rowIcon:   { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center' },
  rowBody:   { flex: 1, minWidth: 0, gap: 3 },
  rowTitle:  { ...Type.label, fontSize: 16, color: c.text },
  rowText:   { ...Type.caption, fontWeight: '500', color: c.muted },
  tiles:     { flexDirection: 'row', gap: Space.sm },
  tile:      { flex: 1, minWidth: 0, borderRadius: Radius.card, padding: Space.md, gap: Space.xs },
  tileTitle: { ...Type.caption, fontSize: 14, lineHeight: 18, fontWeight: '800', color: c.text },
  tileText:  { ...Type.caption, fontWeight: '500', color: c.text },
  cta:       { marginTop: 'auto', paddingTop: Space.md },
});
