<?php

declare(strict_types=1);

/**
 * Admin › Growth › Promo planner (2026-12-10, the owner): the teaser campaign's posts, written and posted by hand
 * (no auto-posting). Each post has a short id (t1, s3…) that is its link's utm_content; utm_source is the channel,
 * utm_campaign dec_mystery. Texts take variables filled from the teaser season; results per post come from the same UTM
 * values: /join visits (PostHog join_page_view), guesses and "I'm in" (the database).
 */
final class PromoPlanner
{
    public const CAMPAIGN = 'dec_mystery';
    public const TZ = 'Asia/Saigon';
    public const LINK = 'https://hilads.live/join';

    /** Channel key (= utm_source) => label. */
    public const CHANNELS = [
        'threads' => 'Threads', 'instagram_story' => 'Instagram story', 'facebook_group' => 'Facebook group',
        'tiktok' => 'TikTok', 'reels' => 'Reels', 'shorts' => 'Shorts', 'reddit' => 'Reddit', 'other' => 'Other',
    ];
    /** A new post's short id starts with its channel's letter (t1, s9…). */
    private const PREFIX = [
        'threads' => 't', 'instagram_story' => 's', 'facebook_group' => 'f', 'tiktok' => 'k', 'reels' => 'r',
        'shorts' => 'y', 'reddit' => 'd', 'other' => 'o',
    ];
    public const STATUSES = ['idea', 'ready', 'posted', 'skipped'];
    public const VARIABLES = ['link', 'days_left', 'guesses', 'leader', 'start_date', 'goal'];

    // ── Posts ──────────────────────────────────────────────────────────────────

