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
  cta: "#E86520"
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
    backgroundColor: "{colors.cta}"
    textColor: "#FFFFFF"
    typography: "{typography.label}"
    rounded: "{rounded.control}"
    padding: "0 24px"
    height: "52px"
  button-secondary:
    backgroundColor: "{colors.card}"
    textColor: "{colors.terracotta-text}"
    typography: "{typography.label}"
    rounded: "{rounded.control}"
    padding: "0 24px"
    height: "52px"
  button-small:
    backgroundColor: "{colors.cta}"
    textColor: "#FFFFFF"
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
  podium-first:
    backgroundColor: "{colors.medal-gold}"
    textColor: "{colors.on-medal}"
    typography: "{typography.display}"
    rounded: "{rounded.card}"
    height: "104px"
  podium-second:
    backgroundColor: "{colors.medal-silver}"
    textColor: "{colors.on-medal}"
    typography: "{typography.display}"
    rounded: "{rounded.card}"
    height: "78px"
  podium-third:
    backgroundColor: "{colors.medal-bronze}"
    textColor: "{colors.on-medal}"
    typography: "{typography.display}"
    rounded: "{rounded.card}"
    height: "60px"
  medal-first:
    backgroundColor: "{colors.medal-gold}"
    textColor: "{colors.on-medal}"
    rounded: "{rounded.control}"
    size: "26px"
  wave-button:
    backgroundColor: "{colors.peach-selected}"
    textColor: "{colors.peach-on-selected}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "34px"
  wave-button-back:
    backgroundColor: "{colors.terracotta}"
    textColor: "{colors.card}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "34px"
  wave-button-done:
    backgroundColor: "{colors.local-bg}"
    textColor: "{colors.local-text}"
    typography: "{typography.caption}"
    rounded: "{rounded.control}"
    padding: "0 12px"
    height: "34px"
  member-row:
    backgroundColor: "{colors.card}"
    textColor: "{colors.ink}"
    rounded: "{rounded.card}"
    height: "64px"
---

# Design System: Hilads

## Overview

**Creative North Star: "The Travel Stamp Book"**

Hilads is a passport you fill one city and one day at a time. Every surface borrows from the paper world of travel: a cream ground like a passport page, warm ink instead of black, the day's challenge on a ticket, a boarding pass with a dashed tear line for the campaign trip, stamps and seals for cities played, polaroids and postcards, medals for the podium. The energy comes from one warm color family (tangerine for the action, terracotta for structure, peach for what is selected) set on that paper, so the screen reads as sunny and collectible rather than technical.

The density is generous and thumb-first: one primary action per screen, big pills, rounded cards, a 16 px gutter everywhere. Controls are soft and tactile: they are pills and rounded cards, they squish slightly when pressed (scale 0.97 with a light haptic), and they rest on gentle warm shadows, never grey ones. The same system runs in three palettes (light, the default; dark, a warm night version of the same page; and seasonal palettes such as Halloween), always through tokens.

It is a game for every city, in 19 languages, with a very small audience today: layouts must look complete with zero to five items and still scale, and text must survive long locales and 200% system font size.

**Key Characteristics:**
- Cream paper ground, warm ink, one warm accent family (tangerine, terracotta, peach).
- Pills for every control; 20 px cards; 28 px for the hero ticket and sheets.
- Soft, tactile press (0.97 scale + haptic); warm two-level shadows.
- Collectible motifs: ticket, boarding pass, stamp, seal, polaroid, postcard, sticker, podium with medals.
- One shared look on iOS, Android and web; platform behaviors follow each OS.

## Colors

A warm paper palette: cream and sand grounds, brown ink, and one tangerine-to-terracotta accent family, with peach as the single selected state.

