<?php

declare(strict_types=1);

// Load only the source classes needed for unit tests.
// We do NOT boot the full routes/app - just the classes under test.
require_once __DIR__ . '/../vendor/autoload.php';

// Minimal stubs for classes that do I/O so unit tests never touch the network or DB.
// The real implementations are in src/ and are loaded via classmap in tests that need them.

// Stub Response so tests can assert it was called without triggering exit().
if (!class_exists('Response')) {
    class Response
    {
        public static ?array $lastPayload = null;
        public static ?int   $lastStatus  = null;

        public static function json(array $data, int $status = 200): void
        {
            self::$lastPayload = $data;
            self::$lastStatus  = $status;
            throw new \RuntimeException('Response::json called with status ' . $status);
        }

        public static function reset(): void
        {
            self::$lastPayload = null;
            self::$lastStatus  = null;
        }
    }
}

// Stub Database so tests can inject a mock PDO without environment variables.
if (!class_exists('Database')) {
    class Database
    {
        private static ?\PDO $pdo = null;

        public static function pdo(): \PDO
        {
            if (self::$pdo === null) {
                throw new \RuntimeException('Database::pdo() called without a PDO instance - inject one via Database::setInstance() first');
            }
            return self::$pdo;
        }

        public static function setInstance(\PDO $pdo): void
        {
            self::$pdo = $pdo;
        }

        public static function reset(): void
        {
            self::$pdo = null;
        }
    }
}

// Load the class under test.
require_once __DIR__ . '/../src/EventRepository.php';

