import { useState } from 'react';
import { ActivityIndicator, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Tappable } from '@/ui';
import type { WaveSource, WaveState } from '@/api/members';
import { useWave, waveLabelKey, type WelcomeFrom } from './wave';

/**
 * Wave 👋 (shared): `pill` is the row button ("👋 Wave" → "👋 Waved" → "Waved back 🎉"),
 * `badge` the small round 👋 on a Here now avatar. A pill that is done stays visible but
 * quiet; a mutual wave opens the "say hi in a chat" suggestion.
 */
export function WaveButton({ user, initial, source, variant = 'pill', welcome, welcomeFrom, onSent, iconWhenTight = false, testID }: {
  user: { id: string; displayName: string };
  initial: WaveState;
  source: WaveSource;
  variant?: 'pill' | 'badge';
  /** "Welcome" for a newcomer (Just landed): a wave in its own words. */
  welcome?: boolean;
  /** Where a welcome is sent from (the welcome_sent event). */
  welcomeFrom?: WelcomeFrom;
  /** After a wave went through (an extra analytics event). */
  onSent?: () => void;
  /** A narrow place (the Just landed cards): when the label would wrap (German, large text), the icon alone. */
  iconWhenTight?: boolean;
  testID?: string;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('members');
  const { state, busy, wave } = useWave(user, initial, source, welcomeFrom, onSent);
  const [tight, setTight] = useState(false);
  const done = state === 'sent' || state === 'mutual';
  const label = welcome && (state === 'none' || state === 'sent') ? t(state === 'none' ? 'welcome.cta' : 'welcome.done') : t(waveLabelKey(state));
  const a11y = welcome && state === 'none' ? t('welcome.a11y', { name: user.displayName }) : t(`wave.a11y.${state}`, { name: user.displayName });

  if (variant === 'badge') {
    return (
      <Tappable onPress={wave} disabled={state === 'sent'} style={[styles.badge, done && styles.badgeDone]} hitSlop={8}
                accessibilityRole="button" accessibilityLabel={a11y} accessibilityState={{ disabled: state === 'sent' }} testID={testID}>
        <Ionicons name={done ? 'checkmark' : 'hand-left-outline'} size={14} color={done ? colors.localText : colors.primaryOnTint} />
      </Tappable>
    );
  }
  return (
    <Tappable onPress={wave} disabled={state === 'sent'} style={[styles.pill, done ? styles.pillDone : state === 'received' ? styles.pillBack : null]}
              accessibilityRole="button" accessibilityLabel={a11y} accessibilityState={{ disabled: state === 'sent', busy }} testID={testID}>
      {busy ? <ActivityIndicator size="small" color={colors.primaryOnTint} /> : (
        <View style={styles.pillRow}>
          {/* An icon, not an emoji (Hi critique fix 4). */}
          <Ionicons name={done ? 'checkmark' : 'hand-left-outline'} size={15}
                    color={done ? colors.localText : state === 'received' ? colors.onPrimary : colors.primaryOnTint} />
          {!tight && (
            <Text style={[styles.pillText, done && styles.pillTextDone, state === 'received' && styles.pillTextBack]} numberOfLines={2} maxFontSizeMultiplier={1.3}
                  onTextLayout={iconWhenTight ? e => { if (e.nativeEvent.lines.length > 1) setTight(true); } : undefined}>{label}</Text>
          )}
        </View>
      )}
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  pill:         { minHeight: 34, minWidth: 76, paddingHorizontal: Space.md, borderRadius: Radius.control, alignItems: 'center', justifyContent: 'center',
                  backgroundColor: c.primaryTint },
  pillBack:     { backgroundColor: c.primary },
  pillDone:     { backgroundColor: c.localBg },
  pillRow:      { flexDirection: 'row', alignItems: 'center', gap: 4, flexShrink: 1 },
  pillText:     { ...Type.caption, fontWeight: '800', color: c.primaryOnTint, textAlign: 'center' },
  pillTextDone: { color: c.localText },
  pillTextBack: { color: c.onPrimary },
  badge:        { position: 'absolute', right: -4, bottom: -2, width: 24, height: 24, borderRadius: 12, alignItems: 'center', justifyContent: 'center',
                  backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
  badgeDone:    { backgroundColor: c.localBg, borderColor: c.localBg },
});
