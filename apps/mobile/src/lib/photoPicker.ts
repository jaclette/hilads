import { Alert, AppState, Platform } from 'react-native';
import * as ImagePicker from 'expo-image-picker';
import i18n from '@/i18n';
import { track } from '@/services/analytics';

/**
 * The one way the app opens the photo library (2026-12-24, Sentry 81d253f8: "launchImageLibraryAsync has been
 * rejected … NullPointerException … View.dispatchCancelPendingInputEvents() on a null object reference").
 *
 * Android starts the picker activity by walking the current window's views to cancel pending touches; while a view
 * is being taken down (a screen still sliding in, an Alert or a sheet closing) one child is already null and the
 * launch fails. The player saw nothing: the rejection was never caught. So, at every place:
 *  - wait until the app is in the foreground, the running animations are over and a short settle has passed;
 *  - one picker at a time (a second tap while one is opening or open is ignored);
 *  - never after the screen was left (stillThere);
 *  - a failure is retried once by itself, then the player gets a short message with "Try again".
 * Events: photo_picker_opened / _picked / _cancelled / _failed { place }.
 */
export type PickerPlace = 'profile' | 'chat' | 'dm';

let busy = false;

const wait = (ms: number) => new Promise<void>(r => setTimeout(r, ms));

async function settled(): Promise<void> {
  if (AppState.currentState !== 'active') {
    await new Promise<void>(resolve => {
      const sub = AppState.addEventListener('change', s => { if (s === 'active') { sub.remove(); resolve(); } });
      setTimeout(() => { sub.remove(); resolve(); }, 3000);
    });
  }
  // Two frames (the tap's own frame is drawn), then time for a native screen slide, an Alert or a sheet to finish closing.
  await new Promise<void>(r => requestAnimationFrame(() => requestAnimationFrame(() => r())));
  await wait(Platform.OS === 'android' ? 450 : 250);
}

type Opts = { place: PickerPlace; options: ImagePicker.ImagePickerOptions; stillThere?: () => boolean };

/** The picked image, or null (cancelled, already open, screen left, or failed and not retried). */
export async function pickFromLibrary({ place, options, stillThere }: Opts): Promise<ImagePicker.ImagePickerAsset | null> {
  if (busy) return null;
  busy = true;
  try {
    for (let attempt = 1; attempt <= 2; attempt++) {
      await settled();
      if (stillThere && !stillThere()) return null;
      track('photo_picker_opened', { place, attempt });
      try {
        const result = await ImagePicker.launchImageLibraryAsync(options);
        const asset = result.canceled ? null : result.assets?.[0] ?? null;
        track(asset ? 'photo_picker_picked' : 'photo_picker_cancelled', { place });
        return asset;
      } catch (e) {
        track('photo_picker_failed', { place, attempt, error: String((e as Error)?.message ?? e).slice(0, 160) });
        if (attempt === 2) break;
      }
    }
  } finally {
    busy = false;
  }
  // Failed twice: say so, with a way to try again (that try waits for this dialog to close, as above).
  if (stillThere && !stillThere()) return null;
  return new Promise(resolve => {
    Alert.alert(i18n.t('photoPicker.failTitle', { ns: 'common' }), i18n.t('photoPicker.failBody', { ns: 'common' }), [
      { text: i18n.t('cancel', { ns: 'common' }), style: 'cancel', onPress: () => resolve(null) },
      { text: i18n.t('retry', { ns: 'common' }), onPress: () => { pickFromLibrary({ place, options, stillThere }).then(resolve); } },
    ], { cancelable: true, onDismiss: () => resolve(null) });
  });
}
