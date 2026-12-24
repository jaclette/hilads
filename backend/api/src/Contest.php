<?php

declare(strict_types=1);

/**
 * Launch Season: a time-limited campaign on top of the game (Admin › Launch Season).
 *
 * A SEPARATE LAYER that READS the game and writes only the contest_* tables: never the
 * permanent score (it only reads score_events), never users.score_*, never a push or a
 * notification (ContestIsolationTest checks this file for it). Playing is the game's own,
 * unchanged: a participant's points count for the campaign automatically.
 *
 * Scoring (since 2026-11-26, the owner's option B: one number everywhere): the campaign adds up
 * the REGULAR Hilads points (config/scoring.php season_kinds: play, podium, friends, crew bonus;
 * NOT the perfect-week bonus, since 2026-11-26) earned on challenges dated inside the campaign, from the challenge day the player
 * joined. The regular invite rule applies as it is (the friend's first approved photo).
 * - Before the final week: points on challenges dated start_date … final_week_start - 1.
 * - At the final week the top headstart_top_n are frozen (N points for #1 … 1 for #N), times headstart_per_rank
 *   (2026-12-09; 1 = as before, the real season 3: 30 for #1 … 3 for #10).
 *   Final = points on final-week challenges + head-start.
 * - The day's top 10 (2026-12-09): places 4 to 10 earn daily_top10 (5) on days with top10_min_photos (50) photos, the same
 *   rule as the game, counted here with the qualified likes like the podium.
 * - Ties: most likes (votes) received on the phase's photos, then the first to reach the score, then the earliest to join
 *   the contest, then the earliest account (2026-12-07; was the user id).
 * - Friend and crew points count before the final week only (2026-12-07): never in the final week's points, tie-break
 *   time or breakdown. They still count in the permanent Hilads ranking.
 * - Only players with points are ranked ("Play to enter the race", never "#1" with 0).
 * - The prize goal: prize_threshold_players participants with prize_threshold_photos approved
 *   photos each (1 since 2026-12-07: a player who posted a photo counts); not reached = the fallback
 *   prize (Admin › Launch Season › Prize).
 * - The final week (2026-12-07): only players with final_week_min_photos approved photos dated before
 *   final_week_start play it (are ranked in it, can win, can get a head start). One photo a day at most
 *   (one challenge a day, one photo per challenge), so a player must join by lastJoinDate() to make it.
 *   0 / NULL (seasons from before) = no requirement.
 * - Final-week votes (2026-12-09, final_week_strict_votes): a like on a final-week photo counts for the contest (the day's
 *   places, the tie-break) only from an account created before the final week's drop with an approved photo dated before
 *   it. The game's own like counts are unchanged, and a voter is never told. Off = the qualified-account rule alone.
 * - The result (2026-12-09): the ranking at the close is provisional; the winner shows (and ContestNotify pushes the
 *   participants once) when the season is ended, Admin confirmed the winner and results_at (if set) has come.
 * - Excluded countries (2026-12-09, excluded_countries; empty = none): the country a player DECLARES at join decides (by
 *   residence, not nationality). Such a player can't join, and one who joined before the country was added is out of the
 *   ranking, the players' counter and the head start (participants()); a friend from one gives no contest points.
 *   guessedCountry() (home country, the device's region, the IP's) only shows "not available in your country"; the
 *   player can say they live elsewhere and the declaration decides. The game, votes and Ranks never change.
 * - Everything is computed on read (cached CACHE_TTL s); only the head-start is stored.
 * - Invalidating a photo for the campaign removes its points and its likes here (the game keeps them).
 * - Test seasons (is_test): only contest_testers see and join them; testers never join a
 *   real season; a dev build (X-App-Build: dev) joins only a test season.
 */
final class Contest
{
    public const CACHE_TTL = 30;
    /** After end_date, before an admin ends it ('over'): only moderation and admin actions can still move it. */
    public const OVER_CACHE_TTL = 300;

    /** An ended campaign keeps its tab (the winner screen) this many days after its end date, then it goes. */
    public const ENDED_VISIBLE_DAYS = 7;

    /** The campaign's tab in the apps (Admin › Launch Season › Prize): an Ionicons name and a label per language. */
    public const DEFAULT_TAB = ['icon' => 'airplane', 'label' => [
        'en' => 'Trip', 'fr' => 'Voyage', 'vi' => 'Chuyến đi', 'es' => 'Viaje', 'it' => 'Viaggio', 'pt-br' => 'Viagem', 'pt-pt' => 'Viagem',
        'de' => 'Reise', 'nl' => 'Reis', 'zh-hans' => '旅行', 'zh-hant' => '旅行', 'ja' => '旅行', 'ko' => '여행', 'fil' => 'Biyahe',
        'th' => 'ทริป', 'id' => 'Trip', 'hi' => 'ट्रिप', 'ru' => 'Поездка', 'ar' => 'الرحلة',
    ]];

    /**
     * What the winner wins if the players' goal isn't reached (Admin › Launch Season › Prize), a noun phrase
     * ("the winner still wins {prize}"). PLACEHOLDER until the owner sets the real one: the admin flags it.
     */
    public const DEFAULT_FALLBACK = [
        'en' => 'a prize to be announced', 'fr' => 'un lot annoncé prochainement', 'vi' => 'một giải thưởng sẽ được công bố',
        'es' => 'un premio por anunciar', 'it' => 'un premio che sarà annunciato', 'pt-br' => 'um prêmio a ser anunciado',
        'pt-pt' => 'um prémio a anunciar', 'de' => 'ein Preis, der noch bekannt gegeben wird', 'nl' => 'een prijs die nog bekend wordt gemaakt',
        'zh-hans' => '一份即将公布的奖品', 'zh-hant' => '一份即將公布的獎品', 'ja' => '後日発表の賞品', 'ko' => '추후 공개될 상품',
        'fil' => 'isang premyong iaanunsyo pa', 'th' => 'ของรางวัลที่จะประกาศภายหลัง', 'id' => 'hadiah yang akan diumumkan',
        'hi' => 'एक इनाम जिसकी घोषणा जल्द होगी', 'ru' => 'приз, который объявим позже', 'ar' => 'جائزة سيُعلن عنها لاحقًا',
    ];

    /** The Trip header's button to the prize details (Admin › Launch Season › Prize: tab.prize_cta per language). */
    public const DEFAULT_PRIZE_CTA = [
        'en' => 'See the prize', 'fr' => 'Voir le lot', 'vi' => 'Xem giải thưởng', 'es' => 'Ver el premio', 'it' => 'Vedi il premio',
        'pt-br' => 'Ver o prêmio', 'pt-pt' => 'Ver o prémio', 'de' => 'Zum Preis', 'nl' => 'Bekijk de prijs', 'zh-hans' => '查看奖品',
        'zh-hant' => '查看獎品', 'ja' => '賞品を見る', 'ko' => '상품 보기', 'fil' => 'Tingnan ang premyo', 'th' => 'ดูของรางวัล',
        'id' => 'Lihat hadiahnya', 'hi' => 'इनाम देखें', 'ru' => 'Смотреть приз', 'ar' => 'شاهد الجائزة',
    ];

    /** The boarding pass's destination ("YOUR CITY ✈️ VIETNAM"), Admin › Launch Season › Prize: tab.destination per language. */
    public const DEFAULT_DESTINATION = [
        'en' => 'Vietnam', 'fr' => 'Vietnam', 'vi' => 'Việt Nam', 'es' => 'Vietnam', 'it' => 'Vietnam', 'pt-br' => 'Vietnã', 'pt-pt' => 'Vietname',
        'de' => 'Vietnam', 'nl' => 'Vietnam', 'zh-hans' => '越南', 'zh-hant' => '越南', 'ja' => 'ベトナム', 'ko' => '베트남', 'fil' => 'Vietnam',
        'th' => 'เวียดนาม', 'id' => 'Vietnam', 'hi' => 'वियतनाम', 'ru' => 'Вьетнам', 'ar' => 'فيتنام',
    ];

    /** The Ionicons a campaign tab may use (Admin). */
    public const TAB_ICONS = ['airplane', 'trophy', 'gift', 'star', 'flag', 'rocket', 'sparkles', 'globe', 'ribbon', 'medal'];
    public const SETTINGS = ['vote_cap_per_photo', 'referral_points', 'referral_min_photos', 'referral_cap',
                             'headstart_top_n', 'prize_threshold_players', 'prize_threshold_photos', 'seats_show_from', 'count_show_from', 'final_week_min_photos',
                             'headstart_per_rank'];

