// ── Identity ──────────────────────────────────────────────────────────────────

export interface GuestIdentity {
  guestId:   string;    // 32-hex PUBLIC id (shown to others); the key that proves it is in lib/guestKey
  nickname:  string;
  channelId?: string;   // persisted after first city join; used for auto-rejoin
  mode?:     ModeKey;   // Local / Exploring - chosen by guest, persisted locally
}

// ── City / Channel ────────────────────────────────────────────────────────────

export interface City {
  channelId:           string;
  name:                string;
  country:             string;
  timezone:            string;
  slug:                string;
  onlineCount?:        number;
  eventCount?:         number;
  topicCount?:         number;
  challengeCount?:     number;
  memberCount?:        number;
  messageCount?:       number;
  recentMessageCount?: number;
  liveScore?:          number;
  /** The GeoNames city (V5-01), when the server sent it. */
  geonameId?:          number | null;
}

// ── Events ────────────────────────────────────────────────────────────────────

export type EventType =
  | 'drinks' | 'party' | 'nightlife' | 'music' | 'live music'
  | 'culture' | 'art' | 'food' | 'coffee' | 'sport'
  | 'meetup' | 'other';

/** Lightweight attendee shape embedded in event lists for the card avatar row. */
export interface ParticipantPreview {
  id: string;
  displayName: string;
  thumbAvatarUrl: string | null;
}

export interface HiladsEvent {
  id: string;
  title: string;
  location?: string;
  venue?: string;
  venue_lat?: number | null;   // precise venue coords when known (else maps falls back to address text)
  venue_lng?: number | null;
  event_type: EventType;
  source_type: 'hilads' | 'ticketmaster';
  starts_at: number;    // unix timestamp
  ends_at?: number;
  expires_at: number;
  created_at?: number;  // unix timestamp - when the event row was inserted
  series_id?: string;
  recurrence_label?: string;
  recurrence_type?: 'daily' | 'weekly' | 'every_n_days' | null;
  recurrence_weekdays?: number[];
  recurrence_interval?: number | null;
  guest_id?: string;
  created_by?: string;
  host_nickname?: string | null;
  participant_count?: number;
  participants_preview?: ParticipantPreview[];
  is_participating?: boolean;
  is_past?: boolean;                    // event's end time has passed (profile "Past" pill)
  next_occurrence_date?: string | null; // recurring series: synthesized next date (YYYY-MM-DD)
  city_name?: string;
  city_channel_id?: string;
}

// ── Topics ────────────────────────────────────────────────────────────────────

export type TopicCategory = 'general' | 'tips' | 'food' | 'drinks' | 'help' | 'meetup';

export interface Topic {
  id:               string;
  city_id:          string;
  created_by:       string | null;
  guest_id:         string | null;
  title:            string;
  description:      string | null;
  category:         TopicCategory;
  message_count:    number;
  last_activity_at: number | null;  // unix timestamp
  active_now:       boolean;         // true if activity in last 30 min
  expires_at:       number;          // unix timestamp
  created_at:       number;          // unix timestamp
}

// ── Challenges (Défis) ────────────────────────────────────────────────────────
// Third primary entity alongside events + hangouts. Created in a city, accepted
// by other users, validated by the creator once complete. Persistent (no TTL).

export type ChallengeType     = 'food' | 'place' | 'culture' | 'help';
export type ChallengeAudience = 'locals' | 'explorers';
export type ChallengeStatus   = 'open' | 'validated';
export type ChallengeAcceptancePhase = 'pending' | 'accepted' | 'scheduled' | 'debrief' | 'approved' | 'rejected' | 'proof_submitted'
  // Group model (Phase 2+): join → validated present / absent.
  | 'joined' | 'present' | 'absent';

/** One challenge_acceptances row - the per-relationship thread (PR2). */
export interface ChallengeAcceptance {
  id:                  string;
  challenge_id:        string;
  acceptor_user_id:    string;
  thread_channel_id:   string;
  debrief_event_id:    string | null;
  phase:               ChallengeAcceptancePhase;
  /** PR4 - derived. Same as `phase` except 'scheduled' flips to 'debrief'
   *  once the meetup's end time has passed. Clients render off this. */
  effective_phase:     ChallengeAcceptancePhase;
  // PR3 - date concertation. Null until first proposal; rehydrated on every
  // propose/withdraw. date_approved_at is set when phase flips to 'scheduled'.
  proposed_starts_at:  number | null;
  proposed_ends_at:    number | null;
  proposed_venue:      string | null;
  proposed_by_user_id: string | null;
  proposed_at:         number | null;
  date_approved_at:    number | null;
  approved_at:         number | null;
  rejected_at:         number | null;
  created_at:          number;
  updated_at:          number;
}

/** Enriched thread row from GET /me/acceptances - for the "My threads" screen. */
export interface ChallengeThreadSummary {
  id:                   string;   // acceptance id
  challenge_id:         string;
  challenge_title:      string;
  challenge_type:       ChallengeType;
  /** Surfaced by getMineWithMeta so the threads list can branch the
   *  pipeline rendering (Local: 4-step; International: 3-step). */
  challenge_mode?:           'local' | 'international';
  challenge_target_city_id?: string | null;
  thread_channel_id:    string;
  debrief_event_id:     string | null;
  phase:                ChallengeAcceptancePhase;
  /** PR4 - see ChallengeAcceptance.effective_phase. */
  effective_phase:      ChallengeAcceptancePhase;
  // PR3 proposal state - null when no proposal pending.
  proposed_starts_at:   number | null;
  proposed_ends_at:     number | null;
  proposed_venue:       string | null;
  proposed_by_user_id:  string | null;
  proposed_at:          number | null;
  date_approved_at:     number | null;
  // PR4 - verdict timestamps.
  approved_at:          number | null;
  rejected_at:          number | null;
  created_at:           number;
  last_message_at:      number | null;
  last_message_content: string | null;
  i_am_creator:         boolean;
  /** Server-stamped primary acceptance for this (viewer, challenge) - the
   *  single "most actionable" row per challenge. Clients render the challenge
   *  pipeline off this without re-implementing the priority logic. */
  is_primary_for_challenge?: boolean;
  counterparty: {
    id:             string;
    displayName:    string;
    thumbAvatarUrl: string | null;
  };
}

/** Backend error code shape on accept-failure 403s. */
// `cap_reached` retired with the 1:1 model - still listed for back-compat
// in case an older API build returns it. `in_progress` is the new code.
export type AcceptFailureCode = 'not_creator' | 'mode_required' | 'mode_mismatch' | 'cap_reached' | 'in_progress' | 'completed' | 'closed_to_new_joins' | 'legacy_retired';

/** Leaderboard scope/period selectors mirrored from GET /api/v1/leaderboard.
 *  'cities' ranks cities themselves (sum of their members' points), not users. */
export type LeaderboardScope  = 'city' | 'world' | 'cities';
export type LeaderboardPeriod = 'month' | 'alltime';

/** One row of the leaderboard list. Shape depends on scope:
 *  - 'city' / 'world' rows have user_id + displayName + thumbAvatarUrl.
 *  - 'cities' rows omit those and carry city_id + userCount instead.
 *  cityName / cityCountry / points are common. */
export interface LeaderboardEntry {
  rank:           number;
  // User row (city / world scope)
  user_id?:       string;
  displayName?:   string;
  thumbAvatarUrl?: string | null;
  // City row (cities scope)
  city_id?:       string;
  userCount?:     number;
  // Common
  points:         number;
  /** PR13 - caller's city + ISO country (e.g. "VN"). On world-scope user rows
   *  it pills next to the displayName; city scope hides it (everyone shares
   *  the same city). On cities-scope rows it IS the row (flag + city name). */
  cityName?:      string | null;
  cityCountry?:   string | null;
}

