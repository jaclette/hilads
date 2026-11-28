# Critique: Today screen

> **Status: done (2026-11-29).** Three runs: **26 → 28 → 30/40** (Acceptable → Good). No more critique on Today unless the owner asks.

| Run | Date | Score | What changed before it |
|-----|------|-------|------------------------|
| 1 | 2026-11-28 | 26/40, Acceptable | first run |
| 2 | 2026-11-28 | 28/40, Good | fixes 1–7 (photo fallback, week slots, calmer fold, guest one step, crowded hero, swipe hint emoji, DESIGN.md) |
| 3 | 2026-11-29 | 30/40, Good | hero and header whole words at every text size, fallback on dark, Halloween title, compact played ticket |

Snapshots: `.impeccable/critique/*__apps-mobile-app-tabs-today-tsx.md`.

- **Target:** `apps/mobile/app/(tabs)/today.tsx` (TodayTicket, TodayCountries, TodayWeek, PulseButton)
- **Date:** 2026-11-28 (run 1; runs 2 and 3 below)
- **Method:** design review only (detector not applicable, native platform), `/impeccable critique`
- **Evidence:** source read; iPhone 17 Pro simulator, light and dark, local demo data (theme Drinks, 11 cities)
- **Score:** 26/40, Acceptable (first run)

## Design Health Score

| # | Heuristic | Score | Key issue |
|---|-----------|-------|-----------|
| 1 | Visibility of System Status | 3 | Countdown, city count and week strip are clear; a failed photo tile is ambiguous |
| 2 | Match System / Real World | 3 | Ticket and stamp metaphor holds |
| 3 | User Control and Freedom | 3 | Clear exits; guest and unknown-city branches |
| 4 | Consistency and Standards | 2 | White hero CTA vs DESIGN.md tangerine primary; emoji in chrome; ✕ marks |
| 5 | Error Prevention | 3 | Auth gate and location before the camera |
| 6 | Recognition Rather Than Recall | 3 | Steps chips teach the loop in place |
| 7 | Flexibility and Efficiency | 2 | A player who has played scrolls past the hero to reach the answers |
| 8 | Aesthetic and Minimalist Design | 2 | Eight stacked sections, competing accents below the fold |
| 9 | Error Recovery | 2 | No image fallback in the city mosaic |
| 10 | Help and Documentation | 3 | HowItWorksSheet and steps chips |
| **Total** | | **26/40** | **Acceptable** |

## Verdict

Authored for Hilads: the 4:5 ticket hero, the photo-pile city mosaic and the passport-like week strip could not belong to another app. Below the hero the screen drifts into a generic stack of cards, each with its own accent.

**Working:** the ticket hero (one photo, one prompt, one action, gradient only under text); the city mosaic (real people in real cities, holds up with few cities); teaching in place (steps chips, HowItWorksSheet, city named in the CTA).

## Priority issues

1. **[P1] Fold hierarchy.** Competing accents below the hero: the yellow campaign strip, theme-colored card borders, the peach tab and the yellow Trip button.
2. **[P1] No photo fallback in the mosaic.** A failed photo shows a blank sand tile in light and a black one in dark (`TodayCountries.tsx` has no `onError` and no placeholder).
3. **[P2] ✕ on missed days** (`TodayWeek.tsx:155`): negative framing against the brand tone.
4. **[P2] Hero CTA vs DESIGN.md.** `HERO_CTA_TONE = 'white'` (`TodayTicket.tsx:291`, commit 93cc09d5f, SPEC 9.3) is not recorded in DESIGN.md.

## Persona red flags

- **Guest first-timer:** tapping the hero CTA opens How it works, then the auth gate: two interruptions before the camera. On small phones with long locales (German), the steps chips push the CTA toward the cover's edge.
- **One-handed:** "See all" and "All past challenges" are small text links; the mosaic swipes sideways inside a vertical scroll.
- **Already played:** the hero still dominates; the answers sit below the campaign strip.
- **Traveler, city unknown:** the fallback label "Snap my answer" uses "answer" (photo/play wording rule).

## Minor