    public static function all(): array
    {
        return Database::pdo()->query("SELECT * FROM promo_posts ORDER BY planned_at NULLS LAST, short_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM promo_posts WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One field, as typed in Admin; validated. planned_at comes as Saigon local time "Y-m-d\TH:i" (or empty). */
    public static function setField(int $id, string $field, string $value): void
    {
        $value = trim($value);
        $limits = ['angle' => 60, 'body' => 4000, 'reply' => 1000, 'notes' => 2000, 'asset' => 500, 'post_url' => 500];
        if ($field === 'channel') {
            if (!isset(self::CHANNELS[$value])) throw new InvalidArgumentException('Unknown channel.');
        } elseif ($field === 'status') {
            if (!in_array($value, self::STATUSES, true)) throw new InvalidArgumentException('Unknown status.');
        } elseif ($field === 'planned_at') {
            $value = $value === '' ? null : self::fromLocal($value);
        } elseif ($field === 'post_url') {
            if ($value !== '' && !preg_match('#^https://[^\s]+$#', $value)) throw new InvalidArgumentException('The post URL starts with https://');
        } elseif (!isset($limits[$field])) {
            throw new InvalidArgumentException('Unknown field.');
        }
        if (is_string($value) && isset($limits[$field]) && mb_strlen($value) > $limits[$field]) {
            throw new InvalidArgumentException("Too long ({$limits[$field]} characters at most).");
        }
        Database::pdo()->prepare("UPDATE promo_posts SET {$field} = ?, updated_at = now() WHERE id = ?")
            ->execute([$value === '' && $field !== 'body' ? null : $value, $id]);
    }

    public static function create(string $channel): int
    {
        if (!isset(self::CHANNELS[$channel])) throw new InvalidArgumentException('Unknown channel.');
        $st = Database::pdo()->prepare("INSERT INTO promo_posts (short_id, channel, status, body) VALUES (?, ?, 'idea', '') RETURNING id");
        $st->execute([self::nextShortId($channel), $channel]);
        return (int) $st->fetchColumn();
    }

    /** A copy as a new idea (its own short id, so its own link and results), not posted, same time. */
    public static function duplicate(int $id): int
    {
        $p = self::find($id) ?? throw new InvalidArgumentException('No such post.');
        $st = Database::pdo()->prepare("INSERT INTO promo_posts (short_id, channel, angle, planned_at, status, body, reply, notes, asset)
                                        VALUES (?, ?, ?, ?, 'idea', ?, ?, ?, ?) RETURNING id");
        $st->execute([self::nextShortId($p['channel']), $p['channel'], $p['angle'], $p['planned_at'], $p['body'], $p['reply'], $p['notes'], $p['asset']]);
        return (int) $st->fetchColumn();
    }

    public static function markPosted(int $id): void
    {
        Database::pdo()->prepare("UPDATE promo_posts SET status = 'posted', posted_at = now(), updated_at = now() WHERE id = ?")->execute([$id]);
    }

    private static function nextShortId(string $channel): string
    {
        $pre = self::PREFIX[$channel] ?? 'o';
        $st = Database::pdo()->prepare("SELECT coalesce(max(substring(short_id FROM 2)::int), 0) + 1 FROM promo_posts WHERE short_id ~ ?");
        $st->execute(['^' . $pre . '[0-9]+$']);
        return $pre . (int) $st->fetchColumn();
    }

    // ── Time (the owner's zone) ────────────────────────────────────────────────

    public static function tz(): DateTimeZone { return new DateTimeZone(self::TZ); }

    /** "2026-12-10T19:00" in Saigon → a UTC timestamp string for the database. */
    public static function fromLocal(string $local): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, self::tz());
        if (!$d) throw new InvalidArgumentException('Date and time as 2026-12-10T19:00.');
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }

    /** A database time → Saigon, in a format ("Y-m-d\TH:i" for the input, "Y-m-d" for the day…). */
    public static function local(?string $ts, string $format): ?string
    {
        return $ts ? (new DateTimeImmutable($ts))->setTimezone(self::tz())->format($format) : null;
    }

    public static function today(?int $now = null): string
    {
        return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(self::tz())->format('Y-m-d');
    }

    // ── Link and variables ─────────────────────────────────────────────────────

    public static function link(array $p): string
    {
        return self::LINK . '?' . http_build_query(['utm_source' => $p['channel'], 'utm_campaign' => self::CAMPAIGN, 'utm_content' => $p['short_id']]);
    }

    /** The teaser season the campaign is about: the latest real (not test) season with a teaser. */
    public static function season(): ?array
    {
        $id = Database::pdo()->query("SELECT id FROM contest_seasons WHERE teaser_on AND NOT is_test ORDER BY id DESC LIMIT 1")->fetchColumn();
        return $id ? Contest::season((int) $id) : null;
    }

    /**
     * The season's live values: guesses (counted as the app counts them), the leading option (English; only once the
     * app shows percentages, ContestTeaser::MIN_FOR_PCT, and never on a tie), the start date, the players' goal.
     */
    public static function seasonVars(?array $s): array
    {
        if ($s === null) return ['guesses' => null, 'leader' => null, 'start_date' => null, 'goal' => null, 'revealAt' => null];
        $c = ContestTeaser::counts((int) $s['id']);
        return [
            'guesses' => (string) $c['total'],
            'leader' => self::leader($c['counts'], ContestTeaser::options($s, 'en')),
            'start_date' => $s['start_date'] ? (new DateTimeImmutable((string) $s['start_date']))->format('F j') : null,
            'goal' => !empty($s['prize_threshold_players']) ? (string) (int) $s['prize_threshold_players'] : null,
            'revealAt' => !empty($s['teaser_reveal_at']) ? (string) $s['teaser_reveal_at'] : null,
        ];
    }

    /** The leading option's label, or null below the results threshold or on a tie (pure). */
    public static function leader(array $counts, array $options): ?string
    {
        if (ContestTeaser::percentages($counts) === null) return null;
        arsort($counts);
        $top = array_slice($counts, 0, 2, true);
        if (count($top) === 2 && array_values($top)[0] === array_values($top)[1]) return null;
        $key = array_key_first($top);
        foreach ($options as $o) if ($o['key'] === $key) return $o['label'];
        return null;
    }

    /** Days from a Saigon day to the reveal's Saigon day (pure); null without a reveal. */
    public static function daysLeft(?string $revealAt, string $day): ?int
    {
        if ($revealAt === null) return null;
        $reveal = new DateTimeImmutable(self::local($revealAt, 'Y-m-d'));
        return max(0, (int) (new DateTimeImmutable($day))->diff($reveal)->format('%r%a'));
    }

    /**
     * A text with its variables filled (pure): {{link}}, and the season's values; {{days_left}} counts from the post's
     * planned day (today for an unplanned one), so a preview reads as it will on the day. Variables with no value yet
     * stay as typed and are listed in missing.
     */
    public static function fill(string $text, array $p, array $vars, string $today): array
    {
        $values = $vars + ['link' => self::link($p), 'days_left' => null];
        $day = self::local($p['planned_at'] ?? null, 'Y-m-d') ?? $today;
        $d = self::daysLeft($vars['revealAt'] ?? null, $day);
        $values['days_left'] = $d === null ? null : (string) $d;
        $missing = [];
        $out = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($m) use ($values, &$missing) {
            $v = $values[$m[1]] ?? null;
            if ($v === null || !in_array($m[1], self::VARIABLES, true)) { $missing[] = $m[1]; return $m[0]; }
            return $v;
        }, $text);
        return ['text' => $out, 'missing' => array_values(array_unique($missing))];
    }

