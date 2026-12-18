<?php

declare(strict_types=1);

/**
 * The teaser funnel for one UTC day (2026-12-12, owner: "the same funnel table every morning for 7 days in Admin"),
 * Admin › Launch Season › Funnel. One row per visitor of /join or the web Trip page that day, from PostHog (read-only key,
 * as AdminDashboard::retention), internal and test persons out; then the steps counted per source, country and browser.
 *
 * Steps (people): viewed (join_page_view | teaser_viewed) → guessed (join_cta guess | teaser_guess) → results seen →
 * "I'm in" tapped (teaser_in_open) → email field focused → email confirmed by the server (teaser_in, trip_notify) → store
 * tapped (join_cta app buttons | trip_cta store | web_store_clicked). Plus the median seconds on the page of those who
 * guessed (join_leave / trip_leave, from 2026-12-12), /join's error reports (join_error) and its dead taps
 * (join_dead_tap, 2026-12-13: a tap before the guess on no button or link, at most 3 a visit).
 */
final class TeaserFunnel
{
    public const DIMS = ['source' => 'Source (utm_source)', 'country' => 'Country', 'browser' => 'Browser'];
    public const STEPS = ['viewed' => 'Viewed', 'guessed' => 'Guessed', 'results' => 'Results seen', 'in_tap' => '"I\'m in" tapped',
                          'email_focus' => 'Email focused', 'email_ok' => 'Email confirmed', 'store' => 'Store tapped',
                          // "Get the app" (2026-12-12, owner): the section seen (/join's boarding pass or Trip's), and the
                          // store tapped from each place: /join (one page since 2026-12-12) and the web Trip page.
                          'app_seen' => 'Get the app seen', 'store_join' => 'Store · /join', 'store_trip' => 'Store · Trip',
                          // After a store tap (2026-12-16, owner): the store app opened (the page went to the background
                          // within 2 s) or not (still visible after 2 s, or the store's website loaded in the in-app
                          // browser). People with at least one tap of each kind; by in-app browser in the Browser table.
                          'store_opened' => 'Store app opened', 'store_failed' => 'Store not opened',
                          // The guided sheet (2026-12-17, owner): shown at once on a store tap in TikTok on Android, else
                          // after a tap that did not open the store app.
                          'store_sheet' => 'Guided sheet shown'];
    /** App-side steps (2026-12-12, owner: the campaign number = cost per account created in the app). Installs and
     *  accounts without a campaign source (iOS, or no campaign link) sit under NO_SOURCE in the source table. */
    public const APP_STEPS = ['installs' => 'Installs', 'second' => 'Second launch', 'accounts' => 'Accounts created', 'bonuses' => 'Bonuses granted',
                              // The account sheet (2026-12-17, owner), in the app: shown, email sent, accounts confirmed at
                              // creation (a code) or not (created on the address alone), confirmed later (link or code, that
                              // day), "Not now" at the email or the code step; and the screen each account came from.
                              'sheet' => 'Sheet shown', 'sheet_email' => 'Email submitted', 'acc_unconf' => 'Accounts · unconfirmed',
                              'acc_conf' => 'Accounts · confirmed', 'later' => 'Confirmed later', 'nn_email' => 'Not now · email',
                              'nn_code' => 'Not now · code', 'acc_sheet' => 'Accounts · sheet', 'acc_screen' => 'Accounts · email+password screen',
                              // After the account (2026-12-17, owner): the celebration screen, then what was done on it.
                              'cel' => 'Celebration shown', 'cel_user' => 'Username changed', 'cel_notify' => 'Notify tapped',
                              'cel_push' => 'Push allowed', 'cel_play' => 'Play tapped', 'cel_share' => 'Share tapped', 'cel_none' => 'Closed, no action',
                              // What's Hilads? (2026-12-19, owner): the screen shown (from the celebration, Settings or Today), and its
                              // main button "Play today's challenge" tapped.
                              'wh' => "What's Hilads shown", 'wh_play' => 'Play tapped from it'];
    public const NO_SOURCE = '(app, no source)';
    /** The owner's own tests (2026-12-17): anyone who came through a link tagged utm_content=test_e2e, web or app. */
    public const TEST_CONTENT = ['test_e2e'];

