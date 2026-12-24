<?php

declare(strict_types=1);

/** The Hi question's pushes (HiAnswers), in the 19 app languages; the reaction names match the app's buttons. */
final class HiAnswersI18n
{
    /** [locale => [same, noway, want]] */
    public const REACTIONS = [
        'en' => ['Same here', 'No way!', 'I want that'],
        'fr' => ['Pareil ici', 'Pas possible !', 'Je veux ça'],
        'vi' => ['Ở đây cũng vậy', 'Không thể nào!', 'Mình muốn thế'],
        'es' => ['Aquí igual', '¡No puede ser!', 'Lo quiero'],
        'it' => ['Anche qui', 'Ma dai!', 'Lo voglio'],
        'pt-br' => ['Aqui também', 'Não acredito!', 'Eu quero isso'],
        'pt-pt' => ['Aqui também', 'Não acredito!', 'Quero isso'],
        'de' => ['Hier auch', 'Echt jetzt?!', 'Will ich auch'],
        'nl' => ['Hier ook', 'Echt niet!', 'Dat wil ik'],
        'zh-hans' => ['我这儿也是', '不会吧！', '我也想要'],
        'zh-hant' => ['我這裡也是', '不會吧！', '我也想要'],
        'ja' => ['うちも同じ', 'うそでしょ！', 'それいいな'],
        'ko' => ['여기도 그래요', '말도 안 돼!', '나도 그러고 싶어'],
        'fil' => ['Dito rin', 'Talaga?!', 'Gusto ko niyan'],
        'th' => ['ที่นี่ก็เหมือนกัน', 'ไม่จริงน่า!', 'อยากได้แบบนั้น'],
        'id' => ['Di sini juga', 'Masa sih!', 'Aku mau itu'],
        'hi' => ['यहाँ भी ऐसा ही', 'सच में?!', 'मुझे भी चाहिए'],
        'ru' => ['У нас так же', 'Не может быть!', 'Хочу так же'],
        'ar' => ['هنا أيضًا', 'مستحيل!', 'أريد ذلك'],
    ];

    /** [locale => [with country, without country, {n} more, 1 more]] */
    private const REACT = [
        'en' => ['{name} from {country} said {r} to your answer', '{name} said {r} to your answer', '{n} more people reacted to your answer', '1 more person reacted to your answer'],
        'fr' => ['{name} ({country}) a dit {r} à ta réponse', '{name} a dit {r} à ta réponse', '{n} autres personnes ont réagi à ta réponse', '1 autre personne a réagi à ta réponse'],
        'vi' => ['{name} từ {country} nói {r} với câu trả lời của bạn', '{name} nói {r} với câu trả lời của bạn', 'Thêm {n} người đã thả cảm xúc cho câu trả lời của bạn', 'Thêm 1 người đã thả cảm xúc cho câu trả lời của bạn'],
        'es' => ['{name}, desde {country}, dijo {r} a tu respuesta', '{name} dijo {r} a tu respuesta', '{n} personas más reaccionaron a tu respuesta', '1 persona más reaccionó a tu respuesta'],
        'it' => ['{name} da {country} ha detto {r} alla tua risposta', '{name} ha detto {r} alla tua risposta', 'Altre {n} persone hanno reagito alla tua risposta', "Un'altra persona ha reagito alla tua risposta"],
        'pt-br' => ['{name}, de {country}, disse {r} à sua resposta', '{name} disse {r} à sua resposta', 'Mais {n} pessoas reagiram à sua resposta', 'Mais 1 pessoa reagiu à sua resposta'],
        'pt-pt' => ['{name}, de {country}, disse {r} à tua resposta', '{name} disse {r} à tua resposta', 'Mais {n} pessoas reagiram à tua resposta', 'Mais 1 pessoa reagiu à tua resposta'],
        'de' => ['{name} aus {country} sagt {r} zu deiner Antwort', '{name} sagt {r} zu deiner Antwort', '{n} weitere Leute haben auf deine Antwort reagiert', '1 weitere Person hat auf deine Antwort reagiert'],
        'nl' => ['{name} uit {country} zei {r} op je antwoord', '{name} zei {r} op je antwoord', 'Nog {n} mensen reageerden op je antwoord', 'Nog 1 persoon reageerde op je antwoord'],
        'zh-hans' => ['来自{country}的 {name} 对你的回答说：{r}', '{name} 对你的回答说：{r}', '又有 {n} 人回应了你的回答', '又有 1 人回应了你的回答'],
        'zh-hant' => ['來自{country}的 {name} 對你的回答說：{r}', '{name} 對你的回答說：{r}', '又有 {n} 人回應了你的回答', '又有 1 人回應了你的回答'],
        'ja' => ['{country}の{name}さんがあなたの回答に「{r}」', '{name}さんがあなたの回答に「{r}」', 'さらに{n}人があなたの回答に反応しました', 'さらに1人があなたの回答に反応しました'],
        'ko' => ['{country}의 {name} 님이 내 답변에 "{r}"', '{name} 님이 내 답변에 "{r}"', '{n}명이 더 내 답변에 반응했어요', '1명이 더 내 답변에 반응했어요'],
        'fil' => ['Sabi ni {name} mula {country}: {r} sa sagot mo', 'Sabi ni {name}: {r} sa sagot mo', '{n} pang tao ang nag-react sa sagot mo', '1 pang tao ang nag-react sa sagot mo'],
        'th' => ['{name} จาก{country} บอกว่า "{r}" กับคำตอบของคุณ', '{name} บอกว่า "{r}" กับคำตอบของคุณ', 'อีก {n} คนรีแอคคำตอบของคุณ', 'อีก 1 คนรีแอคคำตอบของคุณ'],
        'id' => ['{name} dari {country} bilang {r} ke jawabanmu', '{name} bilang {r} ke jawabanmu', '{n} orang lagi bereaksi ke jawabanmu', '1 orang lagi bereaksi ke jawabanmu'],
        'hi' => ['{country} से {name} ने तुम्हारे जवाब पर कहा: {r}', '{name} ने तुम्हारे जवाब पर कहा: {r}', '{n} और लोगों ने तुम्हारे जवाब पर प्रतिक्रिया दी', '1 और व्यक्ति ने तुम्हारे जवाब पर प्रतिक्रिया दी'],
        'ru' => ['{name} ({country}) ответил(а) «{r}» на твой ответ', '{name} ответил(а) «{r}» на твой ответ', 'Ещё {n} человек отреагировали на твой ответ', 'Ещё 1 человек отреагировал на твой ответ'],
        'ar' => ['قال {name} من {country} «{r}» عن إجابتك', 'قال {name} «{r}» عن إجابتك', 'تفاعل {n} أشخاص آخرون مع إجابتك', 'تفاعل شخص آخر مع إجابتك'],
    ];