/** Full response shape for GET /api/v1/leaderboard. `me.rank` is null when
 *  the caller has no points in the requested scope/period - UI shows the
 *  "play to get on the board" prompt instead of a pinned row. */
export interface LeaderboardResponse {
  scope:     LeaderboardScope;
  period:    LeaderboardPeriod;
  city_id:   string | null;
  month_ref: string | null;
  limit:     number;
  offset:    number;
  entries:   LeaderboardEntry[];
  me: {
    user_id: string;
    rank:    number | null;
    points:  number;
  };
}

export interface Challenge {
  id:                    string;
  city_id:               string;
  created_by:            string | null;
  guest_id:              string | null;
  title:                 string;
  challenge_type:        ChallengeType;
  audience:              ChallengeAudience;
  status:                ChallengeStatus;
  /** Hilads campaign challenge (2× points). Pinned + styled in the list. */
  is_campaign?:          boolean;
  /** (Legacy) Cap on concurrent take-ons. Kept on the type for one release -
   *  the 1:1 model uses `is_in_progress` instead. The column still exists in
   *  the DB and is returned as-is for back-compat, but nothing reads it now. */
  max_participants:      number;
  /** "...and come share it with me" half of the prompt; pre-filled per type. Null = generic fallback. */
  return_clause:         string | null;
  /** Mode discriminator - 'local' (default, IRL meetup) or 'international'
   *  (cross-city, proof-based). Local challenges keep the existing audience
   *  + return_clause flow; international rows use target_city_id + proof_requirements. */
  mode?:                 'local' | 'international' | 'global';
  /** Target city for International mode. Null = "anywhere" (no fan-out).
   *  Format: 'city_<int>' matching channels.id. Local rows: null. */
  target_city_id?:       string | null;
  /** ISO-2 country codes for the origin + target cities (server-resolved
   *  via the cached CityRepository). Used to render flag emojis on the
   *  International pill. target_country is null for "anywhere" / unknown. */
  country?:              string | null;
  target_country?:       string | null;
  /** PR15 - display name of the target city (e.g. "Berlin"). Surfaced in
   *  the International pill so it stays readable even when the flag emoji
   *  doesn't render on a given device. Null for "anywhere" / local rows. */
  target_city_name?:     string | null;
  city_name?:            string | null;
  /** Creator-authored proof spec shown to acceptors before they upload.
   *  International only - null on local rows. */
  proof_requirements?:   string | null;
  /** Validation method per challenge. International is locked to
   *  'photo_proof' server-side; local creators pick at creation.
   *  Default 'meet' preserves the historical IRL flow. */
  validation_method?:    'meet' | 'photo_proof';
  /** 1:1 model - true iff the challenge has a non-terminal acceptance right
   *  now. Drives the Available / In progress / Validated pill and gates the
   *  Accept (+) button. Backend computes via EXISTS over challenge_acceptances. */
  is_in_progress?:       boolean;
  /** One-shot rule: true once the challenge has been SUCCESSFULLY completed
   *  (an acceptance reached 'approved'). A completed challenge is closed for
   *  good - no new take-ons. Distinct from the reversible 'validated' archive. */
  closed?:               boolean;
  /** Group model (Phase 1+): 'legacy' (1-to-1 accept→date→rate) vs 'group'
   *  (join→meet→validate). Drives which flow + UI the clients render. */
  challenge_format?:     'legacy' | 'group';
  /** Group meet date/time (unix) + location, set at creation. Null on legacy. */
  meet_at?:              number | null;
  meet_ends_at?:         number | null;
  venue?:                string | null;
  venue_lat?:            number | null;
  venue_lng?:            number | null;
  /** Privacy layer (web parity). 'public' default; 'friends' / 'private'
   *  hide the row from sitemap + city feed for non-entitled viewers. */
  visibility?:           'public' | 'friends' | 'private';
  /** Creator-only freeze for the participation gate. When true, /join refuses
   *  new joiners; existing participants stay. */
  closed_to_new_joins?:  boolean;
  /** Creator display info - null for pure-guest challenges. UI renders
   *  "by {creator_display_name}" on cards + detail header. */
  creator_display_name?:     string | null;
  creator_username?:         string | null;
  creator_thumb_avatar_url?: string | null;
  /** Versus-layout: the currently-active taker on this challenge. Resolved
   *  server-side from the most-recent non-rejected acceptance + the
   *  taker's users row. Null when nobody has taken it on (states 1 / 3).
   *  Stays populated through state 4 (validated) so the versus layout
   *  keeps both avatars visible after completion. acceptor_country is the
   *  taker's CURRENT-city ISO-2 (their flag = identity), distinct from
   *  the challenge's target_country. */
  acceptor_user_id?:          string | null;
  /** Phase of the active taker's acceptance (accepted | proof_submitted |
   *  approved | ...). Lets the creator's pipeline reflect the taker's real
   *  progress even though the creator has no acceptance of their own. */
  acceptor_phase?:            string | null;
  /** Id of the active taker's acceptance - lets the creator open the proof
   *  review + proof block (which fetch by acceptance id) without an
   *  acceptance of their own. */
  acceptor_acceptance_id?:    string | null;
  acceptor_display_name?:     string | null;
  acceptor_thumb_avatar_url?: string | null;
  acceptor_country?:          string | null;
  /** Monthly rank badges on the versus avatars (Top 10 + podium for
   *  Top 3). NULL = user is outside the relevant top-10 OR their
   *  cached score_month_ref is stale (month rollover). The card reads
   *  in_city for local challenges and worldwide for international,
   *  matching the duel's narrative scope. Both parties expose both
   *  scopes so the same DTO covers asymmetric cases (e.g. #1 in city
   *  duelling a worldwide-only newcomer). */
  creator_monthly_rank_in_city?:    number | null;
  creator_monthly_rank_worldwide?:  number | null;
  acceptor_monthly_rank_in_city?:   number | null;
  acceptor_monthly_rank_worldwide?: number | null;
  // All-time rank badges (Top 10) - the card shows these; scope by challenge mode.
  creator_alltime_rank_in_city?:    number | null;
  creator_alltime_rank_worldwide?:  number | null;
  acceptor_alltime_rank_in_city?:   number | null;
  acceptor_alltime_rank_worldwide?: number | null;
  message_count:         number;
  last_activity_at:      number | null;   // unix timestamp
  validated_at:          number | null;   // unix timestamp; set when status flips to 'validated'
  created_at:            number;           // unix timestamp
  participants_preview:  ParticipantPreview[];
  participant_count:     number;
  /** Distinct people who actually submitted a photo (group photo-proof). */
  submission_count?:     number;
}

// ── Normalized /now feed DTO ──────────────────────────────────────────────────
// This is the canonical shape returned by GET /channels/{id}/now after
// backend normalization. Both web and native consume this same contract.
// Use FeedItem instead of NowItem for the Now screen rendering.

export interface FeedItem {
  kind:             'event' | 'topic' | 'challenge';
  id:               string;
  title:            string;
  description:      string | null;   // event location/venue OR topic description
  created_at:       number;          // unix timestamp
  last_activity_at: number | null;   // unix timestamp; null for events
  active_now:       boolean;         // live event OR topic active in last 30 min

