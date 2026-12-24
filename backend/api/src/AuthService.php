<?php

declare(strict_types=1);

class AuthService
{
    /** Request-level cache - avoids a duplicate DB query when currentUser() is called
     *  more than once within the same request (e.g. join handler + analytics block). */
    private static bool  $resolved = false;
    private static ?array $cached  = null;

    public const ALLOWED_INTERESTS = [
        'drinks', 'party', 'nightlife', 'music', 'live music', 'culture', 'art',
        'food', 'coffee', 'sport', 'fitness', 'hiking', 'beach', 'wellness',
        'travel', 'hangout', 'socializing', 'language exchange', 'dating',
        'networking', 'startup', 'tech', 'gaming',
    ];

    // ── Signup ────────────────────────────────────────────────────────────────

    /** The store review account's sign-in (App Store / Google Play reviewers); its flags are users.is_review. */
    public const REVIEW_EMAIL = 'review@hilads.live';

    public static function signup(
        string $email,
        string $password,
        string $displayName,
        string $username,
        ?string $guestId = null,
        ?string $mode = null,
        bool $eulaAccepted = false
    ): array {
        $email       = strtolower(trim($email));
        $displayName = mb_substr(trim(strip_tags($displayName)), 0, 30);
        $username    = UsernameService::normalize($username);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::json(['error' => 'Invalid email address'], 422);
        }

        if (mb_strlen($password) < 8) {
            Response::json(['error' => 'Password must be at least 8 characters'], 422);
        }

        if (mb_strlen($password) > 72) {
            Response::json(['error' => 'Password must not exceed 72 characters'], 422);
        }

        if ($displayName === '') {
            Response::json(['error' => 'Display name is required'], 422);
        }

        // Username: clients that include the field (current builds) must send a
        // valid, available handle. Clients that DON'T (older/in-flight builds -
        // incl. the live App Store build) send none; auto-generate from the
        // display name so signup is never blocked by client/build skew. Matches
        // the auto-generate migration strategy used for existing users.
        if ($username === '') {
            $username = UsernameService::generateUnique($displayName);
        } else {
            $usernameError = UsernameService::validate($username);
            if ($usernameError !== null) {
                Response::json(['error' => $usernameError], 422);
            }
            if (!UsernameService::isAvailable($username)) {
                Response::json(['error' => 'That username is taken'], 409);
            }
        }

        $allowedModes = ['local', 'exploring'];
        if ($mode !== null && !in_array($mode, $allowedModes, true)) {
            Response::json(['error' => 'Invalid mode'], 422);
        }

        if (UserRepository::findByEmail($email) !== null) {
            Response::json(['error' => 'An account with this email already exists'], 409);
        }

        try {
            $user = UserRepository::create([
                'email'         => $email,
                'password_hash' => password_hash($password, PASSWORD_BCRYPT),
                'username'      => $username,
                'display_name'  => $displayName,
                'guest_id'      => $guestId,
                'mode'          => $mode ?? 'exploring',
            ]);
        } catch (\RuntimeException $e) {
            // DB-level unique index is the race-safe backstop for both fields.
            if ($e->getMessage() === 'email_already_exists') {
                Response::json(['error' => 'An account with this email already exists'], 409);
            }
            if ($e->getMessage() === 'username_taken') {
                Response::json(['error' => 'That username is taken'], 409);
            }
            throw $e;
        }

        // Stamp EULA acceptance time. Required at signup per Apple G1.2 - the
        // /auth/signup route validates the boolean before reaching here.
        if ($eulaAccepted) {
            $user = UserRepository::acceptEula($user['id']);
        }

        $token = self::createDbSession($user['id']);
        $user['_token'] = $token; // exposed in response body for mobile clients

