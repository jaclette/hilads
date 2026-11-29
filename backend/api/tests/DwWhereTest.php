<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DwSlides.php';
require_once __DIR__ . '/../src/DwReaction.php';
require_once __DIR__ . '/../src/DwRace.php';
require_once __DIR__ . '/../src/DwWhere.php';
require_once __DIR__ . '/../src/DwStudio.php';

final class DwWhereTest extends TestCase
{
    private function content(): array
    {
        return ['format' => 'where', 'topic' => 'Where is this bar?', 'hook' => 'Where is this bar? 🌍',
                'choices' => [['label' => 'Bangkok'], ['label' => 'Barcelona'], ['label' => 'Saigon', 'correct' => true]],
                'reveal' => ['flag' => '🇻🇳', 'city' => 'Saigon', 'country' => 'Vietnam'], 'reveal_line' => 'Yes, this is Vietnam.',
                'closing_question' => 'Did you get it right?', 'caption' => 'Where is this bar? 🌍 Guess before the end.',
                'pinned_comment' => 'A, B or C? Tell me what you guessed 👇',
                'hashtags' => ['#guesstheplace', '#whereintheworld', '#nightlife', '#travel', '#differentworlds']];
    }

    public function testValidPackage(): void
    {
        [$errors] = DwWhere::validate($this->content());
        $this->assertSame([], $errors);
        $this->assertTrue(DwWhere::isWhere($this->content()));
        $this->assertSame('Saigon', DwWhere::correct($this->content())['label']);
    }

    public function testExactlyOneCorrectChoice(): void
    {
        $none = $this->content();
        $none['choices'][2]['correct'] = false;
        $this->assertStringContainsString('exactly one', implode(' ', DwWhere::validate($none)[0]));
        $two = $this->content();
        $two['choices'][0]['correct'] = true;
        $this->assertStringContainsString('exactly one', implode(' ', DwWhere::validate($two)[0]));
    }

    public function testChoiceCountAndWordLimits(): void
    {
        $one = $this->content();
        $one['choices'] = [['label' => 'Saigon', 'correct' => true]];
        $this->assertNotSame([], DwWhere::validate($one)[0]);
        $five = $this->content();
        $five['choices'] = array_merge($five['choices'], [['label' => 'Lima'], ['label' => 'Oslo']]);
        $this->assertNotSame([], DwWhere::validate($five)[0]);
        $long = $this->content();
        $long['hook'] = 'Where in the whole world is this crazy bar? 🌍';
        $this->assertStringContainsString('"hook"', implode(' ', DwWhere::validate($long)[0]));
        $line = $this->content();
        $line['reveal_line'] = 'Yes, this really is a bar in Vietnam.';
        $this->assertStringContainsString('"reveal_line"', implode(' ', DwWhere::validate($line)[0]));
    }

    public function testRequiredFields(): void
    {
        foreach (['hook', 'reveal_line', 'closing_question', 'caption', 'pinned_comment'] as $k) {
            $c = $this->content();
            unset($c[$k]);
            $this->assertStringContainsString('"' . $k . '"', implode(' ', DwWhere::validate($c)[0]), $k);
        }
        $c = $this->content();
        unset($c['reveal']['city']);
        $this->assertStringContainsString('"reveal.city"', implode(' ', DwWhere::validate($c)[0]));
    }

    public function testAccentsAndAudio(): void
    {
        $c = $this->content();
        $c['hook'] = 'Where is this crazy bar? 🌍';
        $c['hook_accent'] = 'crazy';
        $c['closing_question'] = 'Want the address? Comment 👉';
        $c['closing_accent'] = 'Comment 👉';
        $c['keep_audio'] = true;
        $this->assertSame([], DwWhere::validate($c)[0]);
        $bad = $c;
        $bad['hook_accent'] = 'wild';
        $this->assertStringContainsString('"hook_accent"', implode(' ', DwWhere::validate($bad)[0]));
        $bad = $c;
        $bad['keep_audio'] = 'yes';
        $this->assertStringContainsString('"keep_audio"', implode(' ', DwWhere::validate($bad)[0]));
        $this->assertFalse(DwWhere::normalize($this->content())['keep_audio']);
        $this->assertTrue(DwWhere::normalize($c)['keep_audio']);
    }

    public function testHashtagsRequiredWithTheBrandTag(): void
    {
        $c = $this->content();
        unset($c['hashtags']);
        $this->assertStringContainsString('"hashtags" is missing', implode(' ', DwWhere::validate($c)[0]));
        $c['hashtags'] = ['#travel', '#differentworlds'];
        $this->assertStringContainsString('3 to 5', implode(' ', DwWhere::validate($c)[0]));
        $c['hashtags'] = ['#travel', '#nightlife', '#guesstheplace'];
        $this->assertStringContainsString('#differentworlds is missing', implode(' ', DwWhere::validate($c)[0]));
        $c['hashtags'] = ['#travel', '#nightlife', '#DifferentWorlds'];
        $this->assertSame([], DwWhere::validate($c)[0]);
    }

    public function testNeverGivesTheAnswerAway(): void
    {
        $c = $this->content();
        $c['hashtags'] = ['#travel', '#saigonnights', '#differentworlds'];
        $this->assertStringContainsString('#saigonnights gives the answer away', implode(' ', DwWhere::validate($c)[0]));
        $c = $this->content();
        $c['hashtags'] = ['#travel', '#VietNam', '#differentworlds'];
        $this->assertStringContainsString('gives the answer away', implode(' ', DwWhere::validate($c)[0]));
        $c = $this->content();
        $c['caption'] = 'Guess this bar in Việt Nam before the end.';
        $this->assertStringContainsString('"caption" gives the answer away', implode(' ', DwWhere::validate($c)[0]));
        // A word that only contains the country's letters is fine in the caption ("Oman" in "woman").
        $c = $this->content();
        $c['reveal'] = ['flag' => '🇴🇲', 'city' => 'Muscat', 'country' => 'Oman'];
        $c['choices'] = [['label' => 'Doha'], ['label' => 'Muscat', 'correct' => true]];
        $c['caption'] = 'One woman, one bar. Guess before the end.';
        $this->assertSame([], DwWhere::validate($c)[0]);
    }

    public function testNormalizeKeepsTheCaption(): void
    {
        $n = DwWhere::normalize($this->content());
        $this->assertSame('Where is this bar? 🌍 Guess before the end.', $n['caption']);
        $this->assertSame([false, false, true], array_column($n['choices'], 'correct'));
        $this->assertSame('Did you get it right?', DwStudio::question($n));
    }
}
