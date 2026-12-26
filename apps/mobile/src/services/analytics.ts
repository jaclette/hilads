/**
 * Analytics service - PostHog backed.
 *
 * Keeps the same track() / identifyUser() API so all existing callers
 * continue to work without changes.
 *
 * Dev: logs to console only (PostHog disabled).
 * Prod: fires directly to PostHog EU cloud.
 */

import PostHog from 'posthog-react-native';
import * as Device from 'expo-device';
import { runtimeInfo } from '@/lib/appVersion';

// ── Event catalogue ───────────────────────────────────────────────────────────

export type AnalyticsEvent =
  | 'app_open'
  | 'welcome_shown'                 // { entry: trip | guest_welcome | settings | passport | other } the welcome screen after sign-up
  | 'welcome_line_tapped'           // { line: post | world | profile, entry }
  | 'welcome_closed'                // { how: x | later, entry }
  | 'welcome_notify_tapped'         // { result }
  | 'app_update_on_resume'          // { away_min } back from the background, restarting into an update
  | 'app_launched'                  // { native_ms, update_id, embedded, emergency, first_launch, critical, check_mode } once per start of our code
  | 'update_check_started'          // { source: launch | resume, result: available | none | error, check_ms } sent once the result is known
  | 'update_downloaded'             // { source, result: downloaded | nothing | rollback | error | cut, ms }
  | 'update_applied'                // { from, to, via: launch | resume } the code changed since the last launch
  | 'first_screen_shown'            // { screen, native_ms, boot_ms, total_ms }
  | 'launch_abandoned'              // { phase: check | download | other, waited_ms, at } a native start that never reached our code
  | 'update_gate_restart'           // { first_launch, critical, ms } 2.3.1: the update screen restarted into the update
  | 'update_gate_gave_up'           // { first_launch, critical, ms } 2.3.1: 10 s passed, the player goes on with the code they have
  | 'likes_thanks_tapped'           // { others } "Say thanks to…" in the photo viewer opened by the likes card
  | 'translate_open'
  | 'text_menu_opened'
  | 'poll_shown'
  | 'poll_voted'
  | 'poll_followup_answered'
  | 'poll_tell_more'
  | 'landing_viewed'
  | 'clicked_join_city'
  | 'clicked_sign_up'
  | 'clicked_sign_in'
  | 'landing_joined'
  | 'joined_city'
  | 'city_selected'
  | 'event_opened'
  | 'event_created'
  | 'topic_opened'
  | 'challenge_opened'
  | 'challenge_created'
  | 'challenge_inspiration_create'
  | 'challenge_inspiration_open'
  | 'challenge_accepted'
  | 'challenge_validated'
  | 'challenge_unvalidated'
  | 'challenge_take_on'
  | 'calendar_day_tapped'
  | 'past_archive_opened'
  | 'past_archive_range'
  | 'dm_opened'
  | 'dm_sent'
  | 'dm_image_sent'
  | 'notification_opened'
  | 'notification_action'
  | 'notification_clicked'
  | 'notifications_opened'
  | 'auth_gate_viewed'
  | 'profile_access_blocked'
  | 'push_permission_granted'
  | 'push_permission_denied'
  | 'auth_signup'
  | 'guest_signup_prompted'   // V3-11: the sign-up sheet opened, { action }
  | 'guest_signup_completed'  // V3-11: auth finished from the sheet, { action, method }
  | 'auth_login'
  | 'auth_logout'
  | 'user_authenticated'
  | 'viewed_profile'
  // Per-feature GPS permission funnel (requested only at feature use).
  | 'gps_permission_requested'
  | 'gps_permission_granted'
  | 'gps_permission_denied'
  | 'gps_city_corrected'
  | 'here_change'                 // Today: "Not in Saigon? Change" (ok: placed by GPS)
  // First-launch IP city detection (no GPS prompt).
  | 'first_launch_ip_detection_started'
  | 'first_launch_ip_detection_resolved'
  | 'first_launch_ip_detection_failed'
  | 'first_launch_city_picker_shown'
  | 'first_launch_city_selected'
  // World channel.
  | 'world_channel_viewed'
  | 'quiet_city_card_shown'
  | 'quiet_city_card_tapped'
  | 'system_message_generated'
  // Daily Challenge (props: challenge_date, city, is_local + per-event fields).
  | 'daily_challenge_viewed'
  | 'daily_proof_started'
  | 'daily_proof_step'
  | 'daily_proof_failed'
  | 'daily_proof_left'
  // The camera step, measured (owner, 2026-12-21): opened, permission asked / answered, closed without a shot,
  // photo taken, retake, Settings opened after a refusal, and the app sent to the background during the photo flow.
  | 'daily_proof_camera_opened'
  | 'daily_proof_camera_permission_asked'
  | 'daily_proof_camera_permission'
  | 'daily_proof_camera_closed'
  | 'daily_proof_viewfinder_ready'   // { ms, phase, facing, attempt } the dual camera's preview opened, ms since it was asked for
  | 'daily_proof_camera_slow'       // { phase, facing } not ready after 3 s: "Starting the camera…" shown
  | 'daily_proof_camera_error'      // { phase, stage: mount | capture | timeout, message }
  | 'daily_proof_camera_retry'      // { phase, attempt } "Try again" tapped
  | 'daily_proof_dual_ready'        // { ms } the selfie's front camera opened
  | 'daily_proof_dual_failed'       // { reason: timeout | mount | capture, turned_off }
  // Friends (2026-12-23, docs/mockups/friend-requests.html)
  | 'friends_entry_tapped'          // { entry: hi | notifications | passport, what: requests | sent | friends | tile | row | strip }
  | 'friends_request_accepted'      // { where: hi | notifications | notification_row | passport | friends_screen | push | profile }
  | 'friends_request_declined'      // { where }
  | 'friends_request_cancelled'     // { where }
  | 'friends_list_opened'           // { tab: friends | requests | sent, from }
  | 'friends_say_hi'                // { where }: the confirmation's Say hi
  // Friends today and streaks (2026-12-23).
  | 'friends_bar_shown'             // { friends, posted }
  | 'friends_bubble_tapped'         // { friend_posted, me_posted, streak }
  | 'friends_side_by_side_opened'   // { streak, source }
  | 'friends_share_tapped'          // { streak }
  | 'friend_nudge_sent'             // { where, streak }
  | 'friend_posted_push_opened'     // { type }
  | 'friend_suggestion_add_tapped'  // { where, reason }
  // Friends ranking and friends' country stamps (2026-12-23).
  | 'friends_ranking_opened'        // { friends, tab, period }
  | 'passport_friends_opened'       // { stamps, countries }
  | 'friend_stamp_empty_tapped'     // { country }
  | 'plus_shown'                    // { where }
  | 'plus_chip_tapped'              // { country }
  | 'plus_button_tapped'            // {}
  | 'friend_stamp_new'              // { country }
  | 'daily_proof_photo_taken'
  | 'daily_proof_retake'
  | 'daily_proof_settings_opened'
  | 'daily_proof_backgrounded'
  | 'daily_proof_draft_restored'
  | 'photo_rules_shown'
  | 'how_it_works_shown'
  | 'whats_hilads_shown'        // { source: celebration | settings | today | link }
  | 'whats_hilads_tap'          // { target: locals | travelers | everywhere | map | trip, source }
  | 'whats_hilads_play'         // { source }
  | 'how_it_works_choice'
  | 'daily_proof_posted'
  | 'daily_push_permission'
  | 'push_ask_shown' | 'push_ask_accepted' | 'push_ask_refused' | 'push_ask_system_shown' | 'push_ask_granted' | 'push_ask_denied' | 'push_ask_settings_opened'
  | 'daily_notification_opened'
  // Sharing (SPEC 9.14): { content_type, source } + share_completed { channel, activity? }; link_opened { content_type, utm_source }.
  // Share card redo: share_opened (the panel), share_template_selected { template, method }, share_target { channel, template },
  // share_link_visit { from, template } when a share card's link opens the app (the web landing sends its own).
  | 'share_started'
  | 'share_completed'
  | 'share_opened'
  | 'share_template_selected'
  | 'share_target'
  | 'share_link_visit'
  | 'link_opened'
  // Same challenge. Different worlds (SPEC 10.11): daily_proof_posted { compare_type }, back_home_added { has_answer, has_price, has_line }.
  | 'back_home_added'
  | 'world_board_viewed'
  | 'world_teaser_tapped'
  // Yesterday around the world (SPEC 10.7): opened { source }, slide_viewed { city }, completed, shared.
  | 'world_tour_opened'
  | 'world_tour_slide_viewed'
  | 'world_tour_completed'
  | 'today_stories_opened'
  | 'map_play_here'
  | 'today_stories_completed'
  | 'world_tour_shared'
  // Today's photos (the feed): opened { source, pinned }, tab { tab }, viewed { index, city, tab }, challenge_opened.
  | 'daily_photos_opened'
  | 'daily_photos_tab'
  | 'daily_photos_viewed'
  | 'daily_photos_challenge_opened'
  // Today's country stories and mosaic: story { country, unseen }, tile { country }, play { has_photos }.
  | 'today_countries_story'
  | 'today_countries_tile'
  | 'hi_answer_posted'          // { source: city | world } an answer to the question of the day (shared in World, 2026-12-20)
  | 'hi_answer_reply'           // { where: city | world } a reply under a shared answer
  | 'hi_answer_like'            // { where: city | world } a ❤️ on a shared answer
  | 'hi_shared_line_opened'     // "Also shared in World" under my answer, tapped
  | 'profile_visitors_opened'   // { source: notification | profile_row } the Profile visitors screen (2026-12-20)
  | 'profile_visitors_wave'     // { new } a wave sent from it
  | 'likes_list_opened'         // { surface, own, count } who liked a photo (2026-12-21: any photo)
  | 'likes_list_profile_opened' // { surface, own } a profile opened from it
  | 'likes_list_wave'           // { surface, own } a wave sent from it (wave_sent carries source: likes)
  // The day's winner sets a challenge (2026-12-22). winner_challenge_approved is the server's (Admin › Proposals).
  | 'winner_screen_shown'       // { place, status } the full-screen celebration, once per right
  | 'winner_form_opened'        // { place, status }
  | 'winner_example_tapped'     // { example }  (2026-12-23)
  | 'winner_trial_line_shown'   // { target }  (2026-12-23)
  | 'winner_dm_button_tapped'   // @hilads's message: Write my challenge (2026-12-23)
  | 'welcome_button_tapped'     // { action: challenge | profile } @jaclette's welcome message (2026-12-26)
  | 'message_button_shown'      // { dest, kind, done } the action button under a welcome / @hilads message (2026-12-26)
  | 'message_button_tapped'     // { dest, kind, done }
  | 'today_played_card_shown'   // { rank, likes, new_likes, state } Today's played card (2026-12-26)
  | 'hi_world_share_shown'      // { state: behind | ahead | plain, rank, likes } Today's "Share in Hi World" block shown (2026-12-26)
  | 'hi_world_share_tapped'     // { state, rank, likes } its button
  | 'hi_world_share_opened'     // { new_likes } the "Shared in Hi World" band's Open
  | 'hi_world_photo_liked'      // { on } Like on a photo in Hi World
  | 'hi_world_photo_comment'    // Comment on a photo in Hi World
  | 'hi_world_photo_opened'     // the photo opened full screen
  | 'hi_world_photo_cities'     // "See the N cities that played today"
  | 'today_played_card_tapped'  // { rank, likes, new_likes }
  | 'today_played_see_photo'    // { rank, likes, new_likes }
  | 'today_played_likers_opened' // { likes, new_likes }
  | 'photo_reaction_tapped'     // { emoji, on } 🔥 😍 😂 on a photo, a reaction (2026-12-26)
  | 'photo_reactions_opened'    // { own } who reacted
  | 'hi_unread_groups_shown'    // { groups, city, world } Hi shown with new messages in a group (2026-12-26)
  | 'hi_group_row_tapped'       // { scope, unread, count } a group row on Hi
  | 'hi_reply_card_shown'       // { kind: reply | mention, scope, more }
  | 'hi_reply_card_reply'       // { kind, scope } Reply: the chat on that message, the reply ready
  | 'hi_reply_card_open'        // { kind, scope } Open the chat
  | 'hi_reply_card_more'        // { more } and N more → notifications
  | 'hi_reply_card_closed'      // { kind, scope }
  | 'winner_news_profile'       // World winner line: the name tapped { kind }
  | 'winner_news_photo'         // World winner line: the photo tapped
  | 'winner_news_today'         // World "set by" line: Today tapped
  | 'reactions_list_opened'       // who reacted to a chat message { place, from, message_id, count } (2026-12-23)
  | 'reactions_list_profile_opened' // a row of that list { place, message_id }
  | 'photo_picker_opened'          // the photo library { place: profile|chat|dm, attempt } (2026-12-24)
  | 'photo_picker_picked'
  | 'photo_picker_cancelled'
  | 'photo_picker_failed'          // { place, attempt, error }
  | 'winner_challenge_sent'     // { theme, length, place, again }
  | 'winner_live_card_shown'    // { photos, countries } the author's live card on their day
  | 'winner_share_tapped'       // { photos, countries }
  | 'privacy_profile_views_changed' // { on, source: settings | visitors_screen } "Show when I check a profile"
  | 'hi_opened_newcomers'       // { newcomers, dot } Hi opened from the header button showing the gold newcomers badge (2026-12-20)
  | 'welcome_sent'              // { source: hi_row | people_just_landed | people_list } a welcome to a new player (2026-12-20)
  | 'hi_newcomers_see_all'      // { total } "+k See all" in the Chats newcomers row
  | 'today_more_cities'        // { remaining, shown } "N more cities played" tapped (2026-12-20)
  | 'today_yesterday_opened'   // Today, nobody played yet: yesterday's challenge header → its comparison
  | 'today_pile_swipe'
  | 'today_played_stats'          // the played ticket's likes + comments row, tapped (opens my photo, its comments)
  | 'today_countries_play'
  | 'today_countries_all'
  | 'today_countries_sort'
  // Navigation: tab_pressed { from, to } (the $screen events come from trackScreen)
  | 'tab_pressed'
  | 'city_chat_opened'          // { source, mentions }: Hi from Today (no longer a tab)
  | 'hi_question_answer'        // { scope }: Answer on the Hi question of the day
  | 'hi_question_seen'          // { place: hi_bar | city_chat | world_chat, day, city_id, city, country, question_id } once per player, day and place (2026-12-23)
  | 'hi_answer_started'         // { place, entry: hi_bar | question_card | reply_menu | link | other, first, day, city_id… } the reply box opened on the question
  // V6
  | 'ranks_viewed'
  | 'ranks_ghost_tapped'
  | 'how_it_works_opened' | 'how_it_works_viewed' | 'how_it_works_cta' | 'how_it_works_card'
  | 'invite_viewed' | 'invite_opened'
  | 'contest_viewed' | 'contest_joined' | 'contest_prize_viewed' | 'contest_ranking_viewed'
  // The campaign's Trip tab (2026-11-26): { section, phase, test } / { section, via: tap|swipe|cta, phase } / { cta, section, phase }
  | 'trip_viewed' | 'trip_section_viewed' | 'trip_cta' | 'trip_notify' | 'trip_banner_action' | 'teaser_viewed' | 'teaser_guess' | 'teaser_results_viewed' | 'teaser_in' | 'teaser_in_open' | 'teaser_carried' | 'signup_sheet_shown' | 'signup_method_chosen' | 'signup_email_submitted' | 'signup_code_sent' | 'signup_code_entered' | 'signup_account_created' | 'signup_failed' | 'signup_not_now' | 'email_confirm_shown' | 'email_confirm_ask_shown' | 'email_confirm_ask' | 'email_confirm_open' | 'email_confirm_code_sent' | 'email_confirmed' | 'email_confirm_failed' | 'email_changed' | 'celebration_shown' | 'celebration_username_changed' | 'celebration_notify_tapped' | 'celebration_play_tapped' | 'celebration_share_tapped' | 'trip_invite_progress_tapped' | 'celebration_closed' | 'signup_done_today' | 'teaser_share' | 'teaser_rules_open' | 'teaser_reveal_viewed' | 'contest_preregistered' | 'join_share_clicked' | 'join_share_completed' | 'ranks_scope' | 'guest_reminder_shown' | 'guest_reminder_tapped' | 'guest_reminder_dismissed' | 'guest_reminder_account_created'
  // The post's success screen (2026-11-26): the map link, See how the world played, the points chip { points, milestone }.
  | 'proof_sent_map' | 'proof_sent_world' | 'proof_sent_points'
  | 'away_card_opened'
  | 'away_card_more'
  | 'photo_comment_inline'
  | 'rivals_opened'
  | 'rival_challenge_shared'
  | 'map_surprise'
  // Map → World (2026-12-19): { source: empty_banner | few_spots_subtitle | end_of_list | selector | empty_panel, city }; and the "Back to {city}" pill used.
  | 'map_world_switch' | 'map_back_to_city'
  | 'propose_card_tapped'
  | 'propose_card_hidden'
  | 'map_sheet_snap'
  | 'challenge_bubble_tapped'
  | 'challenge_cta_tapped'
  // The Hilads Index (SPEC 10.9): viewed { source, week }, shared { card }.
  | 'index_viewed'
  | 'index_shared'
  | 'index_carousel_swiped'
  | 'index_opened'
  | 'index_search_used'
  | 'two_cities_compared'
  | 'vote_cast'
  | 'vote_prompt_shown'
  | 'daily_twist_proposed'
  | 'daily_map_opened'
  | 'daily_leaderboard_viewed'
  | 'daily_week_strip_used'
  | 'daily_theme_filter_used'
  | 'daily_local_pass_earned'
  | 'daily_proposal_started'
  | 'daily_proposal_submitted'
  | 'daily_link_opened'
  // V3-07: the map of spots (SPEC 9.13)
  | 'map_viewed'
  | 'map_filter_used'
  | 'plan_opened'             // { source }: a Hi plan opened from the Map's Plans list
  | 'map_first_spot_tapped'
  | 'map_view_switched'
  | 'map_city_bubble_tapped'
  | 'map_load_failed'
  | 'map_load_retry'
  | 'map_load_slow'             // { kind: fly | find } past 8 s, still waiting (2026-12-19)
  | 'map_bubble_loaded'         // { spots, ms } a tapped city bubble's spots arrived
  | 'map_bubble_failed'         // { ms, status } a tapped city bubble's request failed
  // Profile completion (2026-12-19): the Profile edit screen opened {source, focus}, a first photo / bio saved {source}, the Passport card closed {photo, bio, times}.
  | 'profile_edit_opened' | 'profile_photo_added' | 'profile_bio_added' | 'profile_completion_dismissed' | 'profile_home_city_set'
  | 'next_step_shown' | 'next_step_tapped' | 'next_step_completed' | 'next_step_closed' | 'next_step_all_done'
  | 'guest_welcome_shown' | 'guest_welcome_tapped' | 'guest_welcome_closed' | 'guest_welcome_stopped' | 'guest_welcome_account_created'
  | 'map_area_tapped'        // a neighborhood photo area on the Map (props: count)
  | 'map_area_legend_dismissed' // the Map's one-time neighbourhood circles legend, closed
  | 'map_list_sorted'
  | 'spot_opened'
  // V3-08: the place-based proof (SPEC 9.13)
  | 'place_picker_opened'
  | 'place_picked'
  | 'proof_too_far'
  | 'photo_reported'        // a Daily or chat photo reported (props: kind, reason)
  | 'stamp_earned'
  // The points reward's victory screen (2026-11-07).
  | 'score_win_shown'
  | 'score_win_ranks'
  | 'score_win_share'
  | 'challenge_shared'          // { challengeId }
  | 'city_search_pick'          // { geonameId, cityId, created }: a GeoNames city picked in Switch city
  | 'here_set'                  // { cityId, how: 'pick' | 'gps' }: "I'm here" set from Switch city
  | 'city_switch_proposed'      // { from, to }: GPS says the user is in another city
  | 'city_switch_accepted'
  | 'city_switch_declined'
  // Members screen + Wave 👋 (2026-11-28)
  | 'members_viewed'            // { scope: city | world }
  | 'members_search'            // { scope, length }
  | 'members_filter'            // { filter, scope }
  | 'members_city_filter'       // { cityId }: the World narrowed to one city
  | 'wave_sent'                 // { source, back }
  | 'wave_returned'             // { source }: a wave that answered theirs (mutual)
  // Hi: one place for conversations and people (2026-11-30)
  | 'hi_opened'                 // { view, unread, dot, member }
  | 'hi_view'                   // { view: chats | people }
  | 'hi_search'                 // { length }
  | 'hi_compose'
  | 'hi_search_opened'          // the header search icon (2026-12-01)
  | 'archive_card_opened'       // All challenges: a past challenge's card { date }
  | 'archive_today_opened'      // All challenges: today's card or the collection banner { source }
  | 'archive_theme'             // All challenges: a theme chip { theme }
  | 'archive_view'              // All challenges: Cards | Month { view }
  | 'archive_month_day'         // All challenges › Month: a day tapped { date, played }
  | 'archive_month_nav'         // All challenges › Month: previous / next { month }
  | 'today_week_play'           // Today: the week card's "Play today" button
  | 'today_all_challenges'      // Today: the All challenges card
  | 'today_hero_share'          // Today's played hero: Share my photo / Share the challenge (2026-12-03)
  | 'hi_question_ask_friend'    // Hi: the answered card's Ask a friend (only answer so far)
  | 'passport_tab'              // Passport: a tab chosen (stamps | progress | mine)
  | 'passport_play'             // Passport: Play today's challenge from an empty state
  | 'hi_search_recent'          // a recent search tapped (critique fix 7)
  | 'hi_bubble_tap'             // { type: new | city | world | person | see_all, here?: bool }
  | 'hi_question_swipe'         // { to: city | world, via: swipe | dot }
  | 'hi_question_answer_tap'    // { scope, state: answer | see_answers | open_chat | preview }
  // The Hi question, new format (2026-12-24, app/hi-question.tsx)
  // Rate Hilads (2026-12-24, features/review)
  | 'likes_card_shown'          // { likes, countries, n_countries }
  | 'likes_card_tapped'         // { likes, day: today or past }
  | 'review_requested'          // { moment: likes_card | won_day | friend_streak } the store's window was called
  | 'rate_settings_tapped'      // {} Settings › Rate Hilads (the store page)
  | 'feedback_sent'             // {length} Settings › Send feedback (2026-12-26)
  | 'hi_q_seen'                 // { kind, answered, entry }
  | 'hi_q_choice_tapped'        // { choice }
  | 'hi_q_answer_sent'          // { kind, words, changed, choice }
  | 'hi_q_react_shown'          // { kind, answers, first, own_country_only }
  | 'hi_q_reaction_sent'        // { kind, changed, same_country }
  | 'hi_q_react_skipped'        // { kind }
  | 'hi_q_board_opened'         // { countries }
  | 'hi_q_country_opened'       // { country }
  | 'hi_q_board_shared'         // { countries }
  | 'hi_people_scope'           // { scope }
  | 'hi_city_opened'            // { source, unread, mentions }: the city chat opened from Hi
  | 'hi_world_opened'           // { source, unread, mentions }
  | 'plan_join'                 // { source }: a plan joined from Hi (server joined_event counts them all)
  | 'profile_from_people'       // { source }: a profile opened from Hi › People or its search
  | 'chat_muted'                // { kind: city | world | plan | dm, muted }
  | 'channel_message_sent'      // { scope: city | world | plan }
  | 'hi_signup_card';           // { reason }: a guest tapped "Create my account" in Hi

