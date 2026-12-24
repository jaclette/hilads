/**
 * AndroidCameraCapture - in-app camera modal for Android.
 *
 * Why: expo-image-picker's launchCameraAsync() uses ActivityResultLauncher
 * internally. On Android 14 + singleTask MainActivity the result callback
 * never fires, so the promise hangs until the app is backgrounded/foregrounded.
 *
 * UX flow:
 *   1. Camera viewfinder + floating controls (flip / flash)
 *   2. Tap shutter → capture
 *   3. Preview screen → Retake | Use Photo
 *   4. Use Photo → compress → onCapture(uri)
 */

import { useEffect, useRef, useState } from 'react';
import {
  Modal, View, TouchableOpacity, ActivityIndicator,
  StyleSheet, Text, Image, AppState, Linking,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { CameraView, useCameraPermissions } from 'expo-camera';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Spacing, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useModalStatusBar } from '@/lib/useModalStatusBar';
import { Button, IconButton } from '@/ui';

// ── Types ─────────────────────────────────────────────────────────────────────

type FlashMode = 'off' | 'on' | 'auto';
type Screen = 'camera' | 'preview';

/** What the camera did, for a caller that measures it (the Daily photo): opened, permission_asked, permission
 *  ({result: allowed | refused | refused_permanently}), settings_opened, photo_taken, retake, closed ({screen}). */
export type CameraEvent = 'opened' | 'permission_asked' | 'permission' | 'settings_opened' | 'photo_taken' | 'retake' | 'closed';

interface Props {
  visible: boolean;
  onCapture: (uri: string) => void;
  onClose: () => void;
  onEvent?: (name: CameraEvent, props?: Record<string, string | number | boolean | null>) => void;
  /** A line over the viewfinder, under the close button (the Daily photo: the day's challenge, 2026-12-24). */
  prompt?: string | null;
}

// ── Compression settings ──────────────────────────────────────────────────────
// Resize only if the image is very wide (> 1920px) so tiny thumbnails aren't
// re-encoded needlessly. JPEG 0.78 gives a good quality/size balance for chat.
const MAX_WIDTH   = 1920;
const JPEG_QUALITY = 0.78;

// ── Component ─────────────────────────────────────────────────────────────────