// Daily Challenge - pure helpers under test (no DB access in the tested paths).
require_once __DIR__ . '/../src/R2Uploader.php';
require_once __DIR__ . '/../src/ImageProcessor.php';
require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DailyRules.php';
require_once __DIR__ . '/../src/DailyProofRepository.php';
require_once __DIR__ . '/../src/DailyAdminService.php';
require_once __DIR__ . '/../src/ModerationService.php';
require_once __DIR__ . '/../src/DailyCards.php';
require_once __DIR__ . '/../src/DailyChallengeRepository.php';
require_once __DIR__ . '/../src/DailyModerationService.php';
require_once __DIR__ . '/../src/Places.php';
require_once __DIR__ . '/../src/Spots.php';
require_once __DIR__ . '/../src/AppConfig.php';
require_once __DIR__ . '/../src/SeasonalEvents.php';
require_once __DIR__ . '/../src/WeeklyLeaderboard.php';
require_once __DIR__ . '/../src/PeopleCounts.php';
require_once __DIR__ . '/../src/SpotsAdmin.php';
require_once __DIR__ . '/../src/PlacesMigration.php';
require_once __DIR__ . '/../src/DailyTwistProposals.php';
require_once __DIR__ . '/../src/DailyI18n.php';
require_once __DIR__ . '/../src/DailyPushText.php';
require_once __DIR__ . '/../src/DailyPushes.php';
require_once __DIR__ . '/../src/PushOnce.php';
require_once __DIR__ . '/../src/GuestSignupPush.php';
require_once __DIR__ . '/../src/NewPhotoPush.php';
require_once __DIR__ . '/../src/Members.php';
require_once __DIR__ . '/../src/Waves.php';
require_once __DIR__ . '/../src/GuestLinks.php';
require_once __DIR__ . '/../src/UserSignups.php';
require_once __DIR__ . '/../src/NotificationI18n.php';
require_once __DIR__ . '/../src/PhotoWatch.php';
require_once __DIR__ . '/../src/DailyVotes.php';
require_once __DIR__ . '/../src/PushReach.php';
require_once __DIR__ . '/../src/NextSteps.php';
require_once __DIR__ . '/../src/GuestWelcome.php';
require_once __DIR__ . '/../src/ContestCounter.php';
require_once __DIR__ . '/../src/DailyResults.php';
require_once __DIR__ . '/../src/DailyPoints.php';
require_once __DIR__ . '/../src/DailyPromo.php';
require_once __DIR__ . '/../src/DailyLeaderboard.php';
require_once __DIR__ . '/../src/Cache.php';
require_once __DIR__ . '/../src/Ranks.php';
require_once __DIR__ . '/../src/DailyViewerCache.php';
require_once __DIR__ . '/../src/DailyThemes.php';
require_once __DIR__ . '/../src/DailySpecials.php';
require_once __DIR__ . '/../src/DailyPresence.php';
require_once __DIR__ . '/../src/CityNames.php';
require_once __DIR__ . '/../src/DailyTranslations.php';
require_once __DIR__ . '/../src/DwSeed.php';
require_once __DIR__ . '/../src/DwSlides.php';
require_once __DIR__ . '/../src/DwClips.php';
require_once __DIR__ . '/../src/DwPixabay.php';
require_once __DIR__ . '/../src/DwReaction.php';
require_once __DIR__ . '/../src/DwStudio.php';
require_once __DIR__ . '/../src/Currencies.php';
require_once __DIR__ . '/../src/DailyCompare.php';
require_once __DIR__ . '/../src/DailyBoard.php';
require_once __DIR__ . '/../src/DailyWeb.php';
require_once __DIR__ . '/../src/DailyTour.php';
require_once __DIR__ . '/../src/PhotoComments.php';
require_once __DIR__ . '/../src/PhotoCommentNotify.php';
require_once __DIR__ . '/../src/PhotoRemovedNotify.php';
require_once __DIR__ . '/../src/RemovedPhotos.php';
require_once __DIR__ . '/../src/Polls.php';
require_once __DIR__ . '/../src/AdminFriends.php';
require_once __DIR__ . '/../src/AdminHiAnswers.php';
require_once __DIR__ . '/../src/AdminHiStats.php';
require_once __DIR__ . '/../src/HiWorldPhotos.php';
require_once __DIR__ . '/../src/HiQuestionEvents.php';
require_once __DIR__ . '/../src/HiAnswersI18n.php';
require_once __DIR__ . '/../src/HiAnswers.php';
require_once __DIR__ . '/../src/StoreReview.php';
require_once __DIR__ . '/../src/HiUnread.php';
require_once __DIR__ . '/../src/BotAccountService.php';
require_once __DIR__ . '/../src/HiddenAccounts.php';
require_once __DIR__ . '/../src/MessageButton.php';
require_once __DIR__ . '/../src/PhotoReactions.php';
require_once __DIR__ . '/../src/AdminPushes.php';
require_once __DIR__ . '/../src/AdminNewPlayers.php';
require_once __DIR__ . '/../src/AdminMessages.php';
require_once __DIR__ . '/../src/AdminFriendsStats.php';
require_once __DIR__ . '/../src/AccountFlags.php';
require_once __DIR__ . '/../src/WelcomeShowcase.php';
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
require_once __DIR__ . '/../src/FriendRequestRepository.php';
require_once __DIR__ . '/../src/FriendStreaks.php';
require_once __DIR__ . '/../src/CountryNames.php';
require_once __DIR__ . '/../src/CountryNamesI18n.php';
require_once __DIR__ . '/../src/FriendCountries.php';
require_once __DIR__ . '/../src/WinnerText.php';
require_once __DIR__ . '/../src/WinnerTranslate.php';
require_once __DIR__ . '/../src/WinnerChallenge.php';
require_once __DIR__ . '/../src/WinnerAnnounce.php';
require_once __DIR__ . '/../src/Welcome.php';
require_once __DIR__ . '/../src/AdminHiladsInbox.php';
require_once __DIR__ . '/../src/MessageReactors.php';
require_once __DIR__ . '/../src/DailyIndex.php';
require_once __DIR__ . '/../src/DailyComparisons.php';
require_once __DIR__ . '/../src/DailyDemo.php';
require_once __DIR__ . '/../src/DailyLocalPass.php';
require_once __DIR__ . '/../src/DailyStampLevels.php';
require_once __DIR__ . '/../src/DailyProposals.php';
require_once __DIR__ . '/../src/Request.php';
