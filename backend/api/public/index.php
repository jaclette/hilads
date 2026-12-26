<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

set_exception_handler(function (Throwable $e) {
    $uri     = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $isAdmin = str_starts_with($uri, '/admin');
    error_log('[hilads] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        if ($isAdmin) {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Admin Error</title>'
               . '<style>body{font-family:system-ui,sans-serif;background:#0f0f0f;color:#e0e0e0;padding:40px}'
               . 'h1{color:#f87171;margin-bottom:16px}pre{background:#1a1a1a;border:1px solid #2a2a2a;'
               . 'border-radius:6px;padding:16px;font-size:13px;overflow:auto;white-space:pre-wrap}'
               . 'a{color:#FF7A3C}</style></head><body>'
               . '<h1>Admin Error (500)</h1>'
               . '<pre>' . htmlspecialchars($e->getMessage() . "\n\nin " . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES) . '</pre>'
               . '<p style="margin-top:20px"><a href="/admin">← Dashboard</a></p>'
               . '</body></html>';
        } else {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Internal server error'], JSON_UNESCAPED_UNICODE);
        }
    }
    exit();
});

// Auth uses DB-backed tokens in 'hilads_token' cookie - no PHP sessions needed.

$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ── Admin backoffice ──────────────────────────────────────────────────────────
// Handled before the JSON API path to avoid CORS/Content-Type conflicts.
if (str_starts_with($uri, '/admin')) {
    // Security audit M2: the back office answers on its own domain only (ADMIN_HOSTS, comma-separated; default
    // api.hilads.live), never on the hosting provider's *.onrender.com name, which bypasses whatever protects the
    // domain. Local development (localhost, 127.0.0.1, any port) keeps it.
    $adminHost  = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $adminHosts = array_filter(array_map('trim', explode(',', strtolower((string) (getenv('ADMIN_HOSTS') ?: 'api.hilads.live')))));
    if (!in_array($adminHost, $adminHosts, true) && !in_array($adminHost, ['localhost', '127.0.0.1'], true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        exit();
    }
    $envFile = __DIR__ . '/../.env';
    if (file_exists($envFile)) {
        $vars = @parse_ini_file($envFile);
        if (is_array($vars)) {
            foreach ($vars as $key => $value) {
                putenv("$key=$value");
            }
        }
    }
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../src/Database.php';
    require_once __DIR__ . '/../src/Cache.php';
    require_once __DIR__ . '/../src/DailyViewerCache.php';
    require_once __DIR__ . '/../src/CityRepository.php';
    require_once __DIR__ . '/../src/CityPlacement.php';
    require_once __DIR__ . '/../src/WorldCities.php';
    require_once __DIR__ . '/../src/CityAdmin.php';
    require_once __DIR__ . '/../src/UserRepository.php';
    require_once __DIR__ . '/../src/UsernameService.php';
    require_once __DIR__ . '/../src/BanRepository.php';
    require_once __DIR__ . '/../src/EventRepository.php';
    require_once __DIR__ . '/../src/EventSeriesRepository.php';
    require_once __DIR__ . '/../src/EventRedirectRepository.php';
    require_once __DIR__ . '/../src/Geocoder.php';
    require_once __DIR__ . '/../src/TopicRepository.php';
    // Order matters: ChallengeAcceptanceRepository defines IS_ACTIVE_SQL,
    // which ChallengeRepository's SELECT const references at class-load time.
    require_once __DIR__ . '/../src/ChallengeAcceptanceRepository.php';
    require_once __DIR__ . '/../src/ChallengeRepository.php';
    require_once __DIR__ . '/../src/ChallengeInvitationRepository.php';
    require_once __DIR__ . '/../src/ChallengeProofRepository.php';
    require_once __DIR__ . '/../src/ChallengeProofGeotag.php';
    require_once __DIR__ . '/../src/ChallengePrivacyRepository.php';
    require_once __DIR__ . '/../src/ChallengeParticipantRepository.php';
    require_once __DIR__ . '/../src/ModerationService.php';
    require_once __DIR__ . '/../src/R2Uploader.php';
    require_once __DIR__ . '/../src/ImageProcessor.php';
    // Push broadcast page needs these - both for the page itself and for the
    // deferred dispatch loop that runs after the response flushes.
    // PushBroadcastService::dispatch → NotificationRepository::createUnchecked
    //   → PushService::send (web push) + MobilePushService::send (native).
    // RateLimiter is used directly by admin/push.php to gate broadcasts.
    require_once __DIR__ . '/../src/RateLimiter.php';
    require_once __DIR__ . '/../src/NotificationI18n.php';
    require_once __DIR__ . '/../src/BotAccountService.php';
    require_once __DIR__ . '/../src/HiddenAccounts.php';
    require_once __DIR__ . '/../src/MessageButton.php';
    require_once __DIR__ . '/../src/PhotoReactions.php';
    require_once __DIR__ . '/../src/AdminPushes.php';
    require_once __DIR__ . '/../src/AdminNewPlayers.php';
    require_once __DIR__ . '/../src/AdminMessages.php';
    require_once __DIR__ . '/../src/AdminFriendsStats.php';
    require_once __DIR__ . '/../src/NotificationCategory.php';
    require_once __DIR__ . '/../src/NotificationRepository.php';
    require_once __DIR__ . '/../src/PushService.php';
    require_once __DIR__ . '/../src/MobilePushService.php';
    require_once __DIR__ . '/../src/PushBroadcastService.php';
    require_once __DIR__ . '/../src/MonthlyRankService.php';
    // Campaign auto-share posts a message as @hilads into the city / World channel.
    require_once __DIR__ . '/../src/MessageRepository.php';
    require_once __DIR__ . '/../src/PhotoWatch.php';
    require_once __DIR__ . '/../src/WorldRepository.php';
    require_once __DIR__ . '/../src/DailyClock.php';
    require_once __DIR__ . '/../src/DailyRules.php';
    require_once __DIR__ . '/../src/DailyProofRepository.php';
    require_once __DIR__ . '/../src/DailyChallengeRepository.php';
    require_once __DIR__ . '/../src/DailyAdminService.php';
    require_once __DIR__ . '/../src/AccountFlags.php';
    require_once __DIR__ . '/../src/DbRateLimiter.php';
    require_once __DIR__ . '/../src/Reports.php';
    require_once __DIR__ . '/../src/PushReach.php';
    require_once __DIR__ . '/../src/NextSteps.php';
    require_once __DIR__ . '/../src/GuestWelcome.php';
    require_once __DIR__ . '/../src/ContestCounter.php';
    require_once __DIR__ . '/../src/EmailVerification.php';
    require_once __DIR__ . '/../src/EmailClaim.php';
    require_once __DIR__ . '/../src/DailyEmail.php';
    require_once __DIR__ . '/../src/PushOnce.php';
    require_once __DIR__ . '/../src/GuestSignupPush.php';
    require_once __DIR__ . '/../src/Members.php';
    require_once __DIR__ . '/../src/Waves.php';
    require_once __DIR__ . '/../src/Hi.php';
    require_once __DIR__ . '/../src/GuestLinks.php';
    require_once __DIR__ . '/../src/UserSignups.php';
    require_once __DIR__ . '/../src/DailyCards.php';
    require_once __DIR__ . '/../src/DailyDemo.php';
    require_once __DIR__ . '/../src/DailyNotify.php';
    require_once __DIR__ . '/../src/PhotoComments.php';
    require_once __DIR__ . '/../src/PhotoCommentNotify.php';
    require_once __DIR__ . '/../src/PhotoRemovedNotify.php';
    require_once __DIR__ . '/../src/RemovedPhotos.php';
    require_once __DIR__ . '/../src/Polls.php';
    require_once __DIR__ . '/../src/DailyModerationService.php';
    require_once __DIR__ . '/../src/Places.php';
    require_once __DIR__ . '/../src/Spots.php';
    require_once __DIR__ . '/../src/AppConfig.php';
    require_once __DIR__ . '/../src/SeasonalEvents.php';
    require_once __DIR__ . '/../src/WeeklyLeaderboard.php';
    require_once __DIR__ . '/../src/Ranks.php';
    require_once __DIR__ . '/../src/ScoreWin.php';
    require_once __DIR__ . '/../src/PeopleCounts.php';
    require_once __DIR__ . '/../src/SpotsAdmin.php';
    require_once __DIR__ . '/../src/PlacesMigration.php';
    require_once __DIR__ . '/../src/DailyTwistProposals.php';
    require_once __DIR__ . '/../src/DailyI18n.php';
    require_once __DIR__ . '/../src/Ordinal.php';
    require_once __DIR__ . '/../src/DailyPushText.php';
    require_once __DIR__ . '/../src/NotificationPreferencesRepository.php';
    require_once __DIR__ . '/../src/DailyPushes.php';
    require_once __DIR__ . '/../src/NewPhotoPush.php';
    require_once __DIR__ . '/../src/ProfileNudge.php';
    require_once __DIR__ . '/../src/EmailNudge.php';
    require_once __DIR__ . '/../src/PeopleSeen.php';
    require_once __DIR__ . '/../src/ProfileViews.php';
    require_once __DIR__ . '/../src/HiQuestionsI18n.php';
    require_once __DIR__ . '/../src/HiShare.php';
    require_once __DIR__ . '/../src/HiWorldPhotos.php';
    require_once __DIR__ . '/../src/HiUnread.php';
    require_once __DIR__ . '/../src/WelcomeShowcase.php';
    require_once __DIR__ . '/../src/HiAnswersI18n.php';
    require_once __DIR__ . '/../src/HiAnswers.php';
    require_once __DIR__ . '/../src/StoreReview.php';
    require_once __DIR__ . '/../src/DailyLeaderboard.php';
    require_once __DIR__ . '/../src/DailyThemes.php';
    require_once __DIR__ . '/../src/DailySpecials.php';
    require_once __DIR__ . '/../src/DailyPresence.php';
    require_once __DIR__ . '/../src/CityNames.php';
    require_once __DIR__ . '/../src/Currencies.php';
    require_once __DIR__ . '/../src/DailyCompare.php';
    require_once __DIR__ . '/../src/DailyTranslations.php';
    require_once __DIR__ . '/../src/DwSeed.php';
    require_once __DIR__ . '/../src/DwSlides.php';
    require_once __DIR__ . '/../src/DwClips.php';
    require_once __DIR__ . '/../src/DwPixabay.php';
    require_once __DIR__ . '/../src/DwReaction.php';
    require_once __DIR__ . '/../src/DwRace.php';
    require_once __DIR__ . '/../src/DwWhere.php';
    require_once __DIR__ . '/../src/DwMoment.php';
    require_once __DIR__ . '/../src/DwStudio.php';
    require_once __DIR__ . '/../src/DailyBoard.php';
    require_once __DIR__ . '/../src/DailyWeb.php';
    require_once __DIR__ . '/../src/DailyTour.php';
    require_once __DIR__ . '/../src/DailyIndex.php';
    require_once __DIR__ . '/../src/DailyComparisons.php';
    require_once __DIR__ . '/../src/AnalyticsService.php';
    require_once __DIR__ . '/../src/PlayerAnalytics.php';
    require_once __DIR__ . '/../src/DailyLocalPass.php';
    require_once __DIR__ . '/../src/DailyProposals.php';
    require_once __DIR__ . '/../src/DailyDrop.php';
    require_once __DIR__ . '/../src/DailyVotes.php';
    require_once __DIR__ . '/../src/DailyResults.php';
    require_once __DIR__ . '/../src/DailyPoints.php';
    require_once __DIR__ . '/../src/Scoring.php';
    require_once __DIR__ . '/../src/DailySeasons.php';
    require_once __DIR__ . '/../src/Invites.php';
    require_once __DIR__ . '/../src/Contest.php';
    require_once __DIR__ . '/../src/ContestPhotos.php';
    require_once __DIR__ . '/../src/ContestSeasons.php';
    require_once __DIR__ . '/../src/ContestTrip.php';
    require_once __DIR__ . '/../src/ContestNotify.php';
    require_once __DIR__ . '/../src/ContestTeaser.php';
    require_once __DIR__ . '/../src/ContestTeaserStats.php';
    require_once __DIR__ . '/../src/ContestBonus.php';
    require_once __DIR__ . '/../src/ContestInvites.php';
    require_once __DIR__ . '/../src/TeaserFunnel.php';
    require_once __DIR__ . '/../src/AppReach.php';
    require_once __DIR__ . '/../src/JoinPreview.php';
    require_once __DIR__ . '/../src/EmailCode.php';
    require_once __DIR__ . '/../src/CountryNames.php';
    require_once __DIR__ . '/../src/AdminSeen.php';
    require_once __DIR__ . '/../src/AdminFriends.php';
    require_once __DIR__ . '/../src/AdminHiAnswers.php';
    require_once __DIR__ . '/../src/AdminHiStats.php';
    require_once __DIR__ . '/../src/FriendStreaks.php';
    require_once __DIR__ . '/../src/CountryNamesI18n.php';
    require_once __DIR__ . '/../src/FriendCountries.php';
    require_once __DIR__ . '/../src/WinnerText.php';
    require_once __DIR__ . '/../src/WinnerTranslate.php';
    require_once __DIR__ . '/../src/HiQuestionTranslate.php';
    require_once __DIR__ . '/../src/WinnerChallenge.php';
    require_once __DIR__ . '/../src/ConversationRepository.php';
    require_once __DIR__ . '/../src/WinnerAnnounce.php';
    require_once __DIR__ . '/../src/Welcome.php';
    require_once __DIR__ . '/../src/WelcomeTranslate.php';
    require_once __DIR__ . '/../src/AdminHiladsInbox.php';
    require_once __DIR__ . '/../src/TeaserAlerts.php';
    require_once __DIR__ . '/../src/ArrivalAlerts.php';
    require_once __DIR__ . '/../src/PromoSeed.php';
    require_once __DIR__ . '/../src/PromoPlanner.php';
    require_once __DIR__ . '/../src/Retention.php';
    require_once __DIR__ . '/../src/AccountPurge.php';
    require_once __DIR__ . '/../src/PrivacyRetention.php';
    require_once __DIR__ . '/../src/ProfileCard.php';
    require_once __DIR__ . '/../src/PublicPassport.php';
    require_once __DIR__ . '/../src/DailyStanding.php';
    require_once __DIR__ . '/../src/DailyStampLevels.php';
    require_once __DIR__ . '/../src/HiQuestions.php';
    require_once __DIR__ . '/../src/HiQuestionEvents.php';
require_once __DIR__ . '/../src/HiQuestions.php';
require_once __DIR__ . '/../src/HiQuestionEvents.php';
    require_once __DIR__ . '/../src/ScoringReport.php';
    require_once __DIR__ . '/../src/DailyPromo.php';
    require_once __DIR__ . '/../src/Teasers.php';
    require_once __DIR__ . '/../src/AdminAuth.php';
    require_once __DIR__ . '/../src/AdminDashboard.php';
    require_once __DIR__ . '/../src/AdminSignups.php';
    require_once __DIR__ . '/../src/AdminFirstSession.php';
    require_once __DIR__ . '/../src/AdminScreens.php';
    require_once __DIR__ . '/../src/AdminScreenTime.php';
    require_once __DIR__ . '/../src/AdminDailyStats.php';
    require_once __DIR__ . '/../src/AdminComments.php';
    require_once __DIR__ . '/../src/AdminWaves.php';
    require_once __DIR__ . '/../src/AdminGrowth.php';
    require_once __DIR__ . '/../src/AdminRegulars.php';
    require_once __DIR__ . '/../admin/boot.php';
    exit;
}
// ─────────────────────────────────────────────────────────────────────────────

if ($method === 'GET' && $uri === '/health') {
    // Fast path - no DB, no bootstrap. Render just needs 200 to pass the deploy check.
    // (The .htaccess rewrite sends /health → health.php before this ever runs,
    //  but this fallback keeps the endpoint working even if .htaccess is bypassed.)
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"status":"ok","service":"hilads-api"}';
    exit();
}

