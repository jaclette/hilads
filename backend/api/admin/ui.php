<?php

declare(strict_types=1);

/**
 * Small building blocks for back office pages (admin/assets/admin.css has the look):
 * page header, tabs, help panel, empty state, pager, relative time. Plain functions that return
 * HTML strings, so a page stays a readable template.
 */

function ui_e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}

/** Page header: breadcrumb group, title, one-line description, actions on the right (HTML). */
function ui_page_head(string $group, string $title, string $sub = '', string $actions = ''): string
{
    return '<div class="page-head"><div>'
         . ($group !== '' ? '<div class="crumbs">' . ui_e($group) . ' ›</div>' : '')
         . '<h1 class="page-title">' . ui_e($title) . '</h1>'
         . ($sub !== '' ? '<p class="sub">' . $sub . '</p>' : '')
         . '</div>' . ($actions !== '' ? '<div class="head-actions">' . $actions . '</div>' : '') . '</div>';
}

/** Segmented tabs: [[label, href, count|null, current bool], …]. */
function ui_tabs(array $tabs, string $label = 'View'): string
{
    $h = '<nav class="seg" aria-label="' . ui_e($label) . '">';
    foreach ($tabs as [$text, $href, $count, $current]) {
        $h .= '<a href="' . ui_e($href) . '"' . ($current ? ' aria-current="page"' : '') . '>' . ui_e($text)
            . ($count !== null ? ' <span class="c">' . number_format((int) $count) . '</span>' : '') . '</a>';
    }
    return $h . '</nav>';
}

/** "How this works" panel: a button in the header that opens a short explanation. */
function ui_help(string $title, string $html): string
{
    return '<details class="help"><summary class="btn">' . ui_e($title) . '</summary><div class="help-body card">' . $html . '</div></details>';
}

function ui_empty(string $title, string $text = ''): string
{
    return '<div class="empty"><b>' . ui_e($title) . '</b>' . ui_e($text) . '</div>';
}

/** Newer / older pager with "from–to of total". */
function ui_pager(int $page, int $perPage, int $total, callable $href): string
{
    if ($total === 0) return '';
    $from = ($page - 1) * $perPage + 1;
    $to   = min($total, $page * $perPage);
    $h = '<div class="pager"><span>' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . '</span><span class="spacer"></span>';
    if ($page > 1) $h .= '<a class="btn btn-sm" href="' . ui_e($href($page - 1)) . '">Newer</a>';
    if ($to < $total) $h .= '<a class="btn btn-sm" href="' . ui_e($href($page + 1)) . '">Older</a>';
    return $h . '</div>';
}

/** "5 min ago", "3 h ago", "yesterday", else the date (Saigon time). */
function ui_ago(int|string|null $ts): string
{
    if ($ts === null || $ts === '') return '';
    $t = is_int($ts) || ctype_digit((string) $ts) ? (int) $ts : (int) strtotime((string) $ts);
    $s = time() - $t;
    if ($s < 60) return 'just now';
    if ($s < 3600) return intdiv($s, 60) . ' min ago';
    if ($s < 86400) return intdiv($s, 3600) . ' h ago';
    if ($s < 172800) return 'yesterday';
    return date($s < 300 * 86400 ? 'j M' : 'j M Y', $t);
}

/** The exact time for a title attribute. */
function ui_when(int|string|null $ts): string
{
    if ($ts === null || $ts === '') return '';
    $t = is_int($ts) || ctype_digit((string) $ts) ? (int) $ts : (int) strtotime((string) $ts);
    return date('j M Y, H:i', $t) . ' (Saigon)';
}

/** Community › Hi plan & Hi now: one header, two tabs. */
function ui_plans_head(string $current, string $title, string $sub, string $actions = ''): string
{
    return ui_page_head('Community', $title, $sub, $actions)
        . '<div style="margin-bottom:16px">' . ui_tabs([
            ['Hi plan', '/admin/events', null, $current === 'events'],
            ['Hi now', '/admin/topics', null, $current === 'topics'],
        ], 'Kind') . '</div>';
}

/**
 * The orange line of the Dashboard (Arrivals, Conversations, Sign-ups): one value per day, oldest first, a dot on
 * the last one. $tips: a hover label per point (the browser's tooltip, e.g. "Tue 22 Dec · 12"). $mark: the index
 * of a point to ring (the day picked on Admin › Users). Colours are tokens, so light and dark follow.
 */
function ui_spark(array $values, string $label, array $tips = [], ?int $mark = null, int $w = 160, int $h = 36): string
{
    $values = array_values(array_map('intval', $values));
    if ($values === []) return '';
    $max = max(1, ...$values);
    $step = $w / max(1, count($values) - 1);
    $pts = [];
    foreach ($values as $i => $v) $pts[] = [round($i * $step, 1), round($h - 4 - ($h - 8) * $v / $max, 1)];
    $last = end($pts);
    $svg = '<svg class="spark" viewBox="-4 0 ' . ($w + 8) . ' ' . $h . '" width="' . ($w + 8) . '" height="' . $h . '" role="img" aria-label="' . ui_e($label) . '">'
         . '<polyline points="' . implode(' ', array_map(fn ($p) => $p[0] . ',' . $p[1], $pts)) . '" fill="none" stroke="var(--brand)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
    if ($mark !== null && isset($pts[$mark])) {
        [$mx, $my] = $pts[$mark];
        $svg .= '<line x1="' . $mx . '" y1="2" x2="' . $mx . '" y2="' . ($h - 2) . '" stroke="var(--brand)" stroke-width="1" stroke-dasharray="2 2" opacity=".6"/>'
              . '<circle cx="' . $mx . '" cy="' . $my . '" r="4" fill="var(--surface)" stroke="var(--brand)" stroke-width="2"/>';
    }
    if ($mark !== count($pts) - 1) $svg .= '<circle cx="' . $last[0] . '" cy="' . $last[1] . '" r="3" fill="var(--brand)"/>';
    // Hover: a strip per point carries its tooltip (day and number) and shows the point's dot.
    if ($tips !== []) {
        foreach ($pts as $i => [$x, $y]) {
            if (!isset($tips[$i])) continue;
            $svg .= '<g class="spark-pt"><title>' . ui_e($tips[$i]) . '</title>'
                  . '<rect x="' . round($x - $step / 2, 1) . '" y="0" width="' . round(max($step, 6), 1) . '" height="' . $h . '" fill="transparent"/>'
                  . '<circle class="spark-dot" cx="' . $x . '" cy="' . $y . '" r="4" fill="var(--brand)"/></g>';
        }
    }
    return $svg . '</svg>';
}

/**
 * The working list first, the metrics in a "Stats" tab (owner, 2026-12-26): every Admin page that mixes a list and
 * stats opens on the list; ?pane=stats shows the stats. Returns true when the Stats pane is open.
 */
function ui_pane_stats(): bool
{
    return ($_GET['pane'] ?? '') === 'stats';
}

/** The "List · Stats" switch under the page header: [label of the list, its href, the Stats href]. */
function ui_pane_tabs(string $listLabel, string $listHref, string $statsHref): string
{
    $stats = ui_pane_stats();
    return '<div style="margin:0 0 12px">' . ui_tabs([[$listLabel, $listHref, null, !$stats], ['Stats', $statsHref, null, $stats]], 'Page view') . '</div>';
}

/** Emoji-only text (no letter or digit in any script): 🔥, "😂😂", "❤️ !". */
function ui_emoji_only(string $text): bool
{
    $t = trim($text);
    return $t !== '' && !preg_match('/[\p{L}\p{N}]/u', $t);
}
