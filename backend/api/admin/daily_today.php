<?php

declare(strict_types=1);

// Daily Challenge today panel: the active challenge, proof counts, the
// moderation queue (pending + reported), the latest proofs, today's twists and
// the force_live switch per city.

admin_require_login();
require_once __DIR__ . '/daily_common.php';

$self = '/admin/daily/today';
// The removal reason, from the list the player sees (PhotoRemovedNotify, 2026-12-21).
$reasonSelect = '<select name="reason_key" required><option value="">Reason…</option>'
    . implode('', array_map(static fn($k, $l) => '<option value="' . htmlspecialchars($k) . '">' . htmlspecialchars($l) . '</option>',
        array_keys(PhotoRemovedNotify::REASONS), PhotoRemovedNotify::REASONS)) . '</select>';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $p     = $_POST;
    $proof = (string) ($p['proof_id'] ?? '');
    match ((string) ($p['action'] ?? '')) {
        'approve'         => daily_action(fn() => DailyModerationService::approveProof($proof), 'Approved - it is live with its cards.', $self . '#queue'),
        'reject'          => daily_action(fn() => DailyModerationService::rejectProof($proof, (string) ($p['reason'] ?? '')), 'Rejected - the author sees your reason.', $self . '#queue'),
        'dismiss_reports' => daily_action(fn() => DailyModerationService::resolveReports($proof, 'dismissed'), 'Reports dismissed.', $self . '#queue'),
        'remove_proof'    => daily_action(function () use ($proof, $p) {
            if (!PhotoRemovedNotify::isReason($p['reason_key'] ?? null)) throw new InvalidArgumentException('Pick a reason for the removal (the player is told).');
            DailyAdminService::removeProof($proof, (string) ($p['reason'] ?? ''), (string) $p['reason_key']);
        }, 'Proof removed. The player is told why.', $self . '#latest'),
        'keep_comment'    => daily_action(fn() => PhotoComments::resolveReports((int) ($p['comment_id'] ?? 0), 'keep'), 'Comment kept (reports dismissed).', $self . '#comments'),
        'remove_comment'  => daily_action(fn() => PhotoComments::resolveReports((int) ($p['comment_id'] ?? 0), 'remove'), 'Comment removed.', $self . '#comments'),
        'remove_twist'    => daily_action(fn() => DailyAdminService::removeTwist((string) ($p['twist_id'] ?? '')), 'Twist removed.', $self . '#twists'),
        'force_live'      => daily_action(function () use ($p) {
            $cityId = (string) ($p['city_id'] ?? '');
            if ($cityId === '' && ($p['city_name'] ?? '') !== '') {
                $cityId = (string) CityRepository::findChannelIdByName((string) $p['city_name']);
            }
            $live = ($p['live'] ?? '') === '1';
            DailyAdminService::setForceLive($cityId, $live);
            return ($live ? 'City is live: ' : 'City is no longer live: ') . $cityId . '.';
        }, 'Saved.', $self . '#cities'),
        default => admin_redirect($self),
    };
}

$date      = DailyClock::currentDate();
$challenge = DailyChallengeRepository::findPublishedByDate($date);
$full      = $challenge ? DailyAdminService::find($challenge['id']) : null;
$stats     = $challenge ? DailyAdminService::todayStats($challenge['id']) : ['approved' => 0, 'pending' => 0, 'byCity' => []];
$queue     = DailyModerationService::queue(50);
$reportedComments = PhotoComments::reportedQueue(50);
$latest    = $challenge ? DailyProofRepository::listApproved($challenge['id'], null, null, 20) : [];
$twists    = $challenge ? DailyAdminService::twistsFor($challenge['id']) : [];
$runStmt   = Database::pdo()->prepare("SELECT * FROM daily_drop_runs WHERE challenge_date = ?");
$runStmt->execute([$date]);
$run       = $runStmt->fetch(PDO::FETCH_ASSOC) ?: null;

