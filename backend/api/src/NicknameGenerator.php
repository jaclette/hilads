<?php

declare(strict_types=1);

class NicknameGenerator
{
    private static array $adjectives = [
        'Blue', 'Red', 'Wild', 'Cool', 'Fast', 'Brave', 'Dark', 'Free',
        'Gold', 'Iron', 'Lazy', 'Mad', 'Neon', 'Odd', 'Pink', 'Quick',
        'Rusty', 'Shy', 'Tiny', 'Urban', 'Vast', 'Warm', 'Zany', 'Crazy',
    ];

    private static array $nouns = [
        'Tiger', 'Eagle', 'Panda', 'Shark', 'Wolf', 'Fox', 'Bear', 'Lion',
        'Hawk', 'Owl', 'Deer', 'Frog', 'Crab', 'Mule', 'Seal', 'Toad',
        'Lynx', 'Mink', 'Newt', 'Puma', 'Raven', 'Swan', 'Viper', 'Banana',
    ];

    /**
     * A username still as the generator made it ("tinycrab63", "tinycrab632" when taken): adjective + noun +
     * digits, any case (2026-12-21: marks accounts that never picked their own).
     */
    public static function isGenerated(?string $username): bool
    {
        if ($username === null || $username === '') return false;
        $adj  = implode('|', array_map('strtolower', self::$adjectives));
        $noun = implode('|', array_map('strtolower', self::$nouns));
        return preg_match('/^(' . $adj . ')(' . $noun . ')[0-9]+$/', strtolower($username)) === 1;
    }

    /** The same rule in SQL (Postgres regex), for the backfill. */
    public static function sqlPattern(): string
    {
        return '^(' . implode('|', array_map('strtolower', self::$adjectives)) . ')(' . implode('|', array_map('strtolower', self::$nouns)) . ')[0-9]+$';
    }

    /** Mark (or clear) the flag; best effort (before the migration the column doesn't exist). */
    public static function markGenerated(string $userId, bool $generated): void
    {
        try {
            Database::pdo()->prepare('UPDATE users SET username_generated = ? WHERE id = ?')->execute([$generated ? 'true' : 'false', $userId]);
        } catch (\Throwable $e) {
            error_log('[username] generated flag: ' . $e->getMessage());
        }
    }

    public static function generate(): string
    {
        $adjective = self::$adjectives[array_rand(self::$adjectives)];
        $noun = self::$nouns[array_rand(self::$nouns)];
        $number = random_int(1, 99);

        return $adjective . $noun . $number;
    }
}
