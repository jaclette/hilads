<?php

declare(strict_types=1);

// Admin backoffice bootstrap.
// Loaded from public/index.php when URI starts with /admin.

$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Static files of the back office (CSS, JS), no session needed.
if (str_starts_with($uri, '/admin/assets/')) {
    require __DIR__ . '/assets.php';
    exit;
}

session_name('hilads_admin');
session_set_cookie_params([
    'lifetime' => 0,          // session cookie (browser close = logout)
    'path'     => '/admin',
    'secure'   => isset($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
    'httponly' => true,
    'samesite' => 'Strict',
]);
// Sessions in the database (admin_sessions) so a deploy no longer signs everyone out; the
// file sessions stay only until migrate.php has created the table.
try {
    if (Database::pdo()->query("SELECT to_regclass('admin_sessions') IS NOT NULL")->fetchColumn()) {
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_set_save_handler(new AdminSessionHandler(), true);
    }
} catch (\Throwable $e) {
    error_log('[admin] database sessions unavailable: ' . $e->getMessage());
}
session_start();


require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/flash.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ui.php';

// Every change is audited: handlers log their own lines; this catches the ones that don't.
if ($method === 'POST') {
    register_shutdown_function('admin_audit_fallback');
}

// Ops timezone: all admin timestamps (When / Created / Last) and the per-day
// activity buckets render in Saigon time, not UTC.
date_default_timezone_set('Asia/Ho_Chi_Minh');

// ── Avatar upload helper ───────────────────────────────────────────────────────
// Validates and uploads an avatar $_FILES entry to R2.
// Returns the public URL string, null if no file was selected, or throws
// RuntimeException with a user-friendly message on validation/upload failure.
function admin_upload_avatar(?array $file): ?string
{
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new \RuntimeException(match($file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Avatar exceeds server size limit.',
            UPLOAD_ERR_PARTIAL => 'Avatar upload was interrupted. Please try again.',
            default            => 'Avatar upload failed (error code ' . $file['error'] . ').',
        });
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        throw new \RuntimeException('Invalid avatar upload.');
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        throw new \RuntimeException('Avatar must be under 5 MB.');
    }

    $finfo    = new \finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);
    $allowed  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    if (!array_key_exists($mimeType, $allowed)) {
        throw new \RuntimeException('Avatar must be a JPEG, PNG, or WebP image.');
    }

    $imageInfo = @getimagesize($file['tmp_name']);
    if (!$imageInfo || empty($imageInfo[0]) || empty($imageInfo[1])) {
        throw new \RuntimeException('Invalid image file.');
    }
    if ($imageInfo[0] > 6000 || $imageInfo[1] > 6000) {
        throw new \RuntimeException('Avatar dimensions too large (max 6000×6000 px).');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mimeType];
    return \R2Uploader::put($file['tmp_name'], $filename, $mimeType);
}

