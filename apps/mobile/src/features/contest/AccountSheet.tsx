import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useKeyboardState } from 'react-native-keyboard-controller';
import { Trans, useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Sheet, SheetTitle, TextField } from '@/ui';
import { ApiError } from '@/api/client';
import { sendEmailCode, startEmailSignup, verifyEmailCode } from '@/api/auth';
import type { User } from '@/types';
import { clearPendingInvite, pendingInvite } from '@/features/invites/invite';
import { identifyUser, setAnalyticsContext, track } from '@/services/analytics';
import { openUrl } from '@/lib/openUrl';

/**
 * "Your account in 10 seconds" (2026-12-12, owner): the app's sign-up sheet, opened by a guest's "I'm in · Create my
 * account" on Trip. Since 2026-12-17 (owner: the code must no longer slow sign-up down) a NEW address creates the account
 * at once, unconfirmed: guess and early guess bonus with it, a confirmation link emailed in the background, a code asked
 * before the first photo (ConfirmEmailSheet). An address that already has an account gets a 6-digit code, which signs
 * in to it. Google, Apple (iOS) and Facebook join it with the 2.3.0 store build. "Not now" keeps today's
 * push-only "I'm in". The terms line is one string (trip.account.terms) with two links, easy to change.
 *
 * Events (source = where the sheet was opened): signup_sheet_shown, signup_method_chosen, signup_email_submitted,
 * signup_code_sent, signup_code_entered, signup_account_created {method email_sheet | email_code}, signup_failed {step,
 * reason}, signup_not_now {step}.
 */
const BASE = process.env.EXPO_PUBLIC_BASE_URL || 'https://hilads.live';
const RESEND_AFTER = 30;

