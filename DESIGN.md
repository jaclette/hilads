---
name: Hilads
description: Play local. Compare global. One daily photo challenge, every city at once.
colors:
  ground: "#FBF5EE"
  card: "#FFFFFF"
  sand: "#F3EAE0"
  ink: "#2A1C13"
  ink-muted: "#6F5B4D"
  line: "#EADCCD"
  terracotta: "#C9501A"
  terracotta-text: "#C24A38"
  tangerine: "#FF7A3D"
  peach-selected: "#FFE6D8"
  peach-on-selected: "#8A3A12"
  peach-highlight: "#FFD2C2"
  peach-highlight-text: "#8A3418"
  live-green: "#17864C"
  alert-red: "#C0264A"
  amber: "#B45309"
  caramel: "#9C5F22"
  local-bg: "#E3F0E8"
  local-text: "#23603F"
  traveler-bg: "#E4ECF7"
  traveler-text: "#2F5E9E"
  medal-gold: "#F7B733"
  medal-silver: "#A9C1E0"
  medal-bronze: "#EE8F4F"
  on-medal: "#2A1C13"
  night-ground: "#0D0B09"
  night-card: "#161210"
  night-sand: "#1E1812"
  night-ink: "#EDE9E5"
  night-ink-muted: "#968880"
  night-line: "#272018"
  night-terracotta: "#D9622A"
  night-terracotta-text: "#FF8A50"
  night-selected: "#3A2216"
  night-on-selected: "#FFB48A"
typography:
  display:
    fontFamily: "Be Vietnam Pro, system-ui, -apple-system, sans-serif"
    fontSize: "28px"
    fontWeight: 800
    lineHeight: "34px"
    letterSpacing: "-0.4px"
  title:
    fontFamily: "Be Vietnam Pro, system-ui, -apple-system, sans-serif"
    fontSize: "20px"
    fontWeight: 800
    lineHeight: "25px"
    letterSpacing: "-0.3px"
  label:
    fontFamily: "Be Vietnam Pro, system-ui, -apple-system, sans-serif"
    fontSize: "17px"
    fontWeight: 800
    lineHeight: "22px"
  body:
    fontFamily: "Be Vietnam Pro, system-ui, -apple-system, sans-serif"
    fontSize: "15px"
    fontWeight: 500
    lineHeight: "21px"
  caption:
    fontFamily: "Be Vietnam Pro, system-ui, -apple-system, sans-serif"
    fontSize: "13px"
    fontWeight: 600
    lineHeight: "17px"
rounded:
  inner: "12px"
  card: "20px"
  hero: "28px"
  control: "999px"
spacing:
  xxs: "2px"
  xs: "4px"
  sm: "8px"
  md: "12px"
  lg: "16px"
  xl: "24px"
  xxl: "32px"
  gutter: "16px"
components:
  button-primary:
    backgroundColor: "{colors.tangerine}"
    textColor: "{colors.ink}"
    typography: "{typography.label}"
    rounded: "{rounded.control}"
    padding: "0 24px"
    height: "48px"
  button-secondary:
    backgroundColor: "{colors.card}"
    textColor: "{colors.ink}"
    typography: "{typography.label}"
    rounded: "{rounded.control}"
    padding: "0 24px"
    height: "48px"
  button-small:
    backgroundColor: "{colors.tangerine}"
    textColor: "{colors.ink}"
    rounded: "{rounded.control}"
    padding: "0 16px"
    height: "44px"
  chip-filter:
    backgroundColor: "{colors.card}"
    textColor: "{colors.ink}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 16px"
    height: "38px"
  chip-filter-selected:
    backgroundColor: "{colors.peach-selected}"
    textColor: "{colors.peach-on-selected}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 16px"
    height: "38px"
  chip-tint:
    backgroundColor: "{colors.peach-selected}"
    textColor: "{colors.peach-on-selected}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "28px"
  card:
    backgroundColor: "{colors.card}"
    textColor: "{colors.ink}"
    rounded: "{rounded.card}"
    padding: "16px"
  text-field:
    backgroundColor: "{colors.card}"
    textColor: "{colors.ink}"
    typography: "{typography.body}"
    rounded: "{rounded.control}"
    padding: "0 16px"
    height: "48px"
  label-local:
    backgroundColor: "{colors.local-bg}"
    textColor: "{colors.local-text}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "26px"
  label-traveler:
    backgroundColor: "{colors.traveler-bg}"
    textColor: "{colors.traveler-text}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "26px"
  podium-gold:
    backgroundColor: "{colors.medal-gold}"
    textColor: "{colors.on-medal}"
    rounded: "{rounded.inner}"
---

# Design System: Hilads

## Overview

**Creative North Star: "The Travel Stamp Book"**

Hilads is a passport you fill one city and one day at a time. Every surface borrows from the paper world of travel: a cream ground like a passport page, warm ink instead of black, tickets with perforated edges for the day's challenge, stamps and seals for cities played, medals for the podium. The energy comes from one warm color family (tangerine for the action, terracotta for structure, peach for what is selected) set on that paper, so the screen reads as sunny and collectible rather than technical.

