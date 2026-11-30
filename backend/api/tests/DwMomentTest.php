<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/DailyClock.php';
require_once __DIR__ . '/../src/DwSlides.php';
require_once __DIR__ . '/../src/DwReaction.php';
require_once __DIR__ . '/../src/DwRace.php';
require_once __DIR__ . '/../src/DwWhere.php';
require_once __DIR__ . '/../src/DwMoment.php';
require_once __DIR__ . '/../src/DwStudio.php';

final class DwMomentTest extends TestCase
{
    /** The first moment package (2026-11-30, second video): "Same human, different worlds". */
    private function content(): array
    {
        return ['format' => 'moment', 'keep_audio' => true,
                'captions' => [['text' => "Cat's world 😌", 'from' => 0, 'to' => 1.4], ['text' => "Dog's world 😒", 'from' => 1.4, 'to' => 2.81]],
                'freeze' => ['at' => 2.81, 'zoom' => ['x' => 0.4361, 'y' => 0.568, 'scale' => 2.0, 'target_y' => 0.58],
                             'texts' => [['text' => 'Same human. Different worlds.', 'accent' => 'Different worlds', 'seconds' => 1.5],
                                         ['text' => 'Is your dog this jealous too? 👇', 'seconds' => 1.5]]],
                'caption' => 'Same human. Different worlds. 🐱🐶 Is your dog this jealous too?',
                'pinned_comment' => 'Tell me about your jealous dog 👇 hilads.live',
                'hashtags' => ['#catsanddogs', '#jealousdog', '#dogsoftiktok', '#funnypets', '#differentworlds']];
    }

    private function errors(array $c): string
    {
        return implode(' | ', DwMoment::validate($c)[0]);
    }

    public function testValidPackage(): void
    {
        [$errors, $warn] = DwMoment::validate($this->content());
        $this->assertSame([], $errors);
        $this->assertTrue(DwMoment::isMoment($this->content()));
        $this->assertStringContainsString('No clip yet', implode(' ', $warn));
        $this->assertContains('moment', DwStudio::FORMATS);
        $this->assertSame([], DwStudio::slidePlan($this->content()), 'no slides: the video render draws it');
    }

    /** The same length as tools/promo/src/momentTiming.js (5.8 s for this package: 2.81 + 1.5 + 1.5, whole frames). */
    public function testVideoSeconds(): void
    {
        $this->assertSame(5.8, DwMoment::videoSeconds($this->content()));
    }

    public function testCaptionsOneAtATimeAndBeforeTheFreeze(): void
    {
        $overlap = $this->content();
        $overlap['captions'][1]['from'] = 1.2;
        $this->assertStringContainsString('one caption at a time', $this->errors($overlap));
        $late = $this->content();
        $late['captions'][1]['to'] = 3.2;
        $this->assertStringContainsString('after the freeze', $this->errors($late));
        $backwards = $this->content();
        $backwards['captions'][0]['to'] = 0;
        $this->assertStringContainsString('must end after it starts', $this->errors($backwards));
        $none = $this->content();
        $none['captions'] = [];
        $this->assertStringContainsString('"captions"', $this->errors($none));
        $long = $this->content();
        $long['captions'][0]['text'] = 'one two three four five six seven';
        $this->assertStringContainsString('7 words', $this->errors($long));
    }

    public function testFreezeTextsOneOrTwo(): void
    {
        $three = $this->content();
        $three['freeze']['texts'][] = ['text' => 'A third one', 'seconds' => 1];
        $this->assertStringContainsString('1 or 2 texts', $this->errors($three));
        $none = $this->content();
        $none['freeze']['texts'] = [];
        $this->assertStringContainsString('1 or 2 texts', $this->errors($none));
        $short = $this->content();
        $short['freeze']['texts'][0]['seconds'] = 0.2;
        $this->assertStringContainsString('"seconds"', $this->errors($short));
        $noAt = $this->content();
        unset($noAt['freeze']['at']);
        $this->assertStringContainsString('"freeze.at"', $this->errors($noAt));
    }

    public function testAccentMustBeWordsOfItsText(): void
    {
        $c = $this->content();
        $c['freeze']['texts'][0]['accent'] = 'Other worlds';
        $this->assertStringContainsString('Freeze text 1: the accent', $this->errors($c));
        $c = $this->content();
        $c['captions'][1]['accent'] = 'cat';
        $this->assertStringContainsString('Caption 2: the accent', $this->errors($c));
        $c['captions'][1]['accent'] = "dog's";   // case-insensitive, as the where format
        $this->assertSame('', $this->errors($c));
    }

