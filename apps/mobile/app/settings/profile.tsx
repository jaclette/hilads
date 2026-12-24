/**
 * Settings › Profile (2026-12-01): the photo (uploaded and saved at once, as before), "In <city>, I am"
 * Local / Exploring, the username (availability checked as you type) and About me with its counter.
 * Save on this screen only, enabled once something changed; leaving with unsaved changes asks first.
 * The save sends what the old form sent for these fields (username = display name, about, mode, the photo
 * link and the old typed home city, unchanged) and no longer sends vibe, interests or the birth year: the
 * server keeps those as they are (it only updates the fields it receives).
 */
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Platform, Text, View, StyleSheet } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import { useLocalSearchParams, useRouter } from 'expo-router';
import * as ImagePicker from 'expo-image-picker';
import { Ionicons } from '@expo/vector-icons';
import { KeyboardAwareScrollView } from 'react-native-keyboard-controller';
import { useApp } from '@/context/AppContext';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { updateProfile, checkUsernameAvailability } from '@/api/auth';
import { dailyErrorCode } from '@/api/daily';
import { uploadFile } from '@/api/uploads';
import { thumbUrl } from '@/lib/imageThumb';
import { shortCityName } from '@/i18n/cityName';
import { Space, Spacing, Type, type ThemeColors } from '@/constants';
import { Avatar, Button, CityFlag, ListRow, RowGroup, Screen, ScreenHeader, Tappable, TextField } from '@/ui';
import { HomeCityPicker } from '@/features/compare/HomeCityPicker';
import { ModePicker } from '@/features/profile/ModePicker';
import { useUnsavedGuard } from '@/features/settings/SettingsParts';
import type { HomeCityRef, ModeKey } from '@/types';
import { track } from '@/services/analytics';
import { flash } from '@/ui/FlashToast';
import { pickFromLibrary } from '@/lib/photoPicker';

type UStatus = 'idle' | 'checking' | 'available' | 'taken' | 'invalid';
const asMode = (m: string | null | undefined): ModeKey | null => (m === 'local' || m === 'exploring' ? m : null);

