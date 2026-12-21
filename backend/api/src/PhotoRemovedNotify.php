<?php

declare(strict_types=1);

/**
 * A Daily photo removed by a moderator (owner, 2026-12-21): the player is told, with the reason
 * picked in the back office, by a bell row and a push in their language. Tapping it opens the
 * Photo rules page (/photo-rules). While the challenge is still open, the body says a new photo can
 * be posted today (the removed one no longer counts as played: DailyProofRepository::findMine).
 * Best effort: a failure here never fails the removal.
 */
final class PhotoRemovedNotify
{
    public const TYPE = 'daily_photo_removed';

    /** The reasons a moderator picks from, in the back office's order (English labels for the back office). */
    public const REASONS = [
        'weapons'       => 'Weapons or violence',
        'nudity'        => 'Nudity or sexual content',
        'consent'       => "Someone who didn't agree, or a child",
        'hate'          => 'Hate or harassment',
        'not_own'       => 'Not your own photo',
        'off_challenge' => "Doesn't match the challenge",
        'other'         => 'Other',
    ];

    public static function isReason(?string $key): bool
    {
        return $key !== null && isset(self::REASONS[$key]);
    }

    /** After $proof (its row before removal) was removed for $reasonKey. */
    public static function onRemoved(array $proof, string $reasonKey): void
    {
        try {
            if (DailyProofRepository::bool($proof['is_demo'] ?? false) || DailyProofRepository::bool($proof['is_seed'] ?? false)) {
                return;
            }
            $userId = (string) ($proof['user_id'] ?? '');
            if ($userId === '' || !self::isReason($reasonKey)) {
                return;
            }
            $open   = DailyClock::isActive((string) $proof['challenge_date']);
            $locale = self::locale($userId);
            [$title, $body] = self::text($locale, $reasonKey, $open);
            $data = [
                'proofId' => (string) $proof['id'],
                'date'    => (string) $proof['challenge_date'],
                'reason'  => $reasonKey,
                'open'    => $open,
            ];
            $notif = NotificationRepository::createUnchecked($userId, self::TYPE, $title, $body, $data, $locale, true);
            if ($notif !== [] && function_exists('broadcastUserEventToWs')) {
                broadcastUserEventToWs($userId, 'newNotification', $notif);
            }
        } catch (\Throwable $e) {
            error_log('[moderation] removal notification failed: ' . $e->getMessage());
        }
    }

    public const TYPE_RESTORED = 'daily_photo_restored';

    /** A removed Daily photo a moderator put back (RemovedPhotos::restore): its player is told. Never throws. */
    public static function onRestored(array $proof): void
    {
        try {
            $userId = (string) ($proof['user_id'] ?? '');
            if ($userId === '' || DailyProofRepository::bool($proof['is_demo'] ?? false) || DailyProofRepository::bool($proof['is_seed'] ?? false)) {
                return;
            }
            $locale = self::locale($userId);
            [$title, $body] = self::restoredText($locale);
            $data = ['proofId' => (string) $proof['id'], 'date' => (string) $proof['challenge_date']];
            $notif = NotificationRepository::createUnchecked($userId, self::TYPE_RESTORED, $title, $body, $data, $locale, true);
            if ($notif !== [] && function_exists('broadcastUserEventToWs')) {
                broadcastUserEventToWs($userId, 'newNotification', $notif);
            }
        } catch (\Throwable $e) {
            error_log('[moderation] restore notification failed: ' . $e->getMessage());
        }
    }

    /** [title, body] of "Your photo is back" in $locale (English when unknown). */
    public static function restoredText(string $locale): array
    {
        $t = self::RESTORED[$locale] ?? self::RESTORED['en'];
        return [$t[0], $t[1]];
    }

    public static function restoredCatalog(): array
    {
        return self::RESTORED;
    }

