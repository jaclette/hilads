import { useEffect, type ComponentProps } from 'react';
import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Border, Gutter, Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Screen, ScreenHeader } from '@/ui';
import { track } from '@/services/analytics';

type Icon = ComponentProps<typeof Ionicons>['name'];

/**
 * Photo rules (owner, 2026-12-21): what a Daily photo may show. Opened from the How it works sheet, the caption
 * step, Settings and the "Your photo was removed" notification (?source=).
 */
const RULES: { key: string; icon: Icon }[] = [
  { key: 'rule1', icon: 'camera-outline' },
  { key: 'rule2', icon: 'warning-outline' },
  { key: 'rule3', icon: 'eye-off-outline' },
  { key: 'rule4', icon: 'chatbubble-ellipses-outline' },
  { key: 'rule5', icon: 'people-outline' },
  { key: 'rule6', icon: 'lock-closed-outline' },
];

export default function PhotoRulesScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const router = useRouter();
  const { source } = useLocalSearchParams<{ source?: string }>();
  useEffect(() => { track('photo_rules_shown', { source: source ?? 'link' }); }, [source]);

  return (
    <Screen edges={['top', 'bottom']}>
      <ScreenHeader title={t('photoRules.title')} onBack={() => (router.canGoBack() ? router.back() : router.replace('/(tabs)/today' as never))}
                    testID="photo-rules" />
      <ScrollView contentContainerStyle={styles.body}>
        {RULES.map(r => (
          <View key={r.key} style={styles.row}>
            <View style={styles.icon}><Ionicons name={r.icon} size={22} color={colors.text} /></View>
            <Text style={styles.text}>{t(`photoRules.${r.key}`)}</Text>
          </View>
        ))}
        <Text style={styles.footer}>{t('photoRules.footer')}</Text>
      </ScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  body:   { paddingHorizontal: Gutter, paddingTop: Space.xs, paddingBottom: Space.lg, gap: Space.sm },
  row:    { flexDirection: 'row', alignItems: 'center', gap: Space.md, backgroundColor: c.bg2, borderWidth: Border, borderColor: c.line,
            borderRadius: Radius.card, paddingVertical: Space.md, paddingHorizontal: Space.md },
  icon:   { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center', backgroundColor: c.primaryTint },
  text:   { ...Type.body, flex: 1, minWidth: 0, color: c.text },
  footer: { ...Type.caption, color: c.muted, marginTop: Space.sm },
});
