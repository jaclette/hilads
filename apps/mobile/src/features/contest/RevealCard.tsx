import { useEffect, useRef, useState } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { Button } from '@/ui';
import { track } from '@/services/analytics';
import { ShareSheet } from '@/features/share/ShareSheet';
import type { ShareContent } from '@/features/share/content';
import type { ContestReveal } from './contest';

/**
 * The teaser's answer (2026-12-10, slice 2), on top of the Trip tab for 7 days after the reveal (the season's photos
 * are just above, in the header): "It's Vietnam 🇻🇳", my guess right or not, how everyone guessed, the right answer
 * marked; a right guess can share "I guessed it!".
 */
export function RevealCard({ reveal, headline, startDate }: { reveal: ContestReveal; headline: string; startDate: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('me');
  const [shareContent, setShareContent] = useState<ShareContent | null>(null);
  const a = reveal.answer;
  const seen = useRef(false);
  useEffect(() => { if (!seen.current) { seen.current = true; track('teaser_reveal_viewed', { right: reveal.right }); } }, []); // eslint-disable-line react-hooks/exhaustive-deps
  if (!a) return null;
  const answer = `${a.label} ${a.emoji}`;
  const mine = reveal.options.find(o => o.key === reveal.myGuess);
  const pctRight = reveal.results.pct?.[a.key];
  const start = new Date(`${startDate}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'long', timeZone: 'UTC' });
  return (
    <View style={styles.card} testID="teaser-reveal">
      <Text style={styles.kicker}>{t('trip.reveal.kicker')}</Text>
      <Text style={styles.answer} accessibilityRole="header">{t('trip.bn.itsAnswer', { answer })}</Text>
      {reveal.right === true
        ? <Text style={[styles.you, styles.right]}>✓ {t('trip.reveal.right')}</Text>
        : mine ? <Text style={styles.you}>{t('trip.reveal.wrong', { guess: `${mine.emoji} ${mine.label}` })}</Text> : null}
      {pctRight != null && <Text style={styles.muted}>{t('trip.reveal.found', { pct: pctRight })}</Text>}
      {reveal.options.map(o => {
        const isMine = o.key === reveal.myGuess, isRight = o.key === a.key;
        const pct = reveal.results.pct?.[o.key];
        return (
          <View key={o.key} style={[styles.row, isMine && styles.rowMine, isRight && styles.rowRight]}
                accessible accessibilityLabel={`${o.label}${isRight ? ' ✓' : ''}${isMine ? `, ${t('trip.teaser.yourGuess')}` : ''}${pct != null ? `, ${pct}%` : ''}`}>
            {pct != null && <View style={[styles.fill, { width: `${pct}%` }]} />}
            <Text style={styles.rowText} numberOfLines={1}>{o.emoji} {o.label}{isRight ? ' ✓' : ''}{isMine ? ` · ${t('trip.teaser.yourGuess')}` : ''}</Text>
            {pct != null && <Text style={styles.rowPct}>{pct}%</Text>}
          </View>
        );
      })}
      {reveal.right === true && (
        <Button variant="secondary" icon="share-outline" label={t('trip.reveal.share')} testID="reveal-share"
                onPress={() => setShareContent({ type: 'teaser', photoUrl: null, theme: null, city: null, text: headline,
                                                  guess: null, answer, right: true, date: start })} />
      )}
      <ShareSheet content={shareContent} source="teaser_reveal" onClose={() => setShareContent(null)} />
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:   { gap: 8, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line, marginBottom: Space.md },
  kicker: { ...Type.label, fontWeight: '900', color: c.primaryText },
  answer: { fontSize: 30, lineHeight: 35, fontWeight: '900', color: c.text, letterSpacing: -0.4 },
  you:    { ...Type.body, fontWeight: '900', color: c.text },
  right:  { color: c.green },
  muted:  { ...Type.caption, color: c.muted },
  row:    { minHeight: 48, borderRadius: Radius.control, backgroundColor: c.bg, borderWidth: 1, borderColor: c.line, overflow: 'hidden',
            flexDirection: 'row', alignItems: 'center', paddingHorizontal: Space.md },
  rowMine:{ borderWidth: 2, borderColor: c.cta },
  rowRight:{ borderWidth: 2, borderColor: c.green },
  fill:   { position: 'absolute', left: 0, top: 0, bottom: 0, backgroundColor: c.bg3 },
  rowText:{ ...Type.body, fontWeight: '800', color: c.text, flex: 1 },
  rowPct: { ...Type.body, fontWeight: '900', color: c.text, fontVariant: ['tabular-nums'] },
});