    /** HogQL: people to leave out besides internal ones (the tests above), last 60 days. Pure. */
    public static function testsSql(): string
    {
        $in = implode(', ', array_map(static fn(string $c): string => "'" . $c . "'", self::TEST_CONTENT));
        return "person_id NOT IN (SELECT person_id FROM events WHERE timestamp > now() - INTERVAL 60 DAY AND (properties.utm_content IN ({$in}) OR properties.signup_utm_content IN ({$in})))";
    }

    /**
     * join_error reports that are Meta's in-app browser on Android, not the page (2026-12-13, owner): its injected
     * iabjs:// scripts, its bridge closing as the visitor leaves ("Java object is gone"), and "Script error." with no
     * file and no line. Left out of the Errors column, past days too; /join no longer sends them.
     */
    public const ERROR_NOISE = "toString(properties.file) LIKE 'iabjs:%' OR toString(properties.message) LIKE '%Java object is gone%'"
        . " OR (toString(properties.message) IN ('Script error.', 'Script error') AND coalesce(toString(properties.file), '') = '' AND coalesce(toString(properties.line), '0') IN ('', '0'))";

    /**
     * Installs and accounts created in the app for one day, per country, source or browser. Pure.
     * Installs: PostHog's "Application Installed" (the app). Accounts: the server's user_registered from the app
     * (signup_platform ios | android: password, email code, later Google / Apple / Facebook). Country: the person's
     * first app event that day. Source: the sign-up's (from Play's install referrer) or the install's, when it names a
     * campaign; else NO_SOURCE (iOS, or an install with no campaign link).
     */
    public static function appHogql(string $day, string $dim): string
    {
        // Second launch (2026-12-14): cold starts (PostHog's 'Application Opened' fires only at launch) from the install
        // on, up to now; 2+ = the install reached a second launch, the first that runs the latest update on a 2.2.2 build.
        $key = match ($dim) {
            'country' => "coalesce(nullIf(cc, ''), '?')",
            'browser' => "'(app)'",
            default => "coalesce(nullIf(s1, ''), nullIf(s2, ''), '" . self::NO_SOURCE . "')",
        };
        return "
            SELECT {$key} AS k, sum(inst) AS installs, sum(inst AND opens >= 2) AS second, sum(acc) AS accounts,
                   sum(sheet), sum(sheet_email), sum(acc AND NOT acc_conf), sum(acc_conf), sum(later), sum(nn_email), sum(nn_code),
                   sum(acc_sheet), sum(acc AND NOT acc_sheet), sum(cel), sum(cel_user), sum(cel_notify), sum(cel_push), sum(cel_play), sum(cel_share), sum(cel_none), sum(wh), sum(wh_play) FROM (
              SELECT person_id,
                argMinIf(properties.\$geoip_country_code, timestamp, properties.\$lib = 'posthog-react-native') AS cc,
                argMaxIf(properties.signup_source, timestamp, event = 'user_registered' AND coalesce(properties.signup_source, '') NOT IN ('', 'none', 'google-play')) AS s1,
                argMaxIf(properties.utm_source, timestamp, event = 'install_attributed' AND coalesce(properties.utm_source, '') NOT IN ('', 'google-play', '(not set)')) AS s2,
                max(event = 'Application Installed' AND properties.\$lib = 'posthog-react-native' AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY) AS inst,
                max(event = 'user_registered' AND properties.signup_platform IN ('ios', 'android') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY) AS acc,
                max(event = 'user_registered' AND properties.signup_platform IN ('ios', 'android') AND (toString(properties.email_verified) = 'true' OR properties.method = 'email_code')) AS acc_conf,
                max(event = 'user_registered' AND properties.signup_platform IN ('ios', 'android') AND properties.method IN ('email_code', 'email_sheet')) AS acc_sheet,
                max(event = 'signup_sheet_shown') AS sheet, max(event = 'signup_email_submitted') AS sheet_email, max(event = 'email_verified') AS later,
                max(event = 'signup_not_now' AND properties.step = 'email') AS nn_email, max(event = 'signup_not_now' AND properties.step = 'code') AS nn_code,
                max(event = 'celebration_shown') AS cel, max(event = 'celebration_username_changed') AS cel_user,
                max(event = 'celebration_notify_tapped') AS cel_notify, max(event = 'celebration_notify_tapped' AND properties.result = 'granted') AS cel_push,
                max(event = 'celebration_play_tapped') AS cel_play, max(event = 'celebration_share_tapped') AS cel_share, max(event = 'celebration_closed' AND toString(properties.acted) = 'false') AS cel_none,
                max(event = 'whats_hilads_shown') AS wh, max(event = 'whats_hilads_play') AS wh_play,
                countIf(event = 'Application Opened' AND properties.\$lib = 'posthog-react-native') AS opens
              FROM events
              WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < now() + INTERVAL 1 HOUR
                AND (event = 'Application Opened' OR timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY)
                AND event IN ('Application Installed', 'Application Opened', 'install_attributed', 'user_registered', 'signup_sheet_shown',
                              'signup_email_submitted', 'signup_not_now', 'email_verified', 'celebration_shown', 'celebration_username_changed',
                              'celebration_notify_tapped', 'celebration_play_tapped', 'celebration_share_tapped', 'celebration_closed',
                              'whats_hilads_shown', 'whats_hilads_play')
                AND person_id NOT IN (SELECT id FROM persons WHERE JSONExtractRaw(properties, '\$internal_or_test_user') IN ('true', '\"true\"') OR JSONExtractRaw(properties, 'is_internal') IN ('true', '\"true\"')) AND " . self::testsSql() . "
              GROUP BY person_id
            ) WHERE inst OR acc OR sheet OR later OR nn_email OR nn_code OR cel OR wh
            GROUP BY k ORDER BY installs DESC LIMIT 60";
    }

