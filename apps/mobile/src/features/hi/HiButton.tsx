import { useEffect, useRef } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Animated, { useAnimatedStyle, useReducedMotion, useSharedValue, withSequence, withTiming } from 'react-native-reanimated';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Border, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { badgeCount } from '@/features/messages/unread';
import { HiIcon } from './HiIcon';
import { useHiCounts } from './counts';

/**
 * The header's Hi button, on every tab, for members and guests: opens Hi (conversations and people).
 * A number = conversations waiting for me; a dot = new messages in the city or World chat; nothing
 * when everything is read. A tiny wiggle when something new arrives (none with Reduce Motion).
 */
export function HiButton({ onPress }: { onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const { count, dot } = useHiCounts();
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
  const label = count > 0 ? t('hi.a11yCount', { count }) : dot ? t('hi.a11yNew') : t('hi.title');

  return (
    <Pressable onPress={onPress} style={styles.round} accessibilityRole="button" accessibilityLabel={label} testID="header-hi">
      <Animated.View style={wiggle}><HiIcon size={24} /></Animated.View>
      {count > 0 ? (
        <View style={styles.badge}><Text style={styles.badgeText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{badgeCount(count)}</Text></View>
      ) : dot ? <View style={styles.dot} testID="header-hi-dot" /> : null}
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
});
