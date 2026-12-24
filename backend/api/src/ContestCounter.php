<?php

declare(strict_types=1);

/**
 * The players' goal counter (the trip unlocks at prize_threshold_players), tightened (owner, 2026-12-24). On top of
 * Contest::standings' rules (joined, not deleted / review / demo / fake / hidden from rankings / tester, allowed
 * country, not disqualified, enough approved photos), a player who meets the photo rule doesn't count when:
 *  - banned: an active ban on the account or its guest id;
 *  - test_signup: signed up as a test (user_signups utm_content test_e2e);
 *  - team: @hilads or @jaclette;
 *  - second_on_phone: another counted player has the same first install id (the same phone) and an older account,
 *    unless Admin chose "counts" for it (contest_counter_choices). Nobody is disqualified: they only don't count.
 * A confirmed email is not required. Admin › Seasons › Players' goal shows the pairs and the counter as it would be.
 */
final class ContestCounter
{
    public const TEAM_USERNAMES = ['hilads', 'jaclette'];

    /**
     * Why each player doesn't count (pure). $players: list of {id, username, installId, createdAt} who meet the photo
     * rule; $banned / $test: user ids; $choices: user id => true ("counts") / false ("doesn't count").
     * Returns user id => reason for those who don't count; the others count.
     */
    public static function reasons(array $players, array $banned, array $test, array $choices = []): array
    {
        $banned = array_flip(array_map('strval', $banned));
        $test = array_flip(array_map('strval', $test));
        $out = [];
        $left = [];
        foreach ($players as $p) {
            $id = (string) $p['id'];
            if (isset($banned[$id])) $out[$id] = 'banned';
            elseif (isset($test[$id])) $out[$id] = 'test_signup';
            elseif (in_array(strtolower((string) ($p['username'] ?? '')), self::TEAM_USERNAMES, true)) $out[$id] = 'team';
            else $left[] = $p;
        }
        foreach (self::pairs($left) as $pair) {
            foreach ($pair['others'] as $other) {
                if (($choices[$other] ?? false) !== true) $out[$other] = 'second_on_phone';
            }
        }
        return $out;
    }

    /**
     * Players sharing a phone (pure): per first install id with two or more players, the oldest account first and
     * the others in account order. list of {installId, first, others: list of ids}.
     */
    public static function pairs(array $players): array
    {
        $byPhone = [];
        foreach ($players as $p) {
            $k = trim((string) ($p['installId'] ?? ''));
            if ($k !== '') $byPhone[$k][] = $p;
        }
        $out = [];
        foreach ($byPhone as $k => $list) {
            if (count($list) < 2) continue;
            usort($list, static fn(array $a, array $b): int => [(int) $a['createdAt'], (string) $a['id']] <=> [(int) $b['createdAt'], (string) $b['id']]);
            $out[] = ['installId' => (string) $k, 'first' => (string) $list[0]['id'],
                      'others' => array_map(static fn(array $p): string => (string) $p['id'], array_slice($list, 1))];
        }
        return $out;
    }