  // ── Event-only fields (present when kind === 'event') ──────────────────────
  event_type?:        string;          // canonical - same value as legacy 'type'
  source_type?:       'hilads' | 'ticketmaster';
  starts_at?:         number;
  ends_at?:           number | null;
  expires_at?:        number;
  location?:          string | null;
  venue?:             string | null;
  venue_lat?:         number | null;   // precise venue coords (for NOW distance calc)
  venue_lng?:         number | null;
  participant_count?: number;
  participants_preview?: ParticipantPreview[];
  is_participating?:  boolean;
  recurrence_label?:  string | null;
  recurrence_type?:   'daily' | 'weekly' | 'every_n_days' | null;
  recurrence_weekdays?: number[];
  recurrence_interval?: number | null;
  series_id?:         string | null;
  guest_id?:          string | null;
  created_by?:        string | null;
  host_nickname?:     string | null;

  // ── Topic-only fields (present when kind === 'topic') ─────────────────────
  category?:      string;
  message_count?: number;
  city_id?:       string;

  // ── Challenge-only fields (present when kind === 'challenge') ─────────────
  // Subset of Challenge - enough for ChallengeVersusCard to render in past archive.
  challenge_type?: ChallengeType;
  audience?:       ChallengeAudience;
  status?:         'open' | 'validated';
  validated_at?:   number | null;
}

// ── Event chat unread state ───────────────────────────────────────────────────

export interface EventChatPreview {
  count:     number;   // unread message count since last view (in-memory, resets on launch)
  preview:   string;   // last message text
  previewAt: string;   // ISO timestamp of last message
}

// ── Canonical User DTO ────────────────────────────────────────────────────────
// Matches backend UserResource output. Used by all REST endpoints that return
// user data: public profile, friends, city crew, event participants.
// Note: /auth/me (own profile) still uses the legacy User shape below.

export type BadgeKey = 'ghost' | 'fresh' | 'regular' | 'host';

/** Badge metadata for rendering - badge labels/colors are a UI concern. */
export const BADGE_META: Record<BadgeKey, { label: string; color: string; bg: string; border: string }> = {
  ghost:   { label: 'Ghost',    color: '#888',    bg: 'rgba(255,255,255,0.06)', border: 'rgba(255,255,255,0.10)' },
  fresh:   { label: 'Fresh',    color: '#4ade80', bg: 'rgba(74,222,128,0.12)',  border: 'rgba(74,222,128,0.22)'  },
  regular: { label: 'Crew',     color: '#60a5fa', bg: 'rgba(96,165,250,0.12)',  border: 'rgba(96,165,250,0.22)'  },
  host:    { label: 'Legend',   color: '#fbbf24', bg: 'rgba(251,191,36,0.15)',  border: 'rgba(251,191,36,0.28)'  },
};

export interface UserDTO {
  id:             string;
  accountType:    'guest' | 'registered';
  /** Unique @-handle. Null for guests (not mentionable) and un-backfilled legacy users. */
  username:       string | null;
  displayName:    string;
  avatarUrl:      string | null;
  /** Thumbnail URL (≤400 px). Falls back to avatarUrl server-side - never null when avatarUrl is set. */
  thumbAvatarUrl: string | null;
  /** Badge keys in priority order: primary badge first, context badge second if present. */
  badges:         BadgeKey[];
  vibe:           string | null;
  mode?:          string | null;
  isFriend?:      boolean | null;
  isOnline?:      boolean | null;
}

/**
 * Bounded read-time monthly ranks. Mirrors the PHP MonthlyRankService::ranksForUser
 * shape - used on profile screens (own + other) for the "#N in {city}" + "#N
 * worldwide" rows. null = outside the top 100 (top_n). score_month=0 + null
 * rank = no monthly score yet → "Not ranked this month" copy.
 */
export interface MonthlyRank {
  city:        number | null;
  global:      number | null;
  score_month: number;
  has_city:    boolean;
  top_n:       number;
}

/** Public profile - UserDTO + profile-specific extensions. */
export interface PublicProfile extends UserDTO {
  homeCity?:  string | null;
  /** Live last-geolocated city name. Distinct from homeCity (user-edited). Drives the rank-row "in X" label. */
  currentCity?: string | null;
  /** ISO country code for the currentCity - used to render the flag emoji on the rank row. */
  currentCityCountry?: string | null;
  aboutMe?:   string | null;
  interests?: string[];
  mode?:      ModeKey | null;
  vibeScore?: number | null;
  vibeCount?: number;
  ambassadorPicks?: {
    restaurant?: string;
    spot?:       string;
    tip?:        string;
    story?:      string;
  } | null;
  // Open friend request between viewer and this user, if any. Direction tells
  // the client which button to render: outgoing → "Request sent" (cancel),
  // incoming → "Accept request". Null when no request is pending.
  pendingFriendRequest?: {
    id:        string;
    direction: 'outgoing' | 'incoming';
  } | null;
  /** Monthly ranks (city + worldwide) - null beyond the top 100. */
  monthlyRank?: MonthlyRank | null;
}

// ── Event participants ────────────────────────────────────────────────────────

/** Enriched event participant - UserDTO + when they joined. */
export interface EventParticipant extends UserDTO {
  joinedAt?: number;
}

// ── Badges ────────────────────────────────────────────────────────────────────

export interface Badge {
  key: BadgeKey;
  label: string;
}

// ── Messages ──────────────────────────────────────────────────────────────────
//
// API returns camelCase. All field names here match the actual wire format.

/** Snapshot of the message being replied to, stored with the reply for resilience. */
export interface ReplyRef {
  id:       string;
  nickname: string;
  content:  string;
  type:     string;
  /** A line under the reply strip ("Your answer is also shared in the World chat."). */
  note?:    string;
}

/** The card data of a shared Hi answer (server HiShare::decorate). */
export interface HiAnswer {
  questionId: string | null;
  question: string;
  /** The question in every app language that has it ({locale: text}), the author's city in it. */
  questionI18n: Record<string, string>;
  city: string | null;
  country: string | null;
  cityId: number | null;
  replies: number;
  /** The new question format (2026-12-24): the question's type, the quick answer chosen (its label in every language)
   *  and the answer's Same here / No way! / I want that counts; absent from an older server or an old question. */
  kind?: 'comparable' | 'tip' | null;
  choice?: string | null;
  choiceLabel?: Record<string, string> | null;
  hiReactions?: { same: number; noway: number; want: number };
  myHiReaction?: 'same' | 'noway' | 'want' | null;
}

export interface Reaction {
  emoji: string;
  count: number;
  self: boolean;   // true if current viewer has reacted with this emoji
}

export type { ReactionType } from '@/lib/reactionEmitter';

/** A resolved @mention on a message: span into content + the current username. */
export interface MentionRef {
  userId?:   string;   // member mention
  guestId?:  string;   // online-guest mention - anchored on the stable guest id
  username?: string;   // resolved current @name (members); guests render from content
  offset:    number;
  length:    number;
}

