/**
 * Settings › Privacy (2026-12-01): who sees what, each change applied at once.
 * - Show me in member lists (users.show_in_members): off leaves me out of every People list, city and World.
 * - Allow waves (users.allow_waves): off and the server refuses other players' waves.
 * - Show when I check a profile (users.show_profile_views, 2026-12-20): off = my visits aren't recorded nor notified,
 *   my past ones leave the others' lists, and my own Profile visitors stays hidden.
 * - Feature my photos (users.promo_consent): Hilads' Instagram / TikTok / YouTube posts, always credited.
 * - Photo location: the default place of new photos on the map; kept on this phone only.
 * A failed save shows an error and puts the switch back (it used to revert silently).
 */
import { Alert, ScrollView, Text, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { useApp } from '@/context/AppContext';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { savePrivacy } from '@/api/members';
import { answerPromo } from '@/api/auth';
import { Space, Spacing, Type, type ThemeColors } from '@/constants';
import { RowGroup, Screen, ScreenHeader } from '@/ui';
import { PhotoLocationRow } from '@/features/settings/PhotoLocationRow';
import { track } from '@/services/analytics';
import { GroupFooter, SwitchRow, toneOf } from '@/features/settings/SettingsParts';

export default function SettingsPrivacy() {
  const styles = useThemedStyles(makeStyles);
  const { theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const { account, setAccount } = useApp();
  if (!account) return null;
  const failed = () => Alert.alert(t('hub.saveFailed'));
  // Both on unless turned off; saved at once, reverted if the save fails.
  const setPrivacy = (key: 'allowWaves' | 'showInMembers' | 'showProfileViews', next: boolean) => {
    const prev = account;
    if (key === 'showProfileViews') track('privacy_profile_views_changed', { on: next, source: 'settings' });
    setAccount({ ...account, [key]: next });
    savePrivacy({ [key]: next }).catch(() => { setAccount(prev); failed(); });
  };
  // Off → 'no' (no photo); On → 'yes' (every photo, earlier ones too: an explicit choice).
  const setPromo = (on: boolean) => {
    const prev = account;
    const next = on ? 'yes' : 'no';
    setAccount({ ...account, promoConsent: next, promoAsk: false });
    answerPromo(next).catch(() => { setAccount(prev); failed(); });
  };
  return (
    <Screen>
      <ScreenHeader title={t('hub.privacy')} testID="settings-privacy" />
      <ScrollView contentContainerStyle={styles.content}>
        <Text style={styles.intro}>{t('hub.privacyIntro')}</Text>
        <RowGroup>
          <SwitchRow icon="people-outline" theme="night_out" title={t('settings.showInMembers', { ns: 'members' })} line={t('hub.membersShort')}
                     value={account.showInMembers !== false} onChange={v => setPrivacy('showInMembers', v)} testID="privacy-members" />
          <SwitchRow icon="hand-left-outline" theme="local_find" title={t('settings.allowWaves', { ns: 'members' })} line={t('hub.wavesShort')} divider
                     value={account.allowWaves !== false} onChange={v => setPrivacy('allowWaves', v)} testID="privacy-waves" />
          {/* Profile visitors (2026-12-20): off = I browse privately (and don't see my own visitors). */}
          <SwitchRow icon="eye-outline" theme="hidden_gem" title={t('visitors.setting', { ns: 'members' })} line={t('visitors.settingShort', { ns: 'members' })} divider
                     value={account.showProfileViews !== false} onChange={v => setPrivacy('showProfileViews', v)} testID="privacy-profile-views" />
          <SwitchRow icon="images-outline" theme="taste" title={t('promo.setting', { ns: 'common' })} line={t('hub.promoShort')} divider
                     value={account.promoConsent !== 'no'} onChange={setPromo} testID="privacy-promo" />
        </RowGroup>
        <GroupFooter items={[
          { title: t('settings.showInMembers', { ns: 'members' }), text: t('hub.membersLine') },
          { title: t('settings.allowWaves', { ns: 'members' }), text: t('hub.wavesLine') },
          { title: t('visitors.setting', { ns: 'members' }), text: t('visitors.settingLine', { ns: 'members' }) },
          { title: t('promo.setting', { ns: 'common' }), text: t('hub.promoLine') },
        ]} />
        <RowGroup>
          <PhotoLocationRow tone={toneOf('hidden_gem', mode === 'dark')} line />
        </RowGroup>
        <GroupFooter items={[{ text: t('hub.photoLocationLine') }]} />
      </ScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  content: { paddingHorizontal: Spacing.md, paddingTop: Space.sm, paddingBottom: Spacing.xl, gap: Space.md },
  intro:   { ...Type.body, color: c.muted },
});
