<?php

declare(strict_types=1);

admin_require_login();

/**
 * Admin push notification broadcast page.
 *
 * GET  /admin/push          → render form + history
 * POST /admin/push          → action=count|test|send (form-encoded, CSRF protected)
 * POST /admin/push (search) → action=search_user, AJAX-style JSON response
 *
 * Auth: admin_require_login() above; the sender is the signed-in admin account
 * (admin_actor) + remote IP.
 */

// ── Constants ────────────────────────────────────────────────────────────────

const PUSH_TITLE_MAX = 80;
const PUSH_BODY_MAX  = 200;

// Common deep-link presets for the dropdown. Custom path field overrides.
const PUSH_DEEP_LINK_PRESETS = [
    ''                    => 'Open the app (default)',
    '/notifications'      => 'Notifications screen',
    '/(tabs)/now'         => 'Now feed (mobile tab)',
    '/(tabs)/me'          => 'Profile / Me tab',
    '/messages'           => 'Messages / conversations',
    '/friend-requests'    => 'Friend requests inbox',
    '/upcoming-events'    => 'Upcoming events',
];

// ── Helpers ──────────────────────────────────────────────────────────────────

function admin_push_username(): string
{
    return admin_actor();
}

function admin_push_test_user_id(): ?string
{
    $id = trim((string) (getenv('ADMIN_TEST_USER_ID') ?: ''));
    return $id !== '' ? $id : null;
}

function admin_push_remote_ip(): ?string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    // INET column type - accept ipv4/ipv6, drop weird proxy chains.
    return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
}

/**
 * Cities the broadcast form's dropdown shows. Reuses the same source the
 * mobile / web clients use - no second source of truth.
 */
function admin_push_cities(): array
{
    return CityRepository::all();
}

/**
 * Pulls the audience filter shape out of $_POST. Returns [type, filter].
 * Validates so we never pass garbage into PushBroadcastService.
 */
function admin_push_parse_audience(): array
{
    $type = (string) ($_POST['audience_type'] ?? 'all');
    switch ($type) {
        case 'all':
            return ['all', []];
        case 'all_installs':
            return ['all_installs', []];
        case 'old_app':
            return ['old_app', []];
        case 'city':
            $channelId = (int) ($_POST['city_channel_id'] ?? 0);
            if ($channelId <= 0) admin_die('City audience requires a valid channelId.');
            return ['city', ['channelId' => $channelId]];
        case 'user':
            $userId = trim((string) ($_POST['user_id'] ?? ''));
            if (!preg_match('/^[a-f0-9]{32}$/', $userId)) {
                admin_die('User audience requires a valid 32-hex userId.');
            }
            return ['user', ['userId' => $userId]];
        default:
            admin_die('Unknown audience_type: ' . htmlspecialchars($type));
    }
}

/**
 * Letterbox an image onto a 2:1 dark canvas (contain, centered). Android's
 * big-picture notification crops to ~2:1 and would clip a portrait image; fitting
 * the WHOLE image on a 2:1 canvas guarantees nothing is cut off. Returns the path
 * to a temp JPEG, or null if GD is unavailable / the source can't be decoded.
 */
function admin_letterbox_2to1(string $srcPath, string $mime): ?string
{
    if (!extension_loaded('gd')) return null;
    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($srcPath),
        'image/png'  => @imagecreatefrompng($srcPath),
        'image/webp' => @imagecreatefromwebp($srcPath),
        default      => null,
    };
    if (!$src) return null;
    $sw = imagesx($src); $sh = imagesy($src);
    if ($sw < 1 || $sh < 1) { imagedestroy($src); return null; }

    $cw = 1080; $ch = 540;                              // 2:1 canvas
    $canvas = imagecreatetruecolor($cw, $ch);
    $bg = imagecolorallocate($canvas, 0x16, 0x13, 0x10); // app dark surface
    imagefilledrectangle($canvas, 0, 0, $cw, $ch, $bg);

    $scale = min($cw / $sw, $ch / $sh);                 // contain
    $dw = max(1, (int) round($sw * $scale));
    $dh = max(1, (int) round($sh * $scale));
    $dx = (int) (($cw - $dw) / 2);
    $dy = (int) (($ch - $dh) / 2);
    imagecopyresampled($canvas, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);

    $tmp = tempnam(sys_get_temp_dir(), 'push_img');
    $ok  = imagejpeg($canvas, $tmp, 88);
    imagedestroy($src); imagedestroy($canvas);
    return $ok ? $tmp : null;
}

/**
 * Validate + letterbox + upload a campaign image to R2. Returns the public URL,
 * null when no file was selected, or throws with a user-facing message.
 */
function admin_upload_notification_image(?array $file): ?string
{
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK)  throw new \RuntimeException('Image upload failed (code ' . $file['error'] . ').');
    if (!is_uploaded_file($file['tmp_name'])) throw new \RuntimeException('Invalid image upload.');
    if ($file['size'] > 5 * 1024 * 1024)   throw new \RuntimeException('Image must be under 5 MB.');

    $mime    = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) throw new \RuntimeException('Image must be a JPEG, PNG, or WebP.');

    // Upload the ORIGINAL image (no letterbox): the letterboxed 2:1 version shows
    // the whole picture but renders small in Android's collapsed notification.
    // The big center-cropped original reads better, so we keep it as-is.
    // Android (FCM) drops a picture over 1 MB and shows the push as text only. A big file is made smaller here:
    // at most 1600 px on the long side, JPEG (2026-12-26). Smaller files are kept as they are.
    $path = $file['tmp_name'];
    [$w, $h] = @getimagesize($path) ?: [0, 0];
    if ($file['size'] > ADMIN_PUSH_IMAGE_MAX_BYTES || max($w, $h) > 2400) {
        $small = admin_push_shrink_image($path, $mime);
        if ($small === null) {
            if ($file['size'] > ADMIN_PUSH_IMAGE_MAX_BYTES) throw new \RuntimeException('The picture is over 1 MB (Android shows nothing above that) and could not be made smaller here. Use a smaller file.');
        } else {
            $path = $small; $mime = 'image/jpeg';
        }
    }
    $filename = 'campaign-' . bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    return \R2Uploader::put($path, $filename, $mime);
}

/** Android's limit for a notification picture (FCM: "limited to 1MB in size"). */
const ADMIN_PUSH_IMAGE_MAX_BYTES = 1048576;

