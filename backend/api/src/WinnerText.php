<?php

declare(strict_types=1);

/** The day's winner's pushes (WinnerChallenge) in the app's 19 locales; English when a locale is missing. */
final class WinnerText
{
    private const T = [
        'en' => ['push_won_title' => 'You won the day', 'push_won_body' => 'Open Hilads to claim your prize: you set a challenge for everyone.',
                 'push_scheduled' => 'Your challenge is scheduled for {date}.', 'push_redo_title' => 'Try another idea',
                 'push_live' => 'Your challenge is live today.'],
        'fr' => ['push_won_title' => 'Tu as gagné la journée', 'push_won_body' => 'Ouvre Hilads pour ton prix : tu choisis un défi pour tout le monde.',
                 'push_scheduled' => 'Ton défi est prévu le {date}.', 'push_redo_title' => 'Essaie une autre idée',
                 'push_live' => "Ton défi est en ligne aujourd'hui."],
        'vi' => ['push_won_title' => 'Bạn đã thắng hôm nay', 'push_won_body' => 'Mở Hilads để nhận giải: bạn đặt thử thách cho mọi người.',
                 'push_scheduled' => 'Thử thách của bạn được lên lịch ngày {date}.', 'push_redo_title' => 'Thử một ý tưởng khác',
                 'push_live' => 'Thử thách của bạn lên sóng hôm nay.'],
        'es' => ['push_won_title' => 'Ganaste el día', 'push_won_body' => 'Abre Hilads para reclamar tu premio: eliges un reto para todos.',
                 'push_scheduled' => 'Tu reto está programado para el {date}.', 'push_redo_title' => 'Prueba otra idea',
                 'push_live' => 'Tu reto está activo hoy.'],
        'it' => ['push_won_title' => 'Hai vinto la giornata', 'push_won_body' => 'Apri Hilads per il tuo premio: scegli una sfida per tutti.',
                 'push_scheduled' => 'La tua sfida è in programma il {date}.', 'push_redo_title' => "Prova un'altra idea",
                 'push_live' => 'La tua sfida è online oggi.'],
        'pt-br' => ['push_won_title' => 'Você ganhou o dia', 'push_won_body' => 'Abra o Hilads para pegar seu prêmio: você escolhe um desafio para todo mundo.',
                    'push_scheduled' => 'Seu desafio está marcado para {date}.', 'push_redo_title' => 'Tente outra ideia',
                    'push_live' => 'Seu desafio está no ar hoje.'],
        'pt-pt' => ['push_won_title' => 'Ganhaste o dia', 'push_won_body' => 'Abre o Hilads para receber o teu prémio: escolhes um desafio para todos.',
                    'push_scheduled' => 'O teu desafio está marcado para {date}.', 'push_redo_title' => 'Experimenta outra ideia',
                    'push_live' => 'O teu desafio está no ar hoje.'],
        'de' => ['push_won_title' => 'Du hast den Tag gewonnen', 'push_won_body' => 'Öffne Hilads für deinen Preis: Du bestimmst eine Challenge für alle.',
                 'push_scheduled' => 'Deine Challenge ist für {date} geplant.', 'push_redo_title' => 'Versuch eine andere Idee',
                 'push_live' => 'Deine Challenge ist heute live.'],
        'nl' => ['push_won_title' => 'Jij hebt de dag gewonnen', 'push_won_body' => 'Open Hilads voor je prijs: jij kiest een challenge voor iedereen.',
                 'push_scheduled' => 'Je challenge staat gepland op {date}.', 'push_redo_title' => 'Probeer een ander idee',
                 'push_live' => 'Je challenge is vandaag live.'],
        'zh-hans' => ['push_won_title' => '你赢得了今天', 'push_won_body' => '打开 Hilads 领取奖励：由你为所有人出一道挑战。',
                      'push_scheduled' => '你的挑战已安排在 {date}。', 'push_redo_title' => '换个点子试试',
                      'push_live' => '你的挑战今天上线了。'],
        'zh-hant' => ['push_won_title' => '你贏得了今天', 'push_won_body' => '打開 Hilads 領取獎勵：由你為所有人出一道挑戰。',
                      'push_scheduled' => '你的挑戰已安排在 {date}。', 'push_redo_title' => '換個點子試試',
                      'push_live' => '你的挑戰今天上線了。'],
        'ja' => ['push_won_title' => '今日の優勝はあなた', 'push_won_body' => 'Hilads を開いて賞品を受け取ろう：みんなのチャレンジをあなたが決めます。',
                 'push_scheduled' => 'あなたのチャレンジは {date} に決まりました。', 'push_redo_title' => '別のアイデアを試そう',
                 'push_live' => 'あなたのチャレンジが今日スタート。'],
        'ko' => ['push_won_title' => '오늘의 우승자예요', 'push_won_body' => 'Hilads를 열고 상품을 받으세요: 모두를 위한 챌린지를 직접 정해요.',
                 'push_scheduled' => '내 챌린지가 {date}에 예정됐어요.', 'push_redo_title' => '다른 아이디어를 내 보세요',
                 'push_live' => '내 챌린지가 오늘 공개됐어요.'],
        'fil' => ['push_won_title' => 'Ikaw ang nanalo ngayong araw', 'push_won_body' => 'Buksan ang Hilads para sa premyo mo: ikaw ang pipili ng challenge para sa lahat.',
                  'push_scheduled' => 'Naka-schedule ang challenge mo sa {date}.', 'push_redo_title' => 'Subukan ang ibang ideya',
                  'push_live' => 'Live na ngayon ang challenge mo.'],
        'th' => ['push_won_title' => 'คุณชนะของวันนี้', 'push_won_body' => 'เปิด Hilads เพื่อรับรางวัล: คุณได้ตั้งชาเลนจ์ให้ทุกคน',
                 'push_scheduled' => 'ชาเลนจ์ของคุณกำหนดไว้วันที่ {date}', 'push_redo_title' => 'ลองไอเดียอื่นดู',
                 'push_live' => 'ชาเลนจ์ของคุณเริ่มแล้ววันนี้'],
        'id' => ['push_won_title' => 'Kamu menang hari ini', 'push_won_body' => 'Buka Hilads untuk hadiahmu: kamu yang menentukan tantangan untuk semua orang.',
                 'push_scheduled' => 'Tantanganmu dijadwalkan pada {date}.', 'push_redo_title' => 'Coba ide lain',
                 'push_live' => 'Tantanganmu tayang hari ini.'],
        'hi' => ['push_won_title' => 'आज के विजेता आप हैं', 'push_won_body' => 'अपना इनाम लेने के लिए Hilads खोलें: सबके लिए चैलेंज आप तय करेंगे।',
                 'push_scheduled' => 'आपका चैलेंज {date} के लिए तय है।', 'push_redo_title' => 'कोई और आइडिया आज़माएँ',
                 'push_live' => 'आपका चैलेंज आज लाइव है।'],
        'ru' => ['push_won_title' => 'Победа дня — твоя', 'push_won_body' => 'Открой Hilads и забери приз: ты задаёшь челлендж для всех.',
                 'push_scheduled' => 'Твой челлендж запланирован на {date}.', 'push_redo_title' => 'Попробуй другую идею',
                 'push_live' => 'Твой челлендж сегодня в эфире.'],
        'ar' => ['push_won_title' => 'لقد فزت باليوم', 'push_won_body' => 'افتح Hilads لتحصل على جائزتك: أنت تختار تحديًا للجميع.',
                 'push_scheduled' => 'تحدّيك مجدول في {date}.', 'push_redo_title' => 'جرّب فكرة أخرى',
                 'push_live' => 'تحدّيك متاح اليوم.'],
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
