<?php

declare(strict_types=1);

/**
 * Data retention (DB audit 2026-11-30, rules decided by the owner):
 * - presence: rows not seen for 1 day (nothing reads presence beyond its 5-minute TTL);
 * - notifications hidden from the bell (dm_message, event_message, channel_message, challenge_message):
 *   older than 7 days (nothing reads them: every read excludes them or targets other types, they carry
 *   no dedupe key, push cooldowns read push_delivery_log);
 * - every other notification: older than 90 days (a whole 8-week season plus its results), except
 *   unread challenge_group_result_* (a reveal still waiting: GET /me/challenge-reveals).
 * report() counts what would go (per table and type, oldest and newest); apply() deletes in batches.
 */
final class Retention
{
    public const HIDDEN_TYPES = ['dm_message', 'event_message', 'channel_message', 'challenge_message'];
    public const PRESENCE_DAYS = 1;
    public const HIDDEN_DAYS = 7;
    public const VISIBLE_DAYS = 90;

    /** The rows that go: [label, table, key columns, WHERE]. */
    public static function rules(): array
    {
        $hidden = "'" . implode("','", self::HIDDEN_TYPES) . "'";
        return [
            ['presence > ' . self::PRESENCE_DAYS . ' day', 'presence', 'session_id, channel_id',
             "last_seen_at < now() - interval '" . self::PRESENCE_DAYS . " days'"],
            ['notifications hidden from the bell > ' . self::HIDDEN_DAYS . ' days', 'notifications', 'id',
             "type IN ({$hidden}) AND created_at < now() - interval '" . self::HIDDEN_DAYS . " days'"],
            ['notifications > ' . self::VISIBLE_DAYS . ' days', 'notifications', 'id',
             "type NOT IN ({$hidden}) AND created_at < now() - interval '" . self::VISIBLE_DAYS . " days'"
             . " AND NOT (type IN ('challenge_group_result_photo', 'challenge_group_result_meet') AND NOT is_read)"],
            // Profile visitors (2026-12-20): a visit is kept 30 days.
            ['profile visits > ' . ProfileViews::DAYS . ' days', 'profile_views', 'viewer_id, target_id',
             "viewed_at < now() - interval '" . ProfileViews::DAYS . " days'"],
            // Rate limit buckets whose window ended (the longest window is a day); counted again from 1 if they come back.
            ['rate limit buckets > 1 day', 'rate_limit_buckets', 'bucket_key', "window_start < now() - interval '1 day'"],
        ];
    }

    /** What would go, per rule and type: [rule, type, rows, oldest, newest]. Reads only. */
    public static function report(): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach (self::rules() as [$label, $table, , $where]) {
            $time = $table === 'presence' ? 'last_seen_at' : ($table === 'rate_limit_buckets' ? 'window_start' : 'created_at');
            $type = $table === 'notifications' ? 'type' : "'-'";
            foreach ($pdo->query("SELECT {$type} AS type, count(*) AS n, min({$time})::text AS oldest, max({$time})::text AS newest
                                  FROM {$table} WHERE {$where} GROUP BY 1 ORDER BY 2 DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = ['rule' => $label, 'type' => $r['type'], 'rows' => (int) $r['n'], 'oldest' => $r['oldest'], 'newest' => $r['newest']];
            }
        }
        return $out;
    }

    /** The nightly run starts at the first cron call from this UTC hour on (after the 02:00 drop). */
    public const DAILY_FROM_HOUR_UTC = 3;

    /**
     * Once a day (GET /internal/run-cron, called every few minutes from outside): the first call from
     * DAILY_FROM_HOUR_UTC claims today's row in job_runs (one run per day, whatever the number of servers
     * or overlapping calls), deletes at most 50 batches per rule (the rest the next night) and records the
     * result there. Null when it is not time yet or today's run is already claimed.
     */
    public static function daily(?DateTimeImmutable $now = null): ?array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ((int) $now->format('G') < self::DAILY_FROM_HOUR_UTC) return null;
        $pdo  = Database::pdo();
        $day  = $now->format('Y-m-d');
        $stmt = $pdo->prepare("INSERT INTO job_runs (job, day) VALUES ('retention', ?) ON CONFLICT DO NOTHING RETURNING job");
        $stmt->execute([$day]);
        if ($stmt->fetchColumn() === false) return null;
        try {
            $done = self::apply(1000, 50);
            // The privacy policy's own retention (raw IPs, deleted accounts), once the owner turned it on.
            if (class_exists('PrivacyRetention') && PrivacyRetention::enabled()) {
                $done['privacy'] = PrivacyRetention::run();
            }
            $pdo->prepare("UPDATE job_runs SET finished_at = now(), result = ?::jsonb WHERE job = 'retention' AND day = ?")
                ->execute([json_encode($done), $day]);
            return $done;
        } catch (\Throwable $e) {
            $pdo->prepare("UPDATE job_runs SET finished_at = now(), result = ?::jsonb WHERE job = 'retention' AND day = ?")
                ->execute([json_encode(['error' => $e->getMessage()]), $day]);
            throw $e;
        }
    }

    /**
     * Delete in batches of $batch rows (one short statement each, a pause between), at most $maxBatches per
     * rule. Returns rows deleted per rule. $log receives one line per batch.
     */
    public static function apply(int $batch = 1000, int $maxBatches = 1000, ?callable $log = null, int $pauseMs = 200): array
    {
        $pdo  = Database::pdo();
        $done = [];
        foreach (self::rules() as [$label, $table, $key, $where]) {
            $done[$label] = 0;
            for ($i = 0; $i < $maxBatches; $i++) {
                $n = $pdo->exec("DELETE FROM {$table} WHERE ({$key}) IN (SELECT {$key} FROM {$table} WHERE {$where} LIMIT " . (int) $batch . ")");
                $done[$label] += (int) $n;
                if ($log !== null) $log(sprintf('%s: batch %d, %d rows (total %d)', $label, $i + 1, $n, $done[$label]));
                if ($n < $batch) break;
                if ($pauseMs > 0) usleep($pauseMs * 1000);
            }
        }
        return $done;
    }
}
