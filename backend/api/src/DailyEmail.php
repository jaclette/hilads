<?php

declare(strict_types=1);

/**
 * "Email me tomorrow's challenge" (web landing, 2026-12-05).
 *
 * A visitor who isn't ready to play leaves an email: an account is created with that email only (no password,
 * EmailAuth::emailOnlySignup), opted in, and sent ONE email: confirm the address (double opt-in, the existing
 * email_verification_tokens link). Only a confirmed address gets the daily email: a typed address that isn't
 * the visitor's never receives more than that one message.
 *
 * The daily email goes out after each drop (DailyDrop::tick → sendDue): today's challenge in the account's
 * language and a "Play" link. Every email carries a one-click unsubscribe (users.daily_email_token, also in
 * the List-Unsubscribe headers). Sent through Resend's batch endpoint, at most BATCH per tick; the rest go at
 * the next ticks (daily_email_sends records who got which date, so nobody gets a date twice).
 */
final class DailyEmail
{
    public const BATCH = 100;

    /** Opt in an account (the email-only sign-up, or later from a setting). Gives it an unsubscribe token. */
    public static function optIn(string $userId, string $locale): void
    {
        Database::pdo()->prepare("
            UPDATE users SET daily_email_opt_in_at = coalesce(daily_email_opt_in_at, now()), daily_email_off_at = NULL,
                             daily_email_locale = ?, daily_email_token = coalesce(daily_email_token, ?)
            WHERE id = ?
        ")->execute([DailyI18n::normalize($locale), bin2hex(random_bytes(32)), $userId]);
    }

    /** One-click unsubscribe. True when the token matched an account (already off counts). */
    public static function unsubscribe(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return false;
        }
        $st = Database::pdo()->prepare("UPDATE users SET daily_email_off_at = coalesce(daily_email_off_at, now()) WHERE daily_email_token = ? RETURNING id");
        $st->execute([$token]);
        return $st->fetchColumn() !== false;
    }

    /** The one email a new sign-up gets: confirm the address, then the daily email starts. */
    public static function sendWelcome(array $user): bool
    {
        if (empty($user['email'])) {
            return false;
        }
        $locale = DailyI18n::normalize($user['daily_email_locale'] ?? 'en');
        $s      = self::strings($locale);
        $url    = EmailVerification::newLink($user);
        $h      = static fn(string $x): string => htmlspecialchars($x);
        $html   = self::layout($locale, $h($s['welcome_subject']),
            '<p style="margin:0 0 24px">' . $h($s['welcome_body']) . '</p>' . self::button($url, $s['welcome_cta']),
            null, $s);
        $text   = $s['welcome_subject'] . "\n\n" . $s['welcome_body'] . "\n\n" . $url;
        return AuthService::sendEmail((string) $user['email'], $s['welcome_subject'], $html, $text);
    }

