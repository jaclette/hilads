<?php

declare(strict_types=1);

/**
 * Launch Season "Notify me" (the Upcoming phase): a tap registers interest, no age / country /
 * rules yet (those come with the normal join once the season starts). When the season's first day
 * arrives, the cron sends ONE push to everyone who tapped it: "The Launch Season is live". A test
 * season only notifies its testers. The only push of the contest layer (ContestIsolationTest keeps
 * every other contest file push-free); it never touches the score. Writes contest_* tables only.
 * Second exception (2026-12-09, the owner's OK): the winner announcement, ONE push to the season's participants
 * when the winner is announced (Contest::announced: ended, confirmed, results_at come), never before.
 */
final class ContestNotify
{
    public const TYPE = 'contest_live';
    /** The winner announcement (2026-12-09): one push to the participants, once. */
    public const RESULTS_TYPE = 'contest_results';

    /** The announcement's body per locale (else English); its title is the season's name. */
    private const RESULTS_TEXT = [
        'en' => 'The winner is out. See who wins and where you finished.',
        'fr' => 'Le gagnant est connu. Découvre qui gagne et ta place finale.',
        'vi' => 'Đã có người chiến thắng. Xem ai thắng và bạn xếp thứ mấy.',
        'es' => 'Ya hay ganador. Mira quién gana y en qué puesto quedaste.',
        'it' => 'C\'è il vincitore. Scopri chi vince e la tua posizione finale.',
        'pt-br' => 'Já temos um vencedor. Veja quem ganhou e sua posição final.',
        'pt-pt' => 'Já há um vencedor. Vê quem ganhou e a tua posição final.',
        'de' => 'Der Gewinner steht fest. Sieh nach, wer gewinnt und auf welchem Platz du gelandet bist.',
        'nl' => 'De winnaar is bekend. Kijk wie er wint en op welke plek je eindigde.',
        'zh-hans' => '冠军揭晓！看看谁赢了，还有你的最终排名。',
        'zh-hant' => '冠軍揭曉！看看誰贏了，還有你的最終排名。',
        'ja' => '優勝者が決まりました。誰が勝ったか、あなたの最終順位をチェックしよう。',
        'ko' => '우승자가 나왔어요. 누가 이겼는지, 내 최종 순위를 확인해 보세요.',
        'fil' => 'May nanalo na. Tingnan kung sino ang nanalo at kung pang-ilan ka.',
        'th' => 'ประกาศผู้ชนะแล้ว ดูว่าใครชนะและคุณได้อันดับที่เท่าไร',
        'id' => 'Pemenangnya sudah diumumkan. Lihat siapa yang menang dan peringkatmu.',
        'hi' => 'विजेता घोषित हो गया है। देखो कौन जीता और तुम्हारी आख़िरी रैंक क्या रही।',
        'ru' => 'Победитель известен. Посмотри, кто выиграл и на каком ты месте.',
        'ar' => 'تم إعلان الفائز. شاهد من فاز وما هو ترتيبك النهائي.',
    ];