export interface Message {
  id?: string;                    // absent on some system messages
  channelId?: string;
  type: 'text' | 'system' | 'image' | 'event' | 'topic' | 'challenge' | 'challenge_validated' | 'activity' | 'prompt' | 'join_request';
  event?: string;                 // system message subtype: 'join' | etc.
  subtype?: string;               // activity/prompt subtype: 'crowd' | 'explore' | 'photo' | 'create-event'
  cta?: string;                   // prompt CTA button label
  guestId?: string;
  userId?: string;
  nickname: string;
  content?: string;               // text message body
  imageUrl?: string;              // image message URL (R2)
  createdAt: number | string;     // unix seconds (number) or ISO string
  eventId?: string;               // for type === 'event' synthetic feed items
  topicId?: string;               // for type === 'topic' synthetic feed items
  challengeId?: string;           // for type === 'challenge' synthetic feed items
  audience?: 'locals' | 'explorers'; // for type === 'challenge': picks the locale-aware verb template
  /** For type === 'challenge': the challenge's mode. Drives the
   *  international-specific copy variant (no audience distinction since
   *  the cross-city flow doesn't have locals/travelers semantics). */
  challengeMode?: 'local' | 'international';
  /** For type === 'challenge' with challengeMode='international': origin +
   *  target ISO-2 country codes. Render as flag emojis in the banner so the
   *  copy reads "🇫🇷 → 🇻🇳 International challenge: …" instead of leaning on
   *  the user's name (creators stay anonymous in the city feed). */
  challengeCountry?:       string | null;
  challengeTargetCountry?: string | null;
  // Snapshot of the challenge's open/validated state at the time the feed
  // pill is emitted. (Commit 1) `challengeCount` / `challengeMax` removed
  // with the cap model; commit 2 brings the field back with 1:1 semantics.
  challengeStatus?: 'open' | 'validated';
  primaryBadge?: Badge;           // identity badge (ghost/fresh/crew)
  contextBadge?: Badge | null;    // city-specific badge (host = Legend)
  vibe?: string;                  // user's self-chosen vibe (party/coffee/…)
  mode?: string;                  // user's current mode (local/exploring)
  thumbAvatarUrl?: string | null; // sender's small proxied avatar (other authors)
  country?: string | null;        // sender's home-country ISO-2 (World flag)
  localPass?: boolean;            // city chat: the sender holds this city's Daily Challenge Local Pass
  localPassTier?: number | null;  // its tier 1..5 (2026-12-03)
  /** Hi questions shared in World (2026-12-20): an answer to a city's question of the day, shown in both chats. */
  hiAnswer?: HiAnswer;
  /** A player's photo of the day shared in Hi World (2026-12-26): drawn as the photo, Like / Comment act on the photo. */
  dailyPhotoId?: string;
  dailyPhoto?: HiWorldPhoto;
  /** A reply under a shared answer: that answer's id (it shows under the answer, in both chats). */
  threadOf?: string;
  /** Shared rows: the answer's id (its own for an answer); writtenIn: where it was typed (live broadcasts, 2026-12-25). */
  worldThread?: string;
  writtenIn?: 'world' | 'city';
  replyTo?: ReplyRef;             // snapshot of the message this is a reply to
  mentions?: MentionRef[];        // @mentions resolved to current usernames by the backend
  reactions?: Reaction[];         // emoji reactions (empty array = none)
  payload?: Record<string, unknown> | null; // system cards: structured render data (World cards, Daily cards)
  editedAt?: number | null;       // unix seconds - present (truthy) if the message has been edited
  deletedAt?: number | null;      // unix seconds - present (truthy) for tombstoned messages (content blanked server-side)
  // Optimistic send state - absent on confirmed server messages
  localId?: string;               // temp id assigned client-side before server confirms
  status?: 'sending' | 'failed'; // undefined = confirmed
}

// ── Presence ──────────────────────────────────────────────────────────────────

export interface OnlineUser {
  sessionId: string;
  guestId: string;
  userId?: string;
  nickname: string;
  profilePhotoUrl?: string;
  profileThumbPhotoUrl?: string;
  isRegistered: boolean;
  primaryBadge?: Badge;
  contextBadge?: Badge | null;
  vibe?: string;
  mode?: string;
}

// ── Auth ──────────────────────────────────────────────────────────────────────

export type VibeKey = 'party' | 'board_games' | 'coffee' | 'music' | 'food' | 'chill';
export type ModeKey = 'local' | 'exploring';

export interface User {
  id: string;
  email?: string;
  /** Security audit H3: the address is confirmed (link or code). */
  email_verified?: boolean;
  /** The challenge day (YYYY-MM-DD, UTC+7 from the 09:00 drop) the account was created (2026-12-23): "first day" on a Hi answer. */
  signup_day?: string | null;
  /** The username is still the generated one ("tinycrab63"): the Passport card's "Pick your username" (2026-12-21). */
  username_generated?: boolean;
  /** Sign-up without the code (2026-12-17): created on its address alone, not confirmed yet (a code before the first photo). */
  email_pending?: boolean;
  /** The confirmation email bounced: the app asks the player to correct the address. */
  email_bounced?: boolean;
  /** Its address was confirmed by its real owner on another device: the account has none and is asked for another. */
  email_released?: boolean;
  /** Unique @-handle. Null only for legacy users not yet backfilled. */
  username?: string | null;
  display_name: string;
  profile_photo_url?: string;
  /** Snake-case thumbnail URL (≤400 px) - same shape as profile_photo_url
   *  for callers that hold the raw account row from /me. Falls back to
   *  profile_photo_url server-side when no thumbnail was generated. */
  profile_thumb_photo_url?: string;
  /** Camel-case thumbnail URL - surfaced by UserResource DTOs (lists). */
  thumbAvatarUrl?: string | null;
  home_city?: string;
  /** Back home's home city (V4): one of ours, or a city we don't have. */
  home_city_ref?: HomeCityRef | null;
  about_me?: string | null;
  interests?: string[];
  age?: number;
  vibe?: VibeKey;
  mode?: ModeKey;
  /** Saved theme preference — members store it server-side so it follows the
   *  account across devices. null/undefined = no preference (client default). */
  theme?: 'light' | 'dark' | null;
  guest_id?: string;
  primaryBadge?: Badge;
  isFriend?: boolean;
  /**
   * ISO-8601 timestamp of EULA acceptance, NULL until the user has accepted.
   * Apple G1.2 - existing users (created before the moderation update) get
   * the re-prompt modal once; new signups stamp this immediately via the
   * required checkbox.
   */
  eula_accepted_at?: string | null;
  /**
   * Set to TRUE the first time the user dismisses the public-default opt-in
   * modal on challenge create. Drives whether that modal appears on
   * subsequent submits.
   */
  has_seen_public_optin?: boolean;
  /** Daily promo (SPEC 10.13): 'yes' (every photo), 'no' (none), null (photos from the terms' clause). */
  promoConsent?: 'yes' | 'no' | null;
  /** Members screen privacy (absent = on). */
  allowWaves?: boolean;
  /** Profile visitors (2026-12-20): "Show when I check a profile", on unless turned off. */
  showProfileViews?: boolean;
  showInMembers?: boolean;
  /** Show the one-time "Allow Hilads to feature your photos?" ask (photos posted before the clause). */
  promoAsk?: boolean;
  /**
   * Live source of truth for "what city is this user in." Server-side, updated
   * by the two-signal transition rule on /location/resolve and immediately by
   * manual switches via POST /me/city. Null when never resolved + no
   * home_city backfill match. Phase B: surfaced for clients to read; not yet
   * used to drive membership or notifications (those switch in Phase C/D).
   */
  current_city?: {
    channelId: number;
    name:      string;
    country:   string;
    timezone:  string;
  } | null;
  current_city_set_at?: string | null;
  /** Bounded monthly ranks for the own-profile rank row. See MonthlyRank shape. */
  monthly_rank?: MonthlyRank | null;
  /**
   * Badge keys mirroring UserResource::fromUser: primary first (ghost/fresh/
   * regular), then 'host' appended when the user is an ambassador in any city.
   * Used by isLegend() to gate the Legend-only manual city switch + other
   * ambassador surfaces. Backend always emits the array.
   */
  badges?: BadgeKey[];
}

