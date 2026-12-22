<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\TextBlock;

/**
 * Translations of a day's winner's challenge, generated when the back office approves it (WinnerChallenge::approve),
 * with the Claude API (ANTHROPIC_API_KEY, a Render environment variable). Returns {locale: text} for the 18 other
 * locales, or [] without a key, on a refusal or an error: the challenge stays in English and the back office
 * translates it by hand in the challenge's editor, where the generated ones can be read and corrected too.
 */
final class WinnerTranslate
{
    public const MODEL = 'claude-opus-5-5';

    public static function translate(string $english): array
    {
        $key = trim((string) getenv('ANTHROPIC_API_KEY'));
        if ($key === '' || !class_exists(Client::class)) {
            return [];
        }
        $locales = DailyI18n::others();
        $schema  = ['type' => 'object', 'additionalProperties' => false, 'required' => $locales,
                    'properties' => array_fill_keys($locales, ['type' => 'string'])];
        $prompt = "Translate this photo challenge from the Hilads app into each language below. It is one short sentence "
            . "that asks players around the world to photograph something today. Keep it short and natural, as a friend "
            . "would say it; address the player informally (tu, du, tú...). Keep the brand name Hilads in Latin letters. "
            . "Keep the meaning exact; add nothing.\n\nLanguages (keys): " . implode(', ', $locales)
            . " (pt-br Brazilian, pt-pt European Portuguese, zh-hans Simplified, zh-hant Traditional Chinese, fil Filipino).\n\n"
            . "Challenge: " . $english;

        $client  = new Client(apiKey: $key);
        $message = $client->messages->create(
            maxTokens: 8000,
            messages: [['role' => 'user', 'content' => $prompt]],
            model: self::MODEL,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
            requestOptions: ['timeout' => 90.0, 'maxRetries' => 1],
        );
        if ($message->stopReason !== 'end_turn') {
            error_log('[winner] translation stopped: ' . $message->stopReason);
            return [];
        }
        $json = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $json .= $block->text;
            }
        }
        $data = json_decode($json, true);
        $out  = [];
        foreach ($locales as $l) {
            $t = is_array($data) && is_string($data[$l] ?? null) ? trim($data[$l]) : '';
            if ($t !== '' && mb_strlen($t) <= DailyAdminService::TEXT_MAX) {
                $out[$l] = $t;
            }
        }
        return $out;
    }
}