export function AndroidCameraCapture({ visible, onCapture, onClose: close, onEvent, prompt }: Props) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');

  const cameraRef = useRef<CameraView>(null);
  const insets    = useSafeAreaInsets();

  const [screen,      setScreen]      = useState<Screen>('camera');
  const [ready,       setReady]       = useState(false);
  const [taking,      setTaking]      = useState(false);
  const [compressing, setCompressing] = useState(false);
  const [facing,      setFacing]      = useState<'back' | 'front'>('back');
  const [flash,       setFlash]       = useState<FlashMode>('off');
  const [capturedUri, setCapturedUri] = useState<string | null>(null);

  const [permission, requestPermission, getPermission] = useCameraPermissions();
  // Refused for good ("Don't allow" twice, or "Don't ask again"): the system shows no dialog any more, so
  // "Allow camera" opens the app's Settings page instead of doing nothing (owner, 2026-12-21).
  const blocked = !!permission && !permission.granted && permission.canAskAgain === false;
  // Back from Settings (or any return to the app): read the permission again, so the camera opens once allowed.
  useEffect(() => {
    if (!visible) return;
    const sub = AppState.addEventListener('change', s => { if (s === 'active') getPermission().catch(() => {}); });
    return () => sub.remove();
  }, [visible, getPermission]);
  const permissionState = (p: typeof permission) =>
    !p ? null : p.granted ? 'granted' : p.canAskAgain === false ? 'refused_permanently' : p.status === 'denied' ? 'refused' : 'not_asked';
  // Closing without using a photo (X, Cancel, Android back), with the screen it was closed from.
  const onClose = () => {
    onEvent?.('closed', { screen: !permission?.granted ? 'permission' : screen === 'preview' ? 'preview' : 'camera' });
    close();
  };
  async function askPermission() {
    if (blocked) {
      onEvent?.('settings_opened');
      Linking.openSettings().catch(() => {});
      return;
    }
    onEvent?.('permission_asked');
    const r = await requestPermission().catch(() => null);
    onEvent?.('permission', { result: !r ? null : r.granted ? 'allowed' : r.canAskAgain === false ? 'refused_permanently' : 'refused' });
  }

  // Light status bar icons over the black camera (the permission screen follows the theme).
  const shown = useModalStatusBar(visible, !!permission?.granted);

  // The camera and the photo fill the screen, edge to edge; the controls sit
  // inside the safe area (status bar, notch / Dynamic Island, gesture bar).
  const top    = insets.top + Spacing.sm;
  const bottom = insets.bottom;

  // Reset state each time the modal opens
  function handleModalShow() {
    setScreen('camera');
    setReady(false);
    setCapturedUri(null);
    console.log('[android-camera] modal opened');
    onEvent?.('opened', { camera: 'in_app', permission: permissionState(permission) });
  }

  // ── Capture ───────────────────────────────────────────────────────────────

  async function takePhoto() {
    if (!cameraRef.current || !ready || taking) return;
    console.log('[android-camera] shutter tapped - capturing...');
    setTaking(true);
    try {
      const photo = await cameraRef.current.takePictureAsync({
        quality: 0.92,        // high at capture - we compress before upload
        skipProcessing: false,
      });
      if (!photo?.uri) {
        console.warn('[android-camera] takePictureAsync returned no URI');
        return;
      }
      console.log('[android-camera] photo captured:', photo.uri,
        `(${photo.width}×${photo.height})`);
      setCapturedUri(photo.uri);
      setScreen('preview');
      onEvent?.('photo_taken');
      console.log('[android-camera] preview shown');
    } catch (e) {
      console.error('[android-camera] takePictureAsync failed:', e);
    } finally {
      setTaking(false);
    }
  }

  // ── Preview actions ───────────────────────────────────────────────────────

  function handleRetake() {
    console.log('[android-camera] retake tapped');
    onEvent?.('retake');
    setCapturedUri(null);
    setScreen('camera');
  }

  async function handleUsePhoto() {
    if (!capturedUri) return;
    console.log('[android-camera] use photo tapped - compressing...');
    setCompressing(true);
    try {
      // SDK 53 chained API. The legacy manipulateAsync() still works but is
      // deprecated and slated for removal in a future SDK - using the new
      // builder keeps this code compatible across upgrades.
      const ctx = ImageManipulator.manipulate(capturedUri);
      ctx.resize({ width: MAX_WIDTH });
      const rendered = await ctx.renderAsync();
      const result = await rendered.saveAsync({ compress: JPEG_QUALITY, format: SaveFormat.JPEG });
      console.log('[android-camera] compressed →', result.uri,
        `(${result.width}×${result.height})`);
      onCapture(result.uri);
    } catch (e) {
      console.error('[android-camera] compression failed - using original:', e);
      onCapture(capturedUri); // graceful fallback
    } finally {
      setCompressing(false);
    }
  }

  // ── Flash cycle: off → on → auto ─────────────────────────────────────────

  function cycleFlash() {
    setFlash(f => {
      const next: FlashMode = f === 'off' ? 'on' : f === 'on' ? 'auto' : 'off';
      console.log('[android-camera] flash →', next);
      return next;
    });
  }

  const flashIcon = flash === 'on'
    ? 'flash'
    : flash === 'auto'
    ? 'flash-outline'
    : 'flash-off-outline';

  // ── Permission gate ───────────────────────────────────────────────────────

  if (!permission) return null;

  // ── Render ────────────────────────────────────────────────────────────────

  return (
    <Modal
      visible={shown}
      animationType="slide"
      statusBarTranslucent
      navigationBarTranslucent
      onRequestClose={onClose}
      onShow={handleModalShow}
    >
      <View style={styles.root}>

        {/* ── Permission denied ─────────────────────────────────────────── */}
        {!permission.granted ? (
          <View style={[styles.center, { paddingTop: insets.top, paddingBottom: bottom }]}>
            <View style={styles.permIcon}><Ionicons name="camera-outline" size={34} color={colors.primaryOnTint} /></View>
            <Text style={styles.permText}>{t('composer.cameraPermBody')}</Text>
            <Button label={blocked ? t('openSettings') : t('camera.grant')} onPress={askPermission} style={styles.permBtn} />
            <Button variant="secondary" label={t('cancel')} onPress={onClose} style={styles.permBtn} />
          </View>

        /* ── Preview screen ─────────────────────────────────────────────── */
        ) : screen === 'preview' && capturedUri ? (
          <View style={styles.previewRoot}>
            {/* Full-screen image */}
            <Image source={{ uri: capturedUri }} style={styles.previewImage} resizeMode="cover" />

            {/* Close button (top-left) */}
            <IconButton icon="close" tone="onPhoto" iconSize={26} label={t('close')} onPress={onClose} style={[styles.previewClose, { top }]} />

            {/* Action bar, above the gesture / navigation bar */}
            <View style={[styles.previewBar, { paddingBottom: 20 + bottom }]}>

              {/* Retake */}
              <TouchableOpacity
                style={styles.retakeBtn}
                onPress={handleRetake}
                disabled={compressing}
                activeOpacity={0.7}
                accessibilityRole="button"
              >
                <Ionicons name="camera-outline" size={20} color={colors.white} />
                <Text style={styles.retakeBtnText}>{t('camera.retake')}</Text>
              </TouchableOpacity>

              {/* Use Photo - primary CTA */}
              <Button icon="checkmark" label={t('camera.usePhoto')} onPress={handleUsePhoto} loading={compressing} style={styles.useBtn} testID="camera-use" />

            </View>
          </View>

        /* ── Camera viewfinder ──────────────────────────────────────────── */
        ) : (
          <>
            <CameraView
              ref={cameraRef}
              style={styles.camera}
              facing={facing}
              flash={flash}
              onCameraReady={() => {
                console.log('[android-camera] camera ready (facing:', facing + ')');
                setReady(true);
              }}
            />

            {/* ── Top: close + flash, below the status bar / notch ─────── */}
            <View style={[styles.topBar, { top }]} pointerEvents="box-none">
              <IconButton icon="close" tone="onPhoto" iconSize={28} label={t('close')} onPress={onClose} />
              <TouchableOpacity style={styles.flashBtn} onPress={cycleFlash} hitSlop={8} accessibilityRole="button" accessibilityLabel={t('camera.flash')}>
                <Ionicons name={flashIcon} size={26} color={flash !== 'off' ? colors.gold : colors.white} />
              </TouchableOpacity>
            </View>

            {/* The challenge, so the player knows what to shoot without leaving the camera. */}
            {!!prompt && (
              <View style={[styles.prompt, { top: top + 60 }]} pointerEvents="none" testID="camera-prompt">
                <Text style={styles.promptText} numberOfLines={3} maxFontSizeMultiplier={1.3}>{prompt}</Text>
              </View>
            )}

            {/* ── Bottom bar: shutter + flip, above the gesture / navigation bar ── */}
            <View style={[styles.bottomBar, { height: 120 + bottom, paddingBottom: 16 + bottom }]}>

              {/* Spacer (keeps shutter centred) */}
              <View style={styles.iconBtn} />

              {/* Shutter */}
              <TouchableOpacity
                style={[styles.shutter, (!ready || taking) && styles.shutterDisabled]}
                onPress={takePhoto}
                disabled={!ready || taking}
                activeOpacity={0.75}
                accessibilityRole="button"
                accessibilityLabel={t('composer.takePhoto')}
                testID="camera-shutter"
              >
                {taking
                  ? <ActivityIndicator size="small" color={colors.white} />
                  : <View style={styles.shutterInner} />}
              </TouchableOpacity>

              {/* Flip */}
              <TouchableOpacity
                style={styles.iconBtn}
                onPress={() => {
                  setReady(false); // camera needs to reinitialize after flip
                  setFacing(f => f === 'back' ? 'front' : 'back');
                  console.log('[android-camera] flip →', facing === 'back' ? 'front' : 'back');
                }}
                disabled={taking}
                accessibilityRole="button"
                accessibilityLabel={t('camera.flip')}
              >
                <Ionicons name="camera-reverse-outline" size={28} color={colors.white} />
              </TouchableOpacity>

            </View>
          </>
        )}

      </View>
    </Modal>
  );
}

