/**
 * Shared time / date formatting for all chat surfaces (city, event, DM).
 *
 * createdAt can be:
 *   - unix seconds (number < 1e10)  - city / event message API
 *   - unix milliseconds (number ≥ 1e10) - rare but handled
 *   - ISO string                    - DM message API (optimistic messages)
 *   - PostgreSQL TIMESTAMPTZ string - DM messages from the backend API,
 *     e.g. "2024-03-15 18:30:00.123456+00"
 *     (space instead of T, microseconds, +HH timezone suffix without minutes)
 *     Hermes (Android JS engine) returns Invalid Date for this format.
 *     We normalise it to ISO 8601 before parsing.
 */

import i18n from '@/i18n';

function normalizePostgresTimestamp(ts: string): string {
  // 1. Replace PostgreSQL's space separator with ISO "T"
  let s = ts.replace(' ', 'T');
  // 2. Truncate sub-millisecond precision (microseconds → milliseconds)
  s = s.replace(/(\.\d{3})\d+/, '$1');
  // 3. Expand short timezone offset: "+07" → "+07:00"
  s = s.replace(/([+-]\d{2})$/, '$1:00');
  // 4. If still no timezone designator, assume UTC.
  //    Without this, JavaScript treats naive datetimes as local time, which
  //    produces wrong calendar dates for users in non-UTC timezones.
  if (!/Z$|[+-]\d{2}:\d{2}$/.test(s)) s += 'Z';
  return s;
}

export function toMs(ts: number | string | undefined): number {
  if (ts === undefined || ts === null || ts === '') return 0;
  if (typeof ts === 'number') return ts < 1e10 ? ts * 1000 : ts;
  const ms = new Date(normalizePostgresTimestamp(ts)).getTime();
  return isNaN(ms) ? 0 : ms;
}

/**
 * Smart timestamp for message bubbles and feed items:
 *   Today      → "3:04 PM"
 *   Yesterday  → "Yesterday · 3:04 PM"
 *   This year  → "Apr 16 · 3:04 PM"
 *   Older      → "Apr 16, 2025 · 3:04 PM"
 */
export function formatSmartTime(ts: number | string | undefined): string {
  const ms = toMs(ts);
  if (!ms) return '';
  const d   = new Date(ms);
  const now = new Date();

  const time      = d.toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' });
  const today     = startOfDay(now);
  const yesterday = new Date(today.getTime() - 86_400_000);
  const msgDay    = startOfDay(d);

  if (msgDay.getTime() === today.getTime())     return time;
  if (msgDay.getTime() === yesterday.getTime()) return `${i18n.t('time.yesterday', { ns: 'common' })} · ${time}`;

  const datePart = d.toLocaleDateString(i18n.language, {
    month: 'short',
    day:   'numeric',
    ...(d.getFullYear() !== now.getFullYear() ? { year: 'numeric' } : {}),
  });
  return `${datePart} · ${time}`;
}

/**
 * Human-readable date label for a separator pill:
 *   "Today" | "Yesterday" | "Mar 29" | "Mar 29, 2024"
 */
export function formatDateLabel(ts: number | string | undefined): string {
  const ms = toMs(ts);
  if (!ms) return '';
  const d   = new Date(ms);
  const now = new Date();

  const today     = startOfDay(now);
  const yesterday = new Date(today.getTime() - 86_400_000);
  const msgDay    = startOfDay(d);

  if (msgDay.getTime() === today.getTime())     return i18n.t('time.today', { ns: 'common' });
  if (msgDay.getTime() === yesterday.getTime()) return i18n.t('time.yesterday', { ns: 'common' });

  const opts: Intl.DateTimeFormatOptions = { month: 'short', day: 'numeric' };
  if (d.getFullYear() !== now.getFullYear()) opts.year = 'numeric';
  return d.toLocaleDateString(i18n.language, opts);
}

/** True if two timestamps fall on the same calendar day (or either is absent). */
export function isSameDay(
  ts1: number | string | undefined,
  ts2: number | string | undefined,
): boolean {
  if (!ts1 || !ts2) return true; // missing timestamp → don't insert a separator
  return startOfDay(new Date(toMs(ts1))).getTime() ===
         startOfDay(new Date(toMs(ts2))).getTime();
}

function startOfDay(d: Date): Date {
  return new Date(d.getFullYear(), d.getMonth(), d.getDate());
}

/** "3:58 PM" / "15:58": a message's time alone, where a date separator already says the day (2026-12-02). */
export function formatClock(ts: number | string | undefined): string {
  const ms = toMs(ts);
  if (!ms) return '';
  return new Date(ms).toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' });
}