    // ── Guard rails ────────────────────────────────────────────────────────────

    /**
     * Vietnam named on its own before the reveal (pure): a sentence that says Vietnam without Japan and Mexico can read
     * as the answer. A sentence naming all three is the list of options, which is fine. Returns the sentences.
     */
    public static function vietnamAlone(string $text): array
    {
        $out = [];
        foreach (preg_split('/(?<=[.!?…])\s+|\n+/u', $text) as $sentence) {
            if (!preg_match('/vi[eệ]t\s*nam/iu', $sentence)) continue;
            if (preg_match('/japan/i', $sentence) && preg_match('/mexico/i', $sentence)) continue;
            $out[] = trim($sentence);
        }
        return $out;
    }

    /** What to check on a post before posting it (pure but for the inputs). */
    public static function warnings(array $p, array $vars, array $clueDates, int $now): array
    {
        $w = [];
        $revealTs = !empty($vars['revealAt']) ? strtotime((string) $vars['revealAt']) : null;
        $at = !empty($p['planned_at']) ? strtotime((string) $p['planned_at']) : $now;
        if ($revealTs === null || $at < $revealTs) {
            // The text as it will be copied: a variable ({{leader}}) can name Vietnam too.
            $today = self::today($now);
            $filled = self::fill((string) ($p['body'] ?? ''), $p, $vars, $today)['text'] . "\n" . self::fill((string) ($p['reply'] ?? ''), $p, $vars, $today)['text'];
            foreach (self::vietnamAlone($filled) as $s) {
                $w[] = 'Vietnam named on its own before the reveal: “' . mb_substr($s, 0, 90) . '”';
            }
        }
        foreach (['body', 'reply'] as $f) {
            foreach (self::fill((string) ($p[$f] ?? ''), $p, $vars, self::today($now))['missing'] as $m) {
                $w[] = $m === 'leader'
                    ? '{{leader}} has no value yet: it shows from ' . ContestTeaser::MIN_FOR_PCT . ' guesses, and not on a tie.'
                    : '{{' . $m . '}} has no value' . (in_array($m, self::VARIABLES, true) ? ' yet.' : ': not a known variable.');
            }
        }
        // A clue post on a day with no clue in Launch Season › Teaser (clue n = the n-th clue).
        if (preg_match('/^clue\s*(\d+)/i', (string) ($p['angle'] ?? ''), $m) && !empty($p['planned_at'])) {
            $n = (int) $m[1];
            $day = self::local($p['planned_at'], 'Y-m-d');
            $set = $clueDates[$n - 1] ?? null;
            if ($set === null) $w[] = "Clue {$n} is not set in Launch Season › Teaser yet (this post is on {$day}).";
            elseif ($set !== $day) $w[] = "Clue {$n} comes out on {$set} in Launch Season › Teaser, this post is on {$day}.";
        }
        if ($p['status'] === 'posted' && empty($p['post_url'])) $w[] = 'Posted: add the post’s URL.';
        return array_values(array_unique($w));
    }

    /** The teaser's clue dates, in order. */
    public static function clueDates(?array $s): array
    {
        return $s ? array_values(array_map(fn ($c) => (string) $c['date'], $s['teaser_clues'] ?? [])) : [];
    }

    // ── Results ────────────────────────────────────────────────────────────────

