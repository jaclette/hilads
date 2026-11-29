# Critique: Trip tab (campaign)

> **Status: done (2026-11-29).** Two runs: **27 → 30/40** (Acceptable → Good). No more critique on Trip unless the owner asks. Production still needs the owner's fallback prize (Admin › Launch Season) and a Render deploy (`fallbackSet`, tab label from the name, push title).

- **Target:** `apps/mobile/app/(tabs)/trip.tsx` (Overview, Ranking, Friends, Rules), `features/contest/*`, `app/contest-prize.tsx`, `app/invite.tsx`
- **Date:** 2026-11-29
- **Method:** design review only (detector not applicable, native platform), `/impeccable critique`. No code changed.
- **Evidence:**
  - Source and every English Trip string (German for this tab).
  - Server rules (`Contest.php`): regular points without the perfect-week bonus; a friend counts on their first approved photo; review, demo and tester accounts never count.
  - Simulator captures: before the start, during the race, final week and ended. Signed in: in the race (4th of 5, tied for 3rd), joined at 0 points, not joined. Guest: every phase plus Ranking, Friends, the prize and "Grab my seat". Dark: the member set. Small phone: iPhone SE, English.
  - Local data staged on the real season, 5 players at 10 to 40 points.
- **Not covered:**
  - German at 200% on the small phone: the settings didn't take, then the local database went read-only (disk full). That row is from the code.
  - Member, before the start, Overview: the app showed the home screen twice; possible crash, **to verify**.
  - Guest in dark mode: stayed light, **to verify**.
- **Score:** 27/40, Acceptable (first run)

**Decisions not reopened:** the temporary Trip tab in the center; the prize photo header with "See the prize"; the boarding-pass ticket for guests with "Grab my seat"; the two-card rules ("Play and win" + yellow "Bonus: bring your friends"); medals instead of "#1"; regular Hilads points; the white CTA on photos; no fabricated activity.

## Design Health Score

| # | Heuristic | Score | Key issue |
|---|-----------|-------|-----------|
| 1 | Visibility of System Status | 3 | Timeline ("Now · day 9 of 15"), countdown chip, "You're 4th · 1 pt behind 3rd place" |
| 2 | Match System / Real World | 2 | The boarding pass gives a "seat" at join time; the rules give a seat after 10 approved photos |
| 3 | User Control and Freedom | 3 | Tap or swipe between sections; deep links land on the right one |
| 4 | Consistency and Standards | 2 | Five names for the campaign; "season" means two things; "per month" vs "per season"; two invite screens |
| 5 | Error Prevention | 3 | Guests to sign-up first; joining is an explicit step |
| 6 | Recognition Rather Than Recall | 3 | Rules complete, but a guest's Overview never says how you win |
| 7 | Flexibility and Efficiency | 3 | |
| 8 | Aesthetic and Minimalist Design | 3 | Strong, specific visuals; emoji in chrome |
| 9 | Error Recovery | 2 | Prize error without retry; possible crash before the start |
| 10 | Help and Documentation | 3 | Thorough Rules, official rules linked |
| **Total** | | **27/40** | **Acceptable** |

## Clarity in 5 seconds

| | What do I win | How | By when | What do I do now |
|---|---|---|---|---|
| Guest | Yes: hero, prize button | **No**: only Rules says how | Yes: timeline, countdown | Yes: "Grab my seat" |
| Member | Yes | Partly: "You're 4th · 20 pts · Level with 3rd place: likes decide" | Yes | Yes: "Play today's challenge" / "Invite a friend" |

Nobody learns the condition (500 players) in 5 seconds.

## Overview

- **Works:** hero, three-step timeline with "Now", boarding pass, one primary action. The status card is honest and exact ("Final week · live · You're 4th · 7 pts · 1 pt behind 3rd place · Including your +7 head start").
- **Boarding row in every phase:** "Be among the first to board" + Invite in the final week (3 days left, 0 of 500) and **after the race has ended**.
- **"Seat" means two things:**
  - A member's pass shows "SEAT 8" at join time (join order) next to "Photos 0/10".
  - Rules show "0 of 500 seats taken" and "a seat with 10 approved photos".
  - A guest sees "SEAT 9", the next free one.
