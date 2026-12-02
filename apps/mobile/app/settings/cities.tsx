/**
 * Settings › My cities (2026-12-01): two rows, each saved at once (no Save button), as before.
 * - Current city: where I play now (users.current_city_id); the row opens the same "Change where you play"
 *   screen as the top of Today, for everyone (it was a read-only "Home city" field, a picker for Legends).
 * - Back home: the home city of "And back home?" (users.home_city_ref), with its picker; an error if the save fails.
 */
import { useState } from 'react';
import { Alert, ScrollView, StyleSheet } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { useApp } from '@/context/AppContext';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { updateProfile } from '@/api/auth';
import { shortCityName } from '@/i18n/cityName';
import { Space, Spacing, type ThemeColors } from '@/constants';
import { CityFlag, ListRow, RowGroup, Screen, ScreenHeader } from '@/ui';
import { HomeCityPicker } from '@/features/compare/HomeCityPicker';
import { GroupFooter, toneOf } from '@/features/settings/SettingsParts';
import { track } from '@/services/analytics';
import type { HomeCityRef } from '@/types';

export default function SettingsCities() {
  const styles = useThemedStyles(makeStyles);
  const { theme: mode } = useTheme();
  const { t } = useTranslation('me');
  const router = useRouter();
  const { account, setAccount, city } = useApp();
  const [homeOpen, setHomeOpen] = useState(false);
  const dark = mode === 'dark';
  const home = account?.home_city_ref ?? null;
  const saveHome = async (ref: HomeCityRef | null) => {
    setHomeOpen(false);
    try {
      const { user } = await updateProfile({ home_city_ref: ref });
      setAccount(user);
    } catch {
      Alert.alert(t('hub.saveFailed'));
    }
  };
  return (
    <ScreenWrap title={t('hub.cities')}>
      <ScrollView contentContainerStyle={styles.content}>
        <RowGroup>
          <ListRow icon="navigate-outline" tone={toneOf('hidden_gem', dark)} title={t('hub.currentCity')} subtitle={t('hub.currentCityShort')}
                   value={city?.name ? shortCityName(city.name) : ''} leading={undefined}
                   onPress={() => { track('here_change', { from: city?.name ?? null, source: null, surface: 'settings' }); router.push('/switch-city?mode=here' as never); }} />
        </RowGroup>
        <RowGroup>
          <ListRow icon="home-outline" tone={toneOf('get_around', dark)} title={t('hub.backHome')} subtitle={t('hub.backHomeShort')}
                   value={home ? shortCityName(home.name) : t('backHomePlaceholder')}
                   leading={home ? <CityFlag country={home.country} size={16} /> : undefined}
                   onPress={() => setHomeOpen(true)} />
        </RowGroup>
        <GroupFooter items={[{ title: t('hub.currentCity'), text: t('hub.currentCityLine') }, { title: t('hub.backHome'), text: t('hub.backHomeLine') }]} />
      </ScrollView>
      <HomeCityPicker visible={homeOpen} selected={home} onPick={saveHome} onClear={() => saveHome(null)} onClose={() => setHomeOpen(false)} />
    </ScreenWrap>
  );
}

function ScreenWrap({ title, children }: { title: string; children: React.ReactNode }) {
  return <Screen><ScreenHeader title={title} testID="settings-cities" />{children}</Screen>;
}

const makeStyles = (_c: ThemeColors) => StyleSheet.create({
  content: { paddingHorizontal: Spacing.md, paddingTop: Space.sm, gap: Space.md },
});
