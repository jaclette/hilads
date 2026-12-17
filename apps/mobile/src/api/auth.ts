import { installReferrer } from '@/features/invites/invite';
import i18n from '@/i18n';
import { api, setAuthToken, getAuthToken, isAuthFailure } from './client';
import { persistToken } from '@/services/session';
import type { User } from '@/types';

/**
 * The signed-in user, or null when the session is gone (401: the token is no longer valid).
 * Any other failure (offline, timeout, a 5xx / 502 during a deploy) THROWS: the session may be
 * perfectly fine, so callers keep the user signed in and ask again later. Never null for those.
 */
export async function authMe(): Promise<User | null> {
  try {
    const data = await api.get<{ user: User }>('/auth/me');
    return data.user ?? null;
  } catch (err) {
    if (isAuthFailure(err)) return null;
    throw err;
  }
}

export async function authLogin(
  email: string,
  password: string,
): Promise<{ user: User }> {
  const res = await api.post<{ user: User; token?: string }>('/auth/login', { email, password });
  // If the token came in the response body, load it into the client explicitly.
  // If it came via Set-Cookie, client.ts already captured it into authToken.
  // Either way, always persist whatever token is now in memory to SecureStore
  // so the session survives app restarts.
  if (res.token) {
    setAuthToken(res.token);
  }
  await persistToken();
  console.log('[auth] login: token persisted to SecureStore =',
    getAuthToken() !== null ? `yes (${getAuthToken()!.length} chars)` : 'NO - no token received from server');
  return res;
}

/** Real-time username availability + format check for the @-handle picker. */
export async function checkUsernameAvailability(
  username: string,
): Promise<{ valid: boolean; available: boolean; reason: string | null }> {
  return api.get('/username/check', { params: { username } });
}

export async function authSignup(
  email: string,
  password: string,
  displayName: string,
  username: string,
  guestId: string,
  mode: string | null = null,
  /** Required by the backend (Apple G1.2 EULA gate). Caller must collect explicit consent. */
  eulaAccepted: boolean = false,
  /** Scoring v2: the invite link's code that opened the app, if any. */
  inviteCode: string | null = null,
): Promise<{ user: User }> {
  const res = await api.post<{ user: User; token?: string }>('/auth/signup', {
    email,
    password,
    display_name:  displayName,
    username,
    guest_id:      guestId,
    mode,
    eula_accepted: eulaAccepted,
    ...(inviteCode ? { invite_code: inviteCode } : {}),
    // Where the account came from (Back office): the app language and the store's install referrer.
    locale:        i18n.language,
    source:        { store_referrer: await installReferrer() },
  });
  if (res.token) {
    setAuthToken(res.token);
  }
  await persistToken();
  console.log('[auth] signup: token persisted to SecureStore =',
    getAuthToken() !== null ? `yes (${getAuthToken()!.length} chars)` : 'NO - no token received from server');
  return res;
}

/**
 * Accept the EULA for the currently authenticated user. Used by the boot-time
 * re-prompt modal for users who registered before the moderation update.
 * Idempotent server-side - safe to call again.
 */
export async function acceptEula(): Promise<{ user: User }> {
  return api.post<{ user: User }>('/users/me/eula');
}

/** Daily promo (SPEC 10.13): the one-time ask (yes / later) and the Settings row (yes / no). */
export async function answerPromo(answer: 'yes' | 'no' | 'later'): Promise<{ promoConsent: 'yes' | 'no' | null }> {
  return api.post('/me/promo', { answer });
}

export async function authLogout(): Promise<void> {
  await api.post('/auth/logout').catch(() => {});
}

export async function deleteAccount(): Promise<void> {
  await api.delete('/auth/me');
}

export async function updateProfile(
  fields: Partial<User>,
): Promise<{ user: User }> {
  return api.put('/profile', fields);
}

export async function authForgotPassword(email: string): Promise<void> {
  await api.post('/auth/forgot-password', { email });
}


/**
 * "Your account in 10 seconds" (2026-12-12): a 6-digit code by email signs in the email's account or creates one.
 * Errors are ApiError; body.code says which (invalid_email, too_soon + retryIn, rate_limited, send_failed,
 * wrong_code, code_expired, too_many_tries, account_deleted).
 */
export function sendEmailCode(email: string): Promise<{ ok: true; resendIn: number }> {
  return api.post('/auth/code/send', { email, locale: i18n.language });
}

export async function verifyEmailCode(email: string, code: string, nickname: string | null, inviteCode: string | null,
                                      source: Record<string, unknown> = {}): Promise<{ user: User; created: boolean }> {
  const res = await api.post<{ user: User; token?: string; created: boolean }>('/auth/code/verify', {
    email,
    code,
    // The sheet says "By continuing you accept the Terms and the Privacy Policy" (Apple G1.2).
    eula_accepted: true,
    nickname,
    locale: i18n.language,
    ...(inviteCode ? { invite_code: inviteCode } : {}),
    source: { store_referrer: await installReferrer(), ...source },
  });
  if (res.token) setAuthToken(res.token);
  await persistToken();
  return res;
}

/**
 * The account sheet without the code (2026-12-17, owner): a NEW address creates the account at once, unconfirmed (guess
 * and early guess bonus with it; a confirmation link is emailed in the background). An address that already has an
 * account answers {next: 'code'}: send it a code (sendEmailCode), which signs in to that account.
 */
export async function startEmailSignup(email: string, nickname: string | null, inviteCode: string | null,
                                       source: Record<string, unknown> = {}): Promise<{ next: 'code' } | { user: User; created: true }> {
  const res = await api.post<{ next?: 'code'; user?: User; token?: string; created?: boolean }>('/auth/email-start', {
    email,
    eula_accepted: true,
    nickname,
    locale: i18n.language,
    ...(inviteCode ? { invite_code: inviteCode } : {}),
    source: { store_referrer: await installReferrer(), ...source },
  });
  if (res.next === 'code' || !res.user) return { next: 'code' };
  if (res.token) setAuthToken(res.token);
  await persistToken();
  return { user: res.user, created: true };
}

/** An unconfirmed account corrects its address (bounced, typo, or taken back by its owner); a new link goes to it. */
export async function changeUnconfirmedEmail(email: string): Promise<User> {
  return (await api.post<{ user: User }>('/auth/email/change', { email })).user;
}

/** The signed-in account confirms its own address with a code (verifyEmailCode's route: same person → this account). */
export async function confirmOwnEmail(email: string, code: string): Promise<User> {
  const res = await api.post<{ user: User; token?: string }>('/auth/code/verify', { email, code, eula_accepted: true, locale: i18n.language });
  if (res.token) setAuthToken(res.token);
  await persistToken();
  return res.user;
}