// CORS_ORIGINS env var overrides the hard-coded list (comma-separated, no spaces).
// e.g. CORS_ORIGINS=https://hilads.live,https://hilads.vercel.app
$allowedOrigins = getenv('CORS_ORIGINS')
    ? array_filter(explode(',', getenv('CORS_ORIGINS')))
    : ['https://hilads.live', 'https://hilads.vercel.app'];

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;

if ($origin !== null && in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}

header('Access-Control-Allow-Headers: Content-Type, X-Platform, X-Themes, X-Scoring, X-Guest-Key');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');   // PATCH: message edits (the web's preflight refused them)
// The web sends X-Guest-Key on every call (a custom header: a preflight); browsers keep the answer this long.
header('Access-Control-Max-Age: 600');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit();
}

header('Content-Type: application/json; charset=utf-8');

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) {
        foreach ($vars as $key => $value) {
            putenv("$key=$value");
        }
    }
}

// Buffer output so fastcgi_finish_request() reliably flushes the full response
// before any post-response deferred work runs.
ob_start();

require_once __DIR__ . '/../vendor/autoload.php';

// Guard: initialize Sentry only once per FPM worker process.
// Without this, \Sentry\init() runs on every request - it re-registers error
// handlers, creates a new Hub/Client, and registers shutdown functions each time.
// define() persists for the lifetime of the worker process.
if (getenv('SENTRY_DSN') && !defined('SENTRY_INITIALIZED')) {
    define('SENTRY_INITIALIZED', true);
    \Sentry\init([
        'dsn'                => getenv('SENTRY_DSN'),
        'environment'        => getenv('APP_ENV') ?: 'production',
        'traces_sample_rate' => 0.0, // disable performance tracing overhead
    ]);
}