export default function SettingsProfile() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const insets = useSafeAreaInsets();
  const { account, setAccount, city } = useApp();
  // ?focus=about: the About me field opens ready to type; ?focus=photo: the photo picker opens at once;
  // ?focus=username: the username field, ready to type (the Passport card's "Pick your username");
  // ?focus=home: the home city picker opens at once (Your next step, 2026-12-24).
  // ?source=: where it was opened from (analytics; settings when none).
  const { focus, source: sourceParam } = useLocalSearchParams<{ focus?: string; source?: string }>();
  const source = sourceParam ?? 'settings';
  const router = useRouter();
  const opened = useRef(false);
  // The home city (2026-12-24, part of a finished profile): Back home's city, saved at once as in Settings › My cities.
  const [homeOpen, setHomeOpen] = useState(false);
  const home = account?.home_city_ref ?? null;
  const saveHome = async (ref: HomeCityRef | null) => {
    setHomeOpen(false);
    try {
      const { user } = await updateProfile({ home_city_ref: ref });
      setAccount(user);
      track('profile_home_city_set', { source, cleared: ref === null });
    } catch {
      Alert.alert(t('hub.saveFailed'));
    }
  };
  const mounted = useRef(true);
  useEffect(() => () => { mounted.current = false; }, []);
  useEffect(() => {
    if (opened.current || !account) return;
    opened.current = true;
    track('profile_edit_opened', { source, focus: focus ?? null });
    if (focus === 'photo') pickPhoto();
    if (focus === 'home') setHomeOpen(true);
  }, [account]); // eslint-disable-line react-hooks/exhaustive-deps
  /** Saved: back where I came from, with a short confirmation. */
  const done = () => {
    flash(t('profileSaved'));
    if (router.canGoBack()) router.back();
  };
  const [username, setUsername] = useState(account?.username ?? '');
  const [about, setAbout]       = useState(account?.about_me ?? '');
  const [mode, setMode]         = useState<ModeKey | null>(asMode(account?.mode));
  const [uStatus, setUStatus]   = useState<UStatus>('idle');
  const [uReason, setUReason]   = useState<string | null>(null);
  const uTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const [pendingPhoto, setPendingPhoto] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const dirty = !!account && (username !== (account.username ?? '') || about !== (account.about_me ?? '') || mode !== asMode(account.mode));
  useUnsavedGuard(dirty && !saving);
  if (!account) return null;
  const photo = pendingPhoto ?? account.thumbAvatarUrl ?? account.profile_photo_url ?? null;
  const cityName = city?.name ? shortCityName(city.name) : null;

  async function pickPhoto() {
    // Android: the system photo picker needs no permission (Play policy, 2026-12-19: no READ_MEDIA_IMAGES); asking
    // would show a prompt for nothing on older builds and be denied on builds without it. iOS: as before.
    if (Platform.OS === 'ios') {
      const { status } = await ImagePicker.requestMediaLibraryPermissionsAsync();
      if (status !== 'granted') { Alert.alert(t('photoPermTitle'), t('photoPermBody')); return; }
    }
    // Waits for this screen's slide-in to finish (?focus=photo opens it at once), one at a time, never after I left.
    const asset = await pickFromLibrary({ place: 'profile', options: { mediaTypes: ['images'], allowsEditing: true, aspect: [1, 1], quality: 0.85 },
                                          stillThere: () => mounted.current });
    if (!asset) return;
    setPendingPhoto(asset.uri);
    setUploading(true);
    try {
      const { url, thumbUrl: thumb } = await uploadFile(asset.uri, asset.mimeType);
      const hadPhoto = !!account?.profile_photo_url;
      const { user } = await updateProfile({ profile_photo_url: url, profile_thumb_photo_url: thumb ?? null } as Parameters<typeof updateProfile>[0]);
      setAccount(user);
      if (!hadPhoto) track('profile_photo_added', { source });
      // Opened for the photo (the Passport's "Add your photo"): saved at once, so back where I came from.
      if (focus === 'photo' && !dirty) done();
    } catch {
      Alert.alert(t('uploadFailTitle'), t('uploadFailBody'));
    } finally {
      setPendingPhoto(null);
      setUploading(false);
    }
  }

  // Username availability - debounced check (the server leaves out my own row).
  function onUsername(val: string) {
    const cleaned = val.toLowerCase().replace(/[^a-z0-9_]/g, '');
    setUsername(cleaned);
    setUReason(null);
    setError(null);
    if (uTimer.current) clearTimeout(uTimer.current);
    if (cleaned === (account?.username ?? '')) { setUStatus('idle'); return; }
    if (cleaned.length < 3) { setUStatus(cleaned.length === 0 ? 'idle' : 'invalid'); return; }
    setUStatus('checking');
    uTimer.current = setTimeout(async () => {
      try {
        const r = await checkUsernameAvailability(cleaned);
        if (!r.valid)         { setUStatus('invalid');   setUReason(r.reason); }
        else if (r.available) { setUStatus('available'); }
        else                  { setUStatus('taken');     setUReason(r.reason); }
      } catch { setUStatus('idle'); }
    }, 450);
  }

  async function save() {
    const handle = username.trim().toLowerCase();
    const changed = handle !== (account?.username ?? '');
    if (handle.length < 3) { setError(t('errUsernameShort')); return; }
    if (changed && uStatus === 'taken')   { setError(t('errUsernameTaken')); return; }
    if (changed && uStatus === 'invalid') { setError(uReason ?? t('errUsernameInvalid')); return; }
    setSaving(true);
    setError(null);
    try {
      const { user } = await updateProfile({
        username: handle,
        display_name: handle,            // the username is the single identity field
        about_me: about.trim() || null,
        mode,
        home_city: account?.home_city ?? null,   // the old typed home city, sent unchanged as before
        profile_photo_url: account?.profile_photo_url ?? null,
      } as unknown as Parameters<typeof updateProfile>[0]);
      if (!account?.about_me?.trim() && user.about_me?.trim()) track('profile_bio_added', { source });
      setAccount(user);
      setAbout(user.about_me ?? '');
      done();
    } catch (err) {
      // A flagged About me (2026-12-19): say which field to rephrase, not a generic failure.
      setError(dailyErrorCode(err) === 'moderation_blocked' ? t('errAboutFlagged') : t('errSave'));
    } finally {
      setSaving(false);
    }
  }

  const right = uStatus === 'checking' ? <ActivityIndicator size="small" color={colors.muted} />
    : uStatus === 'available' ? <Ionicons name="checkmark-circle" size={20} color={colors.localText} />
    : uStatus === 'taken' || uStatus === 'invalid' ? <Ionicons name="close-circle" size={20} color={colors.red} />
    : null;

  return (
    <Screen>
      <ScreenHeader title={t('hub.profile')} testID="settings-profile" />
      <KeyboardAwareScrollView keyboardShouldPersistTaps="handled" bottomOffset={24} showsVerticalScrollIndicator={false}
                               contentContainerStyle={[styles.content, { paddingBottom: Spacing.xl + insets.bottom }]}>
        <Tappable style={styles.photo} onPress={pickPhoto} disabled={uploading} accessibilityRole="button"
                  accessibilityLabel={t('photoLabel', { ns: 'common', defaultValue: 'Photo' })} testID="settings-photo">
          <Avatar uri={photo ? thumbUrl(photo) : null} name={account.username ?? account.display_name ?? '?'} size={104} ring fallback="color" />
          <View style={styles.camera}>
            {uploading ? <ActivityIndicator color={colors.onCtaFill} size="small" /> : <Ionicons name="camera" size={18} color={colors.onCtaFill} />}
          </View>
        </Tappable>
        <ModePicker value={mode} onChange={k => setMode(mode === k ? null : k)} heading={cityName ? t('hub.modeIn', { city: cityName }) : undefined} />
        <TextField label={t('fieldUsername')} prefix="@" value={username} onChangeText={onUsername} placeholder={t('usernamePlaceholder')}
                   autoCapitalize="none" autoCorrect={false} maxLength={20} right={right} testID="settings-username"
                   autoFocus={focus === 'username'}
                   error={(uStatus === 'taken' || uStatus === 'invalid') ? uReason : null} />
        {uStatus === 'available' && <Text style={styles.ok}>{t('available', { username })}</Text>}
        <RowGroup>
          <ListRow icon="home-outline" title={t('fieldHomeCity')} value={home ? shortCityName(home.name) : t('backHomePlaceholder')}
                   leading={home ? <CityFlag country={home.country} size={16} /> : undefined}
                   onPress={() => setHomeOpen(true)} />
        </RowGroup>
        <View style={styles.field}>
          <TextField label={t('fieldAbout')} value={about} onChangeText={setAbout} placeholder={t('aboutPlaceholder')}
                     maxLength={150} multiline numberOfLines={3} autoFocus={focus === 'about'} testID="settings-about" />
          <View style={styles.aboutFoot}>
            <Text style={styles.aboutPublic}>{t('aboutPublic')}</Text>
            <Text style={styles.counter}>{t('aboutLeft', { count: 150 - about.length })}</Text>
          </View>
        </View>
        {error ? <Text style={styles.error} accessibilityRole="alert">{error}</Text> : null}
        <Button label={t('saveProfile')} onPress={save}
                disabled={!dirty || uploading} loading={saving} testID="settings-save" />
      </KeyboardAwareScrollView>
      <HomeCityPicker visible={homeOpen} selected={home} onPick={saveHome} onClear={() => saveHome(null)} onClose={() => setHomeOpen(false)} />
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  content: { paddingHorizontal: Spacing.md, paddingTop: Space.sm, gap: Space.lg },
  photo:   { alignSelf: 'center' },
  camera:  { position: 'absolute', right: 0, bottom: 0, width: 36, height: 36, borderRadius: 18, backgroundColor: c.ctaTop,
             alignItems: 'center', justifyContent: 'center', borderWidth: 3, borderColor: c.bg },
  field:   { gap: Space.xs },
  counter: { ...Type.caption, color: c.muted, alignSelf: 'flex-end' },
  aboutFoot:   { flexDirection: 'row', alignItems: 'flex-start', gap: Space.md },
  aboutPublic: { ...Type.caption, color: c.muted, flex: 1 },
  ok:      { ...Type.caption, color: c.localText, marginTop: -Space.sm },
  error:   { ...Type.caption, color: c.red },
});
