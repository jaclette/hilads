<?php

declare(strict_types=1);

/** Admin › Users › an account: its flags, each with a switch, and who changed what and when (AccountFlags). */
function user_flags_panel(string $userId): string
{
    try {
        $flags = AccountFlags::of($userId);
        $log   = AccountFlags::history($userId);
    } catch (\Throwable $e) {
        error_log('[admin] user flags: ' . $e->getMessage());
        return '';
    }
    if ($flags === []) return '';
    $canEdit = admin_can_edit('community');
    $what = [
        'review'      => 'The store review account: never seen by players, out of rankings, the contest and stats.',
        'demo'        => 'A demo account: out of rankings, the contest and stats.',
        'seeded'      => 'A seeded (fake) account: out of rankings, the contest and stats.',
        'hidden'      => 'Hidden from every ranking, the results and the contest.',
        'tester'      => 'A tester: plays and is seen in rankings, never wins the day (the place goes to the next real player), out of the contest and the real-player stats.',
        'test_signup' => 'A test account: like a tester (seen, never wins the day, out of the contest and the real-player stats). Set by hand only since 26 Dec 2026.',
    ];
    $h = '<div class="card card-pad" id="flags" style="margin-bottom:16px;max-width:900px"><h3 style="margin:0 0 4px">Flags</h3>'
       . '<p class="hint" style="margin:0 0 10px">What sets this account apart from real players. Every change is logged below.</p>'
       . '<table class="data"><tbody>';
    foreach (AccountFlags::ALL as $f) {
        $on = !empty($flags[$f]);
        $h .= '<tr><td style="white-space:nowrap"><b>' . ui_e(AccountFlags::LABELS[$f]) . '</b></td><td>'
            . ($on ? '<span class="badge b-warn">On</span>' : '<span class="badge b-mute">Off</span>') . '</td><td class="hint">' . ui_e($what[$f]) . '</td><td>';
        if ($canEdit) {
            $h .= '<form method="post" action="/admin/users/' . ui_e(urlencode($userId)) . '/flags" style="margin:0">' . csrf_input()
                . '<input type="hidden" name="flag" value="' . $f . '"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">'
                . '<button type="submit" class="btn btn-sm">' . ($on ? 'Turn off' : 'Turn on') . '</button></form>';
        }
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table>';
    if ($log) {
        $h .= '<h4 style="margin:14px 0 6px;font-size:13px">Changes</h4><table class="data"><tbody>';
        foreach ($log as $l) {
            $h .= '<tr><td style="white-space:nowrap" title="' . ui_e(ui_when($l['at'])) . '">' . ui_e(date('j M Y H:i', $l['at'])) . '</td><td>@' . ui_e($l['by']) . '</td><td>'
                . ui_e(AccountFlags::LABELS[$l['flag']] ?? $l['flag']) . ' ' . ($l['on'] ? 'turned on' : 'turned off') . '</td></tr>';
        }
        $h .= '</tbody></table>';
    } else {
        $h .= '<p class="hint" style="margin:10px 0 0">No change logged yet (flags set before 26 Dec 2026, by code or a migration, have no log line).</p>';
    }
    return $h . '</div>';
}
