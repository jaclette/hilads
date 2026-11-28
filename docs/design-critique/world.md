# Critique: World screen

> **Status: done (2026-11-29).** Two runs: **27 → 30/40** (Acceptable → Good). No more critique on World unless the owner asks.

- **Target:** `apps/mobile/app/(tabs)/ranks.tsx` (the World tab: Photos, Players, Cities; `features/ranks/parts.tsx`), web parity in `apps/web`
- **Date:** 2026-11-29
- **Method:** design review only (detector not applicable, native platform), `/impeccable critique`
- **Evidence:** source read; iPhone 17 Pro simulator, light and dark; Photos/Today, Players/This season, Cities/Today, top and scrolled; local demo data (review account, not played today)
- **Score:** 27/40, Acceptable (first run)

## Design Health Score

| # | Heuristic | Score | Key issue |
|---|-----------|-------|-----------|
| 1 | Visibility of System Status | 3 | Time left to vote, pre-season line and the "You" bar say where things stand |
| 2 | Match System / Real World | 3 | Podiums, crowns, medals and a city race read as a game |
| 3 | User Control and Freedom | 3 | Free movement between view, period and scope; deep links keep state |
| 4 | Consistency and Standards | 2 | Emoji in chrome (🙋 🏁 🌍); photos skip the shared `Photo`; race bars in Drinks yellow (reads as gold) |
| 5 | Error Prevention | 3 | Empty podium places lead to the camera or Today; guests go to sign-up first |
| 6 | Recognition Rather Than Recall | 3 | Icon labels on the switcher; "?" opens How it works |
| 7 | Flexibility and Efficiency | 3 | Periods, scope and deep links |
| 8 | Aesthetic and Minimalist Design | 2 | Four rows of controls before the podium; three badges on every Players row |
| 9 | Error Recovery | 2 | A missing photo leaves an empty tile on the podium and in the list |
| 10 | Help and Documentation | 3 | How it works one tap away |
| **Total** | | **27/40** | **Acceptable** |

## Verdict

The podium with real photos and a crown, and the city race with flags and my city in tangerine, are Hilads' own: "your city vs the world" as a leaderboard. The generic part is the dashboard filter stack on top, which pushes that payoff down the first screen.

## Priority issues

1. **[P1]** World photos are plain `Image` with the thumbnail only (`ranks.tsx:253, 279, 347, 393, 460`): no thumbnail → proxy → full retry, no fallback; empty 2nd place on the podium and empty list rows.
2. **[P2]** Four control rows (switcher, periods, scope toggle + "?", time-left line), about 170 pt, before the podium.
3. **[P2]** Every Players row repeats "new" + "Local" + points.
4. **[P3]** Emoji in chrome: the You bar (🙋), "leads the race!" (🏁), the rivals hint (🌍).
5. **[P3]** Race bars hard-coded to `themeColor('sip')`: reads as medal gold, ignores the day's theme.

Minor: the floating "You" bar covers the last visible row; the dark silver podium block reads as blue; "Pre-season" and "pts" unexplained for first-timers.

## Decisions (owner, 2026-11-29)

- Controls on **two rows**: switcher, periods; the World / my-city toggle and "?" join the time-left line.
- Players rows: **points + "Traveler" only** ("Local" is the default and goes); "new" hides when most of the list is new.
- **World stays the default** at launch (the session keeps my choice).
- In scope too: photo fallback, emoji out of chrome, race bars in the day's color, list bottom padding under the "You" bar, the dark silver, a short line for first-timers on "Pre-season" and "pts".
- One commit per fix with before/after (light and dark); one re-critique at the end, compared with this one; then World is done.

## Plan

1. Photo fallback (`/impeccable harden`)
2. Controls on two rows (`/impeccable layout`)
3. Players badges (`/impeccable distill`)
4. Emoji out of chrome, 19 locales (`/impeccable clarify`)
5. Race bars in the day's color (`/impeccable polish`)
6. List padding under the "You" bar (`/impeccable layout`)
7. Dark silver (`/impeccable polish`)
8. First-timer line for "Pre-season" and "pts" (`/impeccable onboard`)
9. Re-critique, compare, World done

## Results (2026-11-29)

One commit per fix, before/after (light and dark) in `docs/design-critique/world/`.

| # | Fix | Commit | Capture |
|---|-----|--------|---------|
| 1 | Every World photo through the shared Photo retry, over its city's flag (app + web) | c9cd07b39 | `fix1-photo-fallback.jpg` |
| 2 | Scope toggle, info line and "?" on one row; the info wraps by whole words (app + web) | 6fffa38dc | `fix2-controls.jpg` |
| 3 | Players rows: name, city, points; "Traveler" only; no "new" when most are new (app + web) | 34ffd3a8b | `fix3-player-rows.jpg` |
| 3b | The same "new" rule on Cities (app + web) | 5954ea94c | `fix3b-city-rows.jpg` |
| 4 | No emoji in World chrome, 19 locales; globe and flash icons (app + web) | 1f9c982fe | `fix4-no-emoji.jpg` |
| 5 | Race bars: today's theme color, neutral for the week / all time, mine tangerine (app + web) | df852a0e3 | `fix5-race-bars.jpg` |
| 6 | Lists end with room for the floating You bar (app; the web bar is sticky) | 01023f269 | `fix6-list-padding.jpg` |
| 7 | Dark medal silver `#BCC3CB`, recorded in DESIGN.md (app + web) | 0e55faef2 | `fix7-dark-silver.jpg` |
| 8 | First-timer line on Players (points, Pre-season), to How it works; 19 locales (app + web) | c0926d48c | `fix8-points-hint.jpg` |

Checked on the web too (local, in the browser): flag fallback, globe toggle, merged row, no emoji in the You bar.

Correction on the way: the first draft of the points line said "vote"; scoring v2 gives votes no points, so it says "play the Daily Challenge and make the top 3".

## Run 2 (2026-11-29): 30/40, Good

Consistency, aesthetic and error recovery up from 2 to 3 (`run2-final.jpg`). Remaining, all P3: the Cities "?" alone on its own row; the first-timer line pushes the Players podium ~46 pt down until the player has points (accepted); the French ordinal "pour la 1er place" (should be "1re"), pre-existing in the ordinal formatter.