/** A JPEG copy at most 1600 px on its long side, under 1 MB, or null (no GD, unreadable). */
function admin_push_shrink_image(string $srcPath, string $mime): ?string
{
    if (!extension_loaded('gd')) return null;
    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($srcPath),
        'image/png'  => @imagecreatefrompng($srcPath),
        'image/webp' => @imagecreatefromwebp($srcPath),
        default      => null,
    };
    if (!$src) return null;
    $sw = imagesx($src); $sh = imagesy($src);
    $scale = min(1, 1600 / max($sw, $sh));
    $dw = max(1, (int) round($sw * $scale)); $dh = max(1, (int) round($sh * $scale));
    $dst = imagecreatetruecolor($dw, $dh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // a transparent PNG gets white, not black
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
    $tmp = tempnam(sys_get_temp_dir(), 'push_img');
    foreach ([82, 70, 60] as $q) {
        imagejpeg($dst, $tmp, $q);
        clearstatcache(true, $tmp);
        if (filesize($tmp) <= ADMIN_PUSH_IMAGE_MAX_BYTES) break;
    }
    imagedestroy($src); imagedestroy($dst);
    return filesize($tmp) <= ADMIN_PUSH_IMAGE_MAX_BYTES ? $tmp : null;
}

/**
 * Can the phones attach this picture? What Android and the iPhone extension need: https, answers 200 to a request
 * from outside, a JPEG / PNG / WebP (GIF too on Android, not animated), 1 MB at most. Returns
 * ['ok' => bool, 'why' => string, 'bytes' => ?int, 'type' => ?string].
 */
