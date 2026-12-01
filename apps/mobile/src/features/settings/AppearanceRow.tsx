import { useState } from 'react';
import { Alert, Text, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { updateProfile } from '@/api/auth';
import { ListRow, Sheet, SheetTitle, Tappable } from '@/ui';

/**
 * Settings › Appearance (2026-12-01): Light or Dark in a small sheet, applied at once (this device, and the
 * account for members so it follows them). If the account save fails: an error, and the choice reverts.
 */
export function AppearanceRow({ divider = false, tone }: { divider?: boolean; tone?: { fill: string; ink: string } }) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme, setTheme } = useTheme();
  const { t } = useTranslation('me');
  const { account } = useApp();
  const [open, setOpen] = useState(false);
  const label = (k: 'light' | 'dark') => (k === 'dark' ? t('themeDark') : t('themeLight'));
  const choose = (next: 'light' | 'dark') => {
    setOpen(false);
    if (next === theme) return;
    const prev = theme;
    setTheme(next);
    if (account?.id) {
      updateProfile({ theme: next }).catch(() => {
        setTheme(prev);
        Alert.alert(t('hub.saveFailed'));
      });
    }
  };
  return (
    <>
      <ListRow icon={theme === 'dark' ? 'moon-outline' : 'sunny-outline'} tone={tone} title={t('appearance')} value={label(theme === 'dark' ? 'dark' : 'light')}
               divider={divider} onPress={() => setOpen(true)} />
      <Sheet visible={open} onClose={() => setOpen(false)} closeLabel={t('close', { ns: 'common' })}>
        <SheetTitle>{t('appearance')}</SheetTitle>
        {(['light', 'dark'] as const).map(k => {
          const on = (theme === 'dark' ? 'dark' : 'light') === k;
          return (
            <Tappable key={k} style={styles.option} onPress={() => choose(k)} accessibilityRole="radio" accessibilityState={{ checked: on }} testID={`appearance-${k}`}>
              <Ionicons name={k === 'dark' ? 'moon-outline' : 'sunny-outline'} size={20} color={colors.text} />
              <Text style={[styles.optionText, on && styles.optionOn]}>{label(k)}</Text>
              {on && <Ionicons name="checkmark" size={20} color={colors.primaryText} />}
            </Tappable>
          );
        })}
      </Sheet>
    </>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  option:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 52, paddingHorizontal: Space.lg },
  optionText: { flex: 1, ...Type.body, color: c.text },
  optionOn:   { fontWeight: '800' },
});
