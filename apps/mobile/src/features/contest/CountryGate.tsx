import { useEffect, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Card } from '@/ui';
import { countryName } from '@/features/compare/HomeCityPicker';
import type { ContestOverview } from './contest';

/**
 * Excluded countries (2026-12-09): where this person seems to live is in the season's list, so the contest says "not
 * available in your country" instead of its join / "I'm in" buttons. "I live elsewhere" brings the buttons back for this
 * app session: the declaration at join decides (the server refuses an excluded country). The game never changes.
 */
let elsewhere = false;
const listeners = new Set<(v: boolean) => void>();

export function useCountryGate(data: ContestOverview | null): { gated: boolean; country: string | null; liveElsewhere: () => void } {
  const [away, setAway] = useState(elsewhere);
  useEffect(() => { listeners.add(setAway); return () => { listeners.delete(setAway); }; }, []);
  const country = data?.countryGate?.country ?? null;
  return {
    gated: !!country && !away,
    country,
    liveElsewhere: () => { elsewhere = true; listeners.forEach(l => l(true)); },
  };
}

export function CountryGateCard({ country, onElsewhere }: { country: string; onElsewhere: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  return (
    <View testID="trip-country-gate"><Card style={styles.card}>
      <Ionicons name="earth-outline" size={28} color={colors.muted} />
      <Text style={styles.title} accessibilityRole="header">{t('trip.gate.title')}</Text>
      <Text style={styles.text}>{t('trip.gate.text', { country: countryName(country, i18n.language) })}</Text>
      <Pressable onPress={onElsewhere} accessibilityRole="button" hitSlop={8} style={styles.link} testID="trip-country-elsewhere">
        <Text style={styles.linkText}>{t('trip.gate.elsewhere')}</Text>
        <Ionicons name="chevron-forward" size={IconSize.sm} color={colors.primaryText} />
      </Pressable>
    </Card></View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { padding: Space.md, gap: Space.sm, alignItems: 'center' },
  title:    { ...Type.label, color: c.text, textAlign: 'center' },
  text:     { ...Type.body, color: c.muted, textAlign: 'center' },
  link:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minHeight: 44 },
  linkText: { ...Type.label, fontWeight: '800', color: c.primaryText },
});
