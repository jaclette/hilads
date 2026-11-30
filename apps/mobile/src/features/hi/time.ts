import i18n from '@/i18n';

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
