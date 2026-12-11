import { useTranslation } from 'react-i18next'
import Icon from '../Icon'

/** Day (sun) from 6:00 to 17:59 on the photo's own clock, night (moon) otherwise. */
export const isDayHour = (hour) => hour >= 6 && hour < 18

/** "8:14 AM" / "08:14" in the app's language: hour and minute only. */
export function formatLocalTime(time, locale) {
  const d = new Date(2000, 0, 1, time.hour, time.minute)
  try { return d.toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' }) } catch { return `${time.hour}:${String(time.minute).padStart(2, '0')}` }
}

/**
 * The time a Daily photo was posted, on its city's clock (2026-12-11), as the app's PhotoTime: a small pill
 * in the photo's bottom-left corner, a sun or a moon and the time. The server sends hour and minute only and
 * nothing for a city without a known timezone (then nothing shows). `inline`: in a viewer's info block.
 */
export default function PhotoTime({ time, small = false, inline = false, className = '' }) {
  const { t, i18n } = useTranslation('common')
  if (!time) return null
  const label = formatLocalTime(time, i18n.language)
  const day = isDayHour(time.hour)
  return (
    <span className={`photo-time${small ? ' photo-time--small' : ''}${inline ? ' photo-time--inline' : ''}${day ? '' : ' photo-time--night'} ${className}`.trim()}
          role="img" aria-label={t('photoTime.a11y', { time: label })}>
      <Icon name={day ? 'sunny' : 'moon'} size={small ? 11 : 13} />
      <span aria-hidden="true">{label}</span>
    </span>
  )
}
