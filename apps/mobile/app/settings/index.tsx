/**
 * Settings, the hub (2026-12-01 redesign; was one long page mixing a profile form with the app's settings).
 * Opened from the Passport gear (/settings). Members: a small identity card (the Passport card's look) with
 * Edit → Profile, then three groups of rows (an icon in a tinted circle, the current value, a chevron):
 *   You: Profile · My cities
 *   The app: Appearance · Language · Directions · Notifications
 *   Privacy and account: Privacy · Blocked users · Account
 * then Sign out (outlined), the version (five taps: the debug screen) and the GeoNames credit.
 * Guests: their card with Create account / Sign in, the Local / Exploring choice (saved on the device), and
 * the settings that work without an account (Appearance, Language, Directions, Photo location).
 * Settings that apply by themselves save at once; Profile has its own Save. Nothing here is saved differently
 * from before: each sub-screen keeps the calls the old page made.
 */
import { useRef, useState } from 'react';
import { Alert, ScrollView, Text, View, StyleSheet } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { openStorePage } from '@/features/review/review';
import { useApp } from '@/context/AppContext';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { saveIdentity } from '@/lib/identity';
import { appVersionLabel } from '@/lib/appVersion';
import { shortCityName } from '@/i18n/cityName';
import { Space, Spacing, Type, type ThemeColors } from '@/constants';
import { Avatar, Button, Card, Chip, ListRow, RowGroup, Screen, ScreenHeader } from '@/ui';
import { ModePicker } from '@/features/profile/ModePicker';
import { LanguageRow } from '@/features/settings/LanguageRow';
import { DirectionsRow } from '@/features/settings/DirectionsRow';
import { PhotoLocationRow } from '@/features/settings/PhotoLocationRow';
import { AppearanceRow } from '@/features/settings/AppearanceRow';
import { GroupFooter, GroupTitle, HubCard, toneOf } from '@/features/settings/SettingsParts';
import type { ModeKey } from '@/types';
import { openUrl } from '@/lib/openUrl';

const asMode = (m: string | null | undefined): ModeKey | null => (m === 'local' || m === 'exploring' ? m : null);