function admin_push_check_image(string $url): array
{
    if (!preg_match('#^https://[^\s/]+(/\S*)?$#i', $url)) return ['ok' => false, 'why' => 'the link must start with https://', 'bytes' => null, 'type' => null];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 8,
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
    curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type  = strtolower(trim(explode(';', (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0]));
    $bytes = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
    $bytes = $bytes > 0 ? (int) $bytes : null;
    curl_close($ch);
    if ($code !== 200) return ['ok' => false, 'why' => $code ? "the link answers {$code}, not 200" : 'the link could not be reached', 'bytes' => $bytes, 'type' => $type ?: null];
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return ['ok' => false, 'why' => 'the link is not a picture (' . ($type ?: 'no type') . '); use JPEG, PNG or WebP', 'bytes' => $bytes, 'type' => $type ?: null];
    if ($bytes !== null && $bytes > ADMIN_PUSH_IMAGE_MAX_BYTES) return ['ok' => false, 'why' => 'the picture is ' . round($bytes / 1048576, 1) . ' MB; Android shows nothing above 1 MB (upload the file instead: it is made smaller)', 'bytes' => $bytes, 'type' => $type];
    return ['ok' => true, 'why' => '', 'bytes' => $bytes, 'type' => $type];
}

// ── POST handling ────────────────────────────────────────────────────────────

$flash      = null;
$flashError = null;
$savedTitle    = '';
$savedBody     = '';
$savedAudience = 'all';
$savedCity     = '';
$savedUserId   = '';
$savedDeepLink = '';
$savedImageUrl = '';
$savedSchedule = '';

if ($method === 'POST') {
    csrf_verify();

    $action = (string) ($_POST['action'] ?? '');

    // Rate limit broadcast-creating actions (test + send). Search and count
    // are read-only, so they're not rate-limited. 10/hour is enough headroom
    // for testing while still blocking accidental "tap send 50 times" mistakes.
    if ($action === 'send' || $action === 'test') {
        $bucketKey = 'admin_push_broadcast|' . admin_push_username();
        if (!RateLimiter::allow($bucketKey, 10, 3600)) {
            $flashError = 'Rate limit exceeded - max 10 broadcasts per hour. Wait a bit and try again.';
            $action = 'noop';
        }
    }

    if ($action === 'search_user') {
        // AJAX endpoint: returns top-10 users matching display-name query.
        header('Content-Type: application/json');
        $q = trim((string) ($_POST['q'] ?? ''));
        echo json_encode(['users' => PushBroadcastService::searchUsers($q)]);
        exit;
    }

    if ($action === 'count') {
        // AJAX endpoint: server-computed audience count for the confirm modal.
        header('Content-Type: application/json');
        [$audienceType, $audienceFilter] = admin_push_parse_audience();
        echo json_encode(['count' => PushBroadcastService::countAudience($audienceType, $audienceFilter)]);
        exit;
    }

    // The guest sign-up push (2026-12-21, owner): by hand only, once per guest, closed from January 1, 14:00 UTC.
    if ($action === 'guest_signup_send' || $action === 'guest_signup_test') {
        if (!GuestSignupPush::open()) {
            $flashError = 'The guest sign-up push is closed (January 1, 14:00 UTC has passed).';
        } elseif ($action === 'guest_signup_test') {
            $tu = admin_push_test_user_id();
            $n  = $tu !== null ? GuestSignupPush::sendTest($tu) : 0;
            if ($n > 0) $flash = "Guest sign-up push sent to your phone ({$n} device" . ($n === 1 ? '' : 's') . '). It opens Trip.';
            else $flashError = 'No phone found for your test account (ADMIN_TEST_USER_ID).';
        } elseif (!RateLimiter::allow('admin_push_broadcast|' . admin_push_username(), 10, 3600)) {
            $flashError = 'Rate limit exceeded - max 10 broadcasts per hour.';
        } else {
            [$gsId, $gsSent] = GuestSignupPush::send(admin_push_username(), admin_push_remote_ip());
            if ($gsSent > 0) { $broadcastId = $gsId; $flash = "Guest sign-up push sent to {$gsSent} guest device" . ($gsSent === 1 ? '' : 's') . ', each in its language.'; }
            else $flashError = 'Nobody to send it to: every guest device has had it already, or none accepted notifications.';
        }
    }

    if ($action === 'cancel_schedule') {
        $sid = (int) ($_POST['schedule_id'] ?? 0);
        if ($sid > 0) {
            Database::pdo()->prepare("UPDATE scheduled_pushes SET status='cancelled' WHERE id=? AND status='scheduled'")
                ->execute([$sid]);
            $flash = 'Scheduled push cancelled.';
        }
    }

    if ($action === 'send' || $action === 'test') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $body  = trim((string) ($_POST['body']  ?? ''));

        // Custom deep_link wins over the preset dropdown if both are set.
        $deepLinkPreset = (string) ($_POST['deep_link_preset'] ?? '');
        $deepLinkCustom = trim((string) ($_POST['deep_link_custom'] ?? ''));
        $deepLink = $deepLinkCustom !== '' ? $deepLinkCustom : ($deepLinkPreset !== '' ? $deepLinkPreset : null);

        // Optional campaign image → a big-picture, colorful "special" push
        // (Android rich notification). An uploaded file (→ R2) wins over a pasted
        // URL. Threaded into the push data as imageUrl; MobilePushService turns it
        // into richContent.
        $imageUrl  = trim((string) ($_POST['image_url'] ?? ''));
        $imageUploadError = null;
        try {
            // Letterboxes to 2:1 so the whole picture shows (no Android crop).
            $uploadedImg = admin_upload_notification_image($_FILES['image_file'] ?? null);
            if ($uploadedImg !== null) $imageUrl = $uploadedImg;   // R2 public URL
        } catch (\Throwable $e) {
            $imageUploadError = 'Campaign image upload failed: ' . $e->getMessage();
        }
        // A picture that the phones can't attach blocks the send (2026-12-26): before, a bad link went out as a
        // text-only push without a word.
        $imageCheck = null;
        if ($imageUploadError === null && $imageUrl !== '') {
            $imageCheck = admin_push_check_image($imageUrl);
            if (!$imageCheck['ok']) $imageUploadError = 'Not sent: the picture can\'t be attached, ' . $imageCheck['why'] . '. Fix it or clear the picture to send text only.';
        }
        $pushExtra = $imageUrl !== '' ? ['imageUrl' => $imageUrl] : [];
        // The uploaded picture's link goes back into the form: a send after a test carries the same picture
        // (the file field is empty again after the page reloads).
        $savedImageUrl = $imageUrl;

        // Extract a typed id from a challenge/event/topic deep link and attach it
        // as challengeId/eventId/topicId. The native app routes on those ids in
        // its default push handler, so the tap opens the right screen even on
        // builds that don't yet honor the generic `deepLink` path field.
        if ($deepLink !== null) {
            if (preg_match('#/challenge/(?:[a-z0-9-]+-)?([a-f0-9]{16})#i', $deepLink, $mm)) {
                $pushExtra['challengeId'] = $mm[1];
            } elseif (preg_match('#/(?:event|e)/(?:[a-z0-9-]+-)?([a-f0-9]{16})#i', $deepLink, $mm)) {
                $pushExtra['eventId'] = $mm[1];
            } elseif (preg_match('#/(?:topic|t)/(?:[a-z0-9-]+-)?([a-f0-9]{16})#i', $deepLink, $mm)) {
                $pushExtra['topicId'] = $mm[1];
            }
        }

        // Optional scheduling: a datetime-local value (interpreted in ops time,
        // UTC+7) → store the push and let the cron dispatch it when due. Blank =
        // send now. Only applies to the real 'send' action, never a test.
        $scheduleAt    = trim((string) ($_POST['schedule_at'] ?? ''));
        $savedSchedule = $scheduleAt;
        $scheduledFor  = null;   // timestamptz string when a valid future time
        $scheduleError = null;
        if ($scheduleAt !== '' && ($action === 'send' || $action === 'test')) {
            try {
                $dt = new DateTime($scheduleAt, new DateTimeZone('Asia/Ho_Chi_Minh'));
                if ($dt->getTimestamp() > time() + 30) {
                    $scheduledFor = $dt->format('Y-m-d H:i:sP');
                } else {
                    $scheduleError = 'Scheduled time must be in the future.';
                }
            } catch (\Throwable $e) {
                $scheduleError = 'Invalid schedule time.';
            }
        }

        // Save form values for re-rendering on validation failure.
        $savedTitle    = $title;
        $savedBody     = $body;
        $savedAudience = (string) ($_POST['audience_type'] ?? 'all');
        $savedCity     = (string) ($_POST['city_channel_id'] ?? '');
        $savedUserId   = (string) ($_POST['user_id'] ?? '');
        $savedDeepLink = $deepLinkCustom !== '' ? $deepLinkCustom : $deepLinkPreset;

        if ($imageUploadError !== null) {
            $flashError = $imageUploadError;
        } elseif ($scheduleError !== null) {
            $flashError = $scheduleError;
        } elseif ($title === '' || $body === '') {
            $flashError = 'Title and body are required.';
        } elseif (mb_strlen($title) > PUSH_TITLE_MAX) {
            $flashError = 'Title is too long (max ' . PUSH_TITLE_MAX . ' chars).';
        } elseif (mb_strlen($body) > PUSH_BODY_MAX) {
            $flashError = 'Body is too long (max ' . PUSH_BODY_MAX . ' chars).';
        } else {
            try {
                if ($scheduledFor !== null && ($action === 'send' || $action === 'test')) {
                    // ── Schedule for later: store; the cron dispatches when due ──
                    // A scheduled TEST targets only the admin's test device.
                    if ($action === 'test') {
                        $testUserId = admin_push_test_user_id();
                        if ($testUserId === null) {
                            $flashError = 'Test send requires ADMIN_TEST_USER_ID env var to be set.';
                        } else {
                            $audienceType   = 'test';
                            $audienceFilter = ['userId' => $testUserId];
                            $includeGuests  = false;
                        }
                    } else {
                        [$audienceType, $audienceFilter] = admin_push_parse_audience();
                        $includeGuests = PushBroadcastService::includesGuests($audienceType);
                    }
                    if ($flashError === null) {
                        Database::pdo()->prepare("
                            INSERT INTO scheduled_pushes
                                (title, body, audience_type, audience_filter, deep_link, extra_data, include_guests, send_at, created_by)
                            VALUES (?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?::timestamptz, ?)
                        ")->execute([
                            $title, $body, $audienceType, json_encode($audienceFilter),
                            $deepLink, json_encode((object) $pushExtra), $includeGuests ? 'true' : 'false',
                            $scheduledFor, admin_push_username(),
                        ]);
                        $flash = ($action === 'test' ? 'Test push' : 'Push') . ' scheduled for '
                               . htmlspecialchars($scheduleAt, ENT_QUOTES) . ' (UTC+7). It will send automatically.';
                        $savedTitle = $savedBody = $savedSchedule = '';
                    }
                } elseif ($action === 'test') {
                    $testUserId = admin_push_test_user_id();
                    if ($testUserId === null) {
                        $flashError = 'Test send requires ADMIN_TEST_USER_ID env var to be set.';
                    } else {
                        $audienceType   = 'test';
                        $audienceFilter = ['userId' => $testUserId];
                        $userIds = PushBroadcastService::resolveAudience($audienceType, $audienceFilter);
                        if (empty($userIds)) {
                            $flashError = 'Test user not found or deleted (ADMIN_TEST_USER_ID=' . htmlspecialchars($testUserId, ENT_QUOTES) . ').';
                        } else {
                            $broadcastId = PushBroadcastService::recordBroadcast(
                                admin_push_username(), admin_push_remote_ip(),
                                $title, $body, $audienceType, $audienceFilter, $deepLink,
                                count($userIds),
                            );
                            $result = PushBroadcastService::dispatch($broadcastId, $userIds, $title, $body, $deepLink, $pushExtra);
                            $flash = "Test push sent ({$result['delivered']} delivered, {$result['failed']} failed). "
                                   . ($imageUrl !== ''
                                       ? 'Picture attached: yes (' . ($imageCheck['type'] ?? 'image') . ($imageCheck['bytes'] ? ', ' . round($imageCheck['bytes'] / 1024) . ' KB' : '') . '). On Android it shows as a big picture when the app is not open on screen; expand the notification to see it whole.'
                                       : 'Picture attached: no (no picture in the form).')
                                   . ' Form kept, picture included - edit if needed, then send to your audience.';
                            // Intentionally KEEP the form populated after a test: the
                            // whole point of a test is to verify the content, then send
                            // the SAME content to the real audience without re-typing.
                            // (Only a real "send" clears the form - see below.)
                        }
                    }
                } else {
                    [$audienceType, $audienceFilter] = admin_push_parse_audience();
                    $userIds       = PushBroadcastService::resolveAudience($audienceType, $audienceFilter);
                    // 'all_installs' also reaches unregistered guest devices, which
                    // resolveAudience can't return (no userId). They're pushed
                    // natively after the registered dispatch.
                    $includeGuests = PushBroadcastService::includesGuests($audienceType);
                    $guestCount    = $includeGuests ? count(PushBroadcastService::guestTokens($audienceType)) : 0;
                    if (empty($userIds) && $guestCount === 0) {
                        $flashError = 'Audience resolved to 0 recipients - nothing to send.';
                    } else {
                        $broadcastId = PushBroadcastService::recordBroadcast(
                            admin_push_username(), admin_push_remote_ip(),
                            $title, $body, $audienceType, $audienceFilter, $deepLink,
                            count($userIds) + $guestCount,
                        );

                        // Defer the dispatch loop until after the response flushes
                        // so the admin doesn't sit on a hanging request while we
                        // POST 50k pushes one by one. The history table reflects
                        // sending → sent as the loop runs.
                        register_shutdown_function(static function () use ($broadcastId, $userIds, $title, $body, $deepLink, $includeGuests, $pushExtra, $audienceType): void {
                            if (function_exists('fastcgi_finish_request')) {
                                fastcgi_finish_request();
                            }
                            try {
                                PushBroadcastService::dispatch($broadcastId, $userIds, $title, $body, $deepLink, $pushExtra);
                                // Guest devices: native-only push after the registered
                                // dispatch sets status='sent'; this bumps delivered_count.
                                if ($includeGuests) {
                                    PushBroadcastService::dispatchGuestTokens($broadcastId, $title, $body, $deepLink, $pushExtra, $audienceType);
                                }
                            } catch (\Throwable $e) {
                                error_log('[admin/push] dispatch crashed for broadcast=' . $broadcastId . ' err=' . $e->getMessage());
                                PushBroadcastService::markFailed($broadcastId);
                            }
                        });

                        $flash = "Broadcast started - sending to " . count($userIds) . " registered user" . (count($userIds) === 1 ? '' : 's')
                               . ($includeGuests ? " + " . $guestCount . " unregistered guest device" . ($guestCount === 1 ? '' : 's') : "")
                               . ". Refresh the history table to watch progress.";
                        $savedTitle = $savedBody = '';
                    }
                }
            } catch (\Throwable $e) {
                error_log('[admin/push] action=' . $action . ' crashed: ' . $e->getMessage());
                $flashError = 'Send failed: ' . $e->getMessage();
            }
        }
    }
}