type Payload = Record<string, string | number | boolean | undefined | null>;

// ── Shared context (auto-merged into every capture) ───────────────────────────

let _ctx: Payload = {};

export function setAnalyticsContext(ctx: Payload): void {
  _ctx = { ..._ctx, ...ctx };
}

// ── PostHog singleton ─────────────────────────────────────────────────────────

// No analytics from dev builds, nor from simulators / emulators (release builds run there for QA:
// ~25k events with $is_emulator before 2026-12-04).
const ANALYTICS_OFF = __DEV__ || !Device.isDevice;

const posthog = new PostHog('phc_zz4Q6VJETesgBUkeKe8a9asUwbra9qGXgw4ff6zPTxLM', {
  host: 'https://eu.i.posthog.com',
  disabled: ANALYTICS_OFF,
});
// Every event (the automatic Application Opened too) says which build, runtime and update this phone runs
// (2026-12-14, Admin › App versions).
try { void posthog.register(runtimeInfo()).catch(() => {}); } catch { /* analytics never breaks the app */ }

// ── Public API ────────────────────────────────────────────────────────────────

export function track(event: AnalyticsEvent, payload?: Payload): void {
  if (__DEV__) {
     
    console.log('[analytics]', event, { ..._ctx, ...payload });
    return;
  }
  posthog.capture(event, { platform: 'mobile', ..._ctx, ...payload });
}

