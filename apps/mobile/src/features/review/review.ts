import { Linking, Platform } from 'react-native';
import { requireOptionalNativeModule } from 'expo';
import { api, setReviewBlocker } from '@/api/client';
import { track } from '@/services/analytics';
import { screenHeld } from '@/lib/celebrationQueue';

/**
 * Rate Hilads (owner, 2026-12-24, docs/mockups/rate-hilads.html): the store's own review window at a happy moment,
 * nothing of ours around it. The window comes with the next store build (expo-store-review): on the builds in the
 * stores today the native module is missing, so nothing is asked and nothing is counted.
 *
 * Every happy moment is reported to the server, with why when the app won't ask (2026-12-26, Admin › Growth › Reviews).
 * Asked only when the server allows it (StoreReview: an account signed up at least a day ago, 2 photos or more,
 * not asked in 60 days, fewer than 3 times) and nothing went wrong in this session (an error, a removed photo, a
 * refused camera, a report), never over a sheet, the camera, the sign-up or a push being opened.
 */
export type ReviewMoment = 'likes_card' | 'won_day' | 'friend_streak';

type NativeReview = { isAvailableAsync(): Promise<boolean>; requestReview(): Promise<void> };
const native = requireOptionalNativeModule<NativeReview>('ExpoStoreReview');

let blocked: string | null = null;
let pushAt = 0;
let askedThisSession = false;

/** Something went wrong for this player in this session: no review request until the app restarts. */
export function blockReview(reason: 'error' | 'removed_photo' | 'refusal' | 'report') {
  blocked ??= reason;
}
setReviewBlocker(r => blockReview(r));

/** A push was just opened: not over it. */
export function notePushOpened() { pushAt = Date.now(); }

/**
 * A happy moment where the app won't open the window: the server records why (Admin › Growth › Reviews, 2026-12-26).
 * Never asks for anything; an older server would count it as a request, so Render goes out before this update.
 */
function reportSkip(moment: ReviewMoment, skip: string, proofId?: string | null) {
  api.post('/me/review-request', { moment, platform: Platform.OS, skip, ...(proofId ? { proofId } : {}) }).catch(() => {});
}

/** The store window, if every condition holds. `proofId`: the likes card's photo (the server counts its likes). */
export async function requestStoreReview(moment: ReviewMoment, proofId?: string | null): Promise<void> {
  try {
    if (askedThisSession) return;
    if (!native) return reportSkip(moment, 'no_window', proofId);
    if (blocked) return reportSkip(moment, `blocked_${blocked}`, proofId);
    if (Date.now() - pushAt < 60_000) return reportSkip(moment, 'push_opened', proofId);
    if (screenHeld()) return reportSkip(moment, 'screen_busy', proofId);
    if (!(await native.isAvailableAsync())) return reportSkip(moment, 'store_unavailable', proofId);
    const r = await api.post<{ ok: boolean }>('/me/review-request', { moment, platform: Platform.OS, ...(proofId ? { proofId } : {}) });
    if (!r?.ok || blocked || screenHeld()) return;
    askedThisSession = true;
    track('review_requested', { moment });
    await native.requestReview();
  } catch { /* the store said no, or an older server: nothing */ }
}

const IOS_ID = '6768905591';
/** Settings › Rate Hilads: the store page (the App Store's write-a-review page, the Play listing), never the window. */
export function openStorePage() {
  track('rate_settings_tapped', {});
  api.post('/me/review-event', { kind: 'settings' }).catch(() => {});
  const url = Platform.OS === 'ios'
    ? `itms-apps://itunes.apple.com/app/id${IOS_ID}?action=write-review`
    : 'market://details?id=com.hilads.app';
  const web = Platform.OS === 'ios'
    ? `https://apps.apple.com/app/id${IOS_ID}?action=write-review`
    : 'https://play.google.com/store/apps/details?id=com.hilads.app';
  Linking.openURL(url).catch(() => Linking.openURL(web).catch(() => {}));
}
