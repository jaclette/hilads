/**
 * Settings › Account (2026-12-01): the email (read-only), then Delete account at the bottom of this screen,
 * with the same confirmation as before (the stores require it to be easy to find; it no longer sits next to
 * Save). The review account is signed out but kept by the server, as before.
 */
import { Alert, ScrollView, Text, View, StyleSheet } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import { useApp } from '@/context/AppContext';
import { useThemedStyles } from '@/context/ThemeContext';
import { deleteAccount } from '@/api/auth';
import { Radius, Space, Spacing, Type, type ThemeColors } from '@/constants';
import { Button, Screen, ScreenHeader } from '@/ui';

export default function SettingsAccount() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  const insets = useSafeAreaInsets();
  const { account, logout } = useApp();
  if (!account) return null;
  const onDelete = () => Alert.alert(t('deleteAccountTitle'), t('deleteAccountBody'), [
    { text: t('cancel', { ns: 'common' }), style: 'cancel' },
    {
      text: t('deleteAccountConfirm'), style: 'destructive',
      onPress: async () => {
        try { await deleteAccount(); await logout(); }
        catch { Alert.alert(t('errorTitle'), t('deleteAccountFail')); }
      },
    },
  ]);
  return (
    <Screen>
      <ScreenHeader title={t('hub.account')} testID="settings-account" />
      <ScrollView contentContainerStyle={[styles.content, { paddingBottom: Spacing.xl + insets.bottom }]}>
        {/* A plain row, not a field (2026-12-03 critique: a field that refuses input felt broken); selectable to copy. */}
        {account.email ? (
          <View style={styles.emailRow} accessible accessibilityLabel={`${t('fieldEmail')}, ${account.email}`}>
            <Text style={styles.emailLabel}>{t('fieldEmail')}</Text>
            <Text style={styles.emailValue} selectable>{account.email}</Text>
          </View>
        ) : null}
        <View style={styles.danger}>
          <Text style={styles.dangerTitle} accessibilityRole="header">{t('deleteAccount')}</Text>
          <Text style={styles.dangerLine}>{t('hub.deleteLine')}</Text>
          <Button variant="danger" icon="trash-outline" label={t('deleteAccount')} onPress={onDelete} testID="settings-delete" />
        </View>
      </ScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  content:     { flexGrow: 1, paddingHorizontal: Spacing.md, paddingTop: Space.sm, gap: Space.lg },
  danger:      { marginTop: 'auto', gap: Space.sm, paddingTop: Space.xl },
  emailRow:    { gap: 2, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  emailLabel:  { ...Type.caption, color: c.muted },
  emailValue:  { ...Type.body, color: c.text },
  dangerTitle: { ...Type.label, color: c.text },
  dangerLine:  { ...Type.caption, color: c.muted },
});