/** A screen view (`$screen`, `$screen_name` = the route pattern, e.g. "daily/[date]"). Sent by
 *  useScreenTracking on every route change; web sends the same event with its own screen names. */
export function trackScreen(name: string, payload?: Payload): void {
  if (__DEV__) {
     
    console.log('[analytics] screen', name, payload ?? '');
    return;
  }
  posthog.screen(name, { platform: 'mobile', ..._ctx, ...payload } as Parameters<typeof posthog.screen>[1]);
}

/** PostHog person properties are JSON values: drop the undefined keys a Payload may carry. */
function withoutUndefined(p: Payload): Record<string, string | number | boolean | null> {
  const out: Record<string, string | number | boolean | null> = {};
  for (const [k, v] of Object.entries(p)) if (v !== undefined) out[k] = v;
  return out;
}

export function identifyUser(id: string, props?: Payload): void {
  if (__DEV__) {
     
    console.log('[analytics] identify', id, props ?? '');
    return;
  }
  posthog.identify(id, props && withoutUndefined(props));
}

export function resetAnalytics(): void {
  _ctx = {};
  if (!__DEV__) posthog.reset();
}

/**
 * The campaign behind an Android install (Play Install Referrer, first launch): an event, plus
 * person properties set once (install_source, install_utm_*), so sign-ups and photos can be
 * split by the ad or link that brought the install. iOS gives the app no referrer.
 */
export function trackInstallAttribution(attr: Record<string, string>): void {
  const once: Record<string, string> = { install_source: attr.install_source };
  for (const [k, v] of Object.entries(attr)) if (k.startsWith('utm_')) once['install_' + k] = v;
  if (ANALYTICS_OFF) {
    if (__DEV__) console.log('[analytics] install_attributed', attr);
    return;
  }
  posthog.capture('install_attributed', { platform: 'mobile', ...attr, $set_once: once });
}
