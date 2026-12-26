<?php

declare(strict_types=1);

/**
 * The day's winner announced by the @hilads account (owner, 2026-12-23), part of the "winner sets the challenge" trial.
 *
 * - World, at the award (place 1 only, never the runner-up): a system row (event 'winner_news', kind 'win') with the
 *   winner, their flag and city, their photo, its likes, the day won and the day they set. Kind 'live' at the drop of
 *   the day their challenge runs: who set it and the challenge, in every language. The apps write the sentence in the
 *   reader's language from the payload (content is the English, for anything else that reads it); only apps that say
 *   they draw it get these rows (?wn=1, MessageRepository), and nothing is pushed over the socket (older apps would
 *   draw an unknown line). Switch: app_settings winner_announce_world ('0' = off; on by default).
 * - A private message from @hilads to the winner, and to the runner-up if the right passes to them: the sentence in
 *   their language with their deadline in their local time, and a button to the form (payload {kind 'winner_form',
 *   rightId}); no push of its own (the "You won the day" push goes at the same moment). Switch: winner_dm.
 * - Replies to @hilads: Admin › Messages › @hilads (AdminHiladsInbox), answered as @hilads.
 * Never throws: an announcement never blocks the close, the drop or the award.
 */
final class WinnerAnnounce
{
    public const WORLD_SETTING = 'winner_announce_world';
    public const DM_SETTING    = 'winner_dm';
    public const EVENT         = 'winner_news';

