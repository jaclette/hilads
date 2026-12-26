<?php

declare(strict_types=1);

// Shared bits of the "Different Worlds" pages (Admin › Worlds): escaping,
// the subnav, the status badge and the page styles.

function wh(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function worlds_subnav(string $current): void
{
    echo '<div style="margin-bottom:18px">' . ui_tabs([
        ['Calendar', '/admin/worlds', null, $current === '/admin/worlds'],
        ['Settings', '/admin/worlds/settings', null, $current === '/admin/worlds/settings'],
    ], 'Worlds studio') . '</div>';
}

function worlds_status_badge(string $status): string
{
    $classes = ['planned' => 'b-mute', 'generated' => 'b-info', 'ready' => 'b-warn', 'published' => 'b-ok'];
    return '<span class="badge ' . ($classes[$status] ?? 'b-mute') . '">' . wh(ucfirst($status)) . '</span>';
    $colors = ['planned' => ['#252525', '#aaa'], 'generated' => ['rgba(96,165,250,0.12)', '#60a5fa'],
               'ready' => ['rgba(251,191,36,0.12)', '#fbbf24'], 'published' => ['rgba(34,197,94,0.12)', '#4ade80']];
    [$bg, $fg] = $colors[$status] ?? $colors['planned'];
    return '<span class="badge" style="background:' . $bg . ';color:' . $fg . '">' . wh($status) . '</span>';
}

/** Runs a POST action, flashes its result and redirects (errors stay on the page). */
function worlds_action(callable $fn, string $success, string $back): never
{
    try {
        $msg = $fn();
        flash_set('success', is_string($msg) ? $msg : $success);
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash_set('error', $e->getMessage());
    }
    admin_redirect($back);
}

function worlds_styles(): void
{
    echo '<style>
.worlds-subnav { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:18px; }
.worlds-subnav a { padding:6px 12px; border:1px solid var(--line); border-radius:6px; color:var(--muted); font-size:13px; }
.worlds-subnav a.active { color:var(--text); background:var(--surface-2); }
.worlds-muted { color:var(--faint); font-size:13px; }
.worlds-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(320px,1fr)); gap:16px; margin-bottom:18px; }
.worlds-grid .form-card { max-width:none; }
.worlds-today td { background:rgba(255,122,60,0.08); }
.worlds-strip { display:flex; gap:12px; overflow-x:auto; padding-bottom:10px; margin-bottom:18px; }
.worlds-slide { flex:0 0 180px; }
.worlds-slide img { width:180px; height:320px; object-fit:cover; border-radius:10px; background:var(--surface-2); display:block; }
.worlds-slide .worlds-muted { margin:4px 0; font-size:12px; }
.worlds-slide details summary { cursor:pointer; color:var(--brand-text); font-size:12px; }
.worlds-clip { margin:6px 0; display:flex; flex-direction:column; gap:4px; }
/* video mode: what a slide plays */
.worlds-badge { display:inline-block; margin:6px 0 2px; padding:2px 8px; border-radius:999px; font-size:12px; font-weight:600; background:var(--surface-2); color:var(--muted); }
.worlds-badge.is-clip { background:rgba(255,122,60,0.18); color:var(--brand-text); }
.worlds-progress { margin-top:12px; }
.worlds-progress-bar { height:8px; border-radius:4px; background:var(--surface-2); overflow:hidden; }
.worlds-progress-bar span { display:block; height:100%; width:0; background:var(--brand); transition:width .3s ease; }
.worlds-progress-label { margin-top:6px; font-size:12px; }
.worlds-clip video { width:180px; height:180px; object-fit:cover; border-radius:10px; background:var(--surface-2); }
.worlds-slide textarea { width:180px; height:90px; font:11px monospace; background:var(--surface-2); color:var(--text); border:1px solid var(--line); border-radius:6px; }
/* the video, then its download */
.worlds-video { display:flex; gap:16px; align-items:flex-start; background:var(--surface-2); border:1px solid var(--line); border-radius:10px; padding:12px; margin-bottom:16px; }
.worlds-video video { width:220px; aspect-ratio:9/16; background:#000; border-radius:8px; }
.worlds-field { border-top:1px solid var(--line); padding:10px 0; }
.worlds-field label { display:flex; justify-content:space-between; align-items:center; gap:8px; color:var(--muted); font-size:12px; margin-bottom:4px; }
.worlds-field textarea, .worlds-field input { width:100%; background:var(--surface-2); border:1px solid var(--line); color:var(--text); padding:8px; border-radius:6px; font-family:system-ui, -apple-system, sans-serif; font-size:14px; line-height:1.45; }
.worlds-field textarea { min-height:40px; resize:vertical; overflow:hidden; }
.worlds-field .saved { color:var(--ok); font-size:12px; }
.worlds-field .failed { color:var(--bad); font-size:12px; }
.worlds-country { background:var(--surface-2); border:1px solid var(--line); border-radius:10px; padding:12px 14px; margin-bottom:12px; }
.worlds-country h4 { margin-bottom:4px; }
.worlds-warn { background:var(--warn-soft); border:1px solid var(--warn); color:var(--warn); border-radius:8px; padding:10px 14px; margin-bottom:14px; }
.worlds-report li { margin:2px 0 2px 18px; }
@media (max-width: 700px) { .worlds-grid { grid-template-columns:1fr; } }
</style>';
}
