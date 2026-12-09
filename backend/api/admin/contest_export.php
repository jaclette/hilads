<?php

declare(strict_types=1);

admin_require_login();

// Admin › Launch Season › exports. what=ranking: the final and season ranks with the points
// breakdown (no personal data). what=participants (POST + the admin password again): emails,
// country, 18+, join date, rules version, inviter - GDPR data, every download logged.

$season = Contest::season((int) ($_GET['season'] ?? 0)) ?? admin_die('Unknown season.');
$what   = (string) ($_GET['what'] ?? '');
$pdo    = Database::pdo();

$csv = static function (string $name, array $head, array $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head);
    foreach ($rows as $r) {
        // A cell starting with = + - @ would run as a formula in a spreadsheet.
        fputcsv($out, array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $r));
    }
    fclose($out);
    exit;
};

// The exports read the results frozen at End (or, with &archive=N, the N-th results archived by a Reopen,
// newest first), never a live rebuild. Before End: no ranking export, the participants without ranks.
$frozen = $season['status'] === 'ended' ? Contest::finalStandings((int) $season['id']) : null;
$st     = $frozen['standings'] ?? null;
$slug   = preg_replace('/[^a-z0-9]+/', '-', strtolower($season['name'])) . '-' . $season['id'];
if (isset($_GET['archive'])) {
    $arc = Contest::reopenArchive((int) $season['id'])[(int) $_GET['archive']]['archived'] ?? null;
    if (!is_array($arc) || !is_array($arc['standings'] ?? null)) admin_die('Unknown archived results.');
    $st   = $arc['standings'];
    $slug .= '-archived-' . preg_replace('/[^0-9]+/', '', substr((string) $arc['ended_at'], 0, 16));
}

if ($what === 'ranking') {
    if ($st === null) admin_die('End the season first: the ranking export is the frozen final results.');
    Contest::log($season['id'], 'export_ranking', null, isset($_GET['archive']) ? ['archive' => (int) $_GET['archive']] : []);
    $rows = [];
    foreach ($st['rows'] as $id => $r) {
        $rows[] = [$r['finalRank'] ?? '', $r['seasonRank'] ?? '', $r['username'], $r['finalPoints'], $r['finalBy']['play'], $r['finalBy']['podium'],
                   $r['finalBy']['week'], $r['finalBy']['friends'], $r['headstart'], $r['finalLikes'], $r['seasonPoints'], $r['seasonLikes'],
                   $r['days'], $r['photos'], $r['disqualified'] ? 'yes' : '', $r['dqReason'] ?? '',
                   $r['finalReached'] ? gmdate('Y-m-d H:i:s', $r['finalReached']) : '', $r['seasonReached'] ? gmdate('Y-m-d H:i:s', $r['seasonReached']) : '', $id];
    }
    usort($rows, static fn($a, $b) => [$a[0] === '' ? PHP_INT_MAX : $a[0]] <=> [$b[0] === '' ? PHP_INT_MAX : $b[0]]);
    $csv("{$slug}-ranking.csv", ['final_rank', 'season_rank', 'username', 'final_points', 'final_play', 'final_podium', 'final_perfect_week',
         'final_friends', 'headstart', 'final_likes', 'season_points', 'season_likes', 'days_played', 'photos', 'disqualified', 'dq_reason',
         'final_reached_utc', 'season_reached_utc', 'user_id'], $rows);
}

