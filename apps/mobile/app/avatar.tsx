import { useEffect, useRef, useState } from 'react';
import { StyleSheet, View, useWindowDimensions } from 'react-native';
import { useLocalSearchParams } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Image } from 'expo-image';
import { GestureDetector, Gesture } from 'react-native-gesture-handler';
import Animated, { runOnJS, useAnimatedStyle, useSharedValue, withSpring, withTiming } from 'react-native-reanimated';
import type { ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { IconButton } from '@/ui';
import { usePhotoZoom } from '@/ui/usePhotoZoom';
import { fetchPublicProfile } from '@/api/users';
import { thumbUrl } from '@/lib/imageThumb';
import { goBack } from '@/lib/nav';
import { returnFocus, takeAvatar, type AvatarView } from '@/features/profile/avatarViewer';

/**
 * A profile photo, full screen (features/profile/avatarViewer): centred on the dark photo backdrop, the
 * uploaded original (the thumbnail first, then a crossfade). Pinch to zoom and pan (usePhotoZoom, as the
 * photo viewers). Closes with the X, a tap on the backdrop, a swipe down, Android back and iOS swipe back
 * (a stack screen, so the last two are the system's own).
 */
export default function AvatarScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('common');
  const insets = useSafeAreaInsets();
  const { width: W, height: H } = useWindowDimensions();
  const [view, setView] = useState<AvatarView | null>(() => (id ? takeAvatar(id) : null));
  const [ratio, setRatio] = useState(1);   // width / height, once the photo has loaded (avatars are mostly square)
  const viewRef = useRef(view);
  viewRef.current = view;

  // No hand-off (a restored route): the profile again, with its rules (a blocked user is a 404, a removed photo null).
  useEffect(() => {
    if (view || !id) { if (!id) goBack(); return; }
    let live = true;
    fetchPublicProfile(id).then(u => {
      if (!live) return;
      if (u.avatarUrl) setView({ userId: id, url: u.avatarUrl, name: u.username ? `@${u.username}` : u.displayName ?? '' });
      else goBack();
    }).catch(() => { if (live) goBack(); });
    return () => { live = false; };
  }, [id, view]);

  // However it closes (X, backdrop, swipe, system back): focus back on the avatar.
  useEffect(() => () => returnFocus(viewRef.current), []);

  const zoom = usePhotoZoom();
  const drag = useSharedValue(0);
  const close = () => goBack();
  // Swipe down: the photo follows the finger and fades; far or fast enough closes, else it springs back.
  // Vertical only, so the iOS edge swipe back still belongs to the system.
  const swipe = Gesture.Pan()
    .maxPointers(1)
    .enabled(!zoom.zooming)
    .activeOffsetY(12)
    .failOffsetX([-24, 24])
    .onUpdate(e => { drag.value = Math.max(0, e.translationY); })
    .onEnd(e => {
      if (drag.value > 110 || e.velocityY > 900) {
        drag.value = withTiming(H, { duration: 180 }, done => { if (done) runOnJS(close)(); });
      } else {
        drag.value = withSpring(0, { damping: 18, stiffness: 220 });
      }
    });
  // A tap beside the photo (on the backdrop) closes; a tap on the photo does nothing.
  const boxW = Math.min(W, H * ratio);
  const boxH = boxW / ratio;
  const tap = Gesture.Tap().onEnd(e => {
    // The stage fills the screen and centres the photo.
    if (Math.abs(e.x - W / 2) > boxW / 2 || Math.abs(e.y - H / 2) > boxH / 2) runOnJS(close)();
  });
  const gesture = Gesture.Race(zoom.gesture, swipe, tap);
  const dragStyle = useAnimatedStyle(() => ({
    transform: [{ translateY: drag.value }],
    opacity: 1 - Math.min(drag.value / 320, 0.85),
  }));

  const box = { width: boxW, height: boxH };

  return (
    <View style={styles.screen}>
      <GestureDetector gesture={gesture}>
        <Animated.View style={[styles.stage, dragStyle]} onLayout={zoom.onLayout}>
          {view && (
            <Animated.View style={[box, zoom.style]}>
              <Image
                source={{ uri: view.url }}
                placeholder={{ uri: thumbUrl(view.url) ?? view.url }}
                placeholderContentFit="contain"
                contentFit="contain"
                transition={200}
                cachePolicy="memory-disk"
                onLoad={e => { const { width, height } = e.source; if (width > 0 && height > 0) setRatio(width / height); }}
                style={StyleSheet.absoluteFill}
                accessible
                accessibilityRole="image"
                accessibilityLabel={t('photoViewer.label', { name: view.name })}
              />
            </Animated.View>
          )}
        </Animated.View>
      </GestureDetector>
      {!zoom.zooming && (
        <IconButton icon="close" tone="onPhoto" label={t('close')} onPress={close} testID="avatar-viewer-close"
                    style={[styles.close, { top: Math.max(insets.top + 8, 28) }]} />
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: c.photoScrim },
  stage:  { flex: 1, alignItems: 'center', justifyContent: 'center' },
  close:  { position: 'absolute', right: 16 },
});
