<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update105: goal_trigger_event_name on owa_event_raw, and on no cube.
 */
final class Update105Test extends TestCase
{
    private \OWA\Module\Base\Update\Update105 $update;

    protected function setUp(): void
    {
        $this->update = new \OWA\Module\Base\Update\Update105();
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            $this->update->up();
        }
    }

    /** @return string[] the update's raw columns raw has */
    private function rawColumns(): array
    {
        $have = \OWA\Core\CoreAPI::dbSingleton()->listColumns(
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName());

        return array_values(array_intersect(\OWA\Module\Base\Update\Update105::RAW_COLUMNS, $have));
    }

    public function testTheModuleRequiresIt(): void
    {
        $this->assertSame(105, $this->update->schema_version);
        $this->assertFalse($this->update->is_cli_mode_required);
        $this->assertGreaterThanOrEqual(105, \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
        $this->assertSame(['goal_trigger_event_name'], \OWA\Module\Base\Update\Update105::RAW_COLUMNS);
    }

    /** Raw only, and appended: ADD COLUMN puts it last, so the entity declares it last. */
    public function testTheTriggerColumnIsRawOnlyAndLast(): void
    {
        $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns();
        $cube = \OWA\Core\CoreAPI::entityFactory('base.event')->getColumns();

        $this->assertSame('goal_trigger_event_name', end($raw));
        $this->assertNotContains('goal_trigger_event_name', $cube);
    }

    public function testUpDownAndAgain(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters owa_event_raw');
        }

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'up is idempotent');
        $this->assertSame(['goal_trigger_event_name'], $this->rawColumns());

        $type = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            "SHOW COLUMNS FROM owa_event_raw LIKE 'goal\\_trigger\\_event\\_name'");
        $this->assertSame('varchar(64)', strtolower((string) $type['Type']));
        $this->assertSame('YES', $type['Null']);

        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'down is idempotent');
        $this->assertSame([], $this->rawColumns());

        $this->assertTrue($this->update->up());
        $this->assertSame(['goal_trigger_event_name'], $this->rawColumns());
    }

    /**
     * An upgraded raw and one created from the current entity have the same
     * columns in the same order, so up() on a fresh install changes nothing.
     */
    public function testUpGivesTheEntitysShape(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters owa_event_raw');
        }

        $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $db  = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->up());
        $this->assertSame($raw->getColumns(), $db->listColumns($raw->getTableName()), 'upgraded');

        $this->assertTrue($this->update->up());
        $this->assertSame($raw->getColumns(), $db->listColumns($raw->getTableName()), 'up() again changes nothing');
    }
}