    /**
     * The reveal (2026-12-10, slice 2; the owner's third exception): [title, body if my guess was right, body otherwise,
     * the email's footer]. {answer} = "Vietnam 🇻🇳", {date} = the contest's start. Only to the "I'm in" taps.
     */
    public const REVEAL_TYPE = 'contest_reveal';
    private const REVEAL_TEXT = [
        'en' => ['It\'s {answer}', 'You guessed it! The contest starts {date}: one photo a day, the best player wins the trip.', 'The contest starts {date}: one photo a day, the best player wins the trip.', 'You tapped "I\'m in" to get the answer. One more email when the contest starts.'],
        'fr' => ['C\'est {answer} !', 'Tu avais deviné ! Le concours démarre le {date} : une photo par jour, le meilleur joueur gagne le voyage.', 'Le concours démarre le {date} : une photo par jour, le meilleur joueur gagne le voyage.', 'Tu as touché « J\'en suis » pour avoir la réponse. Encore un e-mail au lancement du concours.'],
        'vi' => ['Đó là {answer}', 'Bạn đoán đúng rồi! Cuộc thi bắt đầu {date}: mỗi ngày một ảnh, người chơi giỏi nhất thắng chuyến đi.', 'Cuộc thi bắt đầu {date}: mỗi ngày một ảnh, người chơi giỏi nhất thắng chuyến đi.', 'Bạn đã chạm "Mình tham gia" để nhận đáp án. Thêm một email khi cuộc thi bắt đầu.'],
        'es' => ['¡Es {answer}!', '¡Acertaste! El concurso empieza el {date}: una foto al día, el mejor jugador gana el viaje.', 'El concurso empieza el {date}: una foto al día, el mejor jugador gana el viaje.', 'Tocaste "Me apunto" para recibir la respuesta. Un correo más cuando empiece el concurso.'],
        'it' => ['È {answer}!', 'Hai indovinato! Il concorso parte il {date}: una foto al giorno, il giocatore migliore vince il viaggio.', 'Il concorso parte il {date}: una foto al giorno, il giocatore migliore vince il viaggio.', 'Hai toccato "Ci sono" per ricevere la risposta. Un\'altra email all\'inizio del concorso.'],
        'pt-br' => ['É {answer}!', 'Você acertou! O concurso começa em {date}: uma foto por dia, o melhor jogador ganha a viagem.', 'O concurso começa em {date}: uma foto por dia, o melhor jogador ganha a viagem.', 'Você tocou em "Estou dentro" para receber a resposta. Mais um e-mail quando o concurso começar.'],
        'pt-pt' => ['É {answer}!', 'Acertaste! O concurso começa a {date}: uma foto por dia, o melhor jogador ganha a viagem.', 'O concurso começa a {date}: uma foto por dia, o melhor jogador ganha a viagem.', 'Tocaste em "Estou dentro" para receber a resposta. Mais um e-mail quando o concurso começar.'],
        'de' => ['Es ist {answer}!', 'Richtig getippt! Der Wettbewerb startet am {date}: ein Foto pro Tag, der beste Spieler gewinnt die Reise.', 'Der Wettbewerb startet am {date}: ein Foto pro Tag, der beste Spieler gewinnt die Reise.', 'Du hast auf "Ich bin dabei" getippt, um die Antwort zu bekommen. Noch eine E-Mail zum Start des Wettbewerbs.'],
        'nl' => ['Het is {answer}!', 'Goed geraden! De wedstrijd start op {date}: één foto per dag, de beste speler wint de reis.', 'De wedstrijd start op {date}: één foto per dag, de beste speler wint de reis.', 'Je tikte op "Ik doe mee" voor het antwoord. Nog één e-mail als de wedstrijd start.'],
        'zh-hans' => ['答案是{answer}', '你猜对了！比赛 {date} 开始：每天一张照片，表现最好的玩家赢得旅行。', '比赛 {date} 开始：每天一张照片，表现最好的玩家赢得旅行。', '你点了“我要参加”来获取答案。比赛开始时还会再发一封邮件。'],
        'zh-hant' => ['答案是{answer}', '你猜對了！比賽 {date} 開始：每天一張照片，表現最好的玩家贏得旅行。', '比賽 {date} 開始：每天一張照片，表現最好的玩家贏得旅行。', '你點了「我要參加」來獲取答案。比賽開始時還會再寄一封郵件。'],
        'ja' => ['答えは{answer}', '大当たり！コンテストは{date}スタート：1日1枚の写真で、いちばんのプレイヤーが旅行を獲得。', 'コンテストは{date}スタート：1日1枚の写真で、いちばんのプレイヤーが旅行を獲得。', '答えを受け取るために「参加する」をタップしました。コンテスト開始時にもう1通お送りします。'],
        'ko' => ['정답은 {answer}', '맞혔어요! 콘테스트는 {date}에 시작해요: 하루 한 장의 사진, 최고의 플레이어가 여행을 받아요.', '콘테스트는 {date}에 시작해요: 하루 한 장의 사진, 최고의 플레이어가 여행을 받아요.', '정답을 받으려고 "참가할래요"를 탭했어요. 콘테스트가 시작될 때 이메일을 한 번 더 보내요.'],
        'fil' => ['{answer} ang sagot!', 'Tama ang hula mo! Magsisimula ang contest sa {date}: isang litrato bawat araw, ang pinakamahusay na player ang mananalo ng biyahe.', 'Magsisimula ang contest sa {date}: isang litrato bawat araw, ang pinakamahusay na player ang mananalo ng biyahe.', 'Nag-tap ka ng "Kasali ako" para makuha ang sagot. Isa pang email kapag nagsimula ang contest.'],
        'th' => ['คำตอบคือ{answer}', 'ทายถูก! การประกวดเริ่ม{date}: ถ่ายวันละหนึ่งรูป ผู้เล่นที่ดีที่สุดได้ทริป', 'การประกวดเริ่ม{date}: ถ่ายวันละหนึ่งรูป ผู้เล่นที่ดีที่สุดได้ทริป', 'คุณแตะ "ฉันเข้าร่วม" เพื่อรับคำตอบ เราจะส่งอีเมลอีกฉบับเมื่อการประกวดเริ่ม'],
        'id' => ['Jawabannya {answer}!', 'Tebakanmu benar! Kontes dimulai {date}: satu foto sehari, pemain terbaik memenangkan perjalanannya.', 'Kontes dimulai {date}: satu foto sehari, pemain terbaik memenangkan perjalanannya.', 'Kamu mengetuk "Aku ikut" untuk dapat jawabannya. Satu email lagi saat kontes dimulai.'],
        'hi' => ['जवाब है {answer}', 'तुम्हारा अंदाज़ा सही निकला! प्रतियोगिता {date} से शुरू: रोज़ एक फ़ोटो, सबसे अच्छा खिलाड़ी यात्रा जीतेगा।', 'प्रतियोगिता {date} से शुरू: रोज़ एक फ़ोटो, सबसे अच्छा खिलाड़ी यात्रा जीतेगा।', 'तुमने जवाब पाने के लिए "मैं शामिल हूँ" पर टैप किया था। प्रतियोगिता शुरू होने पर एक और ईमेल आएगा।'],
        'ru' => ['Это {answer}!', 'Ты угадал! Конкурс стартует {date}: одно фото в день, лучший игрок выигрывает поездку.', 'Конкурс стартует {date}: одно фото в день, лучший игрок выигрывает поездку.', 'Ты нажал «Я в деле», чтобы узнать ответ. Ещё одно письмо придёт в день старта конкурса.'],
        'ar' => ['إنها {answer}', 'خمّنت صحيحًا! تبدأ المسابقة في {date}: صورة واحدة يوميًا، وأفضل لاعب يربح الرحلة.', 'تبدأ المسابقة في {date}: صورة واحدة يوميًا، وأفضل لاعب يربح الرحلة.', 'ضغطت "أنا مشارك" لتعرف الإجابة. سنرسل بريدًا آخر عند بدء المسابقة.'],
    ];

    /** The reveal notice: [title, body, email footer]. $right null = unknown (an email-only guest). */
    public static function revealText(?string $locale, string $answer, string $date, ?bool $right): array
    {
        $l = DailyI18n::normalize($locale);
        [$title, $yes, $other, $foot] = self::REVEAL_TEXT[$l] ?? self::REVEAL_TEXT['en'];
        $f = static fn(string $s): string => strtr($s, ['{answer}' => $answer, '{date}' => $date]);
        return [$f($title), $f($right === true ? $yes : $other), $foot];
    }

    /** The announcement: [title, body]. */
    public static function resultsText(?string $locale, string $seasonName): array
    {
        $l = DailyI18n::normalize($locale);
        $name = trim($seasonName);
        return [$name !== '' ? $name : 'Launch Trip', self::RESULTS_TEXT[$l] ?? self::RESULTS_TEXT['en']];
    }

