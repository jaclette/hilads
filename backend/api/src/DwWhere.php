<?php

declare(strict_types=1);

/**
 * "Different Worlds by Hilads", "where" format (dw_topics.format 'where', guess the place): one real clip full screen
 * (9:16, cover), the hook at the top in the quiz bubble's style, 2 to 4 choices as pills in the lower third, the quiz
 * countdown 3, 2, 1, then the reveal: the right pill turns brand yellow and grows, the others dim; the clip's last frame
 * held and darkened under the reveal card (flag, "City, Country", the reveal line); last, the closing question and the
 * "Different Worlds by Hilads" mark (not the usual closing slide). About 10 to 15 s, silent (tools/promo/src/Where.jsx).
 *
 * A package's content: {format: "where", topic, hook (6 words at most), hook_accent? (words of the hook in brand yellow,
 * slightly larger, as the quiz bubble's accent), choices: [{label, correct?: true}] (2 to 4, exactly one correct), reveal:
 * {flag (emoji), city, country}, reveal_line (6 words at most), closing_question, closing_accent? (its words in yellow),
 * caption, pinned_comment, hashtags (3 to 5, always #differentworlds; neither they nor the caption may name the reveal's
 * city or country: rejected on import), keep_audio? (true: the video keeps the clip's original sound, normalized, faded out; a silent
 * copy is uploaded too, silent_video_url; false by default: silent like the other formats), hashtags?, warnings?, clip?
 * (set by the Mac's upload: {source: "upload", url, credit, ai_generated})}.
 * The clip is our own footage, uploaded with `npm run worlds -- <date> --clip <file>` (no credit on screen).
 */
final class DwWhere
{
    public const HOOK_WORDS = 6;
    public const REVEAL_WORDS = 6;
    public const QUESTION_WORDS = 8;
    public const MIN_CHOICES = 2;
    public const MAX_CHOICES = 4;
    public const LABEL_CHARS = 24;
    public const MIN_HASHTAGS = 3;
    public const MAX_HASHTAGS = 5;
    public const BRAND_TAG = '#differentworlds';
    /** The video's length without its clip (tools/promo/src/whereTiming.js): the reveal at the clip's end, then 4.5 s. */
    public const AFTER_REVEAL = 4.5;
    public const MIN_REVEAL = 4.6;

    public static function isWhere(array $c): bool
    {
        return ($c['format'] ?? null) === 'where';
    }

    /** The texts a package can have edited in Admin › Worlds (DwStudio::editTarget). */
    public const EDITABLE = '/^(hook|hook_accent|choices|reveal_line|reveal\.(flag|city|country)|closing_question|closing_accent|pinned_comment|keep_audio)$/';