- **Contradiction:** a joined member holds a seat on the pass, yet is told "Be among the first to board".
- **How to win:** no line for a guest ("For the winner of the final week" names who, not how).
- **Emoji in chrome:**
  - in the code: "✈️" appended to the hero title (`trip.tsx:219`), "🎟️ Grab my seat", "🔔 Remind me when it starts", "You? 👀";
  - from the back office: "See the prize 🎁".
- **Mid-word cut:** the collapsed header reads "Win a week in Vie…" (`trip.tsx:170`, one line), in English at default size.

## Ranking

- **Works:** podium + list, "Your place" pinned; final week: "Live", per-player head starts, a clear note. The numbers match the Overview.
- **Before the start:** only the final-week note showed; the "The race starts Dec 1" card wasn't visible (maybe still loading, "…"). To verify.
- **Low data:** 5 players read well; 0 players: "Nobody has scored yet. Play today's challenge to be first."
- **Points differ from World:** "pts" shows different totals. Trip excludes the perfect-week bonus and counts from the join day; World › Players › This season counts everything. Only Rules note 3 explains it.

## Friends

- **Works:** three steps, 5 slots with "+50" on the last, empty state, guest lock card.
- **Cap "this month"** while the race runs Nov 20 to Dec 11: the cap resets Dec 1 mid-race, unannounced.
- **Terse status:** "Played · not counted" without a reason (Passport: "Played · no points (same phone or season limit)").
- **Weaker tracking than Passport:** Trip › Friends shows a friends list and opens the system share sheet. Passport › Bring your crew has a card, WhatsApp / Zalo / Messenger / Copy, "Your link was opened N times this season" and reasons.
- **Ordinal:** "Your {{size}}th friend this month" hard-codes "th" ("1th", "2th", "3th" for a cap of 1 to 3).

## Rules

- **Works:** the two cards, Final week, The prize, the players' goal ("0 of 500 players on board so far"), Who can play, Full official rules; the itinerary labelled as a sample.
- **Condition buried:** "How to win" step 3: "Finish first in the final week and win the trip." The goal and fallback come four cards lower.
- **Vague fallback:** "Not full by Dec 11? The winner still wins a prize to be announced." (local data; check production).
- **Emoji lists** in the notes (✅ 📅 🔥) and cards (📸 🎯 👑 🎁 🤝 🎉).

## Prize details screen

- **Works:** "Seven days, return flights included", a big final-week countdown, "Final week Dec 5 / Last day Dec 11", the itinerary; one tangerine action ("Join the Launch Trip" / "You're in · See your score").
- **Unconditional headline:** "🏆 The winner of the final week wins the trip ✈️"; the condition only appears in "Dates and conditions", lower down.
- **Internal name shown:** "Real check" kicker (and "REAL CHECK" on the hero tag): the admin name locally; check production.
- **Error state:** "Couldn't load the Launch Trip." without a retry button.

## Invite and share flow

- **Guest:** Friends → "Create your account to invite friends" → sign-up gate ("Sign up to join the Launch Trip"). Overview's "Invite" shares the campaign without a code.
- **Member:** three different shares.
  - Overview › Invite: the boarding card, with your code.
  - Friends › Share my invite link: system share sheet.
  - Passport › Bring your crew: the full screen.
- **Is tracking visible?** Only in Passport (link opens, statuses with reasons). Trip shows friends after they sign up, nothing before.

## Consistency with Today and World

- **Names:** "Launch Trip" (sign-up, prize button), "Trip" (tab), the season's name ("REAL CHECK", hero tag), "LAUNCH SEASON" (Today's web card).
- **"Season":** World's monthly scoring season ("This season", "Pre-season"), Passport's friends cap ("This season 0/5"), and the campaign.
- **Same "pts", different totals** (World vs Trip).
- **Today's points popup:** "1 pts to pass @qa_viewer" (should be "1 pt").

## Honesty of claims

| Claim | Where | Verdict |
|---|---|---|
| "Win a week in Vietnam" / "The winner of the final week wins the trip" | Hero, prize, Rules step 3 | Misleading by omission: the trip needs 500 players × 10 approved photos by the end; with today's audience the likely outcome is the fallback, which is only in small print. |
| Fallback "a prize to be announced" | Rules, Boarding sheet | Vague (local value): the realistic prize isn't stated. |
| "0 of 500 players on board" vs a hidden count below 20 | Rules and Prize show it; Overview hides it | Inconsistent; nothing fabricated. |
| "SEAT 8" with "0 / 500 seats taken" | Boarding pass | Confusing: two meanings of a seat. |
| "+10 per friend, up to 5 a month" | Friends, Rules, Passport | True (Contest.php); "month" vs "season" wording. |
| Dates (Dec 5, Dec 11, Dec 12), head start (+10 to +1) | All pages | Consistent. |
| Players count, ranking, "You're 4th" | Overview, Ranking | Real and consistent; review and demo accounts excluded server-side. |