    private const T = [
        'en' => ['win' => 'You won the challenge of {day}. You set the challenge of {target} for everyone. You have until {deadline}.',
                 'runner' => "The winner of {day} let their turn pass, so it's yours. You set the challenge of {target} for everyone. You have until {deadline}."],
        'fr' => ['win' => 'Tu as gagné le défi du {day}. Tu choisis le défi du {target} pour tout le monde. Tu as jusqu’au {deadline}.',
                 'runner' => 'Le gagnant du {day} a laissé passer son tour : c’est à toi. Tu choisis le défi du {target} pour tout le monde. Tu as jusqu’au {deadline}.'],
        'vi' => ['win' => 'Bạn đã thắng thử thách ngày {day}. Bạn sẽ đặt thử thách ngày {target} cho mọi người. Bạn có thời gian đến {deadline}.',
                 'runner' => 'Người thắng ngày {day} đã nhường lượt, nên giờ là lượt của bạn. Bạn sẽ đặt thử thách ngày {target} cho mọi người. Bạn có thời gian đến {deadline}.'],
        'es' => ['win' => 'Ganaste el reto del {day}. Eliges el reto del {target} para todos. Tienes hasta el {deadline}.',
                 'runner' => 'El ganador del {day} dejó pasar su turno: te toca a ti. Eliges el reto del {target} para todos. Tienes hasta el {deadline}.'],
        'it' => ['win' => 'Hai vinto la sfida del {day}. Scegli la sfida del {target} per tutti. Hai tempo fino al {deadline}.',
                 'runner' => 'Il vincitore del {day} ha lasciato il turno: tocca a te. Scegli la sfida del {target} per tutti. Hai tempo fino al {deadline}.'],
        'pt-br' => ['win' => 'Você ganhou o desafio de {day}. Você escolhe o desafio de {target} para todo mundo. Você tem até {deadline}.',
                    'runner' => 'Quem venceu em {day} passou a vez: agora é sua. Você escolhe o desafio de {target} para todo mundo. Você tem até {deadline}.'],
        'pt-pt' => ['win' => 'Ganhaste o desafio de {day}. Escolhes o desafio de {target} para todos. Tens até {deadline}.',
                    'runner' => 'Quem ganhou a {day} passou a vez: agora é a tua. Escolhes o desafio de {target} para todos. Tens até {deadline}.'],
        'de' => ['win' => 'Du hast die Challenge vom {day} gewonnen. Du stellst die Challenge vom {target} für alle. Du hast Zeit bis {deadline}.',
                 'runner' => 'Der Sieger vom {day} hat seine Runde ausgelassen: Jetzt bist du dran. Du stellst die Challenge vom {target} für alle. Du hast Zeit bis {deadline}.'],
        'nl' => ['win' => 'Je hebt de challenge van {day} gewonnen. Jij kiest de challenge van {target} voor iedereen. Je hebt tot {deadline}.',
                 'runner' => 'De winnaar van {day} heeft zijn beurt laten gaan: nu ben jij aan de beurt. Jij kiest de challenge van {target} voor iedereen. Je hebt tot {deadline}.'],
        'zh-hans' => ['win' => '你赢得了 {day} 的挑战。你将为所有人决定 {target} 的挑战。截止时间：{deadline}。',
                      'runner' => '{day} 的赢家放弃了机会，现在轮到你了。你将为所有人决定 {target} 的挑战。截止时间：{deadline}。'],
        'zh-hant' => ['win' => '你贏得了 {day} 的挑戰。你將為所有人決定 {target} 的挑戰。截止時間：{deadline}。',
                      'runner' => '{day} 的贏家放棄了機會，現在輪到你了。你將為所有人決定 {target} 的挑戰。截止時間：{deadline}。'],
        'ja' => ['win' => '{day} のチャレンジで優勝しました。{target} のチャレンジをみんなのために決めてください。期限は {deadline} です。',
                 'runner' => '{day} の優勝者が権利を見送ったので、あなたの番です。{target} のチャレンジをみんなのために決めてください。期限は {deadline} です。'],
        'ko' => ['win' => '{day} 챌린지에서 우승했어요. 모두를 위한 {target} 챌린지를 정해 주세요. {deadline}까지예요.',
                 'runner' => '{day} 우승자가 차례를 넘겨서 이제 당신 차례예요. 모두를 위한 {target} 챌린지를 정해 주세요. {deadline}까지예요.'],
        'fil' => ['win' => 'Nanalo ka sa challenge noong {day}. Ikaw ang magtatakda ng challenge sa {target} para sa lahat. Hanggang {deadline} ka.',
                  'runner' => 'Pinalampas ng nanalo noong {day} ang turn niya, kaya ikaw na. Ikaw ang magtatakda ng challenge sa {target} para sa lahat. Hanggang {deadline} ka.'],
        'th' => ['win' => 'คุณชนะชาเลนจ์ของวันที่ {day} คุณได้ตั้งชาเลนจ์ของวันที่ {target} ให้ทุกคน ส่งได้ถึง {deadline}',
                 'runner' => 'ผู้ชนะของวันที่ {day} สละสิทธิ์ ตอนนี้เป็นตาคุณ คุณได้ตั้งชาเลนจ์ของวันที่ {target} ให้ทุกคน ส่งได้ถึง {deadline}'],
        'id' => ['win' => 'Kamu memenangkan tantangan {day}. Kamu menentukan tantangan {target} untuk semua orang. Kamu punya waktu sampai {deadline}.',
                 'runner' => 'Pemenang {day} melewatkan gilirannya, jadi sekarang giliranmu. Kamu menentukan tantangan {target} untuk semua orang. Kamu punya waktu sampai {deadline}.'],
        'hi' => ['win' => 'आपने {day} का चैलेंज जीता। आप सबके लिए {target} का चैलेंज तय करेंगे। आपके पास {deadline} तक का समय है।',
                 'runner' => '{day} के विजेता ने अपनी बारी छोड़ दी, अब आपकी बारी है। आप सबके लिए {target} का चैलेंज तय करेंगे। आपके पास {deadline} तक का समय है।'],
        'ru' => ['win' => 'Ты выиграл челлендж {day}. Ты задаёшь челлендж на {target} для всех. У тебя есть время до {deadline}.',
                 'runner' => 'Победитель {day} пропустил свою очередь, теперь твоя. Ты задаёшь челлендж на {target} для всех. У тебя есть время до {deadline}.'],
        'ar' => ['win' => 'فزت بتحدّي {day}. أنت تختار تحدّي {target} للجميع. لديك حتى {deadline}.',
                 'runner' => 'فائز {day} تنازل عن دوره، والآن دورك. أنت تختار تحدّي {target} للجميع. لديك حتى {deadline}.'],
    ];

    public static function worldOn(): bool
    {
        return (AppConfig::settings()[self::WORLD_SETTING] ?? '1') !== '0';
    }

    public static function dmOn(): bool
    {
        return (AppConfig::settings()[self::DM_SETTING] ?? '1') !== '0';
    }

    public static function hiladsId(): ?string
    {
        static $id = false;
        if ($id === false) {
            $st = Database::pdo()->query("SELECT id FROM users WHERE username = 'hilads' AND deleted_at IS NULL LIMIT 1");
            $id = $st->fetchColumn() ?: null;
        }
        return $id;
    }

    /** Every locale's private message (tests). */
    public static function catalog(): array
    {
        return self::T;
    }

    /** A right was given (WinnerChallenge::award): World for the winner, the private message to winner or runner-up. */
    public static function awarded(array $right): void
    {
        try {
            if ((int) $right['place'] === 1 && self::worldOn()) {
                self::postWin($right);
            }
            if (self::dmOn()) {
                self::sendDm($right);
            }
        } catch (\Throwable $e) {
            error_log('[winner-announce] awarded: ' . $e->getMessage());
        }
    }