$cityName = function (?string $cityId): string {
    if ($cityId === null) return '-';
    return CityRepository::findById((int) substr($cityId, 5))['name'] ?? $cityId;
};
$left = DailyClock::secondsLeft();

/** One proof row: photo, author, city, caption, label. */
$proofCell = function (array $r) use ($cityName): string {
    $label = DailyProofRepository::bool($r['is_local']) ? '🌍 Local' : '🧭 Traveler';
    return '<div style="display:flex;gap:10px;align-items:flex-start">'
        . '<a href="' . dh($r['photo_url']) . '" target="_blank"><img class="daily-thumb" src="' . dh(R2Uploader::thumbProxy($r['photo_url'])) . '" alt=""></a>'
        // Dual photo: the selfie next to it (moderated with the post).
        . (($r['selfie_url'] ?? null) !== null
            ? '<a href="' . dh($r['selfie_url']) . '" target="_blank" title="Selfie"><img class="daily-thumb" style="width:40px;height:54px" src="' . dh(R2Uploader::thumbProxy($r['selfie_url'])) . '" alt="Selfie"></a>'
            : '')
        . '<div><strong>@' . dh($r['username'] ?: $r['display_name']) . '</strong> <span class="daily-muted">' . dh($label) . ' · ' . dh($cityName($r['city_id'])) . '</span>'
        . ($r['edited_at'] ? ' <span class="badge" style="background:var(--surface-2);color:var(--text)">edited</span>' : '')
        . '<div style="margin-top:4px">' . ($r['caption'] !== null ? dh($r['caption']) : '<span class="daily-muted">no caption</span>') . '</div>'
        . ($r['price_amount'] !== null ? '<div class="daily-muted">' . dh(rtrim(rtrim((string) $r['price_amount'], '0'), '.') . ' ' . $r['price_currency']) . '</div>' : '')
        . (($r['place_id'] ?? null) !== null
            ? '<div class="daily-muted">📍 ' . dh((string) $r['spot_name'])
              . (($r['spot_status'] ?? null) === 'pending' ? ' <strong>· new place</strong>' : '')
              . ($r['distance_m'] !== null ? ' · ' . (int) $r['distance_m'] . ' m' : '') . '</div>'
            : ($r['place_lat'] !== null ? '<div class="daily-muted">📍 ' . dh($r['place_name'] ?: ($r['place_lat'] . ', ' . $r['place_lng'])) . '</div>' : ''))
        . '<div class="daily-muted">' . dh($r['challenge_date']) . ' · posted ' . dh(date('j M H:i', strtotime($r['created_at']))) . '</div>'
        . '</div></div>';
};

