<?php

declare(strict_types=1);

/**
 * Admin › Arrivals › Recent arrivals (2026-12-05): the latest arrivals across every city, newest first,
 * for the page's date range. No IP and no email here.
 *
 * Data: the city-chat join lines (messages type=system event=join: time, city, guest id, account id when
 * signed in, nickname, platform, payload how / flag), the account (users; a guest who signed up afterwards
 * through user_guest_links, the same rule as the city detail), the sign-up's campaign (user_signups.utm),
 * the photos (daily_proofs). Internal people (AnalyticsService::internalIds: admins, review, fake, demo,
 * contest testers) and guests linked to them are hidden unless "Show internal".
 *
 * Paging is by (created_at, id) cursor, 50 rows; the 60 s refresh asks only for rows newer than the top one.
 * Index: idx_messages_join_time (created_at DESC) WHERE type='system' AND event='join' (migrate.php).
 */

const RECENT_ARRIVALS_PAGE = 50;
/** Web arrivals store utm_source / utm_campaign from this moment (2026-12-05 06:00 UTC, the deploy). */
const RECENT_ARRIVALS_UTM_SINCE = 1796450400;

/** The list's filters from the query string (ra_*), validated. */
function recent_arrivals_filters(array $q, string $ds, string $de): array
{
    $city = (string) ($q['ra_city'] ?? '');
    $src  = (string) ($q['ra_src'] ?? 'all');
    $type = (string) ($q['ra_type'] ?? 'all');
    $cur  = static fn($v): ?array => is_string($v) && preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d+)?[+-]\d\d(?::\d\d)?)\|([a-f0-9]{1,32})$/', $v, $m) ? [$m[1], $m[2]] : null;
    return [
        'ds'       => $ds,
        'de'       => $de,
        'city'     => preg_match('/^city_\d+$/', $city) ? $city : '',
        'src'      => in_array($src, ['all', 'reddit', 'organic', 'app'], true) ? $src : 'all',
        'type'     => in_array($type, ['all', 'guest', 'account'], true) ? $type : 'all',
        'internal' => ($q['ra_internal'] ?? '') === '1',
        // Rows newer than this (epoch) are new since the last visit, highlighted (AdminSeen); 0 = none.
        'seen'     => max(0, (int) ($q['seen'] ?? 0)),
        'before'   => $cur($q['before'] ?? null),
        'after'    => $cur($q['after'] ?? null),
    ];
}

