/**
 * The header's Hi icon, in the app's line style (docs/mockups/hilads_hi_hub_mockup.html), same as
 * the app's HiIcon: 1. a speech bubble with "Hi" inside (in use); 2. two bubbles, one tangerine;
 * 3. a smiling bubble. VITE_HI_ICON picks another one for comparison builds only.
 */
const ENV = Number(import.meta.env.VITE_HI_ICON)
export const HI_ICON = ENV === 2 || ENV === 3 ? ENV : 1
const BUBBLE = 'M4 5.5h16a1.5 1.5 0 0 1 1.5 1.5v9a1.5 1.5 0 0 1-1.5 1.5h-8l-4.5 3.5v-3.5H4A1.5 1.5 0 0 1 2.5 16V7A1.5 1.5 0 0 1 4 5.5z'

export default function HiIcon({ size = 24, variant = HI_ICON }) {
  if (variant === 2) {
    return (
      <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
        <path d="M3 4.5h11a1.5 1.5 0 0 1 1.5 1.5v6A1.5 1.5 0 0 1 14 13.5H8l-3.5 3v-3H3A1.5 1.5 0 0 1 1.5 12V6A1.5 1.5 0 0 1 3 4.5z"
              fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round" />
        <path d="M11 9.5h10a1.5 1.5 0 0 1 1.5 1.5v6a1.5 1.5 0 0 1-1.5 1.5h-1.5v3l-3.5-3H11A1.5 1.5 0 0 1 9.5 17v-6A1.5 1.5 0 0 1 11 9.5z"
              fill="var(--cta)" stroke="var(--cta)" strokeWidth="1.2" strokeLinejoin="round" />
      </svg>
    )
  }
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
      <path d={BUBBLE} fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round" />
      {variant === 3
        ? <path d="M8 13c1.2 1.6 2.6 2.2 4 2.2s2.8-.6 4-2.2" fill="none" stroke="var(--primary-text)" strokeWidth="1.7" strokeLinecap="round" />
        : <text x="12" y="14.6" textAnchor="middle" fontSize="7.5" fontWeight="900" fill="var(--primary-text)" fontFamily="inherit">Hi</text>}
    </svg>
  )
}
