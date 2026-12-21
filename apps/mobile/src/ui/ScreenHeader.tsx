import type { ReactNode } from 'react';
import { Keyboard, Pressable, Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Spacing, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Ionicons } from '@expo/vector-icons';
import { Tappable } from './Tappable';
import { IconButton } from './IconButton';
import { HeaderArt, type HeaderArtKind } from './HeaderArt';
import { goBack } from '@/lib/nav';
import { SeasonalHeaderDecor } from '@/features/event/SeasonalArt';

/**
 * Screen header. "back" (pushed screens): round back button and the title.
 * "tab" (a tab's own header): the large title, no back. `right` holds the
 * header's buttons. `compact` uses the smaller title (long names, a spot).
 * `subtitle` (a tab's, or under a back header's title): a one-line muted line under the title, two lines at
 * most on small screens (SPEC 9.1). `art` (tab only): the screen's line
 * drawing on the header's right, left of its buttons (decorative).
 */
export function ScreenHeader({ title, subtitle, subtitleLead, onSubtitlePress, subtitleA11y, art, variant = 'back', right, onBack, compact = false, testID,
                               titleArt, beside, below }: {
  title: string;
  /** The title shaped like the screen's object (a speech bubble, a stamp: TitleShapes). Screen readers get `title`. */
  titleArt?: ReactNode;
  /** With titleArt: next to it, between it and the buttons (the Hi screen's hellos and "N here now"). */
  beside?: ReactNode;
  /** With titleArt: lines under the title row, above the subtitle (a chat's hellos or its one-line description). */
  below?: ReactNode;
  subtitle?: string;
  /** Before the subtitle (the Hi header's stacked faces); with onSubtitlePress the line becomes a button with a chevron. */
  subtitleLead?: ReactNode;
  onSubtitlePress?: () => void;
  subtitleA11y?: string;
  art?: HeaderArtKind;
  variant?: 'back' | 'tab';
  right?: ReactNode;
  onBack?: () => void;
  compact?: boolean;
  /** Marks the screen for the UI tests (.maestro). */
  testID?: string;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  // The plain title for screen readers, over the drawn one.
  const artTitle = titleArt ? (
    <View style={beside ? styles.artFixed : styles.artShrink} accessible accessibilityRole="header" accessibilityLabel={title} testID="header-title">
      {titleArt}
    </View>
  ) : null;
  const subtitleLine = !subtitle ? null : onSubtitlePress ? (
    <Tappable onPress={onSubtitlePress} style={styles.subtitleBtn} hitSlop={{ top: 0, bottom: 10, left: 4, right: 8 }} accessibilityRole="button"
              accessibilityLabel={subtitleA11y ?? subtitle} testID="header-subtitle">
      {subtitleLead}
      <Text style={[styles.subtitle, styles.subtitleLink]} numberOfLines={2} maxFontSizeMultiplier={1.4}>{subtitle}</Text>
      <Ionicons name="chevron-forward" size={14} color={colors.primaryText} />
    </Tappable>
  ) : <Text style={styles.subtitle} numberOfLines={1} maxFontSizeMultiplier={1.4}>{subtitle}</Text>;
  if (variant === 'tab' && artTitle) {
    return (
      <View style={styles.tabArt} testID={testID}>
        {artTitle}
        <View style={styles.artSlot} pointerEvents="none"><SeasonalHeaderDecor /></View>
        {right}
      </View>
    );
  }
  if (variant === 'back' && artTitle) {
    return (
      <View style={styles.artWrap}>
        <Pressable style={styles.artRow} testID={testID} onPress={Keyboard.dismiss} accessible={false}>
          <IconButton icon="chevron-back" onPress={onBack ?? goBack} label={t('back')} testID="header-back" />
          {artTitle}
          {beside ? <View style={styles.beside}>{beside}</View> : <View style={styles.spacer} />}
          {right}
        </Pressable>
        {(!!below || !!subtitleLine) && (
          <View style={styles.under}>
            {below}
            {!!subtitleLine && <View style={styles.underLine}>{subtitleLine}</View>}
          </View>
        )}
      </View>
    );
  }
  if (variant === 'tab') {
    return (
      <View style={styles.tab} testID={testID}>
        <View style={styles.tabText}>
          <Text style={styles.tabTitle} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.5} accessibilityRole="header">{title}</Text>
          {!!subtitle && <Text style={styles.subtitle} numberOfLines={2}>{subtitle}</Text>}
        </View>
        {/* The drawing ends where the buttons start: never behind them. */}
        <View style={styles.artSlot} pointerEvents="none">{art && <HeaderArt kind={art} />}<SeasonalHeaderDecor /></View>
        {right}
      </View>
    );
  }
  return (
    // A tap on the header (outside the form) closes the keyboard (the keyboard rule).
    <Pressable style={styles.back} testID={testID} onPress={Keyboard.dismiss} accessible={false}>
      <IconButton icon="chevron-back" onPress={onBack ?? goBack} label={t('back')} testID="header-back" />
      {title && subtitle ? (
        // A live line under the title (the Hi chat: "12 here now · 348 members").
        <View style={styles.titleBox}>
          {/* A plain vertical stack: the title at its natural height (never flex: 1 here, which collapses it to
              zero in a column and let the line below draw over it), then the line 2 px below. Grows with the font. */}
          <Text style={[styles.titleStacked, compact && styles.titleCompact]} numberOfLines={1} maxFontSizeMultiplier={1.5} accessibilityRole="header" testID="header-title">{title}</Text>
          {subtitleLine}
        </View>
      ) : title ? <Text style={[styles.title, compact && styles.titleCompact]} numberOfLines={2} maxFontSizeMultiplier={1.5} accessibilityRole="header" testID="header-title">{title}</Text>
             : <Text style={styles.spacer} testID="header-title"> </Text>}
      {right}
    </Pressable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  back:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingHorizontal: Spacing.md, paddingVertical: Space.sm },
  titleBox:     { flex: 1, minWidth: 0, justifyContent: 'center', gap: Space.xxs },
  titleStacked: { fontSize: FontSizes.lg, lineHeight: 27, fontWeight: '800', color: c.text },
  title:        { flex: 1, fontSize: FontSizes.lg, fontWeight: '800', color: c.text },
  titleCompact: { fontSize: FontSizes.md, fontWeight: '800' },
  spacer:       { flex: 1 },
  tab:          { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: Spacing.md, paddingTop: Space.md, paddingBottom: Space.sm, overflow: 'hidden' },
  tabText:      { flexShrink: 1, gap: Space.xxs, zIndex: 1 },
  // A gap before the buttons (2026-12-02 Passport critique): the drawing no longer touches the first icon.
  artSlot:      { alignSelf: 'stretch', flexGrow: 1, flexShrink: 0, minWidth: 0, marginVertical: -10, marginRight: Space.md },
  tabTitle:     { fontSize: FontSizes.title, fontWeight: '800', color: c.text, letterSpacing: -0.3 },
  subtitle:     { fontSize: FontSizes.sm, lineHeight: 19, fontWeight: '500', color: c.muted },
  subtitleBtn:  { flexDirection: 'row', alignItems: 'center', gap: Space.xs, alignSelf: 'flex-start', maxWidth: '100%', minHeight: 24 },
  subtitleLink: { flexShrink: 1, fontWeight: '700', color: c.text },
  // A drawn title (titleArt, 2026-12-21): the row, then the lines under it (docs/mockups/screen-titles.html).
  artWrap:      { paddingHorizontal: Spacing.md, paddingTop: Space.sm, paddingBottom: Space.sm },
  artRow:       { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  artShrink:    { flexShrink: 1, minWidth: 0 },
  artFixed:     { flexShrink: 0 },
  beside:       { flex: 1, minWidth: 0 },
  under:        { marginTop: Space.md, gap: Space.sm },
  underLine:    { minHeight: 24, justifyContent: 'center' },
  tabArt:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Spacing.md, paddingTop: Space.lg, paddingBottom: Space.md, overflow: 'hidden' },
});
