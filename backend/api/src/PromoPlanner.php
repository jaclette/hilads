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

    /** A post with its source's text and id when it is a translation (source_body, source_short). */
    private const SELECT = "SELECT p.*, src.body AS source_body, src.short_id AS source_short
                            FROM promo_posts p LEFT JOIN promo_posts src ON src.id = p.source_id";

    public static function all(): array
    {
        return Database::pdo()->query(self::SELECT . " ORDER BY p.planned_at NULLS LAST, p.short_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare(self::SELECT . " WHERE p.id = ?");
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
        } elseif ($field === 'lang') {
            if (!in_array($value, Contest::LOCALES, true)) throw new InvalidArgumentException('Unknown language.');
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

    /**
     * Translate (2026-12-10, the owner): a linked copy in another language, to rewrite there (the server has no
     * translation service, so it starts with the source's text and a warning until it changes). Its short id is the
     * source's plus the language (t1-fr): its own utm_content, its link on /{lang}/join. A copy of a copy links to the
     * first post. An idea, same channel, angle and time.
     */
    public static function translate(int $id, string $lang): int
    {
        $p = self::find($id) ?? throw new InvalidArgumentException('No such post.');
        if (!in_array($lang, Contest::LOCALES, true)) throw new InvalidArgumentException('Unknown language.');
        $src = $p['source_id'] ? (self::find((int) $p['source_id']) ?? $p) : $p;
        if ($lang === ($src['lang'] ?? 'en')) throw new InvalidArgumentException('That is the post’s own language.');
        $short = $src['short_id'] . '-' . $lang;
        $st = Database::pdo()->prepare("INSERT INTO promo_posts (short_id, channel, angle, planned_at, status, body, reply, notes, asset, lang, source_id)
                                        VALUES (?, ?, ?, ?, 'idea', ?, ?, ?, ?, ?, ?) ON CONFLICT (short_id) DO NOTHING RETURNING id");
        $st->execute([$short, $src['channel'], $src['angle'], $src['planned_at'], $src['body'], $src['reply'], $src['notes'], $src['asset'], $lang, $src['id']]);
        $new = $st->fetchColumn();
        if ($new === false) throw new InvalidArgumentException(strtoupper($short) . ' already exists.');
        return (int) $new;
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

    /** /join, or /{lang}/join for a post in another language (the landing in that language), with the post's UTM. */
    public static function link(array $p): string
    {
        $lang = (string) ($p['lang'] ?? 'en');
        $base = $lang === 'en' || !in_array($lang, Contest::LOCALES, true) ? self::LINK : str_replace('/join', '/' . $lang . '/join', self::LINK);
        return $base . '?' . http_build_query(['utm_source' => $p['channel'], 'utm_campaign' => self::CAMPAIGN, 'utm_content' => $p['short_id']]);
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
        $leaders = [];
        foreach (Contest::LOCALES as $l) $leaders[$l] = self::leader($c['counts'], ContestTeaser::options($s, $l));
        $start = $s['start_date'] ? new DateTimeImmutable((string) $s['start_date']) : null;
        return [
            'guesses' => (string) $c['total'],
            'leader' => $leaders['en'],
            'leader_i18n' => $leaders,
            'start_date' => $start?->format('F j'),
            'start_date_i18n' => $start ? ['fr' => self::frDate($start)] : [],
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

    /** "1er février" (no intl extension on the server). */
    public static function frDate(DateTimeImmutable $d): string
    {
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $day = (int) $d->format('j');
        return ($day === 1 ? '1er' : (string) $day) . ' ' . $months[(int) $d->format('n') - 1];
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
        // A post in another language: the leading option's label and the start date in it (English when not known).
        $lang = (string) ($p['lang'] ?? 'en');
        if ($lang !== 'en') {
            if (array_key_exists($lang, $vars['leader_i18n'] ?? [])) $values['leader'] = $vars['leader_i18n'][$lang];
            if (isset($vars['start_date_i18n'][$lang])) $values['start_date'] = $vars['start_date_i18n'][$lang];
        }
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
            if (!preg_match('/vi[eêệ]t\s*nam/iu', $sentence)) continue;
            // Japan / Mexico in English and the Latin-script languages the planner is written in (fr, es, it, pt, de, nl…).
            if (preg_match('/jap[aãoó]n|giappone/iu', $sentence) && preg_match('/m[eéè]xi(co|que|ko)|messico/iu', $sentence)) continue;
            $out[] = trim($sentence);
        }
        return $out;
    }

    /**
     * Wording the campaign never uses (2026-12-10, the owner), with what to say instead: the trip is a prize offered by
     * Hilads, never paid by me; never a "7-day trip". English and French. Pattern => warning.
     */
    public const WORDING = [
        '/\bpaid\s+(for\s+)?by\s+me\b|\bI[’\']?m\s+paying\b|\bI\s+am\s+paying\b|\bpaying\s+for\b|\bpay\s+for\s+(a|the|one|your|their)\b|\bje\s+(le\s+|la\s+|vous\s+|te\s+)?paie\b|\bpay[ée]e?s?\s+par\s+moi\b|à\s+mes\s+frais|\bI[’\']?m\s+(offering|giving\s+(away|one|a|the|you))\b|\bI[’\']?m\s+sending\s+(one|someone|a|you)\b|\bj[’\']offre\b/iu'
            => 'Says you pay for the trip: it’s a prize offered by Hilads (“offered by Hilads”, “the prize”, “a week away”).',
        '/\b(7|seven)[-‑\s]day\s+trip|voyage\s+de\s+(7|sept)\s+jours/iu'
            => '“7-day trip”: say “7 days” or “a week”.',
    ];
    public const THREADS_MAX = 500;

    /** The wording warnings for a text (pure). */
    public static function wording(string $text): array
    {
        $w = [];
        foreach (self::WORDING as $re => $say) if (preg_match($re, $text)) $w[] = $say;
        return $w;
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
        foreach (self::wording((string) ($p['body'] ?? '') . "\n" . (string) ($p['reply'] ?? '')) as $x) $w[] = $x;
        if (($p['channel'] ?? '') === 'threads') {
            foreach (['body' => 'The text', 'reply' => 'The reply'] as $f => $label) {
                $n = mb_strlen(self::fill((string) ($p[$f] ?? ''), $p, $vars, self::today($now))['text']);
                if ($n > self::THREADS_MAX) $w[] = "{$label} has {$n} characters: Threads takes " . self::THREADS_MAX . ' at most.';
            }
        }
        if (($p['lang'] ?? 'en') !== 'en' && isset($p['source_body']) && trim((string) $p['body']) === trim((string) $p['source_body'])) {
            $w[] = 'Still the text of ' . strtoupper((string) ($p['source_short'] ?? 'the source')) . ': translate it.';
        }
        foreach (['body', 'reply'] as $f) {
            foreach (self::fill((string) ($p[$f] ?? ''), $p, $vars, self::today($now))['missing'] as $m) {
                $w[] = $m === 'leader'
                    ? '{{leader}} has no value: no guess yet, or a tie.'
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

    /**
     * The 2026-12-10 pass (migrate.php, every run, idempotent): the seed posts still as seeded get the new wording
     * (PromoSeed::REWORDED; a text changed by hand is kept), and each seed post gets its French copy (PromoSeed::FR,
     * "t1-fr", same channel, angle, time and status, linked to the English one) unless it exists. Returns [reworded, added].
     */
    public static function seedV2(PDO $pdo): array
    {
        $new = array_column(PromoSeed::POSTS, 5, 0);
        $reworded = 0;
        $upd = $pdo->prepare("UPDATE promo_posts SET body = ?, updated_at = now() WHERE short_id = ? AND body = ?");
        foreach (PromoSeed::REWORDED as $short => $olds) {
            foreach ($olds as $old) { $upd->execute([$new[$short], $short, $old]); $reworded += $upd->rowCount(); }
        }
        $added = 0;
        $src = $pdo->prepare("SELECT * FROM promo_posts WHERE short_id = ? AND lang = 'en'");
        $ins = $pdo->prepare("INSERT INTO promo_posts (short_id, channel, angle, planned_at, status, body, reply, notes, asset, lang, source_id)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'fr', ?) ON CONFLICT (short_id) DO NOTHING");
        foreach (PromoSeed::FR as $short => [$body, $reply]) {
            $src->execute([$short]);
            $p = $src->fetch(PDO::FETCH_ASSOC);
            if (!$p) continue;
            $ins->execute([$short . '-fr', $p['channel'], $p['angle'], $p['planned_at'], $p['status'] === 'posted' ? 'ready' : $p['status'], $body, $reply, $p['notes'], $p['asset'], $p['id']]);
            $added += $ins->rowCount();
        }
        return [$reworded, $added];
    }
}
