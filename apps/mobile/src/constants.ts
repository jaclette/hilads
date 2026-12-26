// ── Environment ───────────────────────────────────────────────────────────────

// In development, these come from .env (EXPO_PUBLIC_* prefix required).
// In production, set via EAS environment variables.
import { eventSlug } from '@/lib/eventSlug';
import { challengeSlug } from '@/lib/challengeSlug';
import i18n, { SUPPORTED, DEFAULT_LOCALE } from '@/i18n';

export const API_URL =
  (process.env.EXPO_PUBLIC_API_URL ?? 'http://localhost:8080') + '/api/v1';

export const WS_URL =
  process.env.EXPO_PUBLIC_WS_URL ?? 'ws://localhost:8081';

export const BASE_URL =
  process.env.EXPO_PUBLIC_BASE_URL ?? 'https://hilads.live';

// ── Link builders ─────────────────────────────────────────────────────────────

// Active-locale prefix for shared links: '' for English (default), '/fr' | '/vi'
// otherwise - so a recipient lands on the localized (translated) page. The SSR
// layer renders /fr and /vi event pages in-language.
export function sharePrefix(): string {
  const lang = i18n.language;
  return lang && lang !== DEFAULT_LOCALE && (SUPPORTED as readonly string[]).includes(lang) ? `/${lang}` : '';
}

/**
 * Build a shareable event URL. When `event` is the full object (with `title`),
 * emit the slug form `/event/<slug>-<hex>` - readable in chat threads, ranks
 * better. When only an ID is available, fall back to the short link `/e/<hex>`
 * which the prerender layer canonicalises via <link rel="canonical">.
 * Carries the active locale prefix so the recipient lands on the localized page.
 */
export function buildEventUrl(event: { id: string; title?: string } | string): string {
  const lp = sharePrefix();
  if (typeof event === 'string') return `${BASE_URL}${lp}/e/${event}`;
  return `${BASE_URL}${lp}/event/${eventSlug(event)}`;
}

/** Shareable city URL with the active-locale prefix so the recipient lands on
 *  the localized page (and the link preview's OG tags render in-language). */
export function buildCityUrl(slug: string): string {
  return `${BASE_URL}${sharePrefix()}/city/${slug}`;
}

/**
 * Build a shareable challenge URL. Mirrors buildEventUrl: prefer the slug
 * form when a title is available (readable + SEO), fall back to bare hex
 * when only an ID is known. Active-locale prefix carried so the recipient
 * lands on the localized SSR page.
 */
export function buildChallengeUrl(challenge: { id: string; title?: string } | string): string {
  const lp = sharePrefix();
  if (typeof challenge === 'string') return `${BASE_URL}${lp}/challenge/${challenge}`;
  return `${BASE_URL}${lp}/challenge/${challengeSlug(challenge)}`;
}

// ── Env diagnostics - unconditional, fires in both dev and production APK ─────
console.log('[env] EXPO_PUBLIC_API_URL =', process.env.EXPO_PUBLIC_API_URL ?? '(undefined - will use localhost fallback!)');
console.log('[env] API_URL (resolved)  =', API_URL);
console.log('[env] WS_URL              =', WS_URL);
if (!process.env.EXPO_PUBLIC_API_URL) {
  console.error('[env] CRITICAL: EXPO_PUBLIC_API_URL is not set - all API calls will fail on device!');
}


// ── Design tokens - aligned with web app ──────────────────────────────────────
// Web source: apps/web/src/index.css CSS variables

