<?php

declare(strict_types=1);

/**
 * One chart drawing for the Admin charts per day or week (Growth, Comments › Stats, Waves, First session, Screens;
 * owner, 2026-12-25). Inline SVG; the hover box, the shared highlight across the page's charts, the pinned box and
 * the mark details are drawn by assets/charts.js from the chart's data-chart JSON. Colours are tokens (light and dark).
 *
 * admin_chart($title, $days, $series, $opt):
 *  - $days: the x keys, Y-m-d (a week: its Monday), in order;
 *  - $series: [label => [key => value|null]]; null leaves a gap;
 *  - $opt:
 *    max (null = the series' top), unit ('%' = shares 0..1, else a suffix), units ([label => unit] for one series),
 *    week (keys are weeks), bars (labels drawn as bars), stack (stacked bars), solid (bars at full strength),
 *    dashed (lines drawn dashed), hidden (labels shown only in the hover box), counts ([label => [key => [part, whole]]]:
 *    the box shows "8 of 20, 40%"), grey ([key => true]: drawn grey), greyNote (why, in the box),
 *    marks ([{day, kind: app|render|ad, label, detail?, href?}]), link ([href, text]), note (HTML), height, colors,
 *    bare (no card and title: inside the page's own card).
 */
function admin_chart(string $title, array $days, array $series, array $opt = []): string
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $days = array_values($days);
    $n = count($days);
    $w = 900; $h = (int) ($opt['height'] ?? 220); $padL = 40; $padR = 12; $top = 18; $bottom = 24;
    $unit = (string) ($opt['unit'] ?? '');
    $week = !empty($opt['week']);
    $bars = array_flip($opt['bars'] ?? []);
    $stack = array_flip($opt['stack'] ?? []);
    $dashed = array_flip($opt['dashed'] ?? []);
    $hidden = array_flip($opt['hidden'] ?? []);
    $grey = $opt['grey'] ?? [];
    $solid = !empty($opt['solid']);
    $fmt = function ($v) use ($unit): string {
        if ($v === null) return '–';
        if ($unit === '%') return round(100 * $v) . '%';
        $s = abs($v - round($v)) < 1e-9 ? number_format((float) $v) : number_format((float) $v, 1);
        return $s . ($unit !== '' ? ' ' . $unit : '');
    };
    $vals = [];
    foreach ($series as $label => $s) if (!isset($stack[$label]) && !isset($hidden[$label])) foreach ($s as $v) if ($v !== null) $vals[] = (float) $v;
    if ($stack) foreach ($days as $d) { $sum = 0; foreach ($stack as $label => $_) $sum += (float) ($series[$label][$d] ?? 0); $vals[] = $sum; }
    $max = $opt['max'] ?? max(1e-9, ...($vals ?: [0]));
    if ($unit !== '%' && $max < 1) $max = 1;
    $xOf = fn (int $i) => round($padL + ($n > 0 ? ($i + 0.5) * ($w - $padL - $padR) / $n : 0), 1);
    $y = fn (float $v) => round($h - $bottom - ($max > 0 ? min(1, max(0, $v) / $max) : 0) * ($h - $top - $bottom), 1);
    $bw = max(2, ($w - $padL - $padR) / max(1, $n) * 0.7);
    $palette = ['var(--brand)', 'var(--info)', 'var(--ok)', 'var(--violet)', 'var(--warn)', 'var(--bad)', 'var(--muted)'];
    $color = [];
    $ci = 0;
    foreach (array_keys($series) as $label) $color[$label] = $opt['colors'][$label] ?? $palette[$ci++ % count($palette)];
    $greyFill = 'var(--line-strong)';

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="ac-svg" role="img" aria-label="' . $e($title) . '">';
    foreach ([0, 0.5, 1] as $f) {
        $gy = $y($max * $f);
        $svg .= '<line x1="' . $padL . '" y1="' . $gy . '" x2="' . ($w - $padR) . '" y2="' . $gy . '" stroke="var(--line)" stroke-width="' . ($f === 0 ? 1 : 0.6) . '"/>'
              . '<text x="' . ($padL - 5) . '" y="' . ($gy + 3) . '" font-size="10" text-anchor="end" fill="var(--muted)">' . $e($fmt($f === 0 ? 0 : $max * $f)) . '</text>';
    }
    // Marks: a dashed rule and a letter per kind; clicking it opens the details (charts.js).
    $idx = array_flip($days);
    $marksBy = [];
    foreach ($opt['marks'] ?? [] as $m) if (isset($idx[$m['day']])) $marksBy[$idx[$m['day']]][] = $m;
    $kindColor = ['app' => 'var(--brand)', 'render' => 'var(--muted)', 'ad' => 'var(--violet)'];
    $kindLetter = ['app' => 'A', 'render' => 'R', 'ad' => 'M'];
    foreach ($marksBy as $i => $ms) {
        $kinds = array_values(array_unique(array_column($ms, 'kind')));
        foreach ($kinds as $k => $kind) {
            $mx = round($xOf($i) + ($k - (count($kinds) - 1) / 2) * 8, 1);
            $c = $kindColor[$kind] ?? 'var(--muted)';
            $svg .= '<g class="ac-mark" data-i="' . $i . '"><line x1="' . $mx . '" y1="' . $top . '" x2="' . $mx . '" y2="' . ($h - $bottom) . '" stroke="' . $c . '" stroke-dasharray="3 3"/>'
                  . '<rect x="' . ($mx - 7) . '" y="0" width="14" height="' . $top . '" fill="transparent"/>'
                  . '<text x="' . $mx . '" y="' . ($top - 5) . '" font-size="10" font-weight="600" text-anchor="middle" fill="' . $c . '">' . ($kindLetter[$kind] ?? '?') . '</text></g>';
        }
    }
    // Bars (stacked, then plain), then lines with their points.
    foreach ($days as $i => $d) {
        $base = 0.0;
        foreach ($stack as $label => $_) {
            $v = (float) ($series[$label][$d] ?? 0);
            if ($v <= 0) continue;
            $y1 = $y($base + $v); $y0 = $y($base);
            $svg .= '<rect class="ac-bar" data-i="' . $i . '" x="' . round($xOf($i) - $bw / 2, 1) . '" y="' . $y1 . '" width="' . round($bw, 1) . '" height="' . round($y0 - $y1, 1) . '" fill="' . $color[$label] . '" opacity="0.85"/>';
            $base += $v;
        }
        foreach ($bars as $label => $_) {
            $v = $series[$label][$d] ?? null;
            if ($v === null || $v <= 0) continue;
            $fill = isset($grey[$d]) ? $greyFill : $color[$label];
            $svg .= '<rect class="ac-bar" data-i="' . $i . '" x="' . round($xOf($i) - $bw / 2, 1) . '" y="' . $y((float) $v) . '" width="' . round($bw, 1) . '" height="' . round($h - $bottom - $y((float) $v), 1) . '" rx="2" fill="' . $fill . '" opacity="' . ($solid ? '0.9' : '0.35') . '"/>';
        }
    }
    foreach ($series as $label => $s) {
        if (isset($bars[$label]) || isset($stack[$label]) || isset($hidden[$label])) continue;
        $pts = [];
        $dots = '';
        $flush = function () use (&$pts, &$svg, $color, $label, $dashed) {
            if (count($pts) > 1) $svg .= '<polyline fill="none" stroke="' . $color[$label] . '" stroke-width="2"' . (isset($dashed[$label]) ? ' stroke-dasharray="6 4"' : '') . ' points="' . implode(' ', $pts) . '"/>';
            $pts = [];
        };
        foreach ($days as $i => $d) {
            $v = $s[$d] ?? null;
            if ($v === null) { $flush(); continue; }
            $px = $xOf($i); $py = $y((float) $v);
            $pts[] = $px . ',' . $py;
            $dots .= '<circle class="ac-pt" data-i="' . $i . '" cx="' . $px . '" cy="' . $py . '" r="' . ($n > 60 ? 2 : 3) . '" fill="' . (isset($grey[$d]) ? $greyFill : $color[$label]) . '"/>';
        }
        $flush();
        $svg .= $dots;
    }
    // The x axis: the first and the last day always, and one label a week at least (each Monday; weeks: thinned to 14).
    if ($n) {
        $want = [0, $n - 1];
        $stepW = $week ? max(1, (int) ceil($n / 14)) : 1;
        foreach ($days as $i => $d) if ($week ? $i % $stepW === 0 : gmdate('N', strtotime("{$d} 12:00:00 UTC")) === '1') $want[] = $i;
        $want = array_values(array_unique($want));
        sort($want);
        $minGap = 56 / (($w - $padL - $padR) / $n);      // labels about 56 of the 900 apart
        $keep = [];
        foreach ($want as $i) {
            if ($i === 0) { $keep[] = 0; continue; }
            if ($i === $n - 1) {
                while (count($keep) > 1 && $i - end($keep) < $minGap) array_pop($keep);
                $keep[] = $i;
                continue;
            }
            if ($i - end($keep) >= $minGap && ($n - 1 - $i) >= $minGap / 2) $keep[] = $i;
        }
        foreach (array_unique($keep) as $i) {
            $anchor = $n > 1 && $i === 0 ? 'start' : ($n > 1 && $i === $n - 1 ? 'end' : 'middle');
            $lx = $anchor === 'start' ? $xOf($i) - $bw / 2 : ($anchor === 'end' ? $xOf($i) + $bw / 2 : $xOf($i));
            $svg .= '<text x="' . round($lx, 1) . '" y="' . ($h - 7) . '" font-size="10" text-anchor="' . $anchor . '" fill="var(--muted)">' . $e(gmdate('M j', strtotime("{$days[$i]} 12:00:00 UTC"))) . '</text>';
        }
    }
    $svg .= '<line class="ac-cur" x1="0" y1="' . $top . '" x2="0" y2="' . ($h - $bottom) . '" visibility="hidden"/></svg>';

    // What charts.js needs: the keys and their full dates, the x of each, the series (values, counts) and the marks.
    $data = [
        'w' => $w, 'xs' => array_map($xOf, array_keys($days)), 'keys' => $days, 'unit' => $unit,
        'full' => array_map(fn ($d) => ($week ? 'Week of ' : '') . gmdate('l j F', strtotime("{$d} 12:00:00 UTC")), $days),
        'grey' => array_map(fn ($d) => isset($grey[$d]), $days), 'greyNote' => (string) ($opt['greyNote'] ?? 'under 10 accounts'),
        'series' => [], 'marks' => new stdClass(),
    ];
    foreach ($series as $label => $s) {
        $data['series'][] = ['n' => (string) $label, 'c' => $color[$label], 'v' => array_map(fn ($d) => $s[$d] ?? null, $days),
                             'k' => isset($opt['counts'][$label]) ? array_map(fn ($d) => $opt['counts'][$label][$d] ?? null, $days) : null,
                             'u' => isset($opt['units'][$label]) ? (string) $opt['units'][$label] : null];
    }
    foreach ($marksBy as $i => $ms) $data['marks']->{(string) $i} = array_map(fn ($m) => ['kind' => $m['kind'], 'label' => (string) $m['label'],
        'detail' => isset($m['detail']) ? (string) $m['detail'] : null, 'href' => isset($m['href']) ? (string) $m['href'] : null], $ms);

    $legend = '';
    foreach (array_keys($series) as $label) {
        if (isset($hidden[$label])) continue;
        $shape = isset($bars[$label]) || isset($stack[$label]) ? 'width:10px;height:10px;opacity:.8;background:' . $color[$label]
               : (isset($dashed[$label]) ? 'width:14px;height:0;border-top:2px dashed ' . $color[$label] : 'width:14px;height:3px;background:' . $color[$label]);
        $legend .= '<span class="ac-leg"><span style="display:inline-block;vertical-align:middle;' . $shape . '"></span> ' . $e($label) . '</span>';
    }
    $link = isset($opt['link']) ? ' <a class="hint" style="margin-left:auto" href="' . $e($opt['link'][0]) . '">' . $e($opt['link'][1]) . ' ›</a>' : '';
    $note = isset($opt['note']) ? '<p class="hint" style="margin:4px 0 0">' . $opt['note'] . '</p>' : '';
    $chart = '<div class="achart" data-chart="' . $e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '">' . $svg . '<div class="ac-tip" hidden></div></div>';
    // ac-wrap / ac-legend: on a phone the legend goes under the chart (admin.css).
    $legendDiv = '<div class="hint ac-legend" style="margin:2px 0 4px">' . $legend . '</div>';
    if (!empty($opt['bare'])) return '<div class="ac-wrap">' . $legendDiv . $chart . $note . '</div>';   // inside the page's own card
    return '<div class="card" style="padding:12px 14px;margin-bottom:12px"><div style="display:flex;align-items:baseline;gap:8px;flex-wrap:wrap"><h4 style="margin:0">' . $e($title) . '</h4>' . $link . '</div>'
         . '<div class="ac-wrap">' . $legendDiv . $chart . $note . '</div></div>';
}

/** Marks for a chart from $from: app updates and Render deploys (AdminFirstSession) plus the ad marks entered by hand. */
function admin_chart_marks(string $from): array
{
    $marks = [];
    try { $marks = AdminFirstSession::marks($from); } catch (\Throwable) {}
    try { foreach (AdminGrowth::adMarks($from) as $m) $marks[] = $m; } catch (\Throwable) {}
    return $marks;
}
