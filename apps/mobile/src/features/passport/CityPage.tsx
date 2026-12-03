import { Text, View, StyleSheet, type StyleProp, type TextStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, Elevation, type ThemeColors } from '@/constants';
import { Tappable } from '@/ui/Tappable';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { THEME_KEYS, themeName } from '@/features/daily/themes';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor, tint } from '@/ui/joy';
import type { DailyLocalPassProgress, DailyTheme, DailyThemeKey, StampLevels } from '@/types';
import { LevelPips, StampArt } from './StampArt';
import { CityFlag } from '@/ui';

// Each stamp sits at its own slight angle, like a real passport (passport.html).
const ROTATION = [-6, 5, -3, 7, -5, 4, -7];

/**
 * One city page of the Passport (SPEC 9.7, V3 polish 6): the 7 theme stamps,
 * each in its theme's color like real ink (a dashed inner ring, its own
 * angle, the date it was earned in tiny type; a tap opens the photo that
 * earned it), the missing ones dashed grey with their icon, then the Local
 * Pass apart: a gold row, the reward of the 7. A hint links the next missing
 * stamp to today's theme. "N of 7" counts the 7 themes only.
 */
export function CityPage({ cityName, country, themes, stamps, total = 7, earned, todayTheme, tomorrowTheme, width, onStamp, levels, onOpenStamp, onOpenLevels, nearHint = true }: {
  cityName: string;
  country?: string | null;
  themes: DailyThemeKey[];
  stamps?: DailyLocalPassProgress['stamps'];
  total?: number;
  earned: boolean;
  todayTheme: DailyThemeKey | null;
  tomorrowTheme: DailyTheme | null;
  width?: number;
  /** A stamp tapped: the photo that earned it (an older server, no levels). */
  onStamp?: (s: { date: string; proofId: string }) => void;
  /** Levelling stamps (2026-12-03): each stamp's level and plays, the Local Pass tier. */
  levels?: StampLevels | null;
  /** A stamp tapped (with levels): its own screen. */
  onOpenStamp?: (theme: DailyThemeKey) => void;
  onOpenLevels?: () => void;
  /** "1 more" on the stamp closest to its level: my own page only (another player's reads as an instruction to me). */
  nearHint?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('me');
  const have = new Set(themes);
  const todayMissing = todayTheme !== null && !have.has(todayTheme);
  const hint = earned || have.size >= total ? t('passport.hintPass')
    : todayMissing ? t('passport.hintToday', { theme: themeName(todayTheme!, { city: cityName }) })
    : tomorrowTheme && tomorrowTheme.key !== 'special' ? t('passport.hintTomorrow', { theme: themeName(tomorrowTheme.key, { city: cityName }) })
    : null;
  // The near goal: the earned stamp closest to its next level (fewest plays left, then the lowest level).
  const near = levels && nearHint ? THEME_KEYS.filter(k => (levels.stamps[k]?.level ?? 0) > 0 && (levels.stamps[k]?.level ?? 0) < 5)
    .sort((a, b) => (levels.stamps[a]!.toNext - levels.stamps[b]!.toNext) || (levels.stamps[a]!.level - levels.stamps[b]!.level))[0] ?? null : null;
  const day = (date: string) => new Date(`${date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', timeZone: 'UTC' });

  return (
    <View style={[styles.page, width ? { width } : null]} accessibilityLabel={t('passport.pageA11y', { city: cityName, count: have.size })}>
      <View style={styles.head}>
        <View style={styles.cityRow}>
          <CityFlag country={country} />
          <Text style={styles.city} numberOfLines={1}>{cityName}</Text>
        </View>
        <Text style={styles.count}>{t('passport.stampsOf', { count: have.size, total })}</Text>
      </View>
      {hint && <Text style={styles.hint}>{hint}</Text>}
      <View style={styles.grid}>
        {THEME_KEYS.map((k, i) => {
          const stamped = have.has(k);
          const next = !stamped && k === todayTheme;
          const tc = themeColor(k);
          const ink = mode === 'dark' ? tc.textDark : tc.textLight;
          // The ring: the theme's tone by day, its light shade at night (the dark tones fade on the night ground, 2026-12-01).
          const ring = mode === 'dark' ? tc.textDark : tc.line ?? tc.fill;
          const earnedBy = stamps?.[k] ?? null;
          const lv = levels?.stamps[k] ?? null;
          if (levels && lv) {
            const isNear = k === near;
            const label = themeName(k, { city: cityName });
            return (
              <View key={k} style={styles.cell}>
                <Tappable onPress={() => onOpenStamp?.(k)} accessibilityRole="button" testID="passport-stamp" disabled={!onOpenStamp}
                          accessibilityLabel={`${label}, ${t('passport.levels.level', { level: lv.level })}, ${t('passport.levels.times', { count: lv.plays })}`}>
                  <StampArt theme={k} level={lv.level} highlight={next} rotate={lv.level > 0 ? ROTATION[i] : 0} />
                </Tappable>
                <StampLabel text={label} style={[styles.label, lv.level === 0 && !next && styles.labelOff]} />
                {lv.level > 0 && <LevelPips theme={k} level={lv.level} />}
                {lv.level > 0 && (
                  <Text style={[styles.date, isNear && styles.nearText]} maxFontSizeMultiplier={1.3}>
                    {isNear ? t('passport.levels.more', { count: lv.toNext }) : t('passport.levels.times', { count: lv.plays })}
                  </Text>
                )}
              </View>
            );
          }
          const body = stamped ? (
            <View style={[styles.stamp, { borderColor: ring, backgroundColor: tint(tc.fill, 0.22), transform: [{ rotate: `${ROTATION[i]}deg` }] }]}>
              <View style={[styles.stampInner, { borderColor: ring }]}><ThemeIcon theme={k} size={22} color={ink} /></View>
            </View>
          ) : (
            <View style={[styles.empty, next && { borderColor: ring }]}>
              <ThemeIcon theme={k} size={22} color={next ? ink : colors.mutedDim} />
            </View>
          );
          return (
            <View key={k} style={styles.cell}>
              {earnedBy && onStamp ? (
                <Tappable onPress={() => onStamp(earnedBy)} accessibilityRole="button" testID="passport-stamp"
                          accessibilityLabel={`${themeName(k, { city: cityName })}, ${day(earnedBy.date)}`}>{body}</Tappable>
              ) : body}
              <StampLabel text={themeName(k, { city: cityName })} style={[styles.label, !stamped && !next && styles.labelOff]} />
              {earnedBy && <Text style={styles.date} maxFontSizeMultiplier={1.3}>{day(earnedBy.date)}</Text>}
            </View>
          );
        })}
      </View>
      {/* The Local Pass: the reward of the 7 stamps, never an 8th one. With levels: its tier and the way to the next. */}
      {levels && levels.tier > 0 ? (
        <Tappable style={[styles.pass, styles.passOn, styles.passCol]} onPress={onOpenLevels} disabled={!onOpenLevels} accessibilityRole="button" testID="passport-pass-levels">
          <View style={styles.passRow}>
            <View style={[styles.seal, styles.sealOn]}><Ionicons name="ribbon" size={26} color={colors.gold} /></View>
            <View style={styles.passBody}>
              <Text style={styles.passTitle}>{t('passport.localPass')}</Text>
              <Text style={styles.tierName}>{t(`passport.levels.tier.${levels.tierKey}`)}</Text>
            </View>
            {onOpenLevels && <Ionicons name="chevron-forward" size={18} color={colors.muted} />}
          </View>
          {levels.nextTier ? (
            <>
              <View style={styles.bar}><View style={[styles.barFill, { width: `${Math.round((levels.nextTier.at / 7) * 100)}%` }]} /></View>
              <Text style={styles.passSub}>
                {t('passport.levels.atLevel', { at: levels.nextTier.at, level: levels.nextTier.tier })}
                {levels.nextTier.missing[0] ? `. ${t('passport.levels.toTier', { count: levels.nextTier.missing[0].more,
                  theme: themeName(levels.nextTier.missing[0].theme, { city: cityName }), tier: t(`passport.levels.tier.${levels.nextTier.key}`) })}` : ''}
              </Text>
            </>
          ) : <Text style={styles.passSub}>{t('passport.levels.topTier')}</Text>}
        </Tappable>
      ) : (
      <View style={[styles.pass, earned && styles.passOn]}>
        <View style={[styles.seal, earned && styles.sealOn]}>
          <Ionicons name={earned ? 'ribbon' : 'ribbon-outline'} size={26} color={colors.gold} />
        </View>
        <View style={styles.passBody}>
          <Text style={styles.passTitle}>{t('passport.localPass')}</Text>
          <Text style={styles.passSub}>{earned ? t('passport.passEarned', { city: cityName }) : t('passport.passToGo', { count: Math.max(0, total - have.size) })}</Text>
        </View>
      </View>
      )}
    </View>
  );
}

const SIZE = 58;

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // A passport page (design pass): the hero radius, a hairline in the ticket's warm line, the resting elevation.
  page:      { padding: Space.lg, gap: Space.md, borderRadius: Radius.hero, borderWidth: 1, borderColor: c.ticketLine, backgroundColor: c.bg2, ...Elevation(c, 'rest') },
  // At large text sizes the count drops under the city instead of cutting its name.
  head:      { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'baseline', justifyContent: 'space-between', columnGap: Space.sm, rowGap: Space.xxs },
  cityRow:   { flexGrow: 1, flexShrink: 1, flexDirection: 'row', alignItems: 'center', gap: Space.sm, minWidth: 120 },
  city:      { flexShrink: 1, ...Type.title, color: c.text },
  count:     { ...Type.caption, color: c.muted },
  hint:      { ...Type.caption, fontWeight: '500', color: c.text },
  grid:      { flexDirection: 'row', flexWrap: 'wrap', rowGap: Space.lg },
  cell:      { width: '25%', alignItems: 'center', gap: Space.xs },
  stamp:     { width: SIZE, height: SIZE, borderRadius: SIZE / 2, borderWidth: 2.5, alignItems: 'center', justifyContent: 'center' },
  // The ink's inner ring, dashed like a real rubber stamp.
  stampInner:{ width: SIZE - 12, height: SIZE - 12, borderRadius: (SIZE - 12) / 2, borderWidth: 1.5, borderStyle: 'dashed',
               alignItems: 'center', justifyContent: 'center' },
  empty:     { width: SIZE, height: SIZE, borderRadius: SIZE / 2, borderWidth: 2, borderStyle: 'dashed', borderColor: c.line,
               alignItems: 'center', justifyContent: 'center' },
  label:     { ...Type.caption, fontWeight: '700', color: c.text, textAlign: 'center', paddingHorizontal: Space.xxs },
  labelOff:  { fontWeight: '600', color: c.muted },
  date:      { ...Type.caption, fontWeight: '600', color: c.muted },
  pass:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.lg, borderRadius: Radius.card, borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.gold },
  passOn:    { borderStyle: 'solid', borderWidth: 2.5, backgroundColor: tint(c.medalGold, 0.16) },
  seal:      { width: 48, height: 48, borderRadius: 24, borderWidth: 2, borderStyle: 'dashed', borderColor: c.gold, alignItems: 'center', justifyContent: 'center' },
  sealOn:    { borderStyle: 'solid', borderWidth: 3, backgroundColor: tint(c.medalGold, 0.22) },
  passBody:  { flex: 1, gap: Space.xxs },
  passCol:   { flexDirection: 'column', alignItems: 'stretch', gap: Space.sm },
  passRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  tierName:  { ...Type.title, color: c.text },
  bar:       { height: 6, borderRadius: 3, backgroundColor: tint(c.medalGold, 0.25), overflow: 'hidden' },
  barFill:   { height: 6, borderRadius: 3, backgroundColor: c.gold },
  nearText:  { color: c.primaryText, fontWeight: '800' },
  passTitle: { ...Type.label, color: c.gold },
  passSub:   { ...Type.caption, fontWeight: '600', color: c.text },
});

/**
 * A stamp's name in its quarter-width cell (2026-12-02 critique, the Whole Words rule): one word ("Geheimtipp") stays
 * on one line and shrinks to fit rather than splitting mid-word; several words wrap between words on two lines.
 */
function StampLabel({ text, style }: { text: string; style: StyleProp<TextStyle> }) {
  const oneWord = !/\s/.test(text.trim());
  return oneWord
    ? <Text style={style} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} maxFontSizeMultiplier={1.3}>{text}</Text>
    : <Text style={style} numberOfLines={2} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.3}>{text}</Text>;
}
