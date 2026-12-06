<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update105: goal_trigger_event_name on owa_event_raw and on no cube, and the
 * session's tags on every cube.
 *
 * The cube half's down() is not exercised here: it drops the columns from
 * EVERY cube on the database the suite runs against, and the up() after it
 * brings them back empty (Update072Test says why). The raw half is rolled
 * back and forward.
 */
final class Update105Test extends TestCase
{
    const FIXTURE_PROPERTY = 7775000000000105;

    private \OWA\Module\Base\Update\Update105 $update;

    /** The raw half alone, so its round trip leaves the cubes alone. */
    private $raw;

    private bool $createdCube = false;

    protected function setUp(): void
    {
        $this->update = new \OWA\Module\Base\Update\Update105();

        $this->raw = new class extends \OWA\Module\Base\Update\Update105 {
            public function up($force = false)
            {
                return $this->upRaw();
            }

            public function down()
            {
                return $this->downRaw();
            }
        };
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            $this->raw->up();
        }

        if ($this->createdCube) {
            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s%s',
                    \OWA\Module\Base\Classes\Cube\Cubes::tableFor(self::FIXTURE_PROPERTY), $suffix));
            }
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

    /**
     * Raw's column is raw only, and appended: ADD COLUMN puts it last, so the
     * entity declares it after every column before it. Only columns later
     * updates appended follow it (Update112's hhmm).
     */
    public function testTheTriggerColumnIsRawOnlyAndLast(): void
    {
        $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns();
        $cube = \OWA\Core\CoreAPI::entityFactory('base.event')->getColumns();

        $this->assertSame(['goal_trigger_event_name', 'hhmm'], array_slice($raw, -2));
        $this->assertNotContains('goal_trigger_event_name', $cube);
    }

    /** The cube's columns are the cube's last, in the update's order, and not raw's. */
    public function testTheCubeColumnsAreTheCubesLast(): void
    {
        $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns();
        $cube = \OWA\Core\CoreAPI::entityFactory('base.event')->getColumns();

        $columns = \OWA\Module\Base\Update\Update105::CUBE_COLUMNS;

        $this->assertSame($columns, array_slice($cube, -count($columns)));

        foreach ($columns as $column) {
            $this->assertNotContains($column, $raw, 'the build stamps it from the session; raw has nothing to carry');
        }
    }

    public function testRawUpDownAndAgain(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters owa_event_raw');
        }

        $this->assertTrue($this->raw->up());
        $this->assertTrue($this->raw->up(), 'up is idempotent');
        $this->assertSame(['goal_trigger_event_name'], $this->rawColumns());

        $type = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            "SHOW COLUMNS FROM owa_event_raw LIKE 'goal\\_trigger\\_event\\_name'");
        $this->assertSame('varchar(64)', strtolower((string) $type['Type']));
        $this->assertSame('YES', $type['Null']);

        $this->assertTrue($this->raw->down());
        $this->assertTrue($this->raw->down(), 'down is idempotent');
        $this->assertSame([], $this->rawColumns());

        $this->assertTrue($this->raw->up());
        $this->assertSame(['goal_trigger_event_name'], $this->rawColumns());
    }

    /**
     * up() appends the column, which is where the entity declares it (last),
     * so a fresh raw and an upgraded one both end with it; and a raw that has
     * it is left as it is.
     */
    public function testRawUpAppendsTheColumnLast(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters owa_event_raw');
        }

        $table = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
        $db    = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertTrue($this->raw->down());
        $before = $db->listColumns($table);

        $this->assertTrue($this->raw->up());
        $this->assertSame(array_merge($before, ['goal_trigger_event_name']), $db->listColumns($table), 'appended');

        $this->assertTrue($this->raw->up());
        $this->assertSame(array_merge($before, ['goal_trigger_event_name']), $db->listColumns($table),
            'up() again changes nothing');
    }

    public function testUpIsIdempotentAndEveryCubeHasTheColumns(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters the cubes');
        }

        // CI's database has no cube until a build makes one.
        if (!\OWA\Module\Base\Classes\Cube\Cubes::allTables()) {
            $this->assertTrue((bool) \OWA\Module\Base\Classes\Cube\Cubes::create(self::FIXTURE_PROPERTY),
                'creating a fixture cube');
            $this->createdCube = true;
        }

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'up is idempotent');

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (\OWA\Module\Base\Classes\Cube\Cubes::allTables() as $table) {
            foreach (\OWA\Module\Base\Update\Update105::CUBE_COLUMNS as $column) {
                $this->assertNotEmpty((array) $db->get_results("SHOW COLUMNS FROM $table LIKE '$column'"),
                    "$table.$column");
            }

            $this->assertNotTrue($db->hasInstantColumns($table),
                "$table: a cube with instant columns refuses the build's partition swap");
        }
    }
}