// ── Conversations (DMs) ───────────────────────────────────────────────────────

export interface Conversation {
  id: string;
  updated_at: string;
  other_user_id: string;
  other_display_name: string;
  other_photo_url?: string;
  last_message?: string;
  last_message_at?: string;
  last_sender_id?: string;
  has_unread: boolean;
}

export interface DmMessage {
  id: string;
  conversation_id: string;
  sender_id: string;
  content: string;
  type?: 'text' | 'image';
  image_url?: string;
  created_at: string;
  sender_name: string;
  sender_photo?: string;
  replyTo?: ReplyRef;
  reactions?: Reaction[];
  edited_at?: string | null;   // ISO timestamp - present (truthy) when edited
  deleted_at?: string | null;  // ISO timestamp - present (truthy) for tombstoned messages
  // Optimistic send state - absent on confirmed server messages
  localId?: string;
  status?: 'sending' | 'failed';
  /** @hilads's message to the day's winner (2026-12-23): its button opens the form (/daily/winner?from=dm). */
  /** @jaclette's welcome message (2026-12-26): kind 'welcome', its button (action challenge | profile) and label. */
  /** Any message from @jaclette's welcome or @hilads (2026-12-26): one action button, its destination (the app writes the label). */
  payload?: { kind?: string; rightId?: string; action?: 'challenge' | 'profile'; label?: string;
              button?: { dest: string; proofId?: string; rightId?: string; done?: boolean } } | null;
}

// ── Friend requests ───────────────────────────────────────────────────────────

export interface FriendRequest {
  id:           string;
  sender_id:    string;
  receiver_id:  string;
  status:       'pending' | 'accepted' | 'declined' | 'cancelled';
  created_at:   string;
  updated_at?:  string;
  // Joined-user fields populated by listIncoming / listOutgoing endpoints + the
  // friendRequestReceived WS event. Absent on the bare row returned from
  // create / accept.
  other_user_id?:      string;
  other_display_name?: string;
  other_photo_url?:    string | null;
  other_vibe?:         string | null;
}

// ── Daily Challenge (docs/daily-challenge/API.md) ─────────────────────────────
// Content (text, context, twist) is English in V1 and shown as written.

export interface DailyChallenge {
  id:       string;
  date:     string;          // YYYY-MM-DD, the UTC date of its drop
  text:     string;
  /** The Today hero's short headline (45 characters), localized; null = show the text. */
  headline?: string | null;
  /** The challenge screen's line under the question (80 characters), localized; null = show the text. */
  subtitle?: string | null;
  /** The share card's question (70 characters), localized; null = "What's YOUR city's answer?". */
  shareQuestion?: string | null;
  context:  string | null;
  /** Set when text/context are the founder's translation in the viewer's language. */
  original?: { text: string; context: string | null } | null;
  lang?:     string | null;
  startsAt: number;          // unix seconds
  endsAt:   number;
  isActive: boolean;
  theme?:   DailyTheme | null; // one of the 7 weekly themes (English name), or "special"
  /** A special day (theme "special"). */
  special?: DailySpecial | null;
  /** The card's cover image (back office upload); null = the theme's default (features/today/covers). */
  coverUrl?: string | null;
  /** The user whose proposal became this challenge (V2-05), with their city then. */
  proposedBy?: { user: DailyPerson; city: { id: number; name: string | null; country?: string | null } | null; kind?: 'player' | 'winner' } | null;
  /** The daily winner trial (2026-12-23): today's winner sets the challenge of this day (Y-m-d); null otherwise. */
  winnerSets?: string | null;
  /** The comparison question (SPEC 10.2), in the viewer's language; null = none. */
  compare?: DailyCompare | null;
  /** Its photos show on the Map tab (Back office › Daily, 2026-12-19); absent = true (an older API). */
  onMap?: boolean;
}

export type DailyCompareType = 'word' | 'text' | 'number' | 'time';

export interface DailyCompare {
  type:      DailyCompareType;
  question:  string;
  unit:      string | null;     // numbers only ("years")
  original:  string | null;     // the English question when a translation is shown
  maxLength: number | null;     // 30 (word) / 80 (text)
  /** The Index key shared by every question asking the same thing (SPEC 10.9). */
  key?:        string | null;
  /** What the price posters give is for ("a coffee"), in my language. */
  priceLabel?: string | null;
}

/** An answer to the comparison question. value: "Prost!" (word, text), 37 (number), "19:30" (time). */
export interface DailyAnswer {
  type:  DailyCompareType;
  value: string | number;
  unit:  string | null;
}

/** A home city: one of ours (id) or a city we don't have (id null). */
export interface HomeCityRef {
  id:      number | null;
  name:    string;
  country: string;
}

/** Back home (SPEC 10.4): the same question for the author's home city. */
export interface DailyBackHome {
  city:   HomeCityRef;
  answer: DailyAnswer | null;
  price:  DailyPrice | null;
  line:   string | null;
}

/** A price; eur = the amount in EUR (null before the first rates). */
export interface DailyPrice {
  amount:   number;
  currency: string;
  eur?:     number | null;
}

/** One of my proposals (GET /daily/proposals/mine): a challenge or tomorrow's Local Twist. */
export interface DailyProposal {
  id:              string;
  type:            'challenge' | 'twist';
  text:            string;
  theme:           DailyTheme | null;
  why:             string | null;
  twistText:       string | null;
  city:            { id: number; name: string | null; country?: string | null } | null;
  status:          'pending' | 'scheduled' | 'published' | 'reserve' | 'rejected' | 'approved' | 'picked' | 'not_picked';
  date:            string | null;
  rejectionReason: string | null;
  createdAt:       number | null;
  /** Published and already played: how many cities played it (V6.1, Today's propose card). */
  playedCities?:   number;
}

/** A weekly theme (V2-03). Names are English content. */
export interface DailyTheme {
  /** A weekly theme, or "special" (a special day of world scope: see DailyChallenge.special). */
  key:  DailyThemeKey | 'special';
  name: string;
}

/** The 7 weekly themes (v2, 2026-10-19). */
export type DailyThemeKey = 'hidden_gem' | 'taste' | 'get_around' | 'local_find' | 'night_out' | 'sip' | 'only_here';

/** A special day (SPEC 9.15): its name in the viewer's language, emoji (pushes), icon (an Ionicons name). */
export interface DailySpecial {
  id:       string;
  name:     string;
  emoji:    string;
  icon:     string;
  coverUrl: string | null;
  scope:    'world' | 'country' | 'city';
}

/** A limited-edition stamp: an approved proof on a special day. */
export interface DailySpecialStamp {
  id:    string;
  name:  string;
  emoji: string;
  icon:  string;
  date:  string;
  city:  { id: number; name: string | null; country?: string | null } | null;
}

/** My Local Pass progress in a city. */
export interface DailyLocalPassProgress {
  city:      { id: number; name: string | null; country?: string | null };
  done:      number;
  total:     number;
  themes:    DailyThemeKey[];
  earned:    boolean;
  earnedAt?: number | null;
  /** The first photo that earned each stamp (V3 polish 6; absent from an older server). */
  stamps?:   Partial<Record<DailyThemeKey, { date: string; proofId: string }>>;
  /** Levelling stamps (2026-12-03; absent from an older server). */
  levels?:   StampLevels;
}