// Simple admin router
if ($uri === '/admin' || $uri === '/admin/') {
    require __DIR__ . '/dashboard.php';

} elseif ($uri === '/admin/login') {
    require __DIR__ . '/login.php';

} elseif ($uri === '/admin/login/code') {
    require __DIR__ . '/login_code.php';

} elseif ($uri === '/admin/login/setup') {
    require __DIR__ . '/login_setup.php';

} elseif ($uri === '/admin/account') {
    require __DIR__ . '/account.php';

} elseif ($uri === '/admin/account/2fa') {
    require __DIR__ . '/account_2fa.php';

} elseif ($uri === '/admin/account/verify') {
    require __DIR__ . '/account_verify.php';

} elseif ($uri === '/admin/settings' || $uri === '/admin/settings/admins') {
    require __DIR__ . '/settings_admins.php';
} elseif ($uri === '/admin/settings/notifications') {
    require __DIR__ . '/settings_notifications.php';

} elseif ($uri === '/admin/audit') {
    require __DIR__ . '/audit.php';

} elseif ($uri === '/admin/danger') {
    require __DIR__ . '/danger.php';

} elseif ($uri === '/admin/search') {
    require __DIR__ . '/search.php';

} elseif ($uri === '/admin/logout' && $method === 'POST') {
    require __DIR__ . '/logout.php';

} elseif ($uri === '/admin/users') {
    require __DIR__ . '/users.php';

} elseif ($uri === '/admin/users/regulars.csv') {
    admin_require_login();
    require_once __DIR__ . '/_regulars.php';
    regulars_csv((string) ($_GET['list'] ?? 'top'));

} elseif ($uri === '/admin/users/create') {
    require __DIR__ . '/user_create.php';

} elseif (preg_match('#^/admin/users/([^/]+)/flags$#', $uri, $m) && $method === 'POST') {
    $userId = $m[1];
    require __DIR__ . '/user_flags.php';

} elseif (preg_match('#^/admin/users/([^/]+)/edit$#', $uri, $m)) {
    $userId = $m[1];
    require __DIR__ . '/user_edit.php';

} elseif (preg_match('#^/admin/users/([^/]+)/delete$#', $uri, $m)) {
    $userId = $m[1];
    require __DIR__ . '/user_delete.php';

} elseif (preg_match('#^/admin/users/([^/]+)/roles$#', $uri, $m)) {
    $userId = $m[1];
    require __DIR__ . '/user_roles.php';

} elseif ($uri === '/admin/topics') {
    require __DIR__ . '/topics.php';

} elseif ($uri === '/admin/topics/create') {
    require __DIR__ . '/topic_create.php';

} elseif (preg_match('#^/admin/topics/([a-zA-Z0-9]+)/edit$#', $uri, $m)) {
    $topicId = $m[1];
    require __DIR__ . '/topic_edit.php';

} elseif (preg_match('#^/admin/topics/([a-zA-Z0-9]+)/delete$#', $uri, $m) && $method === 'POST') {
    $topicId = $m[1];
    require __DIR__ . '/topic_delete.php';

} elseif ($uri === '/admin/messages/welcome') {
    require __DIR__ . '/welcome.php';

} elseif ($uri === '/admin/messages/hilads') {
    require __DIR__ . '/hilads_inbox.php';

} elseif ($uri === '/admin/messages') {
    require __DIR__ . '/messages.php';

} elseif (preg_match('#^/admin/messages/([a-zA-Z0-9]+)/delete$#', $uri, $m) && $method === 'POST') {
    $messageId = $m[1];
    require __DIR__ . '/message_delete.php';

} elseif (preg_match('#^/admin/messages/([a-zA-Z0-9]+)/hard-delete$#', $uri, $m) && $method === 'POST') {
    $messageId = $m[1];
    require __DIR__ . '/message_hard_delete.php';

} elseif ($uri === '/admin/photos') {
    require __DIR__ . '/photos.php';

} elseif ($uri === '/admin/comments') {
    require __DIR__ . '/comments.php';

} elseif ($uri === '/admin/waves') {
    require __DIR__ . '/waves.php';

} elseif ($uri === '/admin/growth') {
    require __DIR__ . '/growth.php';

} elseif ($uri === '/admin/friends') {
    require __DIR__ . '/friends.php';

} elseif ($uri === '/admin/photo-file') {
    require __DIR__ . '/photo_file.php';

} elseif ($uri === '/admin/launch-season/export') {
    require __DIR__ . '/contest_export.php';

} elseif ($uri === '/admin/launch-season') {
    require __DIR__ . '/contest.php';

} elseif ($uri === '/admin/hi-questions') {
    require __DIR__ . '/hi_questions.php';

} elseif ($uri === '/admin/first-session') {
    require __DIR__ . '/first_session.php';
} elseif ($uri === '/admin/screens') {
    require __DIR__ . '/screens.php';
} elseif ($uri === '/admin/reviews') {
    require __DIR__ . '/reviews.php';

} elseif ($uri === '/admin/polls') {
    require __DIR__ . '/polls.php';

} elseif ($uri === '/admin/scoring' && $method === 'POST') {
    require __DIR__ . '/scoring_save.php';

} elseif ($uri === '/admin/scoring') {
    require __DIR__ . '/scoring.php';

} elseif ($uri === '/admin/badges') {
    admin_require_login();
    admin_badges_json();

} elseif ($uri === '/admin/arrivals/recent') {
    require __DIR__ . '/arrivals_recent.php';

} elseif ($uri === '/admin/arrivals') {
    require __DIR__ . '/arrivals.php';

} elseif ($uri === '/admin/ip') {
    require __DIR__ . '/ip.php';

} elseif ($uri === '/admin/bans') {
    require __DIR__ . '/bans.php';

} elseif ($uri === '/admin/bans/add' && $method === 'POST') {
    require __DIR__ . '/ban_add.php';

} elseif (preg_match('#^/admin/bans/(\d+)/unban$#', $uri, $m) && $method === 'POST') {
    $banId = (int) $m[1];
    require __DIR__ . '/ban_unban.php';

} elseif ($uri === '/admin/campaigns' || $uri === '/admin/campaigns/create') {
    require __DIR__ . '/campaign_create.php';

// ── Different Worlds by Hilads (video series studio) ───────────────────────
} elseif ($uri === '/admin/worlds') {
    require __DIR__ . '/worlds.php';

} elseif ($uri === '/admin/worlds/settings') {
    require __DIR__ . '/worlds_settings.php';

} elseif ($uri === '/admin/worlds/api') {
    require __DIR__ . '/worlds_api.php';

} elseif (preg_match('#^/admin/worlds/(\d+)$#', $uri, $m)) {
    $worldsTopicId = (int) $m[1];
    require __DIR__ . '/worlds_topic.php';

// ── Daily Challenge back office ─────────────────────────────────────────────
} elseif ($uri === '/admin/daily') {
    require __DIR__ . '/daily.php';

} elseif ($uri === '/admin/daily/today') {
    require __DIR__ . '/daily_today.php';

} elseif ($uri === '/admin/daily/reserve') {
    require __DIR__ . '/daily_reserve.php';

} elseif ($uri === '/admin/daily/proposals') {
    require __DIR__ . '/daily_proposals.php';

} elseif ($uri === '/admin/daily/spots') {
    require __DIR__ . '/daily_spots.php';

} elseif ($uri === '/admin/daily/spots/review') {
    require __DIR__ . '/daily_spots_review.php';

} elseif ($uri === '/admin/daily/spots/new') {
    require __DIR__ . '/daily_spot_new.php';

} elseif ($uri === '/admin/daily/picks') {
    require __DIR__ . '/daily_picks.php';

} elseif ($uri === '/admin/daily/spots/geocode') {
    require __DIR__ . '/daily_spots_geocode.php';

} elseif ($uri === '/admin/daily/spots/migration') {
    require __DIR__ . '/daily_spots_migration.php';

} elseif (preg_match('#^/admin/daily/spots/([a-f0-9]{16})$#', $uri, $m)) {
    $spotId = $m[1];
    require __DIR__ . '/daily_spot.php';

} elseif ($uri === '/admin/daily/specials') {
    require __DIR__ . '/daily_specials.php';

} elseif ($uri === '/admin/daily/events') {
    require __DIR__ . '/daily_events.php';

} elseif ($uri === '/admin/promo') {
    require __DIR__ . '/promo_planner.php';

} elseif ($uri === '/admin/teasers') {
    require __DIR__ . '/teasers.php';

} elseif ($uri === '/admin/daily/promo') {
    require __DIR__ . '/daily_promo.php';

} elseif ($uri === '/admin/daily/import') {
    require __DIR__ . '/daily_import.php';

} elseif ($uri === '/admin/daily/covers') {
    require __DIR__ . '/daily_covers.php';

} elseif ($uri === '/admin/daily/translations') {
    require __DIR__ . '/daily_translations.php';

} elseif ($uri === '/admin/daily/log') {
    require __DIR__ . '/daily_log.php';

} elseif ($uri === '/admin/daily/stats') {
    require __DIR__ . '/daily_stats.php';

} elseif ($uri === '/admin/daily/new') {
    $dailyId = null;
    require __DIR__ . '/daily_edit.php';

} elseif (preg_match('#^/admin/daily/([a-f0-9]{16})$#', $uri, $m)) {
    $dailyId = $m[1];
    require __DIR__ . '/daily_edit.php';

} elseif ($uri === '/admin/challenges') {
    require __DIR__ . '/challenges.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/submissions$#', $uri, $m)) {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_submissions.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/pick-winner$#', $uri, $m) && $method === 'POST') {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_pick_winner.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/delete$#', $uri, $m) && $method === 'POST') {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_delete.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/proof/replace$#', $uri, $m) && $method === 'POST') {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_proof_replace.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/proof/([a-f0-9]+)/delete$#', $uri, $m) && $method === 'POST') {
    // Per-photo delete for a GROUP photo-proof contest (one submission of many).
    $challengeId = $m[1];
    $proofId     = $m[2];
    require __DIR__ . '/challenge_proof_delete_one.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/proof/delete$#', $uri, $m) && $method === 'POST') {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_proof_delete.php';

} elseif (preg_match('#^/admin/challenges/([a-f0-9]+)/edit$#', $uri, $m)) {
    $challengeId = $m[1];
    require __DIR__ . '/challenge_edit.php';

} elseif ($uri === '/admin/reports') {
    require __DIR__ . '/reports.php';

} elseif (preg_match('#^/admin/reports/(\d+)/status$#', $uri, $m) && $method === 'POST') {
    $reportId = (int) $m[1];
    require __DIR__ . '/report_status.php';

} elseif (preg_match('#^/admin/reports/(\d+)/ban-guest$#', $uri, $m) && $method === 'POST') {
    $reportId = (int) $m[1];
    require __DIR__ . '/report_ban_guest.php';

} elseif ($uri === '/admin/events') {
    require __DIR__ . '/events.php';

} elseif ($uri === '/admin/scores/reset-all' && $method === 'POST') {
    require __DIR__ . '/scores_reset.php';

} elseif ($uri === '/admin/ranks/recalc-all' && $method === 'POST') {
    require __DIR__ . '/ranks_recalc.php';

} elseif ($uri === '/admin/thumbs/backfill' && $method === 'POST') {
    require __DIR__ . '/thumbs_backfill.php';

} elseif ($uri === '/admin/email') {
    require __DIR__ . '/email.php';

} elseif ($uri === '/admin/push') {
    require __DIR__ . '/push.php';

} elseif ($uri === '/admin/game-settings') {
    require __DIR__ . '/game_settings.php';

} elseif ($uri === '/admin/app-versions') {
    require __DIR__ . '/app_versions.php';

} elseif ($uri === '/admin/cities') {
    require __DIR__ . '/cities.php';

} elseif ($uri === '/admin/cities/suburbs') {
    require __DIR__ . '/city_suburbs.php';

} elseif (preg_match('#^/admin/cities/(city_\d+)$#', $uri, $m)) {
    $cityId = $m[1];
    require __DIR__ . '/city_edit.php';

} elseif (preg_match('#^/admin/cities/(city_\d+)/merge$#', $uri, $m)) {
    $cityId = $m[1];
    require __DIR__ . '/city_merge.php';

} elseif ($uri === '/admin/events/create') {
    require __DIR__ . '/event_create.php';

} elseif (preg_match('#^/admin/api/cities/(\d+)/members$#', $uri, $m) && $method === 'GET') {
    admin_require_login();
    $cId  = (int) $m[1];
    $city = CityRepository::findById($cId);
    if (!$city) { http_response_code(404); echo '[]'; exit; }
    $ck   = 'city_' . $cId;
    $stmt = Database::pdo()->prepare("
        SELECT DISTINCT u.id, u.display_name
        FROM users u
        LEFT JOIN user_city_memberships m ON m.user_id = u.id AND m.channel_id = :ck
        WHERE u.deleted_at IS NULL
          AND (m.channel_id IS NOT NULL
               OR LOWER(TRIM(COALESCE(u.home_city, ''))) = LOWER(TRIM(:cn)))
        ORDER BY u.display_name ASC
        LIMIT 100
    ");
    $stmt->execute([':ck' => $ck, ':cn' => $city['name']]);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;

} elseif (preg_match('#^/admin/events/([a-zA-Z0-9]+)/edit$#', $uri, $m)) {
    $eventId = $m[1];
    require __DIR__ . '/event_edit.php';

} elseif (preg_match('#^/admin/events/([a-zA-Z0-9]+)/delete$#', $uri, $m) && $method === 'POST') {
    $eventId = $m[1];
    require __DIR__ . '/event_delete.php';

} else {
    http_response_code(404);
    admin_head('Not Found');
    echo '<div class="admin-main"><h1 class="page-title">404 Not Found</h1>';
    echo '<p style="color:var(--faint)">The page you\'re looking for doesn\'t exist.</p>';
    echo '<p style="margin-top:12px"><a href="/admin" class="btn btn-secondary btn-sm">← Dashboard</a></p>';
    echo '</div>';
    admin_foot();
}
