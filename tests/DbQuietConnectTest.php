<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * canConnect() answers whether a connection can be made without logging a
 * failure.
 *
 * The installer's first page asks whether OWA is already installed. With an
 * owa-config.php whose details do not connect, logging there would put "Could
 * not connect to database." at ALERT on that page, before the reader reaches
 * the environment check, which is where a failed connection is reported.
 * connect() itself logs it.
 */
final class DbQuietConnectTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap_owa.php';
    }

    /** A driver pointed at a port nothing listens on, logging into $alerts. */
    private function refused(string $class, array &$alerts): \OWA\Core\Db
    {
        $db = new $class('127.0.0.1', 1, 'owa_none', 'nobody', 'nothing');

        $db->e = new class($alerts) {
            private $alerts;
            public function __construct(array &$alerts) { $this->alerts = &$alerts; }
            public function alert($message) { $this->alerts[] = (string) $message; }
            public function __call($name, $args) { return null; }
        };

        return $db;
    }

    public static function drivers(): array
    {
        return [
            'pdo'    => [\OWA\Core\Db\PdoMysql::class, 'pdo_mysql'],
            'mysqli' => [\OWA\Core\Db\Mysql::class, 'mysqli'],
        ];
    }

    /** @dataProvider drivers */
    public function testCanConnectLogsNothing(string $class, string $extension): void
    {
        if (!extension_loaded($extension)) {
            $this->markTestSkipped($extension . ' is not loaded');
        }

        $alerts = [];

        $warnings = [];

        set_error_handler(function (int $no, string $msg) use (&$warnings) {
            $warnings[] = $msg;
            return true;
        });

        try {
            $this->assertFalse($this->refused($class, $alerts)->canConnect());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $alerts);
        $this->assertSame([], $warnings, 'nor a PHP warning from the driver');
    }

    /** @dataProvider drivers */
    public function testConnectStillLogsTheFailure(string $class, string $extension): void
    {
        if (!extension_loaded($extension)) {
            $this->markTestSkipped($extension . ' is not loaded');
        }

        $alerts = [];

        // mysqli's own warning is left alone here: connect() is unchanged.
        set_error_handler(static function () { return true; }, E_WARNING);

        try {
            $this->assertFalse($this->refused($class, $alerts)->connect());
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['Could not connect to database.'], $alerts);
    }

    /**
     * isInstallComplete(), on an owa-config.php whose database does not
     * connect, answers false and logs nothing. In a subprocess, as the
     * database a boot connects to is named by constants.
     */
    public function testTheInstallerAsksQuietly(): void
    {
        $code = <<<'PHP'
$_SERVER['HTTP_USER_AGENT'] = 'OWA quiet connect probe';
// A port nothing listens on. The install's own owa-config.php defining these too warns, and the first value stands.
foreach (['OWA_DB_HOST' => '127.0.0.1', 'OWA_DB_PORT' => '1', 'OWA_DB_NAME' => 'owa_none',
          'OWA_DB_USER' => 'nobody', 'OWA_DB_PASSWORD' => 'nothing'] as $name => $value) {
    define($name, $value);
}
set_error_handler(static function () { return true; });
// Booted as install.php boots, which reads nothing from the database.
require 'owa.php';
define('OWA_INSTALLING', true);
new owa(['request_type' => 'install']);
// As when owa-config.php was read, which CI has none of.
\OWA\Core\CoreAPI::configSingleton()->config_file_loaded = true;
$e      = \OWA\Core\CoreAPI::errorSingleton();
$stream = fopen('php://memory', 'w+');
(new ReflectionProperty($e, 'sinks'))->setValue($e, [['path' => null, 'stream' => $stream]]);
$answer = (new \OWA\Module\Base\Classes\InstallManager())->isInstallComplete();
rewind($stream);
echo 'PROBE ', json_encode(['answer' => $answer, 'log' => stream_get_contents($stream)]), "\n";
PHP;

        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        $this->assertIsResource($proc);

        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $this->assertSame(1, preg_match('/^PROBE (.*)$/m', $out, $m), $out);

        $this->assertSame(['answer' => false, 'log' => ''], json_decode($m[1], true));
    }

    /**
     * Boot in a subprocess with the test database's credentials as
     * owa-config.php constants, these over them, and run $sql on OWA's
     * connection. Booted as install.php boots, which reads nothing from the
     * database before $sql.
     *
     * @param  array<string, mixed> $constants
     * @return array{connected: bool, row: mixed}
     */
    private function bootAndQuery(array $constants, string $sql): array
    {

        $setting = static fn (string $key) => (string) \OWA\Core\CoreAPI::getSetting('base', $key);

        $constants += [
            'OWA_DB_HOST'     => $setting('db_host'),
            'OWA_DB_PORT'     => $setting('db_port'),
            'OWA_DB_NAME'     => $setting('db_name'),
            'OWA_DB_USER'     => $setting('db_user'),
            'OWA_DB_PASSWORD' => $setting('db_password'),
        ];

        $code = <<<'PHP'
$_SERVER['HTTP_USER_AGENT'] = 'OWA connect probe';
foreach (json_decode(getenv('OWA_PROBE_CONSTANTS'), true) as $name => $value) {
    define($name, $value);
}
set_error_handler(static function () { return true; });
require 'owa.php';
define('OWA_INSTALLING', true);
new owa(['request_type' => 'install']);
$db = \OWA\Core\CoreAPI::dbFactory();
$connected = $db->canConnect();
echo 'PROBE ', json_encode(['connected' => $connected,
    'row' => $connected ? $db->get_row(getenv('OWA_PROBE_SQL')) : null]), "\n";
PHP;

        $env  = array_merge(getenv(), ['OWA_PROBE_CONSTANTS' => json_encode($constants), 'OWA_PROBE_SQL' => $sql]);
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
     * OWA_DB_PORT is the port OWA connects to: the test database's own
     * connects, and with only the port changed nothing does.
     *
     * @covers-setting base.db_port
     */
    public function testTheConfiguredPortIsTheOneConnectedTo(): void
    {

        if (!owa_test_db_available()) {

            $this->markTestSkipped('connects to the test database');
        }

        $host = (string) \OWA\Core\CoreAPI::getSetting('base', 'db_host');

        if ($host === 'localhost' || $host === '') {

            $this->markTestSkipped('on localhost the client takes the socket and no port');
        }

        $port = (string) ((int) \OWA\Core\CoreAPI::getSetting('base', 'db_port') ?: 3306);

        $this->assertSame(['connected' => true, 'row' => ['port' => $port]],
            $this->bootAndQuery(['OWA_DB_PORT' => $port], 'SELECT @@port AS port'));
        $this->assertSame(['connected' => false, 'row' => null],
            $this->bootAndQuery(['OWA_DB_PORT' => '1'], 'SELECT @@port AS port'));
    }

    /**
     * OWA_MYSQL_CLIENT_FLAGS reaches the mysqli connect: with
     * MYSQLI_CLIENT_SSL the session is encrypted, without it it is not.
     *
     * @covers-setting OWA_MYSQL_CLIENT_FLAGS
     */
    public function testTheClientFlagsReachTheMysqliConnect(): void
    {

        if (!owa_test_db_available() || !extension_loaded('mysqli')) {

            $this->markTestSkipped('connects to the test database with mysqli');
        }

        $ssl = \OWA\Core\CoreAPI::dbSingleton()->get_row("SHOW VARIABLES LIKE 'have_ssl'");

        if (strtoupper((string) ($ssl['Value'] ?? '')) !== 'YES') {

            $this->markTestSkipped('the test database takes no TLS connection');
        }

        $sql = "SHOW SESSION STATUS LIKE 'Ssl_cipher'";

        // Verify-server-cert off: the test server's certificate is its own.
        $with = $this->bootAndQuery(['OWA_DB_TYPE' => 'mysqli',
            'OWA_MYSQL_CLIENT_FLAGS' => MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT], $sql);
        $without = $this->bootAndQuery(['OWA_DB_TYPE' => 'mysqli'], $sql);

        $this->assertTrue($with['connected']);
        $this->assertNotSame('', (string) ($with['row']['Value'] ?? ''), 'an encrypted session');
        $this->assertTrue($without['connected']);
        $this->assertSame('', (string) ($without['row']['Value'] ?? ''), 'a plain one');
    }
}