/** A city's stamp levels and Local Pass tier (GET /users/{id}/daily, localPassProgress[].levels). */
export interface StampLevels {
  stamps:   Partial<Record<DailyThemeKey, { plays: number; level: number; toNext: number }>>;
  /** 0..5: 0 none, 1 stamped, 2 regular, 3 insider, 4 expert, 5 icon. */
  tier:     number;
  tierKey:  LocalPassTierKey | null;
  nextTier: { tier: number; key: LocalPassTierKey; at: number; missing: { theme: DailyThemeKey; more: number }[] } | null;
}
export type LocalPassTierKey = 'stamped' | 'regular' | 'insider' | 'expert' | 'icon';
export const LOCAL_PASS_TIERS: LocalPassTierKey[] = ['stamped', 'regular', 'insider', 'expert', 'icon'];
/** Plays needed for stamp levels 1..5 (server: DailyStampLevels::LEVELS). */
export const STAMP_LEVELS = [1, 3, 7, 15, 30];

export interface DailyPerson {
  id:          string;
  username:    string | null;
  displayName: string | null;
  photoUrl:    string | null;
  localPass?:  boolean;   // holds the Local Pass of the proof's city
}

export interface DailyTwist {
  id:     string | null;
  text:   string;
  /** The English when text is a translation. */
  originalText?: string | null;
  lang?:   string | null;
  author: DailyPerson | null;
  credit: string | null;
}

export type DailyProofStatus = 'pending' | 'approved' | 'rejected' | 'removed';

export interface DailyProof {
  id:               string;
  challengeId:      string;
  date:             string;
  user:             DailyPerson;
  city:             { id: number; name: string; country?: string | null } | null;
  isLocal:          boolean;
  isEarly?:         boolean;          // posted within 3h of the author's start time (speed bonus)
  /** A Hilads suggestion (the official account's answer): its badge and photo credit instead of a person. */
  suggestion?:      boolean;
  credit?:          string | null;
  /** The licensed photo's source page (CC attribution link). */
  creditUrl?:       string | null;
  photoUrl:         string;
  thumbUrl:         string | null;
  selfieUrl?:       string | null;    // dual photo: the selfie shown as an inset (absent: an older API)
  selfieThumbUrl?:  string | null;
  /** Thumbhash placeholders (base64), drawn while the photo / selfie loads (absent: an older API, not computed yet). */
  thumbHash?:       string | null;
  selfieThumbHash?: string | null;
  caption:          string | null;
  price:            DailyPrice | null;
  /** The proof's currency, with or without a price (its city's by default). */
  currency?:        string | null;
  place:            { lat: number; lng: number; name: string | null } | null;
  /** Where its author chose to show it (null: posted before the choice). */
  locationPrecision?: 'exact' | 'area' | 'city' | null;
  /** The proof's challenge in the viewer's language, for a proof seen on its own (shared link, viewer). */
  context?:         { theme: DailyTheme | null; special?: DailySpecial | null; question: string | null; text: string } | null;
  /** The answer to the challenge's question (SPEC 10.2), and Back home (10.4). */
  answer?:          DailyAnswer | null;
  backHome?:        DailyBackHome | null;
  /** The Hilads place (spot) the proof is attached to (V3-02). */
  spot?:            { id: string; name: string; inReview: boolean } | null;
  status:           DailyProofStatus;
  rejectionReason:  string | null;
  voteCount:        number;
  localVoteCount:   number;
  validatedByLocal: boolean;
  myVote:           boolean;          // the viewer voted for it
  commentCount?:    number;           // visible comments (absent before the comments release)
  worldRank:        number | null;    // 1-3 once the challenge closed
  cityRank:         number | null;    // rank within its city once closed
  isMine:           boolean;
  approvedAt:       number | null;
  editedAt:         number | null;
  createdAt:        number | null;
  /** The post time on the photo city's clock (hour and minute only); null/absent without a known timezone. */
  localTime?:       { hour: number; minute: number } | null;
}

/** The Today hero's photo: the day's most voted answer (SPEC 9.3). */
export interface DailyHeroCover {
  proofId:    string;
  photoUrl:   string;
  thumbUrl:   string | null;
  username:   string | null;
  city:       { name: string | null; country: string | null } | null;
  suggestion: boolean;
  credit:     string | null;
  creditUrl?: string | null;
}

/**
 * A seasonal event's look on today's challenge date (Admin › Daily › Seasonal
 * events): teaser (a countdown), live, or recap (the day after). The app draws
 * the theme it knows by key (features/event/seasonal), else nothing.
 */
/** Event mode's switches, each set in Admin › Daily › Seasonal events. */
export type EventFeature = 'skin' | 'stickers' | 'stamp' | 'shareFrame' | 'mapPins' | 'chatChips' | 'ambient';

export interface SeasonalEvent {
  id:           string;
  theme:        string;
  phase:        'teaser' | 'live' | 'recap';
  /** The event's first and last challenge dates (YYYY-MM-DD). */
  start:        string;
  end:          string;
  /** Teaser: days until the start. */
  startsInDays: number | null;
  /** Shown to a preview account (Admin), not by date. */
  preview?:     boolean;
  /** Event mode's switches (absent on an older server: all on). */
  features?:    Partial<Record<EventFeature, boolean>>;
  /** A remote sticker pack (PNG URLs); empty: the pack bundled with the theme. */
  stickers?:    { id: string; url: string }[];
}

export interface DailyToday {
  challenge:   DailyChallenge | null;
  /** A seasonal event's look today (Halloween...), else null. */
  event?:      SeasonalEvent | null;
  nextDropAt:  number;
  secondsLeft: number;
  serverTime:  number;
  city:        { id: number; name: string | null; country?: string | null; isLive: boolean } | null;
  twist:       DailyTwist | null;
  counts:      { world: number; city: number | null; countries?: number };
  myProof:     DailyProof | null;
  myVotes:     { used: number; left: number } | null;   // signed in, with a challenge
  streak:      number | null;                           // signed in
  /** Locals of a live city with a challenge tomorrow: proposing tomorrow's Local Twist. */
  twistProposal?: { date: string; open: boolean; closesAt: number; status: DailyTwistProposalStatus | null } | null;
  /** Signed in and ever posted a proof (Today's brand line hides then). */
  hasProof?: boolean;
  /** Where my approved photo stands in today's World podium (2026-12-03, Today's played hero); null otherwise. */
  myStanding?: DailyStanding | null;
  /** Share my photo in Hi World (2026-12-26): shared or not, the likes since, the people in Hi World; null for guests. */
  hiWorld?: HiWorldState | null;
  /** Tomorrow's theme as a teaser (never its text). */
  tomorrow?:  { date: string; theme: DailyTheme | null; special?: DailySpecial | null } | null;
  /** My Local Pass progress in this city (signed in, with a city). */
  localPass?: DailyLocalPassProgress | null;
  /**
   * Represent your city (SPEC 9.16), with a city: represented today (my own
   * pending proof posted there counts for me), the city's run of represented
   * days, how many cities are on today's board, and its Pioneer.
   */
  presence?: { represented: boolean; streak: number; citiesToday: number; pioneer: { username: string | null } | null } | null;
  /**
   * Where I am, apart from the browsed city (`city`): the answer button and
   * Represent your city use it. source ip = a guess ("Not in Saigon? Change"),
   * gps, or set by hand. Null when unknown ("Answer for my city").
   */
  here?: { id: number; name: string | null; country?: string | null; source: 'gps' | 'set' | 'ip';
           presence: { represented: boolean; streak: number; citiesToday: number; pioneer: { username: string | null } | null } | null } | null;
  /** Speed bonus window (signed in, no proof yet, still open): post before `until` for the bonus. */
  early?: { startsAt: number; until: number } | null;
  /** SPEC 10.6: the live world teaser once a city answered ("Already 5 countries answered: ..." from 2 countries, else "First answers coming in"). /daily/today only. */
  world?: DailyWorldTeaser | null;
  /** The hero's photo in my city and in the world (the card picks by scope); null before any answer. */
  heroCover?: { city: DailyHeroCover | null; world: DailyHeroCover | null } | null;
}

