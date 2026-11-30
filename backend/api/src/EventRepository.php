<?php

declare(strict_types=1);

class EventRepository
{
    private const COOLDOWN   = 300; // 5 min between creations per guest per channel
    private const MAX_HILADS = 6;
    private const MAX_PUBLIC = 10;

    // ── Shared SELECT columns ─────────────────────────────────────────────────

    // Full SELECT with channels JOIN - used for user/admin queries that need c.status.
    private const SELECT = "
        SELECT
            c.id,
            COALESCE(ce.city_id, c.parent_id)           AS parent_id,
            ce.source_type                              AS source,
            ce.external_id,
            ce.guest_id,
            ce.created_by,
            ce.host_nickname,
            ce.title,
            ce.event_type                               AS type,
            ce.venue,
            ce.location,
            ce.location                                 AS location_hint,
            ce.venue_lat,
            ce.venue_lng,
            ce.image_url,
            ce.external_url,
            ce.series_id,
            es.recurrence_type,
            es.weekdays                                 AS series_weekdays,
            es.interval_days,
            es.source                                   AS series_source,
            es.source_key                               AS series_source_key,
            es.start_time                               AS series_start_time,
            es.end_time                                 AS series_end_time,
            es.timezone                                 AS series_timezone,
            es.starts_on::TEXT                          AS series_starts_on,
            es.ends_on::TEXT                            AS series_ends_on,
            c.status                                    AS channel_status,
            EXTRACT(EPOCH FROM ce.starts_at)::INTEGER   AS starts_at,
            EXTRACT(EPOCH FROM ce.expires_at)::BIGINT   AS expires_at,
            EXTRACT(EPOCH FROM c.created_at)::INTEGER   AS created_at
        FROM channel_events ce
        JOIN channels c ON c.id = ce.channel_id
        LEFT JOIN event_series es ON es.id = ce.series_id
    ";

    // City-optimised SELECT - no channels JOIN.
    // Uses denormalized ce.channel_id (event ID), ce.city_id (parent), ce.created_at.
    // Safe for city-scoped queries where expires_at > now() already excludes deleted events.
    private const SELECT_CITY = "
        SELECT
            ce.channel_id                               AS id,
            ce.city_id                                  AS parent_id,
            ce.source_type                              AS source,
            ce.external_id,
            ce.guest_id,
            ce.created_by,
            ce.host_nickname,
            ce.title,
            ce.event_type                               AS type,
            ce.venue,
            ce.location,
            ce.location                                 AS location_hint,
            ce.venue_lat,
            ce.venue_lng,
            ce.image_url,
            ce.external_url,
            ce.series_id,
            es.recurrence_type,
            es.weekdays                                 AS series_weekdays,
            es.interval_days,
            es.source                                   AS series_source,
            es.source_key                               AS series_source_key,
            es.start_time                               AS series_start_time,
            es.end_time                                 AS series_end_time,
            es.timezone                                 AS series_timezone,
            es.starts_on::TEXT                          AS series_starts_on,
            es.ends_on::TEXT                            AS series_ends_on,
            EXTRACT(EPOCH FROM ce.starts_at)::INTEGER   AS starts_at,
            EXTRACT(EPOCH FROM ce.expires_at)::BIGINT   AS expires_at,
            EXTRACT(EPOCH FROM ce.created_at)::INTEGER  AS created_at
        FROM channel_events ce
        LEFT JOIN event_series es ON es.id = ce.series_id
    ";

    // ── Build a human-readable recurrence label ───────────────────────────────

    private static function recurrenceLabel(string $type, ?string $weekdaysJson, ?int $intervalDays): string
    {
        $dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        switch ($type) {
            case 'daily':
                return 'Every day';
            case 'weekly':
                $days = json_decode($weekdaysJson ?? '[]', true) ?: [];
                sort($days);
                if (count($days) === 0) return 'Weekly';
                if (count($days) === 7) return 'Every day';
                return implode(' · ', array_map(fn($d) => $dayNames[$d] ?? '?', $days));
            case 'every_n_days':
                return 'Every ' . ($intervalDays ?? 1) . ' days';
            default:
                return '';
        }
    }

    // ── Format a DB row into the legacy event array shape ─────────────────────

    private static function format(array $row): array
    {
        $recurrenceLabel = null;
        if (!empty($row['recurrence_type'])) {
            $recurrenceLabel = self::recurrenceLabel(
                $row['recurrence_type'],
                $row['series_weekdays'] ?? null,
                isset($row['interval_days']) ? (int) $row['interval_days'] : null,
            );
        }

        return [
            'id'               => $row['id'],
            'channel_id'       => $row['parent_id']
                                    ? (int) substr($row['parent_id'], 5) // 'city_N' → N
                                    : null,
            'source'           => $row['source'],
            'external_id'      => $row['external_id'],
            'guest_id'         => $row['guest_id'],
            'created_by'       => $row['created_by'],
            'host_nickname'    => $row['host_nickname'] ?? null,
            'title'            => $row['title'],
            'type'             => $row['type'],
            'location_hint'    => $row['location_hint'],
            'venue'            => $row['venue'],
            'location'         => $row['location'],
            'venue_lat'        => isset($row['venue_lat']) ? (float) $row['venue_lat'] : null,
            'venue_lng'        => isset($row['venue_lng']) ? (float) $row['venue_lng'] : null,
            'image_url'        => $row['image_url'],
            'external_url'     => $row['external_url'],
            'series_id'        => $row['series_id'],
            'recurrence_label' => $recurrenceLabel,
            // Structured recurrence so clients can render a LOCALIZED label
            // (recurrence_label above is English-only, kept for back-compat).
            'recurrence_type'     => $row['recurrence_type'] ?? null,
            'recurrence_weekdays' => !empty($row['series_weekdays']) ? (json_decode($row['series_weekdays'], true) ?: []) : [],
            'recurrence_interval' => isset($row['interval_days']) ? (int) $row['interval_days'] : null,
            // Past = the event's end time has passed. The detail endpoint uses
            // this to render the "Past event" view (badge, disabled RSVP). Note
            // soft-deleted events also have expires_at in the past, but the
            // route distinguishes them via event_status before reaching here.
            // Recurring events (series_id) are never "past" - they recur, so the
            // detail screen must keep chat + RSVP active even when the canonical
            // anchor's expires_at is behind us. Only one-off events go past.
            'is_past'          => empty($row['series_id'])
                                    && isset($row['expires_at']) && (int) $row['expires_at'] < time(),
            // 'scheduled' | 'deleted'. SELECT_CITY has no channels join → no
            // channel_status column → default 'scheduled' (those are listing
            // queries that never surface deleted rows anyway).
            'event_status'     => (($row['channel_status'] ?? 'active') === 'deleted')
                                    ? 'deleted' : 'scheduled',
            // True when this event is actually an occurrence of a seeded venue
            // (coffee shop / bar). The prerender uses this to 301 occurrence
            // URLs to the canonical /venue/<slug>-<series_id> page.
            'is_venue'         => isset($row['series_source'], $row['series_source_key'])
                && $row['series_source'] === 'import'
                && (str_starts_with((string) $row['series_source_key'], 'places:v1:')
                 || str_starts_with((string) $row['series_source_key'], 'static:v1:')),
            'starts_at'        => (int) $row['starts_at'],
            'ends_at'          => (int) $row['expires_at'], // user-visible end time
            'expires_at'       => (int) $row['expires_at'],
            'created_at'       => (int) $row['created_at'],
        ];
    }

    // ── Canonical recurring-event synthesis helpers ───────────────────────────
    //
    // A recurring (hilads) series has ONE canonical channel_events row
    // (occurrence_date IS NULL). The dated instances shown in feeds/calendar are
    // synthesized here from the series rule (no stored occurrence rows). The
    // SELECT/SELECT_CITY constants expose the series fields under series_* aliases.