    /**
     * Send today's email to every confirmed, opted-in account that hasn't had it, at most BATCH per call.
     * Runs only once today's challenge is published. Never throws.
     */
    public static function sendDue(?DateTimeImmutable $now = null): array
    {
        $now  = $now ?? new DateTimeImmutable('now');
        $date = DailyClock::currentDate($now);
        try {
            $challenge = DailyChallengeRepository::findPublishedByDate($date);
            if ($challenge === null) {
                return ['status' => 'no_challenge'];
            }
            $st = Database::pdo()->prepare("
                SELECT u.id, u.email, u.daily_email_locale, u.daily_email_token
                FROM users u
                WHERE u.daily_email_opt_in_at IS NOT NULL AND u.daily_email_off_at IS NULL
                  AND u.email_verified_at IS NOT NULL AND u.email_bounced_at IS NULL AND u.deleted_at IS NULL AND u.email IS NOT NULL
                  AND NOT coalesce(u.is_review, false)
                  AND NOT EXISTS (SELECT 1 FROM daily_email_sends s WHERE s.challenge_date = ? AND s.user_id = u.id)
                ORDER BY u.id
                LIMIT " . self::BATCH);
            $st->execute([$date]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                return ['status' => 'done', 'sent' => 0];
            }
            $emails = [];
            foreach ($rows as $r) {
                $emails[] = self::dailyMessage($r, $challenge, $now);
            }
            if (!AuthService::sendEmailBatch($emails)) {
                return ['status' => 'error', 'sent' => 0];
            }
            $ins = Database::pdo()->prepare("INSERT INTO daily_email_sends (challenge_date, user_id) VALUES (?, ?) ON CONFLICT DO NOTHING");
            foreach ($rows as $r) {
                $ins->execute([$date, $r['id']]);
            }
            return ['status' => 'sent', 'sent' => count($rows)];
        } catch (\Throwable $e) {
            error_log('[daily-email] send failed: ' . $e->getMessage());
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    /** One account's daily email (Resend's message shape). Pure apart from the URLs' env. */
    public static function dailyMessage(array $row, array $challenge, DateTimeImmutable $now): array
    {
        $locale = DailyI18n::normalize($row['daily_email_locale'] ?? 'en');
        $s      = self::strings($locale);
        $c      = DailyChallengeRepository::formatChallenge($challenge, $now, $locale);
        $title  = (string) ($c['text'] ?? '');
        $base   = rtrim(getenv('APP_URL') ?: 'https://hilads.live', '/');
        $play   = $base . '/?utm_source=email&utm_medium=daily&utm_campaign=daily_challenge';
        $unsub  = self::unsubscribeUrl((string) $row['daily_email_token']);
        $h      = static fn(string $x): string => htmlspecialchars($x);
        $html   = self::layout($locale, $h($s['daily_intro']),
            '<p style="font-size:24px;line-height:1.3;font-weight:800;margin:0 0 28px;color:#2B1A12">' . $h($title) . '</p>'
            . self::button($play, $s['daily_cta']),
            $unsub, $s);
        $text = $s['daily_intro'] . "\n\n" . $title . "\n\n" . $s['daily_cta'] . ': ' . $play
              . "\n\n" . $s['footer'] . "\n" . $s['unsubscribe'] . ': ' . $unsub;
        return [
            'from'    => 'Hilads <no-reply@hilads.live>',
            'to'      => [(string) $row['email']],
            'subject' => $title,
            'html'    => $html,
            'text'    => $text,
            'headers' => [
                'List-Unsubscribe'      => '<' . $unsub . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ];
    }

    public static function unsubscribeUrl(string $token): string
    {
        $api = rtrim(getenv('API_PUBLIC_URL') ?: 'https://api.hilads.live', '/');
        return $api . '/api/v1/email/unsubscribe?t=' . $token;
    }

    private static function button(string $url, string $label): string
    {
        return '<p style="margin:0 0 28px"><a href="' . htmlspecialchars($url) . '" style="background:#E86520;color:#fff;text-decoration:none;'
             . 'padding:15px 28px;border-radius:999px;font-weight:700;font-size:17px;display:inline-block">' . htmlspecialchars($label) . '</a></p>';
    }

    private static function layout(string $locale, string $heading, string $body, ?string $unsub, array $s): string
    {
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        return '<!DOCTYPE html><html lang="' . htmlspecialchars($locale) . '" dir="' . $dir . '"><body style="margin:0;padding:32px 20px;background:#FCF3EC;'
             . 'font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#2B1A12">'
             . '<div style="max-width:480px;margin:0 auto">'
             . '<p style="font-weight:800;font-size:20px;color:#E86520;margin:0 0 24px">Hilads</p>'
             . '<p style="font-size:15px;color:#7C2D12;margin:0 0 10px">' . $heading . '</p>'
             . $body
             . '<p style="font-size:13px;color:#6F5B50;margin:0">' . htmlspecialchars($s['footer'])
             . ($unsub !== null ? ' <a href="' . htmlspecialchars($unsub) . '" style="color:#6F5B50">' . htmlspecialchars($s['unsubscribe']) . '</a>' : '')
             . '</p></div></body></html>';
    }

    /** The email's words in $locale (English for anything missing). */
    public static function strings(string $locale): array
    {
        return (self::STRINGS[$locale] ?? []) + self::STRINGS['en'];
    }

    private const STRINGS = [
        'en' => [
            'welcome_subject' => "Confirm your email to get tomorrow's challenge",
            'welcome_body'    => "Tap the button to confirm. Then every day you get the new photo challenge, the same one in every city.",
            'welcome_cta'     => 'Confirm my email',
            'daily_intro'     => "Today's challenge is live in every city",
            'daily_cta'       => "Play today's challenge",
            'footer'          => 'You get this email because you asked for the daily challenge on hilads.live.',
            'unsubscribe'     => 'Unsubscribe',
            'unsubscribed'    => "Done. You won't get the daily challenge email any more.",
        ],
        'fr' => [
            'welcome_subject' => 'Confirme ton email pour recevoir le défi de demain',
            'welcome_body'    => 'Touche le bouton pour confirmer. Ensuite, chaque jour, tu reçois le nouveau défi photo, le même dans toutes les villes.',
            'welcome_cta'     => 'Confirmer mon email',
            'daily_intro'     => 'Le défi du jour est ouvert dans toutes les villes',
            'daily_cta'       => 'Jouer au défi du jour',
            'footer'          => 'Tu reçois cet email parce que tu as demandé le défi du jour sur hilads.live.',
            'unsubscribe'     => 'Se désabonner',
            'unsubscribed'    => "C'est fait. Tu ne recevras plus l'email du défi du jour.",
        ],
        'vi' => [
            'welcome_subject' => 'Xác nhận email để nhận thử thách ngày mai',
            'welcome_body'    => 'Chạm vào nút để xác nhận. Sau đó mỗi ngày bạn sẽ nhận thử thách ảnh mới, giống nhau ở mọi thành phố.',
            'welcome_cta'     => 'Xác nhận email',
            'daily_intro'     => 'Thử thách hôm nay đã mở ở mọi thành phố',
            'daily_cta'       => 'Chơi thử thách hôm nay',
            'footer'          => 'Bạn nhận email này vì đã đăng ký thử thách mỗi ngày trên hilads.live.',
            'unsubscribe'     => 'Hủy đăng ký',
            'unsubscribed'    => 'Xong. Bạn sẽ không nhận email thử thách mỗi ngày nữa.',
        ],
        'es' => [
            'welcome_subject' => 'Confirma tu email para recibir el reto de mañana',
            'welcome_body'    => 'Toca el botón para confirmar. Luego, cada día, recibirás el nuevo reto de fotos, el mismo en todas las ciudades.',
            'welcome_cta'     => 'Confirmar mi email',
            'daily_intro'     => 'El reto de hoy ya está abierto en todas las ciudades',
            'daily_cta'       => 'Jugar el reto de hoy',
            'footer'          => 'Recibes este email porque pediste el reto diario en hilads.live.',
            'unsubscribe'     => 'Darse de baja',
            'unsubscribed'    => 'Listo. Ya no recibirás el email del reto diario.',
        ],
        'it' => [
            'welcome_subject' => "Conferma la tua email per ricevere la sfida di domani",
            'welcome_body'    => 'Tocca il pulsante per confermare. Poi ogni giorno ricevi la nuova sfida fotografica, la stessa in ogni città.',
            'welcome_cta'     => 'Conferma la mia email',
            'daily_intro'     => 'La sfida di oggi è aperta in ogni città',
            'daily_cta'       => 'Gioca la sfida di oggi',
            'footer'          => 'Ricevi questa email perché hai chiesto la sfida del giorno su hilads.live.',
            'unsubscribe'     => 'Annulla iscrizione',
            'unsubscribed'    => "Fatto. Non riceverai più l'email della sfida del giorno.",
        ],
        'pt-br' => [
            'welcome_subject' => 'Confirme seu email para receber o desafio de amanhã',
            'welcome_body'    => 'Toque no botão para confirmar. Depois, todo dia você recebe o novo desafio de fotos, o mesmo em todas as cidades.',
            'welcome_cta'     => 'Confirmar meu email',
            'daily_intro'     => 'O desafio de hoje já está aberto em todas as cidades',
            'daily_cta'       => 'Jogar o desafio de hoje',
            'footer'          => 'Você recebe este email porque pediu o desafio diário no hilads.live.',
            'unsubscribe'     => 'Cancelar inscrição',
            'unsubscribed'    => 'Pronto. Você não vai mais receber o email do desafio diário.',
        ],
        'pt-pt' => [
            'welcome_subject' => 'Confirma o teu email para receber o desafio de amanhã',
            'welcome_body'    => 'Toca no botão para confirmar. Depois, todos os dias recebes o novo desafio de fotos, o mesmo em todas as cidades.',
            'welcome_cta'     => 'Confirmar o meu email',
            'daily_intro'     => 'O desafio de hoje já está aberto em todas as cidades',
            'daily_cta'       => 'Jogar o desafio de hoje',
            'footer'          => 'Recebes este email porque pediste o desafio diário em hilads.live.',
            'unsubscribe'     => 'Cancelar subscrição',
            'unsubscribed'    => 'Pronto. Deixas de receber o email do desafio diário.',
        ],
        'de' => [
            'welcome_subject' => 'Bestätige deine E-Mail für die Challenge von morgen',
            'welcome_body'    => 'Tippe auf den Button, um zu bestätigen. Danach bekommst du jeden Tag die neue Foto-Challenge, in jeder Stadt dieselbe.',
            'welcome_cta'     => 'E-Mail bestätigen',
            'daily_intro'     => 'Die Challenge von heute läuft in jeder Stadt',
            'daily_cta'       => 'Die Challenge von heute spielen',
            'footer'          => 'Du bekommst diese E-Mail, weil du die tägliche Challenge auf hilads.live angefordert hast.',
            'unsubscribe'     => 'Abmelden',
            'unsubscribed'    => 'Erledigt. Du bekommst die E-Mail zur täglichen Challenge nicht mehr.',
        ],
        'nl' => [
            'welcome_subject' => 'Bevestig je e-mail voor de challenge van morgen',
            'welcome_body'    => 'Tik op de knop om te bevestigen. Daarna krijg je elke dag de nieuwe fotochallenge, in elke stad dezelfde.',
            'welcome_cta'     => 'Mijn e-mail bevestigen',
            'daily_intro'     => 'De challenge van vandaag staat open in elke stad',
            'daily_cta'       => 'Speel de challenge van vandaag',
            'footer'          => 'Je krijgt deze e-mail omdat je de dagelijkse challenge hebt aangevraagd op hilads.live.',
            'unsubscribe'     => 'Afmelden',
            'unsubscribed'    => 'Klaar. Je krijgt de e-mail met de dagelijkse challenge niet meer.',
        ],
        'zh-hans' => [
            'welcome_subject' => '确认你的邮箱，收到明天的挑战',
            'welcome_body'    => '点击按钮确认。之后每天你都会收到新的拍照挑战，每座城市都一样。',
            'welcome_cta'     => '确认我的邮箱',
            'daily_intro'     => '今天的挑战已在每座城市开启',
            'daily_cta'       => '参加今天的挑战',
            'footer'          => '你收到这封邮件，是因为你在 hilads.live 订阅了每日挑战。',
            'unsubscribe'     => '退订',
            'unsubscribed'    => '已完成。你不会再收到每日挑战邮件。',
        ],
        'zh-hant' => [
            'welcome_subject' => '確認你的電郵，收到明天的挑戰',
            'welcome_body'    => '點擊按鈕確認。之後每天你都會收到新的拍照挑戰，每座城市都一樣。',
            'welcome_cta'     => '確認我的電郵',
            'daily_intro'     => '今天的挑戰已在每座城市開啟',
            'daily_cta'       => '參加今天的挑戰',
            'footer'          => '你收到這封電郵，是因為你在 hilads.live 訂閱了每日挑戰。',
            'unsubscribe'     => '取消訂閱',
            'unsubscribed'    => '已完成。你不會再收到每日挑戰電郵。',
        ],
        'ja' => [
            'welcome_subject' => 'メールアドレスを確認して、明日のチャレンジを受け取ろう',
            'welcome_body'    => 'ボタンをタップして確認してください。その後は毎日、新しい写真チャレンジが届きます。どの街でも同じお題です。',
            'welcome_cta'     => 'メールアドレスを確認',
            'daily_intro'     => '今日のチャレンジがすべての街で始まりました',
            'daily_cta'       => '今日のチャレンジに参加',
            'footer'          => 'hilads.live でデイリーチャレンジを登録したため、このメールをお送りしています。',
            'unsubscribe'     => '配信停止',
            'unsubscribed'    => '完了しました。デイリーチャレンジのメールは今後届きません。',
        ],
        'ko' => [
            'welcome_subject' => '이메일을 확인하고 내일의 챌린지를 받아보세요',
            'welcome_body'    => '버튼을 눌러 확인하세요. 그러면 매일 새로운 사진 챌린지를 받게 됩니다. 모든 도시에서 같은 챌린지예요.',
            'welcome_cta'     => '이메일 확인',
            'daily_intro'     => '오늘의 챌린지가 모든 도시에서 시작됐어요',
            'daily_cta'       => '오늘의 챌린지 참여하기',
            'footer'          => 'hilads.live에서 데일리 챌린지를 신청하셔서 이 이메일을 받으셨어요.',
            'unsubscribe'     => '수신 거부',
            'unsubscribed'    => '완료됐어요. 더 이상 데일리 챌린지 이메일을 받지 않아요.',
        ],
        'fil' => [
            'welcome_subject' => 'I-confirm ang email mo para makuha ang challenge bukas',
            'welcome_body'    => 'I-tap ang button para mag-confirm. Pagkatapos, araw-araw mong makukuha ang bagong photo challenge, pareho sa bawat lungsod.',
            'welcome_cta'     => 'I-confirm ang email ko',
            'daily_intro'     => 'Bukas na ang challenge ngayon sa bawat lungsod',
            'daily_cta'       => 'Laruin ang challenge ngayon',
            'footer'          => 'Natanggap mo ang email na ito dahil humingi ka ng daily challenge sa hilads.live.',
            'unsubscribe'     => 'Mag-unsubscribe',
            'unsubscribed'    => 'Tapos na. Hindi mo na matatanggap ang daily challenge email.',
        ],
        'th' => [
            'welcome_subject' => 'ยืนยันอีเมลเพื่อรับชาเลนจ์ของพรุ่งนี้',
            'welcome_body'    => 'แตะปุ่มเพื่อยืนยัน จากนั้นทุกวันคุณจะได้รับชาเลนจ์ถ่ายรูปใหม่ เหมือนกันทุกเมือง',
            'welcome_cta'     => 'ยืนยันอีเมลของฉัน',
            'daily_intro'     => 'ชาเลนจ์วันนี้เปิดแล้วในทุกเมือง',
            'daily_cta'       => 'เล่นชาเลนจ์วันนี้',
            'footer'          => 'คุณได้รับอีเมลนี้เพราะคุณขอรับชาเลนจ์รายวันบน hilads.live',
            'unsubscribe'     => 'ยกเลิกการรับอีเมล',
            'unsubscribed'    => 'เรียบร้อย คุณจะไม่ได้รับอีเมลชาเลนจ์รายวันอีก',
        ],
        'id' => [
            'welcome_subject' => 'Konfirmasi emailmu untuk dapat tantangan besok',
            'welcome_body'    => 'Ketuk tombol untuk konfirmasi. Setelah itu, setiap hari kamu dapat tantangan foto baru, sama di setiap kota.',
            'welcome_cta'     => 'Konfirmasi emailku',
            'daily_intro'     => 'Tantangan hari ini sudah dibuka di setiap kota',
            'daily_cta'       => 'Main tantangan hari ini',
            'footer'          => 'Kamu menerima email ini karena meminta tantangan harian di hilads.live.',
            'unsubscribe'     => 'Berhenti berlangganan',
            'unsubscribed'    => 'Selesai. Kamu tidak akan menerima email tantangan harian lagi.',
        ],
        'hi' => [
            'welcome_subject' => 'कल का चैलेंज पाने के लिए अपना ईमेल कन्फ़र्म करें',
            'welcome_body'    => 'कन्फ़र्म करने के लिए बटन दबाएँ। फिर हर दिन आपको नया फ़ोटो चैलेंज मिलेगा, हर शहर में एक जैसा।',
            'welcome_cta'     => 'मेरा ईमेल कन्फ़र्म करें',
            'daily_intro'     => 'आज का चैलेंज हर शहर में शुरू हो गया है',
            'daily_cta'       => 'आज का चैलेंज खेलें',
            'footer'          => 'आपको यह ईमेल इसलिए मिला क्योंकि आपने hilads.live पर डेली चैलेंज माँगा था।',
            'unsubscribe'     => 'सदस्यता छोड़ें',
            'unsubscribed'    => 'हो गया। अब आपको डेली चैलेंज ईमेल नहीं मिलेगा।',
        ],
        'ru' => [
            'welcome_subject' => 'Подтвердите email, чтобы получить завтрашний челлендж',
            'welcome_body'    => 'Нажмите кнопку, чтобы подтвердить. Потом каждый день вы будете получать новый фото-челлендж, один и тот же во всех городах.',
            'welcome_cta'     => 'Подтвердить email',
            'daily_intro'     => 'Сегодняшний челлендж уже открыт во всех городах',
            'daily_cta'       => 'Сыграть в челлендж дня',
            'footer'          => 'Вы получили это письмо, потому что подписались на челлендж дня на hilads.live.',
            'unsubscribe'     => 'Отписаться',
            'unsubscribed'    => 'Готово. Письма с челленджем дня больше не придут.',
        ],
        'ar' => [
            'welcome_subject' => 'أكّد بريدك الإلكتروني لتصلك تحدّي الغد',
            'welcome_body'    => 'اضغط على الزر للتأكيد. بعدها يصلك كل يوم تحدّي الصور الجديد، نفسه في كل المدن.',
            'welcome_cta'     => 'تأكيد بريدي',
            'daily_intro'     => 'تحدّي اليوم مفتوح الآن في كل المدن',
            'daily_cta'       => 'العب تحدّي اليوم',
            'footer'          => 'وصلك هذا البريد لأنك طلبت التحدّي اليومي على hilads.live.',
            'unsubscribe'     => 'إلغاء الاشتراك',
            'unsubscribed'    => 'تم. لن يصلك بريد التحدّي اليومي بعد الآن.',
        ],
    ];
}