export const Colors = {
  // Backgrounds - warm dark, not cold neutral
  bg:       '#0d0b09',   // web --bg
  bg2:      '#161210',   // web --surface
  bg3:      '#1e1812',   // web --surface2

  // Text - contrast targets on bg #0d0b09 (≈ pure black at L≈0):
  //   text     ~16.6:1   primary
  //   muted     ~5.5:1   secondary (still WCAG AA at all sizes)
  //   mutedDim  ~2.4:1   reserved for visually-disabled affordances ONLY,
  //                      e.g. inactive button labels, dot pagers. NEVER on
  //                      visible body or secondary text. Apple Guideline 4
  //                      cited the prior #635650 (this value) as unreadable
  //                      when used for body / timestamps / sub-labels.
  text:     '#ede9e5',   // web --text   (warm off-white)
  muted:    '#968880',   // web --muted2 (visible secondary)
  mutedDim: '#635650',   // disabled-only - opt-in, not a default. See note above.

  // Brand
  accent:   '#FF7A3C',   // web --hot-dot (energy orange - active states, FAB)

  // Semantic
  green:    '#3ddc84',   // web --green  (online / live)
  red:      '#f87171',
  warning:  '#F5A524',   // amber - time running out (Daily countdown, last 3h)
  white:    '#ffffff',

  // Bright orange used as TEXT (the `accent` above stays #FF7A3C for FILLS —
  // FAB / active). Mirrors web --hot-text. Same value on dark, deep on light.
  accentText: '#FF7A3C',

  // Overlay / structural tokens — the vocabulary the theme migration routes the
  // ~256 hardcoded rgba(255,255,255,.x) literals through (dark values here).
  separator:     'rgba(255,255,255,0.08)',
  overlay:       'rgba(255,255,255,0.07)',
  scrim:         'rgba(0,0,0,0.6)',
  elevated:      '#1e1812',

  // V3 tokens (SPEC 9.11; dark values derived from this palette).
  primary:       '#D9622A',   // buttons, pins, active (white text on it)
  primaryText:   '#FF8A50',   // primary as text / links on the dark ground
  primaryTint:   '#3A2216',   // chip / active tab ground
  primaryOnTint: '#FFB48A',   // text on primaryTint
  // The joyful primary action (DESIGN.md): tangerine with ink text, same in both themes (7.6:1).
  cta:           '#FF7A3D',
  onCta:         '#2A1C13',
  // The primary button (option B, 2026-12-03): a vertical gradient with white text and a warm 3D edge.
  // Option A (2026-12-03, docs/mockups/hilads_cta_light_mockup.html): one flat, lighter orange (ctaTop = ctaBottom),
  // white 3.33:1 = AA for the 19 px bold label (large text); ctaEdge is the soft shadow's color (black on the night ground).
  ctaTop:        '#E86520',
  ctaBottom:     '#E86520',
  ctaEdge:       '#000000',
  onCtaFill:     '#FFFFFF',
  // The peach highlight (key words, the Taste pill): same in both themes, see `Highlight`.
  highlightBg:   '#FFD2C2',
  stepBg:        '#1e1812',   // a soft block inside a card (Today's photo step): the sand inset, a shade off the card
  line:          '#272018',   // borders
  ticketLine:    '#4A3426',   // Daily Challenge ticket border + perforation
  flagLine:      'rgba(255, 255, 255, 0.28)', // hairline around a city flag (white flags stay visible)
  caramel:       '#C98A45',   // own messages, plan pins
  localBg:       '#12301F',   // "validated by a local" badge
  // Share in Hi World (2026-12-26, docs/mockups/played-share-hi-world.html): the played card's green block and the band.
  hiWorldBg:     '#1C5E52',
  onHiWorld:     '#F1FAF7',
  hiWorldTint:   '#13302B',
  hiWorldLine:   '#2C6B5F',
  hiWorldText:   '#86D9C5',   // green as text on the dark ground / tint
  localText:     '#7FD9A4',
  travelerBg:    '#17263A',   // Traveler label
  travelerText:  '#9DBDF0',
  gold:          '#D9AE52',   // Local Pass seal
  silver:        '#B4BDC7',   // yesterday's podium #2
  bronze:        '#C98B5C',   // yesterday's podium #3
  goldTint:      '#3A2E14',   // gold-tinted ground (podium, crown badges)
  onGold:        '#1A1206',   // text on a gold fill (both themes)
  // Fixed, theme-independent: text on the caramel own-bubble, and the black
  // photo viewer / camera with its translucent controls.
  onCaramelMuted: 'rgba(255,255,255,0.78)',
  photoScrim:     'rgba(0,0,0,0.94)',
  // Fills and lines over a photo / the photo viewer's dark ground (same in both themes).
  onPhotoFill:    'rgba(255,255,255,0.12)',
  onPhotoLine:    'rgba(255,255,255,0.22)',
  // Darkens the blurred copy of a photo that fills the viewer around it.
  photoBlurShade: 'rgba(0,0,0,0.55)',
  photoControl:   'rgba(255,255,255,0.16)',
  // A round button over a photo or the camera: a dark disc, visible on bright photos too.
  photoButton:    'rgba(0,0,0,0.42)',
  photoPill:      'rgba(0,0,0,0.62)',          // a count on a photo: readable on bright pictures
  // The map sheet's orange wave (peek header): brand orange on the crest, terracotta under the
  // text (white 4.9:1+, the 88% subtitle 4.6:1+), a deeper end; the count / chevron ink on white.
  peekTop:        '#D9622A',
  peekMid:        '#A8401A',
  peekBottom:     '#8A3412',
  peekInk:        '#A8401A',
  onPeek:         '#FFFFFF',
  onPeekMuted:    'rgba(255,255,255,0.88)',
  peekShadow:     'rgba(0,0,0,0.30)',
  // Design pass (docs/design-pass/design-system.md).
  onPrimary:      '#FFFFFF',   // text / icons on primary
  selected:       '#3A2216',   // THE selected state (tab, segment, period, filter): peach ground…
  onSelected:     '#FFB48A',   // …and its text / icon
  shadow:         '#000000',   // one shadow color; opacity comes from Elevation
  medalGold:      '#F7B733',   // podium / crown fills (joyful, saturated), ink on top
  medalSilver:    '#BCC3CB',   // dark only: the light silver read as blue on the night ground (critique 2026-11-29)
  medalBronze:    '#EE8F4F',
  onMedal:        '#2A1C13',
} as const;