    private const WORLD = [
        'en' => "{a} and {b} answered today's question. See how they do it.",
        'fr' => "{a} et {b} ont répondu à la question du jour. Regarde comment ils font.",
        'vi' => "{a} và {b} đã trả lời câu hỏi hôm nay. Xem họ làm thế nào.",
        'es' => "{a} y {b} respondieron la pregunta de hoy. Mira cómo lo hacen.",
        'it' => "{a} e {b} hanno risposto alla domanda di oggi. Guarda come fanno.",
        'pt-br' => "{a} e {b} responderam à pergunta de hoje. Veja como eles fazem.",
        'pt-pt' => "{a} e {b} responderam à pergunta de hoje. Vê como fazem.",
        'de' => "{a} und {b} haben die Frage des Tages beantwortet. Schau, wie sie es machen.",
        'nl' => "{a} en {b} hebben de vraag van vandaag beantwoord. Kijk hoe zij het doen.",
        'zh-hans' => "{a}和{b}回答了今天的问题。看看他们怎么做。",
        'zh-hant' => "{a}和{b}回答了今天的問題。看看他們怎麼做。",
        'ja' => "{a}と{b}が今日の質問に答えました。どうしているか見てみよう。",
        'ko' => "{a}와(과) {b}에서 오늘의 질문에 답했어요. 어떻게 하는지 봐요.",
        'fil' => "Sumagot ang {a} at {b} sa tanong ngayong araw. Tingnan kung paano nila ito ginagawa.",
        'th' => "{a} และ{b} ตอบคำถามวันนี้แล้ว ไปดูกันว่าที่นั่นทำยังไง",
        'id' => "{a} dan {b} sudah menjawab pertanyaan hari ini. Lihat cara mereka.",
        'hi' => "{a} और {b} ने आज के सवाल का जवाब दिया। देखो वहाँ कैसे होता है।",
        'ru' => "{a} и {b} ответили на вопрос дня. Посмотри, как у них.",
        'ar' => "أجابت {a} و{b} عن سؤال اليوم. شاهد كيف يفعلون ذلك.",
    ];

    /** The reaction push title template ({name}, {country} or {n}). */
    public static function react(string $locale, string $kind, bool $withCountry, bool $more, int $n = 2): string
    {
        $t = self::REACT[$locale] ?? self::REACT['en'];
        if ($more) return $n === 1 ? $t[3] : $t[2];
        $r = (self::REACTIONS[$locale] ?? self::REACTIONS['en'])[array_search($kind, HiAnswers::KINDS, true) ?: 0];
        return str_replace('{r}', $r, $withCountry ? $t[0] : $t[1]);
    }

    public static function world(string $locale): string
    {
        return self::WORLD[$locale] ?? self::WORLD['en'];
    }
}
