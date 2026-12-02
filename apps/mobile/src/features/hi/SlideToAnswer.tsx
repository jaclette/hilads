import { useEffect, useState } from 'react';
import { I18nManager, Text, StyleSheet, type LayoutChangeEvent } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import * as Haptics from 'expo-haptics';
import { Gesture, GestureDetector } from 'react-native-gesture-handler';
import Animated, {
  cancelAnimation, runOnJS, useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withRepeat, withSequence, withSpring, withTiming,
} from 'react-native-reanimated';
import { Radius, Space, Type } from '@/constants';
import { Tappable } from '@/ui';

/**
 * "Slide to answer" (2026-12-02, Hi's question card): a round white knob with an arrow at the start (left; right in
 * RTL), the label and three chevrons pointing the way. Dragging the knob to the end answers (a light haptic); let go
 * before and it springs back. A tap anywhere on the control answers too: the slide is a pleasure, not a requirement.
 * The drag starts on the knob only (the card's pager keeps its swipe everywhere else; it is locked while the knob
 * moves). An idle nudge of the knob and a chevron shimmer invite the gesture, none with reduce motion. For a screen
 * reader: one button, "Answer the question of the day".
 */
const KNOB = 44;
const PAD = 5;
const WHITE = '#FFFFFF';

export function SlideToAnswer({ label, a11yLabel, ink, onAnswer, onDragging, testID }: {
  label: string;
  a11yLabel: string;
  /** The arrow's colour on the white knob (the card's deep tone). */
  ink: string;
  onAnswer: () => void;
  /** The knob is held: the card pager stops scrolling until it is let go. */
  onDragging?: (held: boolean) => void;
  testID?: string;
}) {
  const reduced = useReducedMotion();
  const rtl = I18nManager.isRTL;
  const dir = rtl ? -1 : 1;
  const [width, setWidth] = useState(0);
  const max = Math.max(0, width - KNOB - PAD * 2);
  const x = useSharedValue(0);       // the drag, 0..max
  const nudge = useSharedValue(0);   // the idle invitation
  const shimmer = useSharedValue(0.45);

  useEffect(() => {
    if (reduced) { nudge.value = 0; shimmer.value = 0.8; return; }
    nudge.value = withRepeat(withSequence(withDelay(1800, withTiming(10, { duration: 260 })), withSpring(0, { damping: 6, stiffness: 180 })), -1);
    shimmer.value = withRepeat(withSequence(withTiming(1, { duration: 700 }), withTiming(0.45, { duration: 700 })), -1);
    return () => { cancelAnimation(nudge); cancelAnimation(shimmer); };
  }, [reduced]); // eslint-disable-line react-hooks/exhaustive-deps

  const done = () => {
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    onAnswer();
    // Back at the start once the chat has opened over it.
    setTimeout(() => { x.set(0); }, 600);
  };
  const hold = (held: boolean) => onDragging?.(held);

  const pan = Gesture.Pan()
    .activeOffsetX([-6, 6])
    .onBegin(() => {
      cancelAnimation(nudge);
      nudge.set(0);
      runOnJS(hold)(true);
    })
    .onUpdate(e => { x.value = Math.min(max, Math.max(0, e.translationX * dir)); })
    .onEnd(() => {
      if (max > 0 && x.value >= max * 0.85) {
        x.value = withTiming(max, { duration: 120 });
        runOnJS(done)();
      } else {
        x.value = withSpring(0, { damping: 18, stiffness: 220 });
      }
    })
    .onFinalize(() => { runOnJS(hold)(false); });

  const knobStyle = useAnimatedStyle(() => ({ transform: [{ translateX: (x.value + nudge.value) * dir }] }));
  const labelStyle = useAnimatedStyle(() => ({ opacity: max > 0 ? 1 - Math.min(1, x.value / (max * 0.6)) : 1 }));
  const chevStyle = useAnimatedStyle(() => ({ opacity: shimmer.value }));

  return (
    <Tappable style={styles.track} onPress={done} accessibilityRole="button" accessibilityLabel={a11yLabel} testID={testID}
              onLayout={(e: LayoutChangeEvent) => setWidth(e.nativeEvent.layout.width)}>
      <Animated.View style={[styles.labelRow, labelStyle]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Text style={styles.label} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.4}>{label}</Text>
        <Animated.View style={[styles.chevrons, chevStyle]}>
          {[0, 1, 2].map(i => <Ionicons key={i} name={rtl ? 'chevron-back' : 'chevron-forward'} size={14} color={WHITE} style={{ opacity: 0.5 + i * 0.25 }} />)}
        </Animated.View>
      </Animated.View>
      <GestureDetector gesture={pan}>
        <Animated.View style={[styles.knob, knobStyle]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants" testID={testID ? `${testID}-knob` : undefined}>
          <Ionicons name={rtl ? 'arrow-back' : 'arrow-forward'} size={22} color={ink} />
        </Animated.View>
      </GestureDetector>
    </Tappable>
  );
}

const styles = StyleSheet.create({
  track:    { height: KNOB + PAD * 2, borderRadius: Radius.full, backgroundColor: 'rgba(42,28,19,0.30)', justifyContent: 'center' },
  labelRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.sm, paddingStart: KNOB + PAD * 2, paddingEnd: Space.md },
  label:    { ...Type.label, fontSize: 15, color: WHITE, flexShrink: 1 },
  chevrons: { flexDirection: 'row' },
  knob:     { position: 'absolute', start: PAD, top: PAD, width: KNOB, height: KNOB, borderRadius: KNOB / 2, backgroundColor: WHITE,
              alignItems: 'center', justifyContent: 'center', shadowColor: '#000', shadowOpacity: 0.18, shadowRadius: 0, shadowOffset: { width: 0, height: 3 }, elevation: 3 },
});