// ── Styles ────────────────────────────────────────────────────────────────────

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // The camera and its preview stay black in both themes; the permission screen follows the theme.
  root:   { flex: 1, backgroundColor: c.photoScrim },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: Space.md, padding: Spacing.lg, backgroundColor: c.bg },
  permIcon: { width: 72, height: 72, borderRadius: Radius.full, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center', marginBottom: Space.xs },
  permText: { color: c.text, fontSize: FontSizes.body, fontWeight: '600', textAlign: 'center', lineHeight: 22, marginBottom: Space.sm },
  permBtn:  { alignSelf: 'stretch' },

  camera:    { flex: 1 },
  topBar:    { position: 'absolute', left: 0, right: 0, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center',
               paddingHorizontal: Spacing.md },
  prompt:     { position: 'absolute', left: Spacing.md, right: Spacing.md, alignItems: 'center' },
  promptText: { color: c.white, fontSize: FontSizes.body, fontWeight: '700', lineHeight: 22, textAlign: 'center', overflow: 'hidden',
                paddingHorizontal: Space.lg, paddingVertical: Space.sm, borderRadius: Radius.lg, backgroundColor: c.photoControl },
  flashBtn:  { width: 48, height: 48, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center', backgroundColor: c.photoButton },
  bottomBar: { position: 'absolute', bottom: 0, left: 0, right: 0, height: 120, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-around',
               paddingBottom: 16, backgroundColor: c.photoControl },
  iconBtn:   { width: 60, height: 60, alignItems: 'center', justifyContent: 'center' },
  shutter:         { width: 78, height: 78, borderRadius: Radius.full, borderWidth: 4, borderColor: c.white, alignItems: 'center', justifyContent: 'center' },
  shutterInner:    { width: 60, height: 60, borderRadius: Radius.full, backgroundColor: c.white },
  shutterDisabled: { opacity: 0.4 },

  previewRoot:  { flex: 1, backgroundColor: c.photoScrim },
  previewImage: { flex: 1 },
  previewClose: { position: 'absolute', left: Spacing.md },
  previewBar:   { position: 'absolute', bottom: 0, left: 0, right: 0, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
                  gap: Space.md, paddingHorizontal: Space.xl, paddingVertical: Space.xl, backgroundColor: c.photoScrim },
  retakeBtn:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48, paddingHorizontal: Space.xl, borderRadius: Radius.button,
                   backgroundColor: c.photoControl },
  retakeBtnText: { color: c.white, fontSize: FontSizes.body, fontWeight: '700' },
  useBtn:        { flex: 1 },
});
