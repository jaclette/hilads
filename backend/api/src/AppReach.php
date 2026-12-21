<?php

declare(strict_types=1);

/**
 * Admin › App versions: which build, runtime and update the phones really run (2026-12-14: every iOS update went to
 * runtime 2.2.2 for a week while the App Store build is on 2.2.0, and nothing said so).
 *
 * Active users: PostHog, the last 7 days, app events only (posthog-react-native), by platform, store version, build,
 * runtime and update id (app_runtime / app_update_id since the 2026-12-14 update; older code doesn't report them).
 * Latest update: what Expo serves today to each platform and runtime (the public manifest endpoint, the same check
 * as apps/mobile/scripts/publish-update.sh). Warnings: a platform with active users and none on the latest update of
 * their runtime; a runtime with users whose latest update is more than a day older than the platform's newest.
 */
final class AppReach
{
    private const EXPO_PROJECT = '0555a464-8dda-484b-b0a2-d61b2ad2786c';
    /** The runtimes the live store builds are on (keep in step with apps/mobile/store-builds.json). */
    private const LIVE_RUNTIMES = ['ios' => ['2.2.0', '2.2.2', '2.2.7'], 'android' => ['2.2.2', '2.2.7']];
    private const NOT_REPORTED = '(not reported)';

    /** ['rows' => [...], 'latest' => [platform => [runtime => [...]]], 'warnings' => [...]] or ['error' => ...]. */
    public static function report(): array
    {
        $cached = Cache::get('admin_app_reach_v1');
        if (is_array($cached)) return $cached;
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured (POSTHOG_PERSONAL_API_KEY, POSTHOG_PROJECT_ID).'];

        $nr = self::NOT_REPORTED;
        $hogql = "SELECT lower(toString(properties.\$os)) AS os,
                         toString(properties.\$app_version) AS version,
                         coalesce(toString(properties.app_build_number), toString(properties.\$app_build), '?') AS build,
                         coalesce(toString(properties.app_runtime), '{$nr}') AS runtime,
                         coalesce(toString(properties.app_update_id), '{$nr}') AS update_id,
                         max(toString(properties.app_update_created)) AS update_created,
                         uniq(person_id) AS users
                  FROM events
                  WHERE timestamp >= now() - INTERVAL 7 DAY AND properties.\$lib = 'posthog-react-native'
                    AND lower(toString(properties.\$os)) IN ('ios', 'android')
                  GROUP BY os, version, build, runtime, update_id
                  ORDER BY os, users DESC
                  LIMIT 200";
        [$code, $json, $raw] = AdminDashboard::posthogQuery($hogql, 'admin_app_reach');
        if ($code !== 200 || !is_array($json['results'] ?? null)) {
            error_log('[app-reach] posthog ' . $code . ' ' . mb_substr((string) $raw, 0, 200));
            return ['error' => 'PostHog answered ' . $code . ' (' . AdminDashboard::posthogDiagnostic() . ')'];
        }
        $rows = array_map(static fn(array $r): array => [
            'platform' => (string) $r[0], 'version' => (string) $r[1], 'build' => (string) $r[2], 'runtime' => (string) $r[3],
            'update' => (string) $r[4], 'updateCreated' => !empty($r[5]) ? (string) $r[5] : null, 'users' => (int) $r[6],
        ], $json['results']);

        // What Expo serves now, per platform and runtime: the live runtimes and every runtime a phone reported.
        $latest = [];
        foreach (self::LIVE_RUNTIMES as $p => $rts) {
            $all = array_unique(array_merge($rts, array_column(array_filter($rows, static fn($r) => $r['platform'] === $p && $r['runtime'] !== $nr), 'runtime')));
            foreach ($all as $rt) $latest[$p][$rt] = self::latest($p, $rt);
        }
        $out = ['rows' => $rows, 'latest' => $latest, 'warnings' => self::warnings($rows, $latest), 'at' => gmdate('Y-m-d H:i')];
        Cache::set('admin_app_reach_v1', $out, 600);
        return $out;
    }

    /** Is this row on the update Expo serves today to its runtime? */
    public static function onLatest(array $row, array $latest): bool
    {
        $l = $latest[$row['platform']][$row['runtime']] ?? null;
        return $l !== null && $l['id'] !== null && strcasecmp($l['id'], $row['update']) === 0;
    }

    /** @return string[] */
    public static function warnings(array $rows, array $latest): array
    {
        $w = [];
        foreach (['ios' => 'iOS', 'android' => 'Android'] as $p => $label) {
            $mine = array_filter($rows, static fn($r) => $r['platform'] === $p);
            $active = array_sum(array_column($mine, 'users'));
            $on = array_sum(array_column(array_filter($mine, static fn($r) => self::onLatest($r, $latest)), 'users'));
            if ($active > 0 && $on === 0) {
                $w[] = "{$label}: {$active} active users, none on the latest update of their runtime. Updates may not be reaching this platform's store build (check the runtime column and apps/mobile/store-builds.json).";
            }
            // A runtime that people are on, left behind by more than a day.
            $newest = null;
            foreach ($latest[$p] ?? [] as $l) if ($l['createdAt'] !== null && ($newest === null || $l['createdAt'] > $newest)) $newest = $l['createdAt'];
            foreach ($latest[$p] ?? [] as $rt => $l) {
                $users = array_sum(array_column(array_filter($mine, static fn($r) => $r['runtime'] === $rt), 'users'));
                if ($users > 0 && $newest !== null && ($l['createdAt'] === null || strtotime($newest) - strtotime($l['createdAt']) > 86400)) {
                    $w[] = "{$label} runtime {$rt}: {$users} users, its latest update is " . ($l['createdAt'] ? substr($l['createdAt'], 0, 16) : 'none')
                         . ', the platform\'s newest is ' . substr($newest, 0, 16) . '. Publish with scripts/publish-update.sh (all live runtimes).';
                }
            }
        }
        return $w;
    }

    /** What Expo serves to a phone on (platform, runtime) on the production channel: {id, createdAt, group, directive}. */
    public static function latest(string $platform, string $runtime): array
    {
        $none = ['id' => null, 'createdAt' => null, 'group' => null, 'directive' => null];
        $ch = curl_init('https://u.expo.dev/' . self::EXPO_PROJECT);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => [
            'expo-platform: ' . $platform, 'expo-runtime-version: ' . $runtime, 'expo-channel-name: production',
            'expo-protocol-version: 1', 'accept: multipart/mixed']]);
        $body = curl_exec($ch);
        curl_close($ch);
        if (!is_string($body)) return $none;
        if (preg_match('/name="manifest".*?\r?\n\r?\n(\{.*?\})\r?\n--/s', $body, $m)) {
            $j = json_decode($m[1], true);
            if (is_array($j)) return ['id' => $j['id'] ?? null, 'createdAt' => $j['createdAt'] ?? null, 'group' => $j['metadata']['updateGroup'] ?? null, 'directive' => null];
        }
        return ['directive' => preg_match('/"type":"(\w+)"/', $body, $d) ? $d[1] : 'no update'] + $none;
    }
}