export interface DailyCityRef { id: number; name: string; country: string | null }

export interface DailyWorldTeaser {
  cities:    number;
  countries: number;
  /** Up to 5 country codes that answered, most answers first (the card's flag stack). */
  flags?:    string[];
  answers:   { city: DailyCityRef; answer: DailyAnswer | null; place?: string }[];   // other cities first
  /** No player answered yet: these are the Hilads suggestions attached to the challenge (place = their name). */
  suggested?: boolean;
}

/** How the world answered (GET /daily/challenges/{date}/compare, SPEC 10.6). */
/** A Hilads pick attached to a challenge: votable on its own (never a player answer). */
export interface DailyPick {
  city:      DailyCityRef | null;
  place:     { id: string; name: string };
  answer:    DailyAnswer | null;
  note:      string | null;
  photo?:    { url: string; thumbUrl: string | null; credit: string | null } | null;
  voteCount?: number;
  myVote?:   boolean;
}

export interface DailyBoard {
  date:      string;
  compare:   DailyCompare | null;
  /** "Meanwhile, from our picks": editorial picks attached to the challenge, with their own checked answer. Never in the board. */
  picks?:    DailyPick[];
  cities:    number;
  countries: number;
  rows: {
    city:           DailyCityRef;
    answer:         DailyAnswer | null;
    bestProofId:    string;
    count:          number;
    priceMedianEur: number | null;
    priceCount:     number;
  }[];
  /** Number and time questions: the lowest and highest answer across cities. */
  range: { min: { city: DailyCityRef; answer: DailyAnswer | null }; max: { city: DailyCityRef; answer: DailyAnswer | null } } | null;
  /** Cheapest and priciest median price (EUR) among cities with 3 priced answers or more, and their ratio. */
  prices?: { cheapest: { city: DailyCityRef; eur: number }; priciest: { city: DailyCityRef; eur: number }; ratio: number | null } | null;
}

/** One comparison of the world (SPEC 10.9): a shared key, its usual value per city (3 answers or more). */
export interface DailyComparison {
  key:        string;
  kind:       'price' | 'time' | 'number' | 'word';
  /** The card's question (null for a price card: "How much is {priceLabel}?"). */
  title:      string | null;
  priceLabel: string | null;
  unit:       string | null;
  /** Its latest challenge (the shared link). */
  date:       string | null;
  /** price: EUR; time: minutes since midnight; number; word: the usual answer. */
  rows:       { city: DailyCityRef; value: number | string; count: number }[];
  funFact:    { ratio: number; priciest: DailyCityRef; cheapest: DailyCityRef } | null;
}

/** GET /daily/compared: last week (from, to) or all time (null). */
export interface DailyCompared {
  scope: 'week' | 'all';
  from:  string | null;
  to:    string | null;
  cards: DailyComparison[];
}

/** Yesterday around the world (GET /daily/tour, SPEC 10.7): one slide per city, in the viewer's order. */
export interface DailyTour {
  date:      string;
  challenge: DailyChallenge;
  slides: {
    city:   DailyCityRef;
    proof:  DailyProof;
    moment: 'morning' | 'afternoon' | 'evening' | 'night';
    podium: number | null;    // 1-3: the global podium
    count:  number;           // the city's proofs
  }[];
  /** Today's challenge, for the last slide ("Your turn"). */
  today:     DailyChallenge | null;
}

/** Daily reference exchange rates, EUR base (GET /daily/rates). */
export interface DailyRates { base: string; date: string | null; rates: Record<string, number> }

export type DailyTwistProposalStatus = 'pending' | 'picked' | 'not_picked';

export interface DailyTwistProposal {
  id:        string;
  text:      string;
  status:    DailyTwistProposalStatus;
  createdAt: number | null;
  editedAt:  number | null;
}

/** GET /daily/twist-proposal: tomorrow's proposal screen. */
export interface DailyTwistProposalScreen {
  date:      string;
  opensAt:   number;
  closesAt:  number;
  open:      boolean;
  city:      { id: number; name: string; country?: string | null } | null;
  /** Why I can't propose now: no_city, city_not_live, not_local, no_challenge, closed. */
  reason:    string | null;
  challenge: { text: string; context: string | null; original?: { text: string; context: string | null } | null } | null;
  proposal:  DailyTwistProposal | null;
  maxLength: number;
}

export interface DailyPriceRange {
  currency: string;
  min:      number;
  max:      number;
  count?:   number;
}

/** GET /daily/today/proofs: Today's proof strip (SPEC 9.3). */
export interface DailyTodayProofs {
  date:      string;
  scope:     'world' | 'city' | 'cities';  // 'world' when the city had no proof yet; 'cities': one per city
  city:      { id: number; name: string | null; country?: string | null } | null;
  total:     number;
  countries: number;
  ranked:    boolean;                      // the leaderboard threshold is reached
  /** scope cities: each proof's city answer count (the order). */
  proofs:    (DailyProof & { rank: number | null; cityCount?: number })[];
}

/** GET /daily/today/countries: Today's stories row and mosaic, today's players' photos by country. */
/** GET /daily/today/countries?answers=1: one compact entry per photo ("The world says"). */
export interface DailyWorldAnswer {
  id:       string;
  city:     { id: number; name: string; country: string };
  caption:  string | null;
  answer:   DailyAnswer | null;
  backHome: boolean;
  spot:     string | null;
  place:    string | null;
  mine:     boolean;
  votes:    number;
}

export interface DailyTodayCountries {
  date:      string;
  total:     number;                       // photos
  countries: number;
  items:     DailyCountryGroup[];          // my country first, then unseen, then the most recent
  /** By city (V3 polish): absent from an older server. My city first, then unseen, then the most recent. */
  cityCount?: number;
  cities?:   DailyCityGroup[];
  /** ?answers=1 only (absent from an older server): every photo's answer, newest first. */
  answers?:  DailyWorldAnswer[];
}

export interface DailyCityGroup {
  city:        { id: number; name: string; country: string };
  count:       number;                     // photos
  authorCount: number | null;              // distinct players (null: an older server)
  authors:     { id: string; username: string | null; displayName: string | null; photoUrl: string | null }[];   // 3 at most
  totalLikes:  number | null;
  totalComments?: number;                  // comments on its photos (absent: an older server)
  latestAt:    number;
  unseen:      boolean | null;
  ids:         string[];                   // best first
  top:         DailyProof;
}

export interface DailyCountryGroup {
  country:  string;                        // ISO code, upper case
  city:     { id: number; name: string; country: string };   // the city of its top photo
  count:    number;
  latestAt: number;
  /** Signed in: one of its photos I haven't viewed; null for a guest (kept on the device). */
  unseen:   boolean | null;
  ids:      string[];                      // its photos, newest first (the story order)
  top:      DailyProof;                    // most voted, newest on a tie
}

