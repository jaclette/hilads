<?php

declare(strict_types=1);

/**
 * "Different Worlds by Hilads", "moment" format (dw_topics.format 'moment'): one short clip of our own footage, full
 * screen (9:16, cover), timed captions shown one at a time in the hook's bubble at the top; at freeze.at the picture
 * holds that frame and punches in quickly on its subject (freeze.zoom), then one or two freeze texts follow one another
 * in the same bubble (never together), the last one with the "Different Worlds by Hilads" mark and hilads.live under it,
 * on the frozen frame (no separate end card). Keeps the clip's sound by default (normalized, faded out at the end, a
 * silent copy too). Rendered on the Mac (tools/promo/src/Moment.jsx, src/momentTiming.js, worlds.mjs renderMoment).
 *
 * A package's content: {format: "moment", topic?, captions: [{text, accent?, from, to}] (1 to 6, seconds into the clip,
 * in order, never overlapping, none past the freeze), freeze: {at (seconds into the clip), zoom?: {x, y (the subject's
 * point as fractions of the frame), scale (1 to 3), target_y? (where that point ends on the screen, a fraction of the
 * height)}, texts: [{text, accent?, seconds}] (1 or 2)}, caption, pinned_comment, hashtags (3 to 5, always
 * #differentworlds), keep_audio? (true by default), clip? (set by the Mac's upload: {source: "upload", url, credit,
 * ai_generated})}. accent: words of that text in brand yellow, slightly larger, exactly as written there.
 * The clip is our own footage, uploaded with `npm run worlds -- <day> --clip <file>` (no credit on screen).
 */
final class DwMoment
{
    public const MAX_CAPTIONS = 6;
    public const CAPTION_WORDS = 6;
    public const FREEZE_TEXTS = 2;
    public const FREEZE_WORDS = 8;
    public const MIN_TEXT_SECONDS = 0.6;
    public const MAX_TEXT_SECONDS = 4.0;
    public const MAX_ZOOM = 3.0;
    public const MAX_FREEZE_AT = 30.0;
    public const MIN_HASHTAGS = 3;
    public const MAX_HASHTAGS = 5;
    public const BRAND_TAG = '#differentworlds';

    /** The texts and timings a package can have edited in Admin › Worlds (DwStudio::editTarget). */
    public const EDITABLE = '/^(captions\.[0-5]\.(text|accent|from|to)|freeze\.at|freeze\.zoom\.(x|y|scale|target_y)|freeze\.texts\.[01]\.(text|accent|seconds)|pinned_comment|keep_audio)$/';

    public static function isMoment(array $c): bool
    {
        return ($c['format'] ?? null) === 'moment';
    }