- "Swipe to travel 🌍": an emoji in chrome.
- The light status bar looked white on cream in the simulator (`_layout.tsx:318` sets `dark`). To verify on a device.
- The yellow Trip button with its red dot is a second always-on accent (a contest is a prize, so probably fine).
- The "Tomorrow" tile's dashed circle could be a stamp outline.

## Decisions (owner, 2026-11-28)

- **The campaign stays under the hero while it is active.** The Launch Season strip keeps its place. The fold fix calms the other accents and does not move the campaign.
- **The CTA stays white on photos.** On a photo hero, the primary action is white with an ink label and a camera icon; tangerine is the primary everywhere else. Record this exception in DESIGN.md.

## Plan

One commit per fix, with before and after screenshots (light and dark) for each.

1. **Mosaic photo fallback** (`/impeccable harden`). While a photo loads or after it fails, draw the card in its theme tint with the city stamp or initial and the count. Never show a bare background.
2. **No ✕ on missed days** (`/impeccable delight`). A missed day becomes a faded, empty stamp slot; the strip only celebrates what was played.
3. **Fold calm-down** (`/impeccable layout`). Keep the campaign under the hero. The mosaic follows it as the clear second beat. City chat and This week become a quiet footer. Fewer competing accents.
4. **Guest CTA in one step** (`/impeccable onboard`). One interruption at most before the camera: the short intro moves into the sign-up screen, or How it works shows once and never before auth.
5. **Small phones and long locales** (`/impeccable adapt`). Hide the steps chips first, so the CTA never reaches the edge of the cover (German, 200% text).
6. **Minor wording** (`/impeccable clarify`). Drop 🌍 from `mosaic.swipeHint` and replace "Snap my answer" in all 19 locales.
7. **DESIGN.md** (`/impeccable document`). Record the white photo-hero CTA exception.
8. **`/impeccable polish`**, then re-run the critique.

Snapshot: `.impeccable/critique/2026-11-28T14-29-09Z__apps-mobile-app-tabs-today-tsx.md`

## Results (2026-11-28)

One commit per fix; before/after captures (light and dark unless noted) in `docs/design-critique/today/`.

| # | Fix | Commit | Capture |
|---|-----|--------|---------|
| 1 | Mosaic photo fallback: the city's flag and name on the theme tint (app + web) | 576ff531d | `fix1-photo-fallback.jpg` |
| 2 | Missed day = faded empty stamp slot, no ✕ (app + web) | 935f6308f | `fix2-week-no-cross.jpg` |
| 3 | Calmer fold: campaign kept under the hero, mosaic gets a section title, Hi + This week a flat footer (app + web) | 8217ce5bf | `fix3-fold-top.jpg`, `fix3-fold-footer.jpg` |
| 4 | Guest: one step from the hero to sign-up, How it works only for signed-in players (app; web has no such step) | aa9cef6c8 | `fix4-guest-one-step.jpg` (guest simulator) |
| 5 | Crowded hero sheds the steps, then the ask: before, at the largest text sizes the button was pushed off the cover (app) | fbbecf390 | `fix5-crowded-hero.jpg` (en/de, large and AX large text) |
| 6 | "Swipe to travel" without 🌍, 19 locales (app + web); "Snap my answer" was already gone | 13e3aef45 | `fix6-swipe-hint.jpg` |
| 7 | DESIGN.md + sidecar: the white photo-hero button is the recorded exception to tangerine | 61d58b198 | (docs) |

Also checked in the Halloween palette (seasonal preview on the review account). The light status bar is correct on a fresh simulator: the white one was the main simulator's state, not an app bug.

**Re-run score: 28/40, Good** (was 26/40).

### Still open