    /**
     * Early guess bonuses granted that day (2026-12-14), from the database (contest_bonuses: internal and test accounts
     * never get one), keyed like the app rows: the guess's utm_source, its country, '(app)' for the browser table.
     */
    public static function bonusRows(string $day, string $dim): array
    {
        try {
            $st = Database::pdo()->prepare("
                SELECT g.utm->>'utm_source' AS src, g.country AS cc, count(*) AS n
                FROM contest_bonuses b LEFT JOIN contest_guesses g ON g.season_id = b.season_id AND g.user_id = b.user_id
                WHERE b.granted_at >= ?::date AND b.granted_at < ?::date + 1
                GROUP BY 1, 2");
            $st->execute([$day, $day]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];   // before the migration
        }
        $out = [];
        foreach ($rows as $r) {
            $k = match ($dim) {
                'country' => trim((string) ($r['cc'] ?? '')) ?: '?',
                'browser' => '(app)',
                default => trim((string) ($r['src'] ?? '')) ?: self::NO_SOURCE,
            };
            $out[$k] ??= ['k' => $k] + array_fill_keys(array_keys(self::APP_STEPS), 0);
            $out[$k]['bonuses'] += (int) $r['n'];
        }
        return array_values($out);
    }

    /** An appHogql result row → named app steps (bonuses come from the database). Pure. */
    public static function appRow(array $r): array
    {
        $o = ['k' => (string) $r[0]];
        $i = 1;
        foreach (array_keys(self::APP_STEPS) as $st) {
            if ($st === 'bonuses') { $o[$st] = 0; continue; }
            $o[$st] = (int) ($r[$i++] ?? 0);
        }
        return $o;
    }

    /**
     * First launches that day (2026-12-17, owner): per platform, store version (2.2.4 waits up to 10 s) and country, how many ran the code built into the store
     * build or a downloaded update, and how long the launch waited for the update (expo-updates' launchDuration, sent as
     * app_launch_ms by the app code of 17 Dec on: launches on older code have none). From first_launch_ip_detection_started,
     * sent once per install. Pure.
     */
    public static function launchHogql(string $day): string
    {
        return "
            SELECT coalesce(properties.\$os, '?'), coalesce(nullIf(properties.\$app_version, ''), '?'), coalesce(nullIf(properties.\$geoip_country_code, ''), '?'), count(),
                   countIf(properties.app_update_id = 'embedded'), countIf(properties.app_update_id != 'embedded'),
                   quantileIf(0.5)(toFloat(properties.app_launch_ms), properties.app_launch_ms IS NOT NULL),
                   quantileIf(0.9)(toFloat(properties.app_launch_ms), properties.app_launch_ms IS NOT NULL),
                   countIf(properties.app_launch_ms IS NOT NULL)
            FROM events
            WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY
              AND event = 'first_launch_ip_detection_started'
              AND person_id NOT IN (SELECT id FROM persons WHERE JSONExtractRaw(properties, '\$internal_or_test_user') IN ('true', '\"true\"') OR JSONExtractRaw(properties, 'is_internal') IN ('true', '\"true\"'))
              AND " . self::testsSql() . "
            GROUP BY 1, 2, 3 ORDER BY 4 DESC LIMIT 80";
    }

    /** A launchHogql row → named fields. Pure. */
    public static function launchRow(array $r): array
    {
        $ms = static fn($v): ?int => $v === null || is_nan((float) $v) ? null : (int) round((float) $v);
        return ['platform' => (string) $r[0], 'version' => (string) $r[1], 'country' => (string) $r[2], 'launches' => (int) $r[3],
                'built_in' => (int) $r[4], 'update' => (int) $r[5], 'median_ms' => $ms($r[6]), 'p90_ms' => $ms($r[7]), 'measured' => (int) $r[8]];
    }

    /** Puts the app counts on the rows with the same key; app-only keys get their own row. Pure. */
    public static function withApp(array $rows, array $app): array
    {
        $zero = array_fill_keys(array_keys(self::APP_STEPS), 0);
        $at = [];
        foreach ($rows as $i => $r) { $rows[$i] += $zero; $at[$r['k']] = $i; }
        foreach ($app as $a) {
            if (!isset($at[$a['k']])) {
                $rows[] = ['k' => $a['k']] + array_fill_keys(array_keys(self::STEPS), 0) + ['median_s' => null, 'errors' => 0, 'dead' => 0] + $zero;
                $at[$a['k']] = count($rows) - 1;
            }
            foreach (array_keys(self::APP_STEPS) as $st) $rows[$at[$a['k']]][$st] += (int) ($a[$st] ?? 0);
        }
        return $rows;
    }

    /** The HogQL for one day and one dimension. Pure: $day is YYYY-MM-DD (checked by the caller). */
    public static function hogql(string $day, string $dim): string
    {
        $key = match ($dim) {
            'country' => "coalesce(nullIf(cc, ''), '?')",
            'browser' => "multiIf(coalesce(iab, '') NOT IN ('', 'none'), concat(coalesce(iab, ''), ' app'), ua ILIKE '%Instagram%', 'instagram app', ua ILIKE '%FBAN%' OR ua ILIKE '%FBAV%' OR ua ILIKE '%FB_IAB%', 'facebook app', ua ILIKE '%musical_ly%' OR ua ILIKE '%Bytedance%', 'tiktok app', ua ILIKE '%Reddit%', 'reddit app', concat(coalesce(os, '?'), ' browser'))",
            default => "coalesce(nullIf(src, ''), '(none)')",
        };
        $events = "'join_page_view','teaser_viewed','join_cta','teaser_guess','teaser_results_viewed','teaser_in_open','teaser_email_focus','teaser_in','trip_notify','trip_cta','web_store_clicked','join_leave','trip_leave','join_error','getapp_seen','getapp_store','join_dead_tap','store_open_result','store_sheet_shown'";
        return "
            WITH internal AS (SELECT id FROM persons WHERE JSONExtractRaw(properties, '\$internal_or_test_user') IN ('true', '\"true\"') OR JSONExtractRaw(properties, 'is_internal') IN ('true', '\"true\"')),
            pp AS (
              SELECT person_id,
                argMinIf(properties.utm_source, timestamp, properties.utm_source != '') AS src,
                argMin(properties.\$geoip_country_code, timestamp) AS cc,
                argMinIf(properties.iab, timestamp, properties.iab != '') AS iab,
                argMin(properties.\$raw_user_agent, timestamp) AS ua,
                argMin(properties.\$os, timestamp) AS os,
                max(event IN ('join_page_view', 'teaser_viewed')) AS viewed,
                max((event = 'join_cta' AND properties.target = 'guess') OR event = 'teaser_guess') AS guessed,
                max(event = 'teaser_results_viewed') AS results,
                max(event = 'teaser_in_open') AS in_tap,
                max(event = 'teaser_email_focus') AS email_focus,
                max(event IN ('teaser_in', 'trip_notify')) AS email_ok,
                max((event = 'join_cta' AND properties.target IN ('ios', 'android', 'get_app', 'appstore', 'playstore')) OR (event = 'trip_cta' AND properties.cta = 'store') OR event = 'web_store_clicked') AS store,
                max(event = 'getapp_seen') AS app_seen,
                max(event = 'getapp_store' AND properties.place IN ('join_first', 'join_second')) AS store_join,
                max(event = 'getapp_store' AND properties.place = 'trip') AS store_trip,
                groupUniqArrayIf(properties.tap, event = 'store_open_result' AND properties.result = 'left') AS taps_left,
                groupUniqArrayIf(properties.tap, event = 'store_open_result' AND properties.result IN ('stayed', 'navigated')) AS taps_failed,
                max(event = 'store_sheet_shown') AS sheet,
                maxIf(toFloat(properties.seconds), event IN ('join_leave', 'trip_leave')) AS secs,
                countIf(event = 'join_error' AND NOT (" . self::ERROR_NOISE . ")) AS errors,
                countIf(event = 'join_dead_tap') AS dead
              FROM events
              WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY
                AND event IN ({$events})
                AND person_id NOT IN (SELECT id FROM internal) AND " . self::testsSql() . "
              GROUP BY person_id
            )
            SELECT {$key} AS k, sum(viewed), sum(guessed), sum(results), sum(in_tap), sum(email_focus), sum(email_ok), sum(store),
                   sum(app_seen), sum(store_join), sum(store_trip),
                   countIf(length(taps_left) > length(arrayIntersect(taps_left, taps_failed))), countIf(length(taps_failed) > 0), sum(sheet),
                   quantileIf(0.5)(secs, guessed AND secs > 0), sum(errors), sum(dead)
            FROM pp WHERE viewed OR guessed OR email_ok OR store OR app_seen
            GROUP BY k ORDER BY sum(viewed) DESC LIMIT 40";
    }

    // ── Setup checks (2026-12-17, owner: "a guard against my own setup mistakes"; 16 Dec, mx_es_v4 and ph_en_v4 reached
    //    Indonesia only, and 70% of the Instagram ads' visitors came through Facebook's browser) ──

    /** Smallest number of people an ad needs that day before a warning is shown. */
    public const CHECK_MIN_PEOPLE = 20;

    /** People who viewed /join or Trip that day per ad: [utm_content, utm_source, country, facebook browser 0|1, people]. Pure. */
    public static function adHogql(string $day): string
    {
        return "
            WITH internal AS (SELECT id FROM persons WHERE JSONExtractRaw(properties, '\$internal_or_test_user') IN ('true', '\"true\"') OR JSONExtractRaw(properties, 'is_internal') IN ('true', '\"true\"')),
            pp AS (
              SELECT person_id,
                argMinIf(properties.utm_content, timestamp, properties.utm_content != '') AS c,
                argMinIf(properties.utm_source, timestamp, properties.utm_source != '') AS src,
                argMin(properties.\$geoip_country_code, timestamp) AS cc,
                argMinIf(properties.iab, timestamp, properties.iab != '') AS iab,
                argMin(properties.\$raw_user_agent, timestamp) AS ua
              FROM events
              WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY
                AND event IN ('join_page_view', 'teaser_viewed') AND properties.utm_content != ''
                AND person_id NOT IN (SELECT id FROM internal) AND " . self::testsSql() . "
              GROUP BY person_id
            )
            SELECT c, coalesce(src, ''), coalesce(nullIf(cc, ''), '?'),
                   (iab = 'facebook' OR (coalesce(iab, '') IN ('', 'none') AND NOT ua ILIKE '%Instagram%' AND (ua ILIKE '%FBAN%' OR ua ILIKE '%FBAV%' OR ua ILIKE '%FB_IAB%'))) AS fb,
                   count()
            FROM pp WHERE c IS NOT NULL AND c != '' GROUP BY 1, 2, 3, 4 LIMIT 2000";
    }

    /** The country an ad's name stands for: its first part when it is two letters (mx_es_v4 → MX), else null. Pure. */
    public static function adCountry(string $content): ?string
    {
        return preg_match('/^([a-z]{2})_/i', $content, $m) === 1 ? strtoupper($m[1]) : null;
    }

    /**
     * The setup warnings from adHogql's rows. Pure. Per ad (source + utm_content) with at least CHECK_MIN_PEOPLE people:
     *  - 'country': fewer than half of its people in the country its name stands for (the top country named);
     *  - 'facebook': an Instagram ad (utm_source instagram or ig) with more than a third of its people in Facebook's browser.
     * [['ad', 'source', 'kind', 'people', 'n', 'pct', 'expected'?, 'top'?, 'in_expected'?], …], largest ads first.
     */
    public static function adWarnings(array $rows): array
    {
        // One ad = a source and a utm_content: the same utm_content can run on TikTok and on Instagram.
        $ads = [];
        foreach ($rows as $r) {
            if ((string) ($r[0] ?? '') === '') continue;
            $id = strtolower((string) $r[1]) . '|' . (string) $r[0];
            $ads[$id] ??= ['src' => strtolower((string) $r[1]), 'c' => (string) $r[0], 'people' => 0, 'cc' => [], 'fb' => 0];
            $n = (int) $r[4];
            $ads[$id]['people'] += $n;
            $ads[$id]['cc'][(string) $r[2]] = ($ads[$id]['cc'][(string) $r[2]] ?? 0) + $n;
            if (filter_var($r[3], FILTER_VALIDATE_BOOL)) $ads[$id]['fb'] += $n;
        }
        uasort($ads, static fn(array $a, array $b): int => $b['people'] <=> $a['people']);
        $out = [];
        foreach ($ads as $a) {
            $c = $a['c'];
            if ($a['people'] < self::CHECK_MIN_PEOPLE) continue;
            $exp = self::adCountry($c);
            if ($exp !== null) {
                $in = $a['cc'][$exp] ?? 0;
                if ($in * 2 < $a['people']) {
                    arsort($a['cc']);
                    $top = (string) array_key_first($a['cc']);
                    $out[] = ['ad' => $c, 'source' => $a['src'], 'kind' => 'country', 'people' => $a['people'], 'n' => $a['cc'][$top], 'pct' => (int) round(100 * $a['cc'][$top] / $a['people']),
                              'expected' => $exp, 'top' => $top, 'in_expected' => $in];
                }
            }
            if (in_array($a['src'], ['instagram', 'ig'], true) && $a['fb'] * 3 > $a['people']) {
                $out[] = ['ad' => $c, 'source' => $a['src'], 'kind' => 'facebook', 'people' => $a['people'], 'n' => $a['fb'], 'pct' => (int) round(100 * $a['fb'] / $a['people'])];
            }
        }
        return $out;
    }

    /** One day's tables: ['day', 'dims' => dim => [rows: {k, steps…, median_s, errors}], 'total' => row] or ['error' => …]. */
    public static function day(string $day): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return ['error' => 'Bad day'];
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).'];
        $today = $day === gmdate('Y-m-d');
        $cacheKey = 'teaser_funnel_v14_' . $day;
        $hit = Cache::get($cacheKey);
        if ($hit !== null) return $hit;
        $out = ['day' => $day, 'dims' => []];
        foreach (array_keys(self::DIMS) as $dim) {
            $res = self::query(self::hogql($day, $dim), 'admin teaser funnel ' . $dim);
            if (isset($res['error'])) return $res;
            $out['dims'][$dim] = array_map(static fn(array $r): array => self::row($r), $res['rows']);
        }
        foreach ($out['dims'] as $dim => $rows) {
            $app = self::query(self::appHogql($day, $dim), 'admin teaser funnel app ' . $dim);
            if (isset($app['error'])) return $app;
            $out['dims'][$dim] = self::withApp($rows, array_map(static fn(array $r): array => self::appRow($r), $app['rows']));
            $out['dims'][$dim] = self::withApp($out['dims'][$dim], self::bonusRows($day, $dim));
        }
        $out['total'] = self::total($out['dims']['source']);
        $launch = self::query(self::launchHogql($day), 'admin teaser funnel first launches');
        $out['launches'] = isset($launch['error']) ? [] : array_map(static fn(array $r): array => self::launchRow($r), $launch['rows']);
        $ads = self::query(self::adHogql($day), 'admin teaser funnel setup checks');
        $out['warnings'] = isset($ads['error']) ? [] : self::adWarnings($ads['rows']);
        // A closed day keeps for 6 hours (late events), today for 10 minutes.
        Cache::set($cacheKey, $out, $today ? 600 : 21600);
        return $out;
    }

    /** A result row → named fields. Pure. */
    public static function row(array $r): array
    {
        $o = ['k' => (string) $r[0]];
        $i = 1;
        foreach (array_keys(self::STEPS) as $s) $o[$s] = (int) $r[$i++];
        $o['median_s'] = $r[$i] === null || is_nan((float) $r[$i]) ? null : (int) round((float) $r[$i]);
        $o['errors'] = (int) $r[$i + 1];
        $o['dead'] = (int) ($r[$i + 2] ?? 0);
        return $o;
    }

    /** The day's total from one dimension's rows (every person is in exactly one row). Pure. */
    public static function total(array $rows): array
    {
        $t = ['k' => 'All'] + array_fill_keys(array_keys(self::STEPS), 0) + ['median_s' => null, 'errors' => 0, 'dead' => 0] + array_fill_keys(array_keys(self::APP_STEPS), 0);
        foreach ($rows as $r) {
            foreach (array_keys(self::STEPS + self::APP_STEPS) as $s) $t[$s] += $r[$s] ?? 0;
            $t['errors'] += $r['errors'];
            $t['dead'] += $r['dead'] ?? 0;
        }
        return $t;
    }

    // ── Spend (2026-12-12, owner: cost per guess, per install, per account created next to the funnel) ──

    public const CURRENCY = 'USD';

    /** The day's spend per source, in cents: ['ig' => 12000, …]. */
    public static function spend(string $day): array
    {
        $st = Database::pdo()->prepare("SELECT source, amount_cents FROM teaser_spend WHERE day = ?::date ORDER BY source");
        $st->execute([$day]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['source']] = (int) $r['amount_cents'];
        return $out;
    }

    /** A source as typed → the utm_source it stands for ("IG " → "ig"), else null. Pure. */
    public static function cleanSource(string $source): ?string
    {
        $s = strtolower(trim($source));
        return preg_match('/^[a-z0-9][a-z0-9._-]{0,39}$/', $s) ? $s : null;
    }

    /** "12.50", "12,5", "" → cents (null = leave empty, remove). Pure. */
    public static function parseAmount(string $amount): ?int
    {
        $a = str_replace([',', ' ', '$'], ['.', '', ''], trim($amount));
        if ($a === '') return null;
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $a)) throw new \InvalidArgumentException("Not an amount: {$amount}");
        return (int) round(((float) $a) * 100);
    }

    /** Saves the day's spend: each source's amount, an empty amount removes it. Returns the number of rows kept. */
    public static function saveSpend(string $day, array $sources, array $amounts, string $by): int
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new \InvalidArgumentException('Bad day');
        $pdo = Database::pdo();
        $n = 0;
        foreach ($sources as $i => $raw) {
            $src = self::cleanSource((string) $raw);
            if ($src === null) continue;
            $cents = self::parseAmount((string) ($amounts[$i] ?? ''));
            if ($cents === null) {
                $pdo->prepare("DELETE FROM teaser_spend WHERE day = ?::date AND source = ?")->execute([$day, $src]);
                continue;
            }
            $pdo->prepare("INSERT INTO teaser_spend (day, source, amount_cents, currency, updated_by) VALUES (?::date, ?, ?, ?, ?)
                           ON CONFLICT (day, source) DO UPDATE SET amount_cents = EXCLUDED.amount_cents, updated_by = EXCLUDED.updated_by, updated_at = now()")
                ->execute([$day, $src, $cents, self::CURRENCY, $by]);
            $n++;
        }
        Cache::forget('teaser_funnel_v14_' . $day);
        return $n;
    }

    /** Cost per unit, in cents, or null without spend or units. Pure. */
    public static function per(?int $cents, int $units): ?int
    {
        return $cents === null || $cents <= 0 || $units <= 0 ? null : (int) round($cents / $units);
    }

    public static function money(?int $cents): string
    {
        return $cents === null ? '–' : '$' . number_format($cents / 100, 2);
    }

    private static function query(string $hogql, string $name): array
    {
        [$code, $json, $raw] = AdminDashboard::posthogQuery($hogql, $name);
        if ($code !== 200 || !is_array($json['results'] ?? null)) {
            error_log('[teaser-funnel] posthog ' . $code . ' ' . mb_substr($raw, 0, 200));
            return ['error' => 'PostHog answered ' . $code . ': ' . mb_substr((string) ($json['detail'] ?? $raw), 0, 160) . ' (' . AdminDashboard::posthogDiagnostic() . ')'];
        }
        return ['rows' => $json['results']];
    }
}
