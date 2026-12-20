<?php

declare(strict_types=1);

/**
 * The city questions of the day in the 19 app languages (2026-12-20): src/hi_questions_i18n.json maps each built-in
 * English template (HiQuestions::CITY, {city} placeholder) to its 18 translations. A question written in Admin that is
 * not one of them has no translation: readers get the English text.
 */
final class HiQuestionsI18n
{
    private static ?array $map = null;

    private static function map(): array
    {
        if (self::$map === null) {
            $raw = @file_get_contents(__DIR__ . '/hi_questions_i18n.json');
            self::$map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        }
        return self::$map;
    }

    /**
     * The English template behind a posted question: payload.template when it was stored (since 2026-12-20), else the
     * one that renders to the posted text for that city (older rows), else null.
     */
    public static function templateOf(array $payload, string $text, ?string $cityName): ?string
    {
        if (!empty($payload['template']) && is_string($payload['template'])) return $payload['template'];
        foreach (array_keys(self::map()) as $t) {
            if (HiQuestions::render($t, $cityName) === $text) return $t;
        }
        return null;
    }

    /**
     * A posted question's translations when its city isn't at hand: the template that matches the text (the {city}
     * part read back from it), translated with that city; {} when none matches (a question written in Admin).
     */
    public static function forText(array $payload, string $text): array
    {
        $templates = !empty($payload['template']) && is_string($payload['template']) ? [$payload['template']] : array_keys(self::map());
        foreach ($templates as $t) {
            $re = '/^' . str_replace(preg_quote('{city}', '/'), '(.+)', preg_quote($t, '/')) . '$/us';
            if (preg_match($re, $text, $m)) return self::all($t, $m[1] ?? null);
        }
        return [];
    }

    /** {locale: text} with the city in it, English included; only English when the template has no translations. */
    public static function all(string $template, ?string $cityName): array
    {
        $out = ['en' => HiQuestions::render($template, $cityName)];
        foreach (self::map()[$template] ?? [] as $loc => $t) $out[$loc] = HiQuestions::render((string) $t, $cityName);
        return $out;
    }
}
