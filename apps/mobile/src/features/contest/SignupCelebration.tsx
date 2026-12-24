import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Linking, Modal, Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import Animated, { Easing, useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withTiming } from 'react-native-reanimated';
import * as Notifications from 'expo-notifications';
import * as Haptics from 'expo-haptics';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import { Space, Gutter, Radius, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Button, Card, IconButton, TextField } from '@/ui';
import { Confetti } from '@/ui/joy';
import { checkUsernameAvailability, updateProfile } from '@/api/auth';
import { requestAndRegisterPush } from '@/services/push';
import { track } from '@/services/analytics';
import { holdScreen } from '@/lib/celebrationQueue';
import { nextStepAfterCelebration } from '@/features/nextStep/nextStep';
import { holdPlacedBanner } from '@/components/PlacedCityBanner';

type Push = 'checking' | 'ask' | 'on' | 'off';
type UStatus = 'idle' | 'short' | 'checking' | 'available' | 'taken' | 'invalid';

/**
 * After sign-up (2026-12-17, owner; docs/mockups/after-signup-celebration.html): a full screen, once, right after an
 * account is created from the Trip tab's account sheet. The stamp drops in and confetti falls (once; nothing moves with
 * Reduce Motion), then what the player got (username, the guess, the head start, the answer's date with "Notify me") and
 * one next step: today's challenge as practice (contest points start on the season's first day).
 * Then (2026-12-17, owner) the invite bonus: "Invite your crew", +N contest points per friend whose first photo is approved
 * (Admin's value), shown only while the bonus is on and open; its button opens the invite screen (its card and channels).
 * Events: celebration_shown, celebration_username_changed, celebration_notify_tapped {result}, celebration_play_tapped (its
 * button opens the camera, 2026-12-24: then celebration_camera_opened / _photo_taken / _left_without_photo in daily/proof),
 * celebration_share_tapped, celebration_closed {acted}; "What's Hilads?" is counted by whats_hilads_shown {source: celebration}.
 */
