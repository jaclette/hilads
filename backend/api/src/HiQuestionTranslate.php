<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\TextBlock;

/**
 * Translations of a Hi question written in Admin (2026-12-24): the question and its quick answers, in one call, with
 * the Claude API (ANTHROPIC_API_KEY, as WinnerTranslate). Returns ['text' => {locale: text}, 'choices' => [key =>
 * {locale: label}]], or [] without a key or on an error: the question then shows in English.
 */
final class HiQuestionTranslate
{
    /** @param array<string,string> $labels key => English label */
    public static function translate(string $question, array $labels): array
    {
        $key = trim((string) getenv('ANTHROPIC_API_KEY'));
        if ($key === '' || !class_exists(Client::class)) return [];
        $locales = array_values(array_filter(DailyI18n::LOCALES, static fn(string $l) => $l !== 'en'));
        $entry = ['type' => 'object', 'additionalProperties' => false, 'required' => array_merge(['question'], array_map('strval', array_keys($labels))),
                  'properties' => ['question' => ['type' => 'string']] + array_fill_keys(array_map('strval', array_keys($labels)), ['type' => 'string'])];
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => $locales, 'properties' => array_fill_keys($locales, $entry)];
        $prompt = "Translate this question of the day from the Hilads app, and its quick answers, into each language below. "
            . "Players around the world answer it about their own city. Keep it short and natural, as a friend would say it; "
            . "address the player informally (tu, du, tú...). Keep the placeholder {city} exactly as it is. Quick answers stay "
            . "very short, like buttons. Keep the meaning exact; add nothing.\n\nLanguages (keys): " . implode(', ', $locales)
            . " (pt-br Brazilian, pt-pt European Portuguese, zh-hans Simplified, zh-hant Traditional Chinese, fil Filipino).\n\n"
            . "Question: " . $question . "\nQuick answers (key: text):\n";
        foreach ($labels as $k => $l) $prompt .= "{$k}: {$l}\n";
        try {
            $client = new Client(apiKey: $key);
            $message = $client->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: WinnerTranslate::MODEL,
                outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
                requestOptions: ['timeout' => 90.0, 'maxRetries' => 1],
            );
        } catch (\Throwable $e) {
            error_log('[hi-translate] ' . $e->getMessage());
            return [];
        }
        if ($message->stopReason !== 'end_turn') return [];
        $json = '';
        foreach ($message->content as $block) if ($block instanceof TextBlock) $json .= $block->text;
        $data = json_decode($json, true);
        if (!is_array($data)) return [];
        $out = ['text' => [], 'choices' => []];
        foreach ($locales as $l) {
            $q = trim((string) ($data[$l]['question'] ?? ''));
            if ($q !== '' && str_contains($q, '{city}') === str_contains($question, '{city}')) $out['text'][$l] = $q;
            foreach ($labels as $k => $_) {
                $t = trim((string) ($data[$l][(string) $k] ?? ''));
                if ($t !== '' && mb_strlen($t) <= 60) $out['choices'][$k][$l] = $t;
            }
        }
        return $out;
    }
}