    /** [title, body] per locale (else English). "Launch Trip" is replaced by the season's Name (one campaign name, critique 2026-11-29). */
    private const TEXT = [
        'en' => ['The Launch Trip has started ✈️', 'Join the race today, then play the daily challenge: finish first in the final week to win the trip.'],
        'fr' => ['Le Launch Trip a commencé ✈️', 'Rejoins la course aujourd\'hui, puis joue le défi du jour : finis premier de la semaine finale pour gagner le voyage.'],
        'vi' => ['Launch Trip đã bắt đầu ✈️', 'Tham gia cuộc đua hôm nay, rồi chơi thử thách mỗi ngày: dẫn đầu tuần cuối để thắng chuyến đi.'],
        'es' => ['El Launch Trip ha empezado ✈️', 'Únete hoy a la carrera y juega el reto diario: termina primero en la semana final y gana el viaje.'],
        'it' => ['Il Launch Trip è iniziato ✈️', 'Entra oggi in gara, poi gioca la sfida del giorno: arriva primo nella settimana finale e vinci il viaggio.'],
        'pt-br' => ['O Launch Trip começou ✈️', 'Entre na corrida hoje e jogue o desafio diário: termine em primeiro na semana final e ganhe a viagem.'],
        'pt-pt' => ['O Launch Trip começou ✈️', 'Entra hoje na corrida e joga o desafio diário: termina em primeiro na semana final e ganha a viagem.'],
        'de' => ['Der Launch Trip hat begonnen ✈️', 'Steig heute ins Rennen ein und spiel dann die tägliche Challenge: Werde Erster der Finalwoche und gewinne die Reise.'],
        'nl' => ['De Launch Trip is begonnen ✈️', 'Doe vandaag mee aan de race en speel daarna de dagelijkse challenge: eindig als eerste in de finaleweek en win de reis.'],
        'zh-hans' => ['Launch Trip 开始啦 ✈️', '今天就加入比赛，然后每天玩挑战：拿下决赛周第 1 名，赢取这趟旅行。'],
        'zh-hant' => ['Launch Trip 開始囉 ✈️', '今天就加入比賽，然後每天玩挑戰：拿下決賽週第 1 名，贏得這趟旅行。'],
        'ja' => ['Launch Trip がスタート ✈️', '今日レースに参加して、毎日のチャレンジをプレイしよう：ファイナルウィークで1位になって旅行をゲット。'],
        'ko' => ['Launch Trip이 시작됐어요 ✈️', '오늘 레이스에 참가하고 매일 챌린지를 플레이하세요: 파이널 위크 1위가 여행을 차지해요.'],
        'fil' => ['Nagsimula na ang Launch Trip ✈️', 'Sumali sa race ngayon, tapos laruin ang daily challenge: manguna sa final week para manalo ng trip.'],
        'th' => ['Launch Trip เริ่มแล้ว ✈️', 'เข้าร่วมการแข่งขันวันนี้ แล้วเล่นชาเลนจ์รายวัน: เป็นอันดับ 1 ของสัปดาห์สุดท้ายเพื่อคว้าทริปนี้'],
        'id' => ['Launch Trip sudah dimulai ✈️', 'Ikut balapan hari ini, lalu mainkan tantangan harian: jadilah yang pertama di minggu final untuk memenangkan perjalanannya.'],
        'hi' => ['Launch Trip शुरू हो गया ✈️', 'आज ही रेस में शामिल हों, फिर रोज़ का चैलेंज खेलें: फ़ाइनल वीक में पहले स्थान पर रहकर ट्रिप जीतें।'],
        'ru' => ['Launch Trip начался ✈️', 'Присоединяйся к гонке сегодня и играй в ежедневный челлендж: займи первое место в финальной неделе и выиграй поездку.'],
        'ar' => ['بدأ Launch Trip ✈️', 'انضم إلى السباق اليوم، ثم العب التحدي اليومي: كن الأول في الأسبوع الأخير لتفوز بالرحلة.'],
    ];

    /** The email's button and footer line per locale (web visitors who left their email). */
    private const EMAIL = [
        'en' => ['Open Hilads', 'You asked us to tell you when it starts. This is the last email about it.'],
        'fr' => ['Ouvrir Hilads', 'Tu as demandé à être prévenu du lancement. C\'est le dernier e-mail à ce sujet.'],
        'vi' => ['Mở Hilads', 'Bạn đã yêu cầu được báo khi bắt đầu. Đây là email cuối cùng về việc này.'],
        'es' => ['Abrir Hilads', 'Pediste que te avisáramos cuando empezara. Es el último correo sobre esto.'],
        'it' => ['Apri Hilads', 'Hai chiesto di essere avvisato all\'inizio. È l\'ultima email su questo.'],
        'pt-br' => ['Abrir o Hilads', 'Você pediu para ser avisado quando começasse. Este é o último e-mail sobre isso.'],
        'pt-pt' => ['Abrir o Hilads', 'Pediste para ser avisado quando começasse. Este é o último e-mail sobre isso.'],
        'de' => ['Hilads öffnen', 'Du wolltest beim Start Bescheid bekommen. Das ist die letzte E-Mail dazu.'],
        'nl' => ['Open Hilads', 'Je vroeg om een seintje bij de start. Dit is de laatste e-mail hierover.'],
        'zh-hans' => ['打开 Hilads', '你要求在开始时通知你。这是关于此事的最后一封邮件。'],
        'zh-hant' => ['打開 Hilads', '你要求在開始時通知你。這是關於此事的最後一封郵件。'],
        'ja' => ['Hilads を開く', '開始時のお知らせをご希望いただいたため、お送りしています。この件のメールはこれで最後です。'],
        'ko' => ['Hilads 열기', '시작할 때 알려 달라고 요청하셨어요. 이 건에 관한 마지막 이메일이에요.'],
        'fil' => ['Buksan ang Hilads', 'Hiniling mong sabihan ka kapag nagsimula na. Ito na ang huling email tungkol dito.'],
        'th' => ['เปิด Hilads', 'คุณขอให้แจ้งเมื่อเริ่ม นี่คืออีเมลฉบับสุดท้ายเกี่ยวกับเรื่องนี้'],
        'id' => ['Buka Hilads', 'Kamu minta diberi tahu saat dimulai. Ini email terakhir tentang hal ini.'],
        'hi' => ['Hilads खोलें', 'आपने शुरू होने पर बताने को कहा था। इसके बारे में यह आख़िरी ईमेल है।'],
        'ru' => ['Открыть Hilads', 'Ты просил сообщить о старте. Это последнее письмо об этом.'],
        'ar' => ['افتح Hilads', 'طلبت أن نخبرك عند البدء. هذه آخر رسالة بهذا الشأن.'],
    ];