## Small phone, German, 200%

- **iPhone SE, English:** the hero takes about a third of the screen; the pass and "Grab my seat" fit on the first screen.
- **German at 200%:** not captured. At risk from the code: hero title and subtitle (2 lines), collapsed header (1 line, already cut in English), phase dates (1 line), friend status (1 line). The boarding pass caps text at 1.2× and shrinks to fit, so it's safe.

## Prioritized list

1. **[P0]** The headline promises the trip unconditionally (hero, prize, Rules step 3); the 500-player goal and the vague fallback are in small print. (`/impeccable clarify`)
2. **[P1]** Make the fallback prize concrete; check production. (`/impeccable clarify`)
3. **[P1]** "Seat" means two things: the pass ("SEAT 8") vs "0/500 seats taken". (`/impeccable clarify`)
4. **[P1]** One name for the campaign; stop overloading "season". (`/impeccable clarify`)
5. **[P1]** Boarding row after the end and in the final days. (`/impeccable harden`)
6. **[P1]** Invite tracking and paths: Trip › Friends lacks link opens and reasons; three share actions; the monthly cap resets mid-race unannounced. (`/impeccable layout`)
7. **[P1, to verify]** Possible crash on Overview before the start (member). (`/impeccable harden`)
8. **[P2]** Guests aren't told how to win on Overview. (`/impeccable onboard`)
9. **[P2]** Same "pts", different totals from World. (`/impeccable clarify`)
10. **[P2]** Mid-word cuts: collapsed header; German at 200% risks. (`/impeccable adapt`)
11. **[P2]** Prize error without retry; Ranking before the start may show only "…". (`/impeccable harden`)
12. **[P3]** Emoji in chrome (✈️ 🎟️ 🔔 👀, rules lists, invite card). (`/impeccable clarify`)
13. **[P3]** Copy bugs: "1 pts" (points popup); "{{size}}th" hard-coded. (`/impeccable clarify`)

## Decisions (owner, 2026-11-29)

- **Prize claim:** say the condition up front. Keep the photo header; one line under the title on Overview and the prize screen ("The trip unlocks at 500 players, otherwise [fallback prize]"), and Rules step 3 says the same.
- **Fallback prize:** name it everywhere. The exact production prize comes from the owner (Admin › Launch Season); every "a prize to be announced" becomes that prize.
- **Seat:** a seat is earned with 10 approved photos. Before that the pass shows the photo progress, no seat number; the number appears once earned (matches Rules and the 500 counter).
- **Also in scope:**
  - one campaign name (and "season" no longer used for the campaign);
  - a phase-aware boarding row (hidden after the end and in the final days);
  - Trip › Friends on par with Passport's invite screen (link opens, status reasons, one share path, the monthly cap resetting on the 1st said plainly);
  - the crash check plus the small fixes: prize retry, a how-to-win line for guests, a "pts" note vs World, the mid-word header cut, emoji in chrome, "1 pts" and "{{size}}th".

## Plan

One commit per fix, before/after in light and dark (and guest / member where they differ).

1. Prize condition up front: Overview subtitle, prize screen, Rules step 3 (`/impeccable clarify`)
2. Fallback prize by name, once the owner gives the production prize (`/impeccable clarify`)
3. Seat = earned: pass shows "x / 10 photos" until earned (`/impeccable clarify`)
4. One campaign name across tab, hero tag, sign-up, prize, Today card; no "season" for the campaign (`/impeccable clarify`)
5. Phase-aware boarding row (`/impeccable harden`)
6. Trip › Friends = Passport invite (`/impeccable layout`)
7. Crash check (member, before the start) and fix if real (`/impeccable harden`)
8. Small fixes: prize retry, how-to-win line for guests, "pts" note, header cut, emoji in chrome, "1 pts", "{{size}}th" (`/impeccable polish`)
9. Re-critique, compare with 27/40

## Results (2026-11-29)

One commit per fix, before/after (light and dark; guest and German where they differ) in `docs/design-critique/trip/`.

