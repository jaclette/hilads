<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/E2E.php';

/**
 * Security audit L21: row-level security on every public table, no policy: a role that is not the tables' owner (as
 * Supabase's anon / authenticated keys) reads nothing even when granted SELECT; the API (the owner) is unaffected.
 * Local stack only (E2E.php), after migrate.php; the test role is dropped afterwards.
 */
final class RowLevelSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        if (E2E::base() === null) {
            $this->markTestSkipped('HILADS_E2E_URL is not set (local stack only).');
        }
    }

    public function testEveryPublicTableHasRls(): void
    {
        $this->assertSame('0', E2E::db("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                                        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relrowsecurity"));
    }

    public function testAGrantAloneNoLongerOpensATable(): void
    {
        E2E::db("DROP ROLE IF EXISTS sectest_reader");
        E2E::db("CREATE ROLE sectest_reader NOLOGIN");
        E2E::db("GRANT USAGE ON SCHEMA public TO sectest_reader; GRANT SELECT ON users, messages TO sectest_reader");
        try {
            $this->assertNotSame('0', E2E::db("SELECT count(*) FROM users"), 'the owner (the API) sees the rows');
            // psql prints the SET's tag first: the count is the last line.
            $last = static fn(?string $out): string => (string) array_slice(explode("\n", trim((string) $out)), -1)[0];
            $this->assertSame('0', $last(E2E::db("SET ROLE sectest_reader; SELECT count(*) FROM users")), 'a granted role sees none');
            $this->assertSame('0', $last(E2E::db("SET ROLE sectest_reader; SELECT count(*) FROM messages")));
        } finally {
            E2E::db("REVOKE ALL ON users, messages FROM sectest_reader; REVOKE USAGE ON SCHEMA public FROM sectest_reader; DROP ROLE IF EXISTS sectest_reader");
        }
    }

    public function testTheApiStillReadsAndWrites(): void
    {
        [$token] = E2E::member();
        [$s] = E2E::call('GET', '/api/v1/auth/me', null, $token);
        $this->assertSame(200, $s);
        [$s] = E2E::call('GET', '/api/v1/channels/1/messages');
        $this->assertSame(200, $s);
    }
}
