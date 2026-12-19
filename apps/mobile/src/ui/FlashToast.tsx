import { useEffect, useState, useSyncExternalStore } from 'react';
import { Text, StyleSheet } from 'react-native';
import Animated, { FadeInDown, FadeOut } from 'react-native-reanimated';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';

/**
 * A short confirmation over any screen ("Profile saved", 2026-12-19): flash(text) from anywhere, shown
 * near the bottom for FLASH_MS, read by screen readers (polite). Mounted once in the root layout.
 */
const FLASH_MS = 2200;
let message: { text: string; id: number } | null = null;
let seq = 0;
const listeners = new Set<() => void>();
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };

export function flash(text: string) {
  message = { text, id: ++seq };
  listeners.forEach(l => l());
}

export function FlashToast() {
  const styles = useThemedStyles(makeStyles);
  const insets = useSafeAreaInsets();
  const m = useSyncExternalStore(subscribe, () => message, () => message);
  const [shown, setShown] = useState<{ text: string; id: number } | null>(null);
  useEffect(() => {
    if (!m) return;
    setShown(m);
    const id = setTimeout(() => setShown(s => (s?.id === m.id ? null : s)), FLASH_MS);
    return () => clearTimeout(id);
  }, [m]);
  if (!shown) return null;
  return (
    <Animated.View key={shown.id} entering={FadeInDown.duration(200)} exiting={FadeOut.duration(200)} pointerEvents="none"
                   style={[styles.toast, { bottom: insets.bottom + 96 }]} accessibilityLiveRegion="polite" accessibilityRole="alert">
      <Text style={styles.text} maxFontSizeMultiplier={1.4}>{shown.text}</Text>
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  toast: { position: 'absolute', alignSelf: 'center', maxWidth: '86%', backgroundColor: c.text, borderRadius: Radius.full,
           paddingHorizontal: Space.lg, paddingVertical: Space.md },
  text:  { ...Type.body, fontWeight: '700', color: c.bg },
});
