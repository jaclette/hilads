<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PollsTest extends TestCase
{
    private const LOCALES = ['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'fil', 'th', 'id', 'hi', 'ru', 'ar'];

    public function testTextFallsBackToBaseThenEnglish(): void
    {
        $m = ['en' => 'Hello', 'pt-br' => 'Olá', 'fr' => 'Salut'];
        $this->assertSame('Salut', Polls::text($m, 'fr'));
        $this->assertSame('Olá', Polls::text($m, 'pt-pt'));
        $this->assertSame('Hello', Polls::text($m, 'ja'));
        $this->assertSame('Hello', Polls::text($m, null));
        $this->assertSame('', Polls::text(null, 'fr'));
    }

    public function testFirstPollHasEveryLanguage(): void
    {
        $seed = json_decode((string) file_get_contents(__DIR__ . '/../data/poll_what_brought_you.json'), true);
        $this->assertIsArray($seed);
        $maps = [$seed['question'], $seed['followup_question'], $seed['push_title'], $seed['push_body']];
        foreach (array_merge($seed['options'], $seed['followup_options']) as $o) $maps[] = $o['label'];
        foreach ($maps as $m) {
            foreach (self::LOCALES as $l) $this->assertNotEmpty($m[$l] ?? null, "missing $l");
        }
        $this->assertSame(['trip', 'daily', 'people', 'life'], array_column($seed['options'], 'key'));
        $this->assertSame(['home', 'moved', 'road'], array_column($seed['followup_options'], 'key'));
        $this->assertSame('Quick question from the Hilads founder', $seed['push_title']['en']);
        $this->assertSame('What brought you to Hilads? One tap, and you see what everyone said.', $seed['push_body']['en']);
    }
}
