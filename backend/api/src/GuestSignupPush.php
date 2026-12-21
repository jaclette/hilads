<?php

declare(strict_types=1);

/**
 * The guest sign-up push (2026-12-21, owner): "Your guess is waiting / Create your account before January 1 and start
 * with 10 points." Sent from Admin › Push by hand, never automatically. It reaches app installs with no account that
 * accepted notifications (a guest push token), in their language, and opens Trip's account sheet (/trip?account=push).
 *
 * Never to a device that has an account: a guest later linked to an account (user_guest_links) or a token also held by
 * an account are left out. One push per guest, ever: PushOnce 'guest_signup_reminder' (a second send reaches only the
 * guests the first one did not). Closed from January 1, 14:00 UTC (the text names the deadline).
 *
 * Recorded in push_broadcasts as audience_type 'all_installs' with audience_filter {"kind":"guest_signup"} (the
 * table's CHECK lists no other type; no migration).
 */
final class GuestSignupPush
{
    public const EVENT     = 'guest_signup_reminder';
    public const DEEP_LINK = '/trip?account=push';
    public const CLOSES_AT = '2027-01-01T14:00:00Z';
    private const POINTS   = 10;

    /** [title, body]: body takes {n}. The date is written out per language (January 1). */
    private const TEXT = [
        'en'      => ['Your guess is waiting', 'Create your account before January 1 and start with {n} points.'],
        'fr'      => ["Ton pronostic t'attend", 'Crée ton compte avant le 1er janvier et commence avec {n} points.'],
        'vi'      => ['Dự đoán của bạn đang chờ', 'Tạo tài khoản trước ngày 1 tháng 1 và bắt đầu với {n} điểm.'],
        'es'      => ['Tu apuesta te espera', 'Crea tu cuenta antes del 1 de enero y empieza con {n} puntos.'],
        'it'      => ['Il tuo pronostico ti aspetta', 'Crea il tuo account prima del 1° gennaio e parti con {n} punti.'],
        'pt-br'   => ['Seu palpite está esperando', 'Crie sua conta antes de 1º de janeiro e comece com {n} pontos.'],
        'pt-pt'   => ['O teu palpite está à espera', 'Cria a tua conta antes de 1 de janeiro e começa com {n} pontos.'],
        'de'      => ['Dein Tipp wartet', 'Erstelle dein Konto vor dem 1. Januar und starte mit {n} Punkten.'],
        'nl'      => ['Je gok wacht op je', 'Maak je account aan vóór 1 januari en begin met {n} punten.'],
        'zh-hans' => ['你的竞猜在等你', '在1月1日前创建账号，先得 {n} 分。'],
        'zh-hant' => ['你的猜測在等你', '在1月1日前建立帳號，先得 {n} 分。'],
        'ja'      => ['あなたの予想が待っています', '1月1日までにアカウントを作成して、{n} ポイントからスタート。'],
        'ko'      => ['예측이 기다리고 있어요', '1월 1일 전에 계정을 만들고 {n}점으로 시작하세요.'],
        'fil'     => ['Naghihintay ang hula mo', 'Gumawa ng account bago ang Enero 1 at magsimula nang may {n} puntos.'],
        'th'      => ['คำทายของคุณรออยู่', 'สร้างบัญชีก่อน 1 มกราคม แล้วเริ่มต้นด้วย {n} คะแนน'],
        'id'      => ['Tebakanmu menunggu', 'Buat akunmu sebelum 1 Januari dan mulai dengan {n} poin.'],
        'hi'      => ['आपका अनुमान इंतज़ार कर रहा है', '1 जनवरी से पहले अपना अकाउंट बनाइए और {n} पॉइंट्स से शुरुआत कीजिए।'],
        'ru'      => ['Твой прогноз ждёт', 'Создай аккаунт до 1 января и начни с {n} очков.'],
        'ar'      => ['تخمينك بانتظارك', 'أنشئ حسابك قبل 1 يناير وابدأ بـ {n} نقاط.'],
    ];

    public static function open(?int $now = null): bool
    {
        return ($now ?? time()) < (int) strtotime(self::CLOSES_AT);
    }