    /** The drop of a day whose challenge a winner set: "Today's challenge is set by…" in World. */
    public static function live(array $challenge): array
    {
        try {
            if (!self::worldOn() || empty($challenge['proposed_by_user_id']) || !WinnerChallenge::isWinnerChallenge((string) $challenge['id'])) {
                return ['status' => 'none'];
            }
            $who = self::person((string) $challenge['proposed_by_user_id']);
            $st = Database::pdo()->prepare("SELECT city_id FROM daily_proposals WHERE created_challenge_id = ? AND kind = 'winner' LIMIT 1");
            $st->execute([$challenge['id']]);
            $city = self::city($st->fetchColumn() ?: null);
            $i18n = json_decode((string) ($challenge['text_i18n'] ?? '{}'), true) ?: [];
            $date = (string) $challenge['challenge_date'];
            $payload = ['kind' => 'live', 'newsKey' => 'live:' . $challenge['id'], 'date' => $date, 'challengeId' => $challenge['id'],
                        'user' => $who, 'city' => $city['name'], 'country' => $city['country'], 'textI18n' => (object) $i18n];
            $text = "Today's challenge is set by @" . ($who['username'] ?? '?') . ($city['name'] ? ', ' . $city['name'] : '') . ': ' . ($i18n['en'] ?? '');
            return self::post($payload, $text) ? ['status' => 'posted'] : ['status' => 'already'];
        } catch (\Throwable $e) {
            error_log('[winner-announce] live: ' . $e->getMessage());
            return ['status' => 'error'];
        }
    }

    private static function postWin(array $right): void
    {
        $who   = self::person((string) $right['user_id']);
        $proof = DailyProofRepository::findById((string) $right['proof_id']);
        $city  = self::city($proof['city_id'] ?? null);
        $likes = (int) ($proof['vote_count'] ?? 0);
        $payload = ['kind' => 'win', 'newsKey' => 'win:' . $right['win_date'], 'rightId' => $right['id'],
                    'winDate' => (string) $right['win_date'], 'targetDate' => (string) $right['target_date'],
                    'user' => $who, 'city' => $city['name'], 'country' => $city['country'], 'likes' => $likes,
                    'proofId' => $right['proof_id'],
                    'thumbUrl' => !empty($proof['photo_url']) ? R2Uploader::thumbProxy((string) $proof['photo_url']) : null];
        $text = '@' . ($who['username'] ?? '?') . ($city['name'] ? ' from ' . $city['name'] : '') . " wins {$right['win_date']}'s challenge with {$likes} likes, and sets the challenge of {$right['target_date']}.";
        self::post($payload, $text);
    }

