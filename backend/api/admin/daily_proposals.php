<?php

declare(strict_types=1);

// Daily Challenge proposals inbox (V2-05): users' challenge proposals (approve
// with a date or to the reserve, after editing; or reject with a reason),
// locals' Local Twist proposals for upcoming days (pick or reject), and the
// rejection reason templates.

admin_require_login();
require_once __DIR__ . '/daily_common.php';

$self = '/admin/daily/proposals';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $p      = $_POST;
    $reason = static function (array $p): string {
        $tpl   = trim((string) ($p['template'] ?? ''));
        $extra = trim((string) ($p['reason_extra'] ?? ''));
        return trim($tpl . ($tpl !== '' && $extra !== '' ? ' ' : '') . $extra);
    };
    match ((string) ($p['action'] ?? '')) {
        'approve' => daily_action(fn() => DailyProposals::approve((string) ($p['id'] ?? ''), [
                'text' => (string) ($p['text'] ?? ''), 'context' => (string) ($p['context'] ?? ''),
                'theme' => (string) ($p['theme'] ?? ''), 'twistText' => (string) ($p['twist_text'] ?? ''),
                'date' => (string) ($p['date'] ?? ''), 'reserve' => ($p['to'] ?? '') === 'reserve',
            ]), ($p['to'] ?? '') === 'reserve' ? 'Approved - it is in the reserve.' : 'Approved and scheduled.', $self),
        'reject' => daily_action(fn() => DailyProposals::reject((string) ($p['id'] ?? ''), $reason($p)),
            'Rejected: the author gets a push with your reason, and sees it in the app.', $self),
        'pick_twist' => daily_action(fn() => DailyTwistProposals::pick((string) ($p['twist_id'] ?? '')),
            'Twist picked.', $self . '#twists'),
        'reject_twist' => daily_action(fn() => DailyTwistProposals::reject((string) ($p['twist_id'] ?? ''), $reason($p)),
            'Twist proposal rejected.', $self . '#twists'),
        'add_template' => daily_action(fn() => DailyProposals::addTemplate((string) ($p['text'] ?? '')),
            'Template added.', $self . '#templates'),
        'delete_template' => daily_action(fn() => DailyProposals::deleteTemplate((int) ($p['template_id'] ?? 0)),
            'Template deleted.', $self . '#templates'),
        // The day's winner sets a challenge (WinnerChallenge).
        'winner_switch' => daily_action(fn() => AppConfig::saveSetting(WinnerChallenge::SETTING, ($p['on'] ?? '') === '1' ? '1' : '0', admin_actor()),
            ($p['on'] ?? '') === '1' ? "On: the planned days' winners get the right at the close." : 'Off: no winner gets the right.', $self . '#winner'),
        'winner_daily' => daily_action(fn() => WinnerChallenge::setDaily(($p['on'] ?? '') === '1' ? (string) ($p['until'] ?? '') : null, admin_actor()),
            ($p['on'] ?? '') === '1' ? 'Daily trial on: every day up to ' . (string) ($p['until'] ?? '') . ', its winner sets the challenge of 4 days later.' : 'Daily trial off.', $self . '#winner'),
        // @hilads announces the winner (WinnerAnnounce): World posts, and the private message to the winner.
        'winner_announce' => daily_action(function () use ($p): void {
            AppConfig::saveSetting(WinnerAnnounce::WORLD_SETTING, ($p['world'] ?? '') === '1' ? '1' : '0', admin_actor());
            AppConfig::saveSetting(WinnerAnnounce::DM_SETTING, ($p['dm'] ?? '') === '1' ? '1' : '0', admin_actor());
        }, 'Saved: World announcements ' . (($p['world'] ?? '') === '1' ? 'on' : 'off') . ', private message ' . (($p['dm'] ?? '') === '1' ? 'on' : 'off') . '.', $self . '#winner'),
        'winner_plan' => daily_action(fn() => WinnerChallenge::planDay((string) ($p['win_date'] ?? ''), (string) ($p['target_date'] ?? '')),
            'Day planned.', $self . '#winner'),
        'winner_preview_add' => daily_action(fn() => 'Preview on for @' . WinnerChallenge::addPreview((string) ($p['username'] ?? ''), admin_actor())
            . ": open Hilads on that phone (pull Today to refresh). Nothing is written to the results.", '', $self . '#winner-preview'),
        'winner_preview_remove' => daily_action(fn() => WinnerChallenge::removePreview((string) ($p['user_id'] ?? ''), admin_actor()),
            'Preview off for that account.', $self . '#winner-preview'),
        'winner_unplan' => daily_action(fn() => WinnerChallenge::unplanDay((string) ($p['win_date'] ?? '')),
            'Day removed.', $self . '#winner'),
        'winner_approve' => (function () use ($p, $self): never {
            try {
                [$ch, $n, $moved] = WinnerChallenge::approve((string) ($p['id'] ?? ''), (string) ($p['text'] ?? ''), (string) ($p['theme'] ?? ''));
                flash_set('success', 'Approved: in the calendar on ' . $ch['challenge_date'] . '. '
                    . ($moved === 'drafts' ? 'The planned challenge went back to the drafts (undated). ' : ($moved !== null ? "The planned challenge moved to {$moved}. " : ''))
                    . ($n > 0 ? "{$n} of 18 translations generated: read them below before it goes live." : 'No translations generated (no ANTHROPIC_API_KEY on Render, or the call failed): add them below.')
                    . ' The player got a push.');
                admin_redirect('/admin/daily/' . $ch['id'] . '#translations');
            } catch (InvalidArgumentException $e) {
                flash_set('error', $e->getMessage());
                admin_redirect($self . '#winner');
            }
        })(),
        'winner_again' => daily_action(fn() => WinnerChallenge::askAgain((string) ($p['id'] ?? ''), (string) ($p['message'] ?? '')),
            'Sent: the player reads your message and can send another idea.', $self . '#winner'),
        'winner_reject' => daily_action(fn() => WinnerChallenge::reject((string) ($p['id'] ?? ''), $reason($p)),
            'Rejected: the player gets a push with your reason.', $self . '#winner'),
        default => admin_redirect($self),
    };
}