- ~~**[P1]** At AX text sizes the hero headline, ask and top chips cut mid-word.~~ **Fixed** (`fix8-hero-whole-words.jpg`, en/de at default, AX large and the largest size): the hero keeps 4:5 as a minimum height and grows; the headline and ask have no line cap; the chips wrap to a second row. Headline, chips and button label stop growing at 1.6x (past that one word no longer fits the card); the button label shrinks to fit.
- ~~**[P1]** The header at AX sizes: city pill "S…", brand line "Play loc…", "Registrieren" off the screen.~~ **Fixed** (`fix9-header-whole-words.jpg`, guest header en/de at default, AX large and the largest size; the header is shared by every tab): the wordmark is a logo and no longer scales; the tagline wraps by whole words, capped at 1.4x like a screen subtitle; the header's Sign up label is capped at 1.3x like its other controls (Button's new `maxFontSizeMultiplier`); the city name shrinks to fit (down to 75%) before it would cut.
- ~~**[P2]** After playing, the hero still leads.~~ **Fixed** (`fix12-played-ticket.jpg` light, dark, Halloween; `fix12-played-ticket-web.jpg`; app + web): once played, the cover steps aside for a compact ticket (my photo, the theme and time left, the question, the review status when pending, a tangerine "You played · See the world"); the campaign stays right under it (owner decision) and the world's photos are on the first screen. Web: a photo that fails every source is hidden instead of showing the browser's broken-image icon (`lib/thumbFallback.js`, every web photo).
- ~~**[P3]** The seasonal mosaic title "11 cities are haunted 🎃" puts an emoji in chrome.~~ **Fixed** (`fix11-halloween-title.jpg`; 19 locales, every plural form, app + web). The card's pumpkin badge stays (decoration, not copy). Still with an emoji, outside Today's title: "Haunt your city 👻", "{{city}} is haunting the board! 👻", the map's "🎃 Halloween" label.
- ~~**[P3]** The photo fallback tint reads muddy on dark and Halloween grounds.~~ **Fixed** (`fix10-fallback-dark.jpg`, light, dark, Halloween; app + web): the flag sits in a stamp ring in the theme's color; light keeps the tint, dark grounds (dark, Halloween) use the plain surface.

## Run 3 (2026-11-29): 30/40, Good

Fresh captures at `cf73f23a0`, before and after playing, light and dark. All ten heuristics at 3.

**Working:** the two hero states (the cover invites, the compact played ticket steps aside); holding up with few people (piles, stamp fallbacks, faded missed days); whole words in German and at the largest text sizes, every palette.

**Priority issues:** [P2] a finished contest kept the slot under the hero; [P2] after playing, my photo's likes and comments weren't visible and my city's card led with someone else's photo; [P3] each pile showed its position twice. Minor: "Swipe to travel" until the first swipe ever; small "See all" / "All past challenges" targets.

### Decisions (owner, 2026-11-29)

- An ended contest moves below the world's photos, then leaves Today (the server stops sending it 7 days after its end).
- The played ticket shows my likes and comments; they are tappable and open my photo with its comments.
- My photo leads my city's pile for me only; other viewers still see the most liked photo first.
- No "#" notation anywhere.
- Today is done: no more critique on this screen unless asked.

### Results

One commit per fix, before/after in `docs/design-critique/today/`.

| # | Fix | Commit | Capture |
|---|-----|--------|---------|
| 1 | Ended contest below the world's photos (app + web) | 394198281 | `run3-fix1-ended-contest.jpg` |
| 2 | Played ticket: my likes + comments, a 44 pt row to my photo with its comments (app + web) | 5909372d8 | `run3-fix2-played-counts.jpg` |
| 3 | My photo leads my city's pile, "You", for me only (app + web) | 4b5eb86b0 | `run3-fix3-my-photo-first.jpg` |
| 4 | One position indicator: dots stay, the pill shows players (app + web) | a2281b615 | `run3-fix4-one-indicator.jpg` |
| 5 | "Swipe to travel" on 3 visits only (app + web) | 1b391121f | `run3-fix5-swipe-hint-cap.jpg` |
| 6 | "See all" and "All past challenges" 44 pt targets (app + web) | 80fb64fd0 | `run3-fix6-44pt-links.jpg` |

Found on the way (local data only, no code change): the comments API takes 16-hex photo ids, so a few local demo photos (`qae4…`) and test ids answer 404; local `sip.jpg` is missing from the photo server.
