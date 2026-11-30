<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Update\Update069;
use OWA\Module\Base\Update\Update110;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update110: owa_app_password.scope is dropped, and down() gives each
 * password its scope back.
 *
 * Run against a scratch owa_app_password made by Update069's DDL, the shape
 * before this update, and a scratch owa_setting, so the install's own rows are
 * neither read nor changed.
 */
final class Update110Test extends TestCase
{
    const PASSWORDS = 'owa_app_password_update110_test';
    const SETTINGS  = 'owa_setting_update110_test';

    private Update110 $update;

    protected function setUp(): void
    {
        $this->update = new Update110();

        if (!owa_test_db_available()) {
            return;
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query('DROP TABLE IF EXISTS ' . self::PASSWORDS);
        $db->query(sprintf(Update069::DDL, self::PASSWORDS, $db->tableOptions()));
        $db->query('DROP TABLE IF EXISTS ' . self::SETTINGS);
        $db->query(sprintf('CREATE TABLE %s LIKE %s', self::SETTINGS,
            \OWA\Core\CoreAPI::entityFactory('base.setting')->getTableName()));

        $this->update->tables = ['base.app_password' => self::PASSWORDS, 'base.setting' => self::SETTINGS];
    }

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        foreach ([self::PASSWORDS, self::SETTINGS] as $scratch) {
            \OWA\Core\CoreAPI::dbSingleton()->query('DROP TABLE IF EXISTS ' . $scratch);
        }
    }

    private function requireDb(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters scratch copies of owa_app_password and owa_setting');
        }
    }

    public function testTheModuleAsksForIt(): void
    {
        $this->assertSame(110, $this->update->schema_version);
        $this->assertGreaterThanOrEqual(110,
            (new ReflectionClass(\OWA\Module\Base\Module::class))->getDefaultProperties()['required_schema_version']);
    }

    /** A fresh install builds the table from the entity, which has no scope. */
    public function testTheEntityHasNoScope(): void
    {
        $columns = array_keys(\OWA\Core\CoreAPI::entityFactory('base.app_password')->_getProperties());

        $this->assertContains('secret_hash', $columns);
        $this->assertNotContains('scope', $columns);
    }

    /**
     * Two passwords from before: one read, one full. One made after up() has
     * no scope, and down() gives it full, which is what it was allowed.
     *
     * @covers-setting base.app_password_scope_before_110
     */
    public function testUpTwiceThenDownTwiceThenUpAgain(): void
    {
        $this->requireDb();

        $this->password('readlookup01', 'read');
        $this->password('fulllookup01', 'full');

        $before = $this->shape();
        $rows   = $this->rows();

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'twice');

        $this->assertNotContains('scope', $this->columns());
        $this->assertSame(['fulllookup01' => 'full', 'readlookup01' => 'read'], $this->record()['scopes'] ?? null);

        $this->assertTrue((bool) \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(
            'INSERT INTO %s (id, lookup_id, user_id, name, secret_hash, created_at) VALUES (?, ?, ?, ?, ?, ?)', self::PASSWORDS),
            ['1100000000000110003', 'newlookup001', 'alice@example.com', 'Made after', str_repeat('c', 64), 1700000300]));

        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'twice');

        $this->assertSame($before, $this->shape(), 'the column is back as Update069 made it');
        $this->assertSame(['fulllookup01' => 'full', 'newlookup001' => 'full', 'readlookup01' => 'read'], $this->scopes());
        $this->assertSame($rows, array_intersect_key($this->rows(), $rows), 'every other column as it was');
        $this->assertSame([], $this->record(), 'and the record is removed');

        $this->assertTrue($this->update->up());
        $this->assertNotContains('scope', $this->columns());
    }

    /** With no passwords there is nothing to keep, and down() still adds the column. */
    public function testAnEmptyTable(): void
    {
        $this->requireDb();

        $before = $this->shape();

        $this->assertTrue($this->update->up());
        $this->assertSame(0, (int) ((array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            'SELECT COUNT(*) AS n FROM ' . self::SETTINGS))['n']);

        $this->assertTrue($this->update->down());
        $this->assertSame($before, $this->shape());
    }

    /* ---------------- helpers ---------------- */

    private function password(string $lookup_id, string $scope): void
    {
        static $n = 0;
        $n++;

        $this->assertTrue((bool) \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(
            'INSERT INTO %s (id, lookup_id, user_id, name, secret_hash, scope, created_at, last_used_at, last_used_ip)'
          . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', self::PASSWORDS),
            ['110000000000011000' . $n, $lookup_id, 'alice@example.com', 'Script ' . $n, str_repeat((string) $n, 64), $scope,
             1700000000 + $n, 1700000100 + $n, '203.0.113.' . $n]));
    }

    /** @return list<string> */
    private function columns(): array
    {
        return \OWA\Core\CoreAPI::dbSingleton()->listColumns(self::PASSWORDS);
    }

    /** The table's columns and indexes as SHOW CREATE TABLE gives them, without its name. */
    private function shape(): string
    {
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row('SHOW CREATE TABLE ' . self::PASSWORDS);

        return (string) preg_replace('/\) ENGINE=.*$/s', ')', (string) array_values($row)[1]);
    }

    /** @return array<string, array<string, mixed>> every column but scope, by lookup id */
    private function rows(): array
    {
        $rows = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf('SELECT * FROM %s ORDER BY lookup_id', self::PASSWORDS)) as $row) {
            $row = (array) $row;
            unset($row['scope']);
            $rows[(string) $row['lookup_id']] = $row;
        }

        return $rows;
    }

    /** @return array<string, string> lookup id => scope */
    private function scopes(): array
    {
        $scopes = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf('SELECT lookup_id, scope FROM %s ORDER BY lookup_id', self::PASSWORDS)) as $row) {
            $scopes[(string) $row['lookup_id']] = (string) $row['scope'];
        }

        return $scopes;
    }

    /** @return array<mixed> what up() kept, or [] */
    private function record(): array
    {
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf('SELECT value FROM %s WHERE name = ?', self::SETTINGS),
            [Update110::BEFORE]);

        return isset($row['value']) ? (array) unserialize((string) $row['value'], ['allowed_classes' => false]) : [];
    }
}