    public function testZoomBounds(): void
    {
        $c = $this->content();
        $c['freeze']['zoom']['scale'] = 4;
        $this->assertStringContainsString('"freeze.zoom.scale"', $this->errors($c));
        $c['freeze']['zoom']['scale'] = 2.8;
        $this->assertSame('', $this->errors($c));
        $this->assertStringContainsString('soft', implode(' ', DwMoment::validate($c)[1]));
        $c['freeze']['zoom']['x'] = 1.2;
        $this->assertStringContainsString('"freeze.zoom.x"', $this->errors($c));
        $noZoom = $this->content();
        unset($noZoom['freeze']['zoom']);
        $this->assertSame('', $this->errors($noZoom), 'the zoom is optional');
    }

    public function testPostRules(): void
    {
        $c = $this->content();
        $c['caption'] = 'Same human #differentworlds';
        $this->assertStringContainsString('No "#" in the caption', $this->errors($c));
        $c = $this->content();
        $c['hashtags'] = ['#cats', '#dogs'];
        $this->assertStringContainsString('2, 3 to 5 expected', $this->errors($c));
        $c['hashtags'] = ['#cats', '#dogs', '#pets'];
        $this->assertStringContainsString('#differentworlds is missing', $this->errors($c));
        $c = $this->content();
        $c['pinned_comment'] = ' ';
        $this->assertStringContainsString('"pinned_comment"', $this->errors($c));
    }

    /** The admin saves strings (worlds_field): normalize turns them back into numbers and a bool, drops an empty accent. */
    public function testNormalizeAfterAnEdit(): void
    {
        $c = $this->content();
        $c['captions'][0]['to'] = '1.35';
        $c['freeze']['texts'][1]['accent'] = '';
        $c['freeze']['zoom']['target_y'] = '';
        $c['keep_audio'] = 'false';
        $n = DwMoment::normalize($c);
        $this->assertSame(1.35, $n['captions'][0]['to']);
        $this->assertArrayNotHasKey('accent', $n['freeze']['texts'][1]);
        $this->assertArrayNotHasKey('target_y', $n['freeze']['zoom']);
        $this->assertFalse($n['keep_audio']);
        $this->assertSame([], DwMoment::validate($n)[0]);
        // keep_audio is on unless set off.
        $c = $this->content();
        unset($c['keep_audio']);
        $this->assertTrue(DwMoment::normalize($c)['keep_audio']);
    }

    public function testEditableFields(): void
    {
        $c = $this->content();
        foreach (['captions.0.text', 'captions.1.from', 'captions.1.to', 'captions.0.accent', 'freeze.at', 'freeze.zoom.scale',
                  'freeze.zoom.target_y', 'freeze.texts.0.text', 'freeze.texts.1.seconds', 'freeze.texts.0.accent', 'keep_audio',
                  'pinned_comment', 'caption', 'hashtags', 'topic'] as $path) {
            $this->assertNotNull(DwStudio::editTarget($c, $path), $path);
        }
        foreach (['freeze.texts.2.text', 'captions.6.text', 'hook', 'choices', 'clip.url', 'format'] as $path) {
            $this->assertNull(DwStudio::editTarget($c, $path), $path);
        }
    }

    public function testQuestionIsTheLastFreezeText(): void
    {
        $this->assertSame('Is your dog this jealous too? 👇', DwStudio::question($this->content()));
    }

    /** A second video on a date: the day key "YYYY-MM-DD.2" (slot 2); the bare date stays the day's topic (slot 1). */
    public function testDayKeys(): void
    {
        $this->assertSame(['2026-11-30', 1], DwStudio::parseDayKey('2026-11-30'));
        $this->assertSame(['2026-11-30', 2], DwStudio::parseDayKey('2026-11-30.2'));
        $this->assertSame(['2026-11-30', 1], DwStudio::parseDayKey('2026-11-30.1'));
        foreach (['2026-11-30.3', '2026-02-30', '2026-11-30-2', '2026-11-30.2x', '', 'today'] as $bad) {
            $this->assertNull(DwStudio::parseDayKey($bad), $bad);
        }
        $this->assertSame('2026-11-30', DwStudio::dayKey(['date' => '2026-11-30', 'slot' => 1]));
        $this->assertSame('2026-11-30.2', DwStudio::dayKey(['date' => '2026-11-30', 'slot' => 2]));
        $this->assertSame('2026-11-30', DwStudio::dayKey(['date' => '2026-11-30']), 'a row read before the migration');
    }

    public function testTopicInputSlot(): void
    {
        $in = ['date' => '2026-11-30', 'title' => 'Same human, different worlds', 'format' => 'moment'];
        $this->assertSame(1, DwStudio::topicInput($in)[7]);
        $this->assertSame(2, DwStudio::topicInput($in + ['slot' => '2'])[7]);
        $this->assertSame(1, DwStudio::topicInput($in + ['slot' => '7'])[7]);
        $this->assertSame('moment', DwStudio::topicInput($in)[6]);
    }
}