The density is generous and thumb-first: one primary action per screen, big pills, rounded cards, a 16 px gutter everywhere. Controls are soft and tactile: they are pills and rounded cards, they squish slightly when pressed (scale 0.97 with a light haptic), and they rest on gentle warm shadows, never grey ones. The same system runs in three palettes (light, the default; dark, a warm night version of the same page; and seasonal palettes such as Halloween), always through tokens.

It is a game for every city, in 19 languages, with a very small audience today: layouts must look complete with zero to five items and still scale, and text must survive long locales and 200% system font size.

**Key Characteristics:**
- Cream paper ground, warm ink, one warm accent family (tangerine, terracotta, peach).
- Pills for every control; 20 px cards; 28 px for the hero ticket and sheets.
- Soft, tactile press (0.97 scale + haptic); warm two-level shadows.
- Collectible motifs: ticket, stamp, seal, passport, podium with medals.
- One shared look on iOS, Android and web; platform behaviors follow each OS.

## Colors

A warm paper palette: cream and sand grounds, brown ink, and one tangerine-to-terracotta accent family, with peach as the single selected state.

### Primary
- **Tangerine** (tangerine): the joyful primary action. Fill of the primary button and the main call to action, with ink text on it (6.4:1), the same in both themes. Used once per screen.
- **Terracotta** (terracotta): the structural brand color. Pins, active marks, links, accent words in headlines, the map sheet's wave. White text on it passes 4.5:1. As text on cream use **Deep Terracotta** (terracotta-text).

### Secondary
- **Peach Selected** (peach-selected / peach-on-selected): THE selected state: the active tab, segment, period, filter chip. Also the tint behind small labels.
- **Peach Highlight** (peach-highlight / peach-highlight-text): the block behind a highlighted key word and the Taste theme's pill, the same in both themes.

### Tertiary
- **Medal Gold, Silver, Bronze** (medal-*), ink (on-medal) on top: podium places and crowns only. Saturated and joyful, identical in both themes.
- **Theme pairs** (`THEME_COLORS` in `apps/mobile/src/ui/joy.tsx`): each daily theme (Hidden gem, Taste, Get around, Local find, Night out, Sip…) owns a fill and a soft tint, used on its chips, stamps, map pins and avatar fallbacks.

### Neutral
- **Passport Cream** (ground): the page every screen sits on.
- **Card White** (card): cards, inputs, secondary buttons.
- **Sand** (sand): insets inside a card (a step, a nested block).
- **Warm Ink** (ink) and **Muted Ink** (ink-muted): text and secondary text (WCAG AA at all sizes).
- **Hairline Sand** (line): 1.5 px borders on cards, chips, inputs, round buttons.
- **Live Green** (live-green): online dots and "here now" rings only.
- **Local / Traveler labels** (local-* / traveler-*): the mode tag of a player.
- **Night palette** (night-*): the dark theme is the same page at night: a warm near-black ground, never cold grey, brighter terracotta and peach for text.

### Named Rules
**The One Peach Rule.** Selected is always peach (peach-selected + peach-on-selected), everywhere: tabs, segments, periods, filters. A theme filter may wear its own theme pair; nothing else invents a selected color.

**The Gold Is for Prizes Rule.** Gold, silver and bronze appear only on podiums, crowns, medals and seals. Never as a general accent or a button.

**The Warm Shadow Rule.** Shadows use the warm ink shadow color (`#5A3418` light, black on dark grounds), never neutral grey.

## Typography

**Body Font:** Be Vietnam Pro (with system-ui, -apple-system, sans-serif)
**Video display font:** Baloo 2 (Different Worlds videos only: titles, stickers, quiz bubbles, end cards)

**Character:** Be Vietnam Pro carries everything in the app at heavy weights: friendly, legible in Vietnamese diacritics and many scripts. Headlines are 800 with slight negative tracking; body stays medium. Baloo 2's round, playful letters belong to the video series, not the app.

### Hierarchy
- **Display** (800, 28/34, -0.4): a tab's title, podium numbers.
- **Title** (800, 20/25, -0.3): section and card titles.
- **Label** (800, 17/22): buttons, row and tile titles.
- **Body** (500, 15/21): running text.
- **Caption** (600, 13/17): meta, chips, counts.
- **Tiny** (11) is reserved for badge pips; **Hero** (40) for celebration numbers only.

### Named Rules
**The 13pt Floor Rule.** Nothing readable goes below 13 pt; 11 pt lives only inside badges.

**The Whole Words Rule.** Titles wrap to two lines and end with an ellipsis; a word is never cut mid-word. Every title is checked in long locales (German, Vietnamese) and at 200% font size.

## Layout

