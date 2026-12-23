<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every Admin page that draws the Admin (the menu or the main column) also writes the shared header and footer.
 * 2026-12-23: Admin › @hilads inbox shipped calling admin_nav() without admin_head(): no stylesheet, raw HTML.
 */
final class AdminLayoutTest extends TestCase
{
    private const DIR = __DIR__ . '/../admin';

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        $out = [];
        foreach (glob(self::DIR . '/*.php') as $f) {
            $src = (string) file_get_contents($f);
            if (str_contains($src, 'admin_nav(') || str_contains($src, 'class="admin-main"')) {
                $out[basename($f)] = [$f];
            }
        }
        return $out;
    }

    #[DataProvider('pages')]
    public function testPageWritesTheSharedHeaderAndFooter(string $file): void
    {
        $src = (string) file_get_contents($file);
        if (basename($file) === 'layout.php') {
            $this->assertTrue(true);
            return;
        }
        $head = strpos($src, 'admin_head(');
        $this->assertNotFalse($head, basename($file) . ' draws the Admin without admin_head(): no stylesheet.');
        $nav = strpos($src, 'admin_nav(');
        if ($nav !== false) {
            $this->assertLessThan($nav, $head, basename($file) . ': admin_head() must come before admin_nav().');
        }
        $this->assertStringContainsString('admin_foot(', $src, basename($file) . ' draws the Admin without admin_foot().');
    }

    public function testTheHeaderLinksTheStylesheet(): void
    {
        $layout = (string) file_get_contents(self::DIR . '/layout.php');
        $start = strpos($layout, 'function admin_head(');
        $this->assertNotFalse($start);
        $body = substr($layout, $start, (int) (strpos($layout, "\nfunction ", $start + 10) ?: strlen($layout)) - $start);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="\' \. admin_asset\(\'admin\.css\'\)#', $body);
    }

    public function testEveryPageIsCovered(): void
    {
        $this->assertGreaterThan(40, count(self::pages()), 'Fewer Admin pages found than expected: is the folder right?');
    }
}