    /** [errors (block the import), warnings]. Pure. */
    public static function validate(array $c): array
    {
        $errors = [];
        $warn = [];
        $words = static fn(string $s): int => DwStudio::screenWords($s);
        $hook = trim((string) ($c['hook'] ?? ''));
        if ($hook === '') {
            $errors[] = '"hook" is missing.';
        } elseif ($words($hook) > self::HOOK_WORDS) {
            $errors[] = '"hook": ' . $words($hook) . ' words, ' . self::HOOK_WORDS . ' at most.';
        }
        $choices = $c['choices'] ?? null;
        if (!is_array($choices) || !array_is_list($choices)) {
            $errors[] = '"choices" must be a list of {label, correct?}.';
        } else {
            $n = count($choices);
            if ($n < self::MIN_CHOICES || $n > self::MAX_CHOICES) {
                $errors[] = '"choices": ' . $n . ', ' . self::MIN_CHOICES . ' to ' . self::MAX_CHOICES . ' expected.';
            }
            $correct = 0;
            $seen = [];
            foreach ($choices as $i => $ch) {
                $label = trim((string) (is_array($ch) ? ($ch['label'] ?? '') : ''));
                if ($label === '') {
                    $errors[] = '"choices" ' . ($i + 1) . ': the label is missing.';
                } elseif (mb_strlen($label) > self::LABEL_CHARS) {
                    $errors[] = '"choices" ' . ($i + 1) . ': "' . $label . '" is over ' . self::LABEL_CHARS . ' characters.';
                }
                if (isset($seen[mb_strtolower($label)]) && $label !== '') {
                    $errors[] = '"choices": "' . $label . '" twice.';
                }
                $seen[mb_strtolower($label)] = true;
                if (is_array($ch) && !empty($ch['correct'])) {
                    $correct++;
                }
            }
            if ($correct !== 1) {
                $errors[] = '"choices": exactly one must be marked correct (' . $correct . ' marked).';
            }
        }
        $reveal = $c['reveal'] ?? null;
        if (!is_array($reveal)) {
            $errors[] = '"reveal" ({flag, city, country}) is missing.';
        } else {
            foreach (['flag', 'city', 'country'] as $k) {
                if (trim((string) ($reveal[$k] ?? '')) === '') {
                    $errors[] = '"reveal.' . $k . '" is missing.';
                }
            }
        }
        $line = trim((string) ($c['reveal_line'] ?? ''));
        if ($line === '') {
            $errors[] = '"reveal_line" is missing.';
        } elseif ($words($line) > self::REVEAL_WORDS) {
            $errors[] = '"reveal_line": ' . $words($line) . ' words, ' . self::REVEAL_WORDS . ' at most.';
        }
        foreach (['hook_accent' => 'hook', 'closing_accent' => 'closing_question'] as $acc => $in) {
            $a = trim((string) ($c[$acc] ?? ''));
            if ($a !== '' && mb_stripos((string) ($c[$in] ?? ''), $a) === false) {
                $errors[] = '"' . $acc . '": "' . $a . '" must be words of the ' . str_replace('_', ' ', $in) . ', as written there.';
            }
        }
        if (isset($c['keep_audio']) && !is_bool($c['keep_audio'])) {
            $errors[] = '"keep_audio" must be true or false.';
        }
        $q = trim((string) ($c['closing_question'] ?? ''));
        if ($q === '') {
            $errors[] = '"closing_question" is missing.';
        } elseif ($words($q) > self::QUESTION_WORDS) {
            $warn[] = '"closing_question": ' . $words($q) . ' words (' . self::QUESTION_WORDS . ' at most reads well).';
        }
        $caption = trim((string) ($c['caption'] ?? ''));
        if ($caption === '') {
            $errors[] = '"caption" is missing.';
        } elseif (str_contains($caption, '#')) {
            $errors[] = 'No "#" in the caption: write ranks as "No. 1", and put hashtags in "hashtags".';
        }
        if (trim((string) ($c['pinned_comment'] ?? '')) === '') {
            $errors[] = '"pinned_comment" is missing.';
        }
        $tags = $c['hashtags'] ?? null;
        if (!is_array($tags) || !array_is_list($tags)) {
            $errors[] = '"hashtags" is missing: ' . self::MIN_HASHTAGS . ' to ' . self::MAX_HASHTAGS . ', with ' . self::BRAND_TAG . '.';
            $tags = [];
        } elseif (count($tags) < self::MIN_HASHTAGS || count($tags) > self::MAX_HASHTAGS) {
            $errors[] = '"hashtags": ' . count($tags) . ', ' . self::MIN_HASHTAGS . ' to ' . self::MAX_HASHTAGS . ' expected.';
        }
        $low = array_map(static fn($t) => '#' . ltrim(mb_strtolower(trim((string) $t)), '#'), $tags);
        if ($tags !== [] && !in_array(self::BRAND_TAG, $low, true)) {
            $errors[] = '"hashtags": ' . self::BRAND_TAG . ' is missing (the brand tag, always).';
        }
        if (count($low) !== count(array_unique($low))) {
            $errors[] = '"hashtags": a hashtag twice.';
        }
        // Never the answer before the reveal: the caption and the hashtags against the reveal's city and country.
        foreach (self::answerTerms($c) as $term) {
            foreach ($low as $t) {
                if (str_contains(self::fold($t), str_replace(' ', '', $term))) {
                    $errors[] = '"hashtags": ' . $t . ' gives the answer away ("' . $term . '").';
                }
            }
            if (self::wordsStartWith(self::fold($caption, true), str_replace(' ', '', $term))) {
                $errors[] = '"caption" gives the answer away ("' . $term . '").';
            }
        }
        // A correct choice that doesn't name the revealed place reads as a mistake.
        if ($errors === [] && is_array($reveal)) {
            $right = self::correct($c);
            $place = mb_strtolower(trim((string) $reveal['city']) . ' ' . trim((string) $reveal['country']));
            if ($right !== null && !str_contains($place, mb_strtolower($right['label']))) {
                $warn[] = 'The correct choice "' . $right['label'] . '" is not in the reveal "' . $reveal['city'] . ', ' . $reveal['country'] . '".';
            }
        }
        if (!isset($c['clip']['url'])) {
            $warn[] = 'No clip yet: upload ours from the Mac (npm run worlds -- <date> --clip <file>).';
        }
        return [$errors, $warn];
    }

