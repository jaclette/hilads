import { photoRoute } from '@/lib/photoEntry';
import { useEffect, useRef, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { Button, IconButton } from '@/ui';
import i18n from '@/i18n';
import { useApp } from '@/context/AppContext';
import { fetchCrew } from '@/features/invites/invite';
import { shareTo } from '@/features/share/targets';
import type { NextStepState } from '@/api/nextStep';
import { firstMissing, nextStepDone, nextStepTapped, STEPS, stepDone, useNextStep, type StepNo } from './nextStep';

const ICON: Record<StepNo, React.ComponentProps<typeof Ionicons>['name']> = { 1: 'camera-outline', 2: 'person-outline', 3: 'paper-plane-outline' };

/** The step's action: the challenge screen, the profile editor on its first missing field, the share sheet with my invite link. */
export function useStepAction() {
  const router = useRouter();
  const [busy, setBusy] = useState(false);
  const run = async (step: StepNo, state: NextStepState | null, fromCard: boolean) => {
    if (fromCard) nextStepTapped(step);
    // Step 1: the challenge screen first, where the player reads the challenge before the camera; never the camera
    // directly (owner, 2026-12-25).
    if (step === 1) { router.push(photoRoute('next_step', true) as never); return; }
    if (step === 2) {
      const f = state ? firstMissing(state) : null;
      router.push(`/settings/profile?source=next_step${f ? `&focus=${f}` : ''}` as never);
      return;
    }
    if (busy) return;
    setBusy(true);
    try {
      const crew = await fetchCrew();
      const r = await shareTo('share_sheet', { file: null, url: crew.link, text: i18n.t('invite.shareLine', { ns: 'me' }) });
      if (r.done) nextStepDone(3);
    } catch { /* cancelled or offline: stays to do */ } finally { setBusy(false); }
  };
  return { run, busy };
}

/**
 * Today's "Your next step" card (owner, 2026-12-24, docs/mockups/next-step.html): one step at a time, above the
 * day's challenge and the friends bar; never a pop-up, never for a guest (the caller renders it for accounts only).
 */
export function NextStepCard() {
  const { t } = useTranslation('common');
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { view, state, shown, close } = useNextStep();
  const { run, busy } = useStepAction();
  const [hiddenNow, setHiddenNow] = useState(false);
  const seen = useRef<string | null>(null);
  const viewKey = view ? (view.kind === 'done' ? 'done' : `step${view.step}`) : null;

  useEffect(() => {
    if (!view || seen.current === viewKey) return;
    seen.current = viewKey;
    shown(view);
  }, [viewKey]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!view || !state || hiddenNow) return null;

  if (view.kind === 'done') {
    return (
      <View style={[styles.card, styles.doneCard]} testID="next-step-done">
        <View style={styles.doneIcon}><Ionicons name="checkmark" size={24} color={colors.localText} /></View>
        <View style={styles.flex}>
          <Text style={styles.doneTitle} accessibilityRole="header">{t('nextStep.doneTitle')}</Text>
          <Text style={styles.line}>{t('nextStep.doneLine')}</Text>
        </View>
      </View>
    );
  }

  const step = view.step;
  return (
    <View style={styles.card} testID={`next-step-${step}`}>
      <View style={styles.head}>
        <Text style={styles.label}>{t('nextStep.label', { n: step })}</Text>
        <IconButton icon="close" iconSize={18} label={t('nextStep.close')} onPress={() => { close(step); setHiddenNow(true); }} testID="next-step-close" />
      </View>
      <View style={styles.bar} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {STEPS.map(n => <View key={n} style={[styles.seg, stepDone(state, n) && styles.segOn]} />)}
      </View>
      <View style={styles.row}>
        <View style={styles.icon}><Ionicons name={ICON[step]} size={26} color={colors.primaryOnTint} /></View>
        <View style={styles.flex}>
          <Text style={styles.title} accessibilityRole="header">{t(`nextStep.s${step}Title`)}</Text>
          <Text style={styles.line}>{t(`nextStep.s${step}Line`)}</Text>
        </View>
      </View>
      <Button label={t(`nextStep.s${step}Button`)} onPress={() => { void run(step, state, true); }} loading={busy && step === 3} testID="next-step-button" />
      {view.next !== null && <Text style={styles.next}>{t(`nextStep.next${view.next}`)}</Text>}
    </View>
  );
}

/** The Passport's list of the three steps, done or to do, each opening its step (2026-12-24): always reachable. */
export function NextStepsList() {
  const { t } = useTranslation('common');
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { state } = useNextStep();
  const { run } = useStepAction();
  if (!state || STEPS.every(n => stepDone(state, n))) return null;
  return (
    <View style={[styles.card, styles.listCard]} testID="next-steps-list">
      <Text style={styles.label}>{t('nextStep.listTitle')}</Text>
      {STEPS.map(n => {
        const done = stepDone(state, n);
        return (
          <Pressable key={n} onPress={done ? undefined : () => { void run(n, state, false); }} disabled={done} accessibilityRole="button"
                     accessibilityState={{ disabled: done }} style={({ pressed }) => [styles.listRow, pressed && { opacity: 0.6 }]} testID={`next-steps-${n}`}>
            <Ionicons name={done ? 'checkmark-circle' : 'ellipse-outline'} size={22} color={done ? colors.localText : colors.muted} />
            <Text style={[styles.listText, done && styles.listTextDone]}>{t(`nextStep.s${n}Title`)}</Text>
            <Text style={done ? styles.listDone : styles.listLeft}>{done ? t('nextStep.listDone') : t('nextStep.listLeft')}</Text>
            {!done && <Ionicons name="chevron-forward" size={18} color={colors.muted} />}
          </Pressable>
        );
      })}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { borderWidth: 2, borderColor: c.ctaTop, borderRadius: Radius.hero, backgroundColor: c.bg2, padding: Space.lg, gap: Space.md },
  head:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginVertical: -Space.sm },
  label:     { ...Type.caption, fontWeight: '800', letterSpacing: 1.2, textTransform: 'uppercase', color: c.primaryOnTint },
  bar:       { flexDirection: 'row', gap: 4 },
  seg:       { flex: 1, height: 6, borderRadius: Radius.full, backgroundColor: c.ticketLine },
  segOn:     { backgroundColor: c.ctaTop },
  row:       { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  icon:      { width: 52, height: 52, borderRadius: Radius.inner + 4, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  flex:      { flex: 1 },
  title:     { ...Type.title, color: c.text },
  line:      { ...Type.body, color: c.muted, marginTop: 2 },
  next:      { ...Type.caption, color: c.muted, textAlign: 'center', marginTop: -Space.xs },
  doneCard:  { borderColor: c.localText, flexDirection: 'row', alignItems: 'center' },
  doneIcon:  { width: 44, height: 44, borderRadius: Radius.full, backgroundColor: c.localBg, alignItems: 'center', justifyContent: 'center' },
  doneTitle: { ...Type.label, fontSize: 17, color: c.text },
  listCard:  { borderWidth: 1, borderColor: c.line, gap: Space.xs },
  listRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48 },
  listText:  { ...Type.body, color: c.text, flex: 1 },
  listTextDone: { color: c.muted },
  listDone:  { ...Type.caption, fontWeight: '700', color: c.localText },
  listLeft:  { ...Type.caption, fontWeight: '700', color: c.primaryOnTint },
});

/**
 * Step 2 finished wherever it happens (the profile editor, Settings › My cities, the photo flow's Back home): the
 * account has a profile photo, a home city and a bio while the server still says no. Mounted once at the root.
 */
export function NextStepWatcher() {
  const { account } = useApp();
  const { state } = useNextStep();
  const complete = !!account?.profile_photo_url && !!account?.about_me?.trim() && !!account?.home_city_ref;
  useEffect(() => {
    if (complete && state && !stepDone(state, 2)) nextStepDone(2);
  }, [complete, state]);
  return null;
}
