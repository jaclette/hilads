import AsyncStorage from '@react-native-async-storage/async-storage';
import * as FileSystem from 'expo-file-system/legacy';
import type { AnswerDraft } from '@/features/compare/format';
import type { PhotoPrecision } from '@/features/daily/photoLocation';
import type { PlaceChoice } from '@/features/proof/PlaceStep';
import type { HomeCityRef } from '@/types';

/**
 * The photo in progress, kept on the phone (owner, 2026-12-21): a photo taken and the steps after it survive the
 * app being closed (the phone freeing memory after the camera, a swipe, a crash). Saved from the shot on, at each
 * change; removed once posted, when the person discards it, or when it's for another challenge. One per account.
 * The photo files are copied out of the camera's cache (which the phone may empty) into the app's documents.
 */
export type DraftPhoto = { uri: string; mime: string | null; remoteUrl: string | null };
export interface ProofDraft {
  v: 1;
  challengeId: string;
  savedAt: number;
  step: 'where' | 'place' | 'photo' | 'answer' | 'details' | 'home';
  furthest: ProofDraft['step'];
  photo: DraftPhoto;
  selfie: DraftPhoto | null;
  caption: string;
  amount: string;
  currency: string;
  answer: AnswerDraft;
  precision: PhotoPrecision;
  precisionChanged: boolean;
  place: PlaceChoice | null;
  home: HomeCityRef | null;
  homeDraft: { answer: AnswerDraft; answerSet: boolean; amount: string; currency: string; line: string };
}

const key = (accountId: string) => `hilads_proof_draft_v1_${accountId}`;
const DIR = `${FileSystem.documentDirectory ?? ''}proof-draft/`;
// Listeners (Today's button): told when a draft appears or goes.
const listeners = new Set<() => void>();
const changed = () => listeners.forEach(f => { try { f(); } catch { /* never breaks a save */ } });
export function onDraftChange(f: () => void): () => void { listeners.add(f); return () => { listeners.delete(f); }; }

/** A copy of a camera file in the draft folder (the same uri when it is already there, or remote). */
export async function keepFile(uri: string): Promise<string> {
  if (!FileSystem.documentDirectory || uri.startsWith(DIR) || /^https?:/i.test(uri)) return uri;
  try {
    await FileSystem.makeDirectoryAsync(DIR, { intermediates: true }).catch(() => {});
    const name = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}${/\.(png|heic|webp)$/i.exec(uri)?.[0] ?? '.jpg'}`;
    await FileSystem.copyAsync({ from: uri, to: DIR + name });
    return DIR + name;
  } catch {
    return uri;   // not copied: the draft still points at the original (it may survive)
  }
}

export async function loadDraft(accountId: string, challengeId: string): Promise<ProofDraft | null> {
  try {
    const raw = await AsyncStorage.getItem(key(accountId));
    if (!raw) return null;
    const d = JSON.parse(raw) as ProofDraft;
    if (d?.v !== 1 || d.challengeId !== challengeId || !d.photo?.uri) {
      await clearDraft(accountId);   // another (closed) challenge's: gone
      return null;
    }
    if (!d.photo.remoteUrl) {
      const info = await FileSystem.getInfoAsync(d.photo.uri).catch(() => null);
      if (!info?.exists) { await clearDraft(accountId); return null; }
    }
    return d;
  } catch {
    return null;
  }
}

/** Is there a draft for this challenge? (Today's button; cheap: no file check.) */
export async function hasDraft(accountId: string, challengeId: string): Promise<boolean> {
  try {
    const raw = await AsyncStorage.getItem(key(accountId));
    if (!raw) return false;
    const d = JSON.parse(raw) as ProofDraft;
    return d?.v === 1 && d.challengeId === challengeId && !!d.photo?.uri;
  } catch {
    return false;
  }
}

export async function saveDraft(accountId: string, d: ProofDraft): Promise<void> {
  try {
    const had = await AsyncStorage.getItem(key(accountId));
    await AsyncStorage.setItem(key(accountId), JSON.stringify(d));
    if (!had) changed();
  } catch { /* a draft never breaks the flow */ }
}

export async function clearDraft(accountId: string): Promise<void> {
  try {
    await AsyncStorage.removeItem(key(accountId));
    if (FileSystem.documentDirectory) await FileSystem.deleteAsync(DIR, { idempotent: true }).catch(() => {});
  } catch { /* nothing to clear */ }
  changed();
}