    /** The content with its texts trimmed and each choice {label, correct}. Pure. */
    public static function normalize(array $c): array
    {
        $c['format'] = 'where';
        foreach (['topic', 'hook', 'reveal_line', 'closing_question', 'caption', 'pinned_comment', 'hook_accent', 'closing_accent'] as $k) {
            if (isset($c[$k])) {
                $c[$k] = trim((string) $c[$k]);
            }
        }
        foreach (['hook_accent', 'closing_accent'] as $k) {
            if (($c[$k] ?? null) === '') {
                unset($c[$k]);
            }
        }
        $c['keep_audio'] = !empty($c['keep_audio']);
        $c['choices'] = array_map(static fn($ch) => ['label' => trim((string) $ch['label']), 'correct' => !empty($ch['correct'])], $c['choices']);
        $c['reveal'] = ['flag' => trim((string) $c['reveal']['flag']), 'city' => trim((string) $c['reveal']['city']),
                        'country' => trim((string) $c['reveal']['country'])];
        $c['hashtags'] = array_values(array_map(static fn($t) => '#' . ltrim(trim((string) $t), '#'), $c['hashtags'] ?? []));
        return $c;
    }

    /** Lowercase, accents and marks removed (Việt Nam → viet nam); without spaces and punctuation unless $spaces. Pure. */
    public static function fold(string $s, bool $spaces = false): string
    {
        $s = mb_strtolower($s);
        if (class_exists('Normalizer')) {
            $s = preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($s, Normalizer::FORM_D));
        }
        // Without intl (the API's image): the accented Latin letters, Vietnamese included, mapped by hand.
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (['a' => 'àáâãäåāăąạảấầẩẫậắằẳẵặ', 'e' => 'èéêëēĕėęěẹẻẽếềểễệ', 'i' => 'ìíîïĩīĭįıịỉ', 'o' => 'òóôõöøōŏőơọỏốồổỗộớờởỡợ',
                      'u' => 'ùúûüũūŭůűųưụủứừửữự', 'y' => 'ýÿŷỳỵỷỹ', 'c' => 'çćĉċč', 'n' => 'ñńņňŉ', 's' => 'śŝşšș', 'z' => 'źżž',
                      'g' => 'ĝğġģ', 'd' => 'đďð', 'l' => 'ĺļľŀł', 'r' => 'ŕŗř', 't' => 'ţťțŧ', 'h' => 'ĥħ', 'j' => 'ĵ', 'k' => 'ķ', 'w' => 'ŵ'] as $to => $from) {
                foreach (mb_str_split($from) as $ch) {
                    $map[$ch] = $to;
                }
            }
            $map += ['æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss'];
        }
        $s = strtr((string) $s, $map);
        return $spaces ? trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s)) : (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
    }

    /**
     * Whether some words of $text, from the start of a word, spell $term (spaces ignored: "viet nam", "vietnamese"), never
     * inside a word ("oman" in "woman"). $text folded with spaces. Pure.
     */
    private static function wordsStartWith(string $text, string $term): bool
    {
        $words = $text === '' ? [] : explode(' ', $text);
        foreach (array_keys($words) as $i) {
            $acc = '';
            for ($j = $i; $j < count($words) && $j < $i + 4; $j++) {
                $acc .= $words[$j];
                if (str_starts_with($acc, $term)) {
                    return true;
                }
                if (!str_starts_with($term, $acc)) {
                    break;
                }
            }
        }
        return false;
    }

    /** The words that give the answer: the reveal's city and country (folded, words kept apart). Pure. */
    public static function answerTerms(array $c): array
    {
        $terms = [];
        foreach ([(string) ($c['reveal']['city'] ?? ''), (string) ($c['reveal']['country'] ?? '')] as $t) {
            $f = self::fold($t, true);
            if (mb_strlen(str_replace(' ', '', $f)) >= 3) {
                $terms[$f] = true;
            }
        }
        return array_keys($terms);
    }

    /** The correct choice ({label, correct}), or null. Pure. */
    public static function correct(array $c): ?array
    {
        foreach ($c['choices'] ?? [] as $ch) {
            if (is_array($ch) && !empty($ch['correct'])) {
                return $ch;
            }
        }
        return null;
    }

    /** The video's length for a clip of $clipSeconds (unknown: an estimate from a 6 s clip), as whereTiming.js. Pure. */
    public static function videoSeconds(?float $clipSeconds = null): float
    {
        return round(max(self::MIN_REVEAL, $clipSeconds ?? 6.0) + self::AFTER_REVEAL, 1);
    }
}
