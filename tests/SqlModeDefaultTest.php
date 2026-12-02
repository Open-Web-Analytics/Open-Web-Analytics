<?php

use PHPUnit\Framework\TestCase;

/**
 * Strict SQL mode is the default, and it is overridable.
 *
 * With sql_mode '' bad writes become wrong data instead of errors: values too
 * long for their column are truncated, and non-numeric values written to
 * integer columns become 0 -- a yyyymmdd of 0 is invisible to reporting and
 * lands in the catch-all partition.
 *
 * This pins both halves, because each fails differently:
 *
 *   - if the default silently reverted to '', the coercions would come back and
 *     nothing else in the suite would notice;
 *   - if the override stopped working, an install that hits a genuine problem in
 *     third-party code would have no way out but a patch.
 */
final class SqlModeDefaultTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap_owa.php';
    }

    /** Reads the protected dialect method the drivers consult on connect. */
    private function modeFor(string $driverClass)
    {
        $db = new $driverClass('h', '3306', 'n', 'u', 'p', true, false);

        $m = new \ReflectionMethod($db, 'sessionSqlMode');

        return $m->invoke($db);
    }

    public static function driverProvider(): array
    {
        return [
            'mysqli' => [\OWA\Core\Db\Mysql::class],
            'pdo'    => [\OWA\Core\Db\PdoMysql::class],
        ];
    }

    /**
     * @dataProvider driverProvider
     */
    public function testStrictIsTheDefault(string $driverClass): void
    {
        // No OWA_DB_SQL_MODE constant and no env var in a normal test run.
        if (getenv('OWA_DB_SQL_MODE') !== false || defined('OWA_DB_SQL_MODE')) {
            $this->markTestSkipped('sql_mode is overridden in this environment.');
        }

        $mode = $this->modeFor($driverClass);

        $this->assertNotSame('', $mode,
            "the empty sql_mode disables strict mode -- that is the behaviour this release removed");
        $this->assertStringContainsString('STRICT', (string) $mode,
            'the default session sql_mode must be strict');
    }

    /**
     * Both drivers must agree. They share the dialect, but a future driver could
     * answer this itself, and a disagreement would mean the same install
     * coerced or refused depending on which extension happened to be present.
     */
    public function testBothDriversAgreeOnTheMode(): void
    {
        $this->assertSame(
            $this->modeFor(\OWA\Core\Db\Mysql::class),
            $this->modeFor(\OWA\Core\Db\PdoMysql::class),
            'the drivers disagree about sql_mode'
        );
    }

    /**
     * The way back, documented in UPGRADING.md. Exercised through the env
     * channel because a constant cannot be undefined once set.
     */
    public function testTheModeCanBeOverridden(): void
    {
        if (defined('OWA_DB_SQL_MODE')) {
            $this->markTestSkipped('OWA_DB_SQL_MODE is already defined.');
        }

        $original = getenv('OWA_DB_SQL_MODE');

        try {
            putenv('OWA_DB_SQL_MODE=');
            $this->assertSame('', $this->modeFor(\OWA\Core\Db\PdoMysql::class),
                'an install must be able to restore the permissive behaviour');

            putenv('OWA_DB_SQL_MODE=STRICT_TRANS_TABLES');
            $this->assertSame('STRICT_TRANS_TABLES', $this->modeFor(\OWA\Core\Db\PdoMysql::class));

        } finally {
            if ($original === false) {
                putenv('OWA_DB_SQL_MODE');
            } else {
                putenv('OWA_DB_SQL_MODE=' . $original);
            }
        }
    }

    /**
     * In a subprocess, with OWA_DB_SQL_MODE defined as $mode: each driver's
     * session mode, and, when the test database is given, the sql_mode its
     * connection runs with and the server's global one.
     *
     * @return array<string, array{asks: mixed, session: mixed, global: mixed}>
     */
    private function underConstant($mode, bool $connect): array
    {
        $setting = static fn (string $key) => (string) \OWA\Core\CoreAPI::getSetting('base', $key);
        $db      = $connect ? [$setting('db_host'), $setting('db_port'), $setting('db_name'), $setting('db_user'), $setting('db_password')] : null;

        $code = <<<'PHP'
$_SERVER['HTTP_USER_AGENT'] = 'OWA sql mode probe';
$probe = json_decode(getenv('OWA_PROBE'), true);
define('OWA_DB_SQL_MODE', $probe['mode']);
set_error_handler(static function () { return true; });
require 'owa.php';
define('OWA_INSTALLING', true);
new owa(['request_type' => 'install']);
$out = [];
foreach (['mysqli' => \OWA\Core\Db\Mysql::class, 'pdo' => \OWA\Core\Db\PdoMysql::class] as $name => $class) {
    $db  = $probe['db'] ? new $class(...$probe['db']) : new $class('h', '3306', 'n', 'u', 'p');
    $row = $probe['db'] && $db->connect()
        ? $db->get_row('SELECT @@SESSION.sql_mode AS session, @@GLOBAL.sql_mode AS global') : null;
    $out[$name] = ['asks' => (new ReflectionMethod($db, 'sessionSqlMode'))->invoke($db),
        'session' => $row['session'] ?? null, 'global' => $row['global'] ?? null];
}
echo 'PROBE ', json_encode($out), "\n";
PHP;

        $env  = array_merge(getenv(), ['OWA_PROBE' => json_encode(['mode' => $mode, 'db' => $db])]);
        unset($env['OWA_DB_SQL_MODE']);
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
        $this->assertIsResource($proc);

        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $this->assertSame(1, preg_match('/^PROBE (.*)$/m', $out, $m), $out);

        return json_decode($m[1], true);
    }

    /**
     * The constant in owa-config.php is the mode both drivers ask for; null
     * asks for none.
     *
     * @covers-setting OWA_DB_SQL_MODE
     */
    public function testTheConstantIsTheModeAskedFor(): void
    {
        foreach (['ANSI_QUOTES', '', null] as $mode) {
            $asked = $this->underConstant($mode, false);

            $this->assertSame($mode, $asked['mysqli']['asks'], var_export($mode, true));
            $this->assertSame($mode, $asked['pdo']['asks'], var_export($mode, true));
        }
    }

    /**
     * On a connection: the constant's mode is the session's, and with null the
     * session keeps the server's.
     *
     * @covers-setting OWA_DB_SQL_MODE
     */
    public function testTheConstantsModeIsTheConnections(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('connects to the test database');
        }

        foreach ($this->underConstant('ANSI_QUOTES', true) as $driver => $mode) {
            $this->assertSame('ANSI_QUOTES', $mode['session'], $driver);
        }

        foreach ($this->underConstant(null, true) as $driver => $mode) {
            $this->assertNotNull($mode['global'], "$driver connected");
            $this->assertSame($mode['global'], $mode['session'], $driver);
        }
    }
}