    /**
     * "I'm in" from a signed-in user. $emailOk: the tap was made under the line "We'll send you a notification and
     * one email on start day" (apps from 2026-12-07 send emailOk: true); that is the consent for that ONE email,
     * never used for anything else. An older app's tap (no line shown) gets the push only.
     * Returns true when this tap is new (the apps' contest_preregistered event).
     */
    public static function register(int $seasonId, string $userId, bool $emailOk = false, array $origin = []): bool
    {
        $pdo = Database::pdo();
        $ins = $pdo->prepare("INSERT INTO contest_interest (season_id, user_id, email_ok, country, platform, utm, surface) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING");
        $ins->execute([$seasonId, $userId, $emailOk ? 'true' : 'false', $origin['country'] ?? null, $origin['platform'] ?? null, $origin['utm'] ?? null, $origin['surface'] ?? null]);
        if ($ins->rowCount() === 1) return true;
        if ($emailOk) {
            $pdo->prepare("UPDATE contest_interest SET email_ok = true WHERE season_id = ? AND user_id = ? AND NOT email_ok AND email_sent_at IS NULL AND email_unsubscribed_at IS NULL")
                ->execute([$seasonId, $userId]);
        }
        return false;
    }

    public static function isRegistered(int $seasonId, string $userId): bool
    {
        $st = Database::pdo()->prepare("SELECT 1 FROM contest_interest WHERE season_id = ? AND user_id = ?");
        $st->execute([$seasonId, $userId]);
        return (bool) $st->fetchColumn();
    }

    /** "Notify me" from an app guest (no account): its device's push token is found by guest_id at the start. */
    public static function registerGuest(int $seasonId, string $guestId, ?string $locale, array $origin = []): bool
    {
        $st = Database::pdo()->prepare("INSERT INTO contest_interest_guest (season_id, guest_id, locale, country, platform, utm, surface, city, device, os, referrer, ip_hash)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                                  ON CONFLICT (season_id, guest_id) WHERE guest_id IS NOT NULL DO NOTHING");
        $st->execute([$seasonId, $guestId, $locale, $origin['country'] ?? null, $origin['platform'] ?? null, $origin['utm'] ?? null, $origin['surface'] ?? null,
                      ...self::details($origin)]);
        return $st->rowCount() === 1;
    }

    /** "Notify me" from the web: the email, sent once with Resend when the race starts. */
    public static function registerEmail(int $seasonId, string $email, ?string $locale, array $origin = []): bool
    {
        // web_guest_id: this browser's guest id, which links the email to the browser's web guess (Admin, 2026-12-10).
        $st = Database::pdo()->prepare("INSERT INTO contest_interest_guest (season_id, email, locale, country, platform, utm, web_guest_id, surface, city, device, os, referrer, ip_hash)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                                  ON CONFLICT (season_id, lower(email)) WHERE email IS NOT NULL DO NOTHING");
        $st->execute([$seasonId, mb_strtolower(trim($email)), $locale, $origin['country'] ?? null, $origin['platform'] ?? 'web', $origin['utm'] ?? null, $origin['guestId'] ?? null, $origin['surface'] ?? 'web',
                      ...self::details($origin)]);
        return $st->rowCount() === 1;
    }

