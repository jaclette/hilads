import { useEffect, useRef, useState } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import i18n from '@/i18n';
import { Text, View, StyleSheet } from 'react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Spacing, type ThemeColors } from '@/constants';
import { Button, Chip, EmptyState, Screen, ScreenHeader, TextField } from '@/ui';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { track } from '@/services/analytics';
import { dailyErrorCode, markWinnerFormOpened, sendWinnerChallenge } from '@/api/daily';
import { THEME_KEYS, themeName } from '@/features/daily/themes';
import { setWinnerState, useWinner } from '@/features/winner/useWinner';
import { winnerDay } from '@/features/winner/WinnerCard';
import type { DailyThemeKey } from '@/types';
import { KeyboardForm } from '@/ui/keyboard';

const TEXT_MAX = 60;

/**
 * The day's winner writes the challenge everyone plays on the planned day (2026-12-22): a theme, one sentence of 60
 * characters, a guidance line. Hilads reviews, translates and schedules it; the player is told by push.
 * 2026-12-23 (daily trial): three example ideas (a tap writes one), "write it in your own language" (the app's
 * language goes with it, the server translates from it), and the draft kept on the phone per right until it is sent.
 */
const draftKey = (rightId: string) => `winner_draft_${rightId}`;
const EXAMPLES = ['example1', 'example2', 'example3'] as const;
export default function WinnerChallengeScreen() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account } = useApp();
  const state = useWinner(account?.id ?? null);
  const { from } = useLocalSearchParams<{ from?: string }>();
  const right = state?.right ?? null;

  const [text, setText]   = useState('');
  const [theme, setTheme] = useState<DailyThemeKey | null>(null);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent]   = useState(false);

  // The draft, per right: back on the form after leaving it, the text and theme are still there.
  const draftLoaded = useRef<string | null>(null);
  useEffect(() => {
    if (!right || right.preview || draftLoaded.current === right.id) return;
    draftLoaded.current = right.id;
    AsyncStorage.getItem(draftKey(right.id)).then(raw => {
      if (!raw) return;
      try {
        const d = JSON.parse(raw) as { text?: string; theme?: DailyThemeKey | null };
        if (typeof d.text === 'string') setText(cur => cur || d.text!);
        if (d.theme) setTheme(cur => cur ?? d.theme!);
      } catch { /* a broken draft: start empty */ }
    }).catch(() => {});
  }, [right]);
  useEffect(() => {
    if (!right || right.preview || draftLoaded.current !== right.id) return;
    const id = setTimeout(() => {
      if (text.trim() === '' && theme === null) void AsyncStorage.removeItem(draftKey(right.id));
      else void AsyncStorage.setItem(draftKey(right.id), JSON.stringify({ text, theme }));
    }, 400);
    return () => clearTimeout(id);
  }, [right, text, theme]);

  const tracked = useRef(false);
  useEffect(() => {
    if (!account) { router.replace('/auth-gate?reason=create_challenge' as never); return; }
    if (tracked.current || !right) return;
    tracked.current = true;
    if (!right.preview) {
      const src = ['dm', 'card', 'celebration', 'push'].includes(String(from)) ? String(from) : 'other';
      track('winner_form_opened', { place: right.place, status: right.status, from: src });
      void markWinnerFormOpened(right.id, src);
    }
  }, [account, router, right, from]);

  const length = [...text.trim()].length;
  const canSend = !!right && length > 0 && length <= TEXT_MAX && theme !== null && !sending;

  const submit = async () => {
    if (!canSend || !right || !theme) return;
    setSending(true);
    setError(null);
    try {
      const next = await sendWinnerChallenge({ id: right.id, theme, text: text.trim(), locale: i18n.language });
      void AsyncStorage.removeItem(draftKey(right.id));
      if (!right.preview) track('winner_challenge_sent', { theme, length, place: right.place, again: right.status === 'redo' });
      setWinnerState(next);
      setSent(true);
    } catch (err) {
      const code = dailyErrorCode(err) ?? 'generic';
      setError(t(`winner.errors.${code}`, { defaultValue: t('errors.generic') }));
    } finally {
      setSending(false);
    }
  };

  if (sent) {
    return (
      <Screen>
        <View style={styles.center}>
          <EmptyState icon="trophy-outline" title={t('winner.sentTitle')} body={t('winner.sentBody')}
                      action={<Button label={t('winner.backToday')} onPress={() => router.dismissTo('/(tabs)/today' as never)} style={styles.stretch} />} />
        </View>
      </Screen>
    );
  }

  if (!right || (right.status !== 'open' && right.status !== 'redo')) {
    return (
      <Screen>
        <ScreenHeader title={t('winner.formTitle')} />
        <View style={styles.center}>
          <EmptyState icon="trophy-outline" title={t('winner.noRightTitle')} body={t('winner.noRightBody')} />
        </View>
      </Screen>
    );
  }

  return (
    <Screen>
      <ScreenHeader title={t('winner.formTitle')} />
      <KeyboardForm contentContainerStyle={styles.body} padBottom footerStyle={styles.footer} footer={
        <Button label={t('winner.send')} onPress={submit} disabled={!canSend && !sending} loading={sending} testID="winner-send" />
      }>
        <Text style={styles.lead}>{t('winner.formLead', { day: winnerDay(right.targetDate) })}</Text>
        {!!right.message && (
          <View style={styles.note}>
            <Text style={styles.noteTitle}>{t('winner.againTitle')}</Text>
            <Text style={styles.noteText}>{right.message}</Text>
          </View>
        )}

        <Text style={styles.label}>{t('winner.themeLabel')}</Text>
        <View style={styles.themes}>
          {THEME_KEYS.map(k => (
            <Chip key={k} variant="filter" label={themeName(k)} selected={theme === k} onPress={() => setTheme(k)} />
          ))}
        </View>

        <TextField label={t('winner.textLabel')} value={text} testID="winner-text" onChangeText={setText}
                   placeholder={t('winner.textPlaceholder')} maxLength={TEXT_MAX + 10} autoCapitalize="sentences" />
        <Text style={[styles.counter, length > TEXT_MAX && styles.counterOver, length > 50 && length <= TEXT_MAX && styles.counterNear]}>
          {length} / {TEXT_MAX}
        </Text>
        <Text style={styles.label}>{t('winner.examplesLabel')}</Text>
        <View style={styles.themes}>
          {EXAMPLES.map(k => (
            <Chip key={k} variant="filter" label={t(`winner.${k}`)} selected={text.trim() === t(`winner.${k}`)}
                  onPress={() => { setText(t(`winner.${k}`)); if (!right.preview) track('winner_example_tapped', { example: k }); }} />
          ))}
        </View>
        <Text style={styles.guide}>{t('winner.ownLanguage')}</Text>
        <Text style={styles.guide}>{t('winner.guidance')}</Text>

        {!!error && <View style={styles.errorBox}><Text style={styles.errorText}>{error}</Text></View>}
      </KeyboardForm>
    </Screen>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  center:      { flex: 1, justifyContent: 'center', padding: Spacing.lg },
  stretch:     { alignSelf: 'stretch', marginTop: Spacing.sm },
  body:        { padding: Spacing.md, paddingTop: Spacing.sm, gap: Space.md, paddingBottom: 48 },
  lead:        { fontSize: FontSizes.lg, fontWeight: '800', color: c.text },
  note:        { borderRadius: Radius.button, backgroundColor: c.goldTint, borderWidth: 1, borderColor: c.gold, padding: Space.md, gap: Space.xs },
  noteTitle:   { fontSize: FontSizes.xs, fontWeight: '800', color: c.text },
  noteText:    { fontSize: FontSizes.sm, fontWeight: '500', color: c.text },
  label:       { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted, marginTop: Space.xs },
  themes:      { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  counter:     { alignSelf: 'flex-end', fontSize: FontSizes.xs, color: c.muted, fontWeight: '700' },
  counterNear: { color: c.warning },
  counterOver: { color: c.red },
  guide:       { fontSize: FontSizes.xs, fontWeight: '500', color: c.muted },
  errorBox:    { borderRadius: Radius.button, borderWidth: 1.5, borderColor: c.red, padding: Space.md },
  errorText:   { fontSize: FontSizes.xs, color: c.red, fontWeight: '600' },
  footer:      { padding: Spacing.md, paddingTop: Space.md, borderTopWidth: 1, borderTopColor: c.line, backgroundColor: c.bg },
});