export default function SettingsHub() {
  const styles = useThemedStyles(makeStyles);
  const { theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const { account, identity, setIdentity, logout, city } = useApp();
  const dark = mode === 'dark';
  const tone = (k: string) => toneOf(k, dark);
  const cityName = city?.name ? shortCityName(city.name) : null;

  // Version tap easter egg (five taps: the debug screen), as before.
  const taps = useRef(0);
  const tapTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const onVersion = () => {
    taps.current += 1;
    if (tapTimer.current) clearTimeout(tapTimer.current);
    tapTimer.current = setTimeout(() => { taps.current = 0; }, 2000);
    if (taps.current >= 5) { taps.current = 0; router.push('/debug'); }
  };
  const signOut = () => Alert.alert(t('signOutTitle'), t('signOutBody'), [
    { text: t('cancel', { ns: 'common' }), style: 'cancel' },
    { text: t('signOut'), style: 'destructive', onPress: () => logout() },
  ]);

  // Guests: the Local / Exploring choice is saved on the device at once (as before).
  const [guestMode, setGuestMode] = useState<ModeKey | null>(asMode(identity?.mode));
  const pickGuestMode = (key: ModeKey) => {
    const next = guestMode === key ? null : key;
    setGuestMode(next);
    if (identity) {
      const updated = { ...identity, mode: next ?? undefined };
      setIdentity(updated);
      saveIdentity(updated).catch(() => {});
    }
  };

  const footer = (
    <View style={styles.footer}>
      <Text style={styles.version} onPress={onVersion} selectable>{appVersionLabel()}</Text>
      {/* GeoNames (CC BY 4.0) asks for credit: the city base behind placement and search. */}
      <Text style={styles.version} onPress={() => openUrl('https://www.geonames.org')}>{t('cityDataCredit')}</Text>
    </View>
  );

  return (
    <Screen>
      <ScreenHeader title={t('settings')} testID="settings-screen" />
      <ScrollView contentContainerStyle={[styles.content, { paddingBottom: Spacing.xl + insets.bottom }]} showsVerticalScrollIndicator={false}>
        {account ? (
          <>
            <HubCard name={account.username ? `@${account.username}` : account.display_name ?? '-'}
                     photo={account.thumbAvatarUrl ?? account.profile_photo_url ?? null}
                     cityLine={cityName ? t(account.mode === 'local' ? 'passport.localOf' : 'passport.exploring', { city: cityName }) : null}
                     country={city?.country ?? null} onEdit={() => router.push({ pathname: '/settings/profile', params: { source: 'settings' } } as never)} />

            <GroupTitle title={t('hub.groupYou')} />
            <RowGroup>
              <ListRow icon="location-outline" tone={tone('hidden_gem')} title={t('hub.cities')} value={cityName ?? ''}
                       onPress={() => router.push('/settings/cities' as never)} />
            </RowGroup>

            <GroupTitle title={t('hub.groupApp')} />
            <RowGroup>
              <ListRow icon="help-circle-outline" tone={tone('only_here')} title={t('whatsHilads.title', { ns: 'common' })}
                       onPress={() => router.push('/whats-hilads?source=settings' as never)} />
              <ListRow icon="camera-outline" tone={tone('night_out')} title={t('photoRules.title', { ns: 'common' })} divider
                       onPress={() => router.push('/photo-rules?source=settings' as never)}/>
              {/* Rate Hilads (2026-12-24): the store page, never the in-app window. */}
              <ListRow icon="star-outline" tone={tone('taste')} title={t('hub.rate')} divider onPress={openStorePage} />
              {/* Send feedback (2026-12-26): separate from rating, always here. */}
              <ListRow icon="chatbubble-ellipses-outline" tone={tone('sip')} title={t('feedback.title')} divider
                       onPress={() => router.push('/settings/feedback' as never)} />
              <AppearanceRow divider tone={tone('local_find')} />
              <LanguageRow divider tone={tone('get_around')} />
              <DirectionsRow divider tone={tone('hidden_gem')} />
              <ListRow icon="notifications-outline" tone={tone('taste')} title={t('settings.title', { ns: 'notifications' })} divider
                       onPress={() => router.push('/notification-settings' as never)} />
            </RowGroup>

            <GroupTitle title={t('hub.groupPrivacy')} />
            <RowGroup>
              <ListRow icon="lock-closed-outline" tone={tone('night_out')} title={t('hub.privacy')} value={t('hub.privacyValue')}
                       onPress={() => router.push('/settings/privacy' as never)} />
              <ListRow icon="ban-outline" tone={tone('sip')} title={t('blockedUsers')} divider onPress={() => router.push('/blocked-users' as never)} />
              <ListRow icon="mail-outline" tone={tone('local_find')} title={t('hub.account')} value={t('hub.accountValue')} divider
                       onPress={() => router.push('/settings/account' as never)} />
            </RowGroup>

            <Button variant="secondary" icon="log-out-outline" label={t('signOut')} onPress={signOut} style={styles.signOut} testID="settings-sign-out" />
          </>
        ) : (
          <>
            <Card style={styles.guest}>
              <View style={styles.guestHead}>
                <Avatar name={identity?.nickname ?? '?'} size={56} fallback="color" />
                <View style={styles.guestBody}>
                  <Text style={styles.guestName} numberOfLines={1}>{identity?.nickname ?? '-'}</Text>
                  <View style={styles.guestMeta}><Chip label={t('badge.ghost', { ns: 'common' })} /><Text style={styles.muted}>{t('ghostBrowsing')}</Text></View>
                </View>
              </View>
              <Text style={styles.guestTitle}>{t('makeItYours')}</Text>
              <Text style={styles.muted}>{t('upgradeSub')}</Text>
              <Button label={t('createAccount')} onPress={() => router.push('/sign-up?from=settings' as never)} />
              <Button variant="secondary" label={t('signIn')} onPress={() => router.push('/sign-in')} />
            </Card>
            <ModePicker value={guestMode} onChange={pickGuestMode} />
            <GroupTitle title={t('hub.groupApp')} />
            <RowGroup>
              <ListRow icon="help-circle-outline" tone={tone('only_here')} title={t('whatsHilads.title', { ns: 'common' })}
                       onPress={() => router.push('/whats-hilads?source=settings' as never)} />
              <ListRow icon="camera-outline" tone={tone('night_out')} title={t('photoRules.title', { ns: 'common' })} divider
                       onPress={() => router.push('/photo-rules?source=settings' as never)}/>
              {/* Rate Hilads (2026-12-24): the store page, never the in-app window. */}
              <ListRow icon="star-outline" tone={tone('taste')} title={t('hub.rate')} divider onPress={openStorePage} />
              {/* Send feedback (2026-12-26): separate from rating, always here. */}
              <ListRow icon="chatbubble-ellipses-outline" tone={tone('sip')} title={t('feedback.title')} divider
                       onPress={() => router.push('/settings/feedback' as never)} />
              <AppearanceRow divider tone={tone('local_find')} />
              <LanguageRow divider tone={tone('get_around')} />
              <DirectionsRow divider tone={tone('hidden_gem')} />
              <PhotoLocationRow divider tone={tone('sip')} line />
            </RowGroup>
            <GroupFooter items={[{ title: t('where.settingTitle', { ns: 'daily' }), text: t('hub.photoLocationLine') }]} />
          </>
        )}
        {footer}
      </ScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  content:    { paddingHorizontal: Spacing.md, paddingTop: Space.sm, gap: Space.sm },
  signOut:    { marginTop: Space.lg },
  footer:     { alignItems: 'center', gap: Space.xs, marginTop: Space.lg },
  version:    { ...Type.caption, color: c.muted, textAlign: 'center', paddingVertical: Space.xs },
  guest:      { gap: Space.md, padding: Space.lg },
  guestHead:  { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  guestBody:  { flex: 1, gap: Space.xs },
  guestName:  { ...Type.title, color: c.text },
  guestMeta:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm, flexWrap: 'wrap' },
  guestTitle: { ...Type.label, color: c.text },
  muted:      { ...Type.caption, color: c.muted },
});