// A theme is the full color set; both palettes share these keys.
/**
 * The peach highlight (DESIGN.md): the block behind a highlighted key word and
 * the Taste theme's pill. Dark brown-orange text on peach, 5.9:1 (WCAG AA); the
 * same in both themes (a fill, 12.8:1 against the dark card). Theme-independent
 * code (src/ui/joy.tsx) reads it here; themed styles use colors.highlightBg/Text.
 */
export const Highlight = { bg: '#FFD2C2', text: '#8A3418' } as const;
/** The native splash's ground (app.json expo.splash.backgroundColor): the copy our code shows must match it exactly,
 *  in every theme (2.3.1, components/SplashLoader.tsx). */
export const SplashGround = { bg: '#0f0f0f', loader: '#FFFFFF', track: 'rgba(255,255,255,0.18)', text: '#FFFFFF', muted: 'rgba(255,255,255,0.72)' } as const;

export type ThemeColors = Record<keyof typeof Colors, string>;

// ── Light palette (daylight) — same keys as Colors, light values. The
// ThemeContext swaps between the two; migrated screens read from context. ──────
export const LightColors: ThemeColors = {
  bg:       '#FBF5EE',   // ground (SPEC 9.11)
  bg2:      '#FFFFFF',   // card / surface
  bg3:      '#F3EAE0',   // sand inset
  text:     '#2A1C13',   // ink (SPEC 9.11)
  muted:    '#6F5B4D',   // muted ink (SPEC 9.11)
  mutedDim: '#9A8877',   // disabled-only
  accent:   '#C9501A',   // primary (SPEC 9.11): white text on it passes 4.5:1
  green:    '#17864C',   // darkened so it reads as text/dots on white
  red:      '#C0264A',
  warning:  '#B45309',   // amber, dark enough to read as text on cream
  white:    '#ffffff',
  accentText: '#C24A38', // readable deep orange as text on cream
  separator:     '#EADCCD',
  overlay:       'rgba(28,20,14,0.05)',
  scrim:         'rgba(28,20,14,0.35)',
  elevated:      '#FFFFFF',

  // V3 tokens (SPEC 9.11).
  primary:       '#C9501A',
  primaryText:   '#C9501A',
  primaryTint:   '#FFE6D8',
  primaryOnTint: '#8A3A12',
  cta:           '#FF7A3D',   // tangerine: badges, dots, rings (buttons use ctaTop/ctaBottom)
  onCta:         '#2A1C13',
  ctaTop:        '#E86520',   // the primary button: flat, lighter orange (option A 2026-12-03); white 3.33:1, AA at 19 px bold
  ctaBottom:     '#E86520',
  ctaEdge:       '#E2631C',   // its soft, diffuse shadow (no ledge), the warm orange
  onCtaFill:     '#FFFFFF',
  highlightBg:   '#FFD2C2',
  stepBg:        '#FBF5EE',   // the ground colour
  line:          '#EADCCD',
  ticketLine:    '#E8CDB8',
  flagLine:      'rgba(42, 28, 19, 0.22)',
  caramel:       '#9C5F22',
  localBg:       '#E3F0E8',
  hiWorldBg:     '#17695A',   // white text 6.5:1
  onHiWorld:     '#FFFFFF',
  hiWorldTint:   '#E6F2EE',
  hiWorldLine:   '#B9D9CF',
  hiWorldText:   '#17695A',
  localText:     '#23603F',
  travelerBg:    '#E4ECF7',
  travelerText:  '#2F5E9E',
  gold:          '#B98A2E',
  silver:        '#7E8A97',
  bronze:        '#A0643A',
  goldTint:      '#F6EBCF',
  onGold:        '#1A1206',
  // Fixed, theme-independent: text on the caramel own-bubble, and the black
  // photo viewer / camera with its translucent controls.
  onCaramelMuted: 'rgba(255,255,255,0.78)',
  photoScrim:     'rgba(0,0,0,0.94)',
  // Fills and lines over a photo / the photo viewer's dark ground (same in both themes).
  onPhotoFill:    'rgba(255,255,255,0.12)',
  onPhotoLine:    'rgba(255,255,255,0.22)',
  // Darkens the blurred copy of a photo that fills the viewer around it.
  photoBlurShade: 'rgba(0,0,0,0.55)',
  photoControl:   'rgba(255,255,255,0.16)',
  // A round button over a photo or the camera: a dark disc, visible on bright photos too.
  photoButton:    'rgba(0,0,0,0.42)',
  photoPill:      'rgba(0,0,0,0.62)',          // a count on a photo: readable on bright pictures
  peekTop:        '#F2783A',
  peekMid:        '#C24E1C',
  peekBottom:     '#A8401A',
  peekInk:        '#C24E1C',
  onPeek:         '#FFFFFF',
  onPeekMuted:    'rgba(255,255,255,0.88)',
  peekShadow:     'rgba(42,28,19,0.12)',
  onPrimary:      '#FFFFFF',
  selected:       '#FFE6D8',
  onSelected:     '#8A3A12',
  shadow:         '#5A3418',   // warm ink, never grey
  medalGold:      '#F7B733',
  medalSilver:    '#A9C1E0',
  medalBronze:    '#EE8F4F',
  onMedal:        '#2A1C13',
};