    /**
     * Where an "I'm in" or a guess comes from (Admin's stats, 2026-12-10): {country (CF-IPCountry), platform (X-Platform,
     * null when unknown), utm (the campaign tags a web visitor sent: utm_source / medium / campaign / content / term, as
     * JSON, or null)}. Never an IP.
     */
    public static function origin(array $body = []): array
    {
        $p = Request::platform();
        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $k) {
            $v = $body['utm'][$k] ?? null;
            if (is_string($v) && ($v = trim($v)) !== '') $utm[$k] = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $v), 0, 100);
        }
        // Where it happened (2026-12-09): the app from its platform; on the web the page says join (/join, or the visit a
        // /join button opened) or web (hilads.live); anything else = web.
        $surface = match ($p) { 'ios', 'android' => 'app', 'web' => ($body['surface'] ?? null) === 'join' ? 'join' : 'web', default => null };
        [$device, $os] = self::device($p, $body['device'] ?? null, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        return ['country' => Request::country(), 'platform' => $p === 'unknown' ? null : $p, 'surface' => $surface,
                'utm' => $utm ? json_encode($utm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                // The guest list in Admin (2026-12-10): approximate city (CF-IPCity), device type + OS, the referring site.
                'city' => Request::city(), 'device' => $device, 'os' => $os, 'referrer' => self::referrerHost($body['referrer'] ?? null),
                'ipHash' => class_exists('Invites') ? Invites::ipHash() : null];
    }

    /** [city, device, os, referrer, ip_hash] of an origin, for contest_interest_guest. */
    private static function details(array $o): array
    {
        return [$o['city'] ?? null, $o['device'] ?? null, $o['os'] ?? null, $o['referrer'] ?? null, $o['ipHash'] ?? null];
    }

    /**
     * [device type, OS] (2026-12-10): phone | tablet | desktop, and "iOS 18.2" / "Android 14" / "macOS" / "Windows"... From
     * the app's {type, os} on ios / android (os: iOS's version, Android's API level), else from the browser's User-Agent,
     * which is never stored. [null, null] when unknown. Pure.
     */
    public static function device(string $platform, mixed $app, string $ua): array
    {
        if ($platform === 'ios' || $platform === 'android') {
            $type = is_array($app) && in_array($app['type'] ?? null, ['phone', 'tablet'], true) ? $app['type'] : null;
            $v = is_array($app) && is_scalar($app['os'] ?? null) && preg_match('/^\d{1,3}(\.\d{1,3}){0,2}$/', (string) $app['os']) ? (string) $app['os'] : null;
            $os = $platform === 'ios' ? 'iOS' . ($v !== null ? " {$v}" : '') : 'Android' . ($v !== null ? " (API {$v})" : '');
            return [$type, $os];
        }
        if ($ua === '') return [null, null];
        if (preg_match('/iPad.*? OS (\d+)[_.](\d+)/', $ua, $m)) return ['tablet', "iOS {$m[1]}.{$m[2]}"];
        if (preg_match('/iPhone.*? OS (\d+)[_.](\d+)/', $ua, $m)) return ['phone', "iOS {$m[1]}.{$m[2]}"];
        if (preg_match('/Android (\d+(?:\.\d+)?)/', $ua, $m)) return [str_contains($ua, 'Mobile') ? 'phone' : 'tablet', "Android {$m[1]}"];
        if (str_contains($ua, 'Windows NT')) return ['desktop', 'Windows'];
        if (str_contains($ua, 'CrOS')) return ['desktop', 'ChromeOS'];
        if (str_contains($ua, 'Mac OS X')) return ['desktop', 'macOS'];
        if (str_contains($ua, 'Linux')) return ['desktop', 'Linux'];
        return [null, null];
    }

    /** The referring site's host only ("reddit.com"), never a path or query; null for none or hilads itself. Pure. */
    public static function referrerHost(mixed $v): ?string
    {
        if (!is_string($v) || ($v = trim($v)) === '') return null;
        $host = str_contains($v, '://') ? (string) parse_url($v, PHP_URL_HOST) : $v;
        $host = strtolower(preg_replace('/^www\./i', '', $host));
        if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host) || strlen($host) > 100) return null;
        return preg_match('/(^|\.)hilads\.live$/', $host) ? null : $host;
    }

    /** A plausible email (one @, a dot in the domain, no spaces, at most 254 chars). */
    public static function validEmail(string $email): bool
    {
        $email = trim($email);
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function count(int $seasonId): int
    {
        $c = self::counts($seasonId);
        return $c['users'] + $c['webEmails'] + $c['appGuests'];
    }

    /** Admin › Launch Season's "I'm in": signed-in users (of which the start-day email can go to), web visitors with an email, app guests (push only). */
    public static function counts(int $seasonId): array
    {
        $st = Database::pdo()->prepare("
            SELECT (SELECT COUNT(*) FROM contest_interest WHERE season_id = :s) AS users,
                   (SELECT COUNT(*) FROM contest_interest ci JOIN users u ON u.id = ci.user_id
                     WHERE ci.season_id = :s AND ci.email_ok AND ci.email_unsubscribed_at IS NULL
                       AND u.email IS NOT NULL AND u.email_verified_at IS NOT NULL AND u.deleted_at IS NULL) AS user_emails,
                   (SELECT COUNT(*) FROM contest_interest_guest WHERE season_id = :s AND email IS NOT NULL) AS web_emails,
                   (SELECT COUNT(*) FROM contest_interest_guest WHERE season_id = :s AND email IS NULL) AS app_guests
        ");
        $st->execute(['s' => $seasonId]);
        $r = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['users' => (int) ($r['users'] ?? 0), 'userEmails' => (int) ($r['user_emails'] ?? 0),
                'webEmails' => (int) ($r['web_emails'] ?? 0), 'appGuests' => (int) ($r['app_guests'] ?? 0)];
    }

    /**
     * The start-day email's one-click unsubscribe (the link and List-Unsubscribe-Post): a signed-in user's row stops
     * the email (the push stays), a web visitor's row is deleted (the email was all it held). False for an unknown token.
     */
    public static function unsubscribe(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) return false;
        $pdo = Database::pdo();
        $u = $pdo->prepare("UPDATE contest_interest SET email_ok = false, email_unsubscribed_at = coalesce(email_unsubscribed_at, now()) WHERE email_token = ?");
        $u->execute([$token]);
        if ($u->rowCount() > 0) return true;
        $g = $pdo->prepare("DELETE FROM contest_interest_guest WHERE email_token = ? AND email IS NOT NULL");
        $g->execute([$token]);
        return $g->rowCount() > 0;
    }

    public static function unsubscribeUrl(string $token): string
    {
        return rtrim(getenv('API_PUBLIC_URL') ?: 'https://api.hilads.live', '/') . '/api/v1/contest/unsubscribe?t=' . $token;
    }

    /** The unsubscribe page's line per locale. */
    public const UNSUBSCRIBED = [
        'en' => "Done. You won't get this email.",
        'fr' => 'C\'est fait. Tu ne recevras pas cet email.',
        'vi' => 'Xong. Bạn sẽ không nhận email này.',
        'es' => 'Hecho. No recibirás este email.',
        'it' => 'Fatto. Non riceverai questa email.',
        'pt-br' => 'Pronto. Você não vai receber este e-mail.',
        'pt-pt' => 'Feito. Não vais receber este email.',
        'de' => 'Erledigt. Du bekommst diese E-Mail nicht.',
        'nl' => 'Klaar. Je krijgt deze e-mail niet.',
        'zh-hans' => '好了，你不会收到这封邮件。',
        'zh-hant' => '好了，你不會收到這封郵件。',
        'ja' => '完了しました。このメールは届きません。',
        'ko' => '완료됐어요. 이 이메일은 받지 않아요.',
        'fil' => 'Tapos na. Hindi mo matatanggap ang email na ito.',
        'th' => 'เรียบร้อย คุณจะไม่ได้รับอีเมลนี้',
        'id' => 'Selesai. Kamu tidak akan menerima email ini.',
        'hi' => 'हो गया। आपको यह ईमेल नहीं मिलेगा।',
        'ru' => 'Готово. Ты не получишь это письмо.',
        'ar' => 'تم. لن تصلك هذه الرسالة.',
    ];

    /**
     * The start-day push and email: [title, body]. $lastJoin (Contest::lastJoinDate): "Join by <date> to be able to win."
     * is added to the body; without one (no final-week requirement, or nobody can make it) that sentence is left out.
     */
    public static function text(?string $locale, ?string $name = null, ?string $lastJoin = null): array
    {
        $l = DailyI18n::normalize($locale);
        [$title, $body] = self::TEXT[$l] ?? self::TEXT['en'];
        $name = trim((string) $name);
        if ($lastJoin !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastJoin)) {
            $body .= ' ' . str_replace('{{date}}', self::shortDate($lastJoin, $l), self::JOIN_BY[$l] ?? self::JOIN_BY['en']);
        }
        return [$name !== '' ? str_replace('Launch Trip', $name, $title) : $title, $body];
    }

    /** The season's last day to join and still win, for the start-day text; null when there is none or it is before the start. */
    public static function deadline(array $season): ?string
    {
        $last = Contest::lastJoinDate($season);
        return $last !== null && $last >= (string) $season['start_date'] ? $last : null;
    }

    /** "Join by {{date}} to be able to win." per locale (the apps' contest.joinBy), added when the season has a last day to join. */
    private const JOIN_BY = [
        'ar' => 'انضم بحلول {{date}} لتتمكن من الفوز.',
        'de' => 'Mach bis zum {{date}} mit, um gewinnen zu können.',
        'en' => 'Join by {{date}} to be able to win.',
        'es' => 'Únete a más tardar el {{date}} para poder ganar.',
        'fil' => 'Sumali hanggang {{date}} para may tsansang manalo.',
        'fr' => 'Rejoins la course d\'ici le {{date}} pour pouvoir gagner.',
        'hi' => 'जीत सकने के लिए {{date}} तक जुड़ें।',
        'id' => 'Gabung paling lambat {{date}} agar bisa menang.',
        'it' => 'Entra entro il {{date}} per poter vincere.',
        'ja' => '優勝を狙うなら{{date}}までに参加しよう。',
        'ko' => '우승하려면 {{date}}까지 참가하세요.',
        'nl' => 'Doe uiterlijk {{date}} mee om te kunnen winnen.',
        'pt-br' => 'Entre até {{date}} para poder ganhar.',
        'pt-pt' => 'Entra até {{date}} para poderes ganhar.',
        'ru' => 'Присоединяйся до {{date}} включительно, чтобы иметь шанс на победу.',
        'th' => 'เข้าร่วมภายใน {{date}} เพื่อมีสิทธิ์ชนะ',
        'vi' => 'Tham gia muộn nhất vào {{date}} để có thể thắng.',
        'zh-hans' => '最晚于 {{date}} 加入，才有机会获胜。',
        'zh-hant' => '最晚於 {{date}} 加入，才有機會獲勝。',
    ];

    /** Month names for the deadline (the server has no intl extension); pt-br / pt-pt share 'pt'. */
    private const MONTHS = [
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'fr' => ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'],
        'es' => ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
        'it' => ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'],
        'pt' => ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'],
        'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        'nl' => ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'],
        'fil' => ['Enero', 'Pebrero', 'Marso', 'Abril', 'Mayo', 'Hunyo', 'Hulyo', 'Agosto', 'Setyembre', 'Oktubre', 'Nobyembre', 'Disyembre'],
        'th' => ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'],
        'id' => ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'],
        'hi' => ['जनवरी', 'फ़रवरी', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुलाई', 'अगस्त', 'सितंबर', 'अक्टूबर', 'नवंबर', 'दिसंबर'],
        'ru' => ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
        'ar' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
    ];

    /** A day as the reader writes it: "15 January", "15 janvier", "15. Januar", "1月15日", "ngày 15 tháng 1"… */
    public static function shortDate(string $ymd, ?string $locale): string
    {
        $l = DailyI18n::normalize($locale);
        $t = strtotime($ymd . ' 12:00:00 UTC');
        $d = (int) gmdate('j', $t);
        $m = (int) gmdate('n', $t);
        $name = static fn(string $k): string => self::MONTHS[$k][$m - 1];
        // The first of the month as an ordinal where the language writes it so (2026-12-10): "1er février", "1º febbraio".
        if ($d === 1 && $l === 'fr') return '1er ' . $name('fr');
        if ($d === 1 && $l === 'it') return '1º ' . $name('it');
        if ($d === 1 && $l === 'pt-br') return '1º de ' . $name('pt');
        return match ($l) {
            'zh-hans', 'zh-hant', 'ja' => "{$m}月{$d}日",
            'ko'                       => "{$m}월 {$d}일",
            'vi'                       => "ngày {$d} tháng {$m}",
            'de'                       => "{$d}. " . $name('de'),
            'es', 'pt-br', 'pt-pt'     => "{$d} de " . $name($l === 'es' ? 'es' : 'pt'),
            'fil'                      => $name('fil') . " {$d}",
            default                    => "{$d} " . $name(isset(self::MONTHS[$l]) ? $l : 'en'),
        };
    }


    /**
     * The cron: every published, unpaused season whose first day has come (and not ended) and
     * whose live push hasn't gone out sends it once (claimed atomically, so overlapping ticks
     * can't double-send). Returns the number of pushes sent.
     */
    public static function dispatchLive(): int
    {
        $pdo   = Database::pdo();
        $today = DailyClock::currentDate();
        $sent  = 0;
        $due = $pdo->prepare("SELECT id, name, is_test, start_date, final_week_start, final_week_min_photos FROM contest_seasons
                              WHERE status = 'running' AND NOT paused AND live_notified_at IS NULL AND start_date <= ? AND end_date >= ?");
        $due->execute([$today, $today]);
        foreach ($due->fetchAll(\PDO::FETCH_ASSOC) as $s) {
            $claim = $pdo->prepare("UPDATE contest_seasons SET live_notified_at = now() WHERE id = ? AND live_notified_at IS NULL RETURNING id");
            $claim->execute([$s['id']]);
            if (!$claim->fetchColumn()) continue;
            // A test season: its testers only (the season is invisible to anyone else anyway).
            $who = $pdo->prepare("SELECT ci.user_id, u.locale, ci.email_token,
                                         (ci.email_ok AND ci.email_unsubscribed_at IS NULL AND ci.email_sent_at IS NULL AND u.email IS NOT NULL
                                          AND u.email_verified_at IS NOT NULL AND u.email_bounced_at IS NULL AND u.deleted_at IS NULL AND NOT coalesce(u.is_review, false)) AS email_ok, u.email
                                  FROM contest_interest ci JOIN users u ON u.id = ci.user_id
                                  WHERE ci.season_id = ?" . ($s['is_test'] ? " AND EXISTS (SELECT 1 FROM contest_testers t WHERE t.season_id = ci.season_id AND t.user_id = ci.user_id)" : ''));
            $who->execute([$s['id']]);
            foreach ($who->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                [$title, $body] = self::text($r['locale'] ?? null, $s['name'], self::deadline($s));
                try {
                    self::bell((string) $r['user_id'], self::TYPE, $title, $body,
                        ['deepLink' => '/contest', 'seasonId' => (int) $s['id']], $r['locale'] ?? null);
                    $sent++;
                } catch (\Throwable $e) {
                    error_log('[contest-live] push failed for user=' . $r['user_id'] . ' err=' . $e->getMessage());
                }
                // The one start-day email, only for a confirmed email whose tap was made under the consent line.
                if (DailyProofRepository::bool($r['email_ok'])) {
                    $mark = $pdo->prepare("UPDATE contest_interest SET email_sent_at = now() WHERE season_id = ? AND user_id = ? AND email_sent_at IS NULL RETURNING 1");
                    $mark->execute([$s['id'], $r['user_id']]);
                    if ($mark->fetchColumn()) {
                        try {
                            $sent += self::sendEmail((string) $r['email'], $r['locale'] ?? null, $title, $body, (string) $r['email_token']) ? 1 : 0;
                        } catch (\Throwable $e) {
                            error_log('[contest-live] email failed for user=' . $r['user_id'] . ' err=' . $e->getMessage());
                        }
                    }
                }
            }
            $sent += self::dispatchGuests((int) $s['id'], (bool) $s['is_test'], (string) $s['name'], self::deadline($s));
            error_log('[contest-live] season ' . $s['id'] . ': ' . $sent . ' push(es) / email(s)');
        }
        return $sent;
    }

    /**
     * The cron, 2026-12-10 (slice 2, the owner's third exception): the teaser's reveal. A published season whose answer is
     * confirmed and whose reveal time has come sends ONE notice to every "I'm in" tap (accounts: the bell + push, and the
     * email when they consented under the line; app guests: their device; web guests: their email), right or not, and
     * nobody else (claimed atomically per season and per row). Returns the number sent.
     */
    public static function dispatchReveal(): int
    {
        $pdo  = Database::pdo();
        $sent = 0;
        $due  = $pdo->query("SELECT id FROM contest_seasons WHERE status = 'running' AND NOT paused AND teaser_on AND teaser_answer IS NOT NULL
                             AND teaser_answer_confirmed_at IS NOT NULL AND teaser_reveal_at <= now() AND reveal_notified_at IS NULL");
        foreach ($due->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $s = Contest::season((int) $id);
            if ($s === null || !ContestTeaser::revealed($s)) continue;
            $claim = $pdo->prepare("UPDATE contest_seasons SET reveal_notified_at = now() WHERE id = ? AND reveal_notified_at IS NULL RETURNING id");
            $claim->execute([$s['id']]);
            if (!$claim->fetchColumn()) continue;
            $text = static function (?string $locale, ?bool $right) use ($s): array {
                $l = DailyI18n::normalize($locale);
                $a = ContestTeaser::answer($s, $l);
                return self::revealText($l, trim(($a['label'] ?? '') . ' ' . ($a['emoji'] ?? '')), self::shortDate((string) $s['start_date'], $l), $right);
            };
            $who = $pdo->prepare("SELECT ci.user_id, u.locale, ci.email_token, g.option_key, u.email,
                                         (ci.email_ok AND ci.email_unsubscribed_at IS NULL AND ci.reveal_email_sent_at IS NULL AND u.email IS NOT NULL
                                          -- 2026-12-17 (owner): a confirmed address, or an unconfirmed one whose emails did not bounce.
                                          AND u.email_bounced_at IS NULL AND u.deleted_at IS NULL AND NOT coalesce(u.is_review, false)) AS email_ok
                                  FROM contest_interest ci JOIN users u ON u.id = ci.user_id
                                  LEFT JOIN contest_guesses g ON g.season_id = ci.season_id AND g.user_id = ci.user_id
                                  WHERE ci.season_id = ? AND u.deleted_at IS NULL"
                                  . ($s['is_test'] ? " AND EXISTS (SELECT 1 FROM contest_testers t WHERE t.season_id = ci.season_id AND t.user_id = ci.user_id)" : ''));
            $who->execute([$s['id']]);
            foreach ($who->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $right = $r['option_key'] === null ? null : $r['option_key'] === $s['teaser_answer'];
                [$title, $body, $footer] = $text($r['locale'] ?? null, $right);
                try {
                    self::bell((string) $r['user_id'], self::REVEAL_TYPE, $title, $body, ['deepLink' => '/trip', 'seasonId' => (int) $s['id']], $r['locale'] ?? null);
                    $sent++;
                } catch (\Throwable $e) {
                    error_log('[contest-reveal] push failed for user=' . $r['user_id'] . ' err=' . $e->getMessage());
                }
                if (DailyProofRepository::bool($r['email_ok'])) {
                    $mark = $pdo->prepare("UPDATE contest_interest SET reveal_email_sent_at = now() WHERE season_id = ? AND user_id = ? AND reveal_email_sent_at IS NULL RETURNING 1");
                    $mark->execute([$s['id'], $r['user_id']]);
                    if ($mark->fetchColumn()) {
                        try {
                            $sent += self::sendEmail((string) $r['email'], $r['locale'] ?? null, $title, $body, (string) $r['email_token'], $footer) ? 1 : 0;
                        } catch (\Throwable $e) {
                            error_log('[contest-reveal] email failed for user=' . $r['user_id'] . ' err=' . $e->getMessage());
                        }
                    }
                }
            }
            // Guests: an app guest's guess by its public id (right or not); a web email: unknown (the neutral line).
            $sent += self::dispatchGuests((int) $s['id'], (bool) $s['is_test'], '', null, static function (?string $locale, ?string $guestId) use ($s, $text): array {
                $g = $guestId !== null ? ContestTeaser::myGuess((int) $s['id'], null, $guestId, null) : null;
                return $text($locale, $g === null ? null : $g === $s['teaser_answer']);
            });
            error_log('[contest-reveal] season ' . $s['id'] . ': ' . $sent . ' notice(s)');
        }
        return $sent;
    }

    /**
     * The cron, 2026-12-09: the winner announcement. Every season with an announcement time (results_at) whose winner is
     * announced (Contest::announced: ended, Admin confirmed the winner, results_at has come) and whose push hasn't gone
     * out sends ONE push to its participants (never the disqualified; claimed atomically, so overlapping ticks can't
     * double-send). A season without results_at never pushes (as before). Returns the number of pushes sent.
     */
    public static function dispatchResults(): int
    {
        $pdo  = Database::pdo();
        $sent = 0;
        $due  = $pdo->query("SELECT * FROM contest_seasons WHERE status = 'ended' AND results_at IS NOT NULL AND results_at <= now()
                             AND results_notified_at IS NULL AND winner_user_id IS NOT NULL AND winner_confirmed_at IS NOT NULL");
        foreach ($due->fetchAll(\PDO::FETCH_ASSOC) as $s) {
            if (!Contest::announced(Contest::season((int) $s['id']) ?? $s)) continue;
            $claim = $pdo->prepare("UPDATE contest_seasons SET results_notified_at = now() WHERE id = ? AND results_notified_at IS NULL RETURNING id");
            $claim->execute([$s['id']]);
            if (!$claim->fetchColumn()) continue;
            $who = $pdo->prepare("SELECT cp.user_id, u.locale FROM contest_participants cp JOIN users u ON u.id = cp.user_id
                                  WHERE cp.season_id = ? AND NOT cp.disqualified AND u.deleted_at IS NULL");
            $who->execute([$s['id']]);
            foreach ($who->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                [$title, $body] = self::resultsText($r['locale'] ?? null, (string) $s['name']);
                try {
                    self::bell((string) $r['user_id'], self::RESULTS_TYPE, $title, $body, ['deepLink' => '/contest', 'seasonId' => (int) $s['id']], $r['locale'] ?? null);
                    $sent++;
                } catch (\Throwable $e) {
                    error_log('[contest-results] push failed for user=' . $r['user_id'] . ' err=' . $e->getMessage());
                }
            }
            error_log('[contest-results] season ' . $s['id'] . ': ' . $sent . ' push(es)');
        }
        return $sent;
    }

    /** A bell row + its push (the contest's three notices only: TYPE, RESULTS_TYPE and REVEAL_TYPE). */
    private static function bell(string $userId, string $type, string $title, string $body, array $data, ?string $locale): void
    {
        if (!in_array($type, [self::TYPE, self::RESULTS_TYPE, self::REVEAL_TYPE], true)) throw new InvalidArgumentException('Not a contest notice.');
        NotificationRepository::createUnchecked($userId, $type, $title, $body, $data, $locale);
    }

    /**
     * The people without an account who tapped "Notify me": app guests get the push on their device
     * (mobile_push_tokens by guest_id, unless that device already belongs to an account that asked
     * too), web visitors the email. Never for a test season (testers have accounts). Each row once.
     */
    private static function dispatchGuests(int $seasonId, bool $isTest, string $name = '', ?string $lastJoin = null, ?\Closure $reveal = null): int
    {
        if ($isTest) return 0;
        $pdo  = Database::pdo();
        // The live notice claims notified_at, the reveal (2026-12-10) reveal_notified_at: each row gets each notice once.
        $col  = $reveal === null ? 'notified_at' : 'reveal_notified_at';
        $type = $reveal === null ? self::TYPE : self::REVEAL_TYPE;
        $rows = $pdo->prepare("UPDATE contest_interest_guest SET {$col} = now() WHERE season_id = ? AND {$col} IS NULL
                               RETURNING guest_id, email, locale, email_token");
        $rows->execute([$seasonId]);
        $sent = 0;
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $locale = $r['locale'] ?? null;
            [$title, $body, $footer] = $reveal !== null ? $reveal($locale, $r['guest_id'] ?? null) : [...self::text($locale, $name, $lastJoin), null];
            try {
                if (!empty($r['guest_id'])) {
                    $tok = $pdo->prepare("SELECT token FROM mobile_push_tokens t WHERE t.guest_id = ?
                                          AND NOT EXISTS (SELECT 1 FROM contest_interest ci WHERE ci.season_id = ? AND ci.user_id = t.user_id)");
                    $tok->execute([$r['guest_id'], $seasonId]);
                    $sent += MobilePushService::sendToTokens($tok->fetchAll(\PDO::FETCH_COLUMN), $title, $body,
                        ['deepLink' => '/trip', 'seasonId' => $seasonId], $type);
                } elseif (!empty($r['email'])) {
                    $sent += self::sendEmail((string) $r['email'], $locale, $title, $body, (string) ($r['email_token'] ?? ''), $footer) ? 1 : 0;
                }
            } catch (\Throwable $e) {
                error_log('[contest-live] guest notify failed: ' . $e->getMessage());
            }
        }
        return $sent;
    }

    /** The one "it has started" email (Resend; skipped without RESEND_API_KEY). */
    private static function sendEmail(string $to, ?string $locale, string $title, string $body, string $token, ?string $footer = null): bool
    {
        $key = getenv('RESEND_API_KEY');
        if (!$key) { error_log('[contest-live] RESEND_API_KEY not set - email skipped'); return false; }
        $msg = self::emailMessage($to, $locale, $title, $body, $token, $footer);
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => json_encode($msg),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        ]);
        $res = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status < 200 || $status >= 300) { error_log('[contest-live] Resend error ' . $status . ': ' . $res); return false; }
        return true;
    }

    /**
     * The start-day email (Resend's message shape), with its unsubscribe link and List-Unsubscribe headers.
     * Pure apart from the URLs' env (Admin › Launch Season previews it, ContestNotifyTest checks it).
     */
    public static function emailMessage(string $to, ?string $locale, string $title, string $body, string $token, ?string $footerOverride = null): array
    {
        $l = DailyI18n::normalize($locale);
        [$button, $footer] = self::EMAIL[$l] ?? self::EMAIL['en'];
        if ($footerOverride !== null) $footer = $footerOverride;
        $unsubWord = DailyEmail::strings($l)['unsubscribe'];
        $url   = 'https://hilads.live' . ($l !== 'en' ? '/' . $l : '') . '/trip?utm_source=email&utm_medium=notify&utm_campaign=launch_trip';
        $unsub = $token !== '' ? self::unsubscribeUrl($token) : null;
        $h     = static fn(string $x): string => htmlspecialchars($x);
        $dir   = $l === 'ar' ? ' dir="rtl"' : '';
        $html  = '<!DOCTYPE html><html lang="' . $h($l) . '"' . $dir . '><body style="font-family:sans-serif;background:#FBF6F0;color:#241A12;margin:0;padding:40px 20px">'
            . '<div style="max-width:480px;margin:0 auto"><h2 style="margin-bottom:8px">' . $h($title) . '</h2><p>' . $h($body) . '</p>'
            . '<p style="margin:28px 0"><a href="' . $h($url) . '" style="background:#E86520;color:#fff;text-decoration:none;padding:14px 28px;border-radius:999px;font-weight:700;font-size:16px">' . $h($button) . '</a></p>'
            . '<p style="color:#6E5D4E;font-size:14px">' . $h($footer)
            . ($unsub !== null ? ' <a href="' . $h($unsub) . '" style="color:#6E5D4E">' . $h($unsubWord) . '</a>' : '')
            . '</p></div></body></html>';
        $msg = ['from' => 'Hilads <no-reply@hilads.live>', 'to' => [$to], 'subject' => $title, 'html' => $html,
                'text' => "{$title}\n\n{$body}\n\n{$button}: {$url}\n\n{$footer}" . ($unsub !== null ? "\n{$unsubWord}: {$unsub}" : '')];
        if ($unsub !== null) $msg['headers'] = ['List-Unsubscribe' => '<' . $unsub . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
        return $msg;
    }
}
