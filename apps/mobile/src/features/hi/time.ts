import i18n from '@/i18n';
import type { PlanRepeat } from '@/api/hi';

/** "now", "12 min", "3:40 PM", "Yesterday", "Mar 2": the Hi rows' times (unix seconds). */
export function hiTime(sec: number | null | undefined): string {
  if (!sec) return '';
  const ms = sec * 1000;
  const diff = Date.now() - ms;
  if (diff < 60_000) return i18n.t('hiHub.now', { ns: 'common' });
  if (diff < 3_600_000) return i18n.t('hiHub.min', { ns: 'common', count: Math.floor(diff / 60_000) });
  const d = new Date(ms);
  const today = new Date(); today.setHours(0, 0, 0, 0);
  if (d >= today) return d.toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' });
  if (d.getTime() >= today.getTime() - 86_400_000) return i18n.t('time.yesterday', { ns: 'common' });
  return d.toLocaleDateString(i18n.language, { month: 'short', day: 'numeric' });
}

/** "Sat 6:00 PM": when a plan starts. */
export function planWhen(sec: number | null | undefined): string {
  if (!sec) return '';
  const d = new Date(sec * 1000);
  return `${d.toLocaleDateString(i18n.language, { weekday: 'short' })} ${d.toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' })}`;
}

/**
 * A recurring plan's line (2026-12-02): "Every day · 6:00 PM", "Every Tuesday · 6:00 PM", "Every Tue, Thu · 6:00 PM",
 * "Every 3 days · 6:00 PM" (the locale's day names and time format). The time is the next occurrence's.
 */
export function repeatWhen(repeat: PlanRepeat, sec: number | null | undefined): string {
  const t = (k: string, o?: Record<string, unknown>) => i18n.t(`hiHub.${k}`, { ns: 'common', ...o });
  // 2026-01-04 is a Sunday: weekday d (0 = Sunday) is that date + d days.
  const day = (d: number, style: 'long' | 'short') => new Date(2026, 0, 4 + d, 12).toLocaleDateString(i18n.language, { weekday: style }).replace('.', '');
  let rule: string;
  if (repeat.type === 'daily') rule = t('everyDay');
  else if (repeat.type === 'every_n_days') rule = t('everyNDays', { count: repeat.intervalDays ?? 1 });
  else if (repeat.weekdays.length === 1) rule = t('everyWeekday', { day: day(repeat.weekdays[0], 'long') });
  else if (repeat.weekdays.length > 1) rule = t('everyWeekday', { day: repeat.weekdays.map(d => day(d, 'short')).join(', ') });
  else rule = t('everyDay');
  if (!sec) return rule;
  const time = new Date(sec * 1000).toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' });
  return `${rule} · ${time}`;
}
