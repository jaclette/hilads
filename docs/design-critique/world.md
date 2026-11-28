# Critique: World screen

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