        return $user;
    }

    // ── Login ─────────────────────────────────────────────────────────────────

    public static function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $user  = UserRepository::findByEmail($email);

        if ($user === null || !empty($user['deleted_at']) || empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
            Response::json(['error' => 'Invalid email or password'], 401);
        }

        $token = self::createDbSession($user['id']);
        $user['_token'] = $token; // exposed in response body for mobile clients

        return $user;
    }

    // ── Session helpers ───────────────────────────────────────────────────────

    /**
     * Create a 30-day DB-backed session token and set it as an HttpOnly cookie.
     * Replaces PHP file sessions, which are lost on every container restart/deploy.
     */
    /**
     * What user_sessions.id holds for a token (security audit M5): its SHA-256, never the token itself, so a copy of the
     * database signs nobody in. The ids looked up for a presented token: its hash, plus the raw token only until
     * migrate.php hashed the older rows (the marker app_settings.session_tokens_hashed; checked a minute per server),
     * so nobody is signed out between the deploy and the migration.
     */
    public static function sessionKeys(string $token): array
    {
        $keys = [hash('sha256', $token)];
        $hashed = class_exists('Cache') ? Cache::remember('session_tokens_hashed_v1', 60, static function (): array {
            $st = Database::pdo()->prepare("SELECT 1 FROM app_settings WHERE key = 'session_tokens_hashed'");
            $st->execute();
            return ['done' => $st->fetchColumn() !== false];
        }) : null;
        if (!($hashed['done'] ?? false)) {
            $keys[] = $token;
        }
        return [$keys[0], $keys[1] ?? $keys[0]];
    }

    public static function createDbSession(string $userId): string
    {
        $token = bin2hex(random_bytes(32)); // 64-char hex token
        Database::pdo()->prepare("
            INSERT INTO user_sessions (id, user_id) VALUES (?, ?)
        ")->execute([hash('sha256', $token), $userId]);

        setcookie('hilads_token', $token, [
            'expires'  => time() + 60 * 60 * 24 * 30,
            'path'     => '/',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',   // security audit H6: never sent by another site's request (hilads.live and its api are one site)
        ]);

        return $token;
    }

    /**
     * Delete the current session token from the DB and clear the cookie.
     */
    public static function destroyDbSession(): void
    {
        // The cookie (web) and the Bearer token (the apps): signing out of the app used to leave its session valid.
        foreach (array_unique(array_filter([$_COOKIE['hilads_token'] ?? null, self::bearerToken()])) as $token) {
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
                Database::pdo()->prepare("DELETE FROM user_sessions WHERE id IN (?, ?)")
                    ->execute(self::sessionKeys($token));
            }
        }
        setcookie('hilads_token', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',   // security audit H6: never sent by another site's request (hilads.live and its api are one site)
        ]);
    }

    /**
     * Extract a Bearer token from the request, checking every place Apache /
     * PHP-FPM might expose the Authorization header:
     *   1. HTTP_AUTHORIZATION         - populated by the .htaccess rewrite
     *   2. REDIRECT_HTTP_AUTHORIZATION - same, after an internal rewrite to index.php
     *   3. getallheaders()            - Apache's raw header table (last resort)
     * Returns the 64-hex token or null.
     */
    private static function bearerToken(): ?string
    {
        $auth = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if ($auth === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $key => $value) {
                if (strcasecmp($key, 'Authorization') === 0) {
                    $auth = $value;
                    break;
                }
            }
        }

        if (is_string($auth) && str_starts_with($auth, 'Bearer ')) {
            return substr($auth, 7);
        }
        return null;
    }

    public static function currentUser(): ?array
    {
        // Request-level cache: the token never changes within a single HTTP request,
        // so a second call always returns the same result without a DB round-trip.
        if (self::$resolved) {
            return self::$cached;
        }
        self::$resolved = true;

        // Collect EVERY token the client might have sent - cookie AND bearer -
        // and try each against the session table, returning the first that
        // resolves to a live session.
        //
        // Why both, not cookie-first-else-bearer: on iOS, NSURLSession keeps
        // its own cookie jar and sends a stale `hilads_token` from a previous
        // (logged-out / expired) session. That cookie is a well-formed 64-hex
        // string, so the old "cookie ?? bearer" logic latched onto it, the
        // session lookup failed, and we never tried the valid Bearer token the
        // app also sent → spurious 401 on every authenticated call. Trying both
        // makes a stale cookie harmless as long as a valid Bearer is present.
        $candidates = [];
        $cookieTok = $_COOKIE['hilads_token'] ?? null;
        if (is_string($cookieTok) && preg_match('/^[a-f0-9]{64}$/', $cookieTok)) {
            $candidates[] = $cookieTok;
        }
        $bearerTok = self::bearerToken();
        if (is_string($bearerTok) && preg_match('/^[a-f0-9]{64}$/', $bearerTok)
            && !in_array($bearerTok, $candidates, true)) {
            $candidates[] = $bearerTok;
        }

        if (empty($candidates)) {
            self::$cached = null;
            return null;
        }

        // Single JOIN - resolves session + user + ambassador flag in one round-trip.
        // The EXISTS subquery adds ~0ms cost but eliminates the separate ambassador
        // check query in ownFields(), saving one full DB round-trip per /me call.
        $stmt = Database::pdo()->prepare("
            SELECT u.*,
                   s.expires_at AS _sess_expires,
                   EXISTS(
                       SELECT 1 FROM user_city_roles
                       WHERE user_id = u.id AND role = 'ambassador' LIMIT 1
                   ) AS _is_ambassador
            FROM user_sessions s
            JOIN users u ON u.id = s.user_id
            WHERE s.id IN (?, ?) AND s.expires_at > now() AND u.deleted_at IS NULL
        ");

        foreach ($candidates as $token) {
            $stmt->execute(self::sessionKeys($token));
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row) {
                // Sliding-window refresh. Sessions are a hard 30-day window from
                // login and were NEVER extended, so even a daily-active user got
                // silently logged out a month after signing in (looks like a
                // "mass logout" when a cohort logged in around the same time).
                // Bump the expiry back to 30 days whenever a live session has
                // < 23 days left → ~one write per active user per week, not per
                // request. _sess_expires is filtered out of the API response by
                // ownFields (whitelist), so it never leaks to the client.
                if (isset($row['_sess_expires'])
                    && strtotime((string) $row['_sess_expires']) < time() + 23 * 86400) {
                    Database::pdo()
                        ->prepare("UPDATE user_sessions SET expires_at = now() + INTERVAL '30 days' WHERE id IN (?, ?)")
                        ->execute(self::sessionKeys($token));
                }
                // The account follows the app's language (2026-12-24): the phone's, or the one the player picked in the app.
                // One write, only when it changed. Older apps don't send the header.
                $appLocale = class_exists('DailyI18n') ? DailyI18n::appHeader() : null;
                if ($appLocale !== null && ($row['locale'] ?? null) !== $appLocale) {
                    try {
                        Database::pdo()->prepare("UPDATE users SET locale = ? WHERE id = ?")->execute([$appLocale, $row['id']]);
                        $row['locale'] = $appLocale;
                    } catch (\Throwable $e) {
                        error_log('[auth] locale sync failed: ' . $e->getMessage());
                    }
                }
                self::$cached = $row;
                return self::$cached;
            }
        }

        self::$cached = null;
        return null;
    }

    /** Returns the current user or sends a 401 and exits. */
    /**
     * The signed-in user, or a 401 the app turns into its sign-up prompt:
     * code 'signup_required' and, when given, the action that needs it
     * ('proof', 'vote', 'plan', 'proposal'; V3-04).
     */
    public static function requireAuth(?string $action = null): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Response::json(['error' => 'Authentication required', 'code' => 'signup_required']
                + ($action !== null ? ['action' => $action] : []), 401);
        }

        return $user;
    }

    // ── Password reset ────────────────────────────────────────────────────────

    /**
     * Initiate a password reset for the given email.
     * Always returns a generic message - never reveals whether the email exists.
     */
    public static function forgotPassword(string $email): void
    {
        $email = strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // Return generic success to avoid leaking info
            return;
        }

        $user = UserRepository::findByEmail($email);
        // An email-only account ("Email me tomorrow's challenge", no password yet) sets its first password
        // through this same link. A Google-only account still never gets one.
        if ($user === null || (empty($user['password_hash']) && !empty($user['google_id']))) {
            // User not found or OAuth-only account - silent success
            return;
        }
        // An account created on its address alone (2026-12-17): no email but the code or the link until confirmed, and a
        // reset link would hand it to whoever reads that inbox (the real owner gets a fresh account through the code).
        if (class_exists('EmailClaim') && EmailClaim::isPending($user)) {
            return;
        }

        $pdo = Database::pdo();

        // Invalidate any unused tokens for this user
        $pdo->prepare("
            UPDATE password_reset_tokens
            SET used_at = now()
            WHERE user_id = ? AND used_at IS NULL
        ")->execute([$user['id']]);

        // Generate a cryptographically secure token
        $rawToken  = bin2hex(random_bytes(32)); // 64-char hex
        $tokenHash = hash('sha256', $rawToken);

        $pdo->prepare("
            INSERT INTO password_reset_tokens (user_id, token_hash)
            VALUES (?, ?)
        ")->execute([$user['id'], $tokenHash]);

        $resetUrl = rtrim(getenv('APP_URL') ?: 'https://hilads.live', '/')
                  . '/reset-password?token=' . $rawToken;

        self::sendResetEmail($user['email'], $user['display_name'], $resetUrl, $user['locale'] ?? null);
    }

    /**
     * Reset a user's password using a valid, unexpired, unused token.
     * Returns the user array on success, or calls Response::json with an error.
     */
    public static function resetPassword(string $rawToken, string $password): array
    {
        if (mb_strlen($password) < 8) {
            Response::json(['error' => 'Password must be at least 8 characters'], 422);
        }
        if (mb_strlen($password) > 72) {
            Response::json(['error' => 'Password must not exceed 72 characters'], 422);
        }

        $tokenHash = hash('sha256', $rawToken);
        $pdo       = Database::pdo();

        $stmt = $pdo->prepare("
            SELECT prt.id, prt.user_id, prt.expires_at, prt.used_at
            FROM password_reset_tokens prt
            WHERE prt.token_hash = ?
            LIMIT 1
        ");
        $stmt->execute([$tokenHash]);
        $record = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($record === false) {
            Response::json(['error' => 'This reset link is invalid or expired.'], 400);
        }
        if ($record['used_at'] !== null) {
            Response::json(['error' => 'This reset link has already been used.'], 400);
        }
        if (strtotime($record['expires_at']) < time()) {
            Response::json(['error' => 'This reset link is invalid or expired.'], 400);
        }

        $userId       = $record['user_id'];
        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        // Update password and mark token as used in one transaction
        $pdo->beginTransaction();
        try {
            // The link works once, even when two requests race (security audit M5).
            $used = $pdo->prepare("UPDATE password_reset_tokens SET used_at = now() WHERE id = ? AND used_at IS NULL");
            $used->execute([$record['id']]);
            if ($used->rowCount() !== 1) {
                $pdo->rollBack();
                Response::json(['error' => 'This reset link has already been used'], 410);
            }

            $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?")
                ->execute([$passwordHash, time(), $userId]);

            // Every device signed in before the reset is signed out (security audit M5): a stolen session ends
            // when its owner resets the password. This device gets a new session just below.
            $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$userId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $user  = UserRepository::findById($userId);
        $token = self::createDbSession($userId);
        $user['_token'] = $token;

        return $user;
    }

    /**
     * Validate a reset token without consuming it.
     * Returns true if valid and unexpired, false otherwise.
     */
    public static function validateResetToken(string $rawToken): bool
    {
        $tokenHash = hash('sha256', $rawToken);
        $stmt      = Database::pdo()->prepare("
            SELECT 1 FROM password_reset_tokens
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > now()
            LIMIT 1
        ");
        $stmt->execute([$tokenHash]);
        return (bool) $stmt->fetchColumn();
    }


    /**
     * The reset email in the account's language (users.locale), English when unknown.
     * Keys: subject, hi ({name}), line1, line2, button, expires, ignore.
     */
    private const RESET_EMAIL = [
        'en' => ['Reset your Hilads password', 'Hi {name},', 'Someone asked to reset the password of your Hilads account.', 'If it was you, tap the button below to choose a new one.', 'Reset password', 'This link expires in 1 hour.', "If it wasn't you, just ignore this email: your password won't change."],
        'fr' => ['Réinitialise ton mot de passe Hilads', 'Salut {name},', 'Quelqu’un a demandé à réinitialiser le mot de passe de ton compte Hilads.', 'Si c’est toi, appuie sur le bouton ci-dessous pour en choisir un nouveau.', 'Choisir un nouveau mot de passe', 'Ce lien expire dans 1 heure.', 'Si ce n’est pas toi, ignore simplement cet e-mail : ton mot de passe ne changera pas.'],
        'vi' => ['Đặt lại mật khẩu Hilads', 'Chào {name},', 'Có người vừa yêu cầu đặt lại mật khẩu cho tài khoản Hilads của bạn.', 'Nếu là bạn, bấm nút bên dưới để chọn mật khẩu mới nhé.', 'Đặt lại mật khẩu', 'Link này hết hạn sau 1 giờ.', 'Nếu không phải bạn thì cứ bỏ qua email này, mật khẩu của bạn vẫn giữ nguyên.'],
        'es' => ['Restablece tu contraseña de Hilads', 'Hola, {name}:', 'Alguien pidió restablecer la contraseña de tu cuenta de Hilads.', 'Si fuiste tú, toca el botón de abajo para elegir una nueva.', 'Restablecer contraseña', 'Este enlace caduca en 1 hora.', 'Si no fuiste tú, ignora este correo: tu contraseña no cambiará.'],
        'it' => ['Reimposta la password di Hilads', 'Ciao {name},', 'Qualcuno ha chiesto di reimpostare la password del tuo account Hilads.', 'Se sei stato tu, tocca il pulsante qui sotto per sceglierne una nuova.', 'Reimposta password', 'Questo link scade tra 1 ora.', 'Se non sei stato tu, ignora questa email: la tua password non cambierà.'],
        'pt-br' => ['Redefina sua senha do Hilads', 'Oi, {name},', 'Alguém pediu para redefinir a senha da sua conta no Hilads.', 'Se foi você, toque no botão abaixo para escolher uma nova.', 'Redefinir senha', 'Este link expira em 1 hora.', 'Se não foi você, é só ignorar este e-mail: sua senha não vai mudar.'],
        'pt-pt' => ['Repõe a tua palavra-passe do Hilads', 'Olá, {name},', 'Alguém pediu para repor a palavra-passe da tua conta Hilads.', 'Se foste tu, toca no botão abaixo para escolheres uma nova.', 'Repor palavra-passe', 'Esta ligação expira dentro de 1 hora.', 'Se não foste tu, ignora este e-mail: a tua palavra-passe não vai mudar.'],
        'de' => ['Setze dein Hilads-Passwort zurück', 'Hi {name},', 'Jemand möchte das Passwort deines Hilads-Kontos zurücksetzen.', 'Wenn du das warst, tipp auf den Button unten und wähl ein neues.', 'Passwort zurücksetzen', 'Dieser Link ist 1 Stunde gültig.', 'Warst du das nicht, ignorier diese E-Mail einfach: Dein Passwort bleibt, wie es ist.'],
        'nl' => ['Stel je Hilads-wachtwoord opnieuw in', 'Hoi {name},', 'Iemand wil het wachtwoord van je Hilads-account opnieuw instellen.', 'Was jij dat? Tik dan op de knop hieronder om een nieuw wachtwoord te kiezen.', 'Wachtwoord opnieuw instellen', 'Deze link verloopt over 1 uur.', 'Was jij het niet? Negeer deze e-mail dan gewoon: je wachtwoord blijft hetzelfde.'],
        'zh-hans' => ['重置你的 Hilads 密码', '{name}，你好：', '有人申请重置你的 Hilads 账号密码。', '如果是你本人，点击下方按钮设置新密码。', '重置密码', '此链接 1 小时后失效。', '如果不是你本人，忽略这封邮件即可，你的密码不会改变。'],
        'zh-hant' => ['重設你的 Hilads 密碼', '{name}，你好：', '有人申請重設你的 Hilads 帳號密碼。', '如果是你本人，點下方按鈕設定新密碼。', '重設密碼', '這個連結 1 小時後失效。', '如果不是你本人，忽略這封信就好，你的密碼不會改變。'],
        'ja' => ['Hilads のパスワード再設定', '{name} さん、こんにちは。', 'Hilads アカウントのパスワード再設定がリクエストされました。', 'ご本人の場合は、下のボタンから新しいパスワードを設定してください。', 'パスワードを再設定', 'このリンクの有効期限は 1 時間です。', '心当たりがない場合は、このメールは無視してください。パスワードは変更されません。'],
        'ko' => ['Hilads 비밀번호 재설정', '{name} 님, 안녕하세요.', 'Hilads 계정의 비밀번호 재설정 요청이 들어왔어요.', '본인이 맞다면 아래 버튼을 눌러 새 비밀번호를 정해 주세요.', '비밀번호 재설정', '이 링크는 1시간 후에 만료돼요.', '본인이 요청하지 않았다면 이 메일은 무시해도 돼요. 비밀번호는 그대로예요.'],
        'fil' => ['I-reset ang password mo sa Hilads', 'Hi {name},', 'May nag-request na i-reset ang password ng Hilads account mo.', 'Kung ikaw ito, i-tap ang button sa ibaba para pumili ng bago.', 'I-reset ang password', 'Mag-e-expire ang link na ito sa loob ng 1 oras.', 'Kung hindi ikaw, i-ignore lang ang email na ito: hindi magbabago ang password mo.'],
        'th' => ['ตั้งรหัสผ่าน Hilads ใหม่', 'สวัสดี {name}', 'มีคนขอรีเซ็ตรหัสผ่านบัญชี Hilads ของคุณ', 'ถ้าเป็นคุณ แตะปุ่มด้านล่างเพื่อตั้งรหัสผ่านใหม่ได้เลย', 'ตั้งรหัสผ่านใหม่', 'ลิงก์นี้หมดอายุใน 1 ชั่วโมง', 'ถ้าไม่ใช่คุณ ไม่ต้องสนใจอีเมลนี้ รหัสผ่านของคุณจะไม่เปลี่ยน'],
        'id' => ['Atur ulang kata sandi Hilads kamu', 'Hai {name},', 'Ada yang minta atur ulang kata sandi akun Hilads kamu.', 'Kalau itu kamu, ketuk tombol di bawah untuk bikin kata sandi baru.', 'Atur ulang kata sandi', 'Link ini kedaluwarsa dalam 1 jam.', 'Kalau bukan kamu, abaikan saja email ini: kata sandimu nggak akan berubah.'],
        'hi' => ['अपना Hilads पासवर्ड रीसेट करें', 'नमस्ते {name},', 'किसी ने आपके Hilads अकाउंट का पासवर्ड रीसेट करने को कहा है।', 'अगर यह आप थे, तो नया पासवर्ड चुनने के लिए नीचे दिए बटन पर टैप करें।', 'पासवर्ड रीसेट करें', 'यह लिंक 1 घंटे में खत्म हो जाएगा।', 'अगर यह आप नहीं थे, तो इस ईमेल को अनदेखा करें: आपका पासवर्ड नहीं बदलेगा।'],
        'ru' => ['Сброс пароля Hilads', 'Привет, {name}!', 'Кто-то запросил сброс пароля для твоего аккаунта Hilads.', 'Если это был ты, нажми кнопку ниже и придумай новый пароль.', 'Сбросить пароль', 'Ссылка действует 1 час.', 'Если это был не ты, просто проигнорируй это письмо: пароль не изменится.'],
        'ar' => ['أعِد تعيين كلمة مرور Hilads', 'مرحبًا {name}،', 'طلب شخص ما إعادة تعيين كلمة مرور حسابك على Hilads.', 'إذا كنت أنت، فاضغط على الزر أدناه لاختيار كلمة مرور جديدة.', 'إعادة تعيين كلمة المرور', 'تنتهي صلاحية هذا الرابط خلال ساعة واحدة.', 'إذا لم تكن أنت، فتجاهل هذه الرسالة: لن تتغير كلمة مرورك.'],
    ];

    /**
     * Send the reset email via Resend.
     */
    private static function sendResetEmail(string $to, string $name, string $resetUrl, ?string $locale = null): void
    {
        $apiKey = getenv('RESEND_API_KEY');
        if (!$apiKey) {
            error_log('[AuthService] RESEND_API_KEY not set - skipping reset email');
            return;
        }

        $firstName = explode(' ', $name)[0];
        $l = DailyI18n::normalize($locale);
        [$subject, $hi, $line1, $line2, $button, $expires, $ignore] = self::RESET_EMAIL[$l] ?? self::RESET_EMAIL['en'];
        $hi  = str_replace('{name}', $firstName, $hi);
        $dir = $l === 'ar' ? ' dir="rtl"' : '';
        $h   = static fn(string $s): string => htmlspecialchars($s);
        $htmlBody   = '<!DOCTYPE html><html lang="' . $h($l) . '"' . $dir . '><body style="font-family:sans-serif;background:#0d0b09;color:#ede9e5;margin:0;padding:40px 20px">'
            . '<div style="max-width:480px;margin:0 auto">'
            . '<h2 style="color:#FF7A3C;margin-bottom:8px">' . $h($subject) . '</h2>'
            . '<p>' . $h($hi) . '</p>'
            . '<p>' . $h($line1) . '<br>' . $h($line2) . '</p>'
            . '<p style="margin:28px 0">'
            . '<a href="' . $h($resetUrl) . '" style="background:#FF7A3C;color:#fff;text-decoration:none;padding:14px 28px;border-radius:10px;font-weight:700;font-size:16px">' . $h($button) . '</a>'
            . '</p>'
            . '<p style="color:#968880;font-size:14px">' . $h($expires) . '</p>'
            . '<p style="color:#968880;font-size:14px">' . $h($ignore) . '</p>'
            . '</div></body></html>';

        $textBody = "{$subject}\n\n{$hi}\n\n{$line1}\n{$line2}\n\n{$resetUrl}\n\n{$expires}\n\n{$ignore}";

        self::sendEmail($to, $subject, $htmlBody, $textBody);
    }

    /** One email through Resend (no-reply@hilads.live). False when it could not be sent (no key, an error). */
    public static function sendEmail(string $to, string $subject, string $htmlBody, string $textBody): bool
    {
        // A hard-bounced address gets no further email (2026-12-17, owner; EmailClaim).
        if (class_exists('EmailClaim') && EmailClaim::bounced($to)) {
            error_log('[AuthService] not sent: the address bounced');
            return false;
        }
        $apiKey = getenv('RESEND_API_KEY');
        if (!$apiKey) {
            error_log('[AuthService] RESEND_API_KEY not set - email not sent');
            return false;
        }
        $payload = json_encode([
            'from'    => 'Hilads <no-reply@hilads.live>',
            'to'      => [$to],
            'subject' => $subject,
            'html'    => $htmlBody,
            'text'    => $textBody,
        ]);

        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT        => 10,
        ]);
        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            error_log('[AuthService] Resend error ' . $status . ': ' . $response);
            return false;
        }
        return true;
    }

    /**
     * Up to 100 emails in one call (Resend's batch endpoint), each already in Resend's shape
     * (from, to, subject, html, text, headers?). False on any error: nothing of the batch is assumed sent.
     */
    public static function sendEmailBatch(array $emails): bool
    {
        $apiKey = getenv('RESEND_API_KEY');
        if (!$apiKey || !$emails) {
            if (!$apiKey) error_log('[AuthService] RESEND_API_KEY not set - batch not sent');
            return false;
        }
        $ch = curl_init('https://api.resend.com/emails/batch');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(array_values($emails), JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 20,
        ]);
        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status < 200 || $status >= 300) {
            error_log('[AuthService] Resend batch error ' . $status . ': ' . $response);
            return false;
        }
        return true;
    }

    /**
     * "Email me tomorrow's challenge": an account with an email only (no password: it can set one later with
     * "Forgot password"), opted in to the daily email. The name is the guest's nickname, never the email.
     * A known email answers 409 like the sign-up (the screen then offers to log in).
     */
    public static function emailOnlySignup(string $email, ?string $guestId, ?string $nickname): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
            Response::json(['error' => 'Invalid email address', 'code' => 'invalid_email'], 422);
        }
        if (UserRepository::findByEmail($email) !== null) {
            Response::json(['error' => 'An account with this email already exists', 'code' => 'email_taken'], 409);
        }
        $name = mb_substr(trim(strip_tags((string) $nickname)), 0, 30);
        if ($name === '') {
            $name = 'Player';
        }
        try {
            $user = UserRepository::create([
                'email'         => $email,
                'password_hash' => null,
                'username'      => UsernameService::generateUnique($name),
                'display_name'  => $name,
                'guest_id'      => $guestId,
                'mode'          => 'exploring',
            ]);
            // Still the generated name (the guest nickname): the Passport card asks to pick one (2026-12-21).
            if (NicknameGenerator::isGenerated($user['username'] ?? null)) NicknameGenerator::markGenerated((string) $user['id'], true);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'email_already_exists') {
                Response::json(['error' => 'An account with this email already exists', 'code' => 'email_taken'], 409);
            }
            throw $e;
        }
        $user = UserRepository::acceptEula($user['id']);
        $user['_token'] = self::createDbSession($user['id']);
        return $user;
    }

    // ── Profile field sanitisation ────────────────────────────────────────────

    /**
     * Validates and normalises profile fields from a raw request body.
     * Returns only the fields that are safe to pass to UserRepository::update().
     */
    public static function sanitiseProfileFields(array $body, ?array $user = null): array
    {
        $fields = [];
        $r2Base = rtrim(getenv('R2_PUBLIC_URL') ?: '', '/') . '/';

        if (array_key_exists('display_name', $body)) {
            $name = mb_substr(trim(strip_tags((string) ($body['display_name'] ?? ''))), 0, 30);
            if ($name === '') {
                Response::json(['error' => 'display_name must not be empty'], 422);
            }
            $fields['display_name'] = $name;
        }

        // Theme preference. 'light' | 'dark', or null to clear (fall back to the
        // client default). Anything else is rejected.
        if (array_key_exists('theme', $body)) {
            $theme = $body['theme'];
            if ($theme !== null && $theme !== 'light' && $theme !== 'dark') {
                Response::json(['error' => 'theme must be "light", "dark", or null'], 422);
            }
            $fields['theme'] = $theme;
        }

        if (array_key_exists('birth_year', $body)) {
            $year    = $body['birth_year'];
            $minYear = (int) date('Y') - 100;
            $maxYear = (int) date('Y') - 18;

            if ($year !== null) {
                $year = filter_var($year, FILTER_VALIDATE_INT);
                if ($year === false || $year < $minYear || $year > $maxYear) {
                    Response::json(['error' => 'birth_year must be a valid year (users must be at least 18)'], 422);
                }
            }
            $fields['birth_year'] = $year;
        }

        if (array_key_exists('home_city', $body)) {
            $city = $body['home_city'];
            if ($city !== null) {
                $city = mb_substr(trim(strip_tags((string) $city)), 0, 60);
            }
            $fields['home_city'] = $city ?: null;
        }

        // Back home's structured home city (SPEC 10.4): {id} (one of our cities),
        // {name, country} (a city we don't have), or null to clear. home_city
        // above stays the free-text field.
        if (array_key_exists('home_city_ref', $body)) {
            $ref = $body['home_city_ref'];
            if ($ref === null) {
                $fields += ['home_city_id' => null, 'home_city_name' => null, 'home_country' => null];
            } else {
                $c = DailyCompare::cleanCity($ref, static fn(int $id): ?array => CityRepository::findById($id));
                if ($c === null) {
                    Response::json(['error' => 'home_city_ref must be {id} or {name, country}'], 422);
                }
                $fields += ['home_city_id' => $c[0], 'home_city_name' => $c[1], 'home_country' => $c[2]];
            }
        }

        if (array_key_exists('profile_photo_url', $body)) {
            $url = $body['profile_photo_url'];
            if ($url !== null) {
                if (!is_string($url) || !str_starts_with($url, $r2Base)) {
                    Response::json(['error' => 'Invalid profile_photo_url'], 422);
                }
                $filename = basename(parse_url($url, PHP_URL_PATH) ?? '');
                if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
                    Response::json(['error' => 'Invalid profile_photo_url'], 422);
                }
                // The current photo (unchanged) or an upload of this account's own (security audit H4).
                if ($user !== null && $url !== ($user['profile_photo_url'] ?? null)
                    && !Uploads::useBy($filename, $user['id'], GuestIdentity::current())) {
                    Response::json(['error' => 'Invalid profile_photo_url'], 422);
                }
            }
            $fields['profile_photo_url'] = $url;
        }

        if (array_key_exists('interests', $body)) {
            $raw = $body['interests'];
            if (!is_array($raw)) {
                Response::json(['error' => 'interests must be an array'], 422);
            }
            if (count($raw) > 10) {
                Response::json(['error' => 'You can select at most 10 interests'], 422);
            }
            foreach ($raw as $item) {
                if (!in_array($item, self::ALLOWED_INTERESTS, true)) {
                    Response::json(['error' => "Unknown interest: $item"], 422);
                }
            }
            $fields['interests'] = json_encode(array_values($raw));
        }

        if (array_key_exists('vibe', $body)) {
            $allowed = ['party', 'board_games', 'coffee', 'music', 'food', 'chill'];
            $vibe    = $body['vibe'];
            if (!in_array($vibe, $allowed, true)) {
                Response::json(['error' => 'Invalid vibe'], 422);
            }
            $fields['vibe'] = $vibe;
        }

        if (array_key_exists('mode', $body)) {
            $allowed = ['local', 'exploring'];
            $mode    = $body['mode'];
            if ($mode !== null && !in_array($mode, $allowed, true)) {
                Response::json(['error' => 'Invalid mode'], 422);
            }
            $fields['mode'] = $mode;
        }

        if (array_key_exists('about_me', $body)) {
            $bio = $body['about_me'];
            if ($bio !== null) {
                $bio = mb_substr(trim(strip_tags((string) $bio)), 0, 150);
                $bio = $bio === '' ? null : $bio;
            }
            // Public on the profile (2026-12-19): the same word check as comments, only when the text changes
            // (older apps resend the whole form, an unchanged bio never blocks another field's save).
            if ($bio !== null && $bio !== ($user['about_me'] ?? null) && ModerationService::check($bio) !== null) {
                Response::json(['error' => 'Your About me was flagged by moderation - please rephrase.', 'code' => 'moderation_blocked', 'field' => 'about_me'], 422);
            }
            $fields['about_me'] = $bio;
        }

        // ── Ambassador picks - editable only by ambassadors, but sanitised for all ──
        // The UI only shows these fields to ambassadors, so non-ambassador writes are harmless.
        $pickFields = [
            'ambassador_restaurant' => 200,
            'ambassador_spot'       => 200,
            'ambassador_tip'        => 300,
            'ambassador_story'      => 400,
        ];
        foreach ($pickFields as $key => $maxLen) {
            if (array_key_exists($key, $body)) {
                $val = $body[$key];
                if ($val !== null) {
                    $val = mb_substr(trim(strip_tags((string) $val)), 0, $maxLen);
                    $val = $val === '' ? null : $val;
                }
                $fields[$key] = $val;
            }
        }

        return $fields;
    }

    // ── Response shape helpers ────────────────────────────────────────────────

    /** Public profile - safe to return to anyone. */
    public static function publicFields(array $user): array
    {
        return [
            'id'                => $user['id'],
            'username'          => $user['username'] ?? null,
            'display_name'      => $user['display_name'],
            // No age here: it is never shown to others (2026-11-23). ownFields adds it for the account itself.
            'profile_photo_url' => $user['profile_photo_url'],
            'home_city'         => $user['home_city'],
            // Back home's home city: {id, name, country} (id null for a city we don't have), or null.
            'home_city_ref'     => self::homeCityRef($user),
            'about_me'          => $user['about_me'] ?? null,
            'interests'         => json_decode($user['interests'] ?? '[]', true),
            'vibe'              => $user['vibe'] ?? 'chill',
            'mode'              => $user['mode'] ?? null,
            'primaryBadge'      => UserBadgeService::primaryForUser($user),
        ];
    }

    /** Own profile - includes email, guest_id, and ambassador state. Never includes password_hash or google_id. */
    public static function ownFields(array $user): array
    {
        // Use the ambassador flag pre-fetched by currentUser() to avoid a second query.
        // Falls back to a direct DB check when $user comes from a path that did not
        // go through currentUser() (e.g. admin tooling).
        if (array_key_exists('_is_ambassador', $user)) {
            $isAmbassador = (bool) $user['_is_ambassador'];
        } else {
            $stmt = Database::pdo()->prepare(
                "SELECT 1 FROM user_city_roles WHERE user_id = ? AND role = 'ambassador' LIMIT 1"
            );
            $stmt->execute([$user['id']]);
            $isAmbassador = (bool) $stmt->fetchColumn();
        }

        $picks = null;
        if ($isAmbassador) {
            $picks = array_filter([
                'restaurant' => $user['ambassador_restaurant'] ?? null,
                'spot'       => $user['ambassador_spot']       ?? null,
                'tip'        => $user['ambassador_tip']        ?? null,
                'story'      => $user['ambassador_story']      ?? null,
            ], static fn($v) => $v !== null && $v !== '');
        }

        return array_merge(self::publicFields($user), [
            // Only the account itself sees its age (settings).
            'age'               => self::computeAge($user['birth_year'] ?? null),
            'email'             => $user['email'],
            'guest_id'          => $user['guest_id']  ?? null,
            // Security audit H3: a contest counts this account's points once its email is confirmed.
            'email_verified'    => !empty($user['email_verified_at']),
            // The challenge day (UTC+7, from the 09:00 drop) the account was created (2026-12-23): "first day" on a Hi answer.
            'signup_day'        => is_numeric($user['created_at'] ?? null) ? DailyClock::currentDate(new DateTimeImmutable('@' . (int) $user['created_at'])) : null,
            // The username is still the generated one ("tinycrab63"): the Passport card's "Pick your username" (2026-12-21).
            'username_generated' => !empty($user['username_generated']) && NicknameGenerator::isGenerated($user['username'] ?? null),
            // Sign-up without the code (2026-12-17): created on its address alone, not confirmed yet (a code before the
            // first photo); the confirmation email bounced (asked to correct it); the address was taken back by its owner.
            'email_pending'     => class_exists('EmailClaim') && EmailClaim::isPending($user),
            'email_bounced'     => !empty($user['email_bounced_at']) && empty($user['email_verified_at']),
            'email_released'    => !empty($user['email_released_at']) && empty($user['email']),
            'is_verified'       => (bool) ($user['is_verified'] ?? false),
            // ISO-8601 string when the user accepted the EULA, NULL otherwise.
            // The mobile client uses this to decide whether to show the
            // re-prompt modal on launch (Apple G1.2 - existing users must
            // accept once after the moderation update ships).
            'eula_accepted_at'  => $user['eula_accepted_at'] ?? null,
            // Challenge privacy round-2: TRUE once the user has dismissed
            // the first-time public-default opt-in modal. The challenge
            // create form gates the modal on this flag.
            'has_seen_public_optin' => (bool) ($user['has_seen_public_optin'] ?? false),
            'isAmbassador'      => $isAmbassador,
            'ambassadorPicks'   => $isAmbassador ? (object) $picks : null,
            // Saved theme preference ('light'|'dark'), or null = no preference.
            // The client reconciles this against its local cache on login.
            'theme'             => $user['theme'] ?? null,
            // Daily promo (SPEC 10.13): 'yes' | 'no' | null (photos from the terms' clause), and the one-time ask.
            'promoConsent'      => $user['promo_consent'] ?? null,
            'promoAsk'          => DailyPromo::asks($user),
            // Members screen privacy (2026-11-28): both on unless turned off.
            'allowWaves'        => !isset($user['allow_waves']) || DailyProofRepository::bool($user['allow_waves']),
            'showInMembers'     => !isset($user['show_in_members']) || DailyProofRepository::bool($user['show_in_members']),
            // Profile visitors (2026-12-20): on unless turned off.
            'showProfileViews'  => !isset($user['show_profile_views']) || DailyProofRepository::bool($user['show_profile_views']),
        ]);
    }

    private static function homeCityRef(array $user): ?array
    {
        if (($user['home_country'] ?? null) === null) {
            return null;
        }
        $id = ($user['home_city_id'] ?? null) !== null ? (int) substr((string) $user['home_city_id'], 5) : null;
        return ['id' => $id, 'name' => $user['home_city_name'] ?? null, 'country' => trim((string) $user['home_country'])];
    }

    private static function computeAge(?int $birthYear): ?int
    {
        if ($birthYear === null) {
            return null;
        }
        return (int) date('Y') - $birthYear;
    }
}
