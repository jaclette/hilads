import { StyleSheet, Text, View, type StyleProp, type ViewStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';

export type LocalTime = { hour: number; minute: number };

/** Day (sun) from 6:00 to 17:59 on the photo's own clock, night (moon) otherwise. */
export const isDayHour = (hour: number) => hour >= 6 && hour < 18;

/** "8:14 AM" / "08:14" in the app's language: hour and minute only. */
export function formatLocalTime(t: LocalTime, locale: string): string {
  const d = new Date(2000, 0, 1, t.hour, t.minute);
  try { return d.toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' }); }
  catch { return `${t.hour}:${String(t.minute).padStart(2, '0')}`; }
}

/**
 * The time a Daily photo was posted, on its city's clock (2026-12-11): a small pill in the photo's
 * bottom-left corner (the selfie inset is top-left, the count top-right), a sun or a moon and the
 * time. The server sends hour and minute only (never seconds or a date) and nothing for a city
 * without a known timezone, so nothing shows rather than a wrong time. `small` on the mosaic and grids.
 */
export function PhotoTime({ time, small = false, style }: { time?: LocalTime | null; small?: boolean; style?: StyleProp<ViewStyle> }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('common');
  if (!time) return null;
  const label = formatLocalTime(time, i18n.language);
  const day = isDayHour(time.hour);
  return (
    <View style={[styles.pill, small && styles.pillSmall, style]} pointerEvents="none"
          accessible accessibilityLabel={t('photoTime.a11y', { time: label })}>
      <Ionicons name={day ? 'sunny' : 'moon'} size={small ? 11 : 13} color={day ? SUN : MOON} />
      <Text style={[styles.text, small && styles.textSmall]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{label}</Text>
    </View>
  );
}

// The mockup's sun and moon on the dark pill (docs/mockups/hilads_phototime_mockup.html).
const SUN = '#FFD86A';
const MOON = '#CFE0FF';

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  pill:      { position: 'absolute', left: 8, bottom: 8, flexDirection: 'row', alignItems: 'center', gap: 4,
               paddingHorizontal: Space.sm, paddingVertical: 3, borderRadius: 11, backgroundColor: c.photoPill },
  pillSmall: { left: 6, bottom: 6, paddingHorizontal: 6, paddingVertical: 2, gap: 3 },
  text:      { ...Type.caption, fontSize: 12, lineHeight: 15, fontWeight: '800', color: c.white },
  textSmall: { fontSize: 11, lineHeight: 14 },
});