### Primary
- **Tangerine** (tangerine): the brand's bright orange, for badges, dots, rings and progress fills (with ink text when a badge carries words). Not a button fill since 2026-12-03: the primary button is the **CTA gradient** below.
- **CTA orange** (cta #E86520, flat; Halloween #E06A10): the primary button's fill, with **white** text, the same in light and dark (option A, 2026-12-03, docs/mockups/hilads_cta_light_mockup.html; it replaced the darker gradient with a 3D ledge, which read heavy and brown). White on it is 3.33:1 (3.37:1 Halloween): WCAG AA as **large text** only, so the primary label is 19 px / 800 (large = 18.66 px bold) and must not be set smaller; the mockup's #EC6A24 (3.16:1) was nudged a touch deeper for margin. Small-text surfaces (the back office's 13 px buttons) use terracotta #C9501A instead (4.52:1). App `CtaFill` + `ctaSurface` (src/ui/CtaFill.tsx), web `--cta-fill` / `--cta-lip`. **One exception, on a photo:** the Today hero's play button sits on the cover photo and is white with an ink label and a tangerine camera icon (owner decision 2026-11-28, SPEC 9.3): white keeps its contrast over any cover, where tangerine would fight the photo. Everywhere else the primary is tangerine.
- **Terracotta** (terracotta): the structural brand color. Pins, active marks, links, accent words in headlines, the map sheet's wave. White text on it passes 4.5:1. As text on cream use **Deep Terracotta** (terracotta-text).

### Secondary
- **Peach Selected** (peach-selected / peach-on-selected): THE selected state: the active tab, segment, period, filter chip. Also the tint behind small labels.
- **Peach Highlight** (peach-highlight / peach-highlight-text): the block behind a highlighted key word, the same in both themes.

### Tertiary
- **Medal Gold, Silver, Bronze** (medal-*), ink (on-medal) on top: podium places and crowns only. Saturated and joyful, identical in both themes except silver on the night ground: `#BCC3CB` there (the light `#A9C1E0` read as blue on dark; ink on it 9.3:1).
- **Theme pairs** (`THEME_COLORS` in `apps/mobile/src/ui/joy.tsx`, web `components/joy/Joy.jsx`; 2026-12-01): each daily theme owns a light **tint** (grounds, its tone as text) and a dark **tone** (fills, stamps, tags, with white text), both at 4.5:1 or more: Hidden gem teal, Taste orange, Get around blue, Local find amber, Night out indigo, Drinks pink, Only here green. Used on chips, tags, bands, stamps, map pins and avatar fallbacks, always beside the theme's icon or name (never colour alone).

### Neutral
- **Passport Cream** (ground): the page every screen sits on.
- **Card White** (card): cards, inputs, secondary buttons.
- **Sand** (sand): insets inside a card (a step, a nested block).
- **Warm Ink** (ink) and **Muted Ink** (ink-muted): text and secondary text (WCAG AA at all sizes).
- **Hairline Sand** (line): 1.5 px borders on cards, chips, inputs, round buttons.
- **Live Green** (live-green): online dots and "here now" rings only.
- **Local / Traveler labels** (local-* / traveler-*): the mode tag of a player.
- **Night palette** (night-*): the dark theme is the same page at night: a warm near-black ground, never cold grey, brighter terracotta and peach for text.

### Seasonal skins
A seasonal event (Admin › Daily › Seasonal events) dresses the app for its live day: a full palette with **the same keys** as the base themes (`SEASONAL_THEMES` in `apps/mobile/src/features/event/seasonal.ts`), applied only on the Daily screens (`SeasonalScope`), the same in light and dark mode, plus copy overrides, a badge emoji, the logo's hat and decorations. An unknown event key, no event, or an error falls back to the normal look.

- **An event may override:** the grounds (`bg`, `bg2`, `bg3`, `elevated`, `stepBg`), text (`text`, `muted`, `mutedDim`), the accent family (`accent`, `accentText`, `primary`, `primaryText`, `primaryTint`, `primaryOnTint`, `cta`, `onCta`), the structure (`line`, `separator`, `ticketLine`, `goldTint`) and the shared selected pair (`selected`, `onSelected`).
- **Never changes:** medals and prizes (`medalGold`, `medalSilver`, `medalBronze`, `onMedal`, `gold`, `silver`, `bronze`), the Local / Traveler pairs, live green and red, the peach highlight, the photo viewer tokens (`photo*`, `onPhoto*`), the map sheet wave (`peek*`), the theme pairs, the shape, type, spacing and elevation scales.
- **Every text pair stays WCAG AA** in the skin.

**Example: Halloween.** Deep night purple grounds (`bg` #1A1030, `bg2` #251842, `bg3` #2E2050), lilac-white text (#F6F0FF, muted #C3B5DE), pumpkin accents (`cta` and `accent` #FF8A1F with ink #1A1030 on the CTA, `primary` #C2510A, links #FFA552), purple lines (#3D2A64, ticket #5A3E85), and its own selected pair (#4A2A3A with #FFC48A). Measured: text 14.6:1 on a card, muted 7.6:1, links 8.3:1, white on primary 4.7:1, ink on the CTA 7.7:1.

### Named Rules
**The One Peach Rule.** Selected is always peach (peach-selected + peach-on-selected), everywhere: tabs, segments, periods, filters. A theme filter may wear its own theme pair, and a seasonal skin redefines the pair for its day; nothing else invents a selected color.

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

Depth is soft and warm, in two levels only. **Rest** lifts cards just off the page; **float** carries bottom bars, floating buttons and a sheet's peek. On dark grounds the same levels use a softer opacity. Hairline sand borders (1 px on cards, 1.5 px on controls) do most of the separation; shadows add the tactile feel.

### Shadow Vocabulary
- **Rest** (`box-shadow: 0 3px 10px rgba(90, 52, 24, 0.07)` light, `rgba(0, 0, 0, 0.22)` dark): cards, rows. Web `--elev-rest`; app `Elevation(c, 'rest')` (radius 10, offset 3, Android elevation 2).
- **Float** (`box-shadow: 0 10px 22px rgba(90, 52, 24, 0.16)` light, `rgba(0, 0, 0, 0.4)` dark): bottom bars, floating buttons, sheet peeks. Web `--elev-float`; app `Elevation(c, 'float')` (radius 22, offset 10, Android elevation 8).
- **Outside the two levels:** a few signature pieces carry their own hard or colored shadow (the sticker's yellow edge, the boarding pass and postcard bases, the polaroids); see Components.

### Named Rules
**The Two Levels Rule.** For cards and surfaces, only rest and float exist. No third level, no glow. Signature pieces' own shadows are part of their drawing, not new levels.

## Shapes

Round and friendly. Four radii: **control** (a full pill) for every button, chip, segment and input; **card** (20 px) for cards; **hero** (28 px) for the big Today ticket and sheets; **inner** (12 px) for media nested inside a card. Borders: 1 px on cards and the ticket's page, 1.5 px on controls and round buttons. Dashed lines mean *not yet*: uncollected stamps, empty podium places, the boarding pass tear line. Collectible motifs (round stamps and seals, polaroids, the boarding pass, the map sheet's wave) are the system's signatures; slight rotations (±1.5° to ±9°) mark the playful, physical pieces, never controls or text blocks.

## Components

### Buttons
- **Shape:** a full pill (999 px), 52 px tall (44 px small, the minimum touch target), 24 px side padding (16 px small).
- **Rule: one primary button per screen.** Everything else is secondary (white with a peach outline) or a plain text link. Icons stay line icons, labels are verbs, whole words (never cut).
- **Primary (option A, 2026-12-03):** the flat CTA orange, white label and icon at **19 px / 800**, no ledge, only a soft diffuse shadow in the orange (`0 6px 16px rgba(226, 99, 28, 0.32)`; black on the night ground). Pressed: scale 0.97 (web: a slight darken). Disabled at 50%; loading = a white spinner in place of the label. One shared component: app `Button` (variant primary) and `BottomBar` on `CtaFill`; web `.btn-primary` / `.today-cta`; back office `.btn-primary`.
- **On a photo (the Today hero only):** white fill, warm ink label (17/800), a tangerine camera icon; 52 px tall with a 16 px radius; it breathes (1.00 → 1.02 every 3 s) with two white rings (75%) pulsing from its edge until the player has played, and a tangerine disc grows from it on press. Reduced motion: a static button. It is the screen's one primary action; never tangerine on the cover.
- **Secondary:** card white, terracotta label and icon, a thin peach outline (1.5 px, peach-selected) with a 3 px peach lip, the warm rest shadow. For a second, lesser action.
- **Gold stays for prizes:** the campaign strip ("You're 1st · Finished"), "Perfect week +30", the Local Pass and other reward surfaces keep gold with ink text; they are not buttons of this system.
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
- **Border:** 1 px hairline sand (`Card`).
- **Internal Padding:** 16 px (12 px for compact rows).

### Inputs / Fields
- **Style:** a 48 px pill, card white, 1.5 px hairline border, 16 px side padding; search fields carry a leading icon.
- **Focus:** the border turns terracotta.
- **Error:** the border turns red, with the message below in plain words.

### Navigation
- **Tab bar:** four tabs (Today, World, Map, Passport), outline icons, the active tab in peach. A central floating action may sit above it (the Trip button during Launch Season).
- **Header:** a 44 pt round back button (1.5 px hairline border, card fill), the title (Title 20/800, two lines max), an optional live line under it, and global utilities on the right as 44 pt icon buttons.

### Today ticket (signature)
- The day's challenge card: a 28 px hero card, card fill, 1 px border in the ticket line color (#E8CDB8 light / #4A3426 dark), rest elevation; the prompt, its theme pair and the play action inside.
- **To verify:** the `ticketLine` token is described in code as "ticket border + perforation", but no perforated edge is drawn today, on the app or the web.

### Podium (signature)
- Ranks tab (`features/ranks/parts.tsx`): #2, #1, #3 side by side, each block filled with its medal (gold, silver, bronze), heights 104 / 78 / 60 px, top corners 20 px, square bottom. The rank number in Display 28/800 in on-medal ink; the crown sits on #1 only (an SVG crown, gold with ink stroke). Names in caption 800, values in muted caption.
- **Empty place:** a ghost block with a 2 px dashed border in its medal color and a 12% tint fill, the number muted.
- Blocks rise with a spring, staggered by 120 ms; confetti once per session.
- Rows from 4th: score pills (28 px, sand fill); my row in peach; a floating "you" bar in tangerine (52 px, float elevation).
- The Trip tab has a smaller variant (heights 88 / 64 / 48, Title-size number, a 3 px medal ring on each avatar).
- The Different Worlds video's ranking card is a separate design (orange blocks with medal badges), not this component.

### Medal
- `RankMedal` (`features/daily/RankMedal.tsx`): a round seal (26 px default) with the plain digit, 13 px / 800, never "#".
- #1 is always gold; on a podium #2 is silver and #3 bronze, elsewhere #2 and #3 are peach (`primaryTint`, text `primaryOnTint`). From 4th: no seal, the number in muted.

### Stamps
- Passport city stamps (`features/passport/CityPage.tsx`): 58 px circles. **Collected:** a 2.5 px solid border in the theme's color, its fill at 22%, an inner 46 px ring dashed 1.5 px, the theme icon (22 px); each tilted by its position (−6°, 5°, −3°, 7°, −5°, 4°, −7°). **Not collected:** a 2 px dashed border in hairline sand, upright, the icon dimmed; the next one to earn already wears its theme color.
- Generic `Stamp` (`ui/joy.tsx`): 72 px, a 2.5 px dashed border; earned −8°, theme border, 18% fill; not earned upright, muted border, no fill.
- Local Pass seal: a 48 px gold circle, dashed 2 px until earned, then a 3 px solid border with a 22% gold fill and a filled ribbon icon. Special-day stamps: 2 px gold border on a gold tint, tilted like the city stamps.
- Earning one: the stamp lands big (168 px) and settles from −24° to −8°.

### Polaroids and the photo pile
- Map sheet polaroids (`features/map/MapSheet.tsx`): 40 px white frames (3 px padding, 8 px bottom, 3 px corners, soft black shadow), up to three fanned at −9°, 3°, 11°.
- Today's city pile (`features/today/TodayCountries.tsx`): the top photo square on a 20 px card, two photos behind it offset ±3 px and tilted ±2.5°, edged in the theme's color; the top one tilts up to 10° as it is swiped; paging dots (5 px) on a dark pill.
- No standalone single-polaroid card exists in the app.

### Sticker
- A yellow label tilted −3° with a hard yellow-brown edge (#FFC93C on #C9940F, no blur), ink text in 800 with tight tracking: on share cards (`features/share/ProofCard.tsx`) and as the campaign postcard's name tag (10 px / 900, tracked). The Different Worlds videos use the same sticker.

### Boarding pass (campaign)
- `BoardingTicket` (`features/contest/BoardingTicket.tsx`): the whole pass tilted −1.5°, a diagonal yellow gradient (#FFD55A to #FFB52E) on a deeper base (#D9930F) with a warm drop shadow, 20 px corners.
- Split 68 / 32 by a 2.5 px dashed tear line with round notches cut top and bottom; ink text (cities 21 px / 900, field labels 9.5 px / 900 uppercase, seat 28 px / 900); a barcode on the stub.
- "Earned": a red (#B3261E) rubber stamp, 2.5 px border, 8 px corners, −12°, springing in from 2.2× scale.

### Postcard banner (campaign)
- `LaunchSeasonCard` (`features/contest/LaunchSeasonCard.tsx`). **Full (124 px):** the prize photo full bleed under a left-to-right shade, 22 px corners, a white title (21 px / 900), a countdown chip, a white CTA pill with terracotta text, overlapping faces with white rings.
- **Slim (56 px):** a yellow gradient (#FFE48A to #FFC93C), 18 px corners, a 40 px thumbnail, ink text 14 px / 900.
- **To verify:** the full banner's photo shade covers its whole width; check it against the "gradient only where text sits" rule.

### Map sheet wave (signature)
- The map's bottom sheet opens on an orange wave (`features/map/MapSheet.tsx`): a 34 px asymmetric swell that undulates on a 5 s loop, a vertical gradient from `peekTop` to `peekMid` to `peekBottom` (light #F2783A → #C24E1C → #A8401A; dark #D9622A → #A8401A → #8A3412), two soft shadow echoes under it.
- On it: a white 44 × 5 handle, the title in white (Title), the subtitle at 88% white, a white count pill with terracotta text, a 36 px white chevron.

### Wave button and member row
- `WaveButton` (`features/members/WaveButton.tsx`): a 34 px pill (min 76 px wide), caption 800. **Wave:** peach. **Wave back:** terracotta with white text. **Waved / Waved back:** the green Local pair; "Waved" is disabled. A 24 px round badge variant sits on a face (👋, ✓, 🎉).
- `MemberRow` (`features/members/MemberRow.tsx`): a 64 px white card row (20 px, rest elevation), a 44 px avatar with a 13 px live-green dot ringed in white, the handle (15 px / 800), the NEW tag (gold, 11 px / 800), the Local / Traveler label, one line of context, the Wave button on the right.

## Do's and Don'ts

### Do:
- **Do** open core features as full screens; keep sheets for short, self-contained tasks.
- **Do** keep the screen's single primary action visible and thumb-reachable, with targets of at least 44 pt.
- **Do** put global utilities (notifications, messages, settings, help "?") in the header as 44 pt icon buttons; the screen's primary action never lives there.
- **Do** label buttons with the action as a verb ("Join", "Wave", "Snap it"), never generic words like "New" or "Submit".
- **Do** use icons in UI chrome (tabs, buttons, headers); emoji belong to voice and content.
- **Do** use the Hilads city name, never the administrative one (e.g. "Saigon", not "Ho Chi Minh City").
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
