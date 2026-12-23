<?php

declare(strict_types=1);

/** The day's winner's pushes (WinnerChallenge) in the app's 19 locales; English when a locale is missing. */
final class WinnerText
{
    private const T = [
        'en' => ['push_won_title' => 'You won the day', 'push_won_body' => 'Open Hilads to claim your prize: you set a challenge for everyone.',
                 'push_scheduled' => "Your challenge goes live on {date}.", 'push_redo_title' => 'Try another idea',
                 'push_live' => "The world is playing your challenge today.",
                  'push_remind_title' => "6 hours left", 'push_remind_body' => "Your prize ends soon: write the challenge everyone plays on {date}."],
        'fr' => ['push_won_title' => 'Tu as gagné la journée', 'push_won_body' => 'Ouvre Hilads pour ton prix : tu choisis un défi pour tout le monde.',
                 'push_scheduled' => "Ton défi sera en ligne le {date}.", 'push_redo_title' => 'Essaie une autre idée',
                 'push_live' => "Le monde entier joue ton défi aujourd'hui.",
                  'push_remind_title' => "Plus que 6 heures", 'push_remind_body' => "Ton prix expire bientôt : écris le défi que tout le monde jouera le {date}."],
        'vi' => ['push_won_title' => 'Bạn đã thắng hôm nay', 'push_won_body' => 'Mở Hilads để nhận giải: bạn đặt thử thách cho mọi người.',
                 'push_scheduled' => "Thử thách của bạn sẽ lên sóng ngày {date}.", 'push_redo_title' => 'Thử một ý tưởng khác',
                 'push_live' => "Cả thế giới đang chơi thử thách của bạn hôm nay.",
                  'push_remind_title' => "Còn 6 giờ", 'push_remind_body' => "Giải thưởng sắp hết hạn: hãy viết thử thách mọi người sẽ chơi ngày {date}."],
        'es' => ['push_won_title' => 'Ganaste el día', 'push_won_body' => 'Abre Hilads para reclamar tu premio: eliges un reto para todos.',
                 'push_scheduled' => "Tu reto sale el {date}.", 'push_redo_title' => 'Prueba otra idea',
                 'push_live' => "Todo el mundo juega hoy tu reto.",
                  'push_remind_title' => "Quedan 6 horas", 'push_remind_body' => "Tu premio vence pronto: escribe el reto que todos jugarán el {date}."],
        'it' => ['push_won_title' => 'Hai vinto la giornata', 'push_won_body' => 'Apri Hilads per il tuo premio: scegli una sfida per tutti.',
                 'push_scheduled' => "La tua sfida va online il {date}.", 'push_redo_title' => "Prova un'altra idea",
                 'push_live' => "Oggi il mondo intero gioca la tua sfida.",
                  'push_remind_title' => "Mancano 6 ore", 'push_remind_body' => "Il tuo premio scade presto: scrivi la sfida che tutti giocheranno il {date}."],
        'pt-br' => ['push_won_title' => 'Você ganhou o dia', 'push_won_body' => 'Abra o Hilads para pegar seu prêmio: você escolhe um desafio para todo mundo.',
                    'push_scheduled' => "Seu desafio entra no ar em {date}.", 'push_redo_title' => 'Tente outra ideia',
                    'push_live' => "O mundo inteiro está jogando seu desafio hoje.",
                     'push_remind_title' => "Faltam 6 horas", 'push_remind_body' => "Seu prêmio vence logo: escreva o desafio que todo mundo vai jogar em {date}."],
        'pt-pt' => ['push_won_title' => 'Ganhaste o dia', 'push_won_body' => 'Abre o Hilads para receber o teu prémio: escolhes um desafio para todos.',
                    'push_scheduled' => "O teu desafio vai para o ar a {date}.", 'push_redo_title' => 'Experimenta outra ideia',
                    'push_live' => "O mundo inteiro está a jogar o teu desafio hoje.",
                     'push_remind_title' => "Faltam 6 horas", 'push_remind_body' => "O teu prémio acaba em breve: escreve o desafio que todos vão jogar a {date}."],
        'de' => ['push_won_title' => 'Du hast den Tag gewonnen', 'push_won_body' => 'Öffne Hilads für deinen Preis: Du bestimmst eine Challenge für alle.',
                 'push_scheduled' => "Deine Challenge geht am {date} live.", 'push_redo_title' => 'Versuch eine andere Idee',
                 'push_live' => "Heute spielt die ganze Welt deine Challenge.",
                  'push_remind_title' => "Noch 6 Stunden", 'push_remind_body' => "Dein Preis läuft bald ab: Schreib die Challenge, die am {date} alle spielen."],
        'nl' => ['push_won_title' => 'Jij hebt de dag gewonnen', 'push_won_body' => 'Open Hilads voor je prijs: jij kiest een challenge voor iedereen.',
                 'push_scheduled' => "Je challenge gaat live op {date}.", 'push_redo_title' => 'Probeer een ander idee',
                 'push_live' => "De hele wereld speelt vandaag jouw challenge.",
                  'push_remind_title' => "Nog 6 uur", 'push_remind_body' => "Je prijs verloopt bijna: schrijf de challenge die iedereen op {date} speelt."],
        'zh-hans' => ['push_won_title' => '你赢得了今天', 'push_won_body' => '打开 Hilads 领取奖励：由你为所有人出一道挑战。',
                      'push_scheduled' => "你的挑战将于 {date} 上线。", 'push_redo_title' => '换个点子试试',
                      'push_live' => "今天全世界都在玩你的挑战。",
                       'push_remind_title' => "还剩 6 小时", 'push_remind_body' => "你的奖励快到期了：写下大家 {date} 要玩的挑战吧。"],
        'zh-hant' => ['push_won_title' => '你贏得了今天', 'push_won_body' => '打開 Hilads 領取獎勵：由你為所有人出一道挑戰。',
                      'push_scheduled' => "你的挑戰將於 {date} 上線。", 'push_redo_title' => '換個點子試試',
                      'push_live' => "今天全世界都在玩你的挑戰。",
                       'push_remind_title' => "還剩 6 小時", 'push_remind_body' => "你的獎勵快到期了：寫下大家 {date} 要玩的挑戰吧。"],
        'ja' => ['push_won_title' => '今日の優勝はあなた', 'push_won_body' => 'Hilads を開いて賞品を受け取ろう：みんなのチャレンジをあなたが決めます。',
                 'push_scheduled' => "あなたのチャレンジは {date} にスタートします。", 'push_redo_title' => '別のアイデアを試そう',
                 'push_live' => "今日、世界中があなたのチャレンジに参加しています。",
                  'push_remind_title' => "残り 6 時間", 'push_remind_body' => "賞品の期限が迫っています：{date} にみんなが遊ぶチャレンジを書こう。"],
        'ko' => ['push_won_title' => '오늘의 우승자예요', 'push_won_body' => 'Hilads를 열고 상품을 받으세요: 모두를 위한 챌린지를 직접 정해요.',
                 'push_scheduled' => "내 챌린지가 {date}에 공개돼요.", 'push_redo_title' => '다른 아이디어를 내 보세요',
                 'push_live' => "오늘 전 세계가 내 챌린지를 하고 있어요.",
                  'push_remind_title' => "6시간 남았어요", 'push_remind_body' => "상품 기한이 곧 끝나요: {date}에 모두가 할 챌린지를 써 주세요."],
        'fil' => ['push_won_title' => 'Ikaw ang nanalo ngayong araw', 'push_won_body' => 'Buksan ang Hilads para sa premyo mo: ikaw ang pipili ng challenge para sa lahat.',
                  'push_scheduled' => "Magla-live ang challenge mo sa {date}.", 'push_redo_title' => 'Subukan ang ibang ideya',
                  'push_live' => "Nilalaro ng buong mundo ang challenge mo ngayon.",
                   'push_remind_title' => "6 oras na lang", 'push_remind_body' => "Malapit nang mag-expire ang premyo mo: isulat ang challenge na lalaruin ng lahat sa {date}."],
        'th' => ['push_won_title' => 'คุณชนะของวันนี้', 'push_won_body' => 'เปิด Hilads เพื่อรับรางวัล: คุณได้ตั้งชาเลนจ์ให้ทุกคน',
                 'push_scheduled' => "ชาเลนจ์ของคุณจะเริ่มวันที่ {date}", 'push_redo_title' => 'ลองไอเดียอื่นดู',
                 'push_live' => "วันนี้ทั้งโลกกำลังเล่นชาเลนจ์ของคุณ",
                  'push_remind_title' => "เหลือ 6 ชั่วโมง", 'push_remind_body' => "รางวัลของคุณใกล้หมดเวลา: เขียนชาเลนจ์ที่ทุกคนจะเล่นในวันที่ {date}"],
        'id' => ['push_won_title' => 'Kamu menang hari ini', 'push_won_body' => 'Buka Hilads untuk hadiahmu: kamu yang menentukan tantangan untuk semua orang.',
                 'push_scheduled' => "Tantanganmu tayang pada {date}.", 'push_redo_title' => 'Coba ide lain',
                 'push_live' => "Seluruh dunia memainkan tantanganmu hari ini.",
                  'push_remind_title' => "Tinggal 6 jam", 'push_remind_body' => "Hadiahmu segera berakhir: tulis tantangan yang dimainkan semua orang pada {date}."],
        'hi' => ['push_won_title' => 'आज के विजेता आप हैं', 'push_won_body' => 'अपना इनाम लेने के लिए Hilads खोलें: सबके लिए चैलेंज आप तय करेंगे।',
                 'push_scheduled' => "आपका चैलेंज {date} को लाइव होगा।", 'push_redo_title' => 'कोई और आइडिया आज़माएँ',
                 'push_live' => "आज पूरी दुनिया आपका चैलेंज खेल रही है।",
                  'push_remind_title' => "6 घंटे बाकी", 'push_remind_body' => "आपका इनाम जल्द खत्म होगा: वह चैलेंज लिखें जो {date} को सब खेलेंगे।"],
        'ru' => ['push_won_title' => 'Победа дня — твоя', 'push_won_body' => 'Открой Hilads и забери приз: ты задаёшь челлендж для всех.',
                 'push_scheduled' => "Твой челлендж выйдет {date}.", 'push_redo_title' => 'Попробуй другую идею',
                 'push_live' => "Сегодня весь мир играет в твой челлендж.",
                  'push_remind_title' => "Осталось 6 часов", 'push_remind_body' => "Твой приз скоро сгорит: напиши челлендж, в который все сыграют {date}."],
        'ar' => ['push_won_title' => 'لقد فزت باليوم', 'push_won_body' => 'افتح Hilads لتحصل على جائزتك: أنت تختار تحديًا للجميع.',
                 'push_scheduled' => "سيُطلق تحدّيك في {date}.", 'push_redo_title' => 'جرّب فكرة أخرى',
                 'push_live' => "العالم كله يلعب تحدّيك اليوم.",
                  'push_remind_title' => "بقيت 6 ساعات", 'push_remind_body' => "جائزتك تنتهي قريبًا: اكتب التحدّي الذي سيلعبه الجميع في {date}."],
    ];

    private const MONTHS_EN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public static function get(string $key, ?string $locale, array $vars = []): string
    {
        $l   = strtolower((string) $locale);
        $tpl = self::T[$l][$key] ?? self::T[explode('-', $l)[0]][$key] ?? self::T['en'][$key];
        $repl = [];
        foreach ($vars as $k => $v) {
            $repl['{' . $k . '}'] = (string) $v;
        }
        return strtr($tpl, $repl);
    }

    /** A date (Y-m-d) the way the locale writes it, without intl: "December 26", "26/12", "12月26日". */
    public static function date(string $ymd, ?string $locale): string
    {
        $d = new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone('UTC'));
        $j = $d->format('j');
        $n = $d->format('n');
        return match (strtolower((string) $locale)) {
            'en', 'fil', ''                    => self::MONTHS_EN[(int) $n - 1] . ' ' . $j,
            'zh-hans', 'zh-hant', 'ja'         => "{$n}月{$j}日",
            'ko'                               => "{$n}월 {$j}일",
            'de'                               => "{$j}.{$n}.",
            'nl'                               => "{$j}-{$n}",
            default                            => "{$j}/{$n}",
        };
    }

    /** Every locale has every key (tests). */
    public static function catalog(): array
    {
        return self::T;
    }
}