    /** The data reasons() needs for these user ids: {players, banned, test, choices}. */
    public static function load(int $seasonId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('strval', $userIds)));
        if (!$userIds) return ['players' => [], 'banned' => [], 'test' => [], 'choices' => []];
        $pdo = Database::pdo();
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $st = $pdo->prepare("SELECT id, username, first_install_id AS install_id, created_at, guest_id FROM users WHERE id IN ($in)");
        $st->execute($userIds);
        $players = [];
        $guests = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $players[] = ['id' => (string) $u['id'], 'username' => $u['username'], 'installId' => $u['install_id'], 'createdAt' => (int) $u['created_at']];
            if (!empty($u['guest_id'])) $guests[(string) $u['guest_id']] = (string) $u['id'];
        }
        $banned = [];
        $b = $pdo->prepare("SELECT user_id, guest_id FROM bans WHERE (expires_at IS NULL OR expires_at > now())
                            AND (user_id IN ($in)" . ($guests ? ' OR guest_id IN (' . implode(',', array_fill(0, count($guests), '?')) . ')' : '') . ')');
        $b->execute(array_merge($userIds, array_keys($guests)));
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['user_id'])) $banned[] = (string) $r['user_id'];
            if (!empty($r['guest_id']) && isset($guests[(string) $r['guest_id']])) $banned[] = $guests[(string) $r['guest_id']];
        }
        $t = $pdo->prepare("SELECT user_id FROM user_signups WHERE user_id IN ($in) AND utm->>'utm_content' = 'test_e2e'");
        $t->execute($userIds);
        return ['players' => $players, 'banned' => array_values(array_unique($banned)),
                'test' => array_map('strval', $t->fetchAll(PDO::FETCH_COLUMN)), 'choices' => self::choices($seasonId)];
    }

    /** Admin's "counts / doesn't count" for second accounts on a phone: user id => bool. */
    public static function choices(int $seasonId): array
    {
        try {
            $st = Database::pdo()->prepare("SELECT user_id, counts FROM contest_counter_choices WHERE season_id = ?");
            $st->execute([$seasonId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['user_id']] = DailyProofRepository::bool($r['counts']);
            return $out;
        } catch (\Throwable) {
            return [];   // before migrate: nobody chosen, every second account doesn't count
        }
    }

    public static function setChoice(int $seasonId, string $userId, bool $counts, string $by): void
    {
        Database::pdo()->prepare("
            INSERT INTO contest_counter_choices (season_id, user_id, counts, decided_by, decided_at) VALUES (?, ?, ?, ?, now())
            ON CONFLICT (season_id, user_id) DO UPDATE SET counts = EXCLUDED.counts, decided_by = EXCLUDED.decided_by, decided_at = now()
        ")->execute([$seasonId, $userId, $counts ? 'true' : 'false', $by]);
        Contest::forget($seasonId);
    }

    /**
     * The counter as it would be today had the season started on $from (Admin's projection): every account the
     * standings would take as a participant (not deleted / review / demo / fake / hidden / tester; country = the
     * sign-up country, outside the season's excluded ones), its approved photos on challenges from $from to today,
     * then the exclusions above. {from, to, threshold, goal, counted, short, excluded: reason => n, pairs, players}.
     */
    public static function projection(array $season, string $from): array
    {
        $to = DailyClock::currentDate();
        $threshold = max(1, (int) $season['prize_threshold_photos']);
        $excludedCountries = array_map('strtoupper', (array) ($season['excluded_countries'] ?? []));
        $st = Database::pdo()->prepare("
            SELECT u.id, coalesce(s.country, '') AS country,
                   (SELECT count(*) FROM daily_proofs dp JOIN daily_challenges dc ON dc.id = dp.challenge_id
                     WHERE dp.user_id = u.id AND dc.challenge_date BETWEEN ?::date AND ?::date
                       AND dp.moderation_status = 'approved' AND NOT dp.is_demo AND NOT dp.is_seed AND NOT dp.is_suggestion) AS photos
            FROM users u LEFT JOIN user_signups s ON s.user_id = u.id
            WHERE u.deleted_at IS NULL AND NOT (u.is_review OR u.is_demo OR u.is_fake OR u.hidden_from_rankings)
              AND NOT EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = u.id)
        ");
        $st->execute([$from, $to]);
        $met = [];
        $short = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['country'] !== '' && in_array(strtoupper($r['country']), $excludedCountries, true)) continue;
            $n = (int) $r['photos'];
            if ($n >= $threshold) $met[] = (string) $r['id'];
            elseif ($n === $threshold - 1) $short++;
        }
        $data = self::load((int) $season['id'], $met);
        $reasons = self::reasons($data['players'], $data['banned'], $data['test'], $data['choices']);
        $excluded = array_count_values($reasons);
        // The phone pairs among players who would count but for the phone rule, with Admin's choices.
        $onPhone = array_values(array_filter($data['players'], static fn(array $p): bool => ($reasons[$p['id']] ?? 'second_on_phone') === 'second_on_phone'));
        $pairs = self::pairs($onPhone);
        $ids = [];
        foreach ($pairs as $pp) $ids = array_merge($ids, [$pp['first']], $pp['others']);
        $names = self::names($ids);
        return ['from' => $from, 'to' => $to, 'threshold' => $threshold, 'goal' => $season['prize_threshold_players'] ?? null,
                'met' => count($met), 'counted' => count($met) - count($reasons), 'short' => $short, 'excluded' => $excluded,
                'pairs' => $pairs, 'choices' => $data['choices'], 'names' => $names];
    }

    /** Usernames for Admin: id => @username (or the id). */
    private static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if (!$ids) return [];
        $st = Database::pdo()->prepare('SELECT id, username FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['id']] = $r['username'] ? '@' . $r['username'] : (string) $r['id'];
        return $out;
    }
}
