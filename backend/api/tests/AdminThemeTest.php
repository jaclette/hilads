<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Admin's light and dark themes (owner, 2026-12-26): a page takes its colours from the theme (admin/assets/admin.css),
 * so a highlighted area follows the theme and its text stays readable. Fails on:
 * - a colour variable the theme does not define (its fallback, often a light colour, would show in both themes);
 * - a light background written in hard (a light block under the dark theme's light text).
 * A colour that must not follow the theme (a QR code, a video slide or a phone preview drawn as it will look) carries
 * the word theme-fixed on the same line, with why. The Worlds video slides (.rx-screen, .wh-, .mo-) and the Daily phone
 * previews (.daily-preview) are drawn as the video or the phone shows them.
 * - a text colour written in hard (it would not follow the theme either).
 */
final class AdminThemeTest extends TestCase
{
    private static function files(): array
    {
        $dir = __DIR__ . '/../admin';
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (preg_match('/\.(php|css|js)$/', $f->getFilename()) && !str_ends_with($f->getFilename(), 'qrcode.js')) $out[] = $f->getPathname();
        }
        sort($out);
        return $out;
    }

    /** Relative luminance (0 dark .. 1 white) and alpha of a CSS colour, or null when it is not a literal colour. */
    public static function light(string $c): ?array
    {
        $c = strtolower(trim($c));
        if ($c === 'white') return [1.0, 1.0];
        if (preg_match('/^#([0-9a-f]{3,8})$/', $c, $m)) {
            $h = $m[1];
            if (strlen($h) <= 4) $h = implode('', array_map(fn ($x) => $x . $x, str_split($h)));
            $rgb = [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
            $a = strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0;
        } elseif (preg_match('/^rgba?\(\s*(\d+)[ ,]+(\d+)[ ,]+(\d+)(?:\s*[,\/]\s*([\d.]+%?))?\s*\)$/', $c, $m)) {
            $rgb = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $a = isset($m[4]) ? (str_ends_with($m[4], '%') ? (float) $m[4] / 100 : (float) $m[4]) : 1.0;
        } else {
            return null;
        }
        $lin = fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        return [0.2126 * $lin($rgb[0]) + 0.7152 * $lin($rgb[1]) + 0.0722 * $lin($rgb[2]), $a];
    }

    public function testLightColourIsSpotted(): void
    {
        $this->assertGreaterThan(0.8, self::light('#f6f1e8')[0]);
        $this->assertLessThan(0.05, self::light('#1C1917')[0]);
        $this->assertSame(0.2, self::light('rgba(255,255,255,.2)')[1]);
        $this->assertNull(self::light('var(--surface)'));
    }

    public function testEveryColourVariableIsDefined(): void
    {
        $defined = []; $used = [];
        foreach (self::files() as $f) {
            $s = (string) file_get_contents($f);
            preg_match_all('/(?<![\w-])(--[a-z0-9-]+)\s*:/i', $s, $d);
            foreach ($d[1] as $v) $defined[$v] = true;
            preg_match_all('/var\(\s*(--[a-z0-9-]+)/i', $s, $u);
            foreach ($u[1] as $v) $used[$v][basename($f)] = true;
        }
        $missing = [];
        foreach ($used as $v => $where) if (!isset($defined[$v])) $missing[] = $v . ' (' . implode(', ', array_keys($where)) . ')';
        $this->assertSame([], $missing, 'Colour variables the theme does not define: use one of admin/assets/admin.css.');
    }

    public function testNoLightBackgroundWrittenInHard(): void
    {
        $bad = [];
        foreach (self::files() as $f) {
            foreach (file($f) ?: [] as $i => $line) {
                if (str_contains($line, 'theme-fixed')) continue;
                // The Worlds video slides drawn as the video shows them (Reaction .rx-screen, Where .wh-, Moment .mo-).
                if (preg_match('/^\s*\.(rx-screen|wh-|mo-|daily-preview)/', $line)) continue;
                if (!preg_match_all('/(?<![\w-])background(?:-color)?\s*:\s*([^;"\'}]+)/i', $line, $m)) continue;
                foreach ($m[1] as $value) {
                    preg_match_all('/#[0-9a-f]{3,8}\b|rgba?\([^)]*\)|\bwhite\b/i', $value, $cs);
                    foreach ($cs[0] as $c) {
                        $l = self::light($c);
                        if ($l !== null && $l[0] > 0.45 && $l[1] > 0.3) $bad[] = basename($f) . ':' . ($i + 1) . ' ' . trim($c);
                    }
                }
            }
        }
        $this->assertSame([], $bad, 'Light backgrounds written in hard: use the theme\'s colours (var(--surface), var(--surface-2), var(--brand-soft)...), or mark theme-fixed with why.');
    }

    public function testNoTextColourWrittenInHard(): void
    {
        $bad = [];
        foreach (self::files() as $f) {
            foreach (file($f) ?: [] as $i => $line) {
                if (str_contains($line, 'theme-fixed') || preg_match('/^\s*\.(rx-screen|wh-|mo-|daily-preview)/', $line)) continue;
                $n = preg_match_all('/(?<![\w-])color\s*:\s*["\']?\s*(#[0-9a-f]{3,8}\b|rgba?\([^)]*\)|white\b)/i', $line, $m)
                   + preg_match_all('/\.style\.color\s*=[^;]*?(#[0-9a-f]{3,8}\b)/i', $line, $m2);
                if ($n > 0) $bad[] = basename($f) . ':' . ($i + 1) . ' ' . implode(' ', array_merge($m[1] ?? [], $m2[1] ?? []));
            }
        }
        $this->assertSame([], $bad, 'Text colours written in hard: use var(--text), var(--muted), var(--faint), var(--bad), var(--ok), var(--brand-ink)... or mark theme-fixed with why.');
    }
}
