import { useEffect, useRef } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Animated, { useAnimatedStyle, useReducedMotion, useSharedValue, withSequence, withTiming } from 'react-native-reanimated';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Border, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { badgeCount } from '@/features/messages/unread';
import { HiIcon } from './HiIcon';
import { useRouter } from 'expo-router';
import { track } from '@/services/analytics';
import { newcomersOf, useHiCounts } from './counts';

/**
 * The header's Hi button, on every tab, for members and guests: opens Hi (conversations and people).
 * A number = conversations waiting for me; a dot = new messages in the city or World chat; nothing
 * when everything is read. A tiny wiggle when something new arrives (none with Reduce Motion).
 */
export function HiButton({ onPress }: { onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const router = useRouter();
  const counts = useHiCounts();
  const { count } = counts;
  const dot = counts.dot;
  // Newcomers first (2026-12-20): a gold badge (👋 + count) for new players to welcome; with a number for unread
  // conversations the number wins (both don't fit cleanly on the round button); next to the chats' dot it fits.
  const newcomers = newcomersOf(counts);
  const gold = newcomers > 0 && count === 0;
  const reduced = useReducedMotion();
  const tilt = useSharedValue(0);
  const prev = useRef({ count, dot });

  useEffect(() => {
    const was = prev.current;
    prev.current = { count, dot };
    if (reduced) return;
    if (count > was.count || (dot && !was.dot && count === 0)) {
      tilt.value = withSequence(withTiming(-12, { duration: 70 }), withTiming(10, { duration: 90 }),
                                withTiming(-6, { duration: 80 }), withTiming(0, { duration: 90 }));
    }
  }, [count, dot, reduced, tilt]);

  const wiggle = useAnimatedStyle(() => ({ transform: [{ rotate: `${tilt.value}deg` }] }));
  const base = count > 0 ? t('hi.a11yCount', { count }) : dot ? t('hi.a11yNew') : t('hi.title');
  const label = gold ? `${base}, ${t('hi.a11yNewcomers', { count: newcomers })}` : base;

  // With the gold badge: Hi opens on Chats, its newcomers row first.
  const press = () => {
    if (!gold) { onPress(); return; }
    track('hi_opened_newcomers', { newcomers, dot: counts.dot });
    router.push('/chats?view=chats' as never);
  };

  return (
    <Pressable onPress={press} style={styles.round} accessibilityRole="button" accessibilityLabel={label} testID="header-hi">
      <Animated.View style={wiggle}><HiIcon size={24} /></Animated.View>
      {count > 0 ? (
        <View style={styles.badge}><Text style={styles.badgeText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{badgeCount(count)}</Text></View>
      ) : dot ? <View style={styles.dot} testID="header-hi-dot" /> : null}
      {gold && (
        <View style={[styles.gold, dot && styles.goldLow]} testID="header-hi-newcomers">
          <Text style={styles.goldWave} maxFontSizeMultiplier={1}>👋</Text>
          <Text style={styles.goldText} numberOfLines={1} maxFontSizeMultiplier={1.2}>{newcomers > 9 ? '9+' : newcomers}</Text>
        </View>
      )}
    </Pressable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  round:     { width: 44, height: 44, borderRadius: Radius.full, borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2,
               alignItems: 'center', justifyContent: 'center' },
  badge:     { position: 'absolute', top: -4, right: -4, minWidth: 20, height: 20, paddingHorizontal: Space.xs, borderRadius: 10,
               backgroundColor: c.red, borderWidth: 2, borderColor: c.bg, alignItems: 'center', justifyContent: 'center' },
  badgeText: { fontSize: FontSizes.tiny, lineHeight: 14, fontWeight: '800', color: c.bg },
  dot:       { position: 'absolute', top: 2, right: 2, width: 12, height: 12, borderRadius: 6, backgroundColor: c.red, borderWidth: 2, borderColor: c.bg },
  gold:      { position: 'absolute', top: -6, right: -6, flexDirection: 'row', alignItems: 'center', gap: 1, height: 20, paddingHorizontal: 5,
               borderRadius: 10, backgroundColor: c.gold, borderWidth: 2, borderColor: c.bg },
  goldLow:   { top: undefined, bottom: -6 },   // under the chats' dot
  goldWave:  { fontSize: 10, lineHeight: 13 },
  goldText:  { fontSize: FontSizes.tiny, lineHeight: 14, fontWeight: '800', color: c.onGold },
});
