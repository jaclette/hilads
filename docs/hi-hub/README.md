# Hi: one place for conversations and people (2026-11-30)

The header icon on every tab opens **Hi**, with two views: **Chats** and **People**. Its address is `/chats`, in the app and on the web. It isn't `/hi` because that is the Hindi language prefix: both the app's link handler and the web strip it.
- Mockup: `docs/mockups/hilads_hi_hub_mockup.html`
- Audit of what existed before: `audit.md`
- Screenshots: `shots/phase1` to `shots/phase4`

## The icon (one source of truth: `backend/api/src/Hi.php`, `GET /api/v1/hi/counts`)

The **number** counts conversations waiting for me, not messages:
- private chats with unread messages;
- plans I joined with unread messages;
- the city chat, then World, when someone mentioned me or replied to me since my last visit.

The **dot** means new messages in the city or World chat since my last visit. Channel messages never add to the number.

**Nothing** shows when everything is read.

**Opening a conversation clears its part.** Each chat has its own read position:
- private chats: `conversation_participants.last_read_at`;
- plans: `event_participants.last_read_at`, now also written by the app and for guests;
- city and World: `channel_read_positions`, now written while the chat is on screen (on open and on leave), on both app and web.

**A muted chat never counts** (`chat_mutes`).

**Option 1 is in use** (the bubble with "Hi"). Options 2 and 3 can be built for comparison with `EXPO_PUBLIC_HI_ICON=2|3` (app) or `VITE_HI_ICON=2|3` (web).

## Endpoints (new)

| Endpoint | What |
|---|---|
| `GET /api/v1/hi/counts?cityId=&guestId=` | the icon: `{count, dot, dms, plans, city, world, muted}` |
| `GET /api/v1/hi?cityId=&guestId=` | the Chats view in one call: `people`, `channels`, `plans`, `nearby`, `dms`, `waves` |
| `POST /api/v1/hi/mute {target, muted, guestId?}` | mute or unmute one chat. Targets: `city_<n>`, `world`, `event:<channelId>`, `dm:<conversationId>` |
| `GET /api/v1/hi/mutes?guestId=` | my muted chats with their names (notification settings) |
| `POST /api/v1/events/{id}/mark-read` | now also for guests, with `{guestId}` |

**Migration:** `chat_mutes` (`php migrate.php`).

## Redirected links (old addresses keep working, new and older app versions)

The server's push links are unchanged, so older app versions keep working with them. The new app and the web map the old addresses to the new places:

| Old address / push | Now opens |
|---|---|
| app `/messages` (header icon before, `dm_message` push fallback) | Hi › Chats, `/chats` (`app/messages.tsx` redirect) |
| app `/members?scope=city\|world` | Hi › People, same scope (`app/members/index.tsx` redirect) |
| app `/members/cities` → pick a city | Hi › People › World, filtered to that city |
| app chat header members line | Hi › People, scoped to that channel |
| app `dm/[id]` back with nothing under it | Hi |
| web `/conversations` (deep link, push click via the service worker, in-app inbox `dm_message`) | Hi › Chats |
| web `/chats?view=people&scope=world` (`/chats` alone: Chats; not `/hi`, the Hindi prefix) | Hi › People › World (new address) |
| web chat header members line | Hi › People, scoped to that channel |
| web private chat back | Hi › Chats |
| pushes `dm_message` (with conversation), `event_message`, `event_join`, `new_event`, `mention`, `channel_message`, `city_join`, `city_here`, `world_arrival` | unchanged destinations (the chat itself) |

## Guests

**What they can do:**
- They keep the icon (with the dot) and the Hi screen.
- They read and write in the city and World chats with their guest name. Hi shows "You're chatting as … · guest".

**What asks them to sign up** ("Create my account", or the sign-up sheet), then brings them back:
- private messages: the card in Hi;
- Waves: the existing gate;
- joining a plan: new reason `join_plan`, on the plan screen, in the city chat's next-plan row and in Hi's "Plans near you".

**Protections on guest posts.** These are unchanged; the table lists what exists:

| Chat | Protections |
|---|---|
| City | bot check, ban (guest id or IP), `ModerationService::check`, 30 s duplicate guard, 60 messages / 5 min per IP and channel, no `@here` |
| World | bot check, 60 / 5 min per guest, ban, moderation |
| Plan chat | **only a rate limit (45 / 5 min): no ban or moderation check** (left as it was; worth adding) |
| Report | `POST /messages/{id}/report`, auto-hide at 3 open reports |
| Block | `POST /blocks`, guest id accepted |

## Mute

**Where to mute:**
- the city and World chat headers (bell button);
- the plan chat header;
- the private chat's menu.

**What a muted chat does:**
- it never lights the icon;
- it sends no notification row and no push. `NotificationRepository::createUnchecked` checks `Hi::isMutedForUser` for `dm_message`, `event_message`, `channel_message`, `city_here`, and `mention` in that chat.

**Settings:** Notification settings › Muted chats lists them, each with Unmute.

## Analytics added (to compare before / after removing the Today banner)

**App (`track`) and web (`track`, with `platform: 'web'`):**
- Opening Hi:
  - `hi_opened {view, unread, dot, member}`
  - `hi_view {view}`
  - `hi_search {length}`
  - `hi_compose`
  - `hi_people_scope {scope}`
- Chats opened from Hi:
  - `hi_city_opened {source, unread, mentions}`
  - `hi_world_opened`
- Plans, profiles, guests and mutes:
  - `plan_join {source}`
  - `profile_from_people {source}`
  - `hi_signup_card {reason}`
  - `chat_muted {kind, muted}`
- `plan_opened`, `dm_opened` (existing) now carry `source: 'hi'`.

**Server (`AnalyticsService::defer`):** `sent_message` now also for World (`channel_type: 'world'`) and plan chats (`channel_type: 'plan'`). City sends already had it.

**Existing events for the comparison:**
- city chat opens: `city_chat_opened` (Today banner, gone) → `hi_city_opened`
- `world_channel_viewed`
- `sent_message` by `channel_type`
- server `joined_event`
- `wave_sent` / `wave_returned`
- `viewed_profile`, and `profile_from_people` for visits that come from People

## Verified (local stack, 2026-11-30)

**Before / after captures:** `phase1-*.jpg` to `phase5-verify.jpg`. The raw shots in `shots/` are not committed.

**Member with unread of each kind:** one private chat, one plan with 4 messages, two mentions in the city, World chatter. The icon shows **3** plus the dot.
- Opening a private chat, the plan or the city clears its part (the counts come back from the server).
- Muting World and the plan makes the plan stop counting (3 → 2); World's dot goes, and both rows show the bell-off mark.

**New member:** no chats, plans or waves.
- Plans near you, with Join.
- "No messages yet", with people here now to wave at.

**Guest:**
- icon with the dot on every tab;
- Hi with "You're chatting as … · guest", the channels, Plans near you, and "Create my account" instead of private messages;
- People.

**A city with nobody online:**
- the people row shows only "N new";
- the channels show "0 here now";
- Chats says when someone waves it shows up here.

**Header on every tab** (Today, World, Map, Passport, the Trip tab when a campaign runs): members light and dark, guests.

**Small phone, German, ~200 % text (iPhone SE):**
- Fixed in this pass: Hi's buttons, the people line, the plan rows, the mention and count badges, the member tags and Wave pills.
- Still shortened with "…" at that size: long handles, and a newcomer's Welcome pill in Just landed.
- Already like this before Hi: Today's "This week" header ("Mor…") and the Map search hint (shorter for guests now that the icon is there).

**Web:** member (Chats, People city and World, the header) and guest (Chats light and dark, People), at 390 px wide.

**Tests:** backend 410 tests, all pass except `ContestTest::testFallbackPrizeAndTabDefaults`, which already failed before Hi (a prize button label). App type check: 0 errors. Web build passes.

## Not verified

- **Android:** the release build compiles, but the emulator's old Hilads install couldn't be updated (out of storage; fixing it means uninstalling the old app and its local data). Not run on Android.
- **Web back from a channel:** on the web, opening a channel from Hi closes Hi. The app returns to Hi with back; the web doesn't.
- **Real pushes** to a muted chat on a device: only the server rule and its unit test were checked.
- **Live analytics:** the events weren't checked in PostHog.