    /** The app language for a token's locale ('pt-BR', 'zh-Hant-TW', null...), 'en' when unknown. */
    public static function lang(?string $locale): string
    {
        $l = strtolower(str_replace('_', '-', trim((string) $locale)));
        if ($l === '') return 'en';
        if (isset(self::TEXT[$l])) return $l;
        if (str_starts_with($l, 'zh')) return (str_contains($l, 'hant') || preg_match('/-(tw|hk|mo)$/', $l)) ? 'zh-hant' : 'zh-hans';
        if (str_starts_with($l, 'pt')) return str_ends_with($l, '-pt') ? 'pt-pt' : 'pt-br';
        if (str_starts_with($l, 'tl')) return 'fil';
        $base = explode('-', $l)[0];
        return isset(self::TEXT[$base]) ? $base : 'en';
    }

    /** @return array{0:string,1:string} [title, body] */
    public static function text(string $lang): array
    {
        [$title, $body] = self::TEXT[$lang] ?? self::TEXT['en'];
        return [$title, str_replace('{n}', (string) self::POINTS, $body)];
    }

    /** Guest devices this push may reach now: no account on the device, not pushed yet. @return list<array{token:string,guest_id:string,locale:?string}> */
    public static function recipients(): array
    {
        $rows = Database::pdo()->query("
            SELECT DISTINCT ON (t.token) t.token, t.guest_id, t.locale
            FROM mobile_push_tokens t
            WHERE t.user_id IS NULL AND t.guest_id IS NOT NULL
              AND t.token LIKE 'ExponentPushToken[%'
              AND NOT EXISTS (SELECT 1 FROM user_guest_links l WHERE l.guest_id = t.guest_id)
              AND NOT EXISTS (SELECT 1 FROM mobile_push_tokens u WHERE u.token = t.token AND u.user_id IS NOT NULL)
              AND NOT EXISTS (SELECT 1 FROM push_once p WHERE p.event_key = '" . self::EVENT . "' AND p.recipient_key = 'g:' || t.guest_id)
            ORDER BY t.token, t.last_used_at DESC NULLS LAST
        ")->fetchAll(\PDO::FETCH_ASSOC);
        return $rows ?: [];
    }

    /** Guests already pushed (all time), for the Admin line. */
    public static function sentCount(): int
    {
        $st = Database::pdo()->prepare('SELECT count(*) FROM push_once WHERE event_key = ?');
        $st->execute([self::EVENT]);
        return (int) $st->fetchColumn();
    }

    /** Send it now. Returns [broadcastId, devices queued]. */
    public static function send(string $admin, ?string $ip): array
    {
        if (!self::open()) return [0, 0];
        $rows = self::recipients();
        if ($rows === []) return [0, 0];

        $byGuest = [];
        foreach ($rows as $r) $byGuest['g:' . $r['guest_id']][] = $r;
        $claimed = PushOnce::claim(self::EVENT, array_keys($byGuest));
        if ($claimed === []) return [0, 0];

        $byLang = [];
        foreach ($claimed as $key) {
            foreach ($byGuest[$key] as $r) $byLang[self::lang($r['locale'])][] = $r['token'];
        }
        [$title, $body] = self::text('en');
        $id = PushBroadcastService::recordBroadcast($admin, $ip, $title, $body, 'all_installs',
            ['kind' => 'guest_signup', 'languages' => array_map('count', $byLang)], self::DEEP_LINK, array_sum(array_map('count', $byLang)));

        $sent = 0;
        foreach ($byLang as $lang => $tokens) {
            [$t, $b] = self::text($lang);
            $sent += MobilePushService::sendToTokens($tokens, $t, $b, ['broadcastId' => $id, 'deepLink' => self::DEEP_LINK], 'guest_signup_reminder');
        }
        Database::pdo()->prepare("UPDATE push_broadcasts SET delivered_count = ?, status = 'sent', sent_at = now() WHERE id = ?")
            ->execute([$sent, $id]);
        return [$id, $sent];
    }

    /** The English push to one account's phones (Admin's test user): never claims, never counts. */
    public static function sendTest(string $userId): int
    {
        $st = Database::pdo()->prepare("SELECT token FROM mobile_push_tokens WHERE user_id = ?");
        $st->execute([$userId]);
        [$t, $b] = self::text('en');
        return MobilePushService::sendToTokens($st->fetchAll(\PDO::FETCH_COLUMN), $t, $b, ['deepLink' => self::DEEP_LINK], 'guest_signup_reminder');
    }
}