$pending   = DailyProposals::listPending();
$winnerOn      = WinnerChallenge::enabled();
$winnerUntil   = WinnerChallenge::dailyUntil();
$winnerLines   = WinnerChallenge::dayLines();
$winnerStats   = WinnerChallenge::trialStats();
$winnerArmed   = WinnerChallenge::armed();
$winnerPreview = WinnerChallenge::previews();
$previewNames  = [];
if ($winnerPreview !== []) {
    $ids = array_keys($winnerPreview);
    $st = Database::pdo()->prepare('SELECT id, username FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) $previewNames[$u['id']] = $u['username'];
}
$winnerDays    = WinnerChallenge::days();
$winnerPending = WinnerChallenge::pending();
$winnerRights  = WinnerChallenge::recentRights();
$twists    = DailyTwistProposals::listPending();
$reviewed  = DailyProposals::listReviewed();
$templates = DailyProposals::templates();

/** The reject controls: a template, plus optional words. */
function daily_reason_fields(array $templates): string
{
    $html = '<select name="template"><option value="">Reason…</option>';
    foreach ($templates as $t) {
        $html .= '<option value="' . dh($t['text']) . '">' . dh(mb_strimwidth($t['text'], 0, 60, '…')) . '</option>';
    }
    return $html . '</select> <input type="text" name="reason_extra" placeholder="Add words (optional)" maxlength="200">';
}

admin_head('Daily proposals');
admin_nav('/admin/daily');
daily_styles();
?>
<div class="admin-main">
    <?php daily_head('/admin/daily/proposals', 'Proposals', 'Challenges and Local twists suggested by players. Approve to schedule them, or reject with a reason.'); ?>
    <?= flash_html() ?>

    <?php // The lists first (owner, 2026-12-26): what waits for a review; the winner setup below them. ?>
    <h3 style="margin:14px 0 8px">Winners' challenges to review (<?= count($winnerPending) ?>)</h3>
    <?php if ($winnerPending === []): ?><p class="daily-muted">Nothing waiting.</p><?php endif; ?>
    <?php foreach ($winnerPending as $w): $proof = DailyProofRepository::findById((string) $w['proof_id']); $thumb = $proof !== null ? (DailyProofRepository::format($proof)['thumbUrl'] ?? null) : null; ?>
        <div class="form-card" style="border:2px solid #B7862B">
            <div style="display:flex;gap:12px;align-items:flex-start">
                <?php if ($thumb): ?><img src="<?= dh($thumb) ?>" alt="" style="width:72px;height:90px;object-fit:cover;border-radius:10px"><?php endif; ?>
                <p class="daily-muted" style="margin:0">
                    @<?= dh($w['username'] ?: $w['display_name']) ?><?= $w['city_name'] ? ' · ' . dh($w['city_name']) : '' ?>
                    · <?= (int) $w['place'] === 1 ? 'winner' : 'runner-up (the winner let it pass)' ?> of <?= dh($w['win_date']) ?>
                    <?= $proof !== null ? ' · ♥ ' . (int) $proof['vote_count'] : '' ?>
                    <br>For <strong><?= dh(date('l j F', strtotime($w['target_date'] . ' 12:00 UTC'))) ?></strong> · sent <?= dh(date('j M H:i', strtotime($w['created_at']))) ?>
                    <?= !empty($w['locale']) && $w['locale'] !== 'en' ? ' · written in <strong>' . dh($w['locale']) . '</strong> (approve as is: the English comes from the translation; edit it: your text is the English)' : '' ?>
                    <?php $cut = WinnerChallenge::reviewCutoff((string) $w['target_date']); $dailyW = WinnerChallenge::dailyActive((string) $w['win_date']); ?>
                    <?= $dailyW ? '<br><strong>Approve before ' . dh($cut->format('D j M H:i')) . ' UTC</strong>, or your planned challenge runs.' : '' ?>
                </p>
            </div>
            <form method="POST" action="<?= $self ?>" style="margin-top:10px">
                <?= csrf_input() ?><input type="hidden" name="action" value="winner_approve"><input type="hidden" name="id" value="<?= dh($w['id']) ?>">
                <div class="form-group">
                    <label>Challenge (edit the wording if needed)</label>
                    <textarea name="text" rows="2" maxlength="<?= DailyProposals::TEXT_MAX ?>" class="dp-text" required><?= dh($w['text']) ?></textarea>
                    <div class="daily-counter"></div>
                </div>
                <div class="form-group"><label>Theme</label><?= daily_theme_select($w['theme'], null) ?></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit">Approve for <?= dh($w['target_date']) ?></button>
                    <span class="daily-muted">The planned challenge of that day <?= $dailyW ? 'goes back to the drafts' : 'moves to the next free day' ?>; translations are generated, you read them next.</span></div>
            </form>
            <form method="POST" action="<?= $self ?>" style="margin-top:10px">
                <?= csrf_input() ?><input type="hidden" name="action" value="winner_again"><input type="hidden" name="id" value="<?= dh($w['id']) ?>">
                <input type="text" name="message" maxlength="<?= WinnerChallenge::MESSAGE_MAX ?>" placeholder="Reason, for the player (they can send another one<?= $dailyW ? ' before their deadline' : '' ?>)" style="min-width:320px" required>
                <button class="btn btn-secondary btn-sm" type="submit">Refuse, they can send another</button>
            </form>
            <form method="POST" action="<?= $self ?>" style="margin-top:8px">
                <?= csrf_input() ?><input type="hidden" name="action" value="winner_reject"><input type="hidden" name="id" value="<?= dh($w['id']) ?>">
                <?= daily_reason_fields($templates) ?>
                <button class="btn btn-danger btn-sm" type="submit">Reject</button>
            </form>
        </div>
    <?php endforeach; ?>
    <?php if ($winnerRights !== []): ?>
        <details style="margin:6px 0 14px"><summary class="daily-muted">Recent winners (<?= count($winnerRights) ?>)</summary>
        <div class="table-wrapper"><table>
            <thead><tr><th>Day</th><th>Place</th><th>Player</th><th>For</th><th>Status</th><th>Deadline (UTC)</th></tr></thead>
            <tbody>
            <?php foreach ($winnerRights as $r): ?>
                <tr><td class="td-mono"><?= dh($r['win_date']) ?></td><td><?= (int) $r['place'] === 1 ? 'winner' : 'runner-up' ?></td>
                    <td>@<?= dh($r['username']) ?></td><td class="td-mono"><?= dh($r['target_date']) ?></td>
                    <td><?= dh($r['status']) ?><?= $r['message'] ? '<div class="daily-muted">' . dh($r['message']) . '</div>' : '' ?></td>
                    <td class="td-mono"><?= dh(gmdate('j M H:i', strtotime($r['deadline_at']))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></details>
    <?php endif; ?>

    <h3 style="margin:6px 0 8px">Challenge proposals (<?= count($pending) ?>)</h3>
    <?php if ($pending === []): ?><p class="daily-muted">Nothing waiting.</p><?php endif; ?>
    <?php foreach ($pending as $r): ?>
        <div class="form-card">
            <p class="daily-muted" style="margin-bottom:8px">
                @<?= dh($r['username'] ?: $r['display_name']) ?><?= $r['city_name'] ? ' · ' . dh($r['city_name']) : '' ?>
                · <?= dh(date('j M H:i', strtotime($r['created_at']))) ?>
                <?= $r['why'] ? '<br>Why: <em>' . dh($r['why']) . '</em>' : '' ?>
            </p>
            <form method="POST" action="<?= $self ?>">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="id" value="<?= dh($r['id']) ?>">
                <div class="form-group">
                    <label>Challenge (English, edit if needed)</label>
                    <textarea name="text" rows="2" maxlength="<?= DailyProposals::TEXT_MAX ?>" class="dp-text" required><?= dh($r['text']) ?></textarea>
                    <div class="daily-counter"></div>
                </div>
                <div class="form-group"><label>Context (optional)</label><textarea name="context" rows="2"></textarea></div>
                <div class="form-group"><label>Theme</label><?= daily_theme_select($r['theme'], null) ?></div>
                <?php if ($r['twist_text'] !== null || $r['city_id'] !== null): ?>
                    <div class="form-group">
                        <label>Local Twist for <?= dh($r['city_name'] ?? 'their city') ?> (optional, credited to the author)</label>
                        <textarea name="twist_text" rows="2" maxlength="<?= DailyAdminService::TWIST_MAX ?>"><?= dh($r['twist_text'] ?? '') ?></textarea>
                    </div>
                <?php endif; ?>
                <div class="form-group">
                    <label>Date (next free <?= dh(DailyThemes::name($r['theme'])) ?> day suggested)</label>
                    <input type="date" name="date" value="<?= dh($r['suggested_date']) ?>">
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" name="to" value="date">Approve on this date</button>
                    <button class="btn btn-secondary" type="submit" name="to" value="reserve" formnovalidate>Approve to the reserve</button>
                </div>
            </form>
            <form method="POST" action="<?= $self ?>" style="margin-top:10px">
                <?= csrf_input() ?>
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="id" value="<?= dh($r['id']) ?>">
                <?= daily_reason_fields($templates) ?>
                <button class="btn btn-danger btn-sm" type="submit">Reject</button>
            </form>
        </div>
    <?php endforeach; ?>

    <h3 id="twists" style="margin:18px 0 8px">Local Twist proposals for upcoming days (<?= count($twists) ?>)</h3>
    <div class="table-wrapper"><table>
        <thead><tr><th>Day</th><th>City</th><th>Proposal</th><th>By</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($twists as $t): ?>
            <tr>
                <td class="td-mono"><a href="/admin/daily/<?= dh($t['challenge_id']) ?>#twists"><?= dh($t['challenge_date']) ?></a></td>
                <td><?= dh($t['city_name'] ?? '') ?></td>
                <td><?= dh($t['text']) ?><div class="daily-muted"><?= dh(mb_strimwidth(daily_text($t['text_i18n']), 0, 70, '…')) ?></div></td>
                <td class="daily-muted">@<?= dh($t['username'] ?: $t['display_name']) ?></td>
                <td class="td-actions">
                    <form method="POST" action="<?= $self ?>" style="display:inline">
                        <?= csrf_input() ?><input type="hidden" name="action" value="pick_twist"><input type="hidden" name="twist_id" value="<?= dh($t['id']) ?>">
                        <button class="btn btn-primary btn-sm" type="submit">Pick</button>
                    </form>
                    <form method="POST" action="<?= $self ?>" style="display:inline">
                        <?= csrf_input() ?><input type="hidden" name="action" value="reject_twist"><input type="hidden" name="twist_id" value="<?= dh($t['id']) ?>">
                        <?= daily_reason_fields($templates) ?>
                        <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($twists === []): ?><tr><td colspan="5" class="no-results">Nothing waiting.</td></tr><?php endif; ?>
        </tbody>
    </table></div>

    <h3 id="winner" style="margin:6px 0 8px">The day's winner sets a challenge</h3>
    <div class="form-card" style="border:2px solid <?= $winnerUntil !== null ? '#17864C' : '#ccc' ?>">
        <form method="POST" action="<?= $self ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <?= csrf_input() ?><input type="hidden" name="action" value="winner_daily">
            <strong>Winner sets the challenge: daily</strong>
            <strong><?= $winnerUntil !== null ? 'On until ' . dh(date('D j M', strtotime($winnerUntil . ' 12:00 UTC'))) : 'Off' ?></strong>
            <label>Last day <input type="date" name="until" value="<?= dh($winnerUntil ?? '2026-12-31') ?>"></label>
            <button class="btn btn-sm btn-primary" type="submit" name="on" value="1"><?= $winnerUntil !== null ? 'Save' : 'Turn on' ?></button>
            <?php if ($winnerUntil !== null): ?><button class="btn btn-sm btn-secondary" type="submit" name="on" value="0">Turn off</button><?php endif; ?>
        </form>
        <form method="POST" action="<?= $self ?>" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:8px">
            <?= csrf_input() ?><input type="hidden" name="action" value="winner_announce">
            <strong>@hilads</strong>
            <label class="check"><input type="checkbox" name="world" value="1"<?= WinnerAnnounce::worldOn() ? ' checked' : '' ?>> World announcements (the winner, then their day)</label>
            <label class="check"><input type="checkbox" name="dm" value="1"<?= WinnerAnnounce::dmOn() ? ' checked' : '' ?>> Private message to the winner / runner-up</label>
            <button class="btn btn-sm" type="submit">Save</button>
            <a href="/admin/messages/hilads" class="daily-muted">Replies: @hilads inbox<?= ($hn = (int) (admin_badges()['hilads'] ?? 0)) > 0 ? " ({$hn} new)" : '' ?></a>
        </form>
        <p class="daily-muted" style="margin:6px 0 0">Every challenge day up to the last day: its winner (same rule and exclusions) sets the challenge of 4 days later.
            24 h after the close, then the runner-up 8 h, then it is lost. One right per player in any 7 days (the next in the ranking gets it).
            Your planned challenge stays until you approve theirs, then goes back to the drafts. Nothing can be approved later than 12 h before the day goes live:
            a proposal still waiting then lapses and your challenge runs. A refusal adds no time. A reminder push 6 h before each deadline. No points.
            The planned days below still work on their own (the switch next).</p>
        <div class="table-wrapper" style="margin-top:10px"><table>
            <thead><tr><th>Winner of</th><th>Player</th><th>Deadline (UTC)</th><th>Status</th><th>For</th></tr></thead>
            <tbody>
            <?php $wLabel = ['today' => ['b-info', 'today, not closed'], 'waiting' => ['b-warn', 'waiting'], 'sent' => ['b-warn', 'sent'], 'approved' => ['b-ok', 'approved'],
                             'refused' => ['b-bad', 'refused'], 'runner_up' => ['b-warn', 'passed to runner-up'], 'lost' => ['b-mute', 'lost'], 'skipped' => ['b-mute', 'skipped']]; ?>
            <?php foreach ($winnerLines as $l): [$cls, $lab] = $wLabel[$l['status']] ?? ['b-mute', $l['status']]; ?>
                <tr>
                    <td class="td-mono"><?= dh(date('D j M', strtotime($l['winDate'] . ' 12:00 UTC'))) ?></td>
                    <td><?= $l['username'] ? '@' . dh($l['username']) : '–' ?><?= $l['runnerUp'] ? ' → @' . dh($l['runnerUp']) . ' (runner-up)' : '' ?></td>
                    <td class="td-mono"><?= $l['deadline'] ? dh(gmdate('D j M H:i', (int) $l['deadline'])) : '–' ?></td>
                    <td><span class="badge <?= $cls ?>"><?= dh($lab) ?></span><?= !empty($l['notOpened']) ? ' <span class="badge b-bad">form not opened after 12 h</span>' : '' ?><?= $l['note'] !== '' ? '<div class="daily-muted">' . dh($l['note']) . '</div>' : '' ?>
                        <?php if (!empty($l['dm'])): $dm = $l['dm']; ?><div class="daily-muted">@hilads message: <?= $dm['sent'] ? ($dm['opened'] ? 'read' : 'sent, not read') : 'none' ?> · form: <?= $dm['form'] ? 'opened' . ($dm['formFrom'] ? ' (from ' . dh($dm['formFrom']) . ')' : '') : 'not opened' ?></div><?php endif; ?></td>
                    <td class="td-mono"><?= $l['target'] ? dh(date('D j M', strtotime($l['target'] . ' 12:00 UTC'))) : '–' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($winnerLines === []): ?><tr><td colspan="5" class="no-results">No day yet.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <?php $ws = $winnerStats; $yn = static fn(bool $b) => $b ? 'yes' : 'no'; ?>
        <div style="margin-top:10px"><strong>Trial stats</strong> <span class="daily-muted">(since <?= dh(WinnerChallenge::TRIAL_FROM) ?>)</span>
            <ul style="margin:4px 0 0 18px;padding:0">
                <li>Rights given: <?= (int) $ws['rights'] ?> (<?= (int) $ws['players'] ?> players) · sent a proposal: <?= (int) $ws['sent'] ?><?= $ws['rights'] > 0 ? ' (' . round(100 * $ws['sent'] / $ws['rights']) . '%)' : '' ?></li>
                <li>Time to send: <?= $ws['medianHours'] !== null ? 'median ' . dh((string) $ws['medianHours']) . ' h, average ' . dh((string) $ws['avgHours']) . ' h' : '–' ?></li>
                <li>Photos per day: player-set days <?= $ws['playerPhotos'] !== null ? dh((string) $ws['playerPhotos']) . ' (' . (int) $ws['playerDays'] . ' days)' : '– (none yet)' ?> · your days <?= $ws['myPhotos'] !== null ? dh((string) $ws['myPhotos']) . ' (' . (int) $ws['myDays'] . ' days)' : '–' ?></li>
                <li>Winner active on their day: <?php if ($ws['ran'] === []): ?>– (no player-set day yet)<?php else: foreach ($ws['ran'] as $i => $r): ?><?= $i ? ' · ' : '' ?><?= dh($r['date']) ?> @<?= dh($r['username']) ?>: photo <?= $yn($r['posted']) ?>, liked <?= $yn($r['liked']) ?>, commented <?= $yn($r['commented']) ?><?php endforeach; endif; ?></li>
            </ul>
        </div>
    </div>
    <div class="form-card">
        <form method="POST" action="<?= $self ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <?= csrf_input() ?><input type="hidden" name="action" value="winner_switch">
            <strong><?= $winnerOn ? 'On' : 'Off' ?></strong>
            <span class="daily-muted">At the close of a planned day, its winner (most likes in the World ranking, ties to the earliest post; never test or internal accounts, banned accounts, removed photos, or a winner of the last 14 days) gets 24 h to send a challenge, then the runner-up 24 h. No points.</span>
            <button class="btn btn-sm <?= $winnerOn ? 'btn-secondary' : 'btn-primary' ?>" type="submit" name="on" value="<?= $winnerOn ? '0' : '1' ?>"><?= $winnerOn ? 'Turn off' : 'Turn on' ?></button>
        </form>
        <?php
            $a = $winnerArmed;
            $ok = $a['migrated'] && ($a['switch'] || $a['daily']) && $a['target'] !== null && $a['published'];
            $closes = $a['closesAt'];
            $saigon = $closes->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'));
        ?>
        <div id="winner-armed" style="margin-top:10px;padding:10px 12px;border-radius:10px;border:2px solid <?= $ok ? '#17864C' : '#C0264A' ?>">
            <strong><?= $ok ? 'ARMED' : 'NOT ARMED' ?></strong> · tonight's close:
            the challenge of <strong><?= dh(date('D j M', strtotime($a['date'] . ' 12:00 UTC'))) ?></strong>
            closes <?= dh($closes->format('D j M H:i')) ?> UTC (<?= dh($saigon->format('H:i')) ?> Saigon).
            <ul style="margin:6px 0 0 18px;padding:0">
                <li><?= $a['migrated'] ? '✓ migrate run' : '✗ run php migrate.php on Render' ?></li>
                <li><?= $a['daily'] ? '✓ daily trial on' : ($a['switch'] ? '✓ switch on' : '✗ switch off (Turn on above)') ?></li>
                <li><?= $a['target'] !== null ? '✓ planned: its winner sets ' . dh(date('D j M', strtotime($a['target'] . ' 12:00 UTC'))) : ($a['daily'] ? '✗ 4 days later is already another winner\'s day: no right tonight' : '✗ this day is not planned (Plan below)') ?></li>
                <li><?= $a['published'] ? "✓ today's challenge is published" : "✗ no published challenge today" ?></li>
                <?php if ($a['target'] !== null): ?>
                    <li>Planned on <?= dh($a['target']) ?>: <?= $a['targetChallenge'] ? '"' . dh(mb_strimwidth((string) $a['targetChallenge']['text'], 0, 70, '…')) . '" (' . dh($a['targetChallenge']['status']) . '), ' . ($a['daily'] ? 'goes back to the drafts' : 'moves to the next free day') . ' when you approve the winner\'s' : 'nothing yet' ?></li>
                <?php endif; ?>
                <li>If it closed now: <?= $a['leader'] ? '@' . dh($a['leader']['username']) . ' (♥ ' . (int) $a['leader']['votes'] . ')' : 'no eligible photo with a like yet' ?> (read only; internal/test accounts left out)</li>
            </ul>
            <div class="daily-muted" style="margin-top:6px">After the close: the winner appears in "Recent winners" below (status open) and gets the push.</div>
        </div>
        <div class="table-wrapper" style="margin-top:10px"><table>
            <thead><tr><th>Winner of</th><th>Sets the challenge of</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($winnerDays as $d): ?>
                <tr>
                    <td class="td-mono"><?= dh(date('D j M Y', strtotime($d['win_date'] . ' 12:00 UTC'))) ?></td>
                    <td class="td-mono"><?= dh(date('D j M Y', strtotime($d['target_date'] . ' 12:00 UTC'))) ?></td>
                    <td class="td-actions"><form method="POST" action="<?= $self ?>"><?= csrf_input() ?><input type="hidden" name="action" value="winner_unplan"><input type="hidden" name="win_date" value="<?= dh($d['win_date']) ?>"><button class="btn btn-secondary btn-sm" type="submit">Remove</button></form></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($winnerDays === []): ?><tr><td colspan="3" class="no-results">No day planned.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <form method="POST" action="<?= $self ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin-top:8px">
            <?= csrf_input() ?><input type="hidden" name="action" value="winner_plan">
            <label>Winner of <input type="date" name="win_date" required></label>
            <label>sets the challenge of <input type="date" name="target_date" required></label>
            <button class="btn btn-primary btn-sm" type="submit">Plan</button>
        </form>
    </div>

    <div id="winner-preview" class="form-card">
        <strong>Preview on a phone</strong>
        <span class="daily-muted">The account sees the celebration, the gold card and the form (with its own best photo) as a winner would. Nothing goes to the results, the proposals or pushes. Re-add an account to see the celebration again.</span>
        <form method="POST" action="<?= $self ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px">
            <?= csrf_input() ?><input type="hidden" name="action" value="winner_preview_add">
            <input type="text" name="username" placeholder="username" required>
            <button class="btn btn-primary btn-sm" type="submit">Preview on</button>
        </form>
        <?php foreach ($winnerPreview as $uid => $st): ?>
            <form method="POST" action="<?= $self ?>" style="display:flex;gap:8px;align-items:center;margin-top:6px">
                <?= csrf_input() ?><input type="hidden" name="action" value="winner_preview_remove"><input type="hidden" name="user_id" value="<?= dh($uid) ?>">
                @<?= dh($previewNames[$uid] ?? $uid) ?>
                <span class="daily-muted"><?= !empty($st['text']) ? 'sent: "' . dh($st['text']) . '"' : (!empty($st['seen']) ? 'celebration seen' : 'celebration not seen yet') ?></span>
                <button class="btn btn-secondary btn-sm" type="submit">Preview off</button>
            </form>
        <?php endforeach; ?>
    </div>

    <h3 id="templates" style="margin:18px 0 8px">Rejection reasons</h3>
    <div class="table-wrapper"><table>
        <tbody>
        <?php foreach ($templates as $t): ?>
            <tr>
                <td><?= dh($t['text']) ?></td>
                <td class="td-actions">
                    <form method="POST" action="<?= $self ?>">
                        <?= csrf_input() ?><input type="hidden" name="action" value="delete_template"><input type="hidden" name="template_id" value="<?= (int) $t['id'] ?>">
                        <button class="btn btn-secondary btn-sm" type="submit">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <form method="POST" action="<?= $self ?>" class="form-card" style="margin-top:8px">
        <?= csrf_input() ?><input type="hidden" name="action" value="add_template">
        <div class="form-group"><label>New reason (the author reads it in the app)</label><input type="text" name="text" maxlength="280" required></div>
        <div class="form-actions"><button class="btn btn-primary btn-sm" type="submit">Add</button></div>
    </form>

    <h3 style="margin:18px 0 8px">Recently reviewed</h3>
    <div class="table-wrapper"><table>
        <thead><tr><th>Proposal</th><th>By</th><th>Result</th></tr></thead>
        <tbody>
        <?php foreach ($reviewed as $r): ?>
            <tr>
                <td><?= dh($r['text']) ?></td>
                <td class="daily-muted">@<?= dh($r['username'] ?: $r['display_name']) ?></td>
                <td class="daily-muted">
                    <?php $st = DailyProposals::statusOf($r); ?>
                    <?= dh($st) ?><?= $r['challenge_date'] ? ' · ' . dh($r['challenge_date']) : '' ?>
                    <?= $r['created_challenge_id'] ? ' · <a href="/admin/daily/' . dh($r['created_challenge_id']) . '">open</a>' : '' ?>
                    <?= $r['status'] === 'rejected' ? '<br>' . dh($r['rejection_reason']) : '' ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($reviewed === []): ?><tr><td colspan="3" class="no-results">None yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<script>
document.querySelectorAll('.dp-text').forEach(function (el) {
    var counter = el.parentNode.querySelector('.daily-counter');
    function render() { var n = [...el.value.trim()].length; counter.textContent = n + ' / 120'; counter.className = 'daily-counter' + (n > 120 ? ' over' : n > 100 ? ' near' : ''); }
    el.addEventListener('input', render); render();
});
</script>
<?php admin_foot();
