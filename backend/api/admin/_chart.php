<?php

declare(strict_types=1);

/**
 * One chart drawing for the Admin pages with charts per day (Comments › Stats, Waves, Growth; owner, 2026-12-25).
 * Inline SVG, no script: hovering a point shows its day and value (<title>).
 *
 * admin_chart($title, $days, $series, $opt):
 *  - $days: the x axis, Y-m-d (or week labels) in order;
 *  - $series: [label => [day => value|null]]; null leaves a gap;
 *  - $opt: max (null = the series' top), unit ('%' = shares 0..1, else a suffix), bars (labels drawn as bars under the
 *    lines), stack (labels drawn as stacked bars), grey ([day => true]: points drawn grey, "under 10 accounts"),
 *    marks ([{day, kind: app|render|ad, label}]), link ([href, text]), note (a line under the chart), height.
 */
function admin_chart(string $title, array $days, array $series, array $opt = []): string
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $n = count($days);
    $w = 900; $h = (int) ($opt['height'] ?? 220); $padL = 34; $padR = 10; $top = 16; $bottom = 22;
    $unit = (string) ($opt['unit'] ?? '');
    $bars = array_flip($opt['bars'] ?? []);
    $stack = array_flip($opt['stack'] ?? []);
    $grey = $opt['grey'] ?? [];
    $fmt = function ($v) use ($unit): string {
        if ($v === null) return '–';
        if ($unit === '%') return round(100 * $v) . '%';
        $s = abs($v - round($v)) < 1e-9 ? number_format((float) $v) : number_format((float) $v, 1);
        return $s . ($unit !== '' ? ' ' . $unit : '');
    };
    // The top of the scale: the highest value, or the highest stack.
    $vals = [];
    foreach ($series as $label => $s) if (!isset($stack[$label])) foreach ($s as $v) if ($v !== null) $vals[] = (float) $v;
    foreach ($days as $d) { $sum = 0; foreach ($stack as $label => $_) $sum += (float) ($series[$label][$d] ?? 0); $vals[] = $sum; }
    $max = $opt['max'] ?? max(1e-9, ...($vals ?: [0]));
    if ($unit !== '%' && $max < 1) $max = 1;
    $x = fn (int $i) => $padL + ($n > 1 ? ($i + 0.5) * ($w - $padL - $padR) / $n : ($w - $padL - $padR) / 2);
    $y = fn (float $v) => $h - $bottom - ($max > 0 ? min(1, $v / $max) : 0) * ($h - $top - $bottom);
    $bw = max(2, ($w - $padL - $padR) / max(1, $n) * 0.7);
    $colors = ['var(--accent,#e86520)', 'var(--info,#3b82f6)', 'var(--ok,#16a34a)', '#a855f7', '#0ea5e9', '#d946ef', '#64748b'];
    $ci = 0;
    $color = [];
    foreach (array_keys($series) as $label) $color[$label] = $colors[$ci++ % count($colors)];

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;height:auto;display:block" role="img" aria-label="' . $e($title) . '">';
    // Grid: the top, the middle, zero.
    foreach ([0, 0.5, 1] as $f) {
        $gy = $y($max * $f);
        $svg .= '<line x1="' . $padL . '" y1="' . $gy . '" x2="' . ($w - $padR) . '" y2="' . $gy . '" stroke="var(--line,#ddd)" stroke-width="' . ($f === 0 ? 1 : 0.5) . '"/>'
              . '<text x="' . ($padL - 4) . '" y="' . ($gy + 3) . '" font-size="10" text-anchor="end" fill="var(--muted,#888)">' . $e($fmt($f === 0 ? 0 : $max * $f)) . '</text>';
    }
    // Marks.
    $byDay = [];
    foreach ($opt['marks'] ?? [] as $m) $byDay[$m['day']][] = $m;
    foreach ($days as $i => $d) {
        foreach ($byDay[$d] ?? [] as $k => $m) {
            $mx = $x($i) + ($m['kind'] === 'app' ? -3 : ($m['kind'] === 'ad' ? 3 : 0));
            $col = $m['kind'] === 'app' ? 'var(--accent,#e86520)' : ($m['kind'] === 'ad' ? '#a855f7' : 'var(--muted,#888)');
            $letter = $m['kind'] === 'app' ? 'A' : ($m['kind'] === 'ad' ? 'M' : 'R');
            $svg .= '<g><title>' . $e($d . ' · ' . $m['label']) . '</title><line x1="' . $mx . '" y1="' . $top . '" x2="' . $mx . '" y2="' . ($h - $bottom) . '" stroke="' . $col . '" stroke-dasharray="3 3"/>'
                  . '<text x="' . $mx . '" y="' . ($top - 4) . '" font-size="9" text-anchor="middle" fill="' . $col . '">' . $letter . '</text></g>';
        }
    }
    // Stacked bars, then bars, then lines.
    foreach ($days as $i => $d) {
        $base = 0.0;
        foreach ($stack as $label => $_) {
            $v = (float) ($series[$label][$d] ?? 0);
            if ($v <= 0) continue;
            $y1 = $y($base + $v); $y0 = $y($base);
            $svg .= '<rect x="' . round($x($i) - $bw / 2, 1) . '" y="' . round($y1, 1) . '" width="' . round($bw, 1) . '" height="' . round($y0 - $y1, 1) . '" fill="' . $color[$label] . '" opacity="0.85"><title>' . $e($d . ' · ' . $label . ': ' . $fmt($v)) . '</title></rect>';
            $base += $v;
        }
        foreach ($bars as $label => $_) {
            $v = $series[$label][$d] ?? null;
            if ($v === null || $v <= 0) continue;
            $svg .= '<rect x="' . round($x($i) - $bw / 2, 1) . '" y="' . round($y((float) $v), 1) . '" width="' . round($bw, 1) . '" height="' . round($h - $bottom - $y((float) $v), 1) . '" fill="' . $color[$label] . '" opacity="0.35"><title>' . $e($d . ' · ' . $label . ': ' . $fmt($v)) . '</title></rect>';
        }
    }
    foreach ($series as $label => $s) {
        if (isset($bars[$label]) || isset($stack[$label])) continue;
        $pts = [];
        $dots = '';
        $flush = function () use (&$pts, &$svg, $color, $label) {
            if (count($pts) > 1) $svg .= '<polyline fill="none" stroke="' . $color[$label] . '" stroke-width="2" points="' . implode(' ', $pts) . '"/>';
            $pts = [];
        };
        foreach ($days as $i => $d) {
            $v = $s[$d] ?? null;
            if ($v === null) { $flush(); continue; }
            $px = round($x($i), 1); $py = round($y((float) $v), 1);
            $pts[] = $px . ',' . $py;
            $g = isset($grey[$d]);
            $dots .= '<circle cx="' . $px . '" cy="' . $py . '" r="' . ($n > 60 ? 2 : 3) . '" fill="' . ($g ? 'var(--line-strong,#bbb)' : $color[$label]) . '"><title>' . $e($d . ' · ' . $label . ': ' . $fmt($v) . ($g ? ' (under 10 accounts)' : '')) . '</title></circle>';
        }
        $flush();
        $svg .= $dots;
    }
    // The x axis: first, middle, last.
    if ($n) foreach (array_unique([0, intdiv($n - 1, 2), $n - 1]) as $i) {
        $svg .= '<text x="' . $x($i) . '" y="' . ($h - 6) . '" font-size="10" text-anchor="middle" fill="var(--muted,#888)">' . $e($days[$i]) . '</text>';
    }
    $svg .= '</svg>';

    $legend = '';
    foreach (array_keys($series) as $label) {
        $shape = isset($bars[$label]) || isset($stack[$label]) ? 'width:10px;height:10px;opacity:.7' : 'width:14px;height:3px';
        $legend .= '<span style="margin-right:14px;white-space:nowrap"><span style="display:inline-block;' . $shape . ';background:' . $color[$label] . ';vertical-align:middle"></span> ' . $e($label) . '</span>';
    }
    $link = isset($opt['link']) ? ' <a class="hint" style="margin-left:auto" href="' . $e($opt['link'][0]) . '">' . $e($opt['link'][1]) . ' ›</a>' : '';
    $note = isset($opt['note']) ? '<p class="hint" style="margin:4px 0 0">' . $opt['note'] . '</p>' : '';
    return '<div class="card" style="padding:12px 14px;margin-bottom:12px"><div style="display:flex;align-items:baseline;gap:8px;flex-wrap:wrap"><h4 style="margin:0">' . $e($title) . '</h4>' . $link . '</div>'
         . '<div class="hint" style="margin:2px 0 4px">' . $legend . '</div>' . $svg . $note . '</div>';
}

/** Marks for a chart from $from: app updates and Render deploys (AdminFirstSession) plus the ad marks entered by hand. */
function admin_chart_marks(string $from): array
{
    $marks = [];
    try { $marks = AdminFirstSession::marks($from); } catch (\Throwable) {}
    try { foreach (AdminGrowth::adMarks($from) as $m) $marks[] = $m; } catch (\Throwable) {}
    return $marks;
}