/** [rows, nextCursor|null]. Rows carry everything the table shows. */
function recent_arrivals_fetch(PDO $pdo, array $f): array
{
    $where = ["m.type = 'system'", "m.event = 'join'", 'm.created_at >= :ds::timestamptz', 'm.created_at < :de::timestamptz'];
    $p = [':ds' => $f['ds'], ':de' => $f['de']];
    if ($f['city'] !== '') { $where[] = 'm.channel_id = :city'; $p[':city'] = $f['city']; }
    if ($f['before'])      { $where[] = '(m.created_at, m.id) < (:bt::timestamptz, :bi)'; $p[':bt'] = $f['before'][0]; $p[':bi'] = $f['before'][1]; }
    if ($f['after'])       { $where[] = '(m.created_at, m.id) > (:at::timestamptz, :ai)'; $p[':at'] = $f['after'][0]; $p[':ai'] = $f['after'][1]; }
    if ($f['type'] === 'guest')   $where[] = 'm.user_id IS NULL';
    if ($f['type'] === 'account') $where[] = 'm.user_id IS NOT NULL';

    $outer = [];
    if (!$f['internal']) {
        $internal = array_keys(AnalyticsService::internalIds());
        if ($internal) {
            $outer[] = 'NOT (coalesce(a.user_id, \'\') = ANY(:internal::text[]) OR coalesce(a.any_acc, \'\') = ANY(:internal::text[]))';
            $p[':internal'] = '{' . implode(',', array_map(static fn($id) => '"' . str_replace('"', '', (string) $id) . '"', $internal)) . '}';
        }
    }
    // Source: the arrival's own campaign (payload utm_source, when the web sends it) else the account's sign-up one.
    $srcExpr = "coalesce(a.payload->>'utm_source', s.utm->>'utm_source')";
    if ($f['src'] === 'app')     $outer[] = "a.platform IN ('ios', 'android')";
    if ($f['src'] === 'reddit')  $outer[] = "lower($srcExpr) = 'reddit'";
    if ($f['src'] === 'organic') $outer[] = "a.platform NOT IN ('ios', 'android') AND $srcExpr IS NULL";

    $order = $f['after'] ? 'ASC' : 'DESC';
    $sql = "
        WITH a AS (
            SELECT m.id, m.channel_id, m.guest_id, m.user_id, m.nickname, m.platform, m.created_at, m.payload,
                   (SELECT gl.user_id FROM user_guest_links gl WHERE gl.guest_id = m.guest_id ORDER BY gl.linked_at LIMIT 1) AS any_acc
            FROM messages m
            WHERE " . implode(' AND ', $where) . "
        )
        SELECT a.id, a.channel_id, a.guest_id, a.user_id, a.nickname, a.platform, a.created_at::text AS at_text,
               EXTRACT(EPOCH FROM a.created_at)::bigint AS ts, a.payload->>'flag' AS flag,
               a.payload->>'utm_source' AS arr_src, a.payload->>'utm_campaign' AS arr_camp,
               -- The account: the arrival's own, else the guest's account when it was created after this arrival
               -- (a guest who signed up); an older account on a signed-out device stays a guest ('device of').
               CASE WHEN a.user_id IS NOT NULL THEN a.user_id
                    WHEN u2.id IS NOT NULL AND u2.created_at >= EXTRACT(EPOCH FROM a.created_at)::bigint - 60 THEN u2.id END AS acc_id,
               ch.name AS city_name, ci.country AS city_country
        FROM a
        LEFT JOIN users u2 ON u2.id = a.any_acc
        LEFT JOIN user_signups s ON s.user_id = coalesce(a.user_id, a.any_acc)
        LEFT JOIN channels ch ON ch.id = a.channel_id
        LEFT JOIN cities ci ON ci.channel_id = a.channel_id
        " . ($outer ? 'WHERE ' . implode(' AND ', $outer) : '') . "
        ORDER BY a.created_at $order, a.id $order
        LIMIT " . (RECENT_ARRIVALS_PAGE + 1);
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > RECENT_ARRIVALS_PAGE;
    $rows = array_slice($rows, 0, RECENT_ARRIVALS_PAGE);
    if ($f['after']) $rows = array_reverse($rows);   // newest first on screen
    $next = $more && !$f['after'] && $rows ? end($rows)['at_text'] . '|' . end($rows)['id'] : null;
    return [recent_arrivals_enrich($pdo, $rows), $next];
}

