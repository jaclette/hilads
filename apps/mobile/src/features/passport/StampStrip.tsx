import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Tappable } from '@/ui';
import { FlagSticker } from '@/ui/joy';
import { shortCityName } from '@/i18n/cityName';
import { THEME_KEYS } from '@/features/daily/themes';
import { StampArt } from './StampArt';
import type { DailyLocalPassProgress } from '@/types';

/**
 * A player's stamps in one line (2026-12-03, profile critique): the city, the Local Pass tier (or "5 of 7"), the 7
 * stamps small at their level. A tap opens the full page. On someone else's profile, where the photos come first.
 */
export function StampStrip({ pass, onPress }: { pass: DailyLocalPassProgress; onPress?: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const { t: tp } = useTranslation('publicProfile');
  const city = shortCityName(pass.city.name ?? '');
  const have = new Set(pass.themes);
  const tierKey = pass.levels?.tierKey ?? (pass.earned ? 'stamped' : null);
  const line = tierKey ? `${t('passport.localPass')} · ${t(`passport.levels.tier.${tierKey}`)}` : tp('p2.stampsOf', { done: pass.done, total: pass.total, city });
  return (
    <Tappable style={styles.card} onPress={onPress} disabled={!onPress} accessibilityRole="button" testID="profile-stamps"
              accessibilityLabel={`${city}, ${line}`}>
      <View style={styles.head}>
        <FlagSticker country={pass.city.country} size={16} />
        <Text style={styles.city} numberOfLines={1}>{city}</Text>
        <View style={styles.tier}>
          {tierKey && <Ionicons name="ribbon" size={14} color={colors.gold} />}
          <Text style={styles.tierText}>{line}</Text>
        </View>
        {onPress && <Ionicons name="chevron-forward" size={18} color={colors.muted} />}
      </View>
      <View style={styles.row} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {THEME_KEYS.map(k => {
          const lv = pass.levels?.stamps[k]?.level ?? (have.has(k) ? 1 : 0);
          return <View key={k} style={styles.slot}><StampArt theme={k} level={lv} size={30} /></View>;
        })}
      </View>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, padding: Space.md, gap: Space.sm, minHeight: 44 },
  head:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs, flexWrap: 'wrap' },
  city:     { ...Type.label, color: c.text, flexShrink: 1 },
  tier:     { flexDirection: 'row', alignItems: 'center', gap: 3, flex: 1, justifyContent: 'flex-end' },
  tierText: { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.text, textAlign: 'right', flexShrink: 1 },
  row:      { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  slot:     { width: 40, height: 40, alignItems: 'center', justifyContent: 'center' },
});
