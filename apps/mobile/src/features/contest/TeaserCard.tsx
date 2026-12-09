import { useState, type ReactNode } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { Ionicons } from '@expo/vector-icons';
import Svg, { Path } from 'react-native-svg';
import { plain } from '@/ui/joy';
import { TeaserPostcards } from './TeaserPostcards';

/**
 * The guessing teaser's card (2026-12-10, owner: direction A, "the event of the season, playful"): ONE design in two
 * sizes, the same object on Today and on the Trip screen, in the app's postcard language. Large: three tilted postcards
 * (the three options, a "?" sticker on each) on a peach paper card, a dotted plane path to the start stamp, the headline
 * with its key word under a yellow marker ("*word*" in Admin's texts), the countdown in a chip, the action as a raised
 * button. Small: three tiny postcards, the line, the chip, the action. Fixed colors (a printed object): the same in light
 * and dark. No picture of one destination alone, ever.
 */
export const TEASER_PAPER = ['#FFF3E6', '#FFD7BC'] as const;
const INK = '#2B1A12';
const MARKER = '#FFD84A';

export function TeaserCard({ size, height, bandHeight, tag, test, title, marked, sub, chip, action, progress, stamp, flags, testID }: {
  /** height: a fixed card (Today). bandHeight instead: the postcards at that height and the card as tall as its text (the Trip header). */
  size: 'large' | 'small'; height?: number; bandHeight?: number; tag?: string | null; test?: string | null;
  /** The headline, plain; marked: the same with its "*word*" marks (drawn under the marker). */
  title: string; marked?: string | null;
  /** The line under the headline (the Trip header). */
  sub?: string | null;
  /** The countdown ("Answer in 23d"), in a chip. */
  chip?: string | null;
  /** The start-date postmark (StartStamp), top right (large only). */
  stamp?: ReactNode;
  /** The options' flags (a b c): the stickers flip to them on tap. */
  flags?: string[] | null;
  action?: ReactNode; progress?: number | null; testID?: string;
}) {
  const [w, setW] = useState(0);
  const auto = size === 'large' && bandHeight !== undefined;
  const stageH = bandHeight ?? 132;
  const stampD = auto ? 84 : 64;
  const fanTop = tag || test ? 24 : 12;
  const fanW = Math.min(w * (auto ? 0.68 : 0.66), 320);
  return (
    <View style={[styles.card, size === 'small' ? styles.small : null, auto ? null : { height }]} testID={testID}
          onLayout={e => setW(e.nativeEvent.layout.width)}>
      <LinearGradient colors={TEASER_PAPER} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={StyleSheet.absoluteFill} />
      {size === 'large' ? (
        <>
          <View style={{ height: stageH }}>
            {w > 0 && (
              <>
                {!!stamp && <PlanePath x1={12 + fanW - 8} y1={fanTop + stageH * 0.28} x2={w - 12 - stampD} y2={14 + stampD * 0.55} w={w} h={stageH} />}
                <View style={{ position: 'absolute', left: 12, top: fanTop }}>
                  <TeaserPostcards width={fanW} height={stageH - fanTop - 2} flags={flags} />
                </View>
              </>
            )}
            {!!stamp && <View style={styles.stampAt} pointerEvents="none">{stamp}</View>}
            {(!!tag || !!test) && (
              <View style={styles.tagRow} pointerEvents="none">
                {!!tag && <Text style={styles.tag} numberOfLines={1}>{tag.toUpperCase()}</Text>}
                {!!test && <Text style={styles.test}>{test}</Text>}
              </View>
            )}
          </View>
          <View style={[styles.text, auto && styles.textAuto]}>
            <Marked text={marked || title} style={auto ? styles.titleBig : styles.title} lines={auto ? 3 : 2} />
            {!!sub && <Text style={styles.sub} numberOfLines={4} maxFontSizeMultiplier={1.25}>{sub}</Text>}
            {(!!chip || !!action) && (
              <View style={styles.foot}>
                {chip ? <Chip text={chip} /> : <View />}
                {action}
              </View>
            )}
          </View>
        </>
      ) : (
        <>
          <View style={styles.mini}><TeaserPostcards width={56} height={50} mini /></View>
          <View style={{ flex: 1, gap: 3 }}>
            <Text style={styles.smallTitle} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.85} maxFontSizeMultiplier={1.2}>{plain(title)}</Text>
            {!!chip && <Chip text={chip} small />}
          </View>
          {!!test && <Text style={styles.test}>{test}</Text>}
          {action}
        </>
      )}
      {progress != null && (
        <View style={styles.bar} pointerEvents="none">
          <View style={{ width: `${Math.round(Math.max(0, Math.min(1, progress)) * 100)}%`, height: '100%', backgroundColor: '#E8532A' }} />
        </View>
      )}
    </View>
  );
}

