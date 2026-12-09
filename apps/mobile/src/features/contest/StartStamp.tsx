import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { dayMonth } from './contest';

/**
 * The contest's start as a round postmark (2026-12-10, owner: February 1 is the main date), in the style of Today's
 * "PLAYED" stamp: a solid ring, a dashed inner ring, tilted, "STARTS" over "FEB 1" in the reader's language. Fixed colors
 * (it sits on photos and on the orange card, the same in light and dark). lg: the Trip header; sm: the Today card.
 */
export function StartStamp({ date, size = 'lg' }: { date: string; size?: 'lg' | 'sm' }) {
  const { t, i18n } = useTranslation('me');
  const d = size === 'lg' ? 78 : 52;
  const when = dayMonth(date, i18n.language, 'short').replace(/\.$/, '').toUpperCase();
  const label = `${t('trip.teaser.stampStarts')} · ${when}`;
  return (
    <View style={[styles.ring, { width: d, height: d, borderRadius: d / 2 }]} accessible accessibilityLabel={label} testID="start-stamp">
      <View style={[styles.inner, { width: d - 8, height: d - 8, borderRadius: (d - 8) / 2 }]}>
        <Text style={[styles.top, { fontSize: size === 'lg' ? 9 : 7 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} allowFontScaling={false}>
          {t('trip.teaser.stampStarts').toUpperCase()}
        </Text>
        <Text style={[styles.date, { fontSize: size === 'lg' ? 15 : 10.5 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.55} allowFontScaling={false}>
          {when}
        </Text>
      </View>
    </View>
  );
}

const INK = '#C2410C';
const styles = StyleSheet.create({
  ring:  { borderWidth: 2.5, borderColor: INK, backgroundColor: 'rgba(255,255,255,0.95)', alignItems: 'center', justifyContent: 'center', transform: [{ rotate: '-12deg' }],
           shadowColor: '#000', shadowOpacity: 0.2, shadowRadius: 4, shadowOffset: { width: 0, height: 2 }, elevation: 3 },
  inner: { borderWidth: 1.2, borderStyle: 'dashed', borderColor: INK, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 },
  top:   { fontWeight: '800', letterSpacing: 0.5, color: INK },
  date:  { fontWeight: '900', color: INK, marginTop: 1 },
});