require_once __DIR__ . '/../src/Storage.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Cache.php';
require_once __DIR__ . '/../src/DailyViewerCache.php';
require_once __DIR__ . '/../src/UserRepository.php';
require_once __DIR__ . '/../src/AuthService.php';
require_once __DIR__ . '/../src/UsernameService.php';
require_once __DIR__ . '/../src/BanRepository.php';

require_once __DIR__ . '/../src/Response.php';
require_once __DIR__ . '/../src/Router.php';
require_once __DIR__ . '/../src/Request.php';
require_once __DIR__ . '/../src/RateLimiter.php';
require_once __DIR__ . '/../src/NicknameGenerator.php';
require_once __DIR__ . '/../src/CityRepository.php';
require_once __DIR__ . '/../src/CityPlacement.php';
require_once __DIR__ . '/../src/WorldCities.php';
require_once __DIR__ . '/../src/CityAdmin.php';
require_once __DIR__ . '/../src/PresenceRepository.php';
require_once __DIR__ . '/../src/MessageRepository.php';
    require_once __DIR__ . '/../src/PhotoWatch.php';
require_once __DIR__ . '/../src/WorldRepository.php';
require_once __DIR__ . '/../src/MentionService.php';
require_once __DIR__ . '/../src/EventRepository.php';
require_once __DIR__ . '/../src/EventSeriesRepository.php';
require_once __DIR__ . '/../src/EventRedirectRepository.php';
require_once __DIR__ . '/../src/LinkPreviewService.php';
require_once __DIR__ . '/../src/Geocoder.php';
require_once __DIR__ . '/../src/ParticipantRepository.php';
require_once __DIR__ . '/../src/TopicRepository.php';
// ChallengeAcceptanceRepository loads first because ChallengeRepository's
// private const SELECT references its IS_ACTIVE_SQL constant at class-load
// time. Flipping the order yields a "class not found" fatal during
// parse-time constant evaluation.
require_once __DIR__ . '/../src/ChallengeAcceptanceRepository.php';
require_once __DIR__ . '/../src/ChallengeRepository.php';
require_once __DIR__ . '/../src/ChallengeInvitationRepository.php';
require_once __DIR__ . '/../src/ChallengeProofRepository.php';
require_once __DIR__ . '/../src/ChallengeProofGeotag.php';
require_once __DIR__ . '/../src/ChallengePrivacyRepository.php';
require_once __DIR__ . '/../src/ChallengeParticipantRepository.php';
require_once __DIR__ . '/../src/ModerationService.php';
require_once __DIR__ . '/../src/VibeRepository.php';
require_once __DIR__ . '/../src/ConversationRepository.php';
require_once __DIR__ . '/../src/FriendRequestRepository.php';
require_once __DIR__ . '/../src/BlockRepository.php';
require_once __DIR__ . '/../src/NotificationI18n.php';
require_once __DIR__ . '/../src/BotAccountService.php';
require_once __DIR__ . '/../src/HiddenAccounts.php';
require_once __DIR__ . '/../src/MessageButton.php';
require_once __DIR__ . '/../src/PhotoReactions.php';
require_once __DIR__ . '/../src/AdminPushes.php';
require_once __DIR__ . '/../src/AdminNewPlayers.php';
require_once __DIR__ . '/../src/AdminMessages.php';
require_once __DIR__ . '/../src/AdminFriendsStats.php';
require_once __DIR__ . '/../src/NotificationCategory.php';
require_once __DIR__ . '/../src/NotificationRepository.php';
require_once __DIR__ . '/../src/NotificationPreferencesRepository.php';
require_once __DIR__ . '/../src/PushBroadcastService.php';
require_once __DIR__ . '/../src/PushService.php';
require_once __DIR__ . '/../src/MobilePushService.php';
require_once __DIR__ . '/../src/R2Uploader.php';
require_once __DIR__ . '/../src/ImageProcessor.php';
require_once __DIR__ . '/../src/TicketmasterImporter.php';
require_once __DIR__ . '/../src/UserBadgeService.php';
require_once __DIR__ . '/../src/UserResource.php';
require_once __DIR__ . '/../src/AnalyticsService.php';
require_once __DIR__ . '/../src/PlayerAnalytics.php';
require_once __DIR__ . '/../src/MonthlyRankService.php';
require_once __DIR__ . '/../src/DbRateLimiter.php';
require_once __DIR__ . '/../src/PushOnce.php';
require_once __DIR__ . '/../src/GuestSignupPush.php';
require_once __DIR__ . '/../src/Members.php';
require_once __DIR__ . '/../src/Waves.php';
require_once __DIR__ . '/../src/Hi.php';
require_once __DIR__ . '/../src/GuestLinks.php';
require_once __DIR__ . '/../src/UserSignups.php';
require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyRules.php';
require_once __DIR__ . '/../src/DailyProofRepository.php';
require_once __DIR__ . '/../src/DailyChallengeRepository.php';
require_once __DIR__ . '/../src/DailyAdminService.php';
require_once __DIR__ . '/../src/AccountFlags.php';
require_once __DIR__ . '/../src/DailyCards.php';
require_once __DIR__ . '/../src/DailyDemo.php';
require_once __DIR__ . '/../src/DailyNotify.php';
require_once __DIR__ . '/../src/PhotoComments.php';
require_once __DIR__ . '/../src/PhotoCommentNotify.php';
require_once __DIR__ . '/../src/PhotoRemovedNotify.php';
require_once __DIR__ . '/../src/RemovedPhotos.php';
require_once __DIR__ . '/../src/Polls.php';
require_once __DIR__ . '/../src/DailyModerationService.php';
require_once __DIR__ . '/../src/Places.php';
require_once __DIR__ . '/../src/Spots.php';
require_once __DIR__ . '/../src/AppConfig.php';
require_once __DIR__ . '/../src/SeasonalEvents.php';
require_once __DIR__ . '/../src/WeeklyLeaderboard.php';
require_once __DIR__ . '/../src/Ranks.php';
require_once __DIR__ . '/../src/ScoreWin.php';
require_once __DIR__ . '/../src/PeopleCounts.php';
require_once __DIR__ . '/../src/SpotsAdmin.php';
require_once __DIR__ . '/../src/PlacesMigration.php';
require_once __DIR__ . '/../src/DailyTwistProposals.php';
require_once __DIR__ . '/../src/DailyI18n.php';
require_once __DIR__ . '/../src/Ordinal.php';
require_once __DIR__ . '/../src/DailyPushText.php';
require_once __DIR__ . '/../src/DailyPushes.php';
require_once __DIR__ . '/../src/NewPhotoPush.php';
require_once __DIR__ . '/../src/ProfileNudge.php';
require_once __DIR__ . '/../src/EmailNudge.php';
require_once __DIR__ . '/../src/PeopleSeen.php';
require_once __DIR__ . '/../src/ProfileViews.php';
require_once __DIR__ . '/../src/HiQuestionsI18n.php';
require_once __DIR__ . '/../src/HiShare.php';
require_once __DIR__ . '/../src/HiWorldPhotos.php';
require_once __DIR__ . '/../src/HiUnread.php';
require_once __DIR__ . '/../src/WelcomeShowcase.php';
require_once __DIR__ . '/../src/HiAnswersI18n.php';
require_once __DIR__ . '/../src/HiAnswers.php';
require_once __DIR__ . '/../src/StoreReview.php';
require_once __DIR__ . '/../src/DailyLeaderboard.php';
require_once __DIR__ . '/../src/DailyThemes.php';
require_once __DIR__ . '/../src/DailySpecials.php';
require_once __DIR__ . '/../src/DailyPresence.php';
require_once __DIR__ . '/../src/CityNames.php';
require_once __DIR__ . '/../src/Currencies.php';
require_once __DIR__ . '/../src/DailyCompare.php';
require_once __DIR__ . '/../src/DailyTranslations.php';
require_once __DIR__ . '/../src/DwSeed.php';
require_once __DIR__ . '/../src/DwSlides.php';
require_once __DIR__ . '/../src/DwClips.php';
require_once __DIR__ . '/../src/DwPixabay.php';
require_once __DIR__ . '/../src/DwReaction.php';
require_once __DIR__ . '/../src/DwRace.php';
require_once __DIR__ . '/../src/DwWhere.php';
require_once __DIR__ . '/../src/DwMoment.php';
require_once __DIR__ . '/../src/DwStudio.php';
require_once __DIR__ . '/../src/DailyBoard.php';
require_once __DIR__ . '/../src/DailyWeb.php';
require_once __DIR__ . '/../src/DailyTour.php';
require_once __DIR__ . '/../src/DailyIndex.php';
require_once __DIR__ . '/../src/DailyComparisons.php';
require_once __DIR__ . '/../src/DailyLocalPass.php';
require_once __DIR__ . '/../src/DailyProposals.php';
require_once __DIR__ . '/../src/DailyDrop.php';
require_once __DIR__ . '/../src/DailyVotes.php';
require_once __DIR__ . '/../src/DailyResults.php';
require_once __DIR__ . '/../src/DailyPoints.php';
require_once __DIR__ . '/../src/Scoring.php';
require_once __DIR__ . '/../src/DailySeasons.php';
require_once __DIR__ . '/../src/Invites.php';
require_once __DIR__ . '/../src/Contest.php';
require_once __DIR__ . '/../src/ContestPhotos.php';
require_once __DIR__ . '/../src/ContestSeasons.php';
require_once __DIR__ . '/../src/ContestTrip.php';
require_once __DIR__ . '/../src/ContestNotify.php';
require_once __DIR__ . '/../src/ContestTeaser.php';
require_once __DIR__ . '/../src/ContestTeaserStats.php';
require_once __DIR__ . '/../src/ContestBonus.php';
require_once __DIR__ . '/../src/ContestInvites.php';
require_once __DIR__ . '/../src/EmailCode.php';
require_once __DIR__ . '/../src/TeaserFunnel.php';
require_once __DIR__ . '/../src/AppReach.php';
require_once __DIR__ . '/../src/JoinPreview.php';
require_once __DIR__ . '/../src/CountryNames.php';
require_once __DIR__ . '/../src/AdminSeen.php';
require_once __DIR__ . '/../src/AdminFriends.php';
require_once __DIR__ . '/../src/AdminHiAnswers.php';
require_once __DIR__ . '/../src/AdminHiStats.php';
require_once __DIR__ . '/../src/FriendStreaks.php';
require_once __DIR__ . '/../src/CountryNamesI18n.php';
require_once __DIR__ . '/../src/FriendCountries.php';
require_once __DIR__ . '/../src/WinnerText.php';
require_once __DIR__ . '/../src/WinnerTranslate.php';
require_once __DIR__ . '/../src/HiQuestionTranslate.php';
require_once __DIR__ . '/../src/WinnerChallenge.php';
require_once __DIR__ . '/../src/WinnerAnnounce.php';
require_once __DIR__ . '/../src/Welcome.php';
require_once __DIR__ . '/../src/WelcomeTranslate.php';
require_once __DIR__ . '/../src/AdminHiladsInbox.php';
require_once __DIR__ . '/../src/MessageReactors.php';
require_once __DIR__ . '/../src/TeaserAlerts.php';
require_once __DIR__ . '/../src/ArrivalAlerts.php';
require_once __DIR__ . '/../src/PromoSeed.php';
require_once __DIR__ . '/../src/PromoPlanner.php';
require_once __DIR__ . '/../src/Retention.php';
require_once __DIR__ . '/../src/AccountPurge.php';
require_once __DIR__ . '/../src/PrivacyRetention.php';
require_once __DIR__ . '/../src/ProfileCard.php';
require_once __DIR__ . '/../src/PublicPassport.php';
require_once __DIR__ . '/../src/DailyStanding.php';
require_once __DIR__ . '/../src/DailyStampLevels.php';
require_once __DIR__ . '/../src/HiQuestions.php';
require_once __DIR__ . '/../src/HiQuestionEvents.php';
require_once __DIR__ . '/../src/DailyPromo.php';
require_once __DIR__ . '/../src/Teasers.php';
require_once __DIR__ . '/../src/GuestIdentity.php';
require_once __DIR__ . '/../src/WsTicket.php';
require_once __DIR__ . '/../src/InternalGate.php';
require_once __DIR__ . '/../src/Uploads.php';
require_once __DIR__ . '/../src/Reports.php';
require_once __DIR__ . '/../src/PushReach.php';
require_once __DIR__ . '/../src/NextSteps.php';
require_once __DIR__ . '/../src/GuestWelcome.php';
require_once __DIR__ . '/../src/ContestCounter.php';
require_once __DIR__ . '/../src/EmailVerification.php';
require_once __DIR__ . '/../src/EmailClaim.php';
require_once __DIR__ . '/../src/DailyEmail.php';

