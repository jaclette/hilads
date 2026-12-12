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
 * guessed (join_leave / trip_leave, from 2026-12-12) and /join's error reports (join_error).
 */
final class TeaserFunnel
{
    public const DIMS = ['source' => 'Source (utm_source)', 'country' => 'Country', 'browser' => 'Browser'];
    public const STEPS = ['viewed' => 'Viewed', 'guessed' => 'Guessed', 'results' => 'Results seen', 'in_tap' => '"I\'m in" tapped',
                          'email_focus' => 'Email focused', 'email_ok' => 'Email confirmed', 'store' => 'Store tapped'];
    /** App-side steps (2026-12-12, owner: the campaign number = cost per account created in the app). Installs and
     *  accounts carry no campaign source yet: until the web guess carries into the app they count per country only, and
     *  sit under "(app, no source yet)" in the source table. */
    public const APP_STEPS = ['installs' => 'Installs', 'accounts' => 'Accounts created'];
    public const NO_SOURCE = '(app, no source yet)';

    /** Installs and app accounts per country for one day. Pure. */
    public static function appHogql(string $day): string
    {
        return "
            SELECT coalesce(nullIf(properties.\$geoip_country_code, ''), '?') AS k,
                   uniqIf(person_id, event = 'Application Installed') AS installs,
                   uniqIf(person_id, event IN ('auth_signup', 'guest_signup_completed')) AS accounts
            FROM events
            WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY
              AND event IN ('Application Installed', 'auth_signup', 'guest_signup_completed')
              AND properties.\$lib = 'posthog-react-native'
              AND person_id NOT IN (SELECT id FROM persons WHERE JSONExtractRaw(properties, '\$internal_or_test_user') IN ('true', '\"true\"') OR JSONExtractRaw(properties, 'is_internal') IN ('true', '\"true\"'))
            GROUP BY k ORDER BY installs DESC LIMIT 60";
    }

    /** Puts the app counts on the rows: per country by key, everything on one no-source row for the other tables. Pure. */
    public static function withApp(array $rows, array $app, string $dim): array
    {
        $zero = array_fill_keys(array_keys(self::APP_STEPS), 0);
        foreach ($rows as &$r) $r += $zero;
        unset($r);
        if ($dim === 'country') {
            $at = [];
            foreach ($rows as $i => $r) $at[$r['k']] = $i;
            foreach ($app as $a) {
                if (!isset($at[$a['k']])) {
                    $rows[] = ['k' => $a['k']] + array_fill_keys(array_keys(self::STEPS), 0) + ['median_s' => null, 'errors' => 0] + $zero;
                    $at[$a['k']] = count($rows) - 1;
                }
                foreach (array_keys(self::APP_STEPS) as $s) $rows[$at[$a['k']]][$s] = (int) $a[$s];
            }
            return $rows;
        }
        $sum = $zero;
        foreach ($app as $a) foreach (array_keys(self::APP_STEPS) as $s) $sum[$s] += (int) $a[$s];
        if (array_sum($sum) > 0) $rows[] = ['k' => self::NO_SOURCE] + array_fill_keys(array_keys(self::STEPS), 0) + ['median_s' => null, 'errors' => 0] + $sum;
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
        $events = "'join_page_view','teaser_viewed','join_cta','teaser_guess','teaser_results_viewed','teaser_in_open','teaser_email_focus','teaser_in','trip_notify','trip_cta','web_store_clicked','join_leave','trip_leave','join_error'";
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
                maxIf(toFloat(properties.seconds), event IN ('join_leave', 'trip_leave')) AS secs,
                countIf(event = 'join_error') AS errors
              FROM events
              WHERE timestamp >= toDateTime('{$day} 00:00:00') AND timestamp < toDateTime('{$day} 00:00:00') + INTERVAL 1 DAY
                AND event IN ({$events})
                AND person_id NOT IN (SELECT id FROM internal)
              GROUP BY person_id
            )
            SELECT {$key} AS k, sum(viewed), sum(guessed), sum(results), sum(in_tap), sum(email_focus), sum(email_ok), sum(store),
                   quantileIf(0.5)(secs, guessed AND secs > 0), sum(errors)
            FROM pp WHERE viewed OR guessed OR email_ok OR store
            GROUP BY k ORDER BY sum(viewed) DESC LIMIT 40";
    }

    /** One day's tables: ['day', 'dims' => dim => [rows: {k, steps…, median_s, errors}], 'total' => row] or ['error' => …]. */
    public static function day(string $day): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return ['error' => 'Bad day'];
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).'];
        $today = $day === gmdate('Y-m-d');
        $cacheKey = 'teaser_funnel_v2_' . $day;
        $hit = Cache::get($cacheKey);
        if ($hit !== null) return $hit;
        $out = ['day' => $day, 'dims' => []];
        foreach (array_keys(self::DIMS) as $dim) {
            $res = self::query(self::hogql($day, $dim), 'admin teaser funnel ' . $dim);
            if (isset($res['error'])) return $res;
            $out['dims'][$dim] = array_map(static fn(array $r): array => self::row($r), $res['rows']);
        }
        $app = self::query(self::appHogql($day), 'admin teaser funnel app');
        if (isset($app['error'])) return $app;
        $appRows = array_map(static fn(array $r): array => ['k' => (string) $r[0], 'installs' => (int) $r[1], 'accounts' => (int) $r[2]], $app['rows']);
        foreach ($out['dims'] as $dim => $rows) $out['dims'][$dim] = self::withApp($rows, $appRows, $dim);
        $out['total'] = self::total($out['dims']['source']);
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
        return $o;
    }

    /** The day's total from one dimension's rows (every person is in exactly one row). Pure. */
    public static function total(array $rows): array
    {
        $t = ['k' => 'All'] + array_fill_keys(array_keys(self::STEPS), 0) + ['median_s' => null, 'errors' => 0] + array_fill_keys(array_keys(self::APP_STEPS), 0);
        foreach ($rows as $r) {
            foreach (array_keys(self::STEPS + self::APP_STEPS) as $s) $t[$s] += $r[$s] ?? 0;
            $t['errors'] += $r['errors'];
        }
        return $t;
    }

    private static function query(string $hogql, string $name): array
    {
        $host = rtrim((string) (getenv('POSTHOG_API_HOST') ?: 'https://us.posthog.com'), '/');
        $ch = curl_init($host . '/api/projects/' . rawurlencode((string) getenv('POSTHOG_PROJECT_ID')) . '/query/');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('POSTHOG_PERSONAL_API_KEY'), 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['query' => ['kind' => 'HogQLQuery', 'query' => $hogql], 'name' => $name]),
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($code !== 200 || !is_array($json['results'] ?? null)) {
            error_log('[teaser-funnel] posthog ' . $code . ' ' . mb_substr((string) $raw, 0, 200));
            return ['error' => 'PostHog answered ' . $code . ': ' . mb_substr((string) ($json['detail'] ?? $raw), 0, 160)];
        }
        return ['rows' => $json['results']];
    }
}