// The guessing teaser's "I'm in" list (2026-12-10): POST + the admin password again, like the participants, every
// download logged. Internal and test accounts are in the file, marked in the internal column.
if ($what === 'teaser_in') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') admin_die('Use the form in the Teaser tab.');
    csrf_verify();
    $pass = (string) (getenv('ADMIN_PASSWORD') ?: '');
    if ($pass === '' || !hash_equals($pass, (string) ($_POST['password'] ?? ''))) {
        Contest::log($season['id'], 'export_teaser_in_refused');
        flash_set('error', 'Wrong password: personal data not exported.');
        admin_redirect('/admin/launch-season?tab=teaser&season=' . $season['id']);
    }
    if (empty($season['teaser'])) admin_die('No guessing teaser on this season.');
    Contest::log($season['id'], 'export_teaser_in', null, ['ip' => Request::ip() !== '' ? substr(hash('sha256', Request::ip()), 0, 12) : null]);
    $opt = [];
    foreach (ContestTeaser::OPTION_KEYS as $i => $k) $opt[$k] = (string) ($season['teaser']['options'][$i]['label']['en'] ?? $k);
    $rows = [];
    foreach (ContestTeaserStats::build($season)['people'] as $p) {
        // Real people first, then internal and test ones (the "internal" column says why).
        $rows[] = [$p['internal'] !== null ? 1 : 0, ['account' => 'account', 'web_email' => 'web email', 'app_guest' => 'app guest'][$p['kind']],
                   $p['kind'] === 'app_guest' ? 'push only' : ($p['email'] ?? ''), $p['kind'] === 'account' ? ($p['name'] ?? '') : '',
                   $p['country'] ?? '', substr($p['at'], 0, 19), $p['side'], $p['utmContent'] ?? '',
                   $p['guess'] !== null ? ($opt[$p['guess']] ?? $p['guess']) : '',
                   $p['emailConfirmed'] === null ? '' : ($p['emailConfirmed'] ? 'yes' : 'no'), $p['channel'],
                   $p['utm'] ?? '', $p['internal'] ?? '', $p['userId'] ?? ''];
    }
    usort($rows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $rows = array_map(static fn(array $r): array => array_slice($r, 1), $rows);
    $csv("{$slug}-teaser-in.csv", ['type', 'email', 'name', 'country', 'date_utc', 'source', 'utm_content', 'guess', 'email_confirmed', 'channel', 'campaign', 'internal', 'user_id'], $rows);
}

if ($what === 'participants') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') admin_die('Use the form in Winner & export.');
    csrf_verify();
    $pass = (string) (getenv('ADMIN_PASSWORD') ?: '');
    if ($pass === '' || !hash_equals($pass, (string) ($_POST['password'] ?? ''))) {
        Contest::log($season['id'], 'export_participants_refused');
        flash_set('error', 'Wrong password: personal data not exported.');
        admin_redirect('/admin/launch-season?tab=winner&season=' . $season['id']);
    }
    Contest::log($season['id'], 'export_participants', null, ['ip' => Request::ip() !== '' ? substr(hash('sha256', Request::ip()), 0, 12) : null]);
    $stmt = $pdo->prepare("
        SELECT cp.*, u.username, u.display_name, u.email, iu.username AS inviter
        FROM contest_participants cp JOIN users u ON u.id = cp.user_id
        LEFT JOIN users iu ON iu.id = cp.referred_by
        WHERE cp.season_id = ? ORDER BY cp.joined_at
    ");
    $stmt->execute([$season['id']]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $r = $st['rows'][$p['user_id']] ?? null;   // ranks only from the frozen results
        $rows[] = [$p['user_id'], $p['username'], $p['display_name'], $p['email'], $p['country'],
                   DailyProofRepository::bool($p['age_confirmed']) ? 'yes' : 'no', $p['joined_at'], $p['rules_accepted_at'], $p['rules_version'],
                   $p['inviter'] ?? '', DailyProofRepository::bool($p['disqualified']) ? 'yes' : '', $p['dq_reason'] ?? '',
                   $r['finalRank'] ?? '', $r['finalPoints'] ?? '', $st === null ? 'season not ended: no ranks' : ($r === null ? 'excluded account' : '')];
    }
    $csv("{$slug}-participants.csv", ['user_id', 'username', 'display_name', 'email', 'country', 'age_18_confirmed', 'joined_at',
         'rules_accepted_at', 'rules_version', 'invited_by', 'disqualified', 'dq_reason', 'final_rank', 'final_points', 'note'], $rows);
}

admin_die('Unknown export.');