admin_head('Daily today');
admin_nav('/admin/daily');
daily_styles();
?>
<div class="admin-main">
    <?php daily_head($self, 'Today', 'Today\'s challenge as it happens: photos to moderate, reported photos and comments, the morning push.'); ?>
    <?= flash_html() ?>

    <div class="form-card">
        <?php if ($challenge): ?>
            <div class="daily-muted"><?= dh($date) ?> · <?= dh(daily_window_label($date)) ?> · <?= floor($left / 3600) ?>h<?= sprintf('%02d', floor($left % 3600 / 60)) ?> left</div>
            <div style="font-size:18px;font-weight:600;color:var(--text);margin:6px 0"><?= dh(daily_text($full['text_i18n'])) ?></div>
            <a class="btn btn-secondary btn-sm" href="/admin/daily/<?= dh($challenge['id']) ?>">Open in the editor</a>
        <?php else: ?>
            <div style="color:var(--bad);font-weight:600">Nothing is live for <?= dh($date) ?>.</div>
        <?php endif; ?>
        <div class="daily-muted" style="margin-top:8px">Drop: <?= $run ? dh($run['status'] . ($run['source'] ? ' · ' . $run['source'] : '') . ($run['error'] ? ' · ' . $run['error'] : '')) : 'not run yet' ?></div>
    </div>

    <div class="stats-row">
        <div class="stat-card"><div class="stat-value"><?= $stats['approved'] ?></div><div class="stat-label">approved proofs</div></div>
        <div class="stat-card"><div class="stat-value" style="<?= count($queue['pending']) ? 'color:var(--warn)' : '' ?>"><?= count($queue['pending']) ?></div><div class="stat-label">waiting for review</div></div>
        <div class="stat-card"><div class="stat-value" style="<?= count($queue['reported']) ? 'color:var(--bad)' : '' ?>"><?= count($queue['reported']) ?></div><div class="stat-label">reported</div></div>
        <?php foreach (array_slice($stats['byCity'], 0, 5, true) as $cid => $n): ?>
            <div class="stat-card"><div class="stat-value"><?= (int) $n ?></div><div class="stat-label"><?= dh($cityName($cid)) ?></div></div>
        <?php endforeach; ?>
    </div>

    <h3 id="queue" style="margin:8px 0">Waiting for review (oldest first)</h3>
    <div class="table-wrapper"><table class="daily-stack"><tbody>
    <?php foreach ($queue['pending'] as $r): ?>
        <tr>
            <td><?= $proofCell($r) ?></td>
            <td class="td-actions" style="min-width:300px">
                <form method="POST" action="<?= $self ?>" style="display:inline"><?= csrf_input() ?>
                    <input type="hidden" name="action" value="approve"><input type="hidden" name="proof_id" value="<?= dh($r['id']) ?>">
                    <button class="btn btn-primary btn-sm" type="submit">Approve</button></form>
                <form method="POST" action="<?= $self ?>" class="daily-inline" style="margin-top:6px"><?= csrf_input() ?>
                    <input type="hidden" name="action" value="reject"><input type="hidden" name="proof_id" value="<?= dh($r['id']) ?>">
                    <input type="text" name="reason" placeholder="Reason (the author sees it)" required>
                    <button class="btn btn-danger btn-sm" type="submit">Reject</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if ($queue['pending'] === []): ?><tr><td class="no-results">Nothing waiting. 🎉</td></tr><?php endif; ?>
    </tbody></table></div>

    <?php
    // Who reported, one line each: the account (linked) or the guest, the reason, the note, when.
    $reportersList = static function ($json): string {
        $list = is_string($json) ? (json_decode($json, true) ?: []) : (is_array($json) ? $json : []);
        if ($list === []) return '';
        $out = '';
        foreach ($list as $x) {
            if (!empty($x['userId'])) {
                $who = '<a href="/admin/users/' . dh(rawurlencode((string) $x['userId'])) . '/edit">'
                     . dh(!empty($x['username']) ? '@' . $x['username'] : (string) ($x['name'] ?? 'account')) . '</a>';
            } elseif (!empty($x['guestId'])) {
                $who = '<span class="muted" title="' . dh((string) $x['guestId']) . '">Guest ' . dh(substr((string) $x['guestId'], 0, 8)) . '</span>';
            } else {
                $who = '<span class="muted">unknown</span>';
            }
            $out .= '<li>' . $who . ' · ' . dh(str_replace('_', ' ', (string) ($x['reason'] ?? '')))
                  . (!empty($x['details']) ? ' · <em>“' . dh(mb_substr((string) $x['details'], 0, 200)) . '”</em>' : '')
                  . ' <span class="muted">· ' . date('M j, H:i', (int) ($x['at'] ?? 0)) . '</span></li>';
        }
        return '<ul style="margin:4px 0 0;padding-left:18px;color:var(--text);font-size:12px">' . $out . '</ul>';
    };
    ?>
    <?php if ($queue['reported'] !== []): ?>
        <h3 style="margin:18px 0 8px">Reported (still visible)</h3>
        <div class="table-wrapper"><table class="daily-stack"><tbody>
        <?php foreach ($queue['reported'] as $r): ?>
            <tr>
                <td><?= $proofCell($r) ?><div style="margin-top:6px;color:var(--bad)"><?= (int) $r['report_count'] ?> report(s): <?= dh(str_replace(',', ', ', (string) $r['reasons'])) ?></div><?= $reportersList($r['reporters'] ?? null) ?></td>
                <td class="td-actions" style="min-width:300px">
                    <form method="POST" action="<?= $self ?>" style="display:inline"><?= csrf_input() ?>
                        <input type="hidden" name="action" value="dismiss_reports"><input type="hidden" name="proof_id" value="<?= dh($r['id']) ?>">
                        <button class="btn btn-secondary btn-sm" type="submit">Keep (dismiss reports)</button></form>
                    <form method="POST" action="<?= $self ?>" class="daily-inline" style="margin-top:6px"><?= csrf_input() ?>
                        <input type="hidden" name="action" value="remove_proof"><input type="hidden" name="proof_id" value="<?= dh($r['id']) ?>">
                        <?= $reasonSelect ?>
                        <button class="btn btn-danger btn-sm" type="submit">Remove</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>

    <?php if ($reportedComments !== []): ?>
        <h3 id="comments" style="margin:18px 0 8px">Reported comments (hidden from <?= PhotoComments::REPORT_HIDE_THRESHOLD ?> reports)</h3>
        <div class="table-wrapper"><table class="daily-stack"><tbody>
        <?php foreach ($reportedComments as $c): ?>
            <tr>
                <td>
                    <div style="display:flex;gap:10px;align-items:flex-start">
                        <img src="<?= dh((string) $c['photo_url']) ?>" alt="" style="width:56px;height:56px;object-fit:cover;border-radius:6px">
                        <div>
                            <strong>@<?= dh((string) ($c['username'] ?? $c['display_name'])) ?></strong>
                            <?= $c['hidden_at'] !== null ? '<span style="color:var(--bad)">· hidden</span>' : '' ?>
                            <div style="margin-top:4px;white-space:pre-wrap"><?= dh((string) $c['body']) ?></div>
                            <div style="margin-top:6px;color:var(--bad)"><?= (int) $c['report_count'] ?> report(s): <?= dh(str_replace(',', ', ', (string) $c['reasons'])) ?></div>
                            <?= $reportersList($c['reporters'] ?? null) ?>
                        </div>
                    </div>
                </td>
                <td class="td-actions" style="min-width:220px">
                    <form method="POST" action="<?= $self ?>" style="display:inline"><?= csrf_input() ?>
                        <input type="hidden" name="action" value="keep_comment"><input type="hidden" name="comment_id" value="<?= (int) $c['id'] ?>">
                        <button class="btn btn-secondary btn-sm" type="submit">Keep</button></form>
                    <form method="POST" action="<?= $self ?>" style="display:inline"><?= csrf_input() ?>
                        <input type="hidden" name="action" value="remove_comment"><input type="hidden" name="comment_id" value="<?= (int) $c['id'] ?>">
                        <button class="btn btn-danger btn-sm" type="submit">Remove</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>

    <h3 id="latest" style="margin:18px 0 8px">Latest approved proofs</h3>
    <div class="table-wrapper"><table class="daily-stack"><tbody>
    <?php foreach ($latest as $r): ?>
        <tr>
            <td><?= $proofCell($r) ?></td>
            <td class="td-actions" style="min-width:300px">
                <form method="POST" action="<?= $self ?>" class="daily-inline" onsubmit="return confirm('Remove this proof and its cards?')"><?= csrf_input() ?>
                    <input type="hidden" name="action" value="remove_proof"><input type="hidden" name="proof_id" value="<?= dh($r['id']) ?>">
                    <?= $reasonSelect ?>
                    <button class="btn btn-danger btn-sm" type="submit">Remove</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if ($latest === []): ?><tr><td class="no-results">No approved proof yet.</td></tr><?php endif; ?>
    </tbody></table></div>

    <h3 id="twists" style="margin:18px 0 8px">Today's Local Twists</h3>
    <div class="table-wrapper"><table class="daily-stack"><tbody>
    <?php foreach ($twists as $cid => $t): ?>
        <tr>
            <td><strong><?= dh($cityName($cid)) ?></strong> <?= DailyRules::isLive($cid) ? '' : '<span class="daily-muted">(city not live: hidden)</span>' ?><div><?= dh($t['text']) ?></div>
                <div class="daily-muted"><?= $t['author_username'] ? '@' . dh($t['author_username']) : '' ?><?= $t['author_credit'] ? ' ' . dh($t['author_credit']) : '' ?></div></td>
            <td class="td-actions">
                <form method="POST" action="<?= $self ?>" onsubmit="return confirm('Remove this twist?')"><?= csrf_input() ?>
                    <input type="hidden" name="action" value="remove_twist"><input type="hidden" name="twist_id" value="<?= dh($t['id']) ?>">
                    <button class="btn btn-danger btn-sm" type="submit">Remove</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if ($twists === []): ?><tr><td class="no-results">No twist today.</td></tr><?php endif; ?>
    </tbody></table></div>

    <?php try { $flagged = DailyVotes::flaggedVoters(); } catch (\Throwable $e) { $flagged = []; } ?>
    <h3 style="margin:18px 0 8px">Heavy voters (last 14 days)</h3>
    <div class="form-card">
        <p class="daily-muted">Voted for <?= (int) round(DailyVotes::FLAG_SHARE * 100) ?>% or more of a city's answers (<?= DailyVotes::FLAG_MIN_ANSWERS ?>+ answers) on a day. Flagged at each close, never blocked: check before acting.</p>
        <?php if ($flagged === []): ?><p class="daily-muted">Nobody flagged.</p><?php else: ?>
        <table class="table"><tr><th>Account</th><th>Days flagged</th><th>Highest share</th><th>Last</th></tr>
            <?php foreach ($flagged as $f): ?>
                <tr><td>@<?= dh((string) $f['username']) ?></td><td><?= (int) $f['days'] ?></td><td><?= (int) $f['max_share'] ?>%</td><td><?= dh((string) $f['last_date']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>

    <h3 id="cities" style="margin:18px 0 8px">Live cities</h3>
    <div class="form-card">
        <?php foreach (DailyRules::liveCityIds() as $cid): ?>
            <form method="POST" action="<?= $self ?>" class="daily-inline" style="margin-bottom:8px"><?= csrf_input() ?>
                <input type="hidden" name="action" value="force_live"><input type="hidden" name="city_id" value="<?= dh($cid) ?>"><input type="hidden" name="live" value="0">
                <span class="badge badge-live">live</span> <strong><?= dh($cityName($cid)) ?></strong>
                <button class="btn btn-secondary btn-sm" type="submit" onclick="return confirm('Turn this city off? Its twist and city cards stop.')">Turn off</button>
            </form>
        <?php endforeach; ?>
        <?php if (DailyRules::liveCityIds() === []): ?><p class="daily-muted" style="margin-bottom:8px">No live city: World only.</p><?php endif; ?>
        <form method="POST" action="<?= $self ?>" class="daily-inline" style="margin-top:8px"><?= csrf_input() ?>
            <input type="hidden" name="action" value="force_live"><input type="hidden" name="live" value="1">
            <div class="city-picker" style="min-width:240px">
                <input type="text" class="city-picker-search" placeholder="Search a city…" autocomplete="off">
                <input type="hidden" name="city_name" value="">
                <ul class="city-picker-options" hidden></ul>
            </div>
            <button class="btn btn-primary btn-sm" type="submit">Make live</button>
        </form>
    </div>
</div>
<script>initCityPickers(<?= json_encode(array_map(fn($c) => ['name' => $c['name'], 'country' => $c['country']], CityRepository::all()), JSON_UNESCAPED_UNICODE) ?>);</script>
<?php admin_foot();