export type ThemeName = 'light' | 'dark';
export const Themes: Record<ThemeName, ThemeColors> = { dark: Colors, light: LightColors };

// Type scale floor: nothing rendered as visible body / secondary text may go
// below `xs` (13pt). `tiny` (11pt) is reserved for badge content (notification
// count pips, status dots) where the text sits inside a coloured shape and is
// glyph-like, not informational. Apple Guideline 4 cited the prior 11/12pt
// secondary text as too small to read on iPad and iPhone 17 Pro Max.
// NOTE: these are the RAW reference sizes (authored for a large phone, ~448dp).
// Global proportional down-scaling for narrower phones is applied ONCE in
// src/scaling.ts, which patches StyleSheet.create so EVERY style - these
// constants AND the app's many hard-coded fontSizes - shrinks uniformly. Do not
// pre-scale here or it would double-scale.
export const FontSizes = {
  tiny: 11,  // badges + count pips ONLY (not visible body text)
  xs:   13,  // caption
  sm:   13,  // caption (was 14: folded into the 5-size scale)
  body: 15,  // body
  md:   17,  // label
  lg:   20,  // title
  xl:   20,  // title (was 24)
  title: 28, // display (a tab's large title)
  xxl:  28,  // display (was 32)
  hero: 40,  // celebration numbers ONLY (score pop, victory): not a screen title
} as const;