export interface DailySheet extends DailyToday {
  scope:      'world' | 'city';
  proofs:     DailyProof[];
  hasMore:    boolean;
  nextBefore: number | null;
  practical: {
    priceRanges: DailyPriceRange[];
    places:      DailyPlacePin[];
  };
  /** Once the challenge closed (computed at the next drop), else null. */
  results: {
    world:    DailyProof[];          // top 3, rank 1 first
    cityBest: DailyProof | null;     // the requested city's best
    cities:   DailyProof[];          // best proof of each live city
  } | null;
}

/** A place a user explicitly pinned on their approved proof (never from photo metadata). */
export interface DailyPlacePin {
  proofId:  string;
  lat:      number;
  lng:      number;
  name:     string | null;
  thumbUrl: string | null;
  user:     { id: string; username: string | null; displayName: string | null };
  /** The place's city (the sheet's "Good to know"), when known. */
  city?:    { name: string; country: string | null } | null;
  /** "Already done" map only: the challenge it was posted for. */
  date?:          string;
  challengeText?: string;
}

/** Live vote state of a proof (GET /daily/proofs/state). */
export interface DailyVoteState {
  voteCount:        number;
  validatedByLocal: boolean;
  myVote:           boolean;
  isMine:           boolean;
  votingOpen:       boolean;
  commentCount?:    number;           // comments (absent on an older API)
  latestComments?:  PhotoComment[];   // the 2 latest, oldest first
}

/** A comment on a Daily photo (GET /daily/proofs/{id}/comments). */
export interface PhotoComment {
  id:        number;
  photoId:   string;
  body:      string;
  user: {
    id:          string;
    username:    string | null;
    displayName: string | null;
    photoUrl:    string | null;
    city:        { name: string; country: string } | null;   // the commenter's city
  };
  isAuthor:  boolean;                  // written by the photo's author
  isMine:    boolean;
  canDelete: boolean;
  likeCount: number;
  myLike:    boolean;
  replyTo:   { id: number; username: string | null; body: string } | null;
  mentions:  { userId: string; username: string }[];
  createdAt: number;
  editedAt:  number | null;
}

export interface DailyUserStats {
  /** My own Passport: distinct profile visitors in 7 days (2026-12-20; null for others, absent from an older server). */
  profileVisitorsWeek?: number | null;
  currentStreak: number;
  bestStreak:    number;
  completed:     number;
  bestProofs:    DailyProof[];
  localPasses?:       { city: { id: number; name: string | null; country?: string | null }; earnedAt: number }[];
  localPassProgress?: DailyLocalPassProgress[];
  /** Limited-edition stamps of special days (Passport "Special stamps"). */
  specialStamps?:     DailySpecialStamp[];
  /** Cities this user is the Pioneer of (the first approved proof ever there). */
  pioneerOf?:         { city: { id: number; name: string | null; country?: string | null }; since: number }[];
  /** "Compared with N countries": the other countries that answered the challenges this user answered. */
  comparedCountries?: number;
  /** V3 polish 6 (absent from an older server): the passport's stats and identity. */
  photos?:         number;
  likesReceived?:  number;
  citiesPlayed?:   number;
  homeCity?:       { id: number; name: string | null; country: string | null } | null;
  memberSince?:    number | null;
  /** The Passport's "Early player · joined before {season}" (a photo before the first real Launch Season), else null. */
  earlyPlayer?:    { season: string } | null;
  /** "Guessed it" (2026-12-10): the season whose teaser answer I guessed. */
  guessedIt?:      { season: string } | null;
  /** The cities (not mine) compared with my photos, the most shared first (12 at most). */
  comparedCities?: { id: number; name: string | null; country: string | null; duels?: number }[];   // duels: shared challenges (V6)
  /** Scoring v2: season medals (top 3 of a finished season), newest first. */
  seasonMedals?: { season: string; rank: number; points: number }[];
  /** Scoring v2: this week's Perfect week (Monday to Sunday), null before v2 is live. */
  week?: { done: number; missed: number; left: number; total: number; earned: boolean; points: number; from: string;
           days: ('done' | 'missed' | 'today' | 'next' | 'off')[] } | null;
  /** Scoring v2: who invited this player ("Invited by @minh"). */
  invitedBy?: { id: string; username: string | null; displayName: string | null; photoUrl: string | null } | null;
}

/** GET /daily/calendar: per day, its theme, whether it was published and my proof's status. */
export interface DailyCalendar {
  today:  string;
  days:   { date: string; theme: DailyTheme | null; special?: DailySpecial | null; published: boolean; myStatus: DailyProofStatus | null }[];
  streak: { current: number; best: number } | null;
}

export interface DailyArchiveItem {
  challenge:    DailyChallenge;
  bestProof:    DailyProof | null;
  twist:        DailyTwist | null;
  priceRange:   DailyPriceRange | null;
  counts:       { world: number; city: number | null; countries?: number };
  pinnedPlaces: number;
  /** The scope's best photos, most voted first (the archive's mosaic). */
  photos?:      { proofId: string; thumbUrl: string | null }[];
  /** My photo's status on it (approved = played); null signed out or when I have none (2026-12-01). */
  myStatus?:    DailyProofStatus | null;
}

export interface DailyArchive {
  scope:   'world' | 'city';
  items:   DailyArchiveItem[];
  hasMore: boolean;
  /** First page, signed in: how many challenges I played (All challenges' collection banner). */
  collection?: { played: number };
}

export interface DailyProofInput {
  selfieUrl?: string | null;   // dual photo: null removes it
  photoUrl?: string;
  caption?:  string | null;
  price?:    { amount: number; currency: string } | null;
  place?:    { lat: number; lng: number; name?: string | null } | null;
  /** V3 place format (V3-02): an existing spot or a new place, plus the device position. */
  spotId?:   string;
  newPlace?: { name: string };
  position?: { lat: number; lng: number };
  /** Photo location privacy: exact (a spot), area (around the neighborhood: only its ~400 m cell is stored), city (not on the Map). */
  locationPrecision?: 'exact' | 'area' | 'city';
  /** V4: the answer ("Prost!", 37, "19:30") and Back home; null clears on an edit. */
  answer?:   string | number | null;
  backHome?: {
    city:    { id: number } | { name: string; country: string };
    answer?: string | number | null;
    price?:  { amount: number; currency: string } | null;
    line?:   string | null;
  } | null;
}

/** A Hilads place near the device, for the proof's place step (GET /daily/places/nearby). */
export interface NearbyPlace {
  id:         string;
  name:       string;
  distanceM:  number;
  proofCount: number;
  themes:     DailyThemeKey[];
  inReview:   boolean;
}

/** Today's played hero (GET /daily/today myStanding): the World podium's order, the points from the scoring config. */
export interface DailyStanding {
  rank: number; likes: number; total: number; onPodium: boolean; toPodium: number;
  leader: { likes: number; city: string | null } | null;
  next: { likes: number; city: string | null } | null;
  points: { proof: number; top1: number; top2: number; top3: number };
}

/** GET /daily/today `hiWorld` (2026-12-26): my photo of today in Hi World. members = the World header's real count. */
export interface HiWorldState {
  shared:    boolean;
  messageId: string | null;
  sharedAt:  number | null;
  newLikes:  number;
  members:   number;
}

/** A Hi World message's photo (2026-12-26): the photo for this viewer, the rank when shared, the challenge's title. */
export interface HiWorldPhoto {
  proof:         DailyProof;
  rank:          number | null;
  total:         number | null;
  challengeI18n: Record<string, string>;
  citiesToday:   number;
}