export function AccountSheet({ visible, source, answerDate, bonusPoints, onClose, onNotNow, onDone }: {
  visible: boolean;
  source: string;
  /** "January 1": the line under the title. */
  answerDate: string;
  /** The early guess bonus's points when it can still be earned with a guess made (2026-12-14), else none. */
  bonusPoints?: number | null;
  onClose: () => void;
  /** "Not now, just notify me": today's guest "I'm in". */
  onNotNow: () => void;
  onDone: (created: boolean) => void;
}) {
  const { t } = useTranslation('me');
  const styles = useThemedStyles(makeStyles);
  // iOS floats a return button above the number pad: keep the last row clear of it.
  const keyboardOpen = useKeyboardState(k => k.isVisible);
  const { identity, joined, setAccount, arriveAsAccount } = useApp();
  const [step, setStep] = useState<'email' | 'code'>('email');
  // The code step is only for an address that already has an account (2026-12-17).
  const [existing, setExisting] = useState(false);
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [wait, setWait] = useState(0);
  const submitted = useRef('');

  useEffect(() => {
    if (!visible) return;
    setStep('email'); setExisting(false); setCode(''); setError(null); submitted.current = '';
    track('signup_sheet_shown', { source, methods: 'email' });
  }, [visible, source]);

  // "Resend code" after 30 seconds.
  useEffect(() => {
    if (wait <= 0) return;
    const id = setTimeout(() => setWait(w => w - 1), 1000);
    return () => clearTimeout(id);
  }, [wait]);

  const fail = (stepName: string, err: unknown) => {
    const reason = err instanceof ApiError ? (err.body?.code ?? `http_${err.status}`) : 'network';
    track('signup_failed', { source, method: 'email', step: stepName, reason });
    const key = {
      invalid_email: 'errEmail', too_soon: 'errTooSoon', rate_limited: 'errRateLimited', send_failed: 'errSend',
      wrong_code: 'errCode', code_expired: 'errExpired', too_many_tries: 'errTooMany', account_deleted: 'errDeleted',
    }[reason as string] ?? 'errNetwork';
    if (stepName === 'create' && reason === 'rate_limited') { setError(t('trip.account.errTooManyHere')); return; }
    setError(t(`trip.account.${key}`));
    if (reason === 'too_soon' && err instanceof ApiError && typeof err.body?.retryIn === 'number') setWait(err.body.retryIn);
  };

  // Signed in (created now, or the code's account): the same hand-off either way.
  const signedIn = (user: User, created: boolean, method: 'email_sheet' | 'email_code') => {
    clearPendingInvite();
    setAccount(user);
    identifyUser(user.id, { account_type: 'registered' });
    setAnalyticsContext({ is_guest: false, user_id: user.id, guest_id: null });
    track('user_authenticated');
    if (created) track('auth_signup');
    track('signup_account_created', { source, method, created, verified: method === 'email_code' });
    track('guest_signup_completed', { action: source, method, created });
    // Already in a city: the account arrives there, with a new presence session.
    if (joined) arriveAsAccount(user.display_name, user.id).catch(() => {});
    onDone(created);
  };

  // "Create my account": a new address is an account at once; one that has an account gets a code.
  const create = async () => {
    const e = email.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e) || busy) { if (!busy) setError(t('trip.account.errEmail')); return; }
    track('signup_method_chosen', { source, method: 'email' });
    track('signup_email_submitted', { source });
    setBusy(true); setError(null);
    let r: Awaited<ReturnType<typeof startEmailSignup>>;
    try {
      r = await startEmailSignup(e, identity?.nickname ?? null, await pendingInvite(), { flow: source });
    } catch (err) { setBusy(false); fail('create', err); return; }
    setBusy(false);
    if ('user' in r) { signedIn(r.user, true, 'email_sheet'); return; }
    setExisting(true);
    await send(false);
  };

  const send = async (again = false) => {
    const e = email.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e)) { setError(t('trip.account.errEmail')); return; }
    setBusy(true); setError(null);
    try {
      const r = await sendEmailCode(e);
      track('signup_code_sent', { source, resend: again });
      setStep('code'); setCode(''); submitted.current = '';
      setWait(r.resendIn || RESEND_AFTER);
    } catch (err) { fail(again ? 'resend' : 'send', err); } finally { setBusy(false); }
  };

  const verify = async (typed: string) => {
    const digits = typed.replace(/\D/g, '');
    if (digits.length !== 6 || busy || submitted.current === digits) return;
    submitted.current = digits;
    track('signup_code_entered', { source });
    setBusy(true); setError(null);
    try {
      const invite = await pendingInvite();
      const { user, created } = await verifyEmailCode(email.trim().toLowerCase(), digits, identity?.nickname ?? null, invite, { flow: source });
      signedIn(user, created, 'email_code');
    } catch (err) {
      submitted.current = '';
      fail('verify', err);
    } finally { setBusy(false); }
  };

  const onCode = (v: string) => {
    const digits = v.replace(/\D/g, '').slice(0, 6);
    setCode(digits);
    if (error) setError(null);
    if (digits.length === 6) void verify(digits);
  };

  const notNow = () => { track('signup_not_now', { source, step }); onNotNow(); };
  const open = (path: string) => () => { openUrl(`${BASE}${path}`); };

  return (
    <Sheet visible={visible} onClose={onClose} closeLabel={t('trip.account.close')}>
      <View style={styles.body} testID="account-sheet">
        <SheetTitle>{bonusPoints ? t('trip.account.titleBonus', { n: bonusPoints }) : t('trip.account.title')}</SheetTitle>
        {step === 'email' ? (
          <>
            <Text style={styles.line}>{t('trip.account.lineNow', { date: answerDate })}</Text>
            <TextField
              value={email}
              onChangeText={v => { setEmail(v); if (error) setError(null); }}
              placeholder={t('trip.account.emailPh')}
              accessibilityLabel={t('trip.account.email')}
              keyboardType="email-address"
              textContentType="emailAddress"
              autoComplete="email"
              autoCapitalize="none"
              autoCorrect={false}
              returnKeyType="go"
              onSubmitEditing={() => void create()}
              error={error}
              testID="account-email"
            />
            <Button label={t('trip.account.create')} loading={busy} onPress={() => void create()} testID="account-send" />
          </>
        ) : (
          <>
            <Text style={styles.line}>{t(existing ? 'trip.account.existingSentTo' : 'trip.account.sentTo', { email: email.trim() })}</Text>
            <TextField
              value={code}
              onChangeText={onCode}
              placeholder="123456"
              accessibilityLabel={t('trip.account.code')}
              keyboardType="number-pad"
              textContentType="oneTimeCode"
              autoComplete="one-time-code"
              maxLength={14}
              returnKeyType="done"
              onSubmitEditing={() => void verify(code)}
              autoFocus
              error={error}
              testID="account-code"
            />
            <Button label={t('trip.account.continue')} loading={busy} disabled={code.length !== 6} onPress={() => void verify(code)} testID="account-verify" />
            <View style={styles.row}>
              <Button variant="link" size="sm" disabled={wait > 0 || busy}
                      label={wait > 0 ? t('trip.account.resendIn', { s: wait }) : t('trip.account.resend')}
                      onPress={() => void send(true)} testID="account-resend" />
              <Button variant="link" size="sm" label={t('trip.account.changeEmail')}
                      onPress={() => { setStep('email'); setExisting(false); setError(null); }} testID="account-change-email" />
            </View>
          </>
        )}
        <Text style={styles.terms}>
          <Trans t={t} i18nKey="trip.account.terms"
                 components={{ terms: <Text style={styles.link} onPress={open('/terms')} accessibilityRole="link" />,
                               privacy: <Text style={styles.link} onPress={open('/privacy')} accessibilityRole="link" /> }} />
        </Text>
        <Button variant="link" size="sm" label={t('trip.account.notNow')} onPress={notNow} testID="account-not-now" />
        {keyboardOpen && <View style={styles.keyboardGap} />}
      </View>
    </Sheet>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  body:  { gap: Space.md, paddingBottom: Space.sm },
  keyboardGap: { height: 40 },
  line:  { ...Type.body, color: c.muted },
  row:   { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  terms: { ...Type.caption, color: c.muted, textAlign: 'center' },
  link:  { color: c.primaryText, textDecorationLine: 'underline' },
});
