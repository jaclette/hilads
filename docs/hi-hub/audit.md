# Hi hub: audit (2026-11-30, HEAD b4db3f496)

M = apps/mobile, W = apps/web/src, B = backend/api.

## Entry points today

**City + World chat**: one screen, World is a scope (Segmented).
- Mobile: hidden tab `M/app/(tabs)/chat.tsx`. Reached from:
  - the Today banner `features/today/CityChatRow.tsx` (title = `common:subtitles.hi` "Say hi to your city. Join a plan.", mention badge);
  - `/city/[slug]`, share-to-city/world;
  - pushes `mention`, `channel_message`, `city_join`, `city_here`, `world_arrival`.
- Web: the chat is the default screen, `/city/:slug`. Today row in `TodayScreen.jsx:512` (title `tabs.chat`, no badge).

**Plan chats**:
- Mobile `/event/[id]` (aliases `/e`, `/p`, `/d`). Reached from HiRows, chat cards, Messages "Event Chats", Map, profile, `(tabs)/events`, pushes `event_message`, `event_join`, `new_event`.
- Web `handleSelectEvent`.
- The two lists differ: mobile uses `/users/me/events` (past included), web uses `/conversations.events` (active + today).

**Topics (Hi now)**: `/topic/[id]` (alias `/t`). In no Messages list; unread only through the bell.

**DMs**:
- List: mobile `/messages`, web ConversationsScreen `/conversations`.
- Thread: mobile `/dm/[id]` (`?conv=` from push), web DirectMessageScreen (no URL).

**Members**:
- Mobile `/members` + `/members/cities`, web MembersScreen (no URL).
- Only reached from the chat header member line.

**Passport**: no Messages / Notifications rows any more (web has dead `onOpen('messages'|'notifications')` branches).

**Push taps** (`NotificationHandler.tsx:252-471`, server link `NotificationCategory::deepLink`):

| Push | Opens |
|---|---|
| `dm_message` | `/dm/{conv}?conv=` |
| `event_*` | `/event/{id}` |
| `mention` | challenge / event / topic, else `/(tabs)/chat` (World scope if `channelId=world`) |
| `channel_message`, `city_join`, `city_here`, `world_arrival` | `/(tabs)/chat` |
| `wave*` | `/user/{actor}` |

Web SW routes only some paths: topic and challenge pushes do nothing there.

## Unread today

- **Mobile badge**: DMs with `has_unread` (`GET /conversations`) + plans with an in-memory WS count (`useEventChatNotifications`).
  - Plan counts are lost on restart and cleared when Messages gains focus.
  - Mobile never calls `POST /events/{id}/mark-read`.
  - `event/[id].tsx:216` subtracts plan counts from `unreadDMs` (bug).
  - Mentions are not included.
- **Web**: a dot only, from `GET /conversations/unread` fetched once after login. No live update.
- **City / World**: `channel_read_positions` via `GET /unread` + `POST /read`.
  - Mobile: Segmented badges.
  - Web: marks the city read at join, even on Today.
- **Bell**: `GET /notifications/counts`. Tab badge `chat` = mention + city_here. `topic_message` and `mention` are in the bell.

## Guests

| Place | Guest can | Protections |
|---|---|---|
| City chat | read + write | bot, ban (guest/IP), ModerationService, 30 s duplicate guard, 60 / 5 min, no @here |
| World chat | read + write | bot, 60 / 5 min, ban, moderation |
| Plan chat | read + write | **only a rate limit (45 / 5 min): no ban, no moderation, no participation needed** |
| Plan join | yes (guestId) | |
| Topics | no (members only) | a guest on a `/topic` link gets a silently failing "Request to join" |
| DMs, Waves | no (requireAuth) | |
| Members | view only (accounts listed only) | |

Report and block work for guests (`/messages/{id}/report` auto-hides at 3 reports, `/blocks` 30 / h).

## Members

Sections:
- newcomer line, World cities strip;
- Here now, Spotlight, Just landed (Welcome);
- Everyone, with filters all / new / here / locals / travelers / friends, search, paging.

Actions:
- Wave; a mutual wave suggests a DM;
- mobile long-press report / block (web has none).

Privacy:
- `Members::VISIBLE` (deleted, `show_in_members`, fake, demo, review, `hilads` account, banned guests out);
- blocks both ways;
- presence = "here now" (300 s), never last seen.

## Header

- Mobile:
  - `AppHeader` (Today, World): Messages for accounts; Bell or Sign up.
  - `HeaderInbox` (Map, Trip, Passport): **null for guests**.
  - The chat header has its own MessagesButton (guests gated).
- Web:
  - `renderAppHeader` shows Messages to guests (gated).
  - `renderInboxButtons` is accounts only.
  - Three different message icons.

## Mute

None per conversation or channel (only challenges have a per-item preference). Global prefs: `dm_push`, `event_message_push`, `channel_message_push` (default off), `mention_push`, `topic_reply_push`…

## Analytics

- Existing events:
  - `city_chat_opened`, `world_channel_viewed`, `event_opened`, `plan_opened`, `topic_opened`, `dm_opened`;
  - server `sent_message` (city only), web `message_sent`, mobile `dm_sent`;
  - server `joined_event`;
  - `wave_sent`, `wave_returned`;
  - `members_viewed`;
  - `viewed_profile`.
- Missing: mobile world, event and topic sends.

## Surprises

1. Plan unread differs mobile vs web; the mobile decrement bug.
2. The web dot never updates live.
3. Topics are in no conversation list.
4. Plan-chat POST has no ban or moderation check.
5. The guest Messages button is inconsistent across headers.
6. Dead code: `PeopleRow.tsx`, `(tabs)/here.tsx`, web `goToHereTab`, web Passport branches.
