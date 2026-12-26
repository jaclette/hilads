/**
 * Settings › Send feedback (owner, 2026-12-26): a few words to the team, read in Admin › Growth › Reviews. Separate
 * from rating: always in Settings, never shown before or after the store's review window, and it never decides who is
 * asked to rate. Guests too.
 */
import { useState } from 'react';
import { Text, StyleSheet } from 'react-native';
import { router } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { KeyboardAwareScrollView } from 'react-native-keyboard-controller';
import { api } from '@/api/client';
import { useThemedStyles } from '@/context/ThemeContext';
import { Space, Spacing, Type, type ThemeColors } from '@/constants';
import { Button, Screen, ScreenHeader, TextField } from '@/ui';
import { track } from '@/services/analytics';

export default function SettingsFeedback() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  const [text, setText] = useState('');
  const [state, setState] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const send = async () => {
    if (!text.trim() || state === 'sending') return;
    setState('sending');
    try {
      await api.post('/me/feedback', { text: text.trim() });
      track('feedback_sent', { length: text.trim().length });
      setState('sent');
    } catch {
      setState('error');
    }
  };
  return (
    <Screen>
      <ScreenHeader title={t('feedback.title')} testID="settings-feedback" />
      <KeyboardAwareScrollView keyboardShouldPersistTaps="handled" bottomOffset={24} contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        {state === 'sent' ? (
          <>
            <Text style={styles.done}>{t('feedback.thanks')}</Text>
            <Text style={styles.intro}>{t('feedback.thanksLine')}</Text>
            <Button label={t('feedback.back')} onPress={() => router.back()} />
          </>
        ) : (
          <>
            <Text style={styles.intro}>{t('feedback.intro')}</Text>
            <TextField value={text} onChangeText={v => { setText(v); if (state === 'error') setState('idle'); }} multiline maxLength={2000}
                       placeholder={t('feedback.placeholder')} accessibilityLabel={t('feedback.title')}
                       error={state === 'error' ? t('feedback.failed') : null} testID="feedback-text" />
            <Button label={t('feedback.send')} onPress={send} disabled={!text.trim() || state === 'sending'} loading={state === 'sending'} testID="feedback-send" />
          </>
        )}
      </KeyboardAwareScrollView>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  content: { paddingHorizontal: Spacing.md, paddingTop: Space.sm, paddingBottom: Spacing.xl, gap: Space.md },
  intro:   { ...Type.body, color: c.muted },
  done:    { ...Type.title, color: c.text },
});
