import { themeColor } from '../joy/Joy'

/** Each notification category's emoji and theme color (V6, as in the app). */
const THEME_OF = { social: 'local_find', game: 'sip', plans: 'get_around', city: 'hidden_gem', hilads: 'night_out' }
export const CATEGORY_EMOJI = { social: '💬', game: '🏆', plans: '📅', city: '👋', hilads: '✨' }
/** Each category's drawn icon (the inbox chips and row badges; icons, not emoji, as in the app). */
export const CATEGORY_ICON = { social: 'chatbubble-outline', game: 'trophy-outline', plans: 'calendar-outline', city: 'location-outline', hilads: 'sparkles-outline' }
export const categoryColor = (category) => themeColor(THEME_OF[category] ?? 'night_out')