    /**
     * Per short id and per channel: visits (people who opened /join with the link, PostHog), guesses and "I'm in"
     * (accounts and emails), from the campaign's UTM values. {posts: {t1: {visits, guesses, in}}, channels: {…}, visitsError}.
     */
    public static function results(): array
    {
        $pdo = Database::pdo();
        $empty = ['visits' => null, 'guesses' => 0, 'in' => 0];
        $posts = []; $channels = [];
        $add = function (array $rows, string $what) use (&$posts, &$channels, $empty) {
            foreach ($rows as $r) {
                $c = strtolower((string) $r['c']); $s = strtolower((string) $r['s']);
                if ($c !== '') { $posts[$c] ??= $empty; $posts[$c][$what] += (int) $r['n']; }
                if ($s !== '') { $channels[$s] ??= $empty; $channels[$s][$what] += (int) $r['n']; }
            }
        };
        $camp = self::CAMPAIGN;
        $add($pdo->query("SELECT utm->>'utm_content' c, utm->>'utm_source' s, count(*) n FROM contest_guesses
                          WHERE utm->>'utm_campaign' = '{$camp}' GROUP BY 1, 2")->fetchAll(PDO::FETCH_ASSOC), 'guesses');
        $add($pdo->query("SELECT c, s, count(*) n FROM (
                              SELECT utm->>'utm_content' c, utm->>'utm_source' s FROM contest_interest WHERE utm->>'utm_campaign' = '{$camp}'
                              UNION ALL
                              SELECT utm->>'utm_content', utm->>'utm_source' FROM contest_interest_guest WHERE utm->>'utm_campaign' = '{$camp}'
                          ) x GROUP BY 1, 2")->fetchAll(PDO::FETCH_ASSOC), 'in');
        $v = self::visits();
        if (isset($v['rows'])) {
            foreach ($v['rows'] as [$c, $s, $n]) {
                $c = strtolower((string) $c); $s = strtolower((string) $s);
                if ($c !== '') { $posts[$c] ??= $empty; $posts[$c]['visits'] = ($posts[$c]['visits'] ?? 0) + (int) $n; }
                if ($s !== '') { $channels[$s] ??= $empty; $channels[$s]['visits'] = ($channels[$s]['visits'] ?? 0) + (int) $n; }
            }
        }
        return ['posts' => $posts, 'channels' => $channels, 'visitsError' => $v['error'] ?? null];
    }

    /** /join visits per utm_content and utm_source (distinct people), from PostHog; cached 10 minutes. */
    private static function visits(): array
    {
        if (!AdminDashboard::posthogConfigured()) return ['error' => 'PostHog is not configured on the server: no visit counts.'];
        $cached = Cache::get('promo_visits');
        if ($cached !== null) return $cached;
        $hogql = "SELECT properties.utm_content, properties.utm_source, count(DISTINCT person_id) FROM events
                  WHERE event = 'join_page_view' AND properties.utm_campaign = '" . self::CAMPAIGN . "' AND timestamp >= toDateTime('2026-12-01')
                  GROUP BY 1, 2";
        try {
            $host = rtrim((string) (getenv('POSTHOG_API_HOST') ?: 'https://us.posthog.com'), '/');
            $ch = curl_init($host . '/api/projects/' . rawurlencode((string) getenv('POSTHOG_PROJECT_ID')) . '/query/');
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('POSTHOG_PERSONAL_API_KEY'), 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['query' => ['kind' => 'HogQLQuery', 'query' => $hogql], 'name' => 'admin promo planner visits'])]);
            $raw = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $json = json_decode($raw, true);
            if ($code !== 200 || !is_array($json['results'] ?? null)) throw new RuntimeException("PostHog answered {$code}");
            $out = ['rows' => $json['results']];
            Cache::set('promo_visits', $out, 600);
            return $out;
        } catch (\Throwable $e) {
            error_log('[promo-planner] posthog: ' . $e->getMessage());
            $out = ['error' => 'Visits unavailable (' . $e->getMessage() . ').'];
            Cache::set('promo_visits', $out, 120);
            return $out;
        }
    }

    // ── Seed ───────────────────────────────────────────────────────────────────

    /** The campaign's first posts (migrate.php), only into an empty table. Times are Saigon. */
    public static function seed(PDO $pdo): int
    {
        if ((int) $pdo->query("SELECT count(*) FROM promo_posts")->fetchColumn() > 0) return 0;
        $ins = $pdo->prepare("INSERT INTO promo_posts (short_id, channel, angle, planned_at, status, body, reply, notes, asset)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $n = 0;
        foreach (PromoSeed::POSTS as $p) {
            $ins->execute([$p[0], $p[1], $p[2], $p[3] ? self::fromLocal($p[3]) : null, $p[4], $p[5], $p[6] ?? null, $p[7] ?? null, $p[8] ?? null]);
            $n++;
        }
        return $n;
    }
}