export function SignupCelebration({ visible, guess, bonus, answerDate, startDate, invitePoints, challenge, onClose, onPlay, onShare, onWhatsHilads }: {
  visible: boolean;
  /** The guessed country's name, or null (no guess). */
  guess: string | null;
  /** The head start's points once banked, else null (row hidden). */
  bonus: number | null;
  answerDate: string;
  startDate: string;
  onClose: () => void;
  /** "What's Hilads?" (2026-12-19): the game explained, for a newcomer the contest brought (opens /whats-hilads). */
  onWhatsHilads?: () => void;
  onPlay: () => void;
  /** Today's challenge (2026-12-24, owner): read right above the button, before the camera opens. Null: not loaded. */
  challenge?: string | null;
  /** The invite bonus's points per friend while it is on and open (Admin), else null (no card). */
  invitePoints?: number | null;
  onShare?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const insets = useSafeAreaInsets();
  const reduced = useReducedMotion();
  const { account, setAccount } = useApp();
  const acted = useRef(false);
  const [push, setPush] = useState<Push>('checking');
  const [editing, setEditing] = useState(false);
  const [name, setName] = useState('');
  const [uStatus, setUStatus] = useState<UStatus>('idle');
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  // The stamp: from big, tilted and clear to its place, with a short overshoot.
  const drop = useSharedValue(reduced ? 1 : 0);
  const stampStyle = useAnimatedStyle(() => ({
    opacity: drop.value,
    transform: [{ scale: 2.1 - 1.1 * drop.value }, { rotate: `${-34 + 24 * drop.value}deg` }],
  }));

  useEffect(() => {
    if (!visible) return undefined;
    acted.current = false;
    setEditing(false); setSaveError(null);
    track('celebration_shown', { bonus: bonus ?? 0, guess: !!guess });
    nextStepAfterCelebration();   // the camera is offered here: Today's next-step card skips step 1 this session
    void Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    drop.value = reduced ? 1 : withDelay(150, withTiming(1, { duration: 550, easing: Easing.bezier(0.2, 1.5, 0.4, 1) }));
    // What the system already knows: allowed, refused for good (then Settings), or still askable. Android 13+ says
    // 'denied' before it has ever asked (2026-12-18: all 5 taps on new Android installs went to Settings), so only
    // a 'denied' that can't be asked again is a refusal, as features/pushAsk does.
    Notifications.getPermissionsAsync()
      .then(p => setPush(p.status === 'granted' ? 'on' : p.status === 'denied' && p.canAskAgain === false ? 'off' : 'ask'))
      .catch(() => setPush('ask'));
    const releases = [holdScreen('signup-celebration'), holdPlacedBanner('signup-celebration')];
    return () => releases.forEach(r => r());
  }, [visible]); // eslint-disable-line react-hooks/exhaustive-deps

  const close = () => {
    track('celebration_closed', { acted: acted.current });
    onClose();
  };

  const notify = async () => {
    acted.current = true;
    if (push === 'off') {
      track('celebration_notify_tapped', { result: 'settings' });
      Linking.openSettings().catch(() => {});
      return;
    }
    setPush('checking');
    await requestAndRegisterPush(null, { prompt: true }).catch(() => null);
    const p = await Notifications.getPermissionsAsync().catch(() => null);
    const on = p?.status === 'granted';
    // Refused now: Settings next time only once the system won't ask again (Android asks twice).
    setPush(on ? 'on' : p?.canAskAgain === false ? 'off' : 'ask');
    track('celebration_notify_tapped', { result: on ? 'granted' : 'denied' });
  };

  // The username: checked as it is typed (the server leaves out my own); Cancel keeps the one I have.
  const onName = (val: string) => {
    const cleaned = val.toLowerCase().replace(/[^a-z0-9_]/g, '');
    setName(cleaned);
    setSaveError(null);
    if (timer.current) clearTimeout(timer.current);
    if (cleaned === (account?.username ?? '')) { setUStatus('idle'); return; }
    if (cleaned.length < 3) { setUStatus(cleaned.length ? 'short' : 'idle'); return; }
    setUStatus('checking');
    timer.current = setTimeout(async () => {
      try {
        const r = await checkUsernameAvailability(cleaned);
        setUStatus(!r.valid ? 'invalid' : r.available ? 'available' : 'taken');
      } catch { setUStatus('idle'); }
    }, 400);
  };
  const startEdit = () => { setName(account?.username ?? ''); setUStatus('idle'); setSaveError(null); setEditing(true); };
  const cancelEdit = () => { if (timer.current) clearTimeout(timer.current); setEditing(false); };
  const save = async () => {
    if (uStatus !== 'available' || saving) return;
    setSaving(true); setSaveError(null);
    try {
      const { user } = await updateProfile({ username: name, display_name: name } as Parameters<typeof updateProfile>[0]);
      setAccount(user);
      acted.current = true;
      track('celebration_username_changed');
      setEditing(false);
    } catch (err) {
      const taken = (err as { status?: number })?.status === 409;
      if (taken) setUStatus('taken'); else setSaveError(t('errSave'));
    } finally { setSaving(false); }
  };

  const message = uStatus === 'available' ? t('available', { username: name })
    : uStatus === 'taken' ? t('errUsernameTaken')
    : uStatus === 'invalid' ? t('trip.celebrate.usernameRules')
    : uStatus === 'short' ? t('trip.celebrate.usernameShort')
    : null;
  const bad = uStatus === 'taken' || uStatus === 'invalid' || uStatus === 'short';
  const right = uStatus === 'checking' ? <ActivityIndicator size="small" color={colors.muted} />
    : uStatus === 'available' ? <Ionicons name="checkmark-circle" size={20} color={colors.localText} />
    : bad ? <Ionicons name="close-circle" size={20} color={colors.red} /> : null;

  return (
    <Modal visible={visible} animationType={reduced ? 'none' : 'fade'} statusBarTranslucent onRequestClose={close}>
      <View style={styles.screen} testID="signup-celebration">
        <ScrollView keyboardShouldPersistTaps="handled" automaticallyAdjustKeyboardInsets
                    contentContainerStyle={[styles.body, { paddingTop: insets.top + Space.xl, paddingBottom: insets.bottom + Space.lg }]}>
          <View style={styles.stampWrap}>
            <Animated.View style={[styles.stamp, stampStyle]} accessible={false} importantForAccessibility="no-hide-descendants">
              <Ionicons name="checkmark" size={34} color={colors.localText} />
              <Text style={styles.stampText} maxFontSizeMultiplier={1.2}>{t('trip.celebrate.stamp')}</Text>
            </Animated.View>
          </View>
          <Text style={styles.title} accessibilityRole="header">{t('trip.celebrate.title')}</Text>

          <Card style={styles.recap}>
            <View style={[styles.row, styles.rowLine]}>
              <Text style={styles.rowLabel}>{t('trip.celebrate.playingAs')}</Text>
              {editing ? <View style={styles.flex} /> : (
                <>
                  <Text style={styles.rowValue} numberOfLines={1} testID="celebration-username">@{account?.username ?? ''}</Text>
                  <Pressable onPress={startEdit} hitSlop={8} accessibilityRole="button" style={styles.change} testID="celebration-change">
                    <Ionicons name="create-outline" size={16} color={colors.primaryText} />
                    <Text style={styles.changeText}>{t('trip.celebrate.change')}</Text>
                  </Pressable>
                </>
              )}
            </View>
            {editing && (
              <View style={[styles.edit, styles.rowLine]} testID="celebration-username-edit">
                <TextField prefix="@" value={name} onChangeText={onName} autoFocus autoCapitalize="none" autoCorrect={false}
                           maxLength={30} right={right} accessibilityLabel={t('trip.celebrate.playingAs')} returnKeyType="done"
                           onSubmitEditing={save} testID="celebration-username-input" />
                {!!(message || saveError) && (
                  <Text style={[styles.hint, (bad || saveError) && styles.hintBad]} accessibilityLiveRegion="polite">{saveError ?? message}</Text>
                )}
                <View style={styles.editRow}>
                  <Button variant="secondary" size="sm" label={t('trip.celebrate.cancel')} onPress={cancelEdit} style={styles.flex} testID="celebration-username-cancel" />
                  <Button size="sm" label={t('trip.celebrate.save')} onPress={save} loading={saving} disabled={uStatus !== 'available'}
                          style={styles.flex} testID="celebration-username-save" />
                </View>
              </View>
            )}
            {!!guess && (
              <View style={[styles.row, styles.rowLine]}>
                <Text style={styles.rowLabel}>{t('trip.celebrate.guess')}</Text>
                <Text style={styles.rowValue} numberOfLines={1}>{t('trip.celebrate.guessLocked', { country: guess })}</Text>
              </View>
            )}
            {bonus != null && bonus > 0 && (
              <View style={[styles.row, styles.rowLine]}>
                <Text style={styles.rowLabel}>{t('trip.celebrate.headStart')}</Text>
                <Text style={styles.rowValue} numberOfLines={1} testID="celebration-bonus">{t('trip.celebrate.banked', { n: bonus })}</Text>
              </View>
            )}
            <View style={styles.row}>
              <Text style={styles.rowLabel}>{t('trip.celebrate.answer')}</Text>
              <Text style={styles.rowValue} numberOfLines={1}>{answerDate}</Text>
              <Pressable onPress={notify} disabled={push === 'on' || push === 'checking'} hitSlop={6} accessibilityRole="button"
                         accessibilityState={{ disabled: push === 'on', checked: push === 'on' }} testID="celebration-notify">
                <View style={[styles.pill, push === 'on' && styles.pillOn, push === 'off' && styles.pillOff]}>
                  {push === 'checking' ? <ActivityIndicator size="small" color={colors.bg} /> : (
                    <>
                      {push === 'on' && <Ionicons name="checkmark" size={16} color={colors.localText} />}
                      <Text style={[styles.pillText, push === 'on' && styles.pillTextOn, push === 'off' && styles.pillTextOff]} numberOfLines={1}>
                        {t(push === 'on' ? 'trip.celebrate.notifyOn' : push === 'off' ? 'trip.celebrate.notifySettings' : 'trip.celebrate.notify')}
                      </Text>
                    </>
                  )}
                </View>
              </Pressable>
            </View>
          </Card>

          <Text style={styles.kicker}>{t('trip.celebrate.wait')}</Text>
          <Card style={styles.next}>
            <View style={styles.nextHead}>
              <View style={styles.nextIcon}><Ionicons name="camera-outline" size={22} color={colors.text} /></View>
              <View style={styles.flex}>
                <Text style={styles.nextTitle}>{t('trip.celebrate.playTitle')}</Text>
                <Text style={styles.nextText}>{t('trip.celebrate.playText', { date: startDate })}</Text>
              </View>
            </View>
            {!!challenge && (
              <View style={styles.challenge} testID="celebration-challenge">
                <Text style={styles.challengeLabel}>{t('trip.celebrate.todayChallenge')}</Text>
                <Text style={styles.challengeText}>{challenge}</Text>
              </View>
            )}
            <Button label={t('trip.celebrate.takePhoto')} icon="camera" testID="celebration-play"
                    onPress={() => { acted.current = true; track('celebration_play_tapped'); track('celebration_closed', { acted: true }); onPlay(); }} />
          </Card>
          {!!onWhatsHilads && (
            <Button variant="link" label={t('whatsHilads.celebrationLink', { ns: 'common' })} icon="help-circle-outline" testID="celebration-whats-hilads"
                    onPress={() => { acted.current = true; track('celebration_closed', { acted: true }); onWhatsHilads(); }} />
          )}
          {invitePoints != null && invitePoints > 0 && !!onShare && (
            <View testID="celebration-invite"><Card style={styles.next}>
              <View style={styles.nextHead}>
                <View style={styles.nextIcon}><Ionicons name="people-outline" size={22} color={colors.text} /></View>
                <View style={styles.flex}>
                  <Text style={styles.nextTitle}>{t('trip.celebrate.inviteTitle')}</Text>
                  <Text style={styles.nextText}>{t('trip.celebrate.inviteText', { n: invitePoints })}</Text>
                </View>
              </View>
              <Button variant="secondary" label={t('trip.celebrate.inviteShare')} icon="share-outline" testID="celebration-share"
                      onPress={() => { acted.current = true; track('celebration_share_tapped', { points: invitePoints }); track('celebration_closed', { acted: true }); onShare(); }} />
            </Card></View>
          )}
        </ScrollView>
        {visible && <Confetti run />}
        <IconButton icon="close" label={t('trip.celebrate.close')} onPress={close} testID="celebration-close"
                    style={[styles.close, { top: insets.top + Space.sm }]} />
      </View>
    </Modal>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  screen:    { flex: 1, backgroundColor: c.bg },
  body:      { paddingHorizontal: Gutter, gap: Space.md },
  flex:      { flex: 1 },
  close:     { position: 'absolute', right: Space.md, backgroundColor: c.bg2, borderRadius: Radius.control },
  stampWrap: { alignItems: 'center', paddingTop: Space.sm },
  stamp:     { width: 112, height: 112, borderRadius: 56, borderWidth: 3, borderStyle: 'dashed', borderColor: c.localText,
               backgroundColor: c.localBg, alignItems: 'center', justifyContent: 'center', gap: 2 },
  stampText: { fontSize: 13, lineHeight: 16, fontWeight: '800', letterSpacing: 1.5, color: c.localText, textAlign: 'center', paddingHorizontal: 6 },
  title:     { ...Type.display, fontSize: 34, lineHeight: 38, color: c.text, textAlign: 'center' },
  recap:     { paddingVertical: Space.xs, paddingHorizontal: Space.md },
  row:       { minHeight: 48, flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  rowLine:   { borderBottomWidth: 1.5, borderBottomColor: c.line },
  rowLabel:  { ...Type.caption, color: c.muted, width: 92 },
  rowValue:  { ...Type.body, fontWeight: '700', color: c.text, flex: 1 },
  change:    { flexDirection: 'row', alignItems: 'center', gap: 4, minHeight: 44 },
  changeText:{ ...Type.caption, fontSize: 14, fontWeight: '700', color: c.primaryText },
  edit:      { paddingVertical: Space.sm, gap: Space.sm },
  editRow:   { flexDirection: 'row', gap: Space.sm },
  hint:      { ...Type.caption, color: c.localText },
  hintBad:   { color: c.red },
  pill:      { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 36, paddingHorizontal: 13, borderRadius: Radius.control,
               backgroundColor: c.text, borderWidth: 2, borderColor: c.text },
  pillOn:    { backgroundColor: c.localBg, borderColor: c.localBg },
  pillOff:   { backgroundColor: c.bg2, borderColor: c.line },
  pillText:  { ...Type.caption, fontSize: 14, fontWeight: '700', color: c.bg },
  pillTextOn:{ color: c.localText },
  pillTextOff:{ color: c.text },
  kicker:    { fontSize: 11, lineHeight: 14, fontWeight: '800', letterSpacing: 1.4, color: c.muted, paddingTop: 2 },
  next:      { padding: Space.md, gap: Space.md },
  nextHead:  { flexDirection: 'row', alignItems: 'flex-start', gap: Space.md },
  nextIcon:  { width: 40, height: 40, borderRadius: 12, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  nextTitle: { ...Type.label, color: c.text },
  challenge:      { gap: 2, paddingVertical: Space.sm, paddingHorizontal: Space.md, borderRadius: Radius.inner, backgroundColor: c.primaryTint },
  challengeLabel: { ...Type.caption, fontWeight: '700', color: c.primaryOnTint },
  challengeText:  { ...Type.body, fontWeight: '700', color: c.text },
  nextText:  { ...Type.caption, fontWeight: '500', lineHeight: 18, color: c.muted, marginTop: 2 },
});
