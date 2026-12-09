import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { stampDate } from './stampDate';

/**
 * The contest's start as a round postmark (2026-12-10, owner), in the style of Today's "PLAYED" stamp: a solid ring, a
 * dashed inner ring, tilted, three lines "STARTS / FEB 1 / 2027" in the reader's language (the standard short month,
 * stampDate). Each line has its own width inside the inner ring and shrinks to fit it, in every language. Fixed colors
 * (it sits on the teaser's paper card, the same in light and dark). lg: the Trip header; sm: the Today card.
 */
export function StartStamp({ date, size = 'lg' }: { date: string; size?: 'lg' | 'sm' }) {
  const { t, i18n } = useTranslation('me');
  const d = size === 'lg' ? 84 : 64;
  const inner = d - 9;
  const { day, year } = stampDate(date, i18n.language);
  const top = t('trip.teaser.stampStarts').toUpperCase();
  // The lines' widths: the inner ring's chord at their height (the middle one is the widest).
  const line = (text: string, w: number, font: number, bold: boolean) => (
    <Text style={[styles.line, { width: inner * w, fontSize: font, lineHeight: Math.round(font * 1.25), fontWeight: bold ? '900' : '800' }]}
          numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.4} allowFontScaling={false}>{text}</Text>
  );
  return (
    <View style={[styles.ring, { width: d, height: d, borderRadius: d / 2 }]} accessible accessibilityLabel={`${top} ${day} ${year}`} testID="start-stamp">
      <View style={[styles.inner, { width: inner, height: inner, borderRadius: inner / 2 }]}>
        {line(top, 0.7, inner * 0.13, false)}
        {line(day, 0.86, inner * 0.22, true)}
        {line(year, 0.62, inner * 0.13, false)}
      </View>
    </View>
  );
}

const INK = '#C2410C';
const styles = StyleSheet.create({
  ring:  { borderWidth: 2.5, borderColor: INK, backgroundColor: 'rgba(255,255,255,0.96)', alignItems: 'center', justifyContent: 'center', transform: [{ rotate: '-12deg' }],
           shadowColor: '#000', shadowOpacity: 0.2, shadowRadius: 4, shadowOffset: { width: 0, height: 2 }, elevation: 3 },
  inner: { borderWidth: 1.2, borderStyle: 'dashed', borderColor: INK, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  line:  { color: INK, textAlign: 'center', letterSpacing: 0.3, includeFontPadding: false },
});
