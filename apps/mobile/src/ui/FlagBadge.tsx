import { View, StyleSheet } from 'react-native';
import { type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { CityFlag } from './CityName';

/**
 * A person's flag on their avatar (2026-12-07): bottom-left, the country of their current city (never a nationality), the
 * same flag as People › World with a ring in the ground colour so it reads on any photo. Nothing without a country.
 */
export function FlagBadge({ country, size = 18 }: { country: string | null | undefined; size?: number }) {
  const styles = useThemedStyles(makeStyles);
  if (!country) return null;
  return (
    <View style={styles.badge} pointerEvents="none">
      <CityFlag country={country} size={size} />
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  badge: { position: 'absolute', left: -1, bottom: 0, padding: 2, borderRadius: 4, backgroundColor: c.bg },
});
