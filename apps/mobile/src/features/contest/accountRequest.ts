/**
 * "Create my account" asked from outside Trip (2026-12-21, owner): the guest reminder card on Today, or the Admin
 * push (deep link /trip?account=push). Trip's TeaserScreen takes the request: the account sheet at once when the
 * install has a guess, else the guess first and the sheet right after it. The source rides on the sheet's signup_*
 * events and on guest_reminder_account_created.
 */
import { useEffect, useState } from 'react';

export type AccountRequestSource = 'reminder' | 'push' | 'welcome';

let pending: AccountRequestSource | null = null;
const subs = new Set<() => void>();

export function requestAccountSheet(source: AccountRequestSource): void {
  pending = source;
  subs.forEach(f => f());
}

/** The pending request, if any; take() clears it. */
export function useAccountRequest(): { source: AccountRequestSource | null; take: () => AccountRequestSource | null } {
  const [, tick] = useState(0);
  useEffect(() => { const f = () => tick(n => n + 1); subs.add(f); return () => { subs.delete(f); }; }, []);
  return { source: pending, take: () => { const s = pending; pending = null; return s; } };
}
