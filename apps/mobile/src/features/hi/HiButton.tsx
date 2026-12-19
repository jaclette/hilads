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
import { hasNewPeople, newPeopleIn, useHiCounts } from './counts';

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
  // New people (2026-12-20): newcomers I haven't seen light the same dot (the number wins when there is one).
  const people = hasNewPeople(counts);
  const dot = counts.dot || people;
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
  const label = count > 0 ? t('hi.a11yCount', { count })
    : counts.dot && people ? `${t('hi.a11yNew')}, ${t('hi.a11yNewPeople')}`
    : people ? `${t('hi.title')}, ${t('hi.a11yNewPeople')}` : dot ? t('hi.a11yNew') : t('hi.title');

  // The dot is only new people (nothing unread): Hi opens on People, my city's scope when it has some.
  const press = () => {
    if (!people) { onPress(); return; }
    const onlyPeople = count === 0 && !counts.dot;
    const scope = newPeopleIn(counts, 'city') > 0 ? 'city' : 'world';
    track('hi_new_people_opened', { view: onlyPeople ? 'people' : 'chats', scope, city: newPeopleIn(counts, 'city'), world: newPeopleIn(counts, 'world'), unread: count });
    if (onlyPeople) router.push(`/chats?view=people&scope=${scope}` as never);
    else onPress();
  };

  return (
    <Pressable onPress={press} style={styles.round} accessibilityRole="button" accessibilityLabel={label} testID="header-hi">
      <Animated.View style={wiggle}><HiIcon size={24} /></Animated.View>
      {count > 0 ? (
        <View style={styles.badge}><Text style={styles.badgeText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{badgeCount(count)}</Text></View>
      ) : dot ? <View style={[styles.dot, !counts.dot && styles.dotPeople]} testID="header-hi-dot" /> : null}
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
  dotPeople: { backgroundColor: c.primary },   // only new people: orange
});
