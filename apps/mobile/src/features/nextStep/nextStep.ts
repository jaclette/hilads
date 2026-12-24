import { useEffect, useSyncExternalStore } from 'react';
import { Platform } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useApp } from '@/context/AppContext';
import { completeNextStep, fetchNextStep, type NextStepState } from '@/api/nextStep';
import { track } from '@/services/analytics';

/**
 * "Your next step" (owner, 2026-12-24, docs/mockups/next-step.html): three steps for a signed-in player, one at a
 * time on Today, all three in the Passport. 1 a first photo, 2 the profile (a profile photo, a home city, a line of
 * bio), 3 an invite sent. The card shows the first step not done; its close hides it until the next day; three
 * closes on a step skip to the next one; three closes on the last step left stop it for good. All three done: the
 * green card once (for a player who saw a step), then nothing. Closes stay on the phone, per account; what is done
 * comes from the server (GET /me/next-step), finished steps are sent there (POST, once each, with whether the card
 * led to it). Events: next_step_shown / _tapped / _closed {step}, next_step_completed {step, from_card}, next_step_all_done.
 */
export type StepNo = 1 | 2 | 3;
export const STEPS: StepNo[] = [1, 2, 3];
/** A tap on the card's button leads to the step's completion within this time. */
const FROM_CARD_MS = 2 * 3600 * 1000;
const MAX_CLOSES = 3;

interface Prefs { closes: Record<string, number>; hiddenDay: string | null; sawStep: boolean; doneShown: boolean; tapped: { step: StepNo; at: number } | null }
const EMPTY: Prefs = { closes: {}, hiddenDay: null, sawStep: false, doneShown: false, tapped: null };
const KEY = (id: string) => `hilads_next_step_v1_${id}`;
const localDay = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

interface Store { id: string | null; state: NextStepState | null; prefs: Prefs; loaded: boolean; doneThisSession: boolean }
let store: Store = { id: null, state: null, prefs: EMPTY, loaded: false, doneThisSession: false };
const listeners = new Set<() => void>();
const emit = () => listeners.forEach(l => l());
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };
const snapshot = () => store;

/** The celebration after sign-up already offers the camera: no step 1 on Today for the rest of that app session. */
let afterCelebration = false;
export function nextStepAfterCelebration(): void { afterCelebration = true; emit(); }

function savePrefs(patch: Partial<Prefs>) {
  const id = store.id;
  if (!id) return;
  store = { ...store, prefs: { ...store.prefs, ...patch } };
  AsyncStorage.setItem(KEY(id), JSON.stringify(store.prefs)).catch(() => {});
  emit();
}

function load(id: string | null) {
  if (store.id === id) return;
  store = { id, state: null, prefs: EMPTY, loaded: false, doneThisSession: false };
  emit();
  if (!id) return;
  AsyncStorage.getItem(KEY(id)).then(raw => {
    if (store.id !== id) return;
    let prefs = EMPTY;
    try { if (raw) prefs = { ...EMPTY, ...JSON.parse(raw) }; } catch { /* starts over */ }
    store = { ...store, prefs, loaded: true };
    emit();
  }).catch(() => { if (store.id === id) { store = { ...store, loaded: true }; emit(); } });
  refreshNextStep();
}

/** Ask the server what is done (Today's focus, after a step). */
export function refreshNextStep(): void {
  const id = store.id;
  if (!id) return;
  fetchNextStep().then(state => { if (store.id === id) { store = { ...store, state }; emit(); } }).catch(() => {});
}

export const profileDone = (s: NextStepState) => s.profile.photo && s.profile.home && s.profile.bio;
export const stepDone = (s: NextStepState, step: StepNo) => (step === 1 ? s.photo : step === 2 ? profileDone(s) : s.invite);
/** The profile's first missing field, in the card's order: the photo, the home city, the bio. */
export const firstMissing = (s: NextStepState): 'photo' | 'home' | 'about' | null =>
  !s.profile.photo ? 'photo' : !s.profile.home ? 'home' : !s.profile.bio ? 'about' : null;

/** The card's button was tapped: a completion soon after counts as from the card. */
export function nextStepTapped(step: StepNo): void {
  track('next_step_tapped', { step, platform: Platform.OS });
  savePrefs({ tapped: { step, at: Date.now() } });
}

/** A step was just finished (the photo posted, the profile saved, an invite sent): sent once to the server. */
export function nextStepDone(step: StepNo): void {
  const s = store.state;
  if (!store.id || (s && stepDone(s, step))) return;
  const t = store.prefs.tapped;
  const fromCard = !!t && t.step === step && Date.now() - t.at < FROM_CARD_MS;
  track('next_step_completed', { step, from_card: fromCard, platform: Platform.OS });
  if (fromCard) savePrefs({ tapped: null });
  const id = store.id;
  completeNextStep(step, fromCard).then(state => { if (store.id === id) { store = { ...store, state }; emit(); } }).catch(() => refreshNextStep());
}

export type CardView = { kind: 'step'; step: StepNo; next: StepNo | null } | { kind: 'done' } | null;

/** What Today's card shows now. */
function cardView(st: Store): CardView {
  const s = st.state;
  if (!s || !st.loaded) return null;
  const p = st.prefs;
  if (STEPS.every(n => stepDone(s, n))) return (p.sawStep && (!p.doneShown || st.doneThisSession)) ? { kind: 'done' } : null;
  if (p.hiddenDay === localDay()) return null;
  const left = STEPS.filter(n => !stepDone(s, n) && (p.closes[n] ?? 0) < MAX_CLOSES);
  const step = left[0];
  if (!step) return null;   // every step left was closed three times: stopped for good
  if (step === 1 && afterCelebration) return null;
  return { kind: 'step', step, next: left[1] ?? null };
}

export function useNextStep() {
  const { account } = useApp();
  const id = account?.id ?? null;
  useEffect(() => { load(id); }, [id]);
  const st = useSyncExternalStore(subscribe, snapshot, snapshot);
  const view = st.id === id ? cardView(st) : null;
  return {
    state: st.id === id ? st.state : null,
    view,
    /** The card is on screen (once per step and session in the events). */
    shown: (v: CardView) => {
      if (!v) return;
      if (v.kind === 'done') {
        if (!store.prefs.doneShown) { track('next_step_all_done', { platform: Platform.OS }); store = { ...store, doneThisSession: true }; savePrefs({ doneShown: true }); }
        return;
      }
      track('next_step_shown', { step: v.step, platform: Platform.OS });
      if (!store.prefs.sawStep) savePrefs({ sawStep: true });
    },
    close: (step: StepNo) => {
      const closes: Record<string, number> = { ...store.prefs.closes, [step]: (store.prefs.closes[step] ?? 0) + 1 };
      track('next_step_closed', { step, closes: closes[step], platform: Platform.OS });
      savePrefs({ closes, hiddenDay: localDay() });
    },
  };
}