$router = new Router();

require_once __DIR__ . '/../routes/api.php';

// Security audit H6: a write to the API from a browser must come from one of our own pages. The session cookie is
// SameSite=Lax, and here, defence in depth: a POST / PUT / PATCH / DELETE whose Origin is not ours (or, with no Origin,
// a browser that says the request is cross-site) is refused. The apps send no Origin: unaffected.
if (str_starts_with($uri, '/api/') && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if (($origin !== null && !in_array($origin, $allowedOrigins, true)) || ($origin === null && $fetchSite === 'cross-site')) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Cross-site request refused', 'code' => 'cross_site']);
        exit();
    }
}

// Every guest id a handler reads is the caller's PUBLIC id (security audit C1): the key presented in X-Guest-Key or,
// from an older app, in guestId, is turned into it here, once; a retired key gets 403.
if (str_starts_with($uri, '/api/')) {
    GuestIdentity::apply();
}

// Security audit M3: /internal/* take their secret in a header, never in the URL (src/InternalGate.php).
if (InternalGate::concerns($uri)) {
    $internalKey = (string) (getenv('MIGRATION_KEY') ?: '');
    $denied = InternalGate::decide($uri, $_SERVER, $_GET, $internalKey, (string) (getenv('CRON_TOKEN') ?: ''));
    if ($denied !== null) {
        http_response_code($denied[0]);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $denied[1]]);
        exit();
    }
    // The routes' own (older) checks read ?key=: the gate vouched for the caller, they pass.
    $_GET['key'] = $internalKey;
}

// Apps from before the update screen get 426 when "Block old apps" is on (Admin › App versions).
AppConfig::guardOldApp($uri);

$router->dispatch($method, $uri);