    private const RESTORED = [
        'en'      => ['Your photo is back', "We looked again: it's back in the game, with its points."],
        'fr'      => ['Ta photo est de retour', 'On a revérifié : elle est de retour dans le jeu, avec ses points.'],
        'vi'      => ['Ảnh của bạn đã trở lại', 'Chúng tôi đã xem lại: ảnh đã quay lại cuộc chơi, kèm điểm của nó.'],
        'es'      => ['Tu foto está de vuelta', 'La revisamos de nuevo: vuelve al juego, con sus puntos.'],
        'it'      => ['La tua foto è tornata', "L'abbiamo ricontrollata: è di nuovo in gioco, con i suoi punti."],
        'pt-br'   => ['Sua foto voltou', 'Olhamos de novo: ela voltou pro jogo, com os pontos.'],
        'pt-pt'   => ['A tua foto voltou', 'Voltámos a ver: está de novo no jogo, com os pontos.'],
        'de'      => ['Dein Foto ist zurück', 'Wir haben nochmal geschaut: Es ist wieder im Spiel, mit seinen Punkten.'],
        'nl'      => ['Je foto is terug', 'We hebben opnieuw gekeken: hij doet weer mee, met zijn punten.'],
        'zh-hans' => ['你的照片恢复了', '我们重新看过了：它已回到游戏中，积分也恢复了。'],
        'zh-hant' => ['你的照片恢復了', '我們重新看過了：它已回到遊戲中，積分也恢復了。'],
        'ja'      => ['写真が戻りました', 'もう一度確認しました。ポイントと一緒にゲームに戻っています。'],
        'ko'      => ['사진이 돌아왔어요', '다시 확인했어요. 점수와 함께 게임에 돌아왔어요.'],
        'fil'     => ['Bumalik na ang photo mo', 'Tiningnan namin ulit: balik na ito sa laro, kasama ang points nito.'],
        'th'      => ['รูปของคุณกลับมาแล้ว', 'เราตรวจสอบอีกครั้งแล้ว รูปกลับมาอยู่ในเกมพร้อมคะแนน'],
        'id'      => ['Fotomu kembali', 'Kami cek lagi: fotomu kembali ke permainan, beserta poinnya.'],
        'hi'      => ['आपकी फ़ोटो वापस आ गई', 'हमने दोबारा देखा: यह अपने पॉइंट्स के साथ गेम में वापस है।'],
        'ru'      => ['Твоё фото вернулось', 'Мы проверили ещё раз: оно снова в игре, вместе с очками.'],
        'ar'      => ['عادت صورتك', 'راجعناها من جديد: عادت إلى اللعبة مع نقاطها.'],
    ];

    /** [title, body] in $locale (English when unknown). */
    public static function text(string $locale, string $reasonKey, bool $open): array
    {
        $t = self::T[$locale] ?? self::T['en'];
        $reason = $t['reasons'][$reasonKey] ?? self::T['en']['reasons'][$reasonKey] ?? $reasonKey;
        return [$t['title'], strtr($open ? $t['body'] : $t['body_closed'], ['{reason}' => $reason])];
    }

    /** Every locale has every key (tests). */
    public static function catalog(): array
    {
        return self::T;
    }