/** The headline, its "*word*" under the yellow marker. */
function Marked({ text, style, lines }: { text: string; style: object; lines: number }) {
  const parts = text.split('*');
  return (
    <Text style={style} numberOfLines={lines} maxFontSizeMultiplier={1.25} accessibilityRole="header" accessibilityLabel={plain(text)}>
      {parts.map((p, i) => (i % 2 === 1 ? <Text key={i} style={styles.marker}>{`\u202F${p}\u202F`}</Text> : p))}
    </Text>
  );
}

/** The countdown chip ("⏱ Answer in 23d"), like the "+10 points" chips. */
function Chip({ text, small = false }: { text: string; small?: boolean }) {
  return (
    <View style={[styles.chip, small && styles.chipSmall]}>
      <Ionicons name="time-outline" size={small ? 11 : 13} color={INK} />
      <Text style={[styles.chipText, small && { fontSize: 11.5 }]} numberOfLines={1} maxFontSizeMultiplier={1.2}>{text}</Text>
    </View>
  );
}

/** The dotted flight path from the postcards to the stamp, a plane near its end. */
function PlanePath({ x1, y1, x2, y2, w, h }: { x1: number; y1: number; x2: number; y2: number; w: number; h: number }) {
  if (x2 - x1 < 24) return null;
  const d = `M ${x1} ${y1} C ${x1 + (x2 - x1) * 0.4} ${y1 - 34}, ${x2 - 28} ${y2 + 30}, ${x2} ${y2}`;
  return (
    <View style={StyleSheet.absoluteFill} pointerEvents="none">
      <Svg width={w} height={h}>
        <Path d={d} fill="none" stroke="#C2410C" strokeWidth={2} strokeDasharray="1 6" strokeLinecap="round" />
      </Svg>
      <Ionicons name="airplane" size={14} color="#C2410C" style={{ position: 'absolute', left: x2 - 20, top: y2 + 2, transform: [{ rotate: '-35deg' }] }} />
    </View>
  );
}

/** The card's action: a raised orange button with the action in words (both sizes). */
export function TeaserPill({ label, onPress, testID }: { label: string; onPress: () => void; testID?: string }) {
  return (
    <Pressable onPress={onPress} hitSlop={6} accessibilityRole="button" accessibilityLabel={label} testID={testID}
               style={({ pressed }) => [styles.pill, pressed && styles.pillPressed]}>
      <Text style={styles.pillText} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.8} maxFontSizeMultiplier={1.2}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card:     { borderRadius: 22, overflow: 'hidden' },
  small:    { borderRadius: 18, flexDirection: 'row', alignItems: 'center', gap: 10, paddingLeft: 8, paddingRight: 8 },
  stampAt:  { position: 'absolute', top: 10, right: 10 },
  tagRow:   { position: 'absolute', top: 10, left: 12, flexDirection: 'row', gap: 6, zIndex: 3 },
  tag:      { backgroundColor: INK, color: MARKER, fontSize: 10.5, fontWeight: '900', letterSpacing: 0.6, borderRadius: 7, overflow: 'hidden', paddingHorizontal: 7, paddingVertical: 3 },
  test:     { backgroundColor: '#2B1A12', color: '#FFFFFF', fontSize: 10, fontWeight: '900', borderRadius: 6, overflow: 'hidden', paddingHorizontal: 6, paddingVertical: 2 },
  text:     { flex: 1, justifyContent: 'flex-end', paddingHorizontal: 14, paddingBottom: 14, gap: 8 },
  textAuto: { flex: 0, paddingTop: 6, paddingBottom: 16 },
  title:    { fontSize: 18, lineHeight: 23, fontWeight: '900', color: INK },
  titleBig: { fontSize: 22, lineHeight: 27, fontWeight: '900', color: INK },
  marker:   { backgroundColor: MARKER, color: INK },
  sub:      { fontSize: 13, lineHeight: 18, fontWeight: '700', color: '#6B3A1E' },
  foot:     { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  chip:     { flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-start', backgroundColor: '#FFFFFF', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4, flexShrink: 1 },
  chipSmall:{ paddingHorizontal: 8, paddingVertical: 2 },
  chipText: { fontSize: 12.5, fontWeight: '800', color: INK, fontVariant: ['tabular-nums'], flexShrink: 1 },
  mini:     { width: 58, height: 52 },
  smallTitle: { fontSize: 14, lineHeight: 18, fontWeight: '900', color: INK },
  pill:     { backgroundColor: '#E8532A', borderRadius: 999, paddingHorizontal: 18, minHeight: 42, justifyContent: 'center', maxWidth: 150,
              borderBottomWidth: 3, borderBottomColor: '#B33A16' },
  pillPressed: { borderBottomWidth: 1, marginTop: 2 },
  pillText: { fontSize: 15, fontWeight: '900', color: '#FFFFFF' },
  bar:      { position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, backgroundColor: 'rgba(43,26,18,0.10)' },
});
