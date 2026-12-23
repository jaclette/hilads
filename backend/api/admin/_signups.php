<?php

declare(strict_types=1);

/**
 * The Sign-ups block (2026-12-23), on Admin › Users and on the Dashboard next to Arrivals: the orange line of
 * accounts created per Saigon day, and "N in 7 days · N today · N yesterday" with the change against the 7 days
 * before. Numbers: AdminSignups (one source).
 *
 * $line:    [Y-m-d => n] drawn as the line (14 days, or the page's period)
 * $sum:     AdminSignups::summary()
 * $mark:    a day of $line to ring (one day picked on Admin › Users), or null
 * $period:  an extra line under the summary ("12 on Tue 22 Dec" / "40 from … to …"), or ''
 * $openUrl: the "Open" link (Dashboard), or ''
 */
function signups_block(array $line, array $sum, ?string $mark = null, string $period = '', string $openUrl = ''): string
{
    $n = fn ($v) => number_format((int) $v);
    $tips = [];
    $i = 0; $markIdx = null;
    foreach ($line as $d => $v) {
        $tips[] = date('D j M', strtotime($d . ' 12:00:00 UTC')) . ' · ' . $n($v) . ' sign-up' . ((int) $v === 1 ? '' : 's');
        if ($d === $mark) $markIdx = $i;
        $i++;
    }
    $c = $sum['change'];
    if ($c === null) {
        $change = $sum['week'] > 0 ? '<span class="delta-inline up">none the week before</span>' : '<span class="faint">same as previous week</span>';
    } elseif ($c === 0) {
        $change = '<span class="faint">same as previous week</span>';
    } else {
        $change = '<span class="delta-inline ' . ($c > 0 ? 'up' : 'down') . '">' . ($c > 0 ? '+' : '−') . abs($c) . ' % vs previous week</span>';
    }
    $span = count($line) === 14 && array_key_last($line) === AdminSignups::today() ? 'the last 14 Saigon days, today last' : 'per Saigon day over the period';
    return '<section class="card signups-card">'
        . '<div class="card-head"><h2>Sign-ups</h2><span class="hint" title="Accounts created per Saigon day (UTC+7). Deleted, seeded, demo, store review, internal and test accounts left out (the same accounts as Admin › Users).">accounts created</span>'
        . ($openUrl !== '' ? '<a class="link" href="' . ui_e($openUrl) . '">Open</a>' : '') . '</div>'
        . '<div class="card-body"><div class="spark-row" title="Accounts created ' . ui_e($span) . '">'
        . ui_spark(array_values($line), 'Accounts created per day', $tips, $markIdx, count($line) > 20 ? 260 : 180, 44)
        . '<div class="spark-sum"><span class="hint"><b class="num" style="color:var(--text)">' . $n($sum['week']) . '</b> in 7 days · '
        . '<b class="num" style="color:var(--text)">' . $n($sum['today']) . '</b> today · '
        . '<b class="num" style="color:var(--text)">' . $n($sum['yesterday']) . '</b> yesterday</span>'
        . '<span class="hint" title="The last 7 days (today included) against the 7 days before: ' . $n($sum['prevWeek']) . '">' . $change . '</span>'
        . ($period !== '' ? '<span class="hint">' . $period . '</span>' : '')
        . '</div></div></div></section>';
}
