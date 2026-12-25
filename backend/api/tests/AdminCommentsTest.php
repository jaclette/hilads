<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminCommentsTest extends TestCase
{
    public function testTopShareAndMedian(): void
    {
        $this->assertNull(AdminComments::topShare([]));
        $this->assertEqualsWithDelta(0.8, AdminComments::topShare(['a' => 5, 'b' => 2, 'c' => 1, 'd' => 1, 'e' => 1]), 1e-9);
        $this->assertEqualsWithDelta(1.0, AdminComments::topShare(['a' => 3, 'b' => 1]), 1e-9);
        $this->assertNull(AdminComments::median([]));
        $this->assertSame(3.0, AdminComments::median([5, 1, 3]));
        $this->assertSame(2.5, AdminComments::median([4, 1, 3, 2]));
    }

    public function testCompare(): void
    {
        $c = AdminComments::compare(6, 4, [2, 3, 4, 5, 6, 7, 8]);
        $this->assertSame(2, $c['vsYesterday']);
        $this->assertEqualsWithDelta(5.0, $c['avg7'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $c['vsAvg'], 1e-9);
        $this->assertNull(AdminComments::compare(1, 0, [0, 0])['vsAvg']);
    }

    public function testRangesAndRules(): void
    {
        $this->assertSame(['2026-11-26', '2026-12-25'], AdminComments::statsRange('2026-12-25', '2026-12-25'));   // one day: the 30 days ending on it
        $this->assertSame(['2026-12-18', '2026-12-25'], AdminComments::statsRange('2026-12-18', '2026-12-25'));
        $this->assertStringContainsString("u.username IS DISTINCT FROM 'hilads'", AdminComments::real('u', false));
        $this->assertStringNotContainsString(':team', AdminComments::real('u', false));
        $this->assertStringContainsString("u.id <> ALL(string_to_array(:team, ','))", AdminComments::real('u', true));
    }
}
