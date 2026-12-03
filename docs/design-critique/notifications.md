# Notifications critique

First run: 2026-12-03, 25/40. Screens in notifications/screens.

Method: design review only (detector not applicable, native platform)

Target: the notifications inbox (apps/mobile/app/notifications.tsx, src/features/notifications/InboxRow.tsx, categories.ts, PushOffBanner.tsx). iOS simulator, local data: qa_rich with a seeded inbox modelled on production's last 14 days (likes, a comment, a friend landing, arrivals, the daily result, a rank-up, a mention, a wave, a friend request, a plan join, a perfect week, a photo mention, plus qa_rich's own referral rows and Launch Season row). Light + dark (large phone), small phone at extra-large text. Not covered: Android, web, Halloween, a guest, the preferences screen.

| # | Heuristic | Score | Key Issue |
|---|-----------|-------|-----------|
| 1 | Visibility of System Status | 2 | "Mark all read" and the chip counts come from a separate counts call: in one run they never appeared while 18 rows were unread |
| 2 | Match System / Real World | 3 | Natural sentences; "Local Pass of !", a system sentence shown in quote marks, "Ho Chi Minh City" next to "Saigon" |
| 3 | User Control and Freedom | 3 | Read / unread / delete by swipe, filters, mark all read |
| 4 | Consistency and Standards | 2 | Selected chips in five category colours (pink, blue, indigo…), not peach; emoji in chrome |
| 5 | Error Prevention | 2 | Swipe left deletes at once, no undo |
| 6 | Recognition Rather Than Recall | 3 | Labelled chips and sections; the swipe actions are invisible |
| 7 | Flexibility and Efficiency | 3 | Filters, mark all read, settings one tap away |
| 8 | Aesthetic and Minimalist Design | 2 | Five tints for "unread", emoji stacks, a wall of identical referral rows |
| 9 | Error Recovery | 2 | A failed load shows the "all quiet" empty state, no retry |
| 10 | Help and Documentation | 3 | Empty state per filter |
| Total | | 25/40 | Acceptable |

## Priority Issues
- [P1] Every Local Pass notification reads "Local Pass of !": the server writes cityId only (DailyNotify::onLocalPass), the row reads data.cityName. The best game moment in the inbox is a broken sentence. Fix: write cityName (and read it from cityId as a fallback). (/impeccable harden)
- [P1] Colour carries no meaning: an unread row is tinted in its category colour (beige, pink, teal, purple), its dot and time too, and a selected chip turns pink / blue / indigo. Five colours say "unread"; the One Peach rule (selected = peach) is broken; dark mode gets maroon and teal bands. Fix: one unread look (peach tint + peach dot, time in ink), selected chip peach; the category only in the small corner icon. (/impeccable quieter)
- [P1] Emoji everywhere: chips (💬 🏆 📅 👋 ✨), 11 pt emoji corner badges nobody can read, emoji instead of an avatar on game rows (📈 🎟️ 🔥 🎉 🏆), and a second emoji leading the sentence ("🏆 Yesterday's results", "💬 Léo commented", "👋 Elif mentioned", "▲ You climbed"). Against the icons-not-emoji decision. Fix: Ionicons in chips, badges and game circles; drop the leading emoji from row text. (/impeccable polish)
- [P2] The referral wall: "LSFEGKG joined Hilads with your link 🎉 Their first photo = +10 for you" six times in a row (not grouped). Fix: group daily_friend_signed_up like likes ("Lan and 5 others joined with your link · +60"). (/impeccable distill)
- [P2] Fragile states: "Mark all read" and the chip counts depend on the counts call (absent in one run with 18 unread rows); swipe-left deletes with no undo; a network error shows the playful empty state. Fix: unread state from the list too, an Undo toast, an error row with Retry. (/impeccable harden)

## Persona Red Flags
- Minh (a Saigon daily player checking after lunch who liked his photo): finds it at the top, good; then five colours, emoji in every row, and further down a wall of referral rows with random handles.
- Jordan (first visit): doesn't know rows swipe; a sideways scroll on a row deletes it for good.
- Sam (extra-large text, small phone): the push-off banner with a full-size "Turn on" takes a quarter of the screen; 2½ chips visible.
- Casey (one hand): "Mark all read" is a small text link in the top-right corner.

## Minor
- The daily result's sentence is shown in quote marks like a comment ("“Yesterday your photo ranked 3rd…”").
- "Ho Chi Minh City" (result body, from the server) beside "Saigon" (rows built in the app).
- Admin alerts ("Daily Challenge: days to plan") land in the owner's Hilads inbox (owner only).
- The push-off banner uses the full primary button; a compact row would do.

## Questions
- What if unread were the only colour on this screen?
- Should game moments (result, Local Pass, perfect week) look like rewards rather than rows?

## Owner decisions (2026-12-03)

- Unread: one peach look (peach tint + peach dot, time in ink); selected chip peach; the category only in the small corner icon.
- Game rows: same row with a drawn icon (trophy, ticket, flame, arrow) instead of an emoji; no leading emoji in the sentence.
- Scope: all 5, one commit each, app + web, before/after.

## Fixes (2026-12-03, app + web, one commit each, before/after in notifications/fixN)

1. 4a53bde3e Local Pass row names its city (server writes cityName; the inbox fills it for older rows).
2. eb667f426 One unread look: peach ground + peach dot, time in ink; selected chip peach.
3. bc98075f9 Icons not emoji: chips, corner badges, game circles, empty state; no leading emoji in row sentences (stripLead). 05e332e5b: Hilads announcements show the logo in the app.
4. 27e09cb90 Friends who joined with your link grouped in one row (groupKey 'signups', friendSignedUpMany, 19 locales).
5. e50d7f8c1 Sturdier states: Mark all read from the list too, Undo bar after a delete (5 s), error view with Try again.

Not pushed. Left: the chip counts count raw rows, not grouped items (Game 8 for 4 rows); the preferences screen still uses emoji; the push banner copy keeps its 🏆.