    private static function locale(string $userId): string
    {
        $stmt = Database::pdo()->prepare('SELECT locale FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $loc = strtolower((string) ($stmt->fetchColumn() ?: 'en'));
        return isset(self::T[$loc]) ? $loc : 'en';
    }

    private const T = [
        'en' => ['title' => 'Your photo was removed', 'body' => 'Reason: {reason}. You can post a new one today.', 'body_closed' => 'Reason: {reason}.',
            'reasons' => ['weapons' => 'Weapons or violence', 'nudity' => 'Nudity or sexual content', 'consent' => "Someone who didn't agree, or a child",
                'hate' => 'Hate or harassment', 'not_own' => 'Not your own photo', 'off_challenge' => "Doesn't match the challenge", 'other' => 'Other']],
        'fr' => ['title' => 'Ta photo a été retirée', 'body' => "Raison : {reason}. Tu peux en poster une nouvelle aujourd'hui.", 'body_closed' => 'Raison : {reason}.',
            'reasons' => ['weapons' => 'Armes ou violence', 'nudity' => 'Nudité ou contenu sexuel', 'consent' => "Une personne qui n'a pas donné son accord, ou un enfant",
                'hate' => 'Haine ou harcèlement', 'not_own' => "Ce n'est pas ta propre photo", 'off_challenge' => 'Ne correspond pas au défi', 'other' => 'Autre']],
        'vi' => ['title' => 'Ảnh của bạn đã bị gỡ', 'body' => 'Lý do: {reason}. Hôm nay bạn có thể đăng ảnh mới.', 'body_closed' => 'Lý do: {reason}.',
            'reasons' => ['weapons' => 'Vũ khí hoặc bạo lực', 'nudity' => 'Khỏa thân hoặc nội dung tình dục', 'consent' => 'Người chưa đồng ý, hoặc trẻ em',
                'hate' => 'Thù ghét hoặc quấy rối', 'not_own' => 'Không phải ảnh bạn tự chụp', 'off_challenge' => 'Không đúng thử thách', 'other' => 'Khác']],
        'es' => ['title' => 'Tu foto fue retirada', 'body' => 'Motivo: {reason}. Puedes publicar una nueva hoy.', 'body_closed' => 'Motivo: {reason}.',
            'reasons' => ['weapons' => 'Armas o violencia', 'nudity' => 'Desnudos o contenido sexual', 'consent' => 'Alguien que no dio su permiso, o un menor',
                'hate' => 'Odio o acoso', 'not_own' => 'No es tu propia foto', 'off_challenge' => 'No corresponde al reto', 'other' => 'Otro']],
        'it' => ['title' => 'La tua foto è stata rimossa', 'body' => 'Motivo: {reason}. Puoi pubblicarne una nuova oggi.', 'body_closed' => 'Motivo: {reason}.',
            'reasons' => ['weapons' => 'Armi o violenza', 'nudity' => 'Nudità o contenuti sessuali', 'consent' => 'Una persona che non ha dato il consenso, o un minore',
                'hate' => 'Odio o molestie', 'not_own' => 'Non è una tua foto', 'off_challenge' => 'Non corrisponde alla sfida', 'other' => 'Altro']],
        'pt-br' => ['title' => 'Sua foto foi removida', 'body' => 'Motivo: {reason}. Você pode postar uma nova hoje.', 'body_closed' => 'Motivo: {reason}.',
            'reasons' => ['weapons' => 'Armas ou violência', 'nudity' => 'Nudez ou conteúdo sexual', 'consent' => 'Alguém que não concordou, ou uma criança',
                'hate' => 'Ódio ou assédio', 'not_own' => 'Não é uma foto sua', 'off_challenge' => 'Não corresponde ao desafio', 'other' => 'Outro']],
        'pt-pt' => ['title' => 'A tua foto foi removida', 'body' => 'Motivo: {reason}. Podes publicar uma nova hoje.', 'body_closed' => 'Motivo: {reason}.',
            'reasons' => ['weapons' => 'Armas ou violência', 'nudity' => 'Nudez ou conteúdo sexual', 'consent' => 'Alguém que não deu autorização, ou uma criança',
                'hate' => 'Ódio ou assédio', 'not_own' => 'Não é uma foto tua', 'off_challenge' => 'Não corresponde ao desafio', 'other' => 'Outro']],
        'de' => ['title' => 'Dein Foto wurde entfernt', 'body' => 'Grund: {reason}. Du kannst heute ein neues posten.', 'body_closed' => 'Grund: {reason}.',
            'reasons' => ['weapons' => 'Waffen oder Gewalt', 'nudity' => 'Nacktheit oder sexuelle Inhalte', 'consent' => 'Jemand, der nicht zugestimmt hat, oder ein Kind',
                'hate' => 'Hass oder Belästigung', 'not_own' => 'Nicht dein eigenes Foto', 'off_challenge' => 'Passt nicht zur Challenge', 'other' => 'Anderes']],
        'nl' => ['title' => 'Je foto is verwijderd', 'body' => 'Reden: {reason}. Je kunt vandaag een nieuwe posten.', 'body_closed' => 'Reden: {reason}.',
            'reasons' => ['weapons' => 'Wapens of geweld', 'nudity' => 'Naakt of seksuele inhoud', 'consent' => 'Iemand die geen toestemming gaf, of een kind',
                'hate' => 'Haat of intimidatie', 'not_own' => 'Niet je eigen foto', 'off_challenge' => 'Past niet bij de challenge', 'other' => 'Anders']],
        'zh-hans' => ['title' => '你的照片已被移除', 'body' => '原因：{reason}。你今天可以重新发一张。', 'body_closed' => '原因：{reason}。',
            'reasons' => ['weapons' => '武器或暴力', 'nudity' => '裸露或色情内容', 'consent' => '未经同意的人，或儿童',
                'hate' => '仇恨或骚扰', 'not_own' => '不是你自己拍的照片', 'off_challenge' => '与挑战不符', 'other' => '其他']],
        'zh-hant' => ['title' => '你的照片已被移除', 'body' => '原因：{reason}。你今天可以重新發一張。', 'body_closed' => '原因：{reason}。',
            'reasons' => ['weapons' => '武器或暴力', 'nudity' => '裸露或色情內容', 'consent' => '未經同意的人，或兒童',
                'hate' => '仇恨或騷擾', 'not_own' => '不是你自己拍的照片', 'off_challenge' => '與挑戰不符', 'other' => '其他']],
        'ja' => ['title' => '写真が削除されました', 'body' => '理由：{reason}。今日は新しい写真を投稿できます。', 'body_closed' => '理由：{reason}。',
            'reasons' => ['weapons' => '武器や暴力', 'nudity' => 'ヌードや性的な内容', 'consent' => '同意していない人、または子ども',
                'hate' => '差別や嫌がらせ', 'not_own' => '自分で撮った写真ではない', 'off_challenge' => 'チャレンジに合っていない', 'other' => 'その他']],
        'ko' => ['title' => '사진이 삭제됐어요', 'body' => '사유: {reason}. 오늘 새 사진을 올릴 수 있어요.', 'body_closed' => '사유: {reason}.',
            'reasons' => ['weapons' => '무기 또는 폭력', 'nudity' => '노출 또는 성적인 콘텐츠', 'consent' => '동의하지 않은 사람 또는 어린이',
                'hate' => '혐오 또는 괴롭힘', 'not_own' => '직접 찍은 사진이 아님', 'off_challenge' => '챌린지와 맞지 않음', 'other' => '기타']],
        'fil' => ['title' => 'Inalis ang photo mo', 'body' => 'Dahilan: {reason}. Puwede kang mag-post ng bago ngayong araw.', 'body_closed' => 'Dahilan: {reason}.',
            'reasons' => ['weapons' => 'Armas o karahasan', 'nudity' => 'Kahubaran o sekswal na content', 'consent' => 'Taong hindi pumayag, o bata',
                'hate' => 'Pagkapoot o harassment', 'not_own' => 'Hindi sarili mong photo', 'off_challenge' => 'Hindi tugma sa challenge', 'other' => 'Iba pa']],
        'th' => ['title' => 'รูปของคุณถูกลบแล้ว', 'body' => 'เหตุผล: {reason} วันนี้คุณโพสต์รูปใหม่ได้', 'body_closed' => 'เหตุผล: {reason}',
            'reasons' => ['weapons' => 'อาวุธหรือความรุนแรง', 'nudity' => 'ภาพเปลือยหรือเนื้อหาทางเพศ', 'consent' => 'คนที่ไม่ได้ยินยอม หรือเด็ก',
                'hate' => 'ความเกลียดชังหรือการคุกคาม', 'not_own' => 'ไม่ใช่รูปที่คุณถ่ายเอง', 'off_challenge' => 'ไม่ตรงกับชาเลนจ์', 'other' => 'อื่นๆ']],
        'id' => ['title' => 'Fotomu dihapus', 'body' => 'Alasan: {reason}. Kamu bisa posting foto baru hari ini.', 'body_closed' => 'Alasan: {reason}.',
            'reasons' => ['weapons' => 'Senjata atau kekerasan', 'nudity' => 'Ketelanjangan atau konten seksual', 'consent' => 'Orang yang tidak setuju, atau anak-anak',
                'hate' => 'Kebencian atau pelecehan', 'not_own' => 'Bukan foto milikmu sendiri', 'off_challenge' => 'Tidak sesuai tantangan', 'other' => 'Lainnya']],
        'hi' => ['title' => 'आपकी फ़ोटो हटा दी गई', 'body' => 'वजह: {reason}। आज आप नई फ़ोटो पोस्ट कर सकते हैं।', 'body_closed' => 'वजह: {reason}।',
            'reasons' => ['weapons' => 'हथियार या हिंसा', 'nudity' => 'नग्नता या यौन सामग्री', 'consent' => 'कोई ऐसा व्यक्ति जिसने सहमति नहीं दी, या कोई बच्चा',
                'hate' => 'नफ़रत या उत्पीड़न', 'not_own' => 'आपकी अपनी फ़ोटो नहीं', 'off_challenge' => 'चैलेंज से मेल नहीं खाती', 'other' => 'अन्य']],
        'ru' => ['title' => 'Твоё фото удалено', 'body' => 'Причина: {reason}. Сегодня можно выложить новое.', 'body_closed' => 'Причина: {reason}.',
            'reasons' => ['weapons' => 'Оружие или насилие', 'nudity' => 'Нагота или сексуальный контент', 'consent' => 'Человек без согласия или ребёнок',
                'hate' => 'Ненависть или травля', 'not_own' => 'Не твоё фото', 'off_challenge' => 'Не подходит к челленджу', 'other' => 'Другое']],
        'ar' => ['title' => 'تمت إزالة صورتك', 'body' => 'السبب: {reason}. يمكنك نشر صورة جديدة اليوم.', 'body_closed' => 'السبب: {reason}.',
            'reasons' => ['weapons' => 'أسلحة أو عنف', 'nudity' => 'عُري أو محتوى جنسي', 'consent' => 'شخص لم يوافق، أو طفل',
                'hate' => 'كراهية أو تحرش', 'not_own' => 'ليست صورتك أنت', 'off_challenge' => 'لا تطابق التحدّي', 'other' => 'أخرى']],
    ];
}