    /** The locales the prize text can be written in (the apps' 19). */
    public const LOCALES = ['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'fil', 'th', 'id', 'hi', 'ru', 'ar'];

    /**
     * The launch prize, prefilled on a new season and on seasons saved before the prize
     * setting (Admin › Launch Season edits it per season and locale: title + one line).
     */
    public const DEFAULT_PRIZE = [
        'en'      => ['title' => 'Win a week in Vietnam', 'subtitle' => '7 days, return flights included.', 'description' => 'Limestone islands in Ha Long Bay, lantern-lit evenings in Hoi An, street food in Saigon: your next photos are waiting.'],
        'fr'      => ['title' => 'Gagne une semaine au Vietnam', 'subtitle' => '7 jours, vols aller-retour compris.', 'description' => 'Les îles de calcaire de la baie d\'Ha Long, les soirées aux lanternes de Hoi An, la street food de Saigon : tes prochaines photos t\'attendent.'],
        'vi'      => ['title' => 'Thắng một tuần du lịch Việt Nam', 'subtitle' => '7 ngày, bao gồm vé máy bay khứ hồi.', 'description' => 'Những đảo đá vôi ở vịnh Hạ Long, buổi tối lung linh đèn lồng ở Hội An, ẩm thực đường phố Sài Gòn: những bức ảnh tiếp theo của bạn đang chờ.'],
        'es'      => ['title' => 'Gana una semana en Vietnam', 'subtitle' => '7 días, vuelos de ida y vuelta incluidos.', 'description' => 'Las islas de piedra caliza de la bahía de Ha Long, las noches de farolillos en Hoi An, la comida callejera de Saigón: tus próximas fotos te esperan.'],
        'it'      => ['title' => 'Vinci una settimana in Vietnam', 'subtitle' => '7 giorni, voli di andata e ritorno inclusi.', 'description' => 'Le isole calcaree della baia di Ha Long, le sere tra le lanterne di Hoi An, lo street food di Saigon: le tue prossime foto ti aspettano.'],
        'pt-br'   => ['title' => 'Ganhe uma semana no Vietnã', 'subtitle' => '7 dias, passagens de ida e volta incluídas.', 'description' => 'As ilhas de calcário da baía de Ha Long, as noites de lanternas em Hoi An, a comida de rua de Saigon: suas próximas fotos estão esperando.'],
        'pt-pt'   => ['title' => 'Ganha uma semana no Vietname', 'subtitle' => '7 dias, voos de ida e volta incluídos.', 'description' => 'As ilhas de calcário da baía de Ha Long, as noites de lanternas em Hoi An, a comida de rua de Saigão: as tuas próximas fotos estão à espera.'],
        'de'      => ['title' => 'Gewinne eine Woche in Vietnam', 'subtitle' => '7 Tage, Hin- und Rückflug inklusive.', 'description' => 'Kalksteininseln in der Halong-Bucht, Laternenabende in Hoi An, Streetfood in Saigon: Deine nächsten Fotos warten schon.'],
        'nl'      => ['title' => 'Win een week in Vietnam', 'subtitle' => '7 dagen, retourvluchten inbegrepen.', 'description' => 'Kalksteeneilanden in de Ha Long-baai, avonden vol lantaarns in Hoi An, streetfood in Saigon: je volgende foto\'s wachten al.'],
        'zh-hans' => ['title' => '赢取越南一周之旅', 'subtitle' => '7天行程，含往返机票。', 'description' => '下龙湾的石灰岩群岛、会安灯笼点亮的夜晚、西贡的街头美食：你的下一组照片正在等你。'],
        'zh-hant' => ['title' => '贏取越南一週之旅', 'subtitle' => '7天行程，含來回機票。', 'description' => '下龍灣的石灰岩群島、會安燈籠點亮的夜晚、西貢的街頭美食：你的下一組照片正在等你。'],
        'ja'      => ['title' => 'ベトナム1週間の旅をゲット', 'subtitle' => '7日間、往復航空券込み。', 'description' => 'ハロン湾の石灰岩の島々、ランタンが灯るホイアンの夜、サイゴンの屋台グルメ。次の一枚があなたを待っています。'],
        'ko'      => ['title' => '베트남 일주일 여행에 당첨되세요', 'subtitle' => '7일 여행, 왕복 항공권 포함.', 'description' => '하롱베이의 석회암 섬들, 등불이 밝히는 호이안의 밤, 사이공의 길거리 음식: 다음 사진이 당신을 기다려요.'],
        'fil'     => ['title' => 'Manalo ng isang linggo sa Vietnam', 'subtitle' => '7 araw, kasama ang round-trip flights.', 'description' => 'Mga limestone island sa Ha Long Bay, mga gabing puno ng parol sa Hoi An, street food sa Saigon: naghihintay ang mga susunod mong photo.'],
        'th'      => ['title' => 'ลุ้นเที่ยวเวียดนาม 1 สัปดาห์', 'subtitle' => '7 วัน รวมตั๋วเครื่องบินไป-กลับ', 'description' => 'เกาะหินปูนในอ่าวฮาลอง ค่ำคืนแสงโคมในฮอยอัน สตรีทฟู้ดในไซง่อน ภาพถัดไปของคุณรออยู่'],
        'id'      => ['title' => 'Menangkan seminggu di Vietnam', 'subtitle' => '7 hari, termasuk tiket pesawat pulang-pergi.', 'description' => 'Pulau-pulau batu kapur di Teluk Ha Long, malam berhias lampion di Hoi An, jajanan kaki lima di Saigon: foto-foto berikutnya menantimu.'],
        'hi'      => ['title' => 'वियतनाम में एक हफ़्ता जीतें', 'subtitle' => '7 दिन, आने-जाने की फ़्लाइट्स शामिल।', 'description' => 'हा लॉन्ग बे के चूना-पत्थर के द्वीप, होई आन की लालटेनों वाली शामें, साइगॉन का स्ट्रीट फ़ूड: आपकी अगली फ़ोटो इंतज़ार कर रही हैं।'],
        'ru'      => ['title' => 'Выиграй неделю во Вьетнаме', 'subtitle' => '7 дней, перелёт туда и обратно включён.', 'description' => 'Известняковые острова бухты Халонг, вечера с фонариками в Хойане, уличная еда Сайгона — твои следующие фото уже ждут.'],
        'ar'      => ['title' => 'اربح أسبوعًا في فيتنام', 'subtitle' => '7 أيام، تشمل تذاكر الطيران ذهابًا وإيابًا.', 'description' => 'جزر الحجر الجيري في خليج ها لونغ، وأمسيات الفوانيس في هوي آن، وطعام الشارع في سايغون: صورك القادمة بانتظارك.'],
    ];

    // ── Seasons ─────────────────────────────────────────────────────────────

    public static function season(int $id): ?array
    {
        $stmt = Database::pdo()->prepare("SELECT * FROM contest_seasons WHERE id = ?");
        $stmt->execute([$id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::normalizeSeason($r) : null;
    }

    /** @return list<array> newest first */
    public static function seasons(): array
    {
        $rows = Database::pdo()->query("SELECT * FROM contest_seasons ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'normalizeSeason'], $rows);
    }

    private static function normalizeSeason(array $r): array
    {
        $r['id'] = (int) $r['id'];
        foreach (self::SETTINGS as $k) $r[$k] = (int) ($r[$k] ?? 0);
        // The players' goal (the trip "unlocks" at N players): null = no goal, the prize is unconditional.
        $r['prize_threshold_players'] = ($r['prize_threshold_players'] ?? null) !== null && (int) $r['prize_threshold_players'] > 0
            ? (int) $r['prize_threshold_players'] : null;
        $r['is_test'] = DailyProofRepository::bool($r['is_test']);
        $r['paused']  = DailyProofRepository::bool($r['paused']);
        // 2026-12-09 (absent before the migration = as before): the head start's points per rank, the final week's voters.
        $r['headstart_per_rank'] = max(1, $r['headstart_per_rank']);
        $r['final_week_strict_votes'] = DailyProofRepository::bool($r['final_week_strict_votes'] ?? false);
        $r['results_at'] = ($r['results_at'] ?? null) ?: null;
        $r['results_notified_at'] = ($r['results_notified_at'] ?? null) ?: null;
        $r['excluded_countries'] = self::parseCountries($r['excluded_countries'] ?? null);
        // The guessing teaser (2026-12-09, ContestTeaser): its texts decoded; the answer stays here, never in a payload.
        $r['teaser_on'] = DailyProofRepository::bool($r['teaser_on'] ?? false);
        // Before the column exists (deploy before migrate): shown.
        $r['teaser_show'] = DailyProofRepository::bool($r['teaser_show'] ?? true);
        $tz = json_decode((string) ($r['teaser'] ?? ''), true);
        $r['teaser'] = is_array($tz) ? $tz : null;
        $cl = json_decode((string) ($r['teaser_clues'] ?? '[]'), true);
        $r['teaser_clues'] = is_array($cl) ? $cl : [];
        $r['show_on_join'] = DailyProofRepository::bool($r['show_on_join'] ?? false);
        // The early guess bonus (2026-12-14, ContestBonus; absent before the migration = off).
        $r['guess_bonus_on'] = DailyProofRepository::bool($r['guess_bonus_on'] ?? false);
        $r['guess_bonus_points'] = (int) ($r['guess_bonus_points'] ?? 10);
        $r['guess_bonus_deadline'] = ($r['guess_bonus_deadline'] ?? null) ?: null;
        // The invite bonus (2026-12-17, ContestInvites; absent before the migration = off).
        $r['invite_bonus_on'] = DailyProofRepository::bool($r['invite_bonus_on'] ?? false);
        $r['invite_bonus_points'] = (int) ($r['invite_bonus_points'] ?? 10);
        $r['invite_bonus_cap'] = max(1, (int) ($r['invite_bonus_cap'] ?? 5));
        $r['invite_crew_points'] = (int) ($r['invite_crew_points'] ?? 50);
        $prize = json_decode((string) ($r['prize_i18n'] ?? ''), true);
        $r['prize_i18n'] = is_array($prize) && $prize !== [] ? $prize : self::DEFAULT_PRIZE;
        $fb = json_decode((string) ($r['fallback_prize_i18n'] ?? ''), true);
        $r['fallback_prize_i18n'] = is_array($fb) ? array_filter($fb, static fn($v): bool => is_string($v) && trim($v) !== '') : [];
        $tab = json_decode((string) ($r['tab'] ?? ''), true);
        $r['tab'] = is_array($tab) ? $tab : [];
        return $r;
    }

    /**
     * Where a season stands today: draft, upcoming (before its start), season (weeks 1…),
     * final (the final week), over (past its end, results final, not ended yet), ended.
     */
    public static function phase(array $season, ?string $today = null): string
    {
        $today ??= DailyClock::currentDate();
        // The guessing teaser comes first, even on a draft season (2026-12-09): until the answer is revealed.
        if (class_exists('ContestTeaser') && ContestTeaser::active($season)) return 'teaser';
        if ($season['status'] === 'draft') return 'draft';
        if ($season['status'] === 'ended') return 'ended';
        if ($season['status'] === 'archived') return 'archived';
        if ($today < $season['start_date']) return 'upcoming';
        if ($today < $season['final_week_start']) return 'season';
        if ($today <= $season['end_date']) return 'final';
        return 'over';
    }

    public static function isTester(int $seasonId, string $userId): bool
    {
        $stmt = Database::pdo()->prepare("SELECT 1 FROM contest_testers WHERE season_id = ? AND user_id = ?");
        $stmt->execute([$seasonId, $userId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * The season this user sees: a running test season they test first, else the running
     * real season. A paused season is hidden. Null = none.
     */
    public static function visibleFor(?string $userId): ?array
    {
        $pdo = Database::pdo();
        // Running (not paused), or ended less than ENDED_VISIBLE_DAYS after its end date (the winner screen) while no
        // other season of its kind is running (2026-12-01: a paused or not-yet-started new season no longer lets the
        // previous winner screen come back). Archived and draft seasons never show. At most one season is returned.
        $live = "((s.status = 'running' AND NOT s.paused) OR (s.status = 'ended' AND s.end_date >= ?::date - " . self::ENDED_VISIBLE_DAYS . "
                  AND NOT EXISTS (SELECT 1 FROM contest_seasons o WHERE o.id <> s.id AND o.is_test = s.is_test AND o.status = 'running'))
                  -- The guessing teaser (2026-12-09): a draft season shows while its teaser runs (not revealed yet).
                  OR (s.teaser_on AND s.status = 'draft' AND NOT s.paused
                      AND NOT (s.teaser_answer_confirmed_at IS NOT NULL AND s.teaser_reveal_at IS NOT NULL AND s.teaser_reveal_at <= now())))";
        $today = DailyClock::currentDate();
        if ($userId !== null) {
            $stmt = $pdo->prepare("
                SELECT s.* FROM contest_seasons s JOIN contest_testers t ON t.season_id = s.id AND t.user_id = ?
                WHERE s.is_test AND {$live} ORDER BY (s.status = 'running') DESC, s.id DESC LIMIT 1
            ");
            $stmt->execute([$userId, $today]);
            if ($r = $stmt->fetch(PDO::FETCH_ASSOC)) return self::normalizeSeason($r);
        }
        $stmt = $pdo->prepare("SELECT s.* FROM contest_seasons s WHERE NOT s.is_test AND {$live} ORDER BY (s.status = 'running') DESC, s.id DESC LIMIT 1");
        $stmt->execute([$today]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::normalizeSeason($r) : null;
    }

    /** A dev build of the app (it sends X-App-Build: dev). */
    public static function isDevBuild(): bool
    {
        return strtolower(trim((string) ($_SERVER['HTTP_X_APP_BUILD'] ?? ''))) === 'dev';
    }

    /**
     * Why this user cannot join this season (null = they can): closed, excluded (review,
     * demo, fake, hidden from rankings, deleted), tester (testers never join a real season),
     * not_tester (a test season), dev_build (a dev build joins only a test season), not_started
     * (the Upcoming phase: nothing is playable for the contest yet, the apps offer "Notify me").
     */
    public static function joinBlock(array $season, string $userId, bool $devBuild): ?string
    {
        if ($season['status'] !== 'running' || $season['paused'] || DailyClock::currentDate() > $season['end_date']) return 'closed';
        $stmt = Database::pdo()->prepare("
            SELECT (deleted_at IS NOT NULL OR is_review OR is_demo OR is_fake OR (hidden_from_rankings AND NOT ?::boolean)) AS excluded,
                   EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = users.id) AS tester
            FROM users WHERE id = ?
        ");
        $stmt->execute([$season['is_test'] ? 'true' : 'false', $userId]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$u || DailyProofRepository::bool($u['excluded'])) return 'excluded';
        $notStarted = DailyClock::currentDate() < $season['start_date'] ? 'not_started' : null;
        if ($season['is_test']) {
            return self::isTester($season['id'], $userId) ? $notStarted : 'not_tester';
        }
        if (DailyProofRepository::bool($u['tester'])) return 'tester';
        if ($devBuild) return 'dev_build';
        return $notStarted;
    }

    public static function participant(int $seasonId, string $userId): ?array
    {
        $stmt = Database::pdo()->prepare("SELECT * FROM contest_participants WHERE season_id = ? AND user_id = ?");
        $stmt->execute([$seasonId, $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Join (once): 18+, a country, the rules accepted. Returns 'joined' or 'already';
     * throws InvalidArgumentException with the block reason or invalid_* code.
     */
    public static function join(array $season, string $userId, array $body, bool $devBuild): string
    {
        if (self::participant($season['id'], $userId) !== null) return 'already';
        if (($why = self::joinBlock($season, $userId, $devBuild)) !== null) throw new InvalidArgumentException($why);
        if (($body['ageConfirmed'] ?? null) !== true) throw new InvalidArgumentException('invalid_age');
        if (($body['rulesAccepted'] ?? null) !== true) throw new InvalidArgumentException('invalid_rules');
        $country = strtoupper(trim((string) ($body['country'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) throw new InvalidArgumentException('invalid_country');
        // Excluded countries (2026-12-09): the declared country of residence decides; with a list, the declaration
        // ("18 or older and not living in an excluded country") is required and stored with the list shown.
        $excluded = $season['excluded_countries'] ?? [];
        if (in_array($country, $excluded, true)) throw new InvalidArgumentException('country_excluded');
        $declared = ($body['eligibilityConfirmed'] ?? null) === true;
        if ($excluded !== [] && !$declared) throw new InvalidArgumentException('invalid_eligibility');

        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("SELECT invited_by_user_id FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $ref  = $stmt->fetchColumn() ?: null;
        $ins  = $pdo->prepare("
            INSERT INTO contest_participants (season_id, user_id, age_confirmed, country, rules_accepted_at, rules_version, referred_by, install_id,
                                              eligibility_declared_at, excluded_countries_shown)
            VALUES (?, ?, true, ?, now(), ?, ?, ?, " . ($declared ? 'now()' : 'NULL') . ", ?::text[])
            ON CONFLICT (season_id, user_id) DO NOTHING
        ");
        $ins->execute([$season['id'], $userId, $country, self::rulesVersion($season['id']), $ref, Invites::installId(),
                       $declared ? self::pgArray($excluded) : null]);
        self::forget($season['id']);
        return $ins->rowCount() === 1 ? 'joined' : 'already';
    }

    // ── Standings ───────────────────────────────────────────────────────────

    /**
     * The regular points a campaign adds up, by group: the score_events the permanent scoring wrote
     * (DailyPoints), read only. The perfect-week bonus is NOT one of them (2026-11-26): it keeps its +30
     * in the game and its rankings, never in the campaign (neither the ranking before the final week,
     * which sets the head start, nor the final week). The 'week' group stays in the payloads at 0 for
     * older apps.
     */
    public const KIND_GROUPS = ['daily_proof' => 'play', 'daily_top1' => 'podium', 'daily_top2' => 'podium', 'daily_top3' => 'podium',
                                'daily_top10' => 'podium',
                                'friend_joined' => 'friends', 'crew_bonus' => 'friends'];

    /**
     * The standings of a season. Ended with a frozen snapshot: the snapshot, never recomputed. Else cached
     * (30 s, 5 min in the 'over' phase), one rebuild at a time per server, the stale copy served meanwhile;
     * the head-start frozen first when it is due.
     */
    public static function standings(array $season): array
    {
        if (in_array($season['status'], ['ended', 'archived'], true) && ($final = self::finalStandings((int) $season['id'])) !== null) {
            return $final['standings'];
        }
        if ($season['headstart_frozen_at'] === null && in_array(self::phase($season), ['final', 'over', 'ended'], true)) {
            self::freezeHeadstart($season);
            $season = self::season($season['id']) ?? $season;
        }
        $ttl = self::phase($season) === 'over' ? self::OVER_CACHE_TTL : self::CACHE_TTL;
        return Cache::rememberShared(self::cacheKey($season['id']), $ttl, static fn(): array => self::build($season))
            ?? self::build($season);
    }

    /** The standings computed now from the database, no cache ($today: the "previous" ranks' day, default the current one). */
    public static function build(array $season, ?string $today = null): array
    {
        [$participants, $totals, $headstart] = self::load($season, $today ?? DailyClock::currentDate());
        return self::rank($season, $participants, $totals, $headstart);
    }

    public static function forget(int $seasonId): void
    {
        Cache::forget(self::cacheKey($seasonId));
    }

    public static function cacheKey(int $seasonId): string
    {
        return "contest_standings_v4_{$seasonId}";
    }

    /** SQL shared by the standings and the admin: the accounts that never count. */
    private static function excludedSql(string $alias, bool $test): string
    {
        $x = "{$alias}.is_review OR {$alias}.is_demo OR {$alias}.is_fake";
        return $test ? $x : "{$x} OR {$alias}.hidden_from_rankings";
    }

    /** The participants in the standings (+ the challenge day they joined): excluded accounts and, in a real season, testers left out. */
    private static function participants(array $season): array
    {
        $test = $season['is_test'];
        $stmt = Database::pdo()->prepare("
            SELECT cp.user_id, cp.joined_at, cp.disqualified, cp.dq_reason, cp.country,
                   u.username, u.display_name, u.profile_thumb_photo_url AS thumb, u.email_verified_at IS NOT NULL AS email_verified,
                   u.created_at AS account_created
            FROM contest_participants cp JOIN users u ON u.id = cp.user_id
            WHERE cp.season_id = ? AND u.deleted_at IS NULL AND NOT (" . self::excludedSql('u', $test) . ")
            " . ($test ? '' : "AND NOT EXISTS (SELECT 1 FROM contest_testers t WHERE t.user_id = cp.user_id)") . "
            " . self::countryOkSql($season, 'cp.country') . "
        ");
        $stmt->execute([$season['id']]);
        $participants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($participants as &$p) {
            try {
                $p['join_date'] = DailyClock::currentDate(new DateTimeImmutable((string) $p['joined_at']));
            } catch (\Throwable) {
                $p['join_date'] = $season['start_date'];
            }
        }
        unset($p);
        return $participants;
    }

    /**
     * Participants, their totals (summed in SQL: one row per participant, whatever the number of points,
     * photos and likes), the frozen head-start. Same rules as aggregate() on raw rows: the season's challenge
     * dates only, from the day each player joined; invalidated photos and likes and excluded voters left out.
     */
    private static function load(array $season, string $today): array
    {
        $pdo          = Database::pdo();
        $participants = self::participants($season);
        $totals       = [];
        // Only a participant whose email is confirmed has points counted (security audit H3); the others stay listed at 0
        // until they confirm (the app asks them: overview()'s me.emailVerified).
        // The rule can be switched off (Admin › Launch Season, AppConfig::contestEmailRequired): then every participant counts.
        $required = AppConfig::contestEmailRequired();
        $counting = array_values(array_filter($participants, static fn(array $p): bool => !$required || filter_var($p['email_verified'] ?? false, FILTER_VALIDATE_BOOL)));
        if ($counting !== []) {
            [$sql, $params] = self::totalsQuery($season, $counting, $today);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $t = self::emptyTotals();
                foreach (['season', 'final'] as $part) {
                    foreach (array_keys(self::ZERO_BY) as $group) $t[$part . 'By'][$group] = (int) ($r["{$part}_{$group}"] ?? 0);
                    $t[$part . 'Points']                 = (int) ($r["{$part}_points"] ?? 0);
                    $t['prev' . ucfirst($part) . 'Points'] = (int) ($r["prev_{$part}_points"] ?? 0);
                    $t[$part . 'Reached']                = (int) ($r["{$part}_reached"] ?? 0);
                }
                $t['photos']      = (int) ($r['photos'] ?? 0);
                $t['seasonPhotos'] = (int) ($r['season_photos'] ?? 0);
                $t['days']        = (int) ($r['days'] ?? 0);
                $t['seasonLikes'] = (int) ($r['season_likes'] ?? 0);
                $t['finalLikes']  = (int) ($r['final_likes'] ?? 0);
                $t['allLikes']    = (int) ($r['all_likes'] ?? 0);
                $totals[(string) $r['participant_id']] = $t;   // (evt.user_id is NULL for a player with no points)
            }
        }

        // The early guess bonus (2026-12-14): season points from day one. Granted (recorded) a confirmed email or not,
        // one per device, never for internal, review, demo, fake or hidden accounts (ContestBonus); counted like the photo
        // points, once the email is confirmed (2026-12-20, owner: unconfirmed accounts now post photos).
        $bonus = class_exists('ContestBonus') ? ContestBonus::forSeason((int) $season['id']) : [];
        foreach ($counting as $p) {
            $id = (string) $p['user_id'];
            if (isset($bonus[$id]) && !self::bonusInvalidated((int) $season['id'], $id)) {
                $totals[$id] ??= self::emptyTotals();
                $totals[$id]['bonus'] = $bonus[$id];
            }
        }

        // The invite bonus (2026-12-17, ContestInvites): counted like the early guess bonus, once the inviter's email is
        // confirmed (2026-12-20); the friends themselves must be qualified (ContestInvites::counted).
        $invites = class_exists('ContestInvites') ? ContestInvites::forSeason($season) : [];
        foreach ($counting as $p) {
            $id = (string) $p['user_id'];
            if (isset($invites[$id])) {
                $totals[$id] ??= self::emptyTotals();
                $totals[$id]['invite'] = $invites[$id];
            }
        }

        $stmt = $pdo->prepare("SELECT user_id, points FROM contest_headstart WHERE season_id = ?");
        $stmt->execute([$season['id']]);
        $headstart = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

        return [$participants, $totals, $headstart];
    }

    /**
     * A QUALIFIED account (security audit H3): what the contest counts likes and invites from. A confirmed email, at least
     * MIN_ACCOUNT_DAYS old (users.created_at is a unix timestamp), not an excluded account, and a device id fixed the first
     * time it was seen (users.first_install_id) that no other account has. A web-only account has no device id: it can
     * still play and earn its own points, its likes and its sign-up as someone's friend don't count for the contest.
     */
    public static function qualifiedSql(string $u): string
    {
        return "(" . (AppConfig::contestEmailRequired() ? "{$u}.email_verified_at IS NOT NULL AND " : '') . "{$u}.deleted_at IS NULL AND NOT (" . self::excludedSql($u, false) . ")"
            . " AND {$u}.created_at < extract(epoch from now())::bigint - " . (self::MIN_ACCOUNT_DAYS * 86400)
            . " AND coalesce({$u}.first_install_id, '') <> ''"
            . " AND NOT EXISTS (SELECT 1 FROM users o WHERE o.first_install_id = {$u}.first_install_id AND o.id <> {$u}.id))";
    }

    /** An account must be this old (days) for its likes and its sign-up as a friend to count for the contest. */
    public const MIN_ACCOUNT_DAYS = 3;

    /**
     * The totals query of load() and its parameters (also what the equivalence check runs). @internal
     * Security audit H3, the contest's own counting (the game's points and rankings are unchanged):
     * - podium points are recomputed: each closed day's world top 3 (DailyResults' rule: most likes, then the earliest
     *   posted, then the id; MIN_VOTES_TO_WIN; podium_min_photos pays only the first on a small day) counting only
     *   likes from qualified accounts, worth Scoring::points('daily_topN');
     * - the regular friend_joined / crew_bonus points are not counted (2026-12-17): the invite bonus has its own records
     *   (ContestInvites), added in load() like the early guess bonus;
     * - likes (the tie-break) only from qualified accounts.
     */
    public static function totalsQuery(array $season, array $participants, string $today): array
    {
        $kinds = ['daily_proof'];
        $in    = implode(',', array_fill(0, count($kinds), '?'));
        $sums  = [];
        $args  = [];
        foreach (['season' => 'ev.is_season', 'final' => 'NOT ev.is_season'] as $part => $cond) {
            foreach (array_keys(self::ZERO_BY) as $group) {
                $of = array_keys(array_filter(self::KIND_GROUPS, static fn(string $g): bool => $g === $group));
                if ($of === []) {
                    $sums[] = "0 AS {$part}_{$group}";
                    continue;
                }
                $sums[] = "coalesce(sum(ev.points) FILTER (WHERE {$cond} AND ev.kind IN (" . implode(',', array_fill(0, count($of), '?')) . ")), 0) AS {$part}_{$group}";
                array_push($args, ...$of);
            }
            $sums[] = "coalesce(sum(ev.points) FILTER (WHERE {$cond}), 0) AS {$part}_points";
            $sums[] = "coalesce(sum(ev.points) FILTER (WHERE {$cond} AND ev.challenge_date < ?::date), 0) AS prev_{$part}_points";
            $args[] = $today;
            $sums[] = "coalesce(max(ev.at) FILTER (WHERE {$cond}), 0) AS {$part}_reached";
        }
        $qv = self::qualifiedSql('vu');
        [$strict, $strictArgs] = self::finalVoterSql($season, 'vu', 'dc');
        $sql = "
            WITH p AS (
                SELECT * FROM unnest(string_to_array(?, ','), string_to_array(?, ',')::date[]) AS p(user_id, join_date)
            ),
            eb AS (
                SELECT se.user_id, se.kind, se.points, se.subject_user_id, extract(epoch FROM se.created_at)::bigint AS at,
                       dc.challenge_date, dc.challenge_date < ?::date AS is_season
                FROM p
                JOIN score_events se     ON se.user_id = p.user_id
                JOIN daily_challenges dc ON dc.id = se.daily_challenge_id
                WHERE se.kind IN ({$in}) AND dc.challenge_date BETWEEN ?::date AND ?::date AND dc.challenge_date >= p.join_date
                  AND (se.daily_proof_id IS NULL OR NOT EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = ?
                       AND ci.kind = 'photo' AND ci.target_id = se.daily_proof_id AND ci.undone_at IS NULL))
            ),
            qvotes AS (
                SELECT v.proof_id, count(*) AS n
                FROM daily_votes v
                JOIN users vu            ON vu.id = v.voter_user_id
                JOIN daily_proofs dp     ON dp.id = v.proof_id
                JOIN daily_challenges dc ON dc.id = dp.challenge_id
                WHERE dc.challenge_date BETWEEN ?::date AND ?::date AND {$qv}{$strict}
                  AND NOT EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = ? AND ci.kind = 'vote'
                                  AND ci.target_id = v.id::text AND ci.undone_at IS NULL)
                GROUP BY v.proof_id
            ),
            cand AS (
                SELECT dp.id, dp.user_id, dc.challenge_date, coalesce(qvotes.n, 0) AS n,
                       row_number() OVER (PARTITION BY dp.challenge_id ORDER BY coalesce(qvotes.n, 0) DESC, dp.created_at, dp.id) AS rk,
                       count(*) OVER (PARTITION BY dp.challenge_id) AS photos
                FROM daily_proofs dp
                JOIN daily_challenges dc ON dc.id = dp.challenge_id
                JOIN users u             ON u.id = dp.user_id
                LEFT JOIN qvotes         ON qvotes.proof_id = dp.id
                WHERE dc.challenge_date BETWEEN ?::date AND ?::date AND dc.challenge_date < ?::date
                  AND dp.moderation_status = 'approved' AND NOT dp.is_demo AND NOT dp.is_seed AND NOT dp.is_suggestion
                  AND NOT u.is_demo AND NOT u.hidden_from_rankings AND NOT u.is_review
                  AND NOT EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = ? AND ci.kind = 'photo'
                                  AND ci.target_id = dp.id AND ci.undone_at IS NULL)
            ),
            ev AS (
                SELECT eb.user_id, eb.kind, eb.points, eb.at, eb.challenge_date, eb.is_season FROM eb
                WHERE eb.kind = 'daily_proof'
                UNION ALL
                SELECT c.user_id, CASE WHEN c.rk <= 3 THEN 'daily_top' || c.rk ELSE 'daily_top10' END,
                       (CASE c.rk WHEN 1 THEN ? WHEN 2 THEN ? WHEN 3 THEN ? ELSE ? END)::int,
                       extract(epoch FROM (c.challenge_date + 1)::timestamp)::bigint, c.challenge_date, c.challenge_date < ?::date
                FROM cand c JOIN p ON p.user_id = c.user_id
                -- The day's top 10 (2026-12-09): 1-3 as before; 4-10 pay daily_top10 on a day with top10_min_photos photos
                -- (and only when the whole podium pays, like the game's DailyPoints).
                WHERE c.rk <= 10 AND c.n >= ? AND c.challenge_date >= p.join_date
                  AND (c.rk = 1 OR (c.rk <= 3 AND c.photos >= ?) OR (c.rk > 3 AND c.photos >= ? AND ?::int > 0 AND c.photos >= ?))
            ),
            evt AS (SELECT ev.user_id, " . implode(', ', $sums) . " FROM ev GROUP BY ev.user_id),
            ph AS (
                SELECT dp.id, dp.user_id, dc.challenge_date, dc.challenge_date < ?::date AS is_season
                FROM p
                JOIN daily_proofs dp     ON dp.user_id = p.user_id
                JOIN daily_challenges dc ON dc.id = dp.challenge_id
                WHERE dc.challenge_date BETWEEN ?::date AND ?::date AND dc.challenge_date >= p.join_date
                  AND dp.moderation_status = 'approved' AND NOT dp.is_demo AND NOT dp.is_seed AND NOT dp.is_suggestion
                  AND NOT EXISTS (SELECT 1 FROM contest_invalidations ci WHERE ci.season_id = ? AND ci.kind = 'photo'
                                  AND ci.target_id = dp.id AND ci.undone_at IS NULL)
            ),
            likes AS (
                SELECT ph.id AS proof_id, coalesce(qvotes.n, 0) AS n FROM ph LEFT JOIN qvotes ON qvotes.proof_id = ph.id
            ),
            pht AS (
                SELECT ph.user_id, count(*) AS photos, count(*) FILTER (WHERE ph.is_season) AS season_photos,
                       count(DISTINCT ph.challenge_date) AS days,
                       coalesce(sum(l.n) FILTER (WHERE ph.is_season), 0)     AS season_likes,
                       coalesce(sum(l.n) FILTER (WHERE NOT ph.is_season), 0) AS final_likes,
                       coalesce(sum(l.n), 0)                                 AS all_likes
                FROM ph LEFT JOIN likes l ON l.proof_id = ph.id
                GROUP BY ph.user_id
            )
            SELECT evt.*, p.user_id AS participant_id, pht.photos, pht.season_photos, pht.days, pht.season_likes, pht.final_likes, pht.all_likes
            FROM p LEFT JOIN evt ON evt.user_id = p.user_id LEFT JOIN pht ON pht.user_id = p.user_id
        ";
        $fws = (string) $season['final_week_start'];
        $sid = $season['id'];
        $start = $season['start_date'];
        $end = $season['end_date'];
        $minPhotos = (int) Scoring::switch('podium_min_photos');
        return [$sql, array_merge(
            [implode(',', array_column($participants, 'user_id')), implode(',', array_column($participants, 'join_date'))],
            [$fws], $kinds, [$start, $end, $sid],                                  // eb
            [$start, $end], $strictArgs, [$sid],                                    // qvotes
            [$start, $end, $today, $sid],                                           // cand (closed days only)
            [Scoring::points('daily_top1'), Scoring::points('daily_top2'), Scoring::points('daily_top3'), Scoring::points('daily_top10'), $fws,
             DailyResults::MIN_VOTES_TO_WIN, $minPhotos, $minPhotos, Scoring::points('daily_top10'), (int) Scoring::switch('top10_min_photos')],   // ev
            $args,                                                                  // evt
            [$fws, $start, $end, $sid],                                             // ph
        )];
    }

    /** The point groups of a player's breakdown. */
    private const ZERO_BY = ['play' => 0, 'podium' => 0, 'week' => 0, 'friends' => 0];

    private static function emptyTotals(): array
    {
        return ['photos' => 0, 'seasonPhotos' => 0, 'days' => 0, 'seasonLikes' => 0, 'finalLikes' => 0, 'allLikes' => 0,
                'seasonBy' => self::ZERO_BY, 'finalBy' => self::ZERO_BY, 'seasonPoints' => 0, 'finalPoints' => 0,
                'prevSeasonPoints' => 0, 'prevFinalPoints' => 0, 'seasonReached' => 0, 'finalReached' => 0, 'bonus' => 0, 'invite' => 0];
    }

    /**
     * The standings from raw rows (pure: ContestTest drives it): aggregate() then rank().
     *
     * @param list<array>        $participants user_id, joined_at, join_date (Y-m-d), disqualified (+ display fields)
     * @param list<array>        $events       user_id, kind, points, at (unix), date (the challenge's Y-m-d)
     * @param list<array>        $photos       id, user_id, date (Y-m-d), votes (valid likes)
     * @param array<string,int>  $headstart    user_id => points (frozen)
     * @param string|null        $today        the current challenge date: points of today's challenge and later
     *                                         are left out of the "previous" ranks (the movement arrows)
     * @return array{rows: array<string,array>, season: list<string>, final: list<string>, counter: array, totals: array}
     */
    public static function compute(array $season, array $participants, array $events, array $photos, array $headstart, ?string $today = null): array
    {
        return self::rank($season, $participants, self::aggregate($season, $participants, $events, $photos, $today), $headstart);
    }

    /** Raw rows → each participant's totals (what load() sums in SQL). */
    public static function aggregate(array $season, array $participants, array $events, array $photos, ?string $today = null): array
    {
        $fws    = (string) $season['final_week_start'];
        $totals = [];
        $join   = [];
        foreach ($participants as $p) {
            $id = (string) $p['user_id'];
            $totals[$id] = self::emptyTotals() + ['dates' => []];
            $join[$id]   = (string) ($p['join_date'] ?? $season['start_date']);
        }
        foreach ($photos as $ph) {
            $id = (string) $ph['user_id'];
            if (!isset($totals[$id]) || (string) $ph['date'] < $join[$id]) continue;
            $likes = (int) $ph['votes'];
            $totals[$id][(string) $ph['date'] < $fws ? 'seasonLikes' : 'finalLikes'] += $likes;
            $totals[$id]['allLikes'] += $likes;
            $totals[$id]['photos']++;
            if ((string) $ph['date'] < $fws) $totals[$id]['seasonPhotos']++;
            $totals[$id]['dates'][(string) $ph['date']] = true;
        }
        foreach ($events as $e) {
            $id = (string) $e['user_id'];
            $group = self::KIND_GROUPS[(string) $e['kind']] ?? null;
            if ($group === null || !isset($totals[$id]) || (string) $e['date'] < $join[$id]) continue;
            $part = (string) $e['date'] < $fws ? 'season' : 'final';
            // The regular friend / crew points never count (2026-12-17): the invite bonus has its own records (ContestInvites).
            if ($group === 'friends') continue;
            $pts  = (int) $e['points'];
            $totals[$id][$part . 'By'][$group] += $pts;
            $totals[$id][$part . 'Points'] += $pts;
            $totals[$id][$part . 'Reached'] = max($totals[$id][$part . 'Reached'], (int) $e['at']);
            if ($today === null || (string) $e['date'] < $today) $totals[$id]['prev' . ucfirst($part) . 'Points'] += $pts;
        }
        foreach ($totals as &$t) {
            $t['days'] = count($t['dates']);
            unset($t['dates']);
        }
        unset($t);
        return $totals;
    }

    /** Participants + their totals + the head-start → the rows, both rankings, the counter. */
    public static function rank(array $season, array $participants, array $totals, array $headstart): array
    {
        $rows = [];
        foreach ($participants as $p) {
            $id = (string) $p['user_id'];
            $t  = $totals[$id] ?? self::emptyTotals();
            $rows[$id] = [
                'userId' => $id, 'username' => $p['username'] ?? null, 'displayName' => $p['display_name'] ?? null,
                'thumb' => $p['thumb'] ?? null, 'country' => $p['country'] ?? null,
                'joinedAt' => (string) $p['joined_at'], 'accountCreated' => (int) ($p['account_created'] ?? 0), 'joinDate' => (string) ($p['join_date'] ?? $season['start_date']),
                'disqualified' => DailyProofRepository::bool($p['disqualified'] ?? false), 'dqReason' => $p['dq_reason'] ?? null,
                'photos' => $t['photos'], 'seasonPhotos' => $t['seasonPhotos'], 'seasonLikes' => $t['seasonLikes'], 'finalLikes' => $t['finalLikes'], 'allLikes' => $t['allLikes'],
                'seasonBy' => $t['seasonBy'], 'finalBy' => $t['finalBy'], 'seasonPoints' => $t['seasonPoints'], 'finalPoints' => $t['finalPoints'],
                'prevSeasonPoints' => $t['prevSeasonPoints'], 'prevFinalPoints' => $t['prevFinalPoints'],
                'seasonReached' => $t['seasonReached'], 'finalReached' => $t['finalReached'],
                'headstart' => (int) ($headstart[$id] ?? 0),
                'bonus' => (int) ($t['bonus'] ?? 0),
                'invite' => (int) ($t['invite'] ?? 0),
                'days' => $t['days'],
            ];
        }

        $threshold = (int) $season['prize_threshold_photos'];
        $finalMin  = (int) ($season['final_week_min_photos'] ?? 0);
        $metGoal = [];
        foreach ($rows as &$r) {
            $r['finalPoints']     += $r['headstart'];
            $r['prevFinalPoints'] += $r['headstart'];
            // The early guess bonus (2026-12-14): in the season points from day one; never in the "first to reach" time.
            $r['seasonPoints']     += $r['bonus'];
            $r['prevSeasonPoints'] += $r['bonus'];
            // The invite bonus (2026-12-17): the same, shown in the breakdown's friends group.
            $r['seasonPoints']       += $r['invite'];
            $r['prevSeasonPoints']   += $r['invite'];
            $r['seasonBy']['friends'] += $r['invite'];
            if (!$r['disqualified'] && $r['photos'] >= $threshold) $metGoal[] = (string) $r['userId'];
            // The final week: final_week_min_photos approved photos before it (0 = everyone in the race).
            $r['finalEligible'] = !$r['disqualified'] && self::meetsFinalMin($r['seasonPhotos'], $finalMin);
        }
        unset($r);

        // Only players with points are ranked. Ties: most likes on the phase's photos, then the first to the score.
        $order = static function (string $points, string $likes, string $reached) use ($rows): array {
            // The final week ranks only the players qualified for it.
            // A player with the early guess bonus is ranked only after their first approved photo (owner, 2026-12-14).
            $ids = array_keys(array_filter($rows, static fn(array $r): bool => !$r['disqualified'] && $r[$points] > 0
                && ($r['bonus'] + $r['invite'] === 0 || $r['photos'] > 0)
                && ($points === 'seasonPoints' || $points === 'prevSeasonPoints' || $r['finalEligible'])));
            usort($ids, static function ($x, $y) use ($rows, $points, $likes, $reached): int {
                $a = $rows[$x]; $b = $rows[$y];
                // Last resorts (2026-12-07): the earliest to join the contest, then the earliest account; the id only if both are equal.
                return [$b[$points], $b[$likes], $a[$reached] ?: PHP_INT_MAX, self::joinTs($a), $a['accountCreated'] ?: PHP_INT_MAX, (string) $x]
                   <=> [$a[$points], $a[$likes], $b[$reached] ?: PHP_INT_MAX, self::joinTs($b), $b['accountCreated'] ?: PHP_INT_MAX, (string) $y];
            });
            return array_map('strval', $ids);
        };
        $seasonOrder = $order('seasonPoints', 'seasonLikes', 'seasonReached');
        $finalOrder  = $order('finalPoints', 'finalLikes', 'finalReached');
        $prevSeason  = $order('prevSeasonPoints', 'seasonLikes', 'seasonReached');
        $prevFinal   = $order('prevFinalPoints', 'finalLikes', 'finalReached');
        foreach ($rows as &$r) { $r['seasonRank'] = $r['finalRank'] = $r['prevSeasonRank'] = $r['prevFinalRank'] = null; }
        unset($r);
        foreach ($seasonOrder as $i => $id) $rows[$id]['seasonRank'] = $i + 1;
        foreach ($finalOrder as $i => $id)  $rows[$id]['finalRank']  = $i + 1;
        foreach ($prevSeason as $i => $id)  $rows[$id]['prevSeasonRank'] = $i + 1;
        foreach ($prevFinal as $i => $id)   $rows[$id]['prevFinalRank']  = $i + 1;

        // The players' goal: with one, "on board" = players with their boarding pass (the photos); without
        // one (null), everyone in the race is on board and the prize is unconditional (reached).
        $goal = ($season['prize_threshold_players'] ?? null) !== null && (int) $season['prize_threshold_players'] > 0 ? (int) $season['prize_threshold_players'] : null;
        $inRace = array_filter($rows, static fn(array $r): bool => !$r['disqualified']);
        // The players' goal counter (2026-12-24, owner): banned, test sign-ups, the team and a second account on a phone
        // don't count (ContestCounter); nobody is disqualified for it.
        $notCounted = [];
        if ($metGoal && class_exists('ContestCounter')) {
            try {
                $cc = ContestCounter::load((int) $season['id'], $metGoal);
                $notCounted = ContestCounter::reasons($cc['players'], $cc['banned'], $cc['test'], $cc['choices']);
            } catch (\Throwable) {}
        }
        $qualified = count($metGoal) - count(array_intersect_key($notCounted, array_flip($metGoal)));
        $onBoard = $goal === null ? count($inRace) : $qualified;
        // The latest players on board (the stacked avatars): photos only, newest first.
        $recent = array_filter($inRace, static fn(array $r): bool => !empty($r['thumb']) && ($goal === null || ($r['photos'] >= $threshold && !isset($notCounted[$r['userId']]))));
        usort($recent, static fn(array $a, array $b): int => strcmp($b['joinedAt'], $a['joinedAt']));
        $recent = array_map(static fn(array $r): array => ['userId' => $r['userId'], 'name' => $r['username'] ?? $r['displayName'],
            'photoUrl' => class_exists('R2Uploader') ? R2Uploader::thumbProxy($r['thumb']) : $r['thumb']], array_slice($recent, 0, 5));
        return [
            'rows'    => $rows,
            'season'  => $seasonOrder,
            'final'   => $finalOrder,
            // threshold: 0 when there's no goal (older apps read it as reached).
            // The boarding pass's seat: everyone in the race has one, by the order they joined; the next one is free.
            'counter' => ['players' => $onBoard, 'threshold' => $goal ?? 0, 'goal' => $goal, 'photos' => $threshold, 'seatNext' => count($inRace) + 1,
                          'finalPhotos' => $finalMin, 'lastJoinDate' => self::lastJoinDate($season),
                          'reached' => $goal === null || $qualified >= $goal, 'showFrom' => (int) ($season['seats_show_from'] ?? 0),
                          // 2026-12-07: the live count's thresholds: say the number from countFrom (Admin, default 10), the bar from showFrom (default 50).
                          'countFrom' => (int) ($season['count_show_from'] ?? 10),
                          'recent' => $recent],
            'totals'  => ['participants' => count($rows), 'photos' => array_sum(array_column($rows, 'photos'))],
        ];
    }

    /** Admin revoked this account's early guess bonus (contest_invalidations kind 'bonus', target = the user id). */
    private static function bonusInvalidated(int $seasonId, string $userId): bool
    {
        $st = Database::pdo()->prepare("SELECT 1 FROM contest_invalidations WHERE season_id = ? AND kind = 'bonus' AND target_id = ? AND undone_at IS NULL");
        $st->execute([$seasonId, $userId]);
        return $st->fetchColumn() !== false;
    }

    /** A row's contest join time (unix), for the ties; unknown last. */
    private static function joinTs(array $r): int
    {
        $t = strtotime((string) ($r['joinedAt'] ?? ''));
        return $t === false ? PHP_INT_MAX : $t;
    }

    /** The season ranking's players who may get a head start: the ones qualified for the final week, in order. */
    public static function headstartOrder(array $seasonOrder, array $rows): array
    {
        return array_values(array_filter($seasonOrder, static fn($id): bool => !empty($rows[$id]['finalEligible'])));
    }

    // ── The final week's photo requirement (2026-12-07) ──────────────────────

    /** Enough photos before the final week? $min 0 = no requirement. */
    public static function meetsFinalMin(int $seasonPhotos, int $min): bool
    {
        return $min <= 0 || $seasonPhotos >= $min;
    }

    /**
     * The last challenge date a player can join on and still reach $min photos before the final week: one photo a
     * day at most, the join day included, so final_week_start - $min days. Null without a requirement.
     */
    public static function lastJoinDate(array $season): ?string
    {
        $min = (int) ($season['final_week_min_photos'] ?? 0);
        if ($min <= 0 || empty($season['final_week_start'])) return null;
        return (new DateTimeImmutable((string) $season['final_week_start'] . ' 12:00:00', new DateTimeZone('UTC')))
            ->modify("-{$min} days")->format('Y-m-d');
    }

    /**
     * The days on which a NEW player can still join and reach the final week's photos: from the start to the last day to
     * join, both included (0 = nobody can; null = no requirement). The admin warns below JOIN_WINDOW_MIN.
     */
    public const JOIN_WINDOW_MIN = 14;
    public static function joinWindowDays(array $season): ?int
    {
        $last = self::lastJoinDate($season);
        if ($last === null || empty($season['start_date'])) return null;
        return $last < (string) $season['start_date'] ? 0 : self::daysBetween((string) $season['start_date'], $last) + 1;
    }

    /** Challenge days from $from to the day before $to (Y-m-d), 0 when none. */
    public static function daysBetween(string $from, string $to): int
    {
        return max(0, (int) round((strtotime($to . ' 12:00:00 UTC') - strtotime($from . ' 12:00:00 UTC')) / 86400));
    }

    /**
     * Where a player stands for the final week (pure; ContestTest). $today: the current challenge date;
     * $postedToday: they already have a photo on today's challenge (posted, approved or pending).
     * state: none (no requirement) / ok (qualified) / open (photos to go, still possible) / tight (photos to go
     * = days left: one a day from now) / impossible (can't make it before the final week) / out (the final week
     * started without them).
     * @return array{state: string, min: int, photos: int, toGo: int, daysLeft: int}
     */
    public static function finalStatus(array $season, int $seasonPhotos, string $today, bool $postedToday): array
    {
        $min = (int) ($season['final_week_min_photos'] ?? 0);
        $fws = (string) $season['final_week_start'];
        $toGo = max(0, $min - $seasonPhotos);
        // Days on which a counted photo can still be posted: from today (or the start), to the day before the final week.
        $from = max($today, (string) $season['start_date']);
        $days = $today >= $fws ? 0 : self::daysBetween($from, $fws) - ($postedToday && $from === $today ? 1 : 0);
        $days = max(0, $days);
        $state = match (true) {
            $min <= 0          => 'none',
            $toGo === 0        => 'ok',
            $today >= $fws     => 'out',
            $toGo > $days      => 'impossible',
            $toGo === $days    => 'tight',
            default            => 'open',
        };
        return ['state' => $state, 'min' => $min, 'photos' => $seasonPhotos, 'toGo' => $toGo, 'daysLeft' => $days];
    }

    /** Has the player a photo (not rejected) on today's challenge? */
    private static function postedToday(string $userId): bool
    {
        $st = Database::pdo()->prepare("
            SELECT 1 FROM daily_proofs dp JOIN daily_challenges dc ON dc.id = dp.challenge_id
            WHERE dp.user_id = ? AND dc.challenge_date = ? AND dp.moderation_status <> 'rejected'
              AND NOT COALESCE(dp.is_seed, false) AND NOT COALESCE(dp.is_suggestion, false) LIMIT 1
        ");
        $st->execute([$userId, DailyClock::currentDate()]);
        return $st->fetchColumn() !== false;
    }

    /** Head-start of a season rank: N for #1 … 1 for #N (0 outside the top N), times $perRank (2026-12-09; 1 = as before). */
    public static function headstartPoints(int $rank, int $topN, int $perRank = 1): int
    {
        return $rank >= 1 && $rank <= $topN ? ($topN - $rank + 1) * max(1, $perRank) : 0;
    }

    // ── The final week's voters (2026-12-09) ─────────────────────────────────

    /**
     * Does a like count for the contest? (pure; the SQL of finalVoterSql() says the same.) Before the final week, or with
     * final_week_strict_votes off: yes (the qualified-account rule is checked apart). In the final week with it on: only
     * from an account created before the final week's drop with an approved photo dated before the final week.
     * $voterCreated: the account's creation (unix); $voterFirstPhotoDate: its earliest approved photo's challenge date.
     */
    public static function finalVoteCounts(array $season, string $challengeDate, int $voterCreated, ?string $voterFirstPhotoDate): bool
    {
        $fws = (string) $season['final_week_start'];
        if (empty($season['final_week_strict_votes']) || $challengeDate < $fws) return true;
        return $voterCreated < DailyClock::dropAt($fws)->getTimestamp()
            && $voterFirstPhotoDate !== null && $voterFirstPhotoDate < $fws;
    }

    /** finalVoteCounts() as an SQL condition on the voter $u and the voted photo's challenge $c: [' AND …', params], or ['', []]. */
    public static function finalVoterSql(array $season, string $u, string $c): array
    {
        if (empty($season['final_week_strict_votes'])) return ['', []];
        $fws = (string) $season['final_week_start'];
        return ["
                  AND ({$c}.challenge_date < ?::date OR ({$u}.created_at < ?
                       AND EXISTS (SELECT 1 FROM daily_proofs vp JOIN daily_challenges vc ON vc.id = vp.challenge_id
                                   WHERE vp.user_id = {$u}.id AND vc.challenge_date < ?::date AND vp.moderation_status = 'approved'
                                     AND NOT vp.is_demo AND NOT vp.is_seed AND NOT vp.is_suggestion)))",
                [$fws, DailyClock::dropAt($fws)->getTimestamp(), $fws]];
    }

    // ── Excluded countries (2026-12-09) ──────────────────────────────────────

    /** A text[] from Postgres ('{BR,IT}'), an array or a "BR, IT" string → unique upper-case ISO codes (invalid ones dropped). */
    public static function parseCountries(mixed $v): array
    {
        if (is_string($v)) $v = preg_split('/[\s,;{}"]+/', $v, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($v)) return [];
        $out = [];
        foreach ($v as $c) {
            $c = strtoupper(trim((string) $c));
            if (preg_match('/^[A-Z]{2}$/', $c) && !in_array($c, $out, true)) $out[] = $c;
        }
        return $out;
    }

    /** Postgres array literal of ISO codes (validated, so safe to quote). */
    public static function pgArray(array $codes): string
    {
        return '{' . implode(',', self::parseCountries($codes)) . '}';
    }

    /** ' AND <expr> NOT IN (...)' for the season's excluded countries, or '' (the codes are validated ISO codes). */
    public static function countryOkSql(array $season, string $expr): string
    {
        $list = self::parseCountries($season['excluded_countries'] ?? []);
        if ($list === []) return '';
        return " AND coalesce({$expr}, '') NOT IN ('" . implode("', '", $list) . "')";
    }

    /** Where an invited friend lives, as best we know: their declared country in this season, else their home country, else their sign-up IP's. */
    public static function friendCountrySql(array $season, string $u): string
    {
        $sid = (int) $season['id'];
        return "coalesce((SELECT cpf.country FROM contest_participants cpf WHERE cpf.season_id = {$sid} AND cpf.user_id = {$u}.id),
                         upper({$u}.home_country), (SELECT us.country FROM user_signups us WHERE us.user_id = {$u}.id))";
    }

    /** The phone's region from its settings (X-Device-Region, the app since 2026-12-09), else null. */
    public static function deviceRegion(): ?string
    {
        $r = strtoupper(trim((string) ($_SERVER['HTTP_X_DEVICE_REGION'] ?? '')));
        return preg_match('/^[A-Z]{2}$/', $r) ? $r : null;
    }

    /** Where this person seems to live: home country, else the device's region, else the IP's country (Cloudflare). */
    public static function guessedCountry(?string $userId): ?string
    {
        if ($userId !== null) {
            $stmt = Database::pdo()->prepare("SELECT home_country FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $home = strtoupper(trim((string) $stmt->fetchColumn()));
            if (preg_match('/^[A-Z]{2}$/', $home)) return $home;
        }
        return self::deviceRegion() ?? (class_exists('Request') ? Request::country() : null);
    }

    /** The gate: ['country' => 'BR'] when the guessed country is excluded, else null (pure on $guessed). */
    public static function gateFor(array $season, ?string $guessed): ?array
    {
        return $guessed !== null && in_array($guessed, $season['excluded_countries'] ?? [], true) ? ['country' => $guessed] : null;
    }

    private static function countryGate(array $season, ?string $userId): ?array
    {
        if (($season['excluded_countries'] ?? []) === []) return null;
        return self::gateFor($season, self::guessedCountry($userId));
    }

    // ── The result: provisional, then announced (2026-12-09) ─────────────────

    /**
     * The winner may be shown (and the announcement pushed): the season is ended, Admin set and confirmed the winner, and
     * results_at, if set, has come. Otherwise the apps say "We're checking the results".
     */
    public static function announced(array $s, ?int $now = null): bool
    {
        if (empty($s['winner_user_id']) || empty($s['winner_confirmed_at'])) return false;
        if (empty($s['results_at'])) return true;   // as before: shown as soon as Admin confirms
        if (($s['status'] ?? null) !== 'ended') return false;
        return ($now ?? time()) >= strtotime((string) $s['results_at']);
    }

    /**
     * Freeze the head-start (the season top N with points, at the final week). Lazy and
     * once; $force re-takes it (admin, after an invalidation or a settings change).
     * Returns how many players got one.
     */
    public static function freezeHeadstart(array $season, bool $force = false): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare("UPDATE contest_seasons SET headstart_frozen_at = now() WHERE id = ?" . ($force ? '' : ' AND headstart_frozen_at IS NULL'));
            $lock->execute([$season['id']]);
            if ($lock->rowCount() !== 1) { $pdo->rollBack(); return 0; }
            $pdo->prepare("DELETE FROM contest_headstart WHERE season_id = ?")->execute([$season['id']]);
            [$participants, $totals] = self::load($season, DailyClock::currentDate());
            $s   = self::rank($season, $participants, $totals, []);
            $ins = $pdo->prepare("INSERT INTO contest_headstart (season_id, user_id, rank, points) VALUES (?, ?, ?, ?)");
            $n   = 0;
            // The top N players QUALIFIED for the final week (2026-12-07): a non-qualified player is skipped and
            // the next qualified one moves up.
            foreach (self::headstartOrder($s['season'], $s['rows']) as $i => $id) {
                $pts = self::headstartPoints($i + 1, (int) $season['headstart_top_n'], (int) ($season['headstart_per_rank'] ?? 1));
                if ($pts <= 0 || $s['rows'][$id]['seasonPoints'] <= 0) break;
                $ins->execute([$season['id'], $id, $i + 1, $pts]);
                $n++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget($season['id']);
        return $n;
    }

    // ── End: the frozen final results ───────────────────────────────────────

    /**
     * The final results frozen when the season was ended, or null (not ended, or ended before the freeze
     * existed): {standings, participants, playersOnBoard, playersGoal, endedAt, endedBy, endedByAdminId}.
     */
    public static function finalStandings(int $seasonId): ?array
    {
        return Cache::remember(self::finalKey($seasonId), 3600, static function () use ($seasonId): ?array {
            $stmt = Database::pdo()->prepare("SELECT standings::text AS standings, participants, players_on_board, players_goal,
                                                     ended_at, ended_by, ended_by_admin_id
                                              FROM contest_final_standings WHERE season_id = ?");
            $stmt->execute([$seasonId]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            $st = json_decode((string) $r['standings'], true);
            if (!is_array($st)) return null;
            return ['standings' => $st, 'participants' => (int) $r['participants'], 'playersOnBoard' => (int) $r['players_on_board'],
                    'playersGoal' => $r['players_goal'] !== null ? (int) $r['players_goal'] : null,
                    'endedAt' => (string) $r['ended_at'], 'endedBy' => (string) $r['ended_by'],
                    'endedByAdminId' => $r['ended_by_admin_id'] !== null ? (int) $r['ended_by_admin_id'] : null];
        });
    }

    private static function finalKey(int $seasonId): string
    {
        return "contest_final_v1_{$seasonId}";
    }

    /**
     * End a running season (admin): compute the standings now, from the database (the head-start frozen
     * first if it is due), store them as the final results and set the status, in one transaction. From
     * then on the app, the back office and the exports read these results, whatever changes later.
     * $endedBy: the admin's name for the record.
     */
    /** A real season's fair-play review must be this recent to end it (security audit H3). */
    public const FAIRPLAY_REVIEW_HOURS = 48;

    /** Records that the fair-play report (signals) was reviewed now, by whom. */
    public static function markFairplayReviewed(array $season, string $by): void
    {
        Database::pdo()->prepare("UPDATE contest_seasons SET fairplay_reviewed_at = now(), fairplay_reviewed_by = ?, updated_at = now() WHERE id = ?")
            ->execute([$by, $season['id']]);
        self::log($season['id'], 'fairplay_reviewed', null, ['by' => $by]);
    }

    /** Whether a real season's fair-play report was reviewed recently enough to end it (test seasons: always). */
    public static function fairplayReviewed(array $season): bool
    {
        if (!empty($season['is_test'])) return true;
        $at = $season['fairplay_reviewed_at'] ?? null;
        return $at !== null && strtotime((string) $at) >= time() - self::FAIRPLAY_REVIEW_HOURS * 3600;
    }

    public static function end(array $season, string $endedBy, ?int $adminId): array
    {
        if ($season['status'] !== 'running') throw new InvalidArgumentException('Only a running season can be ended.');
        // No prize before a person checked the fair-play report (security audit H3).
        if (!self::fairplayReviewed($season)) {
            throw new InvalidArgumentException('Review the fair-play report first (Fair play signals tab, "I reviewed it"), less than '
                . self::FAIRPLAY_REVIEW_HOURS . ' hours before ending the season.');
        }
        if ($season['headstart_frozen_at'] === null && in_array(self::phase($season), ['final', 'over'], true)) {
            self::freezeHeadstart($season);
            $season = self::season($season['id']) ?? $season;
        }
        $st  = self::build($season);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $up = $pdo->prepare("UPDATE contest_seasons SET status = 'ended', updated_at = now() WHERE id = ? AND status = 'running'");
            $up->execute([$season['id']]);
            if ($up->rowCount() !== 1) throw new InvalidArgumentException('The season is no longer running.');
            $pdo->prepare("
                INSERT INTO contest_final_standings (season_id, standings, participants, players_on_board, players_goal, ended_by_admin_id, ended_by)
                VALUES (?, ?::jsonb, ?, ?, ?, ?, ?)
            ")->execute([$season['id'], json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                         $st['totals']['participants'], $st['counter']['players'], $st['counter']['goal'], $adminId, $endedBy]);
            self::log($season['id'], 'end', null, ['ended_by' => $endedBy, 'participants' => $st['totals']['participants'],
                'players_on_board' => $st['counter']['players'], 'players_goal' => $st['counter']['goal'],
                'winner_by_ranking' => $st['final'][0] ?? null]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget($season['id']);
        Cache::forget(self::finalKey($season['id']));
        return $st;
    }

    /**
     * Reopen an ended season (admin), with a reason: the frozen results are archived whole in
     * contest_admin_log (action 'reopen': reason, who reopened, who ended and when, the standings),
     * then deleted, and the season runs again (live standings). What was announced stays readable.
     */
    public static function reopen(array $season, string $reason, string $reopenedBy): void
    {
        if ($season['status'] !== 'ended') throw new InvalidArgumentException('Only an ended season can be reopened.');
        $reason = trim($reason);
        if ($reason === '') throw new InvalidArgumentException('Give a reason: it is kept with the archived results.');
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT standings::text AS standings, participants, players_on_board, players_goal, ended_at, ended_by
                                   FROM contest_final_standings WHERE season_id = ? FOR UPDATE");
            $stmt->execute([$season['id']]);
            $final = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            self::log($season['id'], 'reopen', null, [
                'reason' => $reason, 'reopened_by' => $reopenedBy,
                'archived' => $final === null ? null : [
                    'ended_at' => $final['ended_at'], 'ended_by' => $final['ended_by'], 'participants' => (int) $final['participants'],
                    'players_on_board' => (int) $final['players_on_board'],
                    'players_goal' => $final['players_goal'] !== null ? (int) $final['players_goal'] : null,
                    'standings' => json_decode((string) $final['standings'], true),
                ],
            ]);
            $pdo->prepare("DELETE FROM contest_final_standings WHERE season_id = ?")->execute([$season['id']]);
            $pdo->prepare("UPDATE contest_seasons SET status = 'running', updated_at = now() WHERE id = ?")->execute([$season['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget($season['id']);
        Cache::forget(self::finalKey($season['id']));
    }

    /** The archived results of the reopenings, newest first: [{at, reason, reopened_by, archived: {...}}]. */
    public static function reopenArchive(int $seasonId): array
    {
        $stmt = Database::pdo()->prepare("SELECT created_at, detail::text AS detail FROM contest_admin_log
                                          WHERE season_id = ? AND action = 'reopen' ORDER BY id DESC");
        $stmt->execute([$seasonId]);
        return array_map(static fn(array $r): array => ['at' => (string) $r['created_at']] + (json_decode((string) $r['detail'], true) ?: []),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── API payloads ────────────────────────────────────────────────────────

    /** The prize text in a locale (else English): {title, subtitle}. */
    public static function prize(array $s, ?string $locale): array
    {
        $all = $s['prize_i18n'] ?? self::DEFAULT_PRIZE;
        $p   = ($locale !== null && !empty($all[$locale]['title'])) ? $all[$locale] : ($all['en'] ?? self::DEFAULT_PRIZE['en']);
        return ['title' => (string) ($p['title'] ?? ''), 'subtitle' => (string) ($p['subtitle'] ?? ''), 'description' => (string) ($p['description'] ?? '')];
    }

    /** What the winner wins if the goal isn't reached, in a locale (else English, else the placeholder). */
    public static function fallbackPrize(array $s, ?string $locale): string
    {
        $all = $s['fallback_prize_i18n'] ?? [];
        if ($all === []) return self::DEFAULT_FALLBACK[$locale ?? 'en'] ?? self::DEFAULT_FALLBACK['en'];
        return trim((string) (($locale !== null ? ($all[$locale] ?? '') : '') ?: ($all['en'] ?? self::DEFAULT_FALLBACK['en'])));
    }

    /** The campaign's tab: {label, icon} in a locale (Admin; default "Trip" and a plane). */
    public static function tab(array $s, ?string $locale): array
    {
        $tab    = $s['tab'] ?? [];
        $labels = is_array($tab['label'] ?? null) ? array_filter($tab['label'], static fn($v): bool => is_string($v) && trim($v) !== '') : [];
        // Admin's label, else the campaign's name when it fits a tab (12 characters at most), else "Trip"
        // (one name for the campaign, critique 2026-11-29).
        $name   = trim((string) ($s['name'] ?? ''));
        $label  = ($locale !== null ? ($labels[$locale] ?? null) : null) ?? ($labels['en'] ?? null)
            ?? ($name !== '' && mb_strlen($name) <= 12 ? $name : null)
            ?? (self::DEFAULT_TAB['label'][$locale ?? 'en'] ?? self::DEFAULT_TAB['label']['en']);
        $icon   = in_array($tab['icon'] ?? null, self::TAB_ICONS, true) ? $tab['icon'] : self::DEFAULT_TAB['icon'];
        $ctas   = is_array($tab['prize_cta'] ?? null) ? array_filter($tab['prize_cta'], static fn($v): bool => is_string($v) && trim($v) !== '') : [];
        $cta    = ($locale !== null ? ($ctas[$locale] ?? null) : null) ?? ($ctas['en'] ?? null)
            ?? (self::DEFAULT_PRIZE_CTA[$locale ?? 'en'] ?? self::DEFAULT_PRIZE_CTA['en']);
        $dests  = is_array($tab['destination'] ?? null) ? array_filter($tab['destination'], static fn($v): bool => is_string($v) && trim($v) !== '') : [];
        $dest   = ($locale !== null ? ($dests[$locale] ?? null) : null) ?? ($dests['en'] ?? null)
            ?? (self::DEFAULT_DESTINATION[$locale ?? 'en'] ?? self::DEFAULT_DESTINATION['en']);
        // The Today banner: the full postcard for the first N Today visits and for H hours at each key moment
        // (race start, final week, last H hours, my rank changed), else the slim strip.
        $banner = is_array($tab['banner'] ?? null) ? $tab['banner'] : [];
        $visits = max(0, min(20, (int) ($banner['full_visits'] ?? 3)));
        $hours  = max(1, min(72, (int) ($banner['moment_hours'] ?? 24)));
        return ['label' => trim((string) $label), 'icon' => $icon, 'prizeCta' => trim((string) $cta), 'destination' => trim((string) $dest),
                'banner' => ['fullVisits' => $visits, 'momentHours' => $hours]];
    }

    /**
     * The secondary prizes (Admin › Launch Season › Souvenir prizes): ranks 2 to N of the final week
     * each get a souvenir pack. Off by default (parcels to ship worldwide), a season setting; null when
     * off. text = the admin's line in that language (else English), null = the apps' own wording.
     */
    public static function souvenir(array $s, ?string $locale): ?array
    {
        $raw = $s['souvenir'] ?? [];
        if (is_string($raw)) $raw = json_decode($raw, true);
        if (!is_array($raw) || empty($raw['enabled'])) return null;
        $to   = max(2, min(50, (int) ($raw['to'] ?? 10)));
        $i18n = is_array($raw['i18n'] ?? null) ? $raw['i18n'] : [];
        $text = trim((string) (($locale !== null ? ($i18n[$locale] ?? '') : '') ?: ($i18n['en'] ?? '')));
        return ['from' => 2, 'to' => $to, 'text' => $text !== '' ? $text : null];
    }

    /** The regular points the campaign counts (config/scoring.php), for the apps' rules and explainers. */
    public static function pointsTable(): array
    {
        $cfg = Scoring::config();
        $pt  = static fn(string $k): int => (int) ($cfg['points'][$k] ?? 0);
        return ['play' => $pt('daily_proof'), 'podium' => [$pt('daily_top1'), $pt('daily_top2'), $pt('daily_top3')], 'week' => $pt('perfect_week'),
                'friend' => $pt('friend_joined'), 'crew' => $pt('crew_bonus'), 'crewSize' => (int) ($cfg['crew_size'] ?? 5),
                'friendsPerMonth' => (int) ($cfg['invites_per_season'] ?? 5),
                // The day's places 4 to 10 (2026-12-09): {points, minPhotos}, null when they pay nothing.
                'top10' => Scoring::top10Info()];
    }

    /**
     * The points table with the season's invite bonus (2026-12-17): friend / crew / crewSize from Admin, friendsPerMonth
     * (read by older apps as "up to N friends") = the whole contest's cap; inviteMax = the most from invites.
     */
    public static function seasonPoints(array $s): array
    {
        $pt = self::pointsTable();
        if (!class_exists('ContestInvites') || !ContestInvites::on($s)) return $pt + ['invite' => false];
        return array_merge($pt, ['friend' => ContestInvites::points($s), 'crew' => ContestInvites::crewPoints($s),
            'crewSize' => ContestInvites::cap($s), 'friendsPerMonth' => ContestInvites::cap($s), 'inviteMax' => ContestInvites::max($s),
            'invite' => true]);
    }

    public static function seasonPayload(array $s, ?string $locale = null): array
    {
        if (self::phase($s) === 'teaser') return self::teaserSeasonPayload($s, $locale);
        return [
            'prize' => self::prize($s, $locale),
            'fallbackPrize' => self::fallbackPrize($s, $locale),
            // false while Admin hasn't set a fallback prize (fallbackPrize is then the placeholder "a prize to be
            // announced"): the apps don't promise it as if it existed (critique 2026-11-29).
            'fallbackSet' => !empty($s['fallback_prize_i18n']),
            'tab' => self::tab($s, $locale),
            'souvenir' => self::souvenir($s, $locale),
            'photos' => class_exists('ContestPhotos') ? ContestPhotos::payload($s) : [],
        ] + (class_exists('ContestTrip') ? ContestTrip::payload($s, $locale) : []) + [
            'id' => $s['id'], 'name' => $s['name'], 'isTest' => $s['is_test'], 'phase' => self::phase($s),
            'startDate' => $s['start_date'], 'endDate' => $s['end_date'], 'finalWeekStart' => $s['final_week_start'],
            // The final week's photo requirement (0 = none) and the last day to join and still reach it (null = none).
            'finalWeekMinPhotos' => (int) $s['final_week_min_photos'], 'lastJoinDate' => self::lastJoinDate($s),
            // The current challenge date (the timeline's "day 2 of 2").
            'today' => DailyClock::currentDate(),
            // The real moments (the daily drop, ISO UTC) for the countdowns: the season starts at its first
            // challenge's drop, the final week at its first day's, and it ends at the drop after its last day.
            'startsAt' => self::dropIso($s['start_date']), 'finalAt' => self::dropIso($s['final_week_start']),
            'endsAt' => self::dropIso((new DateTimeImmutable($s['end_date'] . ' 12:00:00', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d')),
            'points' => self::seasonPoints($s),
            'rules' => [
                'headstartTopN' => $s['headstart_top_n'],
                // 2026-12-09: the head start's points per rank (#1 gets topN x this), the final week's strict voters.
                'headstartPerRank' => $s['headstart_per_rank'], 'finalVotesStrict' => $s['final_week_strict_votes'],
                // Older apps (likes + referral scoring) read these; the campaign no longer uses them.
                'voteCap' => $s['vote_cap_per_photo'], 'referralPoints' => $s['referral_points'],
                'referralMinPhotos' => $s['referral_min_photos'], 'referralCap' => $s['referral_cap'],
            ],
            'winner' => self::winner($s),
            // The result (2026-12-09): the ranking at the close stays provisional until the winner is announced; resultsAt
            // (ISO UTC, null = none set) is when it will be, for the countdown, while it is still to come.
            'provisional' => in_array(self::phase($s), ['over', 'ended'], true) && !self::announced($s),
            // Residents of these countries can't take part (ISO codes, 2026-12-09; empty = none).
            'excludedCountries' => $s['excluded_countries'],
            'resultsAt' => !empty($s['results_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $s['results_at'])) : null,
            'rulesUrl' => 'https://hilads.live/launch-season/rules' . ($s['is_test'] ? '?season=' . $s['id'] : ''),
        ];
    }

    /** The winner, once the admin confirmed them (Winner & export): {username, displayName, photoUrl}, else null. */
    private static function winner(array $s): ?array
    {
        if (!self::announced($s)) return null;
        $stmt = Database::pdo()->prepare("SELECT username, display_name, profile_thumb_photo_url AS thumb FROM users WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$s['winner_user_id']]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;
        return ['userId' => (string) $s['winner_user_id'], 'username' => $u['username'], 'displayName' => $u['display_name'],
                'photoUrl' => class_exists('R2Uploader') ? R2Uploader::thumbProxy($u['thumb']) : $u['thumb']];
    }

    private static function dropIso(string $date): ?string
    {
        try {
            return DailyClock::dropAt($date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Which ranking a phase shows: the final week's from the final week on, else the one before it. */
    public static function racePart(string $phase): string
    {
        return in_array($phase, ['final', 'over', 'ended'], true) ? 'final' : 'season';
    }

    /** One standings row for the app / web. */
    public static function rowPayload(array $r, string $part): array
    {
        $final = $part === 'final';
        $likes = $final ? $r['finalLikes'] : $r['seasonLikes'];
        return [
            'rank' => $final ? $r['finalRank'] : $r['seasonRank'],
            'prevRank' => $final ? $r['prevFinalRank'] : $r['prevSeasonRank'],
            'userId' => $r['userId'], 'username' => $r['username'], 'displayName' => $r['displayName'],
            'photoUrl' => class_exists('R2Uploader') ? R2Uploader::thumbProxy($r['thumb']) : $r['thumb'],
            'points' => $final ? $r['finalPoints'] : $r['seasonPoints'],
            'by' => $final ? $r['finalBy'] : $r['seasonBy'],
            'likes' => $likes, 'votes' => $likes, 'referral' => 0,
            'headstart' => $final ? $r['headstart'] : 0,
            'bonus' => $final ? 0 : (int) ($r['bonus'] ?? 0),
            'invite' => $final ? 0 : (int) ($r['invite'] ?? 0),
            'days' => $r['days'], 'photos' => $r['photos'], 'finalEligible' => $r['finalEligible'] ?? true,
        ];
    }

    /**
     * The public name of a season: its name without the word "test" (2026-12-03, /join and the public rules: an ad
     * visitor never sees "Test"). "Test Launch Season" → "Launch Season".
     */
    public static function publicName(array $s): string
    {
        $n = trim((string) preg_replace(['/\btest\b/iu', '/\s{2,}/'], ['', ' '], (string) ($s['name'] ?? '')));
        return $n !== '' ? $n : 'Launch Season';
    }

    /**
     * The Passport's "Early player · joined before {season}" stamp (2026-12-07): the first real season users can see
     * (running and not paused, or ended; never a test, draft or archived one), and at least one approved photo of the
     * player on a challenge dated before its start. Computed on read, no table; it never gives or counts a point.
     * Null without such a season or such a photo.
     */
    public static function earlyPlayer(string $userId): ?array
    {
        try {
            $pdo = Database::pdo();
            // 2026-12-09: also a draft season whose guessing teaser is on, and "I'm in" tapped for it earns the stamp too.
            $s = $pdo->query("SELECT id, name, start_date FROM contest_seasons
                              WHERE NOT is_test AND ((status = 'running' AND NOT paused) OR status = 'ended' OR (status = 'draft' AND teaser_on))
                              ORDER BY start_date, id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$s) return null;
            $st = $pdo->prepare("SELECT EXISTS (SELECT 1 FROM daily_proofs p JOIN daily_challenges dc ON dc.id = p.challenge_id
                                 WHERE p.user_id = ? AND p.moderation_status = 'approved' AND NOT p.is_seed AND NOT p.is_demo
                                   AND NOT coalesce(p.is_suggestion, false) AND dc.challenge_date < ?::date)
                                 OR EXISTS (SELECT 1 FROM contest_interest ci WHERE ci.season_id = ? AND ci.user_id = ?)");
            $st->execute([$userId, $s['start_date'], $s['id'], $userId]);
            return DailyProofRepository::bool($st->fetchColumn()) ? ['season' => self::publicName($s)] : null;
        } catch (\Throwable $e) {
            error_log('[contest] earlyPlayer: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Before the start (the Upcoming phase), how many tapped "I'm in" (signed-in users, web emails, app guests): the live count
     * /join and the Trip tab show then ("Already 24 signed up for the start"). Null once the season has started.
     */
    public static function signedUp(array $season): ?int
    {
        if (self::phase($season) !== 'upcoming' || !class_exists('ContestNotify')) return null;
        try { return ContestNotify::count((int) $season['id']); } catch (\Throwable) { return null; }
    }

    /** The season /join shows (Admin › Launch Season › "Show on /join"), else null. Never an archived one. */
    public static function joinSeason(): ?array
    {
        $r = Database::pdo()->query("SELECT * FROM contest_seasons WHERE show_on_join AND status <> 'archived' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $r ? self::normalizeSeason($r) : null;
    }

    /**
     * GET /contest/landing: what /join shows, read from the season itself (one place to edit; the app's Trip tab reads
     * the same fields): photos, itinerary, founder, prize and fallback, the players' goal, the head start, the dates,
     * the points, the players on board. Never its name, its test flag or anyone's data. {season: null} when none is set.
     */
    public static function landing(?string $locale): array
    {
        $s = self::joinSeason();
        if ($s === null) {
            // No season ticked for /join: a running teaser still gives /join its line (2026-12-10).
            $v = self::visibleFor(null);
            return $v !== null && self::phase($v) === 'teaser' ? ['season' => null, 'teaser' => self::landingTeaser($v, $locale)] : ['season' => null];
        }
        // The guessing teaser (2026-12-09): while one runs, /join gets no season at all, whichever season has "Show on
        // /join" ticked (an older season would show the destination), until /join's teaser page exists.
        if (self::phase($s) === 'teaser') return ['season' => null, 'teaser' => self::landingTeaser($s, $locale)];
        $v = self::visibleFor(null);
        if ($v !== null && self::phase($v) === 'teaser') return ['season' => null, 'teaser' => self::landingTeaser($v, $locale)];
        $p = self::seasonPayload($s, $locale);
        $st = self::standings($s);
        return ['season' => [
            'prize' => $p['prize'], 'fallbackPrize' => $p['fallbackPrize'], 'fallbackSet' => $p['fallbackSet'],
            'photos' => $p['photos'], 'itinerary' => $p['itinerary'] ?? [], 'founder' => $p['founder'] ?? null,
            // The trip's destination (Admin › Launch Season › tab, in the reader's language): /join's players slide and share text.
            'destination' => $p['tab']['destination'] ?? null,
            'phase' => $p['phase'], 'startDate' => $p['startDate'], 'endDate' => $p['endDate'], 'finalWeekStart' => $p['finalWeekStart'],
            'points' => $p['points'], 'headstartTopN' => $s['headstart_top_n'], 'headstartPerRank' => $s['headstart_per_rank'],
            'finalVotesStrict' => $s['final_week_strict_votes'], 'resultsAt' => $p['resultsAt'], 'excludedCountries' => $s['excluded_countries'],
            'goalPlayers' => $s['prize_threshold_players'], 'goalPhotos' => $s['prize_threshold_photos'],
            'finalWeekMinPhotos' => (int) $s['final_week_min_photos'], 'lastJoinDate' => self::lastJoinDate($s), 'today' => DailyClock::currentDate(),
            'counter' => isset($st['counter']) ? ['players' => $st['counter']['players'] ?? null, 'showFrom' => $st['counter']['showFrom'] ?? null,
                                                  'countFrom' => $st['counter']['countFrom'] ?? 10, 'signedUp' => self::signedUp($s),
                                                  'reached' => $st['counter']['reached'] ?? null] : null,
            'rulesUrl' => 'https://hilads.live/launch-season/rules' . ($s['is_test'] ? '?season=' . $s['id'] : ''),
            // The pinned real example (Admin), else null: /join then picks the most recent one with 3 cities.
            'showcaseDate' => !empty($s['join_showcase_date']) ? (string) $s['join_showcase_date'] : null,
        ]];
    }

    /** GET /contest: the season I see, the counter, and me. */
    public static function overview(?string $userId, ?string $locale = null): array
    {
        $season = self::visibleFor($userId);
        if ($season === null) return ['season' => null];
        if (self::phase($season) === 'teaser') return self::teaserOverview($season, $userId, $locale);
        $st    = self::standings($season);
        $phase = self::phase($season);
        $part  = self::racePart($phase);
        $me    = null;
        if ($userId !== null) {
            if (isset($st['rows'][$userId])) {
                $r     = $st['rows'][$userId];
                $order = $st[$part] ?? [];
                $rank  = $part === 'final' ? $r['finalRank'] : $r['seasonRank'];
                $pts   = $part === 'final' ? $r['finalPoints'] : $r['seasonPoints'];
                $above = $rank !== null && $rank > 1 ? $st['rows'][$order[$rank - 2]] : null;
                $me = [
                    'joined' => true, 'disqualified' => $r['disqualified'],
                    'seasonRank' => $r['seasonRank'], 'finalRank' => $r['finalRank'],
                    'race' => [
                        'part' => $part, 'rank' => $rank, 'prevRank' => $part === 'final' ? $r['prevFinalRank'] : $r['prevSeasonRank'],
                        'points' => $pts, 'by' => $part === 'final' ? $r['finalBy'] : $r['seasonBy'], 'headstart' => $part === 'final' ? $r['headstart'] : 0,
                        'likes' => $part === 'final' ? $r['finalLikes'] : $r['seasonLikes'],
                        // Points behind the player just above (ties are broken by likes, so 0 is possible).
                        'gap' => $above !== null ? max(0, ($part === 'final' ? $above['finalPoints'] : $above['seasonPoints']) - $pts) : null,
                        'ranked' => count($order),
                    ],
                    // Older apps read this shape.
                    'points' => ['votes' => $r['seasonLikes'], 'finalVotes' => $r['finalLikes'], 'referral' => 0,
                                 'headstart' => $r['headstart'], 'season' => $r['seasonPoints'], 'final' => $r['finalPoints']],
                    'photos' => $r['photos'], 'days' => $r['days'], 'seasonPhotos' => $r['seasonPhotos'],
                    // The final week: qualified, or how many photos to go and the days left to post them.
                    'finalEligible' => $r['finalEligible'],
                    'final' => self::finalStatus($season, $r['seasonPhotos'], DailyClock::currentDate(), self::postedToday($userId)),
                    // My seat on the boarding pass: my place in the order players joined (the disqualified left out).
                    'seat' => self::seatOf($st['rows'], $userId),
                ];
            } elseif (($part0 = self::participant($season['id'], $userId)) !== null) {
                $me = ['joined' => true, 'disqualified' => false, 'excluded' => true];
                // Their declared country was added to the list after they joined (2026-12-09): the Trip tab says so in one line.
                $cc0 = strtoupper((string) ($part0['country'] ?? ''));
                if (in_array($cc0, $season['excluded_countries'], true)) $me['excludedCountry'] = $cc0;
            } else {
                $block = self::joinBlock($season, $userId, self::isDevBuild());
                $stmt  = Database::pdo()->prepare("SELECT home_country FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $cc    = $stmt->fetchColumn() ?: self::deviceRegion() ?: (class_exists('Request') ? Request::country() : null);
                $last  = self::lastJoinDate($season);
                $me = ['joined' => false, 'canJoin' => $block === null, 'reason' => $block, 'suggestedCountry' => $cc ? strtoupper((string) $cc) : null,
                       // Joining after the last day to join still counts toward the players' goal, but can't win (the Join screen says so first).
                       'canStillWin' => $last === null || DailyClock::currentDate() <= $last,
                       // The Upcoming phase's "Notify me" (ContestNotify): already tapped?
                       'notified' => class_exists('ContestNotify') && ContestNotify::isRegistered($season['id'], $userId)];
            }
        }
        if ($me !== null) {
            // Security audit H3: my points count once my email is confirmed (the app shows "Confirm your email").
            $v = Database::pdo()->prepare("SELECT email_verified_at IS NOT NULL FROM users WHERE id = ?");
            $v->execute([$userId]);
            // The rule switched off: nothing to confirm (the app hides its "Confirm your email" card).
            $me['emailVerified'] = !AppConfig::contestEmailRequired() || filter_var($v->fetchColumn(), FILTER_VALIDATE_BOOL);
        }
        $payload = self::seasonPayload($season, $locale);
        $signedUp = self::signedUp($season);
        $gate = ($me['joined'] ?? false) ? null : self::countryGate($season, $userId);
        $banner = self::banner($season, $st, $me, $userId, $gate !== null, $signedUp, $payload['winner'] ?? null);
        // The reveal (2026-12-10): for 7 days after the answer, the reveal block and its Today banner (my result, the start).
        $reveal = null;
        if (ContestTeaser::revealWindow($season)) {
            $l = DailyI18n::normalize($locale);
            $guestId = $userId === null && class_exists('GuestIdentity') ? GuestIdentity::current() : null;
            $guess = ContestTeaser::myGuess((int) $season['id'], $userId, $guestId, class_exists('Invites') ? Invites::installId() : null);
            $reveal = ContestTeaser::revealPayload($season, $l, $guess);
            $a = $reveal['answer'];
            // The date as YYYY-MM-DD: the apps write it in their language (bannerText).
            $rb = ContestTeaser::revealBanner(trim(($a['label'] ?? '') . ' ' . ($a['emoji'] ?? '')), $reveal['right'], (string) $season['start_date']);
            $banner = isset($banner['ungated']) ? $rb + ['ungated' => $rb] : $rb;
        }
        return [
            'season'  => $payload,
            'counter' => isset($st['counter']) ? $st['counter'] + ['signedUp' => $signedUp] : null,
            'participants' => $st['totals']['participants'] ?? 0,
            'me'      => $me,
            // The Today banner (2026-12-09): one status line, one progress, one action, for this phase and this person.
            'banner'  => $banner,
            'reveal'  => $reveal,
            // Excluded countries (2026-12-09): where this person seems to live (home country, the device's region, the IP's)
            // is in the list, and they haven't joined: the apps show "not available in your country" instead of the join
            // and "I'm in" buttons, with "I live elsewhere" (the declaration at join decides). Null = no gate.
            'countryGate' => $gate,
            // The early guess bonus (2026-12-14): null while Admin has it off (the apps show nothing).
            'guessBonus' => class_exists('ContestBonus') ? ContestBonus::payload($season, $userId) : null,
            // The invite bonus (2026-12-17): null while Admin has it off.
            'inviteBonus' => class_exists('ContestInvites') ? ContestInvites::payload($season, $userId) : null,
        ];
    }

    // ── The guessing teaser (2026-12-09) ─────────────────────────────────────

    /**
     * The season while its teaser runs, from an allowlist: what the Trip tab and the banner need, nothing of the prize
     * (no title, photo, itinerary, founder, souvenir, destination, rules, winner) and never the answer.
     */
    public static function teaserSeasonPayload(array $s, ?string $locale = null): array
    {
        $tab = self::tab($s, $locale);
        // "Trip" and the plane, whatever Admin set (a label or the season's name could name the destination); no prize button.
        unset($tab['destination'], $tab['prizeCta']);
        $tab['label'] = self::DEFAULT_TAB['label'][$locale ?? 'en'] ?? self::DEFAULT_TAB['label']['en'];
        $tab['icon']  = self::DEFAULT_TAB['icon'];
        // The entrances (2026-12-14, Admin "Show in app"): false hides the Trip tab and the Today banner, never /trip itself.
        $tab['entrances'] = !empty($s['teaser_show']);
        return [
            'id' => $s['id'], 'name' => $s['name'], 'isTest' => $s['is_test'], 'phase' => 'teaser',
            'tab' => $tab, 'photos' => [], 'prize' => null, 'fallbackPrize' => null, 'fallbackSet' => false, 'souvenir' => null,
            'startDate' => $s['start_date'], 'endDate' => $s['end_date'], 'finalWeekStart' => $s['final_week_start'],
            // "How it works" (2026-12-10): the players' goal (the 500-player condition), null = no goal.
            'goalPlayers' => !empty($s['prize_threshold_players']) ? (int) $s['prize_threshold_players'] : null,
            'finalWeekMinPhotos' => 0, 'lastJoinDate' => null, 'today' => DailyClock::currentDate(),
            'startsAt' => null, 'finalAt' => null, 'endsAt' => null,
            'revealAt' => !empty($s['teaser_reveal_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $s['teaser_reveal_at'])) : null,
            'points' => self::seasonPoints($s),
            'rules' => ['headstartTopN' => 0, 'voteCap' => 0, 'referralPoints' => 0, 'referralMinPhotos' => 0, 'referralCap' => 0],
            'winner' => null, 'provisional' => false, 'resultsAt' => null, 'excludedCountries' => [],
            'rulesUrl' => 'https://hilads.live/launch-season/rules',
        ];
    }

    /** /join while a teaser runs (2026-12-10): the headline, the players' goal and the start; never a destination or a prize. */
    private static function landingTeaser(array $s, ?string $locale): array
    {
        return [
            // The season's id: /join's "I'm in for February 1" email posts it (2026-12-10).
            'seasonId'    => (int) $s['id'],
            'headline'    => ($p = ContestTeaser::payload($s, DailyI18n::normalize($locale), null))['headline'],
            'headlineMarked' => $p['headlineMarked'],
            // The /join guess (2026-12-10): the question and the options (never which one is right), the reveal, the clues out.
            'question'    => $p['question'],
            'options'     => $p['options'],
            'revealAt'    => $p['revealAt'],
            // The clues are app-only (2026-12-12): /join gets how many are out and the next date, never a text.
            ...(static fn(array $c): array => ['clues' => $c['clues'], 'nextClue' => $c['nextClue']])(
                ContestTeaser::cluesFor(ContestTeaser::cluesPayload($s, DailyI18n::normalize($locale)), 'web')),
            'goalPlayers' => !empty($s['prize_threshold_players']) ? (int) $s['prize_threshold_players'] : null,
            'startDate'   => $s['start_date'],
            // The early guess bonus (2026-12-14): null while off or past its deadline, so /join promises nothing then.
            'guessBonus'  => class_exists('ContestBonus') && ContestBonus::open($s)
                ? ['points' => ContestBonus::points($s), 'deadline' => gmdate('Y-m-d\TH:i:s\Z', (int) ContestBonus::deadline($s))] : null,
            // /join?preview=bonus (2026-12-14): the bonus as configured, on or off (points and a date, not secret); /join
            // uses it only in a preview that an internal person or Admin's signed link unlocks (JoinPreview).
            'bonusConfig' => class_exists('ContestBonus') && ContestBonus::deadline($s) !== null
                ? ['points' => ContestBonus::points($s), 'deadline' => gmdate('Y-m-d\TH:i:s\Z', (int) ContestBonus::deadline($s))] : null,
        ];
    }

    /** GET /contest while the teaser runs: the season (allowlist), the teaser (my guess, results once guessed), me, the banner. */
    private static function teaserOverview(array $s, ?string $userId, ?string $locale): array
    {
        $l = DailyI18n::normalize($locale);
        $guestId = $userId === null && class_exists('GuestIdentity') ? GuestIdentity::current() : null;
        $installId = class_exists('Invites') ? Invites::installId() : null;
        $guess = ContestTeaser::myGuess((int) $s['id'], $userId, $guestId, $installId);
        // An account that guessed (here, on the web, or before the bonus was on) gets its early guess bonus now.
        if ($userId !== null && $guess !== null && class_exists('ContestBonus')) ContestBonus::ensure($s, $userId);
        $teaser = ContestTeaser::payload($s, $l, $guess);
        $teaser += ContestTeaser::cluesFor(ContestTeaser::cluesPayload($s, $l));
        $notified = $userId !== null && class_exists('ContestNotify') && ContestNotify::isRegistered($s['id'], $userId);
        $guessText = $guess !== null ? ContestTeaser::optionText($s, $guess, $l) : null;
        $from = !empty($s['teaser_on_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $s['teaser_on_at'])) : null;
        return [
            'season' => self::teaserSeasonPayload($s, $locale),
            'teaser' => $teaser,
            'counter' => null,
            'participants' => 0,
            'me' => $userId === null ? null : ['joined' => false, 'canJoin' => false, 'reason' => 'not_started', 'notified' => $notified],
            // "Show in app" off (2026-12-14): no banner, so every app and web version drops it at once.
            'banner' => empty($s['teaser_show']) ? null
                : ContestTeaser::bannerState($teaser['headline'], $guessText, $notified, $teaser['comingSoon'], $from, $teaser['newClue'], $teaser['headlineMarked']),
            'countryGate' => null,
            'guessBonus' => class_exists('ContestBonus') ? ContestBonus::payload($s, $userId) : null,
            'inviteBonus' => class_exists('ContestInvites') ? ContestInvites::payload($s, $userId) : null,
        ];
    }

    // ── The Today banner (2026-12-09) ─────────────────────────────────────────

    /** Collect what the banner needs, then bannerState() decides. Gated: also the state without the gate ("I live elsewhere"). */
    private static function banner(array $season, array $st, ?array $me, ?string $userId, bool $gated, ?int $signedUp, ?array $winner): array
    {
        $today = DailyClock::currentDate();
        $phase = self::phase($season, $today);
        $part  = self::racePart($phase);
        $in = [
            'phase' => $phase, 'guest' => $userId === null, 'gated' => false,
            'joined' => ($me['joined'] ?? false) === true, 'notified' => !empty($me['notified']),
            'disqualified' => !empty($me['disqualified']), 'excludedLater' => !empty($me['excludedCountry']),
            'out' => !empty($me['excluded']) && empty($me['excludedCountry']),
            'canStillWin' => ($me['canStillWin'] ?? true) !== false,
            'goal' => $st['counter']['goal'] ?? null, 'players' => (int) ($st['counter']['players'] ?? 0),
            'reached' => !empty($st['counter']['reached']), 'signedUp' => $signedUp,
            'final' => $me['final'] ?? null, 'finalEligible' => ($me['finalEligible'] ?? false) === true,
            'rank' => $me['race']['rank'] ?? null, 'points' => (int) ($me['race']['points'] ?? 0), 'gap' => $me['race']['gap'] ?? null,
            'lead' => null, 'postedToday' => false, 'joinBy' => self::lastJoinDate($season),
            'winner' => $winner === null ? null : ($winner['username'] ? '@' . $winner['username'] : ($winner['displayName'] ?? '')),
            'myFinalRank' => $me['finalRank'] ?? null, 'resultsAt' => $season['results_at'] ?? null,
            'seasonDay' => self::dayIndex((string) $season['start_date'], $today), 'seasonDays' => self::dayIndex((string) $season['start_date'], (string) $season['final_week_start']) - 1,
            'finalDay' => self::dayIndex((string) $season['final_week_start'], $today), 'finalDays' => self::dayIndex((string) $season['final_week_start'], (string) $season['end_date']),
        ];
        if ($in['joined'] && $userId !== null && in_array($phase, ['season', 'final'], true)) $in['postedToday'] = self::postedToday($userId);
        // #1: by how many points I lead #2.
        if ($in['rank'] === 1 && $userId !== null) {
            $order = $st[$part] ?? [];
            $second = isset($order[1]) ? $st['rows'][$order[1]] ?? null : null;
            $mine = $st['rows'][$userId] ?? null;
            $key = $part === 'final' ? 'finalPoints' : 'seasonPoints';
            if ($second !== null && $mine !== null) $in['lead'] = max(0, (int) $mine[$key] - (int) $second[$key]);
        }
        $out = self::bannerState($in);
        if ($gated) {
            $gate = self::bannerState(['gated' => true] + $in);
            $gate['ungated'] = $out;
            return $gate;
        }
        return $out;
    }

    /** Days from $from to $date, $from being day 1 (Y-m-d). */
    private static function dayIndex(string $from, string $date): int
    {
        return (int) ((strtotime($date . ' 12:00:00 UTC') - strtotime($from . ' 12:00:00 UTC')) / 86400) + 1;
    }

    /**
     * The banner (pure; ContestTest): {state, title, sub, params, progress, action, countdown, tone}. title / sub are keys of
     * the apps' trip.bn.* strings (sub may be null), params their values (the apps add {{prize}} and {{time}}, the countdown
     * to countdown: start | final | end | results). progress: {kind: bar, value, max} | {kind: days, day, total} |
     * {kind: time, to: results} | {kind: count, count} | null. action: notify | invite | join | signup | post | ranking |
     * vote | result | elsewhere | null. tone: prize | neutral. The owner's table of 2026-12-09.
     */
    public static function bannerState(array $in): array
    {
        $b = static fn(string $state, string $title, ?string $sub, array $params, ?array $progress, ?string $action, ?string $countdown = null, string $tone = 'prize'): array
            => compact('state', 'title', 'sub', 'params', 'progress', 'action', 'countdown', 'tone');
        $phase = $in['phase'];
        $goal = $in['goal'];
        $open = $goal !== null && !$in['reached'];   // the players' counter shows until the prize is unlocked
        $players = $open ? ['kind' => 'bar', 'value' => min($in['players'], $goal), 'max' => $goal] : null;
        $pp = ['players' => $in['players'], 'goal' => $goal];
        $play = $in['postedToday'] ? 'ranking' : 'post';   // any joined player in the season or the final week

        // The neutral cases first: the country (guessed) isn't eligible, or it was excluded after joining.
        if ($in['gated']) return $b('gate', 'gateTitle', 'gateSub', [], null, 'elsewhere', null, 'neutral');
        if ($in['excludedLater']) return $b('excludedLater', 'excludedLater', 'excludedLaterSub', [], null, null, null, 'neutral');

        if (in_array($phase, ['over', 'ended'], true)) {
            if ($in['winner'] !== null) {
                return $b('winner', 'winner', $in['myFinalRank'] ? 'finished' : null, ['name' => $in['winner'], 'rank' => $in['myFinalRank']],
                          ['kind' => 'bar', 'value' => 1, 'max' => 1], 'result');
            }
            $future = $in['resultsAt'] !== null && strtotime((string) $in['resultsAt']) > time();
            return $future
                ? $b('provisional', 'provisional', 'announceIn', [], ['kind' => 'time', 'to' => 'results'], 'ranking', 'results')
                : $b('provisionalSoon', 'provisional', 'announceSoon', [], null, 'ranking');
        }
        if ($phase === 'upcoming') {
            $count = $in['signedUp'] !== null && $in['signedUp'] > 50 ? ['kind' => 'count', 'count' => $in['signedUp']] : null;
            // The count invites others ("... Join them."): only for those who haven't tapped "I'm in" yet.
            return $in['notified']
                ? $b('teaserIn', 'youreIn', 'startsIn', [], null, 'invite', 'start')
                : $b('teaser', 'prize', 'startsIn', [], $count, 'notify', 'start');
        }
        if ($in['disqualified'] || $in['out']) return $b('plain', 'prize', null, [], null, 'ranking');
        if ($in['guest']) {
            return $phase === 'final'
                ? $b('finalWatch', 'finalOn', 'finalVote', [], ['kind' => 'days', 'day' => $in['finalDay'], 'total' => $in['finalDays']], 'vote')
                : $b('guest', 'prize', 'createAccount', [], $players, 'signup');
        }

        if ($phase === 'season') {
            if (!$in['joined']) {
                if ($in['canStillWin']) return $b('join', 'prize', 'joinBy', ['date' => $in['joinBy']], $players, 'join');
                return $open
                    ? $b('helpUnlock', 'helpUnlock', 'players', $pp, $players, 'join')
                    : $b('lateOpen', 'prize', 'stillPlay', [], null, 'ranking');
            }
            $seasonBar = ['kind' => 'days', 'day' => max(1, min($in['seasonDay'], $in['seasonDays'])), 'total' => max(1, $in['seasonDays'])];
            $state = $in['final']['state'] ?? 'none';
            if (in_array($state, ['ok', 'none'], true)) {
                return $in['rank']
                    ? $b('qualified', 'qualified', 'rankFinalIn', ['rank' => $in['rank']], $seasonBar, $play, 'final')
                    : $b('qualified', 'qualified', 'finalIn', [], $seasonBar, $play, 'final');
            }
            if (in_array($state, ['impossible', 'out'], true)) return $b('closedQual', 'qualClosed', 'stillPlay', [], $seasonBar, $play);
            $f = $in['final'];
            $sub = $open ? 'players' : ($in['rank'] ? 'rank' : 'unranked');
            return $b('qualifying', 'photosFor', $sub, ['photos' => (int) $f['photos'], 'min' => (int) $f['min'], 'rank' => $in['rank']] + $pp,
                      ['kind' => 'bar', 'value' => (int) $f['photos'], 'max' => max(1, (int) $f['min'])], $play);
        }

        // The final week.
        $days = ['kind' => 'days', 'day' => max(1, min($in['finalDay'], $in['finalDays'])), 'total' => max(1, $in['finalDays'])];
        if (!$in['joined'] || !$in['finalEligible']) return $b('finalWatch', 'finalOn', 'finalVote', [], $days, 'vote');
        if (!$in['rank'] || $in['points'] <= 0) return $b('finalUnranked', 'finalUnranked', 'left', [], $days, $play, 'end');
        if ($in['rank'] === 1) {
            return ($in['lead'] ?? 0) > 0
                ? $b('finalLead', 'finalRank', 'leading', ['rank' => 1, 'gap' => $in['lead'], 'count' => $in['lead']], $days, $play, 'end')
                : $b('finalLead', 'finalRank', 'left', ['rank' => 1], $days, $play, 'end');
        }
        $gap = (int) ($in['gap'] ?? 0);
        return $gap > 0
            ? $b('finalRank', 'finalRank', 'behind', ['rank' => $in['rank'], 'gap' => $gap, 'count' => $gap, 'above' => $in['rank'] - 1], $days, $play, 'end')
            : $b('finalRank', 'finalRank', 'level', ['rank' => $in['rank'], 'above' => $in['rank'] - 1], $days, $play, 'end');
    }

    /** A player's seat: 1 + the players in the race who joined before them (ties by id), null when out of it. */
    public static function seatOf(array $rows, string $userId): ?int
    {
        $me = $rows[$userId] ?? null;
        if ($me === null || $me['disqualified']) return null;
        $seat = 1;
        foreach ($rows as $id => $r) {
            if ($r['disqualified'] || (string) $id === $userId) continue;
            if ([$r['joinedAt'], (string) $id] < [$me['joinedAt'], $userId]) $seat++;
        }
        return $seat;
    }

    /** GET /contest/ranking: the ranking before the final week ('season') or the final week's, top $limit + me. */
    public static function ranking(?string $userId, string $part, int $limit = 100): ?array
    {
        $season = self::visibleFor($userId);
        if ($season === null || self::phase($season) === 'teaser') return null;
        $st    = self::standings($season);
        $part  = $part === 'final' ? 'final' : 'season';
        $order = $st[$part] ?? [];
        $rows  = [];
        foreach (array_slice($order, 0, $limit) as $id) $rows[] = self::rowPayload($st['rows'][$id], $part);
        $me = $userId !== null && isset($st['rows'][$userId]) && !$st['rows'][$userId]['disqualified']
            ? self::rowPayload($st['rows'][$userId], $part) : null;
        return ['phase' => $part, 'frozen' => $season['headstart_frozen_at'] !== null, 'rows' => $rows, 'me' => $me, 'total' => count($order)];
    }

    // ── Rules ───────────────────────────────────────────────────────────────

    /** The rules version a joiner accepts (the English text's). */
    public static function rulesVersion(int $seasonId): int
    {
        $stmt = Database::pdo()->prepare("SELECT version FROM contest_rules WHERE season_id = ? AND locale = 'en'");
        $stmt->execute([$seasonId]);
        return (int) ($stmt->fetchColumn() ?: 1);
    }

    /**
     * The public rules: the season asked for, else the latest real season (else the latest
     * test one). The locale's text, else English, else the placeholder. {season, locale, body, isFinal, version, updatedAt}.
     */
    /** The rules page while a guessing teaser runs (2026-12-10): no rules (they would name the prize), this notice. */
    private const RULES_TEASER = [
        'en' => ['Official rules', 'The contest\'s official rules will be published here before it starts.'],
        'fr' => ['Règlement officiel', 'Le règlement officiel du concours sera publié ici avant son lancement.'],
        'vi' => ['Thể lệ chính thức', 'Thể lệ chính thức của cuộc thi sẽ được đăng tại đây trước khi bắt đầu.'],
        'es' => ['Bases oficiales', 'Las bases oficiales del concurso se publicarán aquí antes de que empiece.'],
        'it' => ['Regolamento ufficiale', 'Il regolamento ufficiale del concorso sarà pubblicato qui prima dell\'inizio.'],
        'pt-br' => ['Regulamento oficial', 'O regulamento oficial do concurso será publicado aqui antes do início.'],
        'pt-pt' => ['Regulamento oficial', 'O regulamento oficial do concurso será publicado aqui antes do início.'],
        'de' => ['Offizielle Teilnahmebedingungen', 'Die offiziellen Teilnahmebedingungen des Wettbewerbs werden hier vor dem Start veröffentlicht.'],
        'nl' => ['Officieel reglement', 'Het officiële reglement van de wedstrijd wordt hier gepubliceerd voordat die begint.'],
        'zh-hans' => ['官方规则', '比赛的官方规则将在开始前在此公布。'],
        'zh-hant' => ['官方規則', '比賽的官方規則將在開始前於此公布。'],
        'ja' => ['公式ルール', 'コンテストの公式ルールは開始前にここで公開します。'],
        'ko' => ['공식 규칙', '콘테스트 공식 규칙은 시작 전에 이곳에 게시됩니다.'],
        'fil' => ['Opisyal na patakaran', 'Ilalathala rito ang opisyal na patakaran ng contest bago ito magsimula.'],
        'th' => ['กติกาอย่างเป็นทางการ', 'กติกาอย่างเป็นทางการของการประกวดจะเผยแพร่ที่นี่ก่อนเริ่ม'],
        'id' => ['Aturan resmi', 'Aturan resmi kontes akan diterbitkan di sini sebelum dimulai.'],
        'hi' => ['आधिकारिक नियम', 'प्रतियोगिता के आधिकारिक नियम शुरू होने से पहले यहाँ प्रकाशित किए जाएँगे।'],
        'ru' => ['Официальные правила', 'Официальные правила конкурса будут опубликованы здесь до его начала.'],
        'ar' => ['القواعد الرسمية', 'ستُنشر القواعد الرسمية للمسابقة هنا قبل بدايتها.'],
    ];

    /** The teaser rules' early guess bonus clause (2026-12-14), while Admin has the bonus on; {points}, {deadline}. */
    private const RULES_TEASER_BONUS = [
        'en' => ['Early guess bonus', 'A Hilads account with a guess recorded for the "guess the destination" game before {deadline} starts the contest with {points} points. The bonus is the same whatever was guessed: a right or wrong guess changes no points, no ranking and no prize. A guess made without an account counts only once an account holds it before that time. One bonus per person: one per account and one per device. Hilads team and test accounts don\'t get it. It counts only for a participant who joins the contest and is eligible under the official rules, and it is removed in case of fraud.'],
        'fr' => ['Bonus de pronostic anticipé', 'Un compte Hilads qui a un pronostic enregistré au jeu « devine la destination » avant le {deadline} commence le concours avec {points} points. Le bonus est le même quel que soit le pronostic : un pronostic juste ou faux ne change ni les points, ni le classement, ni le prix. Un pronostic fait sans compte compte seulement si un compte le détient avant cette date. Un bonus par personne : un par compte et un par appareil. Les comptes de l\'équipe Hilads et de test n\'en reçoivent pas. Il compte seulement pour un participant qui rejoint le concours et remplit les conditions du règlement officiel, et il est retiré en cas de fraude.'],
        'vi' => ['Thưởng đoán sớm', 'Tài khoản Hilads có dự đoán được ghi nhận cho trò chơi "đoán điểm đến" trước {deadline} sẽ bắt đầu cuộc thi với {points} điểm. Thưởng như nhau dù bạn đoán gì: đoán đúng hay sai không thay đổi điểm, thứ hạng hay giải thưởng. Dự đoán không có tài khoản chỉ được tính khi một tài khoản giữ dự đoán đó trước thời điểm này. Mỗi người một lần thưởng: một cho mỗi tài khoản và một cho mỗi thiết bị. Tài khoản của đội Hilads và tài khoản thử nghiệm không được nhận. Thưởng chỉ tính cho người tham gia cuộc thi và đủ điều kiện theo thể lệ chính thức, và bị hủy nếu gian lận.'],
        'es' => ['Bonus por respuesta anticipada', 'Una cuenta de Hilads con una respuesta registrada en el juego «adivina el destino» antes del {deadline} empieza el concurso con {points} puntos. El bonus es el mismo sea cual sea la respuesta: acertar o fallar no cambia los puntos, la clasificación ni el premio. Una respuesta dada sin cuenta solo cuenta si una cuenta la tiene antes de esa fecha. Un bonus por persona: uno por cuenta y uno por dispositivo. Las cuentas del equipo de Hilads y de prueba no lo reciben. Solo cuenta para un participante que se une al concurso y cumple las bases oficiales, y se retira en caso de fraude.'],
        'it' => ['Bonus per la scelta anticipata', 'Un account Hilads con una scelta registrata nel gioco «indovina la destinazione» prima del {deadline} inizia il concorso con {points} punti. Il bonus è lo stesso qualunque sia la scelta: indovinare o sbagliare non cambia punti, classifica né premio. Una scelta fatta senza account conta solo se un account la detiene prima di quel momento. Un bonus a persona: uno per account e uno per dispositivo. Gli account del team Hilads e di prova non lo ricevono. Conta solo per un partecipante che si iscrive al concorso e ne ha i requisiti secondo il regolamento ufficiale, e viene tolto in caso di frode.'],
        'pt-br' => ['Bônus de palpite antecipado', 'Uma conta Hilads com um palpite registrado no jogo "adivinhe o destino" antes de {deadline} começa o concurso com {points} pontos. O bônus é o mesmo seja qual for o palpite: acertar ou errar não muda pontos, ranking nem prêmio. Um palpite feito sem conta só conta se uma conta o tiver antes desse momento. Um bônus por pessoa: um por conta e um por aparelho. Contas da equipe Hilads e de teste não recebem. Ele só conta para um participante que entra no concurso e cumpre o regulamento oficial, e é retirado em caso de fraude.'],
        'pt-pt' => ['Bónus de palpite antecipado', 'Uma conta Hilads com um palpite registado no jogo «adivinha o destino» antes de {deadline} começa o concurso com {points} pontos. O bónus é o mesmo seja qual for o palpite: acertar ou errar não muda pontos, classificação nem prémio. Um palpite feito sem conta só conta se uma conta o tiver antes desse momento. Um bónus por pessoa: um por conta e um por dispositivo. Contas da equipa Hilads e de teste não o recebem. Só conta para um participante que entra no concurso e cumpre o regulamento oficial, e é retirado em caso de fraude.'],
        'de' => ['Bonus für frühe Tipps', 'Ein Hilads-Konto mit einem Tipp im Spiel „Errate das Reiseziel“, der vor dem {deadline} gespeichert wurde, startet mit {points} Punkten in den Wettbewerb. Der Bonus ist gleich, egal was getippt wurde: Ein richtiger oder falscher Tipp ändert weder Punkte noch Rangliste noch Preis. Ein Tipp ohne Konto zählt nur, wenn ein Konto ihn vor diesem Zeitpunkt hält. Ein Bonus pro Person: einer pro Konto und einer pro Gerät. Konten des Hilads-Teams und Testkonten erhalten ihn nicht. Er zählt nur für Teilnehmende, die dem Wettbewerb beitreten und nach den offiziellen Teilnahmebedingungen teilnahmeberechtigt sind, und wird bei Betrug entfernt.'],
        'nl' => ['Bonus voor een vroege gok', 'Een Hilads-account met een gok voor het spel "raad de bestemming", vastgelegd vóór {deadline}, begint de wedstrijd met {points} punten. De bonus is gelijk, wat er ook gegokt is: een goede of foute gok verandert geen punten, ranglijst of prijs. Een gok zonder account telt alleen als een account hem vóór dat moment heeft. Eén bonus per persoon: één per account en één per toestel. Accounts van het Hilads-team en testaccounts krijgen hem niet. Hij telt alleen voor een deelnemer die meedoet aan de wedstrijd en volgens het officiële reglement mag deelnemen, en wordt bij fraude ingetrokken.'],
        'zh-hans' => ['提前竞猜奖励', '在{deadline}前为“猜目的地”游戏记录了竞猜的 Hilads 账户，开赛即有 {points} 分。无论猜哪里，奖励都一样：猜对或猜错都不会改变积分、排名或奖品。没有账户时做出的竞猜，只有在此时间前由某个账户持有才算。每人仅一次奖励：每个账户一次、每台设备一次。Hilads 团队账户和测试账户不享有。奖励仅适用于加入比赛并符合官方规则参赛条件的参赛者，如有作弊将被取消。'],
        'zh-hant' => ['提前猜測獎勵', '在{deadline}前為「猜目的地」遊戲記錄了猜測的 Hilads 帳戶，開賽即有 {points} 分。無論猜哪裡，獎勵都一樣：猜對或猜錯都不會改變積分、排名或獎品。沒有帳戶時做出的猜測，只有在此時間前由某個帳戶持有才算。每人僅一次獎勵：每個帳戶一次、每台裝置一次。Hilads 團隊帳戶和測試帳戶不適用。獎勵僅適用於加入比賽並符合官方規則參賽資格的參賽者，如有作弊將被取消。'],
        'ja' => ['早期予想ボーナス', '{deadline}までに「行き先を当てよう」ゲームの予想が記録されたHiladsアカウントは、{points}ポイントでコンテストを始めます。ボーナスはどこを予想しても同じです。予想が当たっても外れても、ポイント、ランキング、賞品は変わりません。アカウントなしの予想は、この時点までにアカウントに保存された場合にのみ有効です。ボーナスは1人1回：1アカウントにつき1回、1端末につき1回。Hiladsチームのアカウントとテスト用アカウントは対象外です。コンテストに参加し、公式ルールの参加資格を満たす参加者にのみ適用され、不正があった場合は取り消されます。'],
        'ko' => ['조기 예상 보너스', '{deadline} 전에 "목적지 맞히기" 게임의 예상이 기록된 Hilads 계정은 {points}점으로 대회를 시작합니다. 보너스는 무엇을 예상했든 같습니다. 예상이 맞든 틀리든 점수, 순위, 상품은 바뀌지 않습니다. 계정 없이 한 예상은 이 시점 전에 계정에 저장된 경우에만 인정됩니다. 1인당 1회: 계정당 1회, 기기당 1회. Hilads 팀 계정과 테스트 계정은 받을 수 없습니다. 대회에 참가하고 공식 규칙의 참가 자격을 갖춘 참가자에게만 적용되며, 부정행위가 있으면 취소됩니다.'],
        'fil' => ['Bonus sa maagang hula', 'Ang Hilads account na may hulang naitala sa larong "hulaan ang destinasyon" bago ang {deadline} ay magsisimula sa contest nang may {points} points. Pareho ang bonus kahit ano ang hula: tama man o mali ang hula, walang nagbabago sa points, ranking o premyo. Ang hulang ginawa nang walang account ay bibilangin lang kung may account na may hawak nito bago ang oras na iyon. Isang bonus bawat tao: isa bawat account at isa bawat device. Hindi ito makukuha ng mga account ng Hilads team at ng mga test account. Bibilangin lang ito para sa kalahok na sumali sa contest at kwalipikado ayon sa opisyal na patakaran, at aalisin ito kapag may pandaraya.'],
        'th' => ['โบนัสทายล่วงหน้า', 'บัญชี Hilads ที่มีคำทายบันทึกไว้ในเกม "ทายจุดหมาย" ก่อน {deadline} จะเริ่มการประกวดด้วย {points} คะแนน โบนัสเท่ากันไม่ว่าจะทายอะไร การทายถูกหรือผิดไม่เปลี่ยนคะแนน อันดับ หรือรางวัล คำทายที่ทำโดยไม่มีบัญชีจะนับเฉพาะเมื่อมีบัญชีถือคำทายนั้นไว้ก่อนเวลาดังกล่าว หนึ่งโบนัสต่อคน: หนึ่งครั้งต่อบัญชีและหนึ่งครั้งต่ออุปกรณ์ บัญชีของทีม Hilads และบัญชีทดสอบไม่ได้รับ โบนัสนับเฉพาะผู้เข้าร่วมที่เข้าร่วมการประกวดและมีสิทธิ์ตามกติกาอย่างเป็นทางการ และจะถูกยกเลิกหากมีการโกง'],
        'id' => ['Bonus tebakan awal', 'Akun Hilads yang memiliki tebakan tercatat untuk permainan "tebak destinasinya" sebelum {deadline} memulai kontes dengan {points} poin. Bonusnya sama apa pun tebakannya: tebakan benar atau salah tidak mengubah poin, peringkat, maupun hadiah. Tebakan tanpa akun hanya dihitung jika sebuah akun memegangnya sebelum waktu tersebut. Satu bonus per orang: satu per akun dan satu per perangkat. Akun tim Hilads dan akun uji tidak mendapatkannya. Bonus hanya berlaku bagi peserta yang bergabung dengan kontes dan memenuhi syarat menurut aturan resmi, dan dibatalkan jika ada kecurangan.'],
        'hi' => ['जल्दी अंदाज़ा बोनस', 'जिस Hilads अकाउंट में "मंज़िल का अंदाज़ा लगाओ" गेम का अंदाज़ा {deadline} से पहले दर्ज है, वह {points} पॉइंट्स के साथ प्रतियोगिता शुरू करता है। अंदाज़ा कुछ भी हो, बोनस एक जैसा है: सही या गलत अंदाज़े से पॉइंट्स, रैंकिंग या इनाम नहीं बदलते। बिना अकाउंट के लगाया गया अंदाज़ा तभी गिना जाता है जब उस समय से पहले कोई अकाउंट उसे रखता हो। हर व्यक्ति को एक बोनस: हर अकाउंट पर एक और हर डिवाइस पर एक। Hilads टीम और टेस्ट अकाउंट्स को यह नहीं मिलता। यह सिर्फ़ उस प्रतिभागी के लिए गिना जाता है जो प्रतियोगिता में शामिल होता है और आधिकारिक नियमों के अनुसार योग्य है, और धोखाधड़ी होने पर हटा दिया जाता है।'],
        'ru' => ['Бонус за ранний выбор', 'Аккаунт Hilads, в котором до {deadline} записан вариант в игре «Угадай направление», начинает конкурс с {points} очками. Бонус одинаковый при любом выборе: верный или неверный вариант не меняет ни очков, ни рейтинга, ни приза. Вариант, выбранный без аккаунта, засчитывается, только если до этого момента он закреплён за аккаунтом. Один бонус на человека: один на аккаунт и один на устройство. Аккаунты команды Hilads и тестовые аккаунты его не получают. Он засчитывается только участнику, который присоединился к конкурсу и соответствует условиям официальных правил, и отменяется в случае мошенничества.'],
        'ar' => ['مكافأة التوقع المبكر', 'حساب Hilads الذي سُجّل له توقع في لعبة «خمّن الوجهة» قبل {deadline} يبدأ المسابقة بـ {points} نقاط. المكافأة نفسها مهما كان التوقع: التوقع الصحيح أو الخاطئ لا يغيّر النقاط ولا الترتيب ولا الجائزة. التوقع الذي يتم بلا حساب لا يُحتسب إلا إذا كان مسجلًا في حساب قبل هذا الموعد. مكافأة واحدة لكل شخص: واحدة لكل حساب وواحدة لكل جهاز. لا تحصل عليها حسابات فريق Hilads وحسابات الاختبار. لا تُحتسب إلا للمشارك الذي ينضم إلى المسابقة ويستوفي شروط القواعد الرسمية، وتُلغى في حال الاحتيال.'],
    ];
    /** The teaser rules' store statement (2026-12-14, App Review guideline 5.3). */
    private const RULES_TEASER_STORES = [
        'en' => ['Apple and Google', 'Apple Inc. and Google LLC are not sponsors of this contest and are not involved in it in any way.'],
        'fr' => ['Apple et Google', 'Apple Inc. et Google LLC ne sont pas sponsors de ce concours et n\'y sont associés d\'aucune manière.'],
        'vi' => ['Apple và Google', 'Apple Inc. và Google LLC không phải là nhà tài trợ của cuộc thi này và không liên quan đến cuộc thi dưới bất kỳ hình thức nào.'],
        'es' => ['Apple y Google', 'Apple Inc. y Google LLC no patrocinan este concurso y no participan en él de ninguna manera.'],
        'it' => ['Apple e Google', 'Apple Inc. e Google LLC non sono sponsor di questo concorso e non sono coinvolte in alcun modo.'],
        'pt-br' => ['Apple e Google', 'A Apple Inc. e a Google LLC não patrocinam este concurso e não estão envolvidas nele de nenhuma forma.'],
        'pt-pt' => ['Apple e Google', 'A Apple Inc. e a Google LLC não patrocinam este concurso e não estão envolvidas nele de forma alguma.'],
        'de' => ['Apple und Google', 'Apple Inc. und Google LLC sind keine Sponsoren dieses Wettbewerbs und in keiner Weise daran beteiligt.'],
        'nl' => ['Apple en Google', 'Apple Inc. en Google LLC zijn geen sponsors van deze wedstrijd en zijn er op geen enkele manier bij betrokken.'],
        'zh-hans' => ['Apple 与 Google', 'Apple Inc. 和 Google LLC 不是本比赛的赞助方，也不以任何方式参与本比赛。'],
        'zh-hant' => ['Apple 與 Google', 'Apple Inc. 和 Google LLC 並非本比賽的贊助者，也未以任何方式參與本比賽。'],
        'ja' => ['AppleとGoogle', 'Apple Inc.およびGoogle LLCは本コンテストのスポンサーではなく、いかなる形でも関与していません。'],
        'ko' => ['Apple 및 Google', 'Apple Inc.와 Google LLC는 이 대회의 후원사가 아니며 어떤 방식으로도 관여하지 않습니다.'],
        'fil' => ['Apple at Google', 'Ang Apple Inc. at Google LLC ay hindi sponsor ng contest na ito at walang anumang kinalaman dito.'],
        'th' => ['Apple และ Google', 'Apple Inc. และ Google LLC ไม่ใช่ผู้สนับสนุนการประกวดนี้ และไม่มีส่วนเกี่ยวข้องใด ๆ ทั้งสิ้น'],
        'id' => ['Apple dan Google', 'Apple Inc. dan Google LLC bukan sponsor kontes ini dan tidak terlibat dengan cara apa pun.'],
        'hi' => ['Apple और Google', 'Apple Inc. और Google LLC इस प्रतियोगिता के प्रायोजक नहीं हैं और किसी भी तरह से इससे जुड़े नहीं हैं।'],
        'ru' => ['Apple и Google', 'Apple Inc. и Google LLC не являются спонсорами этого конкурса и никак в нём не участвуют.'],
        'ar' => ['Apple وGoogle', 'شركتا Apple Inc. وGoogle LLC ليستا راعيتين لهذه المسابقة ولا علاقة لهما بها بأي شكل.'],
    ];

    /**
     * The rules while a teaser's answer is still secret (2026-12-10; 2026-12-14 whatever "Teaser on" says): the notice, the
     * early guess bonus's clause while it's on, the store statement. Never a season's stored rules (they name the prize).
     */
    private static function teaserRules(array $v, string $locale): array
    {
        // 2026-12-14 (owner, App Review 5.3): the complete official rules, with only the destination withheld ("a
        // destination announced on {reveal}, among {options}"), in English for every language (no translation can name
        // the destination). The early guess bonus's clause only while the bonus is on.
        $vals = self::teaserRulesValues($v);
        $body = strtr(self::RULES_TEASER_FULL, $vals);
        $bonus = class_exists('ContestBonus') && ContestBonus::on($v) && ContestBonus::deadline($v) !== null;
        $body = preg_replace($bonus ? '/\[\[bonus\]\]|\[\[\/bonus\]\]/' : '/\[\[bonus\]\][\s\S]*?\[\[\/bonus\]\]\n?/', '', $body) ?? $body;
        $body = self::inviteBlock($body, $v);
        return ['season' => null, 'locale' => 'en', 'body' => self::fillRules($body, $v, 'en'), 'isFinal' => false, 'version' => 0, 'updatedAt' => null, 'teaser' => true];
    }

    /** The invite bonus's clause (2026-12-17): kept while the bonus is on, removed while it is off. */
    public static function inviteBlock(string $body, array $s): string
    {
        $on = class_exists('ContestInvites') && ContestInvites::on($s);
        return preg_replace($on ? '/\[\[invite\]\]|\[\[\/invite\]\]/' : '/\[\[invite\]\][\s\S]*?\[\[\/invite\]\]\n?/', '', $body) ?? $body;
    }

    /** Who organises the contest (2026-12-14, owner: an individual) and how to reach them. */
    public const RULES_ORGANISER = 'Jacques Huynh';
    public const RULES_CONTACT = 'contact@hilads.live';
    public const RULES_LAW = 'the law of Vietnam';

    /** The values the teaser's full rules need beyond fillRules' tokens. */
    private static function teaserRulesValues(array $v): array
    {
        $names = ['BR' => 'Brazil', 'IT' => 'Italy'];
        $ex = array_map(static fn(string $c): string => $names[$c] ?? $c, (array) ($v['excluded_countries'] ?? []));
        $exText = $ex === [] ? '' : (count($ex) === 1 ? $ex[0] : implode(', ', array_slice($ex, 0, -1)) . ' and ' . end($ex));
        $exSentence = $exText === '' ? 'Residents of any country where this kind of contest is not allowed cannot enter.'
            : "Residents of {$exText} cannot enter, nor can residents of any country where this kind of contest is not allowed.";
        $opts = class_exists('ContestTeaser') ? array_column(ContestTeaser::payload($v, 'en', null)['options'] ?? [], 'label') : [];
        $optText = count($opts) > 1 ? implode(', ', array_slice($opts, 0, -1)) . ' and ' . end($opts) : (string) ($opts[0] ?? '');
        $reveal = !empty($v['teaser_reveal_at']) ? gmdate('j F Y', (int) strtotime((string) $v['teaser_reveal_at'])) : '…';
        $per = max(1, (int) ($v['headstart_per_rank'] ?? 1));
        $top = (int) ($v['headstart_top_n'] ?? 0);
        $t10 = self::pointsTable()['top10'] ?? null;
        $res = !empty($v['results_at']) ? gmdate('j F Y, H:i', (int) strtotime((string) $v['results_at'])) . ' UTC' : 'the date shown in the app';
        return [
            '{{organiser}}' => self::RULES_ORGANISER, '{{contact}}' => self::RULES_CONTACT, '{{law}}' => self::RULES_LAW,
            '{{excluded_sentence}}' => $exSentence, '{{destination}}' => "a destination announced on {$reveal}, among {$optText}",
            '{{reveal}}' => $reveal, '{{hs_max}}' => (string) ($top * $per), '{{hs_min}}' => (string) $per,
            '{{top10}}' => (string) (int) ($t10['points'] ?? 5), '{{top10_photos}}' => (string) (int) ($t10['minPhotos'] ?? 50),
            '{{results_at}}' => $res,
            // The season's own fallback text names the destination ("a souvenir from Vietnam"): never in the teaser's rules.
            '{{fallback}}' => 'a souvenir from the destination country',
        ];
    }

    /** The teaser's full rules (English; {{tokens}} as fillRules plus teaserRulesValues). From the owner's draft v3. */
    private const RULES_TEASER_FULL = <<<'MD'
# {{season}}: official rules

## 1. Organiser
The {{season}} (the "Contest") is organised by {{organiser}}, an individual, publisher of the Hilads app and website ("Hilads", "we"). Contact: {{contact}}.

**Apple Inc. and Google LLC are not sponsors of the Contest and are not involved in it in any way.** Questions about the Contest go to the organiser, never to Apple or Google.

## 2. Dates
The Contest runs from {{start}} to {{end}} ({{weeks}} weeks): a first part of {{season_weeks}} weeks, then a final week from {{final_start}} to {{end}}. Days follow the Hilads daily challenge: each day starts at the daily drop.

Before {{start}}, the app shows a preview of the Contest, including a free "guess the destination" game. The destination is announced in the app on {{reveal}}. Points earned before {{start}} don't count for the Contest, except the early guess bonus (section 4).

## 3. Who can enter
- **Entry is free. No purchase or payment of any kind is needed** to enter, to play or to win.
- You must be 18 or older when you join.
- One account per person, one entry. Duplicate or fake accounts are disqualified and do not count, neither in the rankings nor toward the players' goal (section 6).
- **Eligibility is by country of residence, not nationality.** {{excluded_sentence}} The list of excluded countries is fixed before the Contest starts and shown in the app when you join.
- Members of the Hilads team and of their household cannot win.

## 4. How to enter and earn points
To enter, download the free Hilads app, create a free account, open the Trip tab during the Contest and tap "Join": choose your country of residence, declare that you are 18 or older and don't live in an excluded country, and accept these rules. Hilads keeps this declaration and its date. A false declaration leads to disqualification (section 9).

The Contest uses the regular Hilads points. They count from the day you join, on the daily challenges dated during the Contest:
- **Daily photo:** +{{play}} points for each daily challenge you play (one approved photo, once a day).
- **The day's top 10:** +{{top1}}, +{{top2}} or +{{top3}} points when your photo is 1st, 2nd or 3rd of the day worldwide, and +{{top10}} points for 4th to 10th place on days with at least {{top10_photos}} approved photos worldwide. Places go to the photos with the most votes; a tie goes to the photo posted first; a photo needs at least one vote to place. Only votes that meet section 9 count, and in the final week section 5 adds a condition.
- **Votes** don't give points on their own: they decide the day's top 10 and break ties (section 5).
[[invite]]- **Invite bonus:** +{{friend}} points when a friend who signed up with your invite link has their first photo approved, whatever the date, including before the Contest starts, until {{invite_last}} (nothing is credited from {{final_start}}, when the final week starts). Up to {{friends_max}} friends for the whole Contest, and +{{crew}} more points when your {{crew_size_place}} friend is credited: at most {{invite_max}} points. The friend must have a confirmed email, an account at least 3 days old, a phone that no other Hilads account has used and that isn't yours, and must not live in an excluded country; a friend who already had an account doesn't count. Test accounts don't count. Like the early guess bonus, it counts only for an eligible participant who joins the Contest, in the ranking before the final week (never in the final week's), once they have at least one approved photo in the Contest, and is removed in case of fraud (section 9).
[[/invite]][[bonus]]- **Early guess bonus:** a Hilads account that holds a guess in the "guess the destination" game before {{bonus_deadline}} starts the Contest with +{{bonus}} points. Guessing is free and the bonus is the same whatever country was guessed: **whether the guess is right or wrong has no effect on points, on the rankings or on the prize.** A guess made without an account (on the website or in the app before signing up) gets the bonus only if an account is created and holds the guess before {{bonus_deadline}}. One bonus per person: one per account and one per device. Hilads team and test accounts don't get it. It counts only for an eligible participant who joins the Contest, in the ranking before the final week, once they have at least one approved photo in the Contest, and is removed in case of fraud (section 9).
[[/bonus]]
Photos and points removed by moderation are removed from the Contest too. Joining doesn't change how you play or how your Hilads points are counted.

## 5. Final week and how the winner is chosen
- **Who plays the final week:** participants with at least {{final_photos}} approved photos posted during the Contest before {{final_start}}. You can post at most one photo a day, so you must join on {{last_join}} at the latest. Participants who join later can still play and count toward the players' goal, but can't play the final week or win.
- The final week has its own ranking: points start from zero on {{final_start}}, and only qualified participants are ranked.
- **Head start:** the top {{hs_top}} qualified participants of the ranking before the final week start it with a bonus: {{hs_max}} points for first place, then {{hs_min}} points less for each place, down to {{hs_min}} points for {{hs_top_place}} place.
- **Votes in the final week** count only from accounts created before {{final_start}} that had at least one approved photo on a daily challenge dated before {{final_start}}. Other votes still show in the app but don't count for the Contest.
- **Tie-break:** the participant whose photos got the most votes in that part of the Contest is ahead; if still tied, the first to reach the score; if still tied, the earliest to join the Contest.
- **The winner** is the qualified participant who finishes first in the final-week ranking, after Hilads checks the votes and the accounts (section 9). The ranking shown at the close is provisional until these checks are done.

## 6. The players' goal
The trip is unlocked when at least {{players}} different participants have each posted at least {{photos}} approved photo during the Contest. Disqualified participants and duplicate or fake accounts don't count. The app shows the number of players reached.

If fewer than {{players}} participants have done so when the Contest ends, the winner still wins: they receive {{fallback}} instead of the trip.

## 7. Prize
If the players' goal is reached (section 6), the winner gets a one-week trip to {{destination}}:
- a round-trip international economy flight from the airport nearest the winner's home, up to USD 2,000 (above that, the winner pays the difference or picks cheaper dates);
- lodging and transport in the destination country.
Not included: visa, travel insurance, meals and personal expenses. The travel dates are agreed between the winner and Hilads, within 12 months of the announcement.

Prizes are personal, non-transferable and cannot be exchanged for cash. If a prize can't be delivered, Hilads may replace it with a prize of similar value.

## 8. How the winner is announced
Hilads announces the winner in the app on {{results_at}}; if the checks aren't finished by then, the app says so and the winner is announced as soon as they are. Hilads contacts the winner in the app and by email. Before the prize is awarded, the winner must prove their identity, age (18 or older) and country of residence with an official photo ID and a recent proof of address. If the winner doesn't answer within 14 days, can't provide these proofs, or isn't eligible, they lose the prize and the next eligible participant in the final-week ranking wins, under the same conditions.

## 9. Fair play and moderation
Hilads moderates photos and may invalidate photos, votes or referred friends for the Contest, and disqualify an entry, in case of fraud or rule breaking: fake or duplicate accounts, bought or exchanged votes, automated activity, photos that aren't yours, or anything against the Hilads community rules. Votes count only from accounts with a confirmed email, at least 3 days old, one account per device. **Multiple accounts and vote exchanges are forbidden**: Hilads may cancel the votes concerned and disqualify the participants involved, including after the close and before the winner is announced.

## 10. Your photos
You keep the rights to your photos. By posting during the Contest, you allow Hilads to show them, credited with your username, in the app, on the website and in Hilads communications about the Contest, worldwide and for free, during the Contest and for 2 years after it ends. Only post photos you took yourself; if a person can be recognised, make sure they agree.

## 11. Personal data
Hilads uses your account data, your country, your age confirmation and your Contest activity to run the Contest, check eligibility and deliver the prize, as described in the Hilads privacy policy (https://hilads.live/privacy). The winner's details are shared with travel providers only to deliver the prize. The organiser is responsible for this data; to exercise your rights, write to {{contact}}.

## 12. Taxes, visas and travel
The winner is responsible for any taxes on the prize and for their passport, visa, vaccinations, insurance and any other travel requirement.

## 13. Changes
Hilads may change, suspend, shorten or cancel the Contest, or replace a prize with one of similar value, in case of force majeure or events beyond its control (for example large-scale fraud, a technical failure or travel restrictions). Any change is published on this page.

## 14. Applicable law and contact
These rules are governed by {{law}}; any dispute that can't be settled amicably goes to the competent courts of Vietnam. Questions about the Contest: {{contact}}.
MD;

    /** A season whose teaser answer isn't out yet (texts set, not revealed), teaser on or off: its rules stay private. */
    private static function teaserSecret(array $s): bool
    {
        return class_exists('ContestTeaser') && ContestTeaser::valid($s['teaser'] ?? null) && !ContestTeaser::revealed($s);
    }

    public static function rules(?int $seasonId, string $locale): array
    {
        $pdo = Database::pdo();
        // A guessing teaser running (2026-12-10): no season's rules at all, whichever is asked (the draft names the prize,
        // and older seasons name their destination): a neutral notice instead.
        $v = self::visibleFor(null);
        if ($v !== null && self::phase($v) === 'teaser') return self::teaserRules($v, $locale);
        $season = $seasonId !== null ? self::season($seasonId) : null;
        if ($season === null) {
            // The season the apps show (2026-12-01: the same choice as Today and Trip), else the latest published one.
            $season = self::visibleFor(null);
            if ($season === null) {
                // 2026-12-14: no season shows, but a real season's teaser answer is still secret ("Teaser on" off): the notice,
                // never an older season's rules (they can name the same destination).
                $q = $pdo->query("SELECT * FROM contest_seasons WHERE NOT is_test AND teaser IS NOT NULL AND status <> 'archived' ORDER BY id DESC");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $ns = self::normalizeSeason($row);
                    if (self::teaserSecret($ns)) return self::teaserRules($ns, $locale);
                }
                $r = $pdo->query("SELECT * FROM contest_seasons ORDER BY is_test, (status IN ('draft', 'archived')), id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $season = $r ? self::normalizeSeason($r) : null;
            }
        }
        // The guessing teaser (2026-12-09): its season's rules name the prize; never public before the reveal.
        if ($season !== null && self::phase($season) === 'teaser') $season = null;
        // 2026-12-14: a season with a teaser still secret, even with "Teaser on" off or asked by ?season=: the notice only.
        if ($season !== null && self::teaserSecret($season)) return self::teaserRules($season, $locale);
        if ($season === null) {
            return ['season' => null, 'locale' => 'en', 'body' => self::fillRules(self::placeholderRules(null), null), 'isFinal' => false, 'version' => 0, 'updatedAt' => null];
        }
        $stmt = $pdo->prepare("SELECT locale, body, is_final, version, updated_at FROM contest_rules WHERE season_id = ? AND locale IN (?, 'en')
                               ORDER BY (locale = ?) DESC LIMIT 1");
        $stmt->execute([$season['id'], $locale, $locale]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            // The public name (no "test": the rules page is linked from /join, 2026-12-03).
            'season'    => ['id' => $season['id'], 'name' => self::publicName($season), 'startDate' => $season['start_date'], 'endDate' => $season['end_date']],
            'locale'    => $r['locale'] ?? 'en',
            'body'      => self::fillRules($r['body'] ?? self::placeholderRules($season), $season, (string) ($r['locale'] ?? $locale)),
            'isFinal'   => $r ? DailyProofRepository::bool($r['is_final']) : false,
            'version'   => (int) ($r['version'] ?? 0),
            'updatedAt' => $r['updated_at'] ?? null,
        ];
    }

    /**
     * The rules template (markdown, English): what a new season's rules start from (Admin › Rules).
     * {{tokens}} are filled from the season's dates and settings when the page shows it (fillRules),
     * so the text and its translations never go stale when a date or a number changes. The page
     * itself shows the DRAFT banner until the admin ticks Final. [TBD: …] = for the owner / lawyer.
     */
    public const RULES_TOKENS = ['season', 'start', 'final_start', 'end', 'weeks', 'season_weeks', 'play', 'top1', 'top2', 'top3', 'week',
                                 'friend', 'crew', 'crew_size', 'friends_month', 'hs_top', 'hs_top_place', 'players', 'photos', 'fallback', 'souvenir_to',
                                 'final_photos', 'last_join', 'bonus', 'bonus_deadline', 'friends_max', 'invite_max', 'crew_size_place', 'invite_last'];

    public static function placeholderRules(?array $s = null): string
    {
        return <<<'MD'
# {{season}}: official rules

## 1. Organiser
The {{season}} (the "Contest") is organised by [TBD: organiser's legal name, legal form, registered address and company number] ("Hilads", "we"), the publisher of the Hilads app and website.

Apple Inc. and Google LLC are not sponsors of the Contest and are not involved in it in any way.

## 2. Dates
The Contest runs from {{start}} to {{end}} ({{weeks}} weeks): a first part of {{season_weeks}} weeks, then a final week from {{final_start}} to {{end}}. Days follow the Hilads daily challenge: each day starts at the daily drop.

Before {{start}}, the app may show a preview of the Contest. Points earned before {{start}} don't count for the Contest.

## 3. Who can enter
- Entry is free. No purchase is needed.
- You must be 18 or older when you join.
- One account per person, one entry. Duplicate or fake accounts are disqualified and do not count, neither in the rankings nor toward the players' goal (section 6).
- Residents of [TBD: excluded countries] and of any country where this kind of contest is not allowed cannot enter.
- [TBD: confirm] Hilads employees and their households cannot win.
- To enter, tap "Join" in the app during the Contest, confirm you are 18 or older, choose your country and accept these rules.

## 4. Points
The Contest uses the regular Hilads points, the same ones as in the app's rankings, except the perfect-week bonus, which doesn't count in the Contest. They count for the Contest from the day you join, on the daily challenges dated during the Contest:
- **Daily photo:** +{{play}} points for each daily challenge you play (one approved photo, once a day).
- **The day's top 3:** +{{top1}}, +{{top2}} or +{{top3}} points when your photo is 1st, 2nd or 3rd of the day worldwide. The top 3 are the day's 3 photos with the most votes; a tie goes to the photo posted first; a photo needs at least one vote to place. Only votes from accounts that meet section 9 count (a confirmed email, an account at least 3 days old, one account per device).
- **Invite bonus:** +{{friend}} points when a friend who signed up with your invite link has their first photo approved, whatever the date, including before the Contest starts, until {{invite_last}} (nothing is credited from {{final_start}}). Up to {{friends_max}} friends for the whole Contest, and +{{crew}} more points when your {{crew_size_place}} friend is credited: at most {{invite_max}} points. The friend must have a confirmed email, an account at least 3 days old, a phone that no other Hilads account has used and that isn't yours, and must not live in an excluded country; a friend who already had an account doesn't count. **The invite bonus counts in the ranking before the final week, not in the final week**, once you have at least one approved photo in the Contest.
- **Votes:** votes don't give points on their own: they decide the day's top 3, and they break ties (section 5).
- **Not counted in the Contest:** the perfect-week bonus (it counts only in the permanent Hilads ranking).
- **Early guess bonus:** a Hilads account that has a guess recorded for the "guess the destination" game before {{bonus_deadline}} starts the Contest with +{{bonus}} points, whether the guess was made on the website before installing the app, in the app, or by an existing account. The bonus is the same whatever country was guessed: whether the guess is right or wrong has no effect on points, on the rankings or on the prize. One bonus per person (one per account and one per device); Hilads team and test accounts don't get it. It counts from the first day of the Contest, but a participant appears in the ranking only once they have an approved photo, and it doesn't count as the time a score was reached for ties.

Points earned before you join, or on challenges dated outside the Contest, don't count. Photos and points removed by moderation are removed from the Contest too.

## 5. Final week and winner
- **Who plays the final week:** only participants with at least {{final_photos}} approved photos posted during the Contest before {{final_start}}. You can post at most one photo a day (one daily challenge a day, one photo per challenge), so to reach {{final_photos}} photos you must join on {{last_join}} at the latest. Participants who join later can still play and their photos count toward the players' goal (section 6), but they can't play the final week or win.
- The final week has its own ranking. Points start from zero on {{final_start}}: only points from the final week's challenges count in it, and only participants who qualified (above) are ranked in it.
- **Head start:** the top {{hs_top}} qualified participants of the ranking before the final week start it with a bonus: {{hs_top}} points for first place, down to 1 point for {{hs_top_place}} place. A participant who didn't qualify gets no head start; the next qualified participant moves up.
- **Ties** (in the ranking before the final week and in the final-week ranking): the player whose photos got the most votes in that part of the Contest is ahead; if still tied, the first to reach the score; if still tied, the earliest to join the Contest. Since most players earn the same {{play}} points a day, votes will often decide the order.
- The winner is the qualified participant who finishes first in the final-week ranking when the Contest ends on {{end}}, after the checks in section 9. Hilads announces the result in the app within [TBD] days and contacts the winner in the app and by email. If the winner doesn't answer within [TBD] days, or isn't eligible, the next eligible participant in the final-week ranking wins.

## 6. The players' goal
The trip is unlocked when at least {{players}} different participants have each posted at least {{photos}} approved photo during the Contest. Disqualified participants and duplicate or fake accounts don't count. The app shows the number of players reached.

If fewer than {{players}} participants have done so when the Contest ends, the winner of the final week still wins: they receive {{fallback}} instead of the trip.

## 7. Prize
If the players' goal is reached (section 6), a one-week trip to Vietnam for the winner:
- A round-trip international economy flight from the airport nearest the winner's home, up to USD 2,000. If the flight costs more than USD 2,000, the winner pays the difference or picks cheaper dates.
- Lodging and transport in Vietnam are included.
- Not included: visa, travel insurance, meals and personal expenses.
- The travel dates are agreed between the winner and Hilads, [TBD: within which period].

**Souvenir prizes:** [TBD: keep only if souvenir prizes are on for this Contest] ranks 2 to {{souvenir_to}} of the final-week ranking each receive a Vietnam souvenir pack, shipped to them.

Prizes are personal and non-transferable, and cannot be exchanged for cash. If a prize cannot be delivered, Hilads may replace it with a prize of similar value.

## 8. Your game doesn't change
Joining doesn't change how you play or how your Hilads points are counted: the Contest only reads them. Leaving the Contest or being disqualified never removes your Hilads points.

## 9. Fair play and moderation
Hilads moderates photos and may invalidate photos, likes or referred friends for the Contest, and disqualify an entry, in case of fraud or rule breaking: fake or duplicate accounts (which never count toward the players' goal), bought or exchanged likes, automated activity, photos that aren't yours, or anything against the Hilads community rules. Before awarding a prize, Hilads may ask the winner to prove their identity, age and country.

## 10. Your photos
You keep the rights to your photos. By posting during the Contest, you allow Hilads to show your photos, credited with your username, in the app, on the website and in Hilads communications about the Contest, worldwide, for free, [TBD: for how long]. Only post photos you took yourself; if a person can be recognised, make sure they agree.

## 11. Personal data
Hilads uses your account data, your country, your age confirmation and your Contest activity to run the Contest, check eligibility and deliver the prizes, as described in the [Hilads privacy policy](https://hilads.live/privacy). The winner's details are shared with travel providers only to deliver the prize. [TBD: data controller and contact for your rights].

## 12. Taxes, visas and travel
The winner is responsible for any taxes on the prize and for their passport, visa, vaccinations, insurance and any other travel requirement.

## 13. Changes
Hilads may change, suspend, shorten or cancel the Contest, or replace a prize with one of similar value, in case of force majeure or events beyond its control (for example large-scale fraud, a technical failure or travel restrictions). Any change is published on this page with a new version number.

## 14. Applicable law and contact
[TBD: applicable law and competent courts.] Questions about the Contest: [TBD: contact email].
MD;
    }

    /** The rules text with its {{tokens}} filled from the season (dates in English words, else ISO). */
    public static function fillRules(string $body, ?array $s, string $locale = 'en'): string
    {
        $s ??= ['name' => 'Launch Trip', 'start_date' => null, 'end_date' => null, 'final_week_start' => null,
                'headstart_top_n' => 10, 'prize_threshold_players' => 500, 'prize_threshold_photos' => 1, 'final_week_min_photos' => 10];
        $date = static function (?string $d) use ($locale): string {
            if (!$d) return '…';
            $t = strtotime($d . ' 12:00:00 UTC');
            return $locale === 'en' ? gmdate('j F Y', $t) : gmdate('Y-m-d', $t);
        };
        $days = static fn(?string $a, ?string $b): int => $a && $b ? (int) round((strtotime($b) - strtotime($a)) / 86400) + 1 : 0;
        $weeks = (int) round($days($s['start_date'], $s['end_date']) / 7);
        $sv = $s['souvenir'] ?? [];
        if (is_string($sv)) $sv = json_decode($sv, true);
        $pt = isset($s['id']) ? self::seasonPoints($s) : self::pointsTable();
        $vals = [
            'season' => self::publicName($s), 'start' => $date($s['start_date']), 'final_start' => $date($s['final_week_start']),
            'end' => $date($s['end_date']), 'weeks' => (string) $weeks,
            'season_weeks' => (string) ($s['start_date'] && $s['final_week_start'] ? max(0, (int) round((strtotime($s['final_week_start']) - strtotime($s['start_date'])) / 86400 / 7)) : 0),
            'play' => (string) $pt['play'], 'top1' => (string) $pt['podium'][0], 'top2' => (string) $pt['podium'][1], 'top3' => (string) $pt['podium'][2],
            'week' => (string) $pt['week'], 'friend' => (string) $pt['friend'], 'crew' => (string) $pt['crew'],
            'crew_size' => (string) $pt['crewSize'], 'friends_month' => (string) $pt['friendsPerMonth'],
            // The invite bonus (2026-12-17): the whole contest's cap, the most it gives, the last day a friend is credited.
            'friends_max' => (string) $pt['crewSize'], 'invite_max' => (string) ($pt['inviteMax'] ?? ($pt['crewSize'] * $pt['friend'] + $pt['crew'])),
            'crew_size_place' => class_exists('Ordinal') ? Ordinal::format((int) $pt['crewSize'], $locale) : $pt['crewSize'] . 'th',
            'invite_last' => !empty($s['final_week_start'])
                ? $date((new DateTimeImmutable((string) $s['final_week_start'] . ' 12:00:00', new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d')) : '…',
            'hs_top' => (string) $s['headstart_top_n'],
            'hs_top_place' => class_exists('Ordinal') ? Ordinal::format((int) $s['headstart_top_n'], $locale) : (string) $s['headstart_top_n'],
            'players' => (string) $s['prize_threshold_players'], 'photos' => (string) $s['prize_threshold_photos'],
            'fallback' => self::fallbackPrize($s, $locale),
            'final_photos' => (string) (int) ($s['final_week_min_photos'] ?? 0),
            'last_join' => $date(self::lastJoinDate($s)),
            'souvenir_to' => (string) max(2, min(50, (int) ((is_array($sv) ? $sv['to'] ?? null : null) ?? 10))),
            // The early guess bonus (2026-12-14).
            'bonus' => (string) (int) ($s['guess_bonus_points'] ?? 10),
            'bonus_deadline' => ($bd = class_exists('ContestBonus') && isset($s['id']) ? ContestBonus::deadline($s) : null) !== null
                ? ($locale === 'en' ? gmdate('j F Y, H:i', $bd) : gmdate('Y-m-d H:i', $bd)) . ' UTC' : '…',
        ];
        return preg_replace_callback('/\{\{(\w+)\}\}/', static fn(array $m): string => $vals[$m[1]] ?? $m[0], $body) ?? $body;
    }

    // ── Admin ───────────────────────────────────────────────────────────────

    public static function log(?int $seasonId, string $action, ?string $target = null, array $detail = []): void
    {
        Database::pdo()->prepare("INSERT INTO contest_admin_log (season_id, action, target, detail) VALUES (?, ?, ?, ?::jsonb)")
            ->execute([$seasonId, $action, $target, json_encode($detail, JSON_UNESCAPED_UNICODE)]);
    }

    /** Invalidate a photo or a vote for the contest only (the game keeps it). */
    public static function invalidate(int $seasonId, string $kind, string $targetId, string $reason): void
    {
        if (!in_array($kind, ['photo', 'vote', 'invite'], true)) throw new InvalidArgumentException('kind');
        if (trim($reason) === '') throw new InvalidArgumentException('Give a reason.');
        Database::pdo()->prepare("INSERT INTO contest_invalidations (season_id, kind, target_id, reason) VALUES (?, ?, ?, ?)
                                  ON CONFLICT DO NOTHING")->execute([$seasonId, $kind, $targetId, trim($reason)]);
        self::log($seasonId, "invalidate_{$kind}", $targetId, ['reason' => trim($reason)]);
        self::forget($seasonId);
    }

    public static function undoInvalidation(int $seasonId, int $id): void
    {
        $stmt = Database::pdo()->prepare("UPDATE contest_invalidations SET undone_at = now() WHERE id = ? AND season_id = ? AND undone_at IS NULL
                                          RETURNING kind, target_id");
        $stmt->execute([$id, $seasonId]);
        if ($r = $stmt->fetch(PDO::FETCH_ASSOC)) self::log($seasonId, "undo_invalidate_{$r['kind']}", $r['target_id']);
        self::forget($seasonId);
    }

    public static function disqualify(int $seasonId, string $userId, bool $on, string $reason = ''): void
    {
        if ($on && trim($reason) === '') throw new InvalidArgumentException('Give a reason.');
        Database::pdo()->prepare("UPDATE contest_participants SET disqualified = ?, dq_reason = ?, dq_at = CASE WHEN ? THEN now() END
                                  WHERE season_id = ? AND user_id = ?")
            ->execute([$on ? 'true' : 'false', $on ? trim($reason) : null, $on ? 'true' : 'false', $seasonId, $userId]);
        self::log($seasonId, $on ? 'disqualify' : 'undo_disqualify', $userId, $on ? ['reason' => trim($reason)] : []);
        self::forget($seasonId);
    }

    /** A participant's contest photos, every like on them (valid or not), invalidations. */
    public static function participantDetail(array $season, string $userId): array
    {
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare("
            SELECT dp.id, dc.challenge_date::text AS date, dp.photo_url, dp.moderation_status, dp.created_at,
                   (dp.created_at >= cp.joined_at) AS after_join,
                   (SELECT ci.id FROM contest_invalidations ci WHERE ci.season_id = cp.season_id AND ci.kind = 'photo'
                     AND ci.target_id = dp.id AND ci.undone_at IS NULL) AS invalidation_id
            FROM contest_participants cp
            JOIN daily_proofs dp ON dp.user_id = cp.user_id
            JOIN daily_challenges dc ON dc.id = dp.challenge_id
            WHERE cp.season_id = ? AND cp.user_id = ? AND dc.challenge_date BETWEEN ? AND ?
              AND NOT dp.is_demo AND NOT dp.is_seed AND NOT dp.is_suggestion
            ORDER BY dc.challenge_date DESC
        ");
        $stmt->execute([$season['id'], $userId, $season['start_date'], $season['end_date']]);
        $photos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $votes  = [];
        if ($photos !== []) {
            $in   = implode(',', array_fill(0, count($photos), '?'));
            $stmt = $pdo->prepare("
                SELECT v.id, v.proof_id, v.created_at, v.voter_user_id, vu.username,
                       (" . self::excludedSql('vu', false) . ") AS excluded,
                       (SELECT ci.id FROM contest_invalidations ci WHERE ci.season_id = ? AND ci.kind = 'vote'
                         AND ci.target_id = v.id::text AND ci.undone_at IS NULL) AS invalidation_id
                FROM daily_votes v JOIN users vu ON vu.id = v.voter_user_id
                WHERE v.proof_id IN ($in) ORDER BY v.created_at
            ");
            $stmt->execute(array_merge([$season['id']], array_column($photos, 'id')));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) $votes[$v['proof_id']][] = $v;
        }
        return ['photos' => $photos, 'votes' => $votes];
    }

    /**
     * Suspicious signals (computed, nothing blocked): vote-only accounts, vote spikes,
     * referral rings, participants sharing a device.
     */
    public static function signals(array $season, int $spikePerHour = 10): array
    {
        $pdo = Database::pdo();
        $sid = $season['id'];
        $range = [$season['start_date'], $season['end_date']];

        // Accounts with no approved photo of their own that liked one participant 3+ times.
        $stmt = $pdo->prepare("
            SELECT v.voter_user_id AS voter, vu.username AS voter_name, to_timestamp(vu.created_at) AS voter_created,
                   dp.user_id AS target, tu.username AS target_name, count(*) AS n
            FROM daily_votes v
            JOIN daily_proofs dp     ON dp.id = v.proof_id
            JOIN daily_challenges dc ON dc.id = dp.challenge_id
            JOIN contest_participants cp ON cp.user_id = dp.user_id AND cp.season_id = ?
            JOIN users vu ON vu.id = v.voter_user_id
            JOIN users tu ON tu.id = dp.user_id
            WHERE dc.challenge_date BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM daily_proofs mp WHERE mp.user_id = v.voter_user_id AND mp.moderation_status = 'approved')
            GROUP BY v.voter_user_id, vu.username, vu.created_at, dp.user_id, tu.username
            HAVING count(*) >= 3 ORDER BY n DESC LIMIT 50
        ");
        $stmt->execute(array_merge([$sid], $range));
        $voteOnly = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // A participant's photo liked $spikePerHour+ times within one clock hour.
        $stmt = $pdo->prepare("
            SELECT dp.id AS photo, dp.user_id AS target, tu.username AS target_name,
                   date_trunc('hour', v.created_at) AS hour, count(*) AS n
            FROM daily_votes v
            JOIN daily_proofs dp     ON dp.id = v.proof_id
            JOIN daily_challenges dc ON dc.id = dp.challenge_id
            JOIN contest_participants cp ON cp.user_id = dp.user_id AND cp.season_id = ?
            JOIN users tu ON tu.id = dp.user_id
            WHERE dc.challenge_date BETWEEN ? AND ?
            GROUP BY dp.id, dp.user_id, tu.username, date_trunc('hour', v.created_at)
            HAVING count(*) >= ? ORDER BY n DESC LIMIT 50
        ");
        $stmt->execute(array_merge([$sid], $range, [$spikePerHour]));
        $spikes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Invited friends (both participants) on the inviter's device or network, or liking the inviter a lot.
        $stmt = $pdo->prepare("
            SELECT a.user_id AS referrer, au.username AS referrer_name, b.user_id AS friend, bu.username AS friend_name,
                   EXISTS (SELECT 1 FROM user_devices x JOIN user_devices y ON y.install_id = x.install_id AND y.user_id = a.user_id
                           WHERE x.user_id = b.user_id AND x.install_id <> '') AS same_device,
                   EXISTS (SELECT 1 FROM user_devices x JOIN user_devices y ON y.ip_hash = x.ip_hash AND y.user_id = a.user_id
                           WHERE x.user_id = b.user_id AND x.ip_hash <> '') AS same_network,
                   (SELECT count(*) FROM daily_votes v JOIN daily_proofs dp ON dp.id = v.proof_id
                     WHERE v.voter_user_id = b.user_id AND dp.user_id = a.user_id) AS likes_to_referrer
            FROM contest_participants b
            JOIN users bu ON bu.id = b.user_id
            JOIN contest_participants a ON a.season_id = b.season_id AND a.user_id = bu.invited_by_user_id
            JOIN users au ON au.id = a.user_id
            WHERE b.season_id = ?
        ");
        $stmt->execute([$sid]);
        $rings = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static fn(array $r): bool =>
            DailyProofRepository::bool($r['same_device']) || DailyProofRepository::bool($r['same_network']) || (int) $r['likes_to_referrer'] >= 3));

        // Participants sharing an install.
        $stmt = $pdo->prepare("
            SELECT x.install_id, string_agg(DISTINCT u.username, ', ') AS players, count(DISTINCT x.user_id) AS n
            FROM user_devices x JOIN contest_participants cp ON cp.user_id = x.user_id AND cp.season_id = ?
            JOIN users u ON u.id = x.user_id
            WHERE x.install_id <> ''
            GROUP BY x.install_id HAVING count(DISTINCT x.user_id) > 1
        ");
        $stmt->execute([$sid]);
        $sharedDevices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['voteOnly' => $voteOnly, 'spikes' => $spikes, 'rings' => $rings, 'sharedDevices' => $sharedDevices];
    }
}