A single-column, mobile-first layout on a 4 / 8 / 12 / 16 / 24 / 32 grid with a **16 px gutter on every screen**; only intentional media goes edge to edge. Raw sizes are authored for a large phone (about 448 dp) and scaled down once on narrower phones (`apps/mobile/src/scaling.ts`, factor 0.80–1; the web uses the rem root). Screens stack: a header (back or tab title, global utilities on the right), the content in cards and rows, the primary action at the bottom within thumb reach. Four tabs at the bottom: Today, World, Map, Passport. Core features open as full screens; sheets serve short, self-contained tasks.

## Elevation & Depth

Depth is soft and warm, in two levels only. **Rest** lifts cards just off the page; **float** carries bottom bars, floating buttons and a sheet's peek. On dark grounds the same levels use a softer opacity. Borders (1.5 px hairline sand) do most of the separation; shadows add the tactile feel.

### Shadow Vocabulary
- **Rest** (`0 3px 10px` warm ink at 7% light / black 22% dark): cards, rows.
- **Float** (`0 10px 22px` warm ink at 16% light / black 40% dark): bottom bars, floating buttons, sheet peeks.

### Named Rules
**The Two Levels Rule.** Only rest and float exist. No third shadow, no glow.

## Shapes

Round and friendly. Four radii: **control** (a full pill) for every button, chip, segment and input; **card** (20 px) for cards; **hero** (28 px) for the big Today ticket and sheets; **inner** (12 px) for media nested inside a card. Borders are 1.5 px. Collectible motifs (the ticket's perforated edge, round stamps and seals, the map sheet's wave) are the system's signatures.

## Components

### Buttons
- **Shape:** a full pill (999 px), 48 px tall (44 px small), 24 px side padding (16 px small).
- **Primary:** tangerine fill, warm ink label (Label 17/800). One per screen.
- **Secondary:** card white with a 1.5 px hairline border, ink label.
- **Danger:** a red outline; **Link:** text only.
- **Press:** every tappable scales to 0.97 with a light selection haptic; with reduced motion, a slight dim instead. Disabled at 50% opacity.

### Chips
- **Filter:** 38 px pill, card white with a hairline border, caption text; **selected** turns peach (One Peach Rule). A theme chip, selected, wears its theme's own fill.
- **Tint:** a 28 px peach label for a theme, a rank or "Validated by a local".
- **Mode labels:** Local (green pair) and Traveler (blue pair), 26 px pills.

### Cards / Containers
- **Corner Style:** 20 px (inner media 12 px; the hero ticket 28 px).
- **Background:** card white on the cream page; sand for insets.
- **Shadow Strategy:** rest level (see Elevation).
- **Border:** 1.5 px hairline sand.
- **Internal Padding:** 16 px (12 px for compact rows).

### Inputs / Fields
- **Style:** a 48 px pill, card white, 1.5 px hairline border, 16 px side padding; search fields carry a leading icon.
- **Focus:** the border turns terracotta.
- **Error:** the border turns red, with the message below in plain words.

### Navigation
- **Tab bar:** four tabs (Today, World, Map, Passport), outline icons, the active tab in peach. A central floating action may sit above it (the Trip button during Launch Season).
- **Header:** a 44 pt round back button, the title (Title 20/800, two lines max), an optional live line under it, and global utilities on the right as 44 pt icon buttons.

### Ticket (signature)
The Today challenge card: a 28 px hero card with a perforated ticket edge (ticket line color), the day's prompt and its theme pair, the primary "play" action inside.

### Podium (signature)
Rankings show #2, #1 and #3 as raised blocks in medal fills with on-medal ink; #1 gets the crown. Rows #4 and below are white pills with a thin flag-colored bar.

## Do's and Don'ts

### Do:
- **Do** open core features as full screens; keep sheets for short, self-contained tasks.
- **Do** keep the screen's single primary action visible and thumb-reachable, with targets of at least 44 pt.
- **Do** put global utilities (notifications, messages, settings, help "?") in the header as 44 pt icon buttons; the screen's primary action never lives there.
- **Do** label buttons with the action as a verb ("Join", "Wave", "Snap it"), never generic words like "New" or "Submit".
- **Do** use icons in UI chrome (tabs, buttons, headers); emoji belong to voice and content.
- **Do** use the Hilads city name ("Saigon", never "Ho Chi Minh City").
- **Do** give every empty state an invitation to act; a screen is never blank.
- **Do** check every screen in light, dark and the seasonal palette, in long locales and at 200% font size.
- **Do** use the 16 px gutter and the 4-to-32 spacing grid; pills for controls, 20 px for cards.

### Don't:
- **Don't** write ranks as "#1": use words ("the winner", "You're 2nd") or the medal component.
- **Don't** truncate text mid-word.
- **Don't** darken a photo with a full overlay; add a gradient only where text sits on it.
- **Don't** put more than one primary action on a screen.
- **Don't** hard-code colors; every color comes from the theme tokens so all three palettes work.
- **Don't** use gold, silver or bronze outside prizes, or any selected color other than peach.
- **Don't** use grey shadows or a third elevation level.
