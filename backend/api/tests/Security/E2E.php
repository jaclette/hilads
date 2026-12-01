<?php

declare(strict_types=1);

/**
 * Security tests that replay an attack over HTTP against the LOCAL stack (docker compose: the API on
 * localhost:8080 with its own database). They run only when HILADS_E2E_URL is set, e.g.
 *   HILADS_E2E_URL=http://localhost:8080 vendor/bin/phpunit tests/Security
 * and are skipped otherwise (CI, a laptop without the stack). Never point it at production: every test
 * creates throwaway accounts, messages and events.
 */
final class E2E
{
    public static function base(): ?string
    {
        $url = getenv('HILADS_E2E_URL') ?: '';
        if ($url === '') {
            return null;
        }
        if (!preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', rtrim($url, '/'))) {
            throw new RuntimeException('HILADS_E2E_URL must be the local stack (http://localhost:<port>), never production.');
        }
        return rtrim($url, '/');
    }

    /** [status, decoded JSON body (or null), raw body]. $headers: ['X-Guest-Key' => …]; $token: a member's session. */
    public static function call(string $method, string $path, ?array $body = null, ?string $token = null, array $headers = []): array
    {
        $ch = curl_init(self::base() . $path);
        $h = ['Content-Type: application/json', 'User-Agent: HiladsSecurityTest/1.0', 'X-Platform: ios', 'X-App-Version: 9.9.9'];
        foreach ($headers as $k => $v) {
            // A caller's header replaces a default one of the same name (X-Platform…).
            $h = array_values(array_filter($h, static fn(string $x): bool => stripos($x, $k . ':') !== 0));
            $h[] = $k . ': ' . $v;
        }
        if ($token !== null) {
            $h[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, json_decode($raw, true), $raw];
    }

    public static function hex(int $bytes = 16): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** One value from the local stack's database (docker compose; never production). */
    public static function db(string $sql): ?string
    {
        $out = shell_exec('docker exec hilads-db-1 psql -U hilads -d hilads -tAc ' . escapeshellarg($sql) . ' 2>/dev/null');
        return $out === null ? null : trim($out);
    }

    /** The local stack's DATABASE_URL, for tests that call the PHP classes directly (host side: localhost). */
    public static function localDatabaseUrl(): string
    {
        $url = trim((string) shell_exec('docker exec hilads-api-1 printenv DATABASE_URL 2>/dev/null'));
        if (!preg_match('#@db:5432/#', $url)) {
            throw new RuntimeException('Not the local stack\'s database.');
        }
        return str_replace('@db:5432/', '@localhost:5432/', $url);
    }

    /** A new member: [token, user]. */
    public static function member(?string $guestId = null): array
    {
        // The signup limit now holds (security audit H2) and every test comes from one local IP: fresh buckets.
        self::db('DELETE FROM rate_limit_buckets');
        $email = 'sec-' . self::hex(6) . '@example.test';
        [$s, $j] = self::call('POST', '/api/v1/auth/signup', ['email' => $email, 'password' => 'Sec-test-' . self::hex(4),
            'display_name' => 'Sec' . substr(self::hex(2), 0, 4), 'guest_id' => $guestId ?? self::hex(), 'eula_accepted' => true]);
        if ($s >= 300 || empty($j['token'])) {
            throw new RuntimeException("signup failed ({$s}): " . json_encode($j));
        }
        return [$j['token'], $j['user']];
    }
}
