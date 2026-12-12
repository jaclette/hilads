<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/EmailCode.php';

final class EmailCodeTest extends TestCase
{
    public function testAPastedOrSpacedCodeIsReadAsItsSixDigits(): void
    {
        $this->assertSame('012345', EmailCode::cleanCode('012 345'));
        $this->assertSame('583667', EmailCode::cleanCode("Code: 583667\n"));
        $this->assertNull(EmailCode::cleanCode('12345'));
        $this->assertNull(EmailCode::cleanCode('1234567'));
    }

    public function testCodesAreSixDigitsWithLeadingZerosKept(): void
    {
        for ($i = 0; $i < 200; $i++) $this->assertMatchesRegularExpression('/^\d{6}$/', EmailCode::newCode());
    }

    public function testTheHashDependsOnTheSalt(): void
    {
        $this->assertNotSame(EmailCode::hash('123456', 'a'), EmailCode::hash('123456', 'b'));
        $this->assertSame(EmailCode::hash('123456', 'a'), EmailCode::hash('123456', 'a'));
    }

    public function testEveryLocaleHasTheCodeInTheSubject(): void
    {
        $this->assertCount(19, EmailCode::STRINGS);
        foreach (EmailCode::STRINGS as $l => $s) $this->assertStringContainsString('{{code}}', $s['subject'], $l);
    }
}
