<?php

declare(strict_types=1);

/**
 * Sign in or sign up with a 6-digit code sent by email (2026-12-12, owner: "Your account in 10 seconds", the app's
 * sign-up sheet). No password. The same code signs in an existing account, never an "account exists" dead end.
 *
 * A code: 6 digits, valid 15 minutes, 5 tries, one use; only the email's newest code counts; a new one at most every
 * 25 seconds (the app offers "Resend" after 30). Stored as an HMAC with a per-code random salt, never in clear.
 * Codes older than a day are deleted when a new one is sent.
 */
final class EmailCode
{
    public const TTL = 900;
    public const MAX_TRIES = 5;
    public const RESEND_GAP = 25;

    /** 6 digits, leading zeros kept. */
    public static function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** The code as typed or pasted ("123 456", "Code: 123456") → its 6 digits, else null. Pure. */
    public static function cleanCode(string $typed): ?string
    {
        $d = preg_replace('/\D+/', '', $typed) ?? '';
        return strlen($d) === 6 ? $d : null;
    }

    public static function hash(string $code, string $salt): string
    {
        return hash_hmac('sha256', $code, $salt);
    }

    /**
     * Makes and stores a code for this email. ['code' => …] or ['error' => 'too_soon', 'retryIn' => s].
     * The caller sends it (send()).
     */
    public static function issue(string $email): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT EXTRACT(EPOCH FROM (now() - created_at))::int FROM auth_codes WHERE email = ? ORDER BY created_at DESC LIMIT 1");
        $st->execute([$email]);
        $age = $st->fetchColumn();
        if ($age !== false && (int) $age < self::RESEND_GAP) {
            return ['error' => 'too_soon', 'retryIn' => self::RESEND_GAP - (int) $age];
        }
        $pdo->exec("DELETE FROM auth_codes WHERE created_at < now() - interval '1 day'");
        $code = self::newCode();
        $salt = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO auth_codes (email, code_hash, salt, expires_at) VALUES (?, ?, ?, now() + make_interval(secs => ?))")
            ->execute([$email, self::hash($code, $salt), $salt, self::TTL]);
        return ['code' => $code];
    }

    /**
     * Checks a code against the email's newest one and uses it up on success.
     * true, or 'expired' (none, used, too old) | 'too_many' | 'wrong'.
     */
    public static function check(string $email, string $code): bool|string
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, code_hash, salt, attempts, used_at IS NOT NULL AS used, expires_at < now() AS old
                             FROM auth_codes WHERE email = ? ORDER BY created_at DESC LIMIT 1");
        $st->execute([$email]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['used'] || $row['old']) return 'expired';
        if ((int) $row['attempts'] >= self::MAX_TRIES) return 'too_many';
        if (!hash_equals((string) $row['code_hash'], self::hash($code, (string) $row['salt']))) {
            $pdo->prepare("UPDATE auth_codes SET attempts = attempts + 1 WHERE id = ?")->execute([$row['id']]);
            return (int) $row['attempts'] + 1 >= self::MAX_TRIES ? 'too_many' : 'wrong';
        }
        // One use, even with two requests at once.
        $u = $pdo->prepare("UPDATE auth_codes SET used_at = now() WHERE id = ? AND used_at IS NULL");
        $u->execute([$row['id']]);
        return $u->rowCount() === 1 ? true : 'expired';
    }

    /** The email: the code in the subject line, from "Hilads". False when Resend didn't take it. */
    public static function send(string $email, string $code, string $locale): bool
    {
        $s = self::STRINGS[$locale] ?? self::STRINGS['en'];
        $subject = str_replace('{{code}}', $code, $s['subject']);
        $big = '<p style="font-size:34px;font-weight:800;letter-spacing:6px;margin:18px 0;color:#2B1A12">' . $code . '</p>';
        $html = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#2B1A12;max-width:440px;margin:0 auto;padding:24px">'
              . '<p style="font-weight:800;font-size:20px;color:#E86520;margin:0 0 12px">Hilads</p>'
              . '<p style="font-size:16px;margin:0">' . htmlspecialchars($s['line']) . '</p>' . $big
              . '<p style="font-size:14px;color:#6B5A50;margin:0">' . htmlspecialchars($s['expires']) . '</p>'
              . '<p style="font-size:13px;color:#6B5A50;margin:16px 0 0">' . htmlspecialchars($s['ignore']) . '</p></div>';
        $text = "{$s['line']}\n\n{$code}\n\n{$s['expires']}\n\n{$s['ignore']}";
        return AuthService::sendEmail($email, $subject, $html, $text);
    }

    /**
     * The guest's app "I'm in" rows (push only) become the account's (2026-12-12): an account sees "You're in", not the
     * button again. Email-free, as the guest agreed to a notification only. The guest rows go, so nobody is told twice.
     */
    public static function moveGuestInterest(string $userId, ?string $guestId): int
    {
        if ($guestId === null || $guestId === '') return 0;
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, season_id, country, platform, utm, surface FROM contest_interest_guest
                             WHERE guest_id = ? AND email IS NULL AND notified_at IS NULL");
        $st->execute([$guestId]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            ContestNotify::register((int) $r['season_id'], $userId, false,
                ['country' => $r['country'], 'platform' => $r['platform'], 'utm' => $r['utm'], 'surface' => $r['surface']]);
            $pdo->prepare("DELETE FROM contest_interest_guest WHERE id = ?")->execute([$r['id']]);
            $n++;
        }
        return $n;
    }

    public const STRINGS = [
        'en' => ['subject' => '{{code}} is your Hilads code', 'line' => 'Your code to sign in to Hilads:', 'expires' => 'It works for 15 minutes.', 'ignore' => "Didn't ask for it? Ignore this email."],
        'fr' => ['subject' => '{{code}} est ton code Hilads', 'line' => 'Ton code pour te connecter à Hilads :', 'expires' => 'Il marche pendant 15 minutes.', 'ignore' => "Tu ne l'as pas demandé ? Ignore cet email."],
        'de' => ['subject' => '{{code}} ist dein Hilads-Code', 'line' => 'Dein Code für die Anmeldung bei Hilads:', 'expires' => 'Er gilt 15 Minuten.', 'ignore' => 'Nicht angefordert? Ignorier diese E-Mail.'],
        'es' => ['subject' => '{{code}} es tu código de Hilads', 'line' => 'Tu código para entrar en Hilads:', 'expires' => 'Vale durante 15 minutos.', 'ignore' => '¿No lo pediste? Ignora este email.'],
        'it' => ['subject' => '{{code}} è il tuo codice Hilads', 'line' => 'Il tuo codice per accedere a Hilads:', 'expires' => 'Vale per 15 minuti.', 'ignore' => "Non l'hai chiesto? Ignora questa email."],
        'pt-br' => ['subject' => '{{code}} é seu código do Hilads', 'line' => 'Seu código para entrar no Hilads:', 'expires' => 'Ele vale por 15 minutos.', 'ignore' => 'Não pediu? Ignore este email.'],
        'pt-pt' => ['subject' => '{{code}} é o teu código Hilads', 'line' => 'O teu código para entrares no Hilads:', 'expires' => 'É válido durante 15 minutos.', 'ignore' => 'Não pediste? Ignora este email.'],
        'nl' => ['subject' => '{{code}} is je Hilads-code', 'line' => 'Je code om in te loggen bij Hilads:', 'expires' => 'Hij werkt 15 minuten.', 'ignore' => 'Niet aangevraagd? Negeer deze e-mail.'],
        'ru' => ['subject' => '{{code}} — твой код Hilads', 'line' => 'Твой код для входа в Hilads:', 'expires' => 'Он действует 15 минут.', 'ignore' => 'Не запрашивал? Просто проигнорируй это письмо.'],
        'ar' => ['subject' => '{{code}} هو رمزك في Hilads', 'line' => 'رمزك لتسجيل الدخول إلى Hilads:', 'expires' => 'صالح لمدة 15 دقيقة.', 'ignore' => 'لم تطلبه؟ تجاهل هذا البريد.'],
        'hi' => ['subject' => '{{code}} तुम्हारा Hilads कोड है', 'line' => 'Hilads में साइन इन करने के लिए तुम्हारा कोड:', 'expires' => 'यह 15 मिनट तक काम करेगा।', 'ignore' => 'तुमने नहीं माँगा? इस ईमेल को अनदेखा करो।'],
        'id' => ['subject' => '{{code}} adalah kode Hilads-mu', 'line' => 'Kode untuk masuk ke Hilads:', 'expires' => 'Berlaku 15 menit.', 'ignore' => 'Tidak memintanya? Abaikan email ini.'],
        'fil' => ['subject' => '{{code}} ang iyong Hilads code', 'line' => 'Ang code mo para mag-sign in sa Hilads:', 'expires' => 'Gumagana ito nang 15 minuto.', 'ignore' => 'Hindi mo ito hiningi? Huwag pansinin ang email na ito.'],
        'th' => ['subject' => '{{code}} คือรหัส Hilads ของคุณ', 'line' => 'รหัสสำหรับเข้าสู่ระบบ Hilads:', 'expires' => 'ใช้ได้ 15 นาที', 'ignore' => 'ไม่ได้ขอรหัสนี้? ไม่ต้องสนใจอีเมลนี้'],
        'vi' => ['subject' => '{{code}} là mã Hilads của bạn', 'line' => 'Mã để đăng nhập Hilads:', 'expires' => 'Mã có hiệu lực trong 15 phút.', 'ignore' => 'Bạn không yêu cầu? Hãy bỏ qua email này.'],
        'ja' => ['subject' => 'Hilads のコード: {{code}}', 'line' => 'Hilads にサインインするためのコード:', 'expires' => '15分間有効です。', 'ignore' => '心当たりがない場合は、このメールを無視してください。'],
        'ko' => ['subject' => 'Hilads 코드: {{code}}', 'line' => 'Hilads 로그인 코드:', 'expires' => '15분 동안 유효해요.', 'ignore' => '요청하지 않았다면 이 이메일을 무시하세요.'],
        'zh-hans' => ['subject' => '你的 Hilads 验证码：{{code}}', 'line' => '登录 Hilads 的验证码：', 'expires' => '15 分钟内有效。', 'ignore' => '不是你请求的？请忽略这封邮件。'],
        'zh-hant' => ['subject' => '你的 Hilads 驗證碼：{{code}}', 'line' => '登入 Hilads 的驗證碼：', 'expires' => '15 分鐘內有效。', 'ignore' => '不是你要求的？請忽略這封郵件。'],
    ];
}
