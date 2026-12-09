<?php

declare(strict_types=1);

/**
 * Season lifecycle in the back office (2026-12-01): duplicate, archive, delete, and the dates guard.
 *
 * - Duplicate: a new draft with the content (photos, itinerary, founder word, prize texts, fallback, tab, souvenirs)
 *   and the rules in every locale, the same settings and dates to change; nothing of the players (participants,
 *   testers, head-start, invalidations, frozen results). Points are never stored per season (score_events).
 * - The storage files (contest/<hex>.<ext>) are shared between a season and its copies, never copied: a file is
 *   deleted only when no other season still uses it.
 * - Archive: an ended season hidden from the apps (Contest::visibleFor only shows running or recently ended ones),
 *   kept whole in the back office. Unarchive puts it back to ended.
 * - Delete: only a season nobody played (no participants, no frozen results), after a plan that lists what goes.
 */
final class ContestSeasons
{
    /** Copies a season's content onto another (never its players, testers, head-start or scores). */
    public static function copyContent(int $dst, int $src): string
    {
        if ($dst === $src) throw new InvalidArgumentException('Pick another season to copy from.');
        $from = Contest::season($src) ?? throw new InvalidArgumentException('Unknown season to copy from.');
        Database::pdo()->prepare("UPDATE contest_seasons d SET photos = s.photos, itinerary = s.itinerary, founder = s.founder,
                              prize_i18n = s.prize_i18n, souvenir = s.souvenir, fallback_prize_i18n = s.fallback_prize_i18n, tab = s.tab, updated_at = now()
                       FROM contest_seasons s WHERE d.id = ? AND s.id = ?")->execute([$dst, $src]);
        Contest::log($dst, 'copy_content', null, ['from' => $src]);
        Contest::forget($dst);
        return (string) $from['name'];
    }

    /** The rules in every locale, replacing the destination's (a new season's placeholder). Never marked final. */
    public static function copyRules(int $dst, int $src): void
    {
        $pdo = Database::pdo();
        $pdo->prepare("DELETE FROM contest_rules WHERE season_id = ?")->execute([$dst]);
        $pdo->prepare("INSERT INTO contest_rules (season_id, locale, body, is_final) SELECT ?, locale, body, false FROM contest_rules WHERE season_id = ?")
            ->execute([$dst, $src]);
    }

    /** A new draft copy of the season; returns its id. */
    public static function duplicate(int $id): int
    {
        $season = Contest::season($id) ?? throw new InvalidArgumentException('Unknown season.');
        $pdo = Database::pdo();
        $cols = ['start_date', 'end_date', 'final_week_start', 'headstart_top_n', 'prize_threshold_photos', 'prize_threshold_players', 'seats_show_from', 'count_show_from', 'final_week_min_photos', 'is_test',
                 'headstart_per_rank', 'final_week_strict_votes', 'excluded_countries'];
        $st = $pdo->prepare("INSERT INTO contest_seasons (name, " . implode(', ', $cols) . ") SELECT ?, " . implode(', ', $cols) . " FROM contest_seasons WHERE id = ? RETURNING id");
        $st->execute([mb_substr($season['name'] . ' (copy)', 0, 120), $id]);
        $new = (int) $st->fetchColumn();
        self::copyContent($new, $id);
        self::copyRules($new, $id);
        Contest::log($new, 'create', null, ['duplicate_of' => $id]);
        return $new;
    }

    /** Ended → archived (hidden from the apps), or back. */
    public static function archive(int $id, bool $on = true): void
    {
        $season = Contest::season($id) ?? throw new InvalidArgumentException('Unknown season.');
        if ($on && $season['status'] !== 'ended') throw new InvalidArgumentException('Only an ended season can be archived.');
        if (!$on && $season['status'] !== 'archived') throw new InvalidArgumentException('This season is not archived.');
        Database::pdo()->prepare("UPDATE contest_seasons SET status = ?, updated_at = now() WHERE id = ?")->execute([$on ? 'archived' : 'ended', $id]);
        Contest::log($id, $on ? 'archive' : 'unarchive');
        Contest::forget($id);
    }

    /** The storage files a season shows (its photos, day photos, founder photo): contest/<hex>.<ext> keys. */
    public static function files(int $id): array
    {
        $st = Database::pdo()->prepare("SELECT coalesce(photos::text, '') || coalesce(itinerary::text, '') || coalesce(founder::text, '') FROM contest_seasons WHERE id = ?");
        $st->execute([$id]);
        preg_match_all('#contest/[a-f0-9]{16,64}\.(?:jpe?g|png|webp)#i', (string) $st->fetchColumn(), $m);
        return array_values(array_unique($m[0]));
    }

    /**
     * What deleting this season would remove, and whether it may be deleted at all: never a season with players or
     * frozen results (archive it instead), never a running one. 'files' are the ones no other season uses (deleted
     * too); 'sharedFiles' stay.
     */
    public static function deletionPlan(int $id): array
    {
        $season = Contest::season($id) ?? throw new InvalidArgumentException('Unknown season.');
        $pdo = Database::pdo();
        $count = static function (string $table) use ($pdo, $id): int {
            try {
                $st = $pdo->prepare("SELECT count(*) FROM {$table} WHERE season_id = ?");
                $st->execute([$id]);
                return (int) $st->fetchColumn();
            } catch (\Throwable) {
                return 0;
            }
        };
        $counts = [];
        foreach (['contest_participants' => 'players', 'contest_final_standings' => 'frozen results', 'contest_rules' => 'rules (languages)',
                  'contest_testers' => 'testers', 'contest_interest' => 'Notify me (accounts)', 'contest_interest_guest' => 'Notify me (guests)',
                  'contest_headstart' => 'head-start rows', 'contest_invalidations' => 'invalidations'] as $t => $label) {
            $counts[$label] = $count($t);
        }
        $why = null;
        if ($season['status'] === 'running') $why = 'A running season can’t be deleted: end it first.';
        elseif ($counts['players'] > 0 || $counts['frozen results'] > 0) $why = 'People played this season: archive it instead (it stays in the back office, hidden from the apps).';
        $files = self::files($id);
        $own = [];
        $shared = 0;
        foreach ($files as $f) {
            $st = $pdo->prepare("SELECT count(*) FROM contest_seasons WHERE id <> ? AND (coalesce(photos::text, '') || coalesce(itinerary::text, '') || coalesce(founder::text, '')) LIKE ?");
            $st->execute([$id, '%' . $f . '%']);
            if ((int) $st->fetchColumn() > 0) $shared++; else $own[] = $f;
        }
        return ['season' => $season, 'allowed' => $why === null, 'why' => $why, 'counts' => $counts, 'files' => $own, 'sharedFiles' => $shared];
    }

    /** Deletes a season nobody played, with its own files (never one another season uses). The admin log keeps its history. */
    public static function delete(int $id): void
    {
        $plan = self::deletionPlan($id);
        if (!$plan['allowed']) throw new InvalidArgumentException((string) $plan['why']);
        Contest::log($id, 'delete', null, ['name' => $plan['season']['name'], 'counts' => $plan['counts'], 'files' => count($plan['files'])]);
        Database::pdo()->prepare("DELETE FROM contest_seasons WHERE id = ?")->execute([$id]);   // children cascade, the log keeps its rows
        foreach ($plan['files'] as $f) R2Uploader::delete($f);
        Contest::forget($id);
    }

    /**
     * Another real season (not a test, not a draft, not archived) whose dates overlap these: its name, or null. Two
     * seasons on the same days would count the same points (they come from the shared score events, by date).
     */
    public static function overlapping(?int $id, string $start, string $end, bool $isTest): ?string
    {
        if ($isTest) return null;
        $st = Database::pdo()->prepare("
            SELECT name FROM contest_seasons
            WHERE id <> ? AND NOT is_test AND status IN ('running', 'ended') AND start_date <= ?::date AND end_date >= ?::date
            ORDER BY start_date LIMIT 1
        ");
        $st->execute([$id ?? 0, $end, $start]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string) $n;
    }
}