    /** [errors (block the import or the edit), warnings]. Pure. */
    public static function validate(array $c): array
    {
        $errors = [];
        $warn = [];
        $num = static fn($v): bool => is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)));
        $words = static fn(string $s): int => DwStudio::screenWords($s);
        $accentOk = static function (array $t, string $label) use (&$errors): void {
            $a = trim((string) ($t['accent'] ?? ''));
            if ($a !== '' && mb_stripos((string) ($t['text'] ?? ''), $a) === false) {
                $errors[] = $label . ': the accent "' . $a . '" must be words of its text, as written there.';
            }
        };

        $freeze = $c['freeze'] ?? null;
        $at = is_array($freeze) && $num($freeze['at'] ?? null) ? (float) $freeze['at'] : null;
        if (!is_array($freeze)) {
            $errors[] = '"freeze" is missing: {at, zoom?, texts: [{text, seconds}]}.';
        } elseif ($at === null || $at <= 0 || $at > self::MAX_FREEZE_AT) {
            $errors[] = '"freeze.at": the second of the clip to freeze on (above 0, ' . self::MAX_FREEZE_AT . ' at most).';
        }

        $captions = $c['captions'] ?? null;
        if (!is_array($captions) || !array_is_list($captions) || $captions === []) {
            $errors[] = '"captions" must be a list of {text, from, to} (1 to ' . self::MAX_CAPTIONS . ').';
        } elseif (count($captions) > self::MAX_CAPTIONS) {
            $errors[] = '"captions": ' . count($captions) . ', ' . self::MAX_CAPTIONS . ' at most.';
        } else {
            $prevTo = 0.0;
            foreach ($captions as $i => $cap) {
                $label = 'Caption ' . ($i + 1);
                if (!is_array($cap)) {
                    $errors[] = $label . ': {text, from, to} expected.';
                    continue;
                }
                $text = trim((string) ($cap['text'] ?? ''));
                if ($text === '') {
                    $errors[] = $label . ': the text is missing.';
                } elseif ($words($text) > self::CAPTION_WORDS) {
                    $errors[] = $label . ': ' . $words($text) . ' words, ' . self::CAPTION_WORDS . ' at most.';
                }
                $accentOk($cap, $label);
                if (!$num($cap['from'] ?? null) || !$num($cap['to'] ?? null)) {
                    $errors[] = $label . ': "from" and "to" are seconds into the clip.';
                    continue;
                }
                $from = (float) $cap['from'];
                $to = (float) $cap['to'];
                if ($from < 0 || $to <= $from) {
                    $errors[] = $label . ': from ' . $from . ' s to ' . $to . ' s (it must end after it starts).';
                } elseif ($from < $prevTo - 0.001) {
                    $errors[] = $label . ': starts at ' . $from . ' s, before the caption before it ends (' . $prevTo . ' s): one caption at a time.';
                } elseif ($at !== null && $to > $at + 0.001) {
                    $errors[] = $label . ': ends at ' . $to . ' s, after the freeze (' . $at . ' s).';
                }
                $prevTo = max($prevTo, $to);
            }
        }

        if (is_array($freeze)) {
            $zoom = $freeze['zoom'] ?? null;
            if ($zoom !== null) {
                if (!is_array($zoom)) {
                    $errors[] = '"freeze.zoom": {x, y, scale, target_y?}.';
                } else {
                    foreach (['x', 'y'] as $k) {
                        if (!$num($zoom[$k] ?? null) || (float) $zoom[$k] < 0 || (float) $zoom[$k] > 1) {
                            $errors[] = '"freeze.zoom.' . $k . '": a fraction of the frame, 0 to 1.';
                        }
                    }
                    if (!$num($zoom['scale'] ?? null) || (float) $zoom['scale'] < 1 || (float) $zoom['scale'] > self::MAX_ZOOM) {
                        $errors[] = '"freeze.zoom.scale": 1 (no zoom) to ' . self::MAX_ZOOM . '.';
                    } elseif ((float) $zoom['scale'] > 2.5) {
                        $warn[] = 'Zoom ×' . $zoom['scale'] . ': phone footage gets soft above ×2 to ×2.5, check the freeze.';
                    }
                    if (isset($zoom['target_y']) && $zoom['target_y'] !== '' && (!$num($zoom['target_y']) || (float) $zoom['target_y'] < 0.2 || (float) $zoom['target_y'] > 0.85)) {
                        $errors[] = '"freeze.zoom.target_y": where the subject ends on the screen, 0.2 to 0.85 of the height.';
                    }
                }
            }
            $texts = $freeze['texts'] ?? null;
            if (!is_array($texts) || !array_is_list($texts) || $texts === [] || count($texts) > self::FREEZE_TEXTS) {
                $errors[] = '"freeze.texts": 1 or ' . self::FREEZE_TEXTS . ' texts {text, seconds}, shown one after the other.';
            } else {
                foreach ($texts as $i => $t) {
                    $label = 'Freeze text ' . ($i + 1);
                    $text = is_array($t) ? trim((string) ($t['text'] ?? '')) : '';
                    if ($text === '') {
                        $errors[] = $label . ': the text is missing.';
                        continue;
                    }
                    if ($words($text) > self::FREEZE_WORDS) {
                        $errors[] = $label . ': ' . $words($text) . ' words, ' . self::FREEZE_WORDS . ' at most.';
                    }
                    $accentOk($t, $label);
                    if (!$num($t['seconds'] ?? null) || (float) $t['seconds'] < self::MIN_TEXT_SECONDS || (float) $t['seconds'] > self::MAX_TEXT_SECONDS) {
                        $errors[] = $label . ': "seconds" from ' . self::MIN_TEXT_SECONDS . ' to ' . self::MAX_TEXT_SECONDS . '.';
                    }
                }
            }
        }

        if (isset($c['keep_audio']) && !is_bool($c['keep_audio'])) {
            $errors[] = '"keep_audio" must be true or false.';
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
        if (!isset($c['clip']['url'])) {
            $warn[] = 'No clip yet: upload ours from the Mac (npm run worlds -- <day> --clip <file>).';
        }
        return [$errors, $warn];
    }

    /** The content with its texts trimmed, its timings as numbers, keep_audio a bool (true unless set false). Pure. */
    public static function normalize(array $c): array
    {
        $c['format'] = 'moment';
        foreach (['topic', 'caption', 'pinned_comment'] as $k) {
            if (isset($c[$k])) {
                $c[$k] = trim((string) $c[$k]);
            }
        }
        $c['keep_audio'] = !array_key_exists('keep_audio', $c) ? true : self::truthy($c['keep_audio']);
        $text = static function (array $t, array $nums): array {
            $out = ['text' => trim((string) ($t['text'] ?? ''))];
            $a = trim((string) ($t['accent'] ?? ''));
            if ($a !== '') {
                $out['accent'] = $a;
            }
            foreach ($nums as $k) {
                $out[$k] = round((float) ($t[$k] ?? 0), 2);
            }
            return $out;
        };
        $c['captions'] = array_values(array_map(static fn($cap) => $text((array) $cap, ['from', 'to']), $c['captions'] ?? []));
        $f = (array) ($c['freeze'] ?? []);
        $freeze = ['at' => round((float) ($f['at'] ?? 0), 2)];
        if (is_array($f['zoom'] ?? null)) {
            $z = $f['zoom'];
            $freeze['zoom'] = ['x' => round((float) ($z['x'] ?? 0.5), 4), 'y' => round((float) ($z['y'] ?? 0.5), 4), 'scale' => round((float) ($z['scale'] ?? 1), 2)];
            if (isset($z['target_y']) && $z['target_y'] !== '') {
                $freeze['zoom']['target_y'] = round((float) $z['target_y'], 3);
            }
        }
        $freeze['texts'] = array_values(array_map(static fn($t) => $text((array) $t, ['seconds']), $f['texts'] ?? []));
        $c['freeze'] = $freeze;
        $c['hashtags'] = array_values(array_map(static fn($t) => '#' . ltrim(trim((string) $t), '#'), $c['hashtags'] ?? []));
        return $c;
    }

    public static function truthy(mixed $v): bool
    {
        return is_bool($v) ? $v : in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
    }

    /** The video's length, as momentTiming.js: the clip up to the freeze, then every freeze text. Pure. */
    public static function videoSeconds(array $c): float
    {
        $sum = array_sum(array_map(static fn($t) => max(self::MIN_TEXT_SECONDS, (float) ($t['seconds'] ?? 1.5)), $c['freeze']['texts'] ?? []));
        return round(max(0.2, (float) ($c['freeze']['at'] ?? 0)) + $sum, 1);
    }
}