| # | Fix | Commit | Capture |
|---|-----|--------|---------|
| 1 | The condition up front: hero, prize screen, Rules step 3, How to win (app + web) | 475559989 | `fix1-condition.jpg` |
| 2 | The fallback prize only once Admin has set it; the placeholder is never promised (API `fallbackSet`, app + web) | 05332b2fd | `fix2-fallback.jpg` |
| 3 | A seat is earned with 10 photos: lock and "at 10 photos" until then, the number once earned (app + web) | 61a8fb366 | `fix3-seat-earned.jpg` |
| 4 | One campaign name, the season's Name: join, sign-up, prize, share lines, boarding sheet, the race-started push; tab = the name when 12 characters or fewer, else "Trip" (server); "race" instead of "season" (app + web + API) | 7c4807c03 | `fix4-one-name.jpg` |
| 5 | Boarding row hidden after the end and in the final week while the goal isn't reached (app + web) | e42457a54 | `fix5-boarding-final-week.jpg`, `fix5-boarding-ended-after.jpg` |
| 6 | Trip › Friends: the invite screen as the one share path (app), link opens, statuses with reasons, "The count starts over on the 1st of every month." (app + web) | 22ae44319 | `fix6-friends.jpg` |
| 7 | Crash check: does not reproduce (joined and not joined, light and dark); no code change | 58843c132 | `fix7-before-start-joined.jpg`, `fix7-before-start-not-joined.jpg` |
| 8 | Small fixes: prize retry, guest how-to-win line, points note vs World, no emoji in chrome, "1 pt", ordinal, collapsed header, German at 200% (app + web + API) | 7e95acf2f | `fix8-small-fixes-overview.jpg`, `fix8-small-fixes-ranking-friends.jpg`, `fix8-german-200.jpg`, `fix8-guest.jpg` |

Checked on the web too (local, French, signed in): tab "Real check" (local season name), hero and prize button without emoji, locked seat "à 10 photos", the points note under Ranking, Friends with link opens, reasons and the reset line.

Found on the way:
- The tab label "Trip" came from the server's default (`Contest::tab`), so the name rule lives in the API; Admin's hint says so.
- The crash in run 1 was most likely the capture script relaunching the app; no crash report in any state.
- Guest in dark mode: light by design (the app's default theme is light; dark only when chosen). Not a bug.
- German at 200% on the iPhone SE broke words mid-word and pushed the hero text under the status bar; fixed with text-size caps (hero 1.3, countdown 1.2, timeline 1.3, steps 1.4, prize screen 1.4).

## Run 2 (2026-11-29): 30/40, Good

| # | Heuristic | Run 1 | Run 2 | Why |
|---|-----------|-------|-------|-----|
| 1 | Visibility of System Status | 3 | 3 | Timeline, countdown, rank card; the boarding row now follows the phase |
| 2 | Match System / Real World | 2 | 3 | One meaning of a seat (earned with 10 photos, as Rules and the counter) |
| 3 | User Control and Freedom | 3 | 3 | |
| 4 | Consistency and Standards | 2 | 3 | One campaign name; "race", not "season"; one invite path; no emoji in chrome |
| 5 | Error Prevention | 3 | 3 | |
| 6 | Recognition Rather Than Recall | 3 | 3 | Guests are told how to win on Overview |
| 7 | Flexibility and Efficiency | 3 | 3 | |
| 8 | Aesthetic and Minimalist Design | 3 | 3 | |
| 9 | Error Recovery | 2 | 3 | Prize retry; no crash; whole words at 200% |
| 10 | Help and Documentation | 3 | 3 | Points note vs World where the totals are seen |
| **Total** | | **27** | **30/40** | **Good** |

Clarity in 5 seconds: the condition (500 players) is now under the headline for everyone; guests read how to win on Overview.

Remaining, all P3 or owner actions:
- **Owner:** set the fallback prize in Admin › Launch Season; until then the line says only "The trip unlocks at 500 players." Deploy the API (Render) for `fallbackSet`, the tab label from the name and the push title; then an OTA and a web deploy.
- The prize screen keeps "🏆" before the win line and "✈️" at its end, and the share texts keep "✈️" (content, not chrome).
- At 200% the hero is full (title, two lines of subtitle and condition, button); the podium handles shorten with "…".
- The web's Trip › Friends keeps its own share button (the web's invite screen sits in the Passport drawer).