    /** Series-shaped array (for the EventSeriesRepository synthesis helpers). */
    private static function seriesFromRow(array $row): array
    {
        return [
            'recurrence_type' => $row['recurrence_type'] ?? null,
            'weekdays'        => $row['series_weekdays'] ?? null,
            'interval_days'   => $row['interval_days'] ?? null,
            'starts_on'       => $row['series_starts_on'] ?? null,
            'ends_on'         => $row['series_ends_on'] ?? null,
            'start_time'      => $row['series_start_time'] ?? null,
            'end_time'        => $row['series_end_time'] ?? null,
            'timezone'        => $row['series_timezone'] ?? null,
        ];
    }

    /** True when a row is a canonical recurring event with enough data to synthesize. */
    private static function isCanonicalRecurring(array $row): bool
    {
        return !empty($row['series_id'])
            && !empty($row['recurrence_type'])
            && !empty($row['series_start_time'])
            && !empty($row['series_timezone']);
    }

    /** Format a canonical row as its occurrence on $date (overwrites times). */
    private static function formatForDate(array $row, string $date): array
    {
        $ev     = self::format($row);
        $t      = EventSeriesRepository::computeOccurrenceTimes(self::seriesFromRow($row), $date);
        $ev['starts_at']       = $t['starts_at'];
        $ev['ends_at']         = $t['ends_at'];
        $ev['expires_at']      = $t['ends_at'];
        $ev['is_past']         = $t['ends_at'] < time();
        $ev['occurrence_date'] = $date;
        return $ev;
    }

    /** Format a single event for detail/profile reads. Canonical recurring rows
     *  show their NEXT occurrence (+ next_occurrence_date); ended series fall back
     *  to the stored row (is_past via expires_at). One-offs format normally. */
    private static function formatSingle(array $row): array
    {
        if (!self::isCanonicalRecurring($row)) {
            return self::format($row);
        }
        $series = self::seriesFromRow($row);
        $today  = (new DateTime('now', new DateTimeZone($series['timezone'])))->format('Y-m-d');
        $next   = EventSeriesRepository::nextOccurrenceDate($series, $today);
        if ($next !== null) {
            $ev = self::formatForDate($row, $next);
            $ev['next_occurrence_date'] = $next;
            return $ev;
        }
        $ev = self::format($row); // series ended - keep stored times; is_past from expires_at
        $ev['next_occurrence_date'] = null;
        return $ev;
    }

    // ── Public reads ──────────────────────────────────────────────────────────