/**
 * The type scale (design pass): five roles, each with its size, weight and line height. Spread one
 * into a style (`...Type.title`) and override only the color. Titles: `numberOfLines={2}` and a
 * tail ellipsis, never a mid-word cut. RAW sizes, scaled once by src/scaling.ts.
 */
export const Type = {
  display: { fontSize: 28, lineHeight: 34, fontWeight: '800', letterSpacing: -0.4 },   // a tab's title, a podium number
  title:   { fontSize: 20, lineHeight: 25, fontWeight: '800', letterSpacing: -0.3 },   // section and card titles
  label:   { fontSize: 17, lineHeight: 22, fontWeight: '800' },                        // buttons, row and tile titles
  body:    { fontSize: 15, lineHeight: 21, fontWeight: '500' },                        // running text
  caption: { fontSize: 13, lineHeight: 17, fontWeight: '600' },                        // meta, chips, counts
} as const;

/**
 * Three radii (design pass): control (chips, buttons, segments: a pill), card, hero (the big Today
 * ticket, sheets). `inner` is the one derived value: media nested inside a card (card - 8).
 * The older keys point at these.
 */
export const Radius = {
  control: 999,
  card:    20,
  hero:    28,
  inner:   12,
  full:    999,
  sm:      12,   // → inner
  md:      12,   // → inner
  lg:      20,   // → card
  button:  999,  // → control
  ticket:  28,   // → hero
  sheet:   28,   // → hero
} as const;

/** Two elevations, one shadow color (`colors.shadow`); dark mode gets the softer opacity. */
export function Elevation(c: ThemeColors, level: 'rest' | 'float') {
  // A dark ground (dark theme, Halloween): the softer shadow reads the same.
  const n = parseInt(c.bg.slice(1, 7), 16);
  const dark = (((n >> 16) & 255) * 0.299 + ((n >> 8) & 255) * 0.587 + (n & 255) * 0.114) < 128;
  const rest = level === 'rest';
  return {
    shadowColor: c.shadow,
    shadowOpacity: rest ? (dark ? 0.22 : 0.07) : (dark ? 0.4 : 0.16),
    shadowRadius: rest ? 10 : 22,
    shadowOffset: { width: 0, height: rest ? 3 : 10 },
    elevation: rest ? 2 : 8,
  } as const;
}

/** Motion (design pass): one set of durations and one spring. Respect reduce motion (useReducedMotion). */
export const Motion = {
  fast: 150,
  base: 250,
  spring: { damping: 14, stiffness: 220, mass: 0.8 },
  pressScale: 0.97,
} as const;

/** Icon sizes: Ionicons outline everywhere in UI chrome (filled = the "on" state). */
export const IconSize = { sm: 16, md: 20, lg: 24 } as const;

/** V3 border width for cards, chips, inputs and round buttons. */
export const Border = 1.5;

/**
 * The spacing grid (design pass): 4 / 8 / 12 / 16 / 24 / 32. The screen gutter is 16 on every screen.
 */
export const Space = {
  xxs: 2,   // hairline nudges only (badge padding)
  xs:  4,
  sm:  8,
  md:  12,
  lg:  16,
  xl:  24,
  xxl: 32,
} as const;

export const Gutter = 16;

/** The older layout scale, snapped onto the grid (md = the gutter). Prefer Space / Gutter in new code. */
export const Spacing = {
  xs:   4,
  sm:   8,
  md:   16,
  lg:   24,
  xl:   32,
  xxl:  48,
} as const;