    /** One World row per newsKey. Returns false when it was already there. */
    private static function post(array $payload, string $text): bool
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT 1 FROM messages WHERE channel_id = 'world' AND type = 'system' AND event = ? AND payload->>'newsKey' = ? LIMIT 1");
        $st->execute([self::EVENT, $payload['newsKey']]);
        if ($st->fetchColumn() !== false) {
            return false;
        }
        $pdo->prepare("
            INSERT INTO messages (id, channel_id, type, event, content, nickname, user_id, payload)
            VALUES (?, 'world', 'system', ?, ?, 'Hilads', ?, ?::jsonb)
        ")->execute([bin2hex(random_bytes(8)), self::EVENT, $text, self::hiladsId(), json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        AnalyticsService::capture('winner_world_posted', (string) (self::hiladsId() ?? 'hilads'),
                                  ['kind' => $payload['kind'], 'date' => $payload['winDate'] ?? $payload['date'] ?? null]);
        return true;
    }

    /** The private message from @hilads, with the button to the form. */
    private static function sendDm(array $right): void
    {
        $hilads = self::hiladsId();
        if ($hilads === null || $hilads === $right['user_id']) {
            return;
        }
        // Once per right (a repeated award, a second tick).
        $claim = Database::pdo()->prepare("UPDATE winner_rights SET dm_message_id = 'pending' WHERE id = ? AND dm_message_id IS NULL");
        $claim->execute([$right['id']]);
        if ($claim->rowCount() === 0) {
            return;
        }
        [$locale, $tz] = self::localeOf((string) $right['user_id']);
        $l = isset(self::T[$locale]) ? $locale : (isset(self::T[explode('-', $locale)[0]]) ? explode('-', $locale)[0] : 'en');
        $deadline = (new DateTimeImmutable((string) $right['deadline_at']))->setTimezone(self::zone($tz));
        $text = strtr(self::T[$l][(int) $right['place'] === 1 ? 'win' : 'runner'], [
            '{day}'      => WinnerText::date((string) $right['win_date'], $l),
            '{target}'   => WinnerText::date((string) $right['target_date'], $l),
            '{deadline}' => WinnerText::date($deadline->format('Y-m-d'), $l) . ' ' . $deadline->format('H:i'),
        ]);
        $conv = ConversationRepository::findOrCreateDirect($hilads, (string) $right['user_id'], 'winner');
        $id = bin2hex(random_bytes(16));
        Database::pdo()->prepare("
            INSERT INTO conversation_messages (id, conversation_id, sender_id, content, type, payload)
            VALUES (?, ?, ?, ?, 'text', ?::jsonb)
        ")->execute([$id, $conv['id'], $hilads, $text, json_encode(['kind' => 'winner_form', 'rightId' => $right['id'],
                         'button' => MessageButton::make('winner_form', null, (string) $right['id'])])]);
        ConversationRepository::touchUpdatedAt((string) $conv['id']);
        Database::pdo()->prepare("UPDATE winner_rights SET dm_message_id = ? WHERE id = ?")->execute([$id, $right['id']]);
        self::broadcast((string) $conv['id'], ConversationRepository::findMessageById($id) ?? []);
        AnalyticsService::capture('winner_dm_sent', (string) $right['user_id'], ['place' => (int) $right['place'], 'locale' => $l]);
    }

    /** The conversation was read: the first time, its winner's message counts as opened (Admin, PostHog). */
    public static function conversationRead(string $conversationId, string $userId): void
    {
        try {
            $st = Database::pdo()->prepare("
                UPDATE winner_rights r SET dm_opened_at = now()
                FROM conversation_messages m
                WHERE m.id = r.dm_message_id AND m.conversation_id = ? AND r.user_id = ? AND r.dm_opened_at IS NULL
                RETURNING r.place
            ");
            $st->execute([$conversationId, $userId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $place) {
                AnalyticsService::capture('winner_dm_opened', $userId, ['place' => (int) $place]);
            }
        } catch (\Throwable) {
            // before migrate, or not a winner's chat
        }
    }

    /** {id, username, displayName} of a user. */
    private static function person(string $userId): array
    {
        $st = Database::pdo()->prepare("SELECT id, username, display_name FROM users WHERE id = ?");
        $st->execute([$userId]);
        $u = $st->fetch(PDO::FETCH_ASSOC) ?: ['id' => $userId, 'username' => null, 'display_name' => null];
        return ['id' => $u['id'], 'username' => $u['username'], 'displayName' => $u['display_name']];
    }

    /** {name (short), country} of a city channel id ('city_N'), or nulls. */
    private static function city(?string $channelId): array
    {
        if ($channelId === null || !preg_match('/^city_(\d+)$/', $channelId, $m)) {
            return ['name' => null, 'country' => null];
        }
        $c = CityRepository::findById((int) $m[1]);
        return ['name' => $c !== null ? (CityNames::short($c['name'] ?? null) ?: ($c['name'] ?? null)) : null, 'country' => $c['country'] ?? null];
    }

    /** [locale, timezone] of a user's latest device, else their account's locale and UTC. */
    private static function localeOf(string $userId): array
    {
        $st = Database::pdo()->prepare("SELECT locale, timezone FROM mobile_push_tokens WHERE user_id = ? ORDER BY last_used_at DESC NULLS LAST, created_at DESC LIMIT 1");
        try {
            $st->execute([$userId]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            $r = [];
        }
        $locale = strtolower(trim((string) ($r['locale'] ?? '')));
        return [$locale !== '' ? $locale : 'en', (string) ($r['timezone'] ?? 'UTC')];
    }

    private static function zone(string $tz): DateTimeZone
    {
        try {
            return new DateTimeZone($tz !== '' ? $tz : 'UTC');
        } catch (\Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /** The new message to the open chat (the WS server), as the send route does. */
    public static function broadcast(string $conversationId, array $message): void
    {
        if ($message === []) {
            return;
        }
        $wsUrl   = rtrim(getenv('WS_INTERNAL_URL') ?: 'http://localhost:8082', '/');
        $payload = json_encode(['conversationId' => $conversationId, 'message' => $message]);
        $token   = getenv('WS_INTERNAL_TOKEN') ?: '';
        $headers = "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n";
        if ($token !== '') {
            $headers .= "X-Internal-Token: {$token}\r\n";
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $payload, 'timeout' => 2, 'ignore_errors' => true]]);
        @file_get_contents($wsUrl . '/broadcast/conversation-message', false, $ctx);
    }
}