/** Accounts (name, avatar, created, sign-up utm) and photos for a page of rows: 3 batched queries. */
function recent_arrivals_enrich(PDO $pdo, array $rows): array
{
    $accIds = array_values(array_unique(array_filter(array_column($rows, 'acc_id'))));
    $acc = $utm = $proofs = [];
    if ($accIds) {
        $in = implode(',', array_fill(0, count($accIds), '?'));
        $st = $pdo->prepare("SELECT id, username, display_name, profile_photo_url, profile_thumb_photo_url, created_at FROM users WHERE id IN ($in)");
        $st->execute($accIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $acc[$r['id']] = $r;
        $st = $pdo->prepare("SELECT user_id, utm FROM user_signups WHERE user_id IN ($in)");
        $st->execute($accIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $utm[$r['user_id']] = json_decode((string) ($r['utm'] ?? 'null'), true) ?: [];
        // Their photos since the oldest arrival of the page (removed ones don't count), with the challenge date.
        $since = min(array_map(static fn($r) => (int) $r['ts'], $rows));
        $st = $pdo->prepare("
            SELECT p.user_id, c.challenge_date::text AS d, EXTRACT(EPOCH FROM p.created_at)::bigint AS ts
            FROM daily_proofs p JOIN daily_challenges c ON c.id = p.challenge_id
            WHERE p.user_id IN ($in) AND p.moderation_status <> 'removed'
              AND NOT p.is_seed AND NOT p.is_demo AND NOT p.is_suggestion AND p.created_at >= to_timestamp(?)
        ");
        $st->execute(array_merge($accIds, [$since - 86400]));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $proofs[$r['user_id']][] = $r;
    }
    foreach ($rows as &$r) {
        $a = $r['acc_id'] ? ($acc[$r['acc_id']] ?? null) : null;
        $r['account'] = $a;
        $u = $r['acc_id'] ? ($utm[$r['acc_id']] ?? []) : [];
        $r['src']  = $r['arr_src'] ?: ($u['utm_source'] ?? null);
        $r['camp'] = $r['arr_src'] ? $r['arr_camp'] : ($u['utm_campaign'] ?? null);
        // Played: a photo for the challenge active at the arrival. Photo: any photo after arriving.
        $day = DailyClock::currentDate(new DateTimeImmutable('@' . $r['ts']));
        $mine = $r['acc_id'] ? ($proofs[$r['acc_id']] ?? []) : [];
        $r['played'] = (bool) array_filter($mine, static fn($p) => $p['d'] === $day);
        $r['posted'] = (bool) array_filter($mine, static fn($p) => (int) $p['ts'] >= (int) $r['ts']);
        $r['new_account'] = $a !== null && date('Y-m-d', (int) $a['created_at']) === date('Y-m-d', (int) $r['ts']);
    }
    unset($r);
    return $rows;
}

/** "12:14" today, "Dec 04, 12:14" otherwise (Asia/Ho_Chi_Minh, the back office's zone), + "x min ago". */
function recent_arrivals_time(int $ts): string
{
    $label = date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('M d, H:i', $ts);
    return '<span style="color:var(--text);font-weight:600">' . $label . '</span>'
         . '<div class="ra-ago" data-ts="' . $ts . '" style="color:var(--faint);font-size:11px">' . recent_arrivals_ago($ts) . '</div>';
}

function recent_arrivals_ago(int $ts): string
{
    $s = max(0, time() - $ts);
    return match (true) {
        $s < 60     => 'just now',
        $s < 3600   => floor($s / 60) . ' min ago',
        $s < 86400  => floor($s / 3600) . ' h ago',
        default     => floor($s / 86400) . ' d ago',
    };
}

/**
 * $newAfter (epoch): rows newer are highlighted as new since the last visit, flagged ones never ("not counted"); -1
 * highlights every row (the refresh: they arrived while the page was open). Internal rows are never highlighted.
 */
function recent_arrivals_rows_html(array $rows, int $newAfter = 0, bool $internalShown = false): string
{
    if (!$rows) return '';
    $yes = '<span class="badge b-ok">yes</span>';
    $no  = '<span style="color:var(--faint)">no</span>';
    ob_start();
    foreach ($rows as $r):
        $a = $r['account'];
        $isAccount = $r['user_id'] !== null;
        $name = $a ? ($a['display_name'] ?: $a['username']) : ($r['nickname'] ?: '(no name)');
        $handle = $a && $a['username'] ? '@' . $a['username'] : null;
        $profile = $r['acc_id'] ? '/admin/users/' . rawurlencode($r['acc_id']) . '/edit' : null;
        $avatar = $a ? R2Uploader::thumbProxy($a['profile_thumb_photo_url'] ?: $a['profile_photo_url']) : null;
        $initial = mb_strtoupper(mb_substr((string) $name, 0, 1)) ?: '?';
        // Web arrivals carry their campaign since the deploy of 2026-12-05 (RECENT_ARRIVALS_UTM_SINCE): a later one
        // without it is a direct visit; an earlier guest's is unknown.
        $src = $r['src'] ? strtolower((string) $r['src']) . ($r['camp'] ? ' · ' . $r['camp'] : '')
             : (in_array($r['platform'], ['ios', 'android'], true) ? 'app'
             : ($r['acc_id'] || (int) $r['ts'] >= RECENT_ARRIVALS_UTM_SINCE ? 'direct' : null));
        ?>
        <?php $isNew = !$internalShown && $newAfter !== 0 && ($r['flag'] ?? null) === null && ($newAfter < 0 || (int) $r['ts'] > $newAfter); ?>
        <tr data-cursor="<?= ui_e($r['at_text'] . '|' . $r['id']) ?>"<?= $isNew ? ' class="ra-new"' : '' ?>>
            <td style="white-space:nowrap"><?= recent_arrivals_time((int) $r['ts']) ?></td>
            <td>
                <div style="display:flex;align-items:center;gap:8px">
                    <?php if ($avatar): ?>
                        <img src="<?= ui_e($avatar) ?>" alt="" width="28" height="28" loading="lazy" style="border-radius:50%;object-fit:cover;flex:none">
                    <?php else: ?>
                        <span aria-hidden="true" style="width:28px;height:28px;border-radius:50%;background:var(--surface-2);color:var(--muted);display:grid;place-items:center;font-size:12px;font-weight:700;flex:none"><?= ui_e($initial) ?></span>
                    <?php endif; ?>
                    <div style="min-width:0">
                        <?php if ($profile): ?><a href="<?= $profile ?>" style="color:var(--text);font-weight:600"><?= ui_e((string) $name) ?></a>
                        <?php else: ?><span style="color:var(--text);font-weight:600"><?= ui_e((string) $name) ?></span><?php endif; ?>
                        <?php if ($handle): ?><div style="color:var(--faint);font-size:11px"><?= ui_e($handle) ?></div><?php endif; ?>
                    </div>
                </div>
            </td>
            <td style="white-space:nowrap">
                <?php if ($isAccount): ?><span class="badge badge-registered">Account</span>
                <?php else: ?><span class="badge badge-guest">Guest</span><?php endif; ?>
                <?php if ($r['new_account']): ?><span class="badge b-ok" title="The account was created that day">new</span><?php endif; ?>
                <?php if (!$isAccount && $r['acc_id']): ?><div style="color:var(--faint);font-size:11px;margin-top:2px">signed up after</div><?php endif; ?>
                <?php if (($r['flag'] ?? null) !== null): ?><div><span class="badge" style="background:var(--surface-2);color:var(--bad, #c0392b);font-size:11px" title="A data centre or another connection than the IP lookup's: not counted in the totals">⚠ not counted</span></div><?php endif; ?>
            </td>
            <td style="white-space:nowrap"><?= people_flag($r['city_country'] ?? null) ?> <?= ui_e(people_city($r['city_name'] ?? '') ?: '–') ?></td>
            <td style="white-space:nowrap"><?= people_platform($r['platform'] ?? null) ?></td>
            <td style="white-space:nowrap;font-size:12px"><?= $src !== null ? ui_e($src) : '<span style="color:var(--faint)" title="A web guest from before 2026-12-05: the campaign of the visit was not stored yet">unknown</span>' ?></td>
            <td style="text-align:center"><?= $r['played'] ? $yes : $no ?></td>
            <td style="text-align:center"><?= $r['posted'] ? $yes : $no ?></td>
            <td style="white-space:nowrap">
                <?php if ($profile): ?><a href="<?= $profile ?>" class="btn btn-secondary btn-sm">Open</a><?php endif; ?>
                <?php if ($r['guest_id'] !== null): ?>
                    <form method="POST" action="/admin/bans/add" style="display:inline"
                          data-confirm="Ban <?= ui_e((string) $name) ?> for good?" data-confirm-text="The guest and the IP addresses they arrived or posted from can't post anymore, with no end date. You can lift it on the Bans page." data-confirm-button="Ban">
                        <?= csrf_input() ?>
                        <input type="hidden" name="target" value="guest_fanout">
                        <input type="hidden" name="value" value="<?= ui_e((string) $r['guest_id']) ?>">
                        <input type="hidden" name="reason" value="arrival ban">
                        <input type="hidden" name="days" value="0">
                        <button type="submit" class="btn btn-danger btn-sm">Ban</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach;
    return (string) ob_get_clean();
}

/** GET /admin/arrivals/recent: a page (before=) or the rows newer than the top (after=), as JSON. */
function recent_arrivals_json(PDO $pdo, array $f): void
{
    [$rows, $next] = recent_arrivals_fetch($pdo, $f);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['html' => recent_arrivals_rows_html($rows, $f['after'] ? -1 : $f['seen'], $f['internal']), 'count' => count($rows), 'next' => $next]);
}

/** The section under the chart: filters, the table, Load more, and the 60 s refresh. */
function recent_arrivals_section(PDO $pdo, array $f, string $from, string $to, string $view, array $cityOptions): string
{
    [$rows, $next] = recent_arrivals_fetch($pdo, $f);
    $base = ['from' => $from, 'to' => $to, 'view' => $view];
    $q = static fn(array $over) => '/admin/arrivals?' . http_build_query(array_filter($base + $over, static fn($v) => $v !== '' && $v !== null)) . '#recent';
    $state = array_filter(['ra_city' => $f['city'], 'ra_src' => $f['src'] !== 'all' ? $f['src'] : '', 'ra_type' => $f['type'] !== 'all' ? $f['type'] : '', 'ra_internal' => $f['internal'] ? '1' : '']);
    $sel = 'background:var(--surface);border:1px solid var(--line);color:var(--text);border-radius:6px;padding:6px 8px;font-size:13px';
    ob_start(); ?>
    <style>
        #recent tr.ra-new td { background: var(--brand-soft) }
        #recent tr.ra-new td:first-child { box-shadow: inset 3px 0 0 var(--brand) }
    </style>
    <section id="recent">
        <form method="GET" action="/admin/arrivals#recent" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
            <input type="hidden" name="from" value="<?= ui_e($from) ?>"><input type="hidden" name="to" value="<?= ui_e($to) ?>"><input type="hidden" name="view" value="<?= ui_e($view) ?>">
            <select name="ra_city" onchange="this.form.submit()" style="<?= $sel ?>" aria-label="City">
                <option value="">All cities</option>
                <?php foreach ($cityOptions as $c): ?>
                    <option value="<?= ui_e($c['id']) ?>"<?= $f['city'] === $c['id'] ? ' selected' : '' ?>><?= people_flag($c['country'] ?? null) ?> <?= ui_e(people_city($c['name'] ?? '')) ?></option>
                <?php endforeach; ?>
                <?php if ($f['city'] !== '' && !in_array($f['city'], array_column($cityOptions, 'id'), true)): [$n] = people_city_by_id($f['city']); ?>
                    <option value="<?= ui_e($f['city']) ?>" selected><?= ui_e($n ?: $f['city']) ?></option>
                <?php endif; ?>
            </select>
            <select name="ra_src" onchange="this.form.submit()" style="<?= $sel ?>" aria-label="Source">
                <?php foreach (['all' => 'All sources', 'reddit' => 'Reddit', 'organic' => 'Organic (web, no campaign)', 'app' => 'App'] as $k => $l): ?>
                    <option value="<?= $k ?>"<?= $f['src'] === $k ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <select name="ra_type" onchange="this.form.submit()" style="<?= $sel ?>" aria-label="Type">
                <?php foreach (['all' => 'Guests and accounts', 'guest' => 'Guests', 'account' => 'Accounts'] as $k => $l): ?>
                    <option value="<?= $k ?>"<?= $f['type'] === $k ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--muted)">
                <input type="checkbox" name="ra_internal" value="1"<?= $f['internal'] ? ' checked' : '' ?> onchange="this.form.submit()"> Show internal
            </label>
            <?php if ($state): ?><a href="<?= $q([]) ?>" class="btn btn-secondary btn-sm">Clear</a><?php endif; ?>
            <span id="ra-updated" style="margin-left:auto;color:var(--faint);font-size:12px">Updated just now</span>
        </form>
        <p style="color:var(--faint);font-size:12px;margin:0 0 10px">Source: the visit's campaign (stored with web arrivals since 2026-12-05), else the account's sign-up campaign, "app" for iOS / Android, "direct" for a web visit with none; older web guests show "unknown". Played: a photo for the challenge of that day. Photo: any photo after arriving (guests can't post: only once they have an account).</p>
        <div class="table-wrapper">
            <table>
                <thead><tr>
                    <th style="width:110px">Time</th><th>Player</th><th style="width:120px">Type</th><th style="width:150px">City</th>
                    <th style="width:100px">Platform</th><th style="width:170px">Source</th><th style="width:70px;text-align:center">Played</th>
                    <th style="width:70px;text-align:center">Photo</th><th style="width:140px">Actions</th>
                </tr></thead>
                <tbody id="ra-body"><?= $rows ? recent_arrivals_rows_html($rows, $f['seen'], $f['internal']) : '<tr class="ra-empty"><td colspan="9" class="no-results">No arrivals in this range.</td></tr>' ?></tbody>
            </table>
        </div>
        <div style="text-align:center;margin:14px 0">
            <button type="button" id="ra-more" class="btn btn-secondary btn-sm" data-next="<?= ui_e((string) $next) ?>"<?= $next ? '' : ' hidden' ?>>Load more</button>
        </div>
    </section>
    <script>
    (() => {
        const params = <?= json_encode(array_merge(['from' => $from, 'to' => $to, 'seen' => (string) $f['seen']], $state), JSON_UNESCAPED_SLASHES) ?>;
        const body = document.getElementById('ra-body');
        const more = document.getElementById('ra-more');
        const updated = document.getElementById('ra-updated');
        const url = (extra) => '/admin/arrivals/recent?' + new URLSearchParams({ ...params, ...extra });
        let lastAt = Date.now();
        const ago = (s) => s < 60 ? 'just now' : s < 3600 ? Math.floor(s / 60) + ' min ago' : s < 86400 ? Math.floor(s / 3600) + ' h ago' : Math.floor(s / 86400) + ' d ago';
        const tick = () => {
            const now = Date.now() / 1000;
            body.querySelectorAll('.ra-ago').forEach((el) => { el.textContent = ago(Math.max(0, Math.round(now - Number(el.dataset.ts)))) });
            const s = Math.round((Date.now() - lastAt) / 1000);
            updated.textContent = s < 10 ? 'Updated just now' : 'Updated ' + ago(s);
        };
        more.addEventListener('click', async () => {
            more.disabled = true;
            try {
                const r = await fetch(url({ before: more.dataset.next }), { credentials: 'same-origin' }).then((x) => x.json());
                body.insertAdjacentHTML('beforeend', r.html);
                more.dataset.next = r.next || '';
                more.hidden = !r.next;
            } finally { more.disabled = false }
        });
        // Every 60 s while the tab is visible: only the arrivals newer than the top row, added on top.
        const refresh = async () => {
            if (document.visibilityState !== 'visible') return;
            const top = body.querySelector('tr[data-cursor]');
            try {
                const r = await fetch(url(top ? { after: top.dataset.cursor } : {}), { credentials: 'same-origin' }).then((x) => x.json());
                if (r.count) {
                    body.querySelector('.ra-empty')?.remove();
                    body.insertAdjacentHTML('afterbegin', r.html);
                }
                lastAt = Date.now();
            } catch { /* next time */ }
            tick();
        };
        setInterval(refresh, 60000);
        setInterval(tick, 15000);
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && Date.now() - lastAt > 60000) refresh() });
    })();
    </script>
    <?php
    return (string) ob_get_clean();
}
