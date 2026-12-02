import { useEffect, useState } from 'react';
import { Alert, Switch, Text, View, StyleSheet } from 'react-native';
import { useNavigation, usePreventRemove } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, Tappable } from '@/ui';
import { themeColor, tint } from '@/ui/joy';
import { thumbUrl } from '@/lib/imageThumb';
import { breakableHandle } from '@/lib/handleBreak';

/**
 * Settings pieces (2026-12-01 redesign): the hub's small identity card (the Passport card's look: the ink
 * ground by day, the raised surface with a gold hairline at night), a group title, a switch row with its
 * one-line explanation, and the unsaved-changes guard of the form screens.
 */

/** A row's tinted icon circle: a theme's pair (the tint as ground, the tone as ink). */
export function toneOf(theme: string, dark = false) {
  const c = themeColor(theme);
  return { fill: c.tone, ink: dark ? c.textDark : c.tone };
}

export function HubCard({ name, photo, cityLine, country, onEdit }: {
  name: string; photo: string | null; cityLine: string | null; country: string | null; onEdit: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const ink = colors.text;
  const sub = mode === 'dark' ? tint(colors.text, 0.8) : colors.muted;
  return (
    <Tappable onPress={onEdit} style={[styles.card, mode === 'dark' ? styles.cardNight : styles.cardDay]} accessibilityRole="button"
              accessibilityLabel={`${name}${cityLine ? `, ${cityLine}` : ''}, ${t('hub.profile')}, ${t('hub.profileValue')}`} testID="settings-card">
      <Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={56} ring />
      <View style={styles.body}>
        {/* The handle wraps at its own . _ - on two lines, never cut (2026-12-03 critique: "@hila…" at 200%). */}
        <Text style={[styles.name, { color: ink }]} numberOfLines={2}>{breakableHandle(name)}</Text>
        {!!cityLine && (
          <View style={styles.cityRow}>
            {country ? <CityFlag country={country} size={13} /> : null}
            <Text style={[styles.city, { color: sub }]} numberOfLines={2}>{cityLine}</Text>
          </View>
        )}
        {/* The card is the Profile entry (2026-12-03 critique): it replaces the Profile row and the tangerine Edit. */}
        <Text style={[styles.city, { color: sub }]} numberOfLines={1}>{t('hub.profileValue')}</Text>
      </View>
      <Ionicons name="chevron-forward" size={20} color={sub} />
    </Tappable>
  );
}

/**
 * The quiet note under a group (2026-12-03 critique): what the group's settings do, in full, so each row keeps one
 * short line. Each item may lead with its setting's name in bold.
 */
export function GroupFooter({ items }: { items: { title?: string; text: string }[] }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={styles.footerNote}>
      {items.map((x, i) => (
        <Text key={i} style={styles.footerText}>{x.title ? <Text style={styles.footerTitle}>{x.title}. </Text> : null}{x.text}</Text>
      ))}
    </View>
  );
}

export function GroupTitle({ title }: { title: string }) {
  const styles = useThemedStyles(makeStyles);
  return <Text style={styles.group} accessibilityRole="header">{title}</Text>;
}

/** A setting that applies at once: a real switch (announced with its state), its title and one line on what it does. */
export function SwitchRow({ icon, theme, title, line, value, onChange, divider = false, testID }: {
  icon: React.ComponentProps<typeof Ionicons>['name']; theme: string; title: string; line: string;
  value: boolean; onChange: (v: boolean) => void; divider?: boolean; testID?: string;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { theme: mode } = useTheme();
  const tone = toneOf(theme, mode === 'dark');
  return (
    <View style={[styles.switchRow, divider && styles.divider]}>
      <View style={[styles.disc, { backgroundColor: tint(tone.fill, 0.22) }]}><Ionicons name={icon} size={IconSize.md} color={tone.ink} /></View>
      <View style={styles.switchBody}>
        <Text style={styles.switchTitle} maxFontSizeMultiplier={1.5}>{title}</Text>
        <Text style={styles.switchLine} maxFontSizeMultiplier={1.5}>{line}</Text>
      </View>
      <Switch value={value} onValueChange={onChange} accessibilityLabel={title} accessibilityHint={line} testID={testID}
              trackColor={{ false: colors.line, true: colors.localText }} thumbColor="#FFFFFF" ios_backgroundColor={colors.line} />
    </View>
  );
}

/**
 * A form screen with unsaved changes asks before leaving (back button, swipe back, Android back).
 * Discard turns the guard off first, then replays the navigation: replaying it while the guard is still on
 * would be blocked again (the prompt came back).
 */
export function useUnsavedGuard(dirty: boolean) {
  const navigation = useNavigation() as unknown as { dispatch: (action: unknown) => void };
  const { t } = useTranslation('me');
  const [leaving, setLeaving] = useState<{ action: unknown } | null>(null);
  usePreventRemove(dirty && !leaving, ({ data }) => {
    Alert.alert(t('hub.discardTitle'), t('hub.discardBody'), [
      { text: t('hub.keepEditing'), style: 'cancel' },
      { text: t('hub.discard'), style: 'destructive', onPress: () => setLeaving({ action: data.action }) },
    ]);
  });
  useEffect(() => { if (leaving) navigation.dispatch(leaving.action); }, [leaving, navigation]);
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  footerNote:  { gap: Space.xs, paddingHorizontal: Space.xs, marginTop: -Space.xs },
  footerText:  { ...Type.caption, color: c.muted },
  footerTitle: { ...Type.caption, fontWeight: '700', color: c.muted },
  card:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.md, borderRadius: Radius.hero },
  // By day the peach of highlighted cards with its warm hairline (2026-12-02; was the dark ink).
  cardDay:     { backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.ticketLine },
  cardNight:   { backgroundColor: c.bg3, borderWidth: 1.5, borderColor: tint(c.gold, 0.55) },
  body:        { flex: 1, gap: 2, minWidth: 0 },
  name:        { ...Type.title },
  cityRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  city:        { ...Type.caption, fontWeight: '600', flexShrink: 1 },
  group:       { ...Type.caption, fontWeight: '800', letterSpacing: 1.2, textTransform: 'uppercase', color: c.muted, marginTop: Space.md, marginBottom: Space.xs, marginLeft: Space.xs },
  switchRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingHorizontal: Space.md, paddingVertical: Space.md, minHeight: 64 },
  divider:     { borderTopWidth: 1, borderTopColor: c.line },
  disc:        { width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center' },
  switchBody:  { flex: 1, gap: 2 },
  switchTitle: { ...Type.label, color: c.text },
  switchLine:  { ...Type.caption, color: c.muted },
});
