<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\TextBlock;

/**
 * Translations of the welcome message's templates (2026-12-26, Welcome, Admin › Messages › Welcome), in one call, with
 * the Claude API (ANTHROPIC_API_KEY, as HiQuestionTranslate). Returns [locale => [field => text]], or [] without a key
 * or on an error: the English then shows for those languages until a hand edit.
 */
final class WelcomeTranslate
{
    /** Why the last call gave nothing (shown in Admin), or null. */
    public static ?string $error = null;

    /** @param array<string,string> $fields field => English */
    public static function translate(array $fields): array
    {
        self::$error = null;
        $key = trim((string) getenv('ANTHROPIC_API_KEY'));
        if ($key === '') { self::$error = 'ANTHROPIC_API_KEY is not set on the server.'; return []; }
        if (!class_exists(Client::class)) { self::$error = 'The Anthropic SDK is not installed.'; return []; }
        if ($fields === []) return [];
        $locales = array_values(array_filter(DailyI18n::LOCALES, static fn (string $l) => $l !== 'en'));
        $names = array_map('strval', array_keys($fields));
        // One list of {locale, field...} (2026-12-26): an object per language as its own key made a grammar the API refuses
        // as too large ("The compiled grammar is too large").
        $entry = ['type' => 'object', 'additionalProperties' => false, 'required' => array_merge(['locale'], $names),
                  'properties' => ['locale' => ['type' => 'string', 'enum' => $locales]] + array_fill_keys($names, ['type' => 'string'])];
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['translations'],
                   'properties' => ['translations' => ['type' => 'array', 'items' => $entry]]];
        $prompt = "Translate these texts of the Hilads app into each language below. They are the private welcome message that "
            . "Jacques, who makes Hilads, sends to each new player, and the labels of the button under it (short, like a button). "
            . "Write it as Jacques would say it to a friend: warm, simple, informal (tu in French, tú in Spanish, du in German, "
            . "kamu in Indonesian, and so on), and never a gendered word for the player where a standard neutral phrasing exists (Spanish \"te doy la bienvenida\", Italian \"ti do il benvenuto\", never invented forms such as \"bienvenide\", \"benvenutə\", \"bienvenid@\", \"bienvenidx\" or \"(a)\" endings). Keep {name}, {challenge} and {city} "
            . "exactly as they are, and keep the square brackets around the part with {city}: that part is removed when the "
            . "player has no city, so the sentence must read well both with it and without it. Keep 'Hilads' as it is. Use the app's own words: 'challenge' is défi in French, reto in "
            . "Spanish, tantangan in Indonesian (the everyday word for a challenge in the other languages). In French, \"I made Hilads to discover how people "
            . "live around the world\" is exactly \"j'ai fait Hilads pour découvrir la vie des gens à travers le monde\": say it as simply and "
            . "personally in every language. Keep the meaning exact; add nothing.\n\nGive one entry per language, every language once. Languages: " . implode(', ', $locales)
            . " (pt-br Brazilian, pt-pt European Portuguese, zh-hans Simplified, zh-hant Traditional Chinese, fil Filipino).\n\nTexts (key: text):\n";
        foreach ($fields as $k => $t) $prompt .= "{$k}: {$t}\n";
        try {
            $client = new Client(apiKey: $key);
            $message = $client->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: WinnerTranslate::MODEL,
                outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
                requestOptions: ['timeout' => 120.0, 'maxRetries' => 1],
            );
        } catch (\Throwable $e) {
            error_log('[welcome-translate] ' . $e->getMessage());
            self::$error = 'The translation call failed: ' . mb_substr($e->getMessage(), 0, 300);
            return [];
        }
        if ($message->stopReason !== 'end_turn') { self::$error = 'The translation stopped early (' . $message->stopReason . ').'; return []; }
        $json = '';
        foreach ($message->content as $block) if ($block instanceof TextBlock) $json .= $block->text;
        $data = json_decode($json, true);
        if (!is_array($data)) { self::$error = 'The translation came back unreadable.'; return []; }
        $out = [];
        foreach ((array) ($data['translations'] ?? []) as $row) {
            $l = (string) ($row['locale'] ?? '');
            if (!in_array($l, $locales, true)) continue;
            foreach ($names as $k) {
                $t = trim((string) ($row[$k] ?? ''));
                if ($t !== '') $out[$l][$k] = $t;
            }
        }
        if ($out === []) self::$error = 'The translation came back without any language.';
        return $out;
    }
}
