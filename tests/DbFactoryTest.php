<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/SettingsSingletonSnapshot.php';

use PHPUnit\Framework\TestCase;

/**
 * CoreAPI::dbFactory() makes a driver from the db_* settings: they are the
 * connection it opens. The first case reads only what the driver was given;
 * the rest connect to the test database, with one setting changed at a time.
 */
final class DbFactoryTest extends TestCase
{

    use SettingsSingletonSnapshot;

    protected function setUp(): void
    {

        $this->snapshotSettings();
    }

    protected function tearDown(): void
    {

        $this->restoreSettings();
    }

    /** @param array<string, mixed> $values base settings */
    private static function set(array $values): void
    {

        foreach ($values as $key => $value) {

            \OWA\Core\CoreAPI::setSetting('base', $key, $value);
        }
    }

    private function requireDb(): void
    {

        if (!owa_test_db_available()) {

            $this->markTestSkipped('connects to the test database');
        }
    }

    /**
     * @covers-setting base.db_host
     * @covers-setting base.db_port
     */
    public function testTheSettingsAreTheDriversConnection(): void
    {

        self::set(['db_host' => 'db.example.test', 'db_port' => 3307, 'db_name' => 'owatest_db',
            'db_user' => 'owatest_user', 'db_password' => 'owatest_pw', 'db_make_persistant_connections' => true]);

        $db = \OWA\Core\CoreAPI::dbFactory();

        $this->assertSame('db.example.test', $db->getConnectionParam('host'));
        $this->assertSame(3307, $db->getConnectionParam('port'));
        $this->assertSame('owatest_db', $db->getConnectionParam('name'));
        $this->assertSame('owatest_user', $db->getConnectionParam('user'));
        $this->assertSame('owatest_pw', $db->getConnectionParam('password'));
        $this->assertTrue($db->getConnectionParam('persistant'));
        $this->assertFalse(\OWA\Core\CoreAPI::dbFactory(false)->getConnectionParam('persistant'), 'the argument wins');

        self::set(['db_make_persistant_connections' => false]);

        $this->assertFalse(\OWA\Core\CoreAPI::dbFactory()->getConnectionParam('persistant'));
        $this->assertTrue(\OWA\Core\CoreAPI::dbFactory(true)->getConnectionParam('persistant'), 'the argument wins');

        if ($db instanceof \OWA\Core\Db\Pdo) {

            $this->assertStringStartsWith('mysql:host=db.example.test;port=3307;dbname=owatest_db;',
                (string) (new ReflectionMethod($db, 'dsn'))->invoke($db));
        }
    }

    /**
     * The test database's own settings connect; changing only the port, the
     * user or the password does not.
     *
     * @covers-setting base.db_port
     * @covers-setting base.db_user
     * @covers-setting base.db_password
     */
    public function testEachCredentialDecidesTheConnection(): void
    {

        $this->requireDb();

        $host = (string) \OWA\Core\CoreAPI::getSetting('base', 'db_host');

        $this->assertTrue(\OWA\Core\CoreAPI::dbFactory()->canConnect(), 'the test database\'s own settings');

        $port = (int) \OWA\Core\CoreAPI::getSetting('base', 'db_port') ?: 3306;
        $was  = $this->settingsNow(['db_port', 'db_user', 'db_password']);

        // On localhost the client takes the socket and no port.
        if ($host !== 'localhost' && $host !== '') {

            self::set(['db_port' => 1]);
            $this->assertFalse(\OWA\Core\CoreAPI::dbFactory()->canConnect(), 'a port nothing listens on');

            self::set(['db_port' => $port]);
            $this->assertTrue(\OWA\Core\CoreAPI::dbFactory()->canConnect(), 'the port named');
        }

        self::set($was + ['db_user' => 'owatest-no-such-user']);
        $this->assertFalse(\OWA\Core\CoreAPI::dbFactory()->canConnect(), 'another user');

        self::set($was + ['db_password' => $was['db_password'] . 'owatest-wrong']);
        $this->assertFalse(\OWA\Core\CoreAPI::dbFactory()->canConnect(), 'another password');
    }

    /**
     * The PDO driver opens a persistent connection when the setting says so.
     *
     * @covers-setting base.db_make_persistant_connections
     */
    public function testAPersistentConnectionIsOneWhenSet(): void
    {

        $this->requireDb();

        foreach ([true, false] as $persistent) {

            self::set(['db_make_persistant_connections' => $persistent]);

            $db = \OWA\Core\CoreAPI::dbFactory();

            if (!$db instanceof \OWA\Core\Db\Pdo) {

                $this->markTestSkipped('the mysqli driver\'s persistence is a host prefix, not a handle attribute');
            }

            $this->assertTrue($db->connect());

            $this->assertSame($persistent, (bool) $db->connection->getAttribute(\PDO::ATTR_PERSISTENT));

            $db->close();
        }
    }

    /**
     * @param  list<string> $keys base settings
     * @return array<string, mixed>
     */
    private function settingsNow(array $keys): array
    {

        $out = [];

        foreach ($keys as $key) {

            $out[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
        }

        return $out;
    }
}
