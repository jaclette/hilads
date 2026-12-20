import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Card, Sheet, SheetTitle, TextField } from '@/ui';
import { ApiError } from '@/api/client';
import { changeUnconfirmedEmail, confirmOwnEmail, sendEmailCode } from '@/api/auth';
import { track } from '@/services/analytics';
import type { User } from '@/types';

/**
 * Sign-up without the code (2026-12-17, owner): an account created on its address alone confirms it here, with a 6-digit
 * code, whenever it wants (reason 'account', from PendingEmailCard) or from the gentle step after its first photo
 * (reason 'after_photo', ConfirmLaterSheet; since 2026-12-20 the code no longer blocks the photo), so it can be recovered
 * and its Launch Trip points count. A bounced address, or one its real owner took back, is corrected first (a new address, then the code).
 * Events: email_confirm_shown {reason, mode}, email_confirm_code_sent, email_confirmed {reason}, email_confirm_failed
 * {step, reason}, email_changed.
 */
export function needsConfirm(a: User | null | undefined): boolean {
  return !!a && !a.email_verified && (!!a.email_pending || !!a.email_bounced || !!a.email_released);
}

const RESEND_AFTER = 30;

export function ConfirmEmailSheet({ visible, reason, onClose, onConfirmed }: {
  visible: boolean;
  reason: 'photo' | 'account' | 'after_photo';
  onClose: () => void;
  onConfirmed: () => void;
}) {
  const { t } = useTranslation('me');
  const styles = useThemedStyles(makeStyles);
  const { account, setAccount } = useApp();
  const fix = !account?.email || !!account?.email_bounced || !!account?.email_released;
  const [mode, setMode] = useState<'code' | 'edit'>('code');
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [wait, setWait] = useState(0);
  const submitted = useRef('');

  const fail = (step: string, err: unknown) => {
    const r = err instanceof ApiError ? (err.body?.code ?? `http_${err.status}`) : 'network';
    track('email_confirm_failed', { step, reason: r });
    const key = {
      invalid_email: 'trip.account.errEmail', too_soon: 'trip.account.errTooSoon', rate_limited: 'trip.account.errRateLimited',
      send_failed: 'trip.account.errSend', wrong_code: 'trip.account.errCode', code_expired: 'trip.account.errExpired',
      too_many_tries: 'trip.account.errTooMany', email_taken: 'trip.confirm.errTaken',
    }[r as string] ?? 'trip.account.errNetwork';
    setError(t(key));
    if (r === 'too_soon' && err instanceof ApiError && typeof err.body?.retryIn === 'number') setWait(err.body.retryIn);
  };

  const send = async (to: string) => {
    setBusy(true); setError(null);
    try {
      const r = await sendEmailCode(to);
      track('email_confirm_code_sent', { reason });
      setWait(r.resendIn || RESEND_AFTER);
    } catch (err) { fail('send', err); } finally { setBusy(false); }
  };

  useEffect(() => {
    if (!visible) return;
    const m = fix ? 'edit' : 'code';
    setMode(m); setCode(''); setError(null); submitted.current = ''; setEmail(fix ? '' : (account?.email ?? ''));
    track('email_confirm_shown', { reason, mode: m });
    if (!fix && account?.email) void send(account.email);
    // Opened once per showing; the account's address is read at that moment.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible]);

  useEffect(() => {
    if (wait <= 0) return;
    const id = setTimeout(() => setWait(w => w - 1), 1000);
    return () => clearTimeout(id);
  }, [wait]);

  // A corrected address: saved (a new link goes to it), then a code to it.
  const save = async () => {
    const e = email.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e)) { setError(t('trip.account.errEmail')); return; }
    setBusy(true); setError(null);
    try {
      const user = await changeUnconfirmedEmail(e);
      setAccount(user);
      track('email_changed', { reason });
      setMode('code'); setCode(''); submitted.current = '';
      setBusy(false);
      await send(e);
    } catch (err) { setBusy(false); fail('change', err); }
  };

  const verify = async (typed: string) => {
    const digits = typed.replace(/\D/g, '');
    const to = (account?.email ?? email).trim().toLowerCase();
    if (digits.length !== 6 || busy || submitted.current === digits || !to) return;
    submitted.current = digits;
    setBusy(true); setError(null);
    try {
      const user = await confirmOwnEmail(to, digits);
      setAccount(user);
      track('email_confirmed', { reason });
      onConfirmed();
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

  const to = account?.email ?? email.trim();
  return (
    <Sheet visible={visible} onClose={onClose} closeLabel={t('trip.account.close')}>
      <View style={styles.body} testID="confirm-email-sheet">
        <SheetTitle>{t(reason === 'photo' ? 'trip.confirm.titlePhoto' : 'trip.confirm.title')}</SheetTitle>
        {mode === 'edit' ? (
          <>
            <Text style={styles.line}>
              {account?.email_released ? t('trip.confirm.released')
                : account?.email_bounced && account.email ? t('trip.confirm.bounced', { email: account.email }) : t('trip.confirm.addEmail')}
            </Text>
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
              onSubmitEditing={() => void save()}
              error={error}
              testID="confirm-email"
            />
            <Button label={t('trip.confirm.save')} loading={busy} onPress={() => void save()} testID="confirm-save" />
          </>
        ) : (
          <>
            <Text style={styles.line}>{t(reason === 'photo' ? 'trip.confirm.linePhoto' : 'trip.confirm.line', { email: to })}</Text>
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
              testID="confirm-code"
            />
            <Button label={t('trip.account.continue')} loading={busy} disabled={code.length !== 6} onPress={() => void verify(code)} testID="confirm-verify" />
            <View style={styles.row}>
              <Button variant="link" size="sm" disabled={wait > 0 || busy || !to}
                      label={wait > 0 ? t('trip.account.resendIn', { s: wait }) : t('trip.account.resend')}
                      onPress={() => void send(to)} testID="confirm-resend" />
              <Button variant="link" size="sm" label={t('trip.confirm.wrong')}
                      onPress={() => { setMode('edit'); setEmail(''); setError(null); }} testID="confirm-change" />
            </View>
          </>
        )}
        <Text style={styles.note}>{t('trip.confirm.recover')}</Text>
      </View>
    </Sheet>
  );
}

/**
 * The gentle step after the first photo of an unconfirmed account (2026-12-20, owner): not a wall, "Enter code" or
 * "Later". Events: email_confirm_ask_shown, email_confirm_ask {choice: code | later}.
 */
export function ConfirmLaterSheet({ visible, onCode, onLater }: { visible: boolean; onCode: () => void; onLater: () => void }) {
  const { t } = useTranslation('me');
  const styles = useThemedStyles(makeStyles);
  useEffect(() => { if (visible) track('email_confirm_ask_shown', {}); }, [visible]);
  return (
    <Sheet visible={visible} onClose={() => { track('email_confirm_ask', { choice: 'later' }); onLater(); }} closeLabel={t('trip.confirm.later')}>
      <View style={styles.body} testID="confirm-later-sheet">
        <SheetTitle>{t('trip.confirm.pointsTitle')}</SheetTitle>
        <Text style={styles.line}>{t('trip.confirm.afterPhoto')}</Text>
        <Button label={t('trip.confirm.enterCode')} onPress={() => { track('email_confirm_ask', { choice: 'code' }); onCode(); }} testID="confirm-later-code" />
        <Button variant="link" label={t('trip.confirm.later')} onPress={() => { track('email_confirm_ask', { choice: 'later' }); onLater(); }} testID="confirm-later-later" />
      </View>
    </Sheet>
  );
}

/**
 * Trip's card for an account that is not confirmed yet (2026-12-17): it says plainly that such an account cannot be
 * recovered, and opens the sheet above. A bounced address, or one its owner took back, asks for a correction.
 */
export function PendingEmailCard() {
  const { t } = useTranslation('me');
  const styles = useThemedStyles(makeStyles);
  const { account } = useApp();
  const [open, setOpen] = useState(false);
  if (!needsConfirm(account)) return null;
  const fix = !account?.email || !!account?.email_bounced || !!account?.email_released;
  return (
    <Card style={styles.card} accessibilityRole="alert">
      <Text style={styles.title} accessibilityRole="header">{t(fix ? 'trip.confirm.fixTitle' : 'trip.confirm.pointsTitle')}</Text>
      {/* Since 2026-12-20 an unconfirmed account plays: its Launch Trip points wait for the email (Contest::load). */}
      <Text style={styles.line}>{t('trip.confirm.pointsLine')}</Text>
      <Text style={styles.line}>{t('trip.confirm.text')}</Text>
      <Button label={t(fix ? 'trip.confirm.fixButton' : 'trip.confirm.button')} size="sm"
              onPress={() => { track('email_confirm_open', { from: 'card', fix }); setOpen(true); }} testID="pending-email-open" />
      <ConfirmEmailSheet visible={open} reason="account" onClose={() => setOpen(false)} onConfirmed={() => setOpen(false)} />
    </Card>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  body:  { gap: Space.md, paddingBottom: Space.sm },
  line:  { ...Type.body, color: c.muted },
  note:  { ...Type.caption, color: c.muted, textAlign: 'center' },
  row:   { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  card:  { gap: Space.sm },
  title: { ...Type.label, color: c.text },
});