// Audit: what was sent / scheduled / cancelled, by whom (the page answers in place, so it logs itself).
if ($method === 'POST' && !empty($flash) && empty($flashError) && in_array($action ?? '', ['send', 'test', 'cancel_schedule', 'guest_signup_send', 'guest_signup_test'], true)) {
    AdminAuth::log('push.' . $action, 'push', isset($broadcastId) ? (string) $broadcastId : null, null, array_filter([
        'title' => $title ?? null, 'body' => $body ?? null, 'audience' => $audienceType ?? null,
        'filter' => $audienceFilter ?? null, 'deep_link' => $deepLink ?? null,
        'schedule_id' => $action === 'cancel_schedule' ? (int) ($_POST['schedule_id'] ?? 0) : null, 'result' => $flash,
    ], fn ($v) => $v !== null && $v !== '' && $v !== []));
}

// ── Render ───────────────────────────────────────────────────────────────────

$cities       = admin_push_cities();
$recent       = PushBroadcastService::listRecent(50);
$testUserId   = admin_push_test_user_id();

admin_head('Push Notifications');
admin_nav('/admin/push');

?>
<div class="admin-main">
    <?= ui_page_head('Growth', 'Push', 'Send a notification to everyone, a city, old app versions or one player. Try it on your own phone first; sends are limited and kept in the history below.') ?>

    <?php if ($flash): ?>
        <div class="flash flash-success"><?= htmlspecialchars($flash, ENT_QUOTES) ?></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
        <div class="flash flash-error"><?= htmlspecialchars($flashError, ENT_QUOTES) ?></div>
    <?php endif; ?>

    <?php
    // The guest sign-up push (2026-12-21): its own block, never mixed with the broadcast form.
    $gsOpen = GuestSignupPush::open();
    $gsCount = 0; $gsDone = 0;
    try { $gsCount = count(GuestSignupPush::recipients()); $gsDone = GuestSignupPush::sentCount(); } catch (\Throwable $e) {}
    [$gsTitle, $gsBody] = GuestSignupPush::text('en');
    ?>
    <div class="card" style="margin-bottom:24px;padding:16px 18px" id="guest-signup-push">
        <h2 style="margin:0 0 6px;font-size:17px">Guest sign-up push</h2>
        <p style="margin:0 0 10px;color:var(--muted);font-size:13px">App installs with no account that accepted notifications, each in its language. Opens the account sheet on Trip (the guess first when there is none). Once per guest, never to a phone that has an account, never automatic. Closed from January 1, 14:00 UTC.</p>
        <div style="border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-bottom:12px;max-width:420px">
            <div style="font-weight:700"><?= htmlspecialchars($gsTitle, ENT_QUOTES) ?></div>
            <div style="color:var(--muted)"><?= htmlspecialchars($gsBody, ENT_QUOTES) ?></div>
        </div>
        <p style="margin:0 0 12px;font-size:13px"><strong><?= (int) $gsCount ?></strong> guest device<?= $gsCount === 1 ? '' : 's' ?> would get it now<?= $gsDone > 0 ? ' · ' . (int) $gsDone . ' guest' . ($gsDone === 1 ? '' : 's') . ' already had it' : '' ?>.</p>
        <?php if ($gsOpen): ?>
            <form method="POST" action="/admin/push" style="display:inline">
                <?= csrf_input() ?><input type="hidden" name="action" value="guest_signup_test">
                <button type="submit" class="btn btn-secondary">Send to my phone</button>
            </form>
            <form method="POST" action="/admin/push" style="display:inline;margin-left:8px" onsubmit="return confirm('Send the guest sign-up push to <?= (int) $gsCount ?> guest devices? It cannot be undone.')">
                <?= csrf_input() ?><input type="hidden" name="action" value="guest_signup_send">
                <button type="submit" class="btn" <?= $gsCount === 0 ? 'disabled' : '' ?>>Send to <?= (int) $gsCount ?> guest device<?= $gsCount === 1 ? '' : 's' ?></button>
            </form>
        <?php else: ?>
            <p style="margin:0;color:var(--faint);font-size:13px">Closed: January 1, 14:00 UTC has passed.</p>
        <?php endif; ?>
    </div>

    <form method="POST" action="/admin/push" id="push-form" enctype="multipart/form-data">
        <?= csrf_input() ?>
        <input type="hidden" name="action" id="push-action" value="send">

        <div class="form-card">
            <div class="form-group">
                <label>
                    Title
                    <span style="color:var(--faint);font-size:11px;float:right" id="title-counter">0 / <?= PUSH_TITLE_MAX ?></span>
                </label>
                <input type="text" name="title" id="push-title"
                       maxlength="<?= PUSH_TITLE_MAX ?>" required
                       value="<?= htmlspecialchars($savedTitle, ENT_QUOTES) ?>">
            </div>

            <div class="form-group">
                <label>
                    Body
                    <span style="color:var(--faint);font-size:11px;float:right" id="body-counter">0 / <?= PUSH_BODY_MAX ?></span>
                </label>
                <textarea name="body" id="push-body" rows="3"
                          maxlength="<?= PUSH_BODY_MAX ?>" required><?= htmlspecialchars($savedBody, ENT_QUOTES) ?></textarea>
            </div>

            <div class="form-group">
                <label>Audience</label>
                <div style="display:flex;flex-direction:column;gap:8px">
                    <label style="font-weight:normal;text-transform:none;letter-spacing:0">
                        <input type="radio" name="audience_type" value="all" <?= $savedAudience === 'all' ? 'checked' : '' ?>>
                        All registered users
                    </label>
                    <label style="font-weight:normal;text-transform:none;letter-spacing:0">
                        <input type="radio" name="audience_type" value="all_installs" <?= $savedAudience === 'all_installs' ? 'checked' : '' ?>>
                        All app installs (incl. guests)
                        <span style="color:var(--faint);font-size:11px;display:block;margin-left:22px">Registered users + unregistered guest devices. Guests get a native push only (no in-app inbox).</span>
                    </label>
                    <label style="font-weight:normal;text-transform:none;letter-spacing:0">
                        <input type="radio" name="audience_type" value="old_app" <?= $savedAudience === 'old_app' ? 'checked' : '' ?>>
                        Old app versions
                        <span style="color:var(--faint);font-size:11px;display:block;margin-left:22px">Accounts and guest devices seen on an app from before the update screen (1.7.1 and older) while "Block old apps" is on (<a href="/admin/app-versions">App versions</a>).</span>
                    </label>
                    <label style="font-weight:normal;text-transform:none;letter-spacing:0;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <input type="radio" name="audience_type" value="city" <?= $savedAudience === 'city' ? 'checked' : '' ?>>
                        Users active in city
                        <select name="city_channel_id" style="max-width:240px">
                            <option value="">- pick a city -</option>
                            <?php foreach ($cities as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= $savedCity === (string)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['name'], ENT_QUOTES) ?> (<?= htmlspecialchars($c['country'], ENT_QUOTES) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label style="font-weight:normal;text-transform:none;letter-spacing:0;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <input type="radio" name="audience_type" value="user" <?= $savedAudience === 'user' ? 'checked' : '' ?>>
                        Specific user
                        <input type="text" id="user-search" placeholder="search by display name…" style="max-width:240px">
                        <input type="hidden" name="user_id" id="user-id" value="<?= htmlspecialchars($savedUserId, ENT_QUOTES) ?>">
                        <span id="user-search-result" style="font-size:12px;color:var(--faint)"></span>
                    </label>
                </div>
            </div>

            <div class="form-group">
                <label>Deep link (optional)</label>
                <select name="deep_link_preset" style="max-width:360px">
                    <?php foreach (PUSH_DEEP_LINK_PRESETS as $path => $label): ?>
                        <option value="<?= htmlspecialchars($path, ENT_QUOTES) ?>" <?= $savedDeepLink === $path ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label, ENT_QUOTES) ?><?= $path !== '' ? ' (' . htmlspecialchars($path, ENT_QUOTES) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">Or custom path:</div>
                <input type="text" name="deep_link_custom" placeholder="/event/abc123… (overrides preset)"
                       value="<?= htmlspecialchars($savedDeepLink, ENT_QUOTES) ?>">
            </div>

            <div class="form-group">
                <label>🎉 Campaign image <span style="color:var(--faint);font-weight:400">(optional — a big colorful picture for a special campaign push)</span></label>
                <input type="file" name="image_file" accept="image/jpeg,image/png,image/webp"
                       style="color:var(--muted);font-size:13px;margin-bottom:8px">
                <div class="hint" style="color:var(--faint);margin-bottom:8px">Upload a picture (JPEG / PNG / WebP, max 5 MB) — or paste a link below.</div>
                <input type="text" name="image_url" placeholder="…or an https:// image URL"
                       value="<?= htmlspecialchars($savedImageUrl, ENT_QUOTES) ?>">
                <div class="hint" style="color:var(--text)"><b>Android only for now.</b> Android shows the big picture when the app is not open on screen (with the app open: text only, until the next Android build). iPhone: the picture extension is in every build since July, not yet checked on an iPhone. JPEG, PNG or WebP; Android shows nothing above 1 MB, so a bigger upload is made smaller. A picture that can't be attached blocks the send.</div>
            </div>

            <div class="form-group" id="push-preview" aria-label="Preview">
                <label>Preview <span style="color:var(--faint);font-weight:400">(how it looks, roughly: each phone draws its own)</span></label>
                <div class="pp-row">
                    <div class="pp-col"><div class="pp-cap">Android · expanded</div>
                        <div class="pp-android"><div class="pp-head"><span class="pp-ico">Hi</span> Hilads · now</div>
                            <div class="pp-title" data-pp="title">Title</div><div class="pp-body" data-pp="body">Body</div>
                            <div class="pp-pic" data-pp="pic" hidden><img alt=""></div></div></div>
                    <div class="pp-col"><div class="pp-cap">iPhone · banner, then pressed</div>
                        <div class="pp-ios"><div class="pp-ios-main"><span class="pp-ico">Hi</span><div style="min-width:0;flex:1"><div class="pp-head" style="margin:0">HILADS <span style="float:right">now</span></div>
                            <div class="pp-title" data-pp="title">Title</div><div class="pp-body" data-pp="body">Body</div></div>
                            <div class="pp-thumb" data-pp="thumb" hidden><img alt=""></div></div>
                            <div class="pp-pic pp-ios-pic" data-pp="pic" hidden><img alt=""></div></div></div>
                </div>
                <div class="hint" data-pp="note">No picture: a plain push.</div>
            </div>
            <style>
              #push-preview .pp-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; max-width: 760px; }
              #push-preview .pp-cap { font-size: var(--fs-xs); color: var(--muted); margin-bottom: 6px; }
              #push-preview .pp-android, #push-preview .pp-ios { background: var(--surface-2); border: 1px solid var(--line); padding: 12px; color: var(--text); }
              #push-preview .pp-android { border-radius: 18px; }
              #push-preview .pp-ios { border-radius: 22px; }
              #push-preview .pp-ios-main { display: flex; gap: 10px; align-items: flex-start; }
              #push-preview .pp-head { font-size: 11px; color: var(--muted); margin-bottom: 6px; display: flex; gap: 6px; align-items: center; }
              #push-preview .pp-ico { flex: none; width: 20px; height: 20px; border-radius: 6px; background: #C9501A; color: #FFFFFF; font: 700 10px/20px var(--font); text-align: center; } /* theme-fixed: the app icon, white on the brand (as .btn-primary) */
              #push-preview .pp-ios .pp-ico { width: 30px; height: 30px; border-radius: 8px; line-height: 30px; font-size: 12px; }
              #push-preview .pp-title { font-weight: 600; font-size: 14px; overflow-wrap: anywhere; }
              #push-preview .pp-body { font-size: 13px; color: var(--muted); overflow-wrap: anywhere; white-space: pre-wrap; }
              #push-preview .pp-pic { margin-top: 10px; border-radius: 10px; overflow: hidden; aspect-ratio: 2 / 1; background: var(--line); }
              #push-preview .pp-ios-pic { aspect-ratio: auto; max-height: 260px; }
              #push-preview .pp-pic img { width: 100%; height: 100%; object-fit: cover; display: block; }
              #push-preview .pp-ios-pic img { object-fit: contain; height: auto; max-height: 260px; }
              #push-preview .pp-thumb { flex: none; width: 38px; height: 38px; border-radius: 8px; overflow: hidden; background: var(--line); }
              #push-preview .pp-thumb img { width: 100%; height: 100%; object-fit: cover; }
              @media (max-width: 720px) { #push-preview .pp-row { gap: 8px; } #push-preview .pp-android, #push-preview .pp-ios { padding: 9px; }
                #push-preview .pp-title { font-size: 12px; } #push-preview .pp-body { font-size: 11px; } #push-preview .pp-thumb { display: none !important; } #push-preview .pp-ios-main { gap: 7px; }
                #push-preview .pp-ios .pp-ico { width: 22px; height: 22px; line-height: 22px; font-size: 10px; } #push-preview .pp-ios-pic, #push-preview .pp-ios-pic img { max-height: 180px; } }
            </style>

            <div class="form-group">
                <label>🕑 Schedule for later <span style="color:var(--faint);font-weight:400">(optional — leave blank to send now)</span></label>
                <input type="datetime-local" name="schedule_at" value="<?= htmlspecialchars($savedSchedule, ENT_QUOTES) ?>"
                       style="color:var(--text);background:var(--surface);border:1px solid var(--line);border-radius:6px;padding:6px 8px;font-size:13px">
                <div class="hint" style="color:var(--faint)">Time is UTC+7 (ops time). The push is stored and sent automatically at that time by the cron.</div>
            </div>

            <div class="form-actions" style="display:flex;gap:12px;flex-wrap:wrap">
                <?php if ($testUserId): ?>
                    <button type="button" id="btn-test" class="btn btn-secondary">
                        Send test to me
                    </button>
                <?php else: ?>
                    <button type="button" class="btn btn-secondary" disabled
                            title="Set ADMIN_TEST_USER_ID env var to enable">
                        Send test (ADMIN_TEST_USER_ID not set)
                    </button>
                <?php endif; ?>
                <button type="button" id="btn-send" class="btn btn-primary">
                    Preview &amp; send →
                </button>
            </div>
        </div>
    </form>

    <?php
    $scheduled = [];
    try {
        $scheduled = Database::pdo()->query("
            SELECT id, title, body, audience_type, send_at, created_by,
                   to_char(send_at AT TIME ZONE 'Asia/Ho_Chi_Minh', 'YYYY-MM-DD HH24:MI') AS send_local
            FROM scheduled_pushes
            WHERE status = 'scheduled'
            ORDER BY send_at ASC
            LIMIT 50
        ")->fetchAll(\PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { /* table may not exist until migration runs */ }
    ?>
    <?php if (!empty($scheduled)): ?>
        <h2 style="margin-top:32px;margin-bottom:12px;color:var(--muted);font-size:18px">🕑 Scheduled (<?= count($scheduled) ?>)</h2>
        <table class="admin-table" style="width:100%">
            <thead><tr>
                <th style="width:150px">When (UTC+7)</th><th>Title</th><th style="width:130px">Audience</th><th style="width:90px">Actions</th>
            </tr></thead>
            <tbody>
            <?php foreach ($scheduled as $s):
                $aud = match ($s['audience_type']) {
                    'all' => 'All registered', 'all_installs' => 'All installs (+guests)', 'old_app' => 'Old app versions',
                    'city' => 'City', 'user' => 'One user', default => $s['audience_type'],
                }; ?>
                <tr>
                    <td style="color:var(--text);white-space:nowrap">🕑 <?= htmlspecialchars($s['send_local'], ENT_QUOTES) ?></td>
                    <td class="td-clip"><strong style="color:var(--text)"><?= htmlspecialchars($s['title'], ENT_QUOTES) ?></strong>
                        <span style="color:var(--faint);display:block;font-size:11px"><?= htmlspecialchars(mb_strimwidth((string) $s['body'], 0, 70, '…'), ENT_QUOTES) ?></span></td>
                    <td style="color:var(--faint)"><?= htmlspecialchars($aud, ENT_QUOTES) ?></td>
                    <td>
                        <form method="POST" action="/admin/push" onsubmit="return confirm('Cancel this scheduled push?')">
                            <?= csrf_input() ?>
                            <input type="hidden" name="action" value="cancel_schedule">
                            <input type="hidden" name="schedule_id" value="<?= (int) $s['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php
    // Push reach (owner, 2026-12-24): accounts with a device token against all accounts, per platform, per sign-up day.
    $reach = PushReach::adminTable(30);
    $reachCell = static function (?array $c): string {
        if ($c === null || $c[0] === 0) return '<span style="color:var(--muted)">-</span>';
        return (int) $c[1] . ' / ' . (int) $c[0] . ' <span style="color:var(--muted)">(' . round($c[1] * 100 / $c[0]) . '%)</span>';
    };
    $reachPlatforms = ['android' => 'Android', 'ios' => 'iPhone', 'web' => 'Web'];
    ?>
    <h2 id="reach" style="margin-top:32px;margin-bottom:6px;color:var(--muted);font-size:18px">Push reach</h2>
    <p style="margin:0 0 12px;color:var(--muted);font-size:13px">Accounts with a device token / all accounts, real accounts only
        (no test, internal, fake, demo, review or deleted accounts). By sign-up day (Saigon day), the token as of now.</p>
    <table class="admin-table" style="width:100%">
        <thead><tr><th>Sign-up day</th><?php foreach ($reachPlatforms as $label): ?><th style="text-align:right"><?= htmlspecialchars($label) ?></th><?php endforeach; ?><th style="text-align:right">All</th></tr></thead>
        <tbody>
            <?php
            $sumRow = static function (array $byP): array {
                $a = 0; $t = 0;
                foreach ($byP as $c) { $a += $c[0]; $t += $c[1]; }
                return [$a, $t];
            };
            ?>
            <tr style="font-weight:600"><td>All accounts, now</td>
                <?php foreach (array_keys($reachPlatforms) as $p): ?><td style="text-align:right"><?= $reachCell($reach['now'][$p] ?? null) ?></td><?php endforeach; ?>
                <td style="text-align:right"><?= $reachCell($sumRow($reach['now'])) ?></td></tr>
            <?php foreach ($reach['days'] as $day => $byP): ?>
                <tr><td><?= htmlspecialchars((string) $day) ?></td>
                    <?php foreach (array_keys($reachPlatforms) as $p): ?><td style="text-align:right"><?= $reachCell($byP[$p] ?? null) ?></td><?php endforeach; ?>
                    <td style="text-align:right"><?= $reachCell($sumRow($byP)) ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 style="margin-top:32px;margin-bottom:12px;color:var(--muted);font-size:18px">Recent broadcasts</h2>
    <table class="admin-table" style="width:100%">
        <thead>
            <tr>
                <th>When</th>
                <th>Admin</th>
                <th>Title</th>
                <th>Audience</th>
                <th style="text-align:right">Recipients</th>
                <th style="text-align:right">Delivered</th>
                <th style="text-align:right">Failed</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($recent)): ?>
                <tr><td colspan="8" style="text-align:center;color:var(--faint);padding:24px">No broadcasts yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $r): ?>
                <?php
                    $audienceText = match ($r['audience_type']) {
                        'all'          => 'All',
                        'all_installs' => (json_decode((string) $r['audience_filter'], true)['kind'] ?? '') === 'guest_signup' ? 'Guest sign-up push' : 'All installs (+guests)',
                        'old_app'      => 'Old app versions',
                        'city'         => 'City #' . (json_decode($r['audience_filter'], true)['channelId'] ?? '?'),
                        'user'         => 'User',
                        'test'         => 'Test (self)',
                        default        => $r['audience_type'],
                    };
                    $statusColor = match ($r['status']) {
                        'sending' => '#fbbf24',
                        'sent'    => '#4ade80',
                        'failed'  => '#f87171',
                        default   => '#888',
                    };
                ?>
                <tr>
                    <td><?= htmlspecialchars(substr((string)$r['created_at'], 0, 16), ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars((string)$r['admin_username'], ENT_QUOTES) ?></td>
                    <td title="<?= htmlspecialchars((string)$r['body'], ENT_QUOTES) ?>"><?= htmlspecialchars((string)$r['title'], ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($audienceText, ENT_QUOTES) ?></td>
                    <td style="text-align:right"><?= number_format((int)$r['recipient_count']) ?></td>
                    <td style="text-align:right;color:var(--ok)"><?= number_format((int)$r['delivered_count']) ?></td>
                    <td style="text-align:right;color:<?= ((int)$r['failed_count']) > 0 ? 'var(--bad)' : 'var(--faint)' ?>"><?= number_format((int)$r['failed_count']) ?></td>
                    <td style="color:<?= $statusColor ?>"><?= htmlspecialchars((string)$r['status'], ENT_QUOTES) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
// ── Char counters ──────────────────────────────────────────────────────────
function bindCounter(inputId, counterId, max) {
    const input = document.getElementById(inputId);
    const counter = document.getElementById(counterId);
    function refresh() {
        const len = input.value.length;
        counter.textContent = len + ' / ' + max;
        counter.style.color = len > max * 0.9 ? 'var(--warn)' : 'var(--faint)';
    }
    input.addEventListener('input', refresh);
    refresh();
}
bindCounter('push-title', 'title-counter', <?= PUSH_TITLE_MAX ?>);
bindCounter('push-body',  'body-counter',  <?= PUSH_BODY_MAX ?>);

// ── Preview (2026-12-26): Android and iPhone side by side, from the title, body and picture in the form ──
(function () {
    const form = document.getElementById('push-form');
    const box = document.getElementById('push-preview');
    if (!form || !box) return;
    const t = form.querySelector('input[name=title]'), b = form.querySelector('textarea[name=body]');
    const f = form.querySelector('input[name=image_file]'), u = form.querySelector('input[name=image_url]');
    const note = box.querySelector('[data-pp=note]');
    let objUrl = null;
    function setPic(src, why) {
        box.querySelectorAll('[data-pp=pic], [data-pp=thumb]').forEach(el => { el.hidden = !src; if (src) el.querySelector('img').src = src; });
        note.textContent = why;
    }
    function picture() {
        if (objUrl) { URL.revokeObjectURL(objUrl); objUrl = null; }
        const file = f && f.files && f.files[0];
        if (file) {
            objUrl = URL.createObjectURL(file);
            const kb = Math.round(file.size / 1024);
            setPic(objUrl, 'Picture: ' + file.name + ' (' + kb + ' KB). Android crops it to about 2:1 (the middle band of a tall photo).' + (file.size > 1048576 ? ' Over 1 MB: it is made smaller when sent.' : ''));
            return;
        }
        const link = (u.value || '').trim();
        if (link === '') { setPic(null, 'No picture: a plain push.'); return; }
        if (!/^https:\/\//i.test(link)) { setPic(null, 'The link must start with https:// - this push would be blocked.'); return; }
        setPic(link, 'Picture from the link. Android crops it to about 2:1. It is checked again when you send.');
        box.querySelector('[data-pp=pic] img').onerror = () => setPic(null, 'This link does not load as a picture - the send would be blocked.');
    }
    function text() {
        box.querySelectorAll('[data-pp=title]').forEach(el => el.textContent = t.value || 'Title');
        box.querySelectorAll('[data-pp=body]').forEach(el => el.textContent = b.value || 'Body');
    }
    t.addEventListener('input', text); b.addEventListener('input', text);
    if (f) f.addEventListener('change', picture);
    u.addEventListener('input', picture);
    text(); picture();
})();

// ── User search (debounced AJAX hitting /admin/push action=search_user) ──
const userSearch = document.getElementById('user-search');
const userIdHidden = document.getElementById('user-id');
const userResult = document.getElementById('user-search-result');
let userSearchTimer = null;
userSearch.addEventListener('input', () => {
    clearTimeout(userSearchTimer);
    userIdHidden.value = '';
    userResult.textContent = '';
    const q = userSearch.value.trim();
    if (q.length < 2) return;
    userSearchTimer = setTimeout(async () => {
        const fd = new FormData();
        fd.append('action', 'search_user');
        fd.append('q', q);
        fd.append('csrf', document.querySelector('input[name=csrf]').value);
        const res = await fetch('/admin/push', { method: 'POST', body: fd });
        const data = await res.json();
        if (!data.users || data.users.length === 0) {
            userResult.textContent = 'no matches';
            userResult.style.color = 'var(--faint)';
            return;
        }
        // Auto-pick the first match. Show "X (n more)" so the admin sees there were others.
        const top = data.users[0];
        userIdHidden.value = top.id;
        userResult.innerHTML = '✓ <strong style="color:var(--ok)">' + escapeHtml(top.display_name) + '</strong>'
                             + (data.users.length > 1 ? ' <span style="color:var(--faint)">(' + (data.users.length - 1) + ' more matches - refine to pick a different one)</span>' : '');
    }, 250);
});

// ── Send / test handlers - confirm modal computes recipient count first ──
document.getElementById('btn-send').addEventListener('click', confirmAndSend);
const btnTest = document.getElementById('btn-test');
if (btnTest) btnTest.addEventListener('click', () => submitWithAction('test'));

async function confirmAndSend() {
    const form = document.getElementById('push-form');
    if (!form.reportValidity()) return;

    // Validate audience selection before hitting the count endpoint
    const audienceType = form.querySelector('input[name=audience_type]:checked').value;
    if (audienceType === 'city' && !form.querySelector('select[name=city_channel_id]').value) {
        alert('Pick a city first.');
        return;
    }
    if (audienceType === 'user' && !userIdHidden.value) {
        alert('Search for a user and let the search resolve before sending.');
        return;
    }

    // Compute recipient count server-side
    const fd = new FormData(form);
    fd.set('action', 'count');
    const res = await fetch('/admin/push', { method: 'POST', body: fd });
    const data = await res.json();
    const count = data.count || 0;
    if (count === 0) {
        alert('Audience resolves to 0 users - nothing would be sent.');
        return;
    }

    const title = form.querySelector('input[name=title]').value;
    const body  = form.querySelector('textarea[name=body]').value;
    const when  = (form.querySelector('input[name=schedule_at]').value || '').trim();
    const ok = confirm(
        '🔔 PUSH NOTIFICATION CONFIRMATION\n\n' +
        'Title: ' + title + '\n' +
        'Body:  ' + body + '\n\n' +
        (when
            ? '🕑 Scheduled for ' + when.replace('T', ' ') + ' (UTC+7)\nAudience ~' + count.toLocaleString() + ' user' + (count === 1 ? '' : 's') + ' at send time.\n\n'
            : 'This will send NOW to ' + count.toLocaleString() + ' user' + (count === 1 ? '' : 's') + '.\n\n') +
        'Are you sure?'
    );
    if (!ok) return;

    submitWithAction('send');
}

function submitWithAction(action) {
    document.getElementById('push-action').value = action;
    document.getElementById('push-form').submit();
}

function escapeHtml(s) {
    return s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
</script>
<?php
admin_foot();