    /**
     * @param ?string $participantKey  sessionId (web UUID) or guestId (32-char hex).
     *                                 When provided, each event includes participant_count
     *                                 and is_participating via a single batch query.
     */
    public static function getByChannel(int $channelId, ?string $participantKey = null, ?array $city = null): array
    {
        if ($city === null) {
            $city = CityRepository::findById($channelId);
        }
        $timezone = $city['timezone'] ?? 'UTC';
        $tz = new DateTimeZone($timezone);
        $today = (new DateTime('now', $tz))->format('Y-m-d');
        $now = time();

        // One-off + canonical recurring rows only (occurrence_date IS NULL).
        // Recurring events are a single canonical row; today's occurrence is
        // synthesized below from the series rule - no materialization needed.
        // Canonical rows (series_id IS NOT NULL) skip the expires_at filter -
        // their stored expires_at is the first occurrence's anchor, not the
        // series end. See getAllByChannel for the bug this mirrors.
        $stmt = Database::pdo()->prepare(self::SELECT_CITY . "
            WHERE ce.city_id        = :city_id
              AND ce.source_type    = 'hilads'
              AND ce.occurrence_date IS NULL
              AND (ce.series_id IS NOT NULL OR ce.expires_at > now())
              AND NOT EXISTS (SELECT 1 FROM channels dc WHERE dc.id = ce.channel_id AND dc.status = 'deleted')
            ORDER BY ce.starts_at ASC
        ");
        $stmt->execute(['city_id' => 'city_' . $channelId]);

        // Two buckets: user-created events always show; imported/seeded venue series fill
        // remaining slots. Without this split, 6+ seeded venues consume all MAX_HILADS
        // slots and user-created one-shot events get silently dropped.
        // Distinction: imported series occurrences have guest_id = NULL (no creator).
        $userEvents     = []; // one-shot + user-created series (guest_id IS NOT NULL)
        $importedEvents = []; // seeded/imported venue series occurrences (guest_id IS NULL)
        $seenKeys = [];

        foreach ($stmt->fetchAll() as $row) {
            if (self::isCanonicalRecurring($row)) {
                // Recurring: only show if today is the series' next-or-current
                // occurrence. nextOccurrenceDate clamps by starts_on / ends_on,
                // so a series whose starts_on is in the future is correctly
                // hidden until that date - and a series whose ends_on has
                // passed disappears. matchesRecurrence alone doesn't fence the
                // window (every "daily" series would match every day).
                $next = EventSeriesRepository::nextOccurrenceDate(self::seriesFromRow($row), $today);
                if ($next !== $today) continue;
                $event = self::formatForDate($row, $today);
            } else {
                $event = self::format($row);
            }

            $startDate = (new DateTime('@' . $event['starts_at']))->setTimezone($tz)->format('Y-m-d');
            $endDate   = (new DateTime('@' . $event['expires_at']))->setTimezone($tz)->format('Y-m-d');

            // Now feed shows ONLY today's events (or live-now). Future events
            // are hidden here and surface in the upcoming-events screen instead
            // - that's why this is === today, not >= today. The ongoing branch
            // catches events that started yesterday and end today (rare, but
            // valid: an all-night gig).
            $isVisible = $startDate === $today
                || ($event['starts_at'] <= $now && $event['expires_at'] > $now);

            if (!$isVisible) {
                continue;
            }

            $dedupeKey = $event['series_id'] ?: $event['id'];
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }
            $seenKeys[$dedupeKey] = true;

            if ($event['guest_id'] !== null) {
                $userEvents[] = $event;
            } else {
                $importedEvents[] = $event;
            }
        }

        // Ongoing events first, then by start time - applied to each bucket independently
        // so user events always sort ahead of imported venue events in the final list.
        $sortFn = function (array $a, array $b) use ($now): int {
            $aOngoing = $a['starts_at'] <= $now && $a['expires_at'] > $now ? 1 : 0;
            $bOngoing = $b['starts_at'] <= $now && $b['expires_at'] > $now ? 1 : 0;
            if ($aOngoing !== $bOngoing) return $bOngoing - $aOngoing;
            return $a['starts_at'] <=> $b['starts_at'];
        };
        usort($userEvents,     $sortFn);
        usort($importedEvents, $sortFn);

        $remainingSlots = max(0, self::MAX_HILADS - count($userEvents));
        $events = array_merge($userEvents, array_slice($importedEvents, 0, $remainingSlots));

        // Batch-fetch participant counts - 1 query regardless of event count.
        // Avoids the N+1 pattern where the frontend called /participants per event.
        if (!empty($events)) {
            $ids          = array_column($events, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $countStmt = Database::pdo()->prepare("
                SELECT channel_id, COUNT(DISTINCT COALESCE(user_id, guest_id)) AS cnt
                FROM event_participants
                WHERE channel_id IN ($placeholders)
                  AND (user_id IS NOT NULL OR trim(nickname) <> '')
                GROUP BY channel_id
            ");
            $countStmt->execute($ids);
            $counts = array_column($countStmt->fetchAll(\PDO::FETCH_ASSOC), 'cnt', 'channel_id');

            $previews = ParticipantRepository::getPreviewBatch($ids);

            $isIn = [];
            if ($participantKey !== null) {
                $isInStmt = Database::pdo()->prepare("
                    SELECT channel_id FROM event_participants
                    WHERE channel_id IN ($placeholders) AND guest_id = ?
                ");
                $isInStmt->execute(array_merge($ids, [$participantKey]));
                $isIn = array_fill_keys($isInStmt->fetchAll(\PDO::FETCH_COLUMN), true);
            }

            foreach ($events as &$event) {
                $event['participant_count']   = (int) ($counts[$event['id']] ?? 0);
                $event['participants_preview'] = $previews[$event['id']] ?? [];
                $event['is_participating']    = $participantKey !== null
                    ? isset($isIn[$event['id']])
                    : null;
            }
            unset($event);
        }

        return $events;
    }

    /**
     * Returns all Hilads + public events starting in the next $days days.
     * Generates missing occurrences on-demand so days 2-7 always exist.
     * No MAX_HILADS cap - this is a browse screen, not the city hotlist.
     */
    /**
     * Upcoming events for a city.
     * Default mode (no $fromYmd/$toYmd): the next $days days starting from now.
     * Range mode (both supplied): events whose starts_at falls in [from, to+1)
     * in the city's timezone - used by the calendar-strip on the upcoming
     * screen to fetch a specific day or a small window.
     */
    public static function getUpcoming(int $channelId, int $days = 7, ?string $fromYmd = null, ?string $toYmd = null): array
    {
        $city     = CityRepository::findById($channelId);
        $timezone = $city['timezone'] ?? 'UTC';
        $tz       = new DateTimeZone($timezone);
        $cityId   = 'city_' . $channelId;
        $now      = time();

        if ($fromYmd !== null && $toYmd !== null) {
            // Range mode (calendar strip): explicit [from, to] window.
            $winFrom = $fromYmd;
            $winTo   = $toYmd;
            $fromTs  = (new DateTime($fromYmd . ' 00:00:00', $tz))->getTimestamp();
            $toTs    = (new DateTime($toYmd   . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp();
        } else {
            // Default mode: now .. now + $days.
            $winFrom = (new DateTime('now', $tz))->format('Y-m-d');
            $winTo   = (new DateTime('now', $tz))->modify("+{$days} days")->format('Y-m-d');
            $fromTs  = $now;
            $toTs    = $now + $days * 86400;
        }

        // Fetch one-off rows in the window + ALL canonical recurring rows for the
        // city (their stored anchor starts_at may be outside the window - the
        // in-window dates are synthesized in PHP). occurrence_date IS NULL keeps
        // any legacy materialized occurrence rows out during the migration window.
        $stmt = Database::pdo()->prepare(self::SELECT_CITY . "
            WHERE ce.city_id = :city_id
              AND ce.occurrence_date IS NULL
              AND (
                  ce.series_id IS NOT NULL
                  OR (ce.expires_at > now()
                      AND ce.starts_at >= to_timestamp(:from_ts)
                      AND ce.starts_at <  to_timestamp(:to_ts))
              )
              AND NOT EXISTS (SELECT 1 FROM channels dc WHERE dc.id = ce.channel_id AND dc.status = 'deleted')
        ");
        $stmt->execute(['city_id' => $cityId, 'from_ts' => $fromTs, 'to_ts' => $toTs]);

        $events = [];
        foreach ($stmt->fetchAll() as $row) {
            if (self::isCanonicalRecurring($row)) {
                $series = self::seriesFromRow($row);
                foreach (EventSeriesRepository::occurrenceDatesInRange($series, $winFrom, $winTo) as $d) {
                    $events[] = self::formatForDate($row, $d);
                }
            } else {
                $events[] = self::format($row);
            }
        }

        usort($events, static fn(array $a, array $b): int => $a['starts_at'] <=> $b['starts_at']);
        if (count($events) > 100) $events = array_slice($events, 0, 100);

        if (!empty($events)) {
            // Synthesized instances of one series share the canonical id, so a
            // single batch keyed by id gives every instance the same count/preview.
            $ids          = array_values(array_unique(array_column($events, 'id')));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $countStmt    = Database::pdo()->prepare("
                SELECT channel_id, COUNT(DISTINCT COALESCE(user_id, guest_id)) AS cnt
                FROM event_participants
                WHERE channel_id IN ($placeholders)
                  AND (user_id IS NOT NULL OR trim(nickname) <> '')
                GROUP BY channel_id
            ");
            $countStmt->execute($ids);
            $counts = array_column($countStmt->fetchAll(\PDO::FETCH_ASSOC), 'cnt', 'channel_id');

            $previews = ParticipantRepository::getPreviewBatch($ids);

            foreach ($events as &$event) {
                $event['participant_count']    = (int) ($counts[$event['id']] ?? 0);
                $event['participants_preview'] = $previews[$event['id']] ?? [];
            }
            unset($event);
        }

        return $events;
    }

    public static function getPublicByChannel(int $channelId): array
    {
        $stmt = Database::pdo()->prepare(self::SELECT_CITY . "
            WHERE ce.city_id     = :city_id
              AND ce.source_type = 'ticketmaster'
              AND ce.expires_at  > now()
            ORDER BY ce.starts_at ASC
            LIMIT " . self::MAX_PUBLIC
        );
        $stmt->execute(['city_id' => 'city_' . $channelId]);
        return array_map([self::class, 'format'], $stmt->fetchAll());
    }

    /**
     * Fetches both Hilads AND Ticketmaster events for a city in ONE DB round-trip.
     * Replaces the two-call pattern getByChannel() + getPublicByChannel() in /now,
     * saving one sequential DB query (one less network RTT).
     *
     * Returns: [ 'hilads' => [...processed+participant-enriched...], 'ticketmaster' => [...] ]
     */
    public static function getAllByChannel(int $channelId, ?string $participantKey = null, ?array $city = null): array
    {
        if ($city === null) {
            $city = CityRepository::findById($channelId);
        }
        $timezone  = $city['timezone'] ?? 'UTC';
        $tz        = new DateTimeZone($timezone);
        $today     = (new DateTime('now', $tz))->format('Y-m-d');
        // Now feed spans today + the next 2 days (today/tomorrow/day-after).
        $windowEnd = (new DateTime('now', $tz))->modify('+2 days')->format('Y-m-d');
        $now       = time();

        $cityId   = 'city_' . $channelId;

        // One query for both source types - hits idx_channel_events_city_active.
        // occurrence_date IS NULL: one-off + ticketmaster + canonical recurring
        // rows only (legacy materialized occurrences are excluded; recurring
        // events are synthesized below from the series rule).
        //
        // For canonical recurring rows (series_id IS NOT NULL), expires_at is
        // just an anchor of the stored occurrence - the SERIES rule decides what
        // shows in the window, not the stored row's expires_at. Filtering by
        // expires_at > now() here silently drops series whose stored anchor
        // happens to be in the past (e.g. the series was first scheduled weeks
        // ago and the canonical row was never reanchored). Bug surfaced as:
        // weekly Thursday series appeared in /upcoming for today but were
        // missing from the Now feed. /upcoming had this fix already
        // (getUpcoming WHERE clause); mirror it here so the two paths agree.
        // One-offs (series_id IS NULL) still need expires_at > now() to drop
        // past one-shots before they ship through the per-event window filter.
        $stmt = Database::pdo()->prepare(self::SELECT_CITY . "
            WHERE ce.city_id      = :city_id
              AND ce.source_type IN ('hilads', 'ticketmaster')
              AND ce.occurrence_date IS NULL
              AND (ce.series_id IS NOT NULL OR ce.expires_at > now())
              AND NOT EXISTS (SELECT 1 FROM channels dc WHERE dc.id = ce.channel_id AND dc.status = 'deleted')
            ORDER BY ce.source_type ASC, ce.starts_at ASC
            LIMIT 200
        ");
        // LIMIT 200: /now only ever shows MAX_HILADS(6)+MAX_PUBLIC(10). hilads rows
        // sort first, then soonest ticketmaster - the displayed set is always in the
        // first rows. Caps egress when a city has thousands of imported future events.
        // ORDER BY source_type ASC: 'hilads' < 'ticketmaster' - hilads rows arrive first
        $stmt->execute(['city_id' => $cityId]);

        $userEvents     = [];
        $importedEvents = [];
        $publicEvents   = [];
        $seenKeys       = [];

        foreach ($stmt->fetchAll() as $row) {
            if (self::isCanonicalRecurring($row)) {
                // Recurring: show the next occurrence within the 3-day window, if any.
                $next = EventSeriesRepository::nextOccurrenceDate(self::seriesFromRow($row), $today);
                if ($next === null || $next > $windowEnd) continue;
                $event = self::formatForDate($row, $next);
            } else {
                $event = self::format($row);
            }

            if ($event['source'] === 'ticketmaster') {
                if (count($publicEvents) < self::MAX_PUBLIC) {
                    $publicEvents[] = $event;
                }
                continue;
            }

            // Hilads: visible if it starts within the 3-day window (today..+2)
            // OR is currently ongoing (started earlier, still live today).
            $startDate = (new DateTime('@' . $event['starts_at']))->setTimezone($tz)->format('Y-m-d');
            $endDate   = (new DateTime('@' . $event['expires_at']))->setTimezone($tz)->format('Y-m-d');
            $isVisible = ($startDate >= $today && $startDate <= $windowEnd)
                || ($event['starts_at'] <= $now && $endDate >= $today);
            if (!$isVisible) continue;

            // Deduplicate recurring series
            $dedupeKey = $event['series_id'] ?: $event['id'];
            if (isset($seenKeys[$dedupeKey])) continue;
            $seenKeys[$dedupeKey] = true;

            if ($event['guest_id'] !== null) {
                $userEvents[] = $event;
            } else {
                $importedEvents[] = $event;
            }
        }

        // Sort + cap hilads events (same logic as getByChannel)
        $sortFn = function (array $a, array $b) use ($now): int {
            $aOn = $a['starts_at'] <= $now && $a['expires_at'] > $now ? 1 : 0;
            $bOn = $b['starts_at'] <= $now && $b['expires_at'] > $now ? 1 : 0;
            if ($aOn !== $bOn) return $bOn - $aOn;
            return $a['starts_at'] <=> $b['starts_at'];
        };
        usort($userEvents,     $sortFn);
        usort($importedEvents, $sortFn);
        $slots  = max(0, self::MAX_HILADS - count($userEvents));
        $events = array_merge($userEvents, array_slice($importedEvents, 0, $slots));

        // Batch participant counts (1 query regardless of event count)
        if (!empty($events)) {
            $ids          = array_column($events, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $cntStmt = Database::pdo()->prepare(
                "SELECT channel_id, COUNT(DISTINCT COALESCE(user_id, guest_id)) AS cnt FROM event_participants WHERE channel_id IN ($placeholders) AND (user_id IS NOT NULL OR trim(nickname) <> '') GROUP BY channel_id"
            );
            $cntStmt->execute($ids);
            $counts = array_column($cntStmt->fetchAll(\PDO::FETCH_ASSOC), 'cnt', 'channel_id');

            $previews = ParticipantRepository::getPreviewBatch($ids);

            $isIn = [];
            if ($participantKey !== null) {
                $inStmt = Database::pdo()->prepare(
                    "SELECT channel_id FROM event_participants WHERE channel_id IN ($placeholders) AND guest_id = ?"
                );
                $inStmt->execute(array_merge($ids, [$participantKey]));
                $isIn = array_fill_keys($inStmt->fetchAll(\PDO::FETCH_COLUMN), true);
            }

            foreach ($events as &$event) {
                $event['participant_count']    = (int) ($counts[$event['id']] ?? 0);
                $event['participants_preview'] = $previews[$event['id']] ?? [];
                $event['is_participating']     = $participantKey !== null ? isset($isIn[$event['id']]) : null;
            }
            unset($event);
        }

        return ['hilads' => $events, 'ticketmaster' => $publicEvents];
    }

    /**
     * Past one-off Hilads hangouts for a city - the archive query.
     *   - source_type = 'hilads' (excludes Ticketmaster "Public Events")
     *   - series_id IS NULL  (excludes recurring occurrences entirely)
     *   - expires_at <= now() (finished)
     * Most-recent-first. `beforeTs` is a recency cursor; `fromTs`/`toTs` bound a
     * date window (caller has already clamped it to ≤14 days).
     */
    public static function getPastOneOff(int $channelId, ?int $beforeTs, int $limit, ?int $fromTs = null, ?int $toTs = null): array
    {
        $where  = "ce.city_id = ? AND ce.source_type = 'hilads' AND ce.series_id IS NULL AND ce.expires_at <= now()";
        $params = ['city_' . $channelId];
        if ($fromTs !== null && $toTs !== null) {
            $where   .= " AND ce.expires_at >= to_timestamp(?) AND ce.expires_at < to_timestamp(?)";
            $params[] = $fromTs;
            $params[] = $toTs;
        }
        // Recency cursor - combines with the window so windowed views paginate too.
        if ($beforeTs !== null) {
            $where   .= " AND ce.expires_at < to_timestamp(?)";
            $params[] = $beforeTs;
        }
        $limit = max(1, min(50, $limit));
        $stmt  = Database::pdo()->prepare(
            self::SELECT_CITY . " WHERE $where ORDER BY ce.expires_at DESC LIMIT " . $limit
        );
        $stmt->execute($params);
        return array_map([self::class, 'format'], $stmt->fetchAll());
    }

    public static function findById(string $eventId): ?array
    {
        $stmt = Database::pdo()->prepare(self::SELECT . "
            WHERE c.id        = :id
              AND c.status    <> 'deleted'
              -- Recurring events (series_id) never truly 'expire' - they keep
              -- recurring even though the canonical row's expires_at can sit in
              -- the past. Without this they 404'd from join + message (both use
              -- findById), so a recurring Hi plan couldn't be joined or texted.
              -- Soft-deleted rows are still excluded via c.status above.
              AND (ce.expires_at > now() OR ce.series_id IS NOT NULL)
        ");
        $stmt->execute(['id' => $eventId]);
        $row = $stmt->fetch();
        return $row ? self::formatSingle($row) : null;
    }

    /**
     * Look up an event in ANY state - past, current, future, or soft-deleted -
     * so the public detail page can keep serving past events (200 OK + "Past
     * event" view) instead of 404ing them out of Google's index.
     *
     * Callers MUST inspect event_status: 'deleted' rows should be served as
     * 410 Gone, everything else as 200. Use findById (not this) for any
     * action endpoint where past events must stay blocked (RSVP, messaging).
     */
    public static function findByIdAnyState(string $eventId): ?array
    {
        $stmt = Database::pdo()->prepare(self::SELECT . " WHERE c.id = :id");
        $stmt->execute(['id' => $eventId]);
        $row = $stmt->fetch();
        return $row ? self::formatSingle($row) : null;
    }

    /**
     * Returns active/upcoming Hilads events created by this guest or registered user.
     * Recurring series are deduplicated: only the nearest upcoming (or currently live)
     * occurrence is returned per series, so users see one entry per series they created.
     */
    public static function getByUser(string $guestId, ?string $userId): array
    {
        // Named params cannot repeat in PDO - use part_guest_id for the EXISTS clause.
        //
        // Matches the public-profile query (getPublicByUserId) so a user sees the
        // SAME events on their own ME screen as everyone sees on their profile:
        //   - NO expires_at filter: past hosted/joined plans show too (a history).
        //   - participation matched by user_id AND guest_id: after a logout/login
        //     the guest_id changes, so a guest_id-only check would lose every
        //     event the user is tied to by user_id (the bug this fixes).
        if ($userId !== null) {
            $stmt = Database::pdo()->prepare(self::SELECT . "
                WHERE c.type         = 'event'
                  AND c.status       = 'active'
                  AND ce.source_type = 'hilads'
                  AND ce.occurrence_date IS NULL
                  AND (ce.created_by = :user_id OR ce.guest_id = :guest_id
                       OR EXISTS (
                           SELECT 1 FROM event_participants ep
                           WHERE ep.channel_id = c.id
                             AND (ep.user_id = :ep_user_id OR ep.guest_id = :part_guest_id)
                       ))
                ORDER BY (ce.expires_at > now()) DESC, ce.starts_at ASC
            ");
            $stmt->execute(['guest_id' => $guestId, 'user_id' => $userId, 'ep_user_id' => $userId, 'part_guest_id' => $guestId]);
        } else {
            $stmt = Database::pdo()->prepare(self::SELECT . "
                WHERE c.type         = 'event'
                  AND c.status       = 'active'
                  AND ce.source_type = 'hilads'
                  AND ce.occurrence_date IS NULL
                  AND (ce.guest_id = :guest_id OR EXISTS (
                      SELECT 1 FROM event_participants ep
                      WHERE ep.channel_id = c.id AND ep.guest_id = :part_guest_id
                  ))
                ORDER BY (ce.expires_at > now()) DESC, ce.starts_at ASC
            ");
            $stmt->execute(['guest_id' => $guestId, 'part_guest_id' => $guestId]);
        }

        // Deduplicate recurring series: upcoming rows are ordered first (then by
        // starts_at ASC), so the first occurrence seen per series_id is the
        // nearest upcoming (or currently live) one.
        $seenSeries = [];
        $result     = [];
        foreach ($stmt->fetchAll() as $row) {
            $sid = $row['series_id'] ?? null;
            if ($sid !== null) {
                if (isset($seenSeries[$sid])) continue;
                $seenSeries[$sid] = true;
            }
            $result[] = self::formatSingle($row);
        }
        return $result;
    }

    /**
     * Returns active/upcoming Hilads events for a public profile view.
     * Matches events created by this registered user OR where they joined as a participant.
     * Used by GET /api/v1/users/{userId}/events - requires no auth.
     */
    public static function getPublicByUserId(string $userId): array
    {
        // Profile "Hi plan" tab: every event this user hosts or joined, INCLUDING
        // past ones (rendered with a "Past" pill client-side) so an active host's
        // track record stays visible. Canonical recurring rows (series_id NOT NULL)
        // are kept regardless of their stored anchor date - formatSingle() projects
        // them to their next occurrence. occurrence_date IS NULL excludes any legacy
        // materialized instances. No expires_at filter here (that's what used to
        // hide finished one-shots and past-anchored series).
        $stmt = Database::pdo()->prepare(self::SELECT . "
            WHERE c.type          = 'event'
              AND c.status        = 'active'
              AND ce.source_type  = 'hilads'
              AND ce.occurrence_date IS NULL
              AND (ce.created_by = :user_id
                   OR EXISTS (
                       SELECT 1 FROM event_participants ep
                       WHERE ep.channel_id = c.id AND ep.user_id = :part_user_id
                   ))
            ORDER BY ce.starts_at ASC
        ");
        $stmt->execute(['user_id' => $userId, 'part_user_id' => $userId]);

        $seenSeries = [];
        $result     = [];
        foreach ($stmt->fetchAll() as $row) {
            $sid = $row['series_id'] ?? null;
            if ($sid !== null) {
                if (isset($seenSeries[$sid])) continue;
                $seenSeries[$sid] = true;
            }
            $result[] = self::formatSingle($row);
        }

        // Upcoming first (soonest → latest), then past (most recent → oldest).
        // formatSingle() already bumped recurring rows to their next occurrence,
        // so is_past / starts_at reflect the displayed instance, not the anchor.
        usort($result, function ($a, $b) {
            $ap = !empty($a['is_past']) ? 1 : 0;
            $bp = !empty($b['is_past']) ? 1 : 0;
            if ($ap !== $bp) return $ap - $bp;                 // upcoming block before past block
            return $ap === 0
                ? $a['starts_at'] <=> $b['starts_at']          // upcoming: ascending
                : $b['starts_at'] <=> $a['starts_at'];         // past: descending
        });

        return $result;
    }

    /**
     * Updates a Hilads event. Returns the updated event or null if ownership check fails.
     * Ownership: creator's guest_id or (for registered users) created_by user_id.
     */
    public static function update(
        string  $eventId,
        string  $guestId,
        ?string $userId,
        string  $title,
        ?string $locationHint,
        int     $startsAt,
        int     $endsAt,
        string  $type
    ): ?array {
        $pdo = Database::pdo();

        // Verify ownership AND pull series_id / timezone in one query - we
        // need both to decide whether this is a one-shot edit (clamp dates
        // to the 48h/24h windows that prevent rogue future events) or a
        // recurring edit (preserve the 2999 sentinel on expires_at + update
        // event_series.starts_on / start_time / end_time so future
        // occurrences shift too).
        if ($userId !== null) {
            $check = $pdo->prepare("
                SELECT ce.series_id, es.timezone AS series_tz
                FROM channel_events ce
                LEFT JOIN event_series es ON es.id = ce.series_id
                WHERE ce.channel_id = :id AND ce.source_type = 'hilads'
                  AND ((ce.guest_id = :guest_id AND ce.created_by IS NULL) OR ce.created_by = :user_id)
            ");
            $check->execute(['id' => $eventId, 'guest_id' => $guestId, 'user_id' => $userId]);
        } else {
            $check = $pdo->prepare("
                SELECT ce.series_id, es.timezone AS series_tz
                FROM channel_events ce
                LEFT JOIN event_series es ON es.id = ce.series_id
                WHERE ce.channel_id = :id AND ce.source_type = 'hilads'
                  AND (ce.guest_id = :guest_id AND ce.created_by IS NULL)
            ");
            $check->execute(['id' => $eventId, 'guest_id' => $guestId]);
        }
        $row = $check->fetch();
        if (!$row) return null;

        $isRecurring = !empty($row['series_id']);

        if ($isRecurring) {
            // Recurring: don't clamp the start (the owner can move the series
            // to any future date) and don't touch expires_at (it's the 2999
            // sentinel that keeps the canonical row from ageing out - clamping
            // it would silently turn the series into a one-shot).
            $pdo->prepare("
                UPDATE channel_events
                SET title      = :title,
                    location   = :location,
                    event_type = :type,
                    starts_at  = to_timestamp(:starts_at),
                    updated_at = now()
                WHERE channel_id = :id
            ")->execute([
                'title'      => $title,
                'location'   => $locationHint,
                'type'       => $type,
                'starts_at'  => $startsAt,
                'id'         => $eventId,
            ]);

            // Shift the recurrence anchor + times of day so future occurrences
            // pick up the new schedule. Compute date / time-of-day in the
            // series timezone (NOT UTC - recurrence days are tz-aware).
            $tz = $row['series_tz'] ?: 'UTC';
            // Note: event_series has no updated_at column (intentional -
            // recurrence rules are append-rare and don't need a touched-at).
            $pdo->prepare("
                UPDATE event_series
                SET starts_on  = (to_timestamp(:starts) AT TIME ZONE :tz)::date,
                    start_time = (to_timestamp(:starts) AT TIME ZONE :tz)::time,
                    end_time   = (to_timestamp(:ends)   AT TIME ZONE :tz)::time
                WHERE id = :sid
            ")->execute([
                'starts' => $startsAt,
                'ends'   => $endsAt,
                'tz'     => $tz,
                'sid'    => $row['series_id'],
            ]);
        } else {
            // One-shot: clamp to the SAME bounds the create route enforces -
            // up to 6 months ahead, max 24h length. Previously this was capped
            // at +48h, which silently snapped any "move event to next week"
            // edit back to today/tomorrow. The user picked a date in the form;
            // honour it within the create-time limits.
            $now       = time();
            $startsAt  = max($now - 3600, min($startsAt, $now + 180 * 86400));
            $expiresAt = min($endsAt,     $startsAt + 24 * 3600);

            $pdo->prepare("
                UPDATE channel_events
                SET title      = :title,
                    location   = :location,
                    event_type = :type,
                    starts_at  = to_timestamp(:starts_at),
                    expires_at = to_timestamp(:expires_at),
                    updated_at = now()
                WHERE channel_id = :id
            ")->execute([
                'title'      => $title,
                'location'   => $locationHint,
                'type'       => $type,
                'starts_at'  => $startsAt,
                'expires_at' => $expiresAt,
                'id'         => $eventId,
            ]);
        }

        // Keep channel name in sync with title
        $pdo->prepare("
            UPDATE channels SET name = :name, updated_at = now() WHERE id = :id
        ")->execute(['name' => $title, 'id' => $eventId]);

        return self::findById($eventId);
    }

    /**
     * Soft-deletes a Hilads event by expiring it immediately.
     * Returns false if the event was not found or the caller is not the owner.
     */
    public static function delete(string $eventId, string $guestId, ?string $userId): bool
    {
        $pdo = Database::pdo();

        if ($userId !== null) {
            $check = $pdo->prepare("
                SELECT series_id FROM channel_events
                WHERE channel_id = :id AND source_type = 'hilads'
                  AND ((guest_id = :guest_id AND created_by IS NULL) OR created_by = :user_id)
            ");
            $check->execute(['id' => $eventId, 'guest_id' => $guestId, 'user_id' => $userId]);
        } else {
            $check = $pdo->prepare("
                SELECT series_id FROM channel_events
                WHERE channel_id = :id AND source_type = 'hilads' AND (guest_id = :guest_id AND created_by IS NULL)
            ");
            $check->execute(['id' => $eventId, 'guest_id' => $guestId]);
        }
        $row = $check->fetch();
        if (!$row) return false;

        $pdo->prepare("UPDATE channels       SET status = 'deleted', updated_at = now() WHERE id = :id")->execute(['id' => $eventId]);
        $pdo->prepare("UPDATE channel_events SET expires_at = now()                      WHERE channel_id = :id")->execute(['id' => $eventId]);

        // Recurring event: deleting the canonical row must ALSO end the series so
        // read-side synthesis (nextOccurrenceDate/occurrenceDatesInRange) yields no
        // future dates and the occurrence cron can't resurrect it. Without this the
        // channel was soft-deleted but event_series stayed 'alive' (ends_on future)
        // - an inconsistent, re-materializable state. Mirrors deleteSeries().
        if (!empty($row['series_id'])) {
            $pdo->prepare("UPDATE event_series SET ends_on = CURRENT_DATE - INTERVAL '1 day' WHERE id = :sid")
                ->execute(['sid' => $row['series_id']]);
        }

        return true;
    }

    /**
     * Returns active event counts keyed by integer city ID.
     * Used by the /channels listing endpoint to avoid N file reads.
     * Example: [1 => 3, 5 => 10, 42 => 1]
     */
    public static function getCountsPerCity(): array
    {
        $rows = Database::pdo()
            ->query("
                SELECT
                    CAST(SUBSTRING(ce.city_id FROM 6) AS INTEGER) AS city_id,
                    COUNT(*) AS event_count
                FROM channel_events ce
                WHERE ce.city_id IS NOT NULL
                  AND ce.expires_at > now()
                  AND (
                      ce.occurrence_date IS NULL
                      OR ce.occurrence_date = CURRENT_DATE
                  )
                GROUP BY ce.city_id
            ")
            ->fetchAll(PDO::FETCH_ASSOC);

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['city_id']] = (int) $row['event_count'];
        }
        return $counts;
    }

    // ── Writes ────────────────────────────────────────────────────────────────

    public static function add(
        int $channelId,
        string $guestId,
        string $nickname,
        string $title,
        ?string $locationHint,
        int $startsAt,
        int $endsAt,
        string $type = 'other',
        ?string $userId = null,
        bool $isAmbassador = false,
        ?float $venueLat = null,
        ?float $venueLng = null
    ): array {
        $pdo      = Database::pdo();
        $parentId = 'city_' . $channelId;

        // Cooldown: 5 minutes between event creations per guest per channel
        $cooldownCheck = $pdo->prepare("
            SELECT 1 FROM channels c
            JOIN channel_events ce ON ce.channel_id = c.id
            WHERE c.parent_id     = :parent_id
              AND ce.source_type  = 'hilads'
              AND ce.guest_id     = :guest_id
              AND c.created_at    > now() - interval '5 minutes'
            LIMIT 1
        ");
        $cooldownCheck->execute(['parent_id' => $parentId, 'guest_id' => $guestId]);
        if ($cooldownCheck->fetchColumn()) {
            Response::json(['error' => 'You must wait 5 minutes before creating another event'], 429);
        }

        // Daily cap: 1 event per HOST DAY, keyed on the date the event takes
        // place (not the day it was inserted). A user can create their Saturday
        // event on Tuesday and their Sunday event on Wednesday - both go
        // through. Ambassadors (Legends) are exempt. TZ resolves from the
        // target city - "the day" is the city's local calendar day. Race with
        // the insert is fine: worst case two rapid requests both pass, and the
        // client shows the limit screen via the structured
        // `event_limit_reached` error.
        if (!$isAmbassador) {
            $city = CityRepository::findById($channelId);
            $tz   = $city['timezone'] ?? 'UTC';
            $hostDay = (new DateTime('@' . $startsAt))
                ->setTimezone(new DateTimeZone($tz))
                ->format('Y-m-d');
            $sameDayCount = self::eventsHostedOnDateCount($pdo, $userId, $guestId, $hostDay, $tz);
            if ($sameDayCount >= 1) {
                Response::json([
                    'error'   => 'event_limit_reached',
                    'message' => "You've already created an event on " . $hostDay . ".",
                ], 429);
            }
        }

        $now       = time();
        $id        = bin2hex(random_bytes(8));
        // Cap start at 6 months out (matches the create form's date picker).
        // Lifted from the previous 48h cap so users can host events further
        // ahead. Lower bound is "now - 1 hour" so a request crafted at 23:59:59
        // for a midnight event isn't rejected by clock skew.
        $startsAt  = max($now - 3600, min($startsAt, $now + 180 * 86400));
        $expiresAt = min($endsAt, $startsAt + 24 * 3600); // cap duration: 24 h

        $pdo->prepare("
            INSERT INTO channels (id, type, parent_id, name, status, created_at, updated_at)
            VALUES (:id, 'event', :parent_id, :name, 'active', now(), now())
        ")->execute([
            'id'        => $id,
            'parent_id' => $parentId,
            'name'      => $title,
        ]);

        $pdo->prepare("
            INSERT INTO channel_events
                (channel_id, source_type, guest_id, created_by, host_nickname, title, event_type, location,
                 venue_lat, venue_lng, starts_at, expires_at, city_id)
            VALUES
                (:channel_id, 'hilads', :guest_id, :created_by, :host_nickname, :title, :event_type, :location,
                 :venue_lat, :venue_lng, to_timestamp(:starts_at), to_timestamp(:expires_at), :city_id)
        ")->execute([
            'channel_id'    => $id,
            'guest_id'      => $guestId,
            'created_by'    => $userId,
            'host_nickname' => $nickname !== '' ? $nickname : null,
            'title'         => $title,
            'event_type'    => $type,
            'location'      => $locationHint,
            'venue_lat'     => $venueLat,
            'venue_lng'     => $venueLng,
            'starts_at'     => $startsAt,
            'expires_at'    => $expiresAt,
            'city_id'       => $parentId,
        ]);

        // Auto-join: creator is always the first participant (idempotent via ON CONFLICT).
        // Non-fatal: if this fails (e.g. schema lag), the event itself is already created.
        try {
            $pdo->prepare("
                INSERT INTO event_participants (channel_id, guest_id, user_id)
                VALUES (?, ?, ?)
                ON CONFLICT (channel_id, guest_id) DO NOTHING
            ")->execute([$id, $guestId, $userId]);
        } catch (\Throwable $e) {
            error_log("[event-create] auto-join failed (non-fatal): " . $e->getMessage());
        }

        return [
            'id'           => $id,
            'channel_id'   => $channelId,
            'source'       => 'hilads',
            'external_id'  => null,
            'guest_id'     => $guestId,
            'created_by'   => $userId,
            'nickname'     => $nickname,
            'title'        => $title,
            'type'         => $type,
            'location_hint'=> $locationHint,
            'venue'        => null,
            'location'     => $locationHint,
            'venue_lat'    => $venueLat,
            'venue_lng'    => $venueLng,
            'image_url'    => null,
            'external_url' => null,
            'starts_at'    => $startsAt,
            'ends_at'      => $expiresAt,
            'expires_at'   => $expiresAt,
            'created_at'   => $now,
            'participated' => true, // creator is always auto-joined
        ];
    }

    /**
     * Admin-only event creation: no cooldown/cap checks, no start-time cap.
     * createdBy / guestId may be null for seeded/system events.
     */
    public static function adminAdd(
        int     $channelId,
        string  $title,
        string  $eventType,
        ?string $location,
        ?string $venue,
        int     $startsAt,
        int     $endsAt,
        ?string $createdBy = null,
        ?string $guestId   = null
    ): string {
        $pdo      = Database::pdo();
        $parentId = 'city_' . $channelId;
        $id       = bin2hex(random_bytes(8));

        $pdo->prepare("
            INSERT INTO channels (id, type, parent_id, name, status, created_at, updated_at)
            VALUES (:id, 'event', :parent_id, :name, 'active', now(), now())
        ")->execute(['id' => $id, 'parent_id' => $parentId, 'name' => $title]);

        $pdo->prepare("
            INSERT INTO channel_events
                (channel_id, source_type, guest_id, created_by, title, event_type,
                 location, venue, starts_at, expires_at, city_id)
            VALUES
                (:channel_id, 'hilads', :guest_id, :created_by, :title, :event_type,
                 :location, :venue, to_timestamp(:starts_at), to_timestamp(:expires_at), :city_id)
        ")->execute([
            'channel_id' => $id,
            'guest_id'   => $guestId,
            'created_by' => $createdBy,
            'title'      => $title,
            'event_type' => $eventType,
            'location'   => $location,
            'venue'      => $venue,
            'starts_at'  => $startsAt,
            'expires_at' => $endsAt,
            'city_id'    => $parentId,
        ]);

        if ($guestId !== null) {
            try {
                $pdo->prepare("
                    INSERT INTO event_participants (channel_id, guest_id, user_id)
                    VALUES (?, ?, ?)
                    ON CONFLICT (channel_id, guest_id) DO NOTHING
                ")->execute([$id, $guestId, $createdBy]);
            } catch (\Throwable $e) {
                error_log('[adminAdd] auto-join failed (non-fatal): ' . $e->getMessage());
            }
        }

        return $id;
    }

    public static function upsertPublic(int $channelId, array $incoming): void
    {
        $pdo      = Database::pdo();
        $parentId = 'city_' . $channelId;

        $findStmt = $pdo->prepare("
            SELECT channel_id FROM channel_events
            WHERE source_type = 'ticketmaster' AND external_id = ?
        ");

        $chanStmt = $pdo->prepare("
            INSERT INTO channels (id, type, parent_id, name, status, created_at, updated_at)
            VALUES (:id, 'event', :parent_id, :name, 'active', now(), now())
            ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, updated_at = now()
        ");

        $evStmt = $pdo->prepare("
            INSERT INTO channel_events
                (channel_id, source_type, external_id, title,
                 venue, location, venue_lat, venue_lng,
                 starts_at, expires_at, image_url, external_url, synced_at, city_id)
            VALUES
                (:channel_id, 'ticketmaster', :external_id, :title,
                 :venue, :location, :venue_lat, :venue_lng,
                 to_timestamp(:starts_at), to_timestamp(:expires_at),
                 :image_url, :external_url, now(), :city_id)
            ON CONFLICT (source_type, external_id) DO UPDATE SET
                title        = EXCLUDED.title,
                venue        = EXCLUDED.venue,
                location     = EXCLUDED.location,
                venue_lat    = EXCLUDED.venue_lat,
                venue_lng    = EXCLUDED.venue_lng,
                starts_at    = EXCLUDED.starts_at,
                expires_at   = EXCLUDED.expires_at,
                image_url    = EXCLUDED.image_url,
                external_url = EXCLUDED.external_url,
                city_id      = EXCLUDED.city_id,
                synced_at    = now()
        ");

        foreach ($incoming as $ev) {
            $extId = $ev['external_id'];

            // Reuse existing channel_id for this TM event if it already exists
            $findStmt->execute([$extId]);
            $existingId = $findStmt->fetchColumn();
            $channelRowId = $existingId ?: bin2hex(random_bytes(8));

            $chanStmt->execute([
                'id'        => $channelRowId,
                'parent_id' => $parentId,
                'name'      => $ev['title'],
            ]);

            $evStmt->execute([
                'channel_id'  => $channelRowId,
                'external_id' => $extId,
                'title'       => $ev['title'],
                'venue'       => $ev['venue'],
                'location'    => $ev['location'],
                'venue_lat'   => $ev['venue_lat'] ?? null,
                'venue_lng'   => $ev['venue_lng'] ?? null,
                'starts_at'   => $ev['starts_at'],
                'expires_at'  => $ev['expires_at'],
                'image_url'   => $ev['image_url'],
                'external_url'=> $ev['external_url'],
                'city_id'     => $parentId,
            ]);
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Returns true when the guest already has at least one non-expired active
     * hilads event in the given parent channel.  Extracted so it can be tested
     * independently with a mock PDO without needing a live database.
     */
    public static function guestHasActiveEvent(PDO $pdo, string $parentId, string $guestId): bool
    {
        $stmt = $pdo->prepare("
            SELECT 1 FROM channels c
            JOIN channel_events ce ON ce.channel_id = c.id
            WHERE c.parent_id    = :parent_id
              AND ce.source_type = 'hilads'
              AND ce.guest_id    = :guest_id
              AND c.status       = 'active'
              AND ce.expires_at  > now()
            LIMIT 1
        ");
        $stmt->execute(['parent_id' => $parentId, 'guest_id' => $guestId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Per-day event counts for a city in [fromYmd, toYmd] (both inclusive),
     * keyed in the city's local timezone. Drives the dot indicators on the
     * calendar strip in the upcoming-events screen.
     *
     * Returns ['2026-05-08' => 12, '2026-05-09' => 3, ...]. Days with zero
     * events are omitted - the client treats missing keys as zero.
     */
    public static function calendarSummary(int $channelId, string $fromYmd, string $toYmd): array
    {
        $city     = CityRepository::findById($channelId);
        $timezone = $city['timezone'] ?? 'UTC';
        $tz       = new DateTimeZone($timezone);
        $cityId   = 'city_' . $channelId;
        $fromTs   = (new DateTime($fromYmd . ' 00:00:00', $tz))->getTimestamp();
        $toTs     = (new DateTime($toYmd   . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp();

        // Dot counts for one-off / ticketmaster rows (occurrence_date IS NULL +
        // series_id IS NULL). Canonical recurring series are synthesized below.
        $stmt = Database::pdo()->prepare("
            SELECT to_char((starts_at AT TIME ZONE :tz)::date, 'YYYY-MM-DD') AS d,
                   COUNT(*) AS cnt
            FROM channel_events
            WHERE city_id = :city_id
              AND occurrence_date IS NULL
              AND series_id IS NULL
              AND starts_at >= to_timestamp(:from_ts)
              AND starts_at <  to_timestamp(:to_ts)
            GROUP BY d
        ");
        $stmt->execute([
            'tz'      => $timezone,
            'city_id' => $cityId,
            'from_ts' => $fromTs,
            'to_ts'   => $toTs,
        ]);

        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[$row['d']] = (int) $row['cnt'];
        }

        // Add canonical recurring series' synthesized dates to the dot counts.
        $rstmt = Database::pdo()->prepare(self::SELECT_CITY . "
            WHERE ce.city_id = :city_id
              AND ce.occurrence_date IS NULL
              AND ce.series_id IS NOT NULL
        ");
        $rstmt->execute(['city_id' => $cityId]);
        foreach ($rstmt->fetchAll() as $row) {
            if (!self::isCanonicalRecurring($row)) continue;
            foreach (EventSeriesRepository::occurrenceDatesInRange(self::seriesFromRow($row), $fromYmd, $toYmd) as $d) {
                $out[$d] = ($out[$d] ?? 0) + 1;
            }
        }
        return $out;
    }

    /**
     * Count of events this identity has scheduled to *take place* on a given
     * calendar day in `$tz`. The "1 event per day" rule is keyed on the day
     * the event is HOSTED (starts_at), not the day the row was inserted -
     * a user creating their Saturday event on Tuesday and their Sunday event
     * on Wednesday is fine, both go through. Matches on created_by for
     * registered users AND guest_id for anonymous, so moving from guest →
     * account on the same day still counts previously-created events.
     * Global across cities.
     *
     * @param string $dateYmd YYYY-MM-DD in $tz.
     */
    public static function eventsHostedOnDateCount(
        PDO $pdo,
        ?string $userId,
        ?string $guestId,
        string $dateYmd,
        string $tz,
    ): int {
        // (starts_at AT TIME ZONE :tz)::date casts the event's tz-aware
        // start to its local calendar date in the city's timezone, then we
        // compare against the YYYY-MM-DD the caller supplied.
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM channel_events
             WHERE source_type = 'hilads'
               AND (starts_at AT TIME ZONE :tz)::date = :date_ymd::date
               AND (
                     (:user_id::text  IS NOT NULL AND created_by = :user_id) OR
                     (:guest_id::text IS NOT NULL AND guest_id   = :guest_id)
                   )
        ");
        $stmt->execute([
            'tz'       => $tz,
            'date_ymd' => $dateYmd,
            'user_id'  => $userId,
            'guest_id' => $guestId,
        ]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Back-compat alias for the legacy name. Counts events the identity has
     * scheduled to take place TODAY in $tz. Kept so older test fixtures keep
     * passing without a sweeping rename.
     *
     * @deprecated Use eventsHostedOnDateCount with an explicit date param.
     */
    public static function guestCreatedEventTodayCount(
        PDO $pdo,
        ?string $userId,
        ?string $guestId,
        string $tz,
    ): int {
        $today = (new DateTime('today', new DateTimeZone($tz)))->format('Y-m-d');
        return self::eventsHostedOnDateCount($pdo, $userId, $guestId, $today, $tz);
    }

    /**
     * Inspiration block for the zero-activity events / Hi-Local empty state.
     * Picks the single most-active OTHER city by count of currently-active
     * hangouts + events, and returns up to 3 of them as a read-only "idea
     * book". NOT joinable: callers render these in an inert card whose only
     * action routes back to LOCAL creation - so we return the bare minimum
     * (kind, title, host name + avatar) and deliberately NO id, time, going
     * count, or RSVP state. Mirrors ChallengeRepository::getInspiration.
     *
     * "Most active" = most active hangouts+events, tie-broken by recency.
     * idx_channel_topics_city covers the topic side; bounded by the small set
     * of currently-active items + the LIMIT 3 sample. Egress-safe: counting
     * never leaves the DB.
     *
     * Returns [] when no other city qualifies, so the block renders nothing.
     *
     * @return array{city: ?string, cityId: ?string, examples: array<int, array<string, mixed>>}
     */
    public static function getInspiration(string $excludeCityId): array
    {
        $empty = ['city' => null, 'cityId' => null, 'examples' => []];
        $pdo   = Database::pdo();

        // 1) Most-active OTHER city, counting active hangouts + events.
        $pick = $pdo->prepare("
            SELECT city_id, COUNT(*) AS n, MAX(created_at) AS recent FROM (
                SELECT ce.city_id, ce.created_at
                FROM channel_events ce
                JOIN channels c ON c.id = ce.channel_id
                WHERE c.status = 'active'
                  AND ce.source_type = 'hilads'
                  AND ce.occurrence_date IS NULL
                  AND (ce.series_id IS NOT NULL OR ce.expires_at > now())
                  AND ce.city_id <> :ex1
                UNION ALL
                SELECT ct.city_id, ct.created_at
                FROM channel_topics ct
                JOIN channels c ON c.id = ct.channel_id
                WHERE c.status = 'active'
                  AND ct.expires_at > now()
                  AND ct.city_id <> :ex2
            ) AS items
            GROUP BY city_id
            ORDER BY n DESC, recent DESC
            LIMIT 1
        ");
        $pick->execute(['ex1' => $excludeCityId, 'ex2' => $excludeCityId]);
        $cityId = $pick->fetchColumn();
        if ($cityId === false || $cityId === null) return $empty;

        // 2) Up to 3 examples from that city (mix of events + hangouts). Lean
        //    projection - only what an inert card renders. Host name is always
        //    present (events: denormalized host_nickname; hangouts: require a
        //    registered creator via JOIN users so display_name exists). Avatar
        //    may be null for guest-hosted events.
        $sample = $pdo->prepare("
            SELECT id, kind, title, host_name, host_avatar FROM (
                SELECT ce.channel_id AS id, 'event' AS kind, ce.title AS title,
                       ce.host_nickname AS host_name,
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS host_avatar,
                       ce.created_at AS created_at
                FROM channel_events ce
                JOIN channels c ON c.id = ce.channel_id
                LEFT JOIN users u ON u.id = ce.created_by
                WHERE ce.city_id = :city1
                  AND c.status = 'active'
                  AND ce.source_type = 'hilads'
                  AND ce.occurrence_date IS NULL
                  AND (ce.series_id IS NOT NULL OR ce.expires_at > now())
                  AND ce.host_nickname IS NOT NULL
                UNION ALL
                SELECT ct.channel_id AS id, 'hangout' AS kind, ct.title AS title,
                       u.display_name AS host_name,
                       COALESCE(u.profile_thumb_photo_url, u.profile_photo_url) AS host_avatar,
                       ct.created_at AS created_at
                FROM channel_topics ct
                JOIN channels c ON c.id = ct.channel_id
                JOIN users u ON u.id = ct.created_by
                WHERE ct.city_id = :city2
                  AND c.status = 'active'
                  AND ct.expires_at > now()
            ) AS items
            ORDER BY created_at DESC
            LIMIT 3
        ");
        $sample->execute(['city1' => $cityId, 'city2' => $cityId]);
        $rows = $sample->fetchAll();
        if (empty($rows)) return $empty;

        $name = null;
        if (preg_match('/^city_(\d+)$/', (string) $cityId, $m)) {
            $c = CityRepository::findById((int) $m[1]);
            $name = $c['name'] ?? null;
        }

        $examples = array_map(static fn(array $r): array => [
            'id'          => $r['id'],
            'kind'        => $r['kind'],
            'title'       => $r['title'],
            'host_name'   => $r['host_name'],
            'host_avatar' => $r['host_avatar'],
        ], $rows);

        return ['city' => $name, 'cityId' => $cityId, 'examples' => $examples];
    }
}
