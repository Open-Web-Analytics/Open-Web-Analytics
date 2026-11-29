<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Entity\SiteUser;
use OWA\Module\Base\Update\Update107;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update107: owa_site_user keeps one row per grant, with a UNIQUE index on
 * (site_id, user_id); up() deletes repeated rows first, and down() drops the
 * index.
 *
 * Against a scratch copy of owa_site_user, taken back to the shape before the
 * update.
 */
final class Update107Test extends TestCase
{
    const TABLE = 'owa_site_user_update107_test';

    private Update107 $update;

    protected function setUp(): void
    {
        $this->update = new Update107();

        if (!owa_test_db_available()) {
            return;
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->query('DROP TABLE IF EXISTS ' . self::TABLE);
        $db->query(sprintf('CREATE TABLE %s LIKE %s', self::TABLE,
            \OWA\Core\CoreAPI::entityFactory('base.site_user')->getTableName()));

        $this->update->tables = ['base.site_user' => self::TABLE];
        $this->update->down();
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            \OWA\Core\CoreAPI::dbSingleton()->query('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    private function requireDb(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters a scratch table');
        }
    }

    private function grant(int $site, int $user): bool
    {
        return (bool) \OWA\Core\CoreAPI::dbSingleton()->query(
            sprintf('INSERT INTO %s (site_id, user_id) VALUES (?, ?)', self::TABLE), [$site, $user]);
    }

    /** @return list<string> "site:user" per row, sorted */
    private function rows(): array
    {
        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
                sprintf('SELECT site_id, user_id FROM %s ORDER BY site_id, user_id', self::TABLE)) as $row) {
            $out[] = $row['site_id'] . ':' . $row['user_id'];
        }

        return $out;
    }

    /** @return array<string, array{columns: string, unique: bool}> */
    private function indexes(): array
    {
        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
                'SELECT INDEX_NAME AS name, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols, MIN(NON_UNIQUE) AS nu'
              . ' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
              . ' GROUP BY INDEX_NAME', [self::TABLE]) as $row) {
            $out[$row['name']] = ['columns' => $row['cols'], 'unique' => (int) $row['nu'] === 0];
        }

        return $out;
    }

    public function testTheSchemaNumber(): void
    {
        $this->assertSame(107, $this->update->schema_version);
        $this->assertFalse($this->update->is_cli_mode_required);
        $this->assertGreaterThanOrEqual(107, \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** A fresh install has the index. */
    public function testTheEntityDeclaresTheIndex(): void
    {
        $this->assertSame(['site_id', 'user_id'],
            \OWA\Core\CoreAPI::entityFactory('base.site_user')->getUniqueIndexes()[SiteUser::GRANT_INDEX] ?? null);
    }

    public function testUpRemovesRepeatsThenAddsTheIndex(): void
    {
        $this->requireDb();

        $this->grant(10, 1);
        $this->grant(10, 1);
        $this->grant(10, 1);
        $this->grant(10, 2);
        $this->grant(11, 1);
        $this->grant(11, 1);

        $this->assertTrue($this->update->up());
        $this->assertSame(['10:1', '10:2', '11:1'], $this->rows(), 'one row per pair');
        $this->assertSame(['columns' => 'site_id,user_id', 'unique' => true], $this->indexes()[SiteUser::GRANT_INDEX] ?? null);

        $this->assertTrue($this->update->up(), 'up is idempotent');
        $this->assertSame(['10:1', '10:2', '11:1'], $this->rows());

        $this->assertFalse($this->grant(10, 1), 'the index refuses a second row for a pair');
        $this->assertTrue($this->grant(12, 1));
    }

    public function testDownDropsTheIndexAndAgain(): void
    {
        $this->requireDb();

        $this->grant(10, 1);

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'down is idempotent');
        $this->assertArrayNotHasKey(SiteUser::GRANT_INDEX, $this->indexes());
        $this->assertSame(['10:1'], $this->rows());

        $this->assertTrue($this->update->up());
        $this->assertArrayHasKey(SiteUser::GRANT_INDEX, $this->indexes());
    }

    /**
     * A table created from the current entity, as core-install creates a
     * missing one before the updates run: up() adds nothing.
     */
    public function testUpOnATableCreatedFromTheEntity(): void
    {
        $this->requireDb();

        \OWA\Core\CoreAPI::dbSingleton()->query('DROP TABLE IF EXISTS ' . self::TABLE);

        $entity = \OWA\Core\CoreAPI::entityFactory('base.site_user');
        $entity->setTableName(self::TABLE, '');
        $this->assertNotFalse($entity->createTable());

        $indexes = $this->indexes();
        $this->assertSame(['columns' => 'site_id,user_id', 'unique' => true], $indexes[SiteUser::GRANT_INDEX] ?? null);

        $this->grant(10, 1);

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'up is idempotent');
        $this->assertSame($indexes, $this->indexes(), 'no index was added');
        $this->assertSame(['10:1'], $this->rows());
    }
}
