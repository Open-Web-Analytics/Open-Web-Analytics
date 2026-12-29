<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\CubeUpdate;
use OWA\Module\Base\Classes\Cube\Loads;
use OWA\Module\Base\Classes\Cube\MysqlStore;
use OWA\Module\Base\Classes\Cube\Schema;
use OWA\Module\Base\Classes\Cube\Status;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Base\Controller\StorageReportingUpdateSchemaCli;

/**
 * Cube versions (Cube\Schema) and cmd=storage-reporting-update-schema.
 *
 * The release's own number is 1 and has no step, so the tests set the code's
 * number and steps through Schema's seams: step 2 adds a probe column to the
 * fixture cube and drops it again.
 */
final class CubeSchemaTest extends CliControllerTestCase
{
    use CapturesLog;

    const PROPERTY = 7799500000000001;
    const NO_CUBE  = 7799500000000002;
    const COLUMN   = 'zz_cube_schema_probe';

    protected function setUp(): void
    {
        parent::setUp();

        self::dropFixtures();
        Schema::reset();
        CubeSchemaTestStep::$fails = false;

        foreach ([self::PROPERTY, self::NO_CUBE] as $id) {
            $property = \OWA\Core\CoreAPI::entityFactory('base.property');
            $property->setProperties([
                'id'            => $id,
                'name'          => 'Cube schema fixture',
                'domain'        => owa_test_property_domain($id),
                'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
                'creation_date' => time(),
            ]);
            $this->assertTrue((bool) $property->create(), 'seeding owa_property');
        }

        $this->assertTrue((bool) Cubes::create(self::PROPERTY), 'creating the fixture cube');
        Cubes::forgetExistence();
    }

    protected function tearDown(): void
    {
        Schema::reset();
        self::dropFixtures();

        parent::tearDown();
    }

    public function testThisReleaseIsAtTheBaselineWithNoStep(): void
    {
        $this->assertSame(Schema::BASELINE, Schema::required(), 'read from Base\\Module::$required_cube_schema_version');
        $this->assertSame([], Schema::steps());
        $this->assertSame(Schema::BASELINE, Schema::recorded(self::PROPERTY, 'mysql'), 'no number reads as the baseline');
        $this->assertTrue(Schema::isCurrent(self::PROPERTY, 'mysql'));
        $this->assertTrue(Schema::readable(self::PROPERTY));
        $this->assertNull(\OWA\Core\CoreAPI::getScopedSettingRow('property', (string) self::PROPERTY, 'base', Schema::SETTING),
            'creating a cube at the baseline writes no number');
    }

    public function testTheCheckQueuesEachStoreBehindOnceAndNoStoreAhead(): void
    {
        $this->atVersionTwo();

        $this->assertContains(['property_id' => (string) self::PROPERTY, 'store' => 'mysql', 'recorded' => 1], Schema::differing());

        $this->apply([]);
        $this->apply([]);

        $this->assertSame(1, $this->queued(self::PROPERTY), 'one job, after two checks: the key holds until it is claimed');

        $this->forgetQueued(self::PROPERTY);
        Schema::record(self::PROPERTY, 'mysql', 3);

        $said = $this->apply([]);

        $this->assertSame(0, $this->queued(self::PROPERTY), 'a store ahead is never queued');
        $this->assertStringContainsString('rollback=base.3', $said);
    }

    /**
     * @covers-setting base.cube_schema_versions
     */
    public function testTheStepsBringAStoreToTheCodesVersionOnce(): void
    {
        $this->atVersionTwo();

        $said = $this->apply(['property' => (string) self::PROPERTY, 'store' => 'mysql']);

        $this->assertContains(self::COLUMN, $this->columns());
        $this->assertSame(2, Schema::recorded(self::PROPERTY, 'mysql'));
        $this->assertStringContainsString('cube step 2 applied (adds ' . self::COLUMN . ')', $said);

        $again = $this->apply(['property' => (string) self::PROPERTY, 'store' => 'mysql']);

        $this->assertStringContainsString('is at cube version 2.', $again);
        $this->assertSame(1, CubeSchemaTestStep::$ran, 'a store at the code\'s version runs nothing');
    }

    public function testARollbackUndoesTheStep(): void
    {
        $this->atVersionTwo();
        $this->apply(['property' => (string) self::PROPERTY]);

        $said = $this->apply(['rollback' => 'base.2', 'property' => (string) self::PROPERTY]);

        $this->assertNotContains(self::COLUMN, $this->columns());
        $this->assertSame(1, Schema::recorded(self::PROPERTY, 'mysql'));
        $this->assertStringContainsString('Cube step 2 rolled back in 1 store.', $said);
    }

    public function testADryRunChangesNothing(): void
    {
        $this->atVersionTwo();

        $said = $this->apply(['property' => (string) self::PROPERTY, 'dry-run' => true]);

        $this->assertStringContainsString('would apply: 2 adds ' . self::COLUMN, $said);
        $this->assertNotContains(self::COLUMN, $this->columns());
        $this->assertSame(1, Schema::recorded(self::PROPERTY, 'mysql'));
    }

    public function testAFailedStepLeavesTheStoreWhereItWas(): void
    {
        $this->atVersionTwo();
        CubeSchemaTestStep::$fails = true;

        [$cli, $said] = $this->applyWith(['property' => (string) self::PROPERTY, 'store' => 'mysql']);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('cube step 2 (adds ' . self::COLUMN . ') failed. It stays at cube version 1.', $said);
        $this->assertSame(1, Schema::recorded(self::PROPERTY, 'mysql'));
    }

    public function testAStoreAheadOfTheCodeIsRefused(): void
    {
        Schema::record(self::PROPERTY, 'mysql', 3);

        [$cli, $said] = $this->applyWith(['property' => (string) self::PROPERTY, 'store' => 'mysql']);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('is at cube version 3 and this release expects 1', $said);
        $this->assertSame(3, Schema::recorded(self::PROPERTY, 'mysql'), 'left alone');
    }

    public function testAStoreWithNoCubeIsRecordedAtTheCodesVersion(): void
    {
        $this->atVersionTwo();

        $said = $this->apply(['property' => (string) self::NO_CUBE, 'store' => 'mysql']);

        $this->assertSame(2, Schema::recorded(self::NO_CUBE, 'mysql'));
        $this->assertSame(0, CubeSchemaTestStep::$ran);
        $this->assertStringContainsString('has no cube yet; it is created at cube version 2.', $said);
    }

    public function testACubeCreatedNowIsAtTheCodesVersion(): void
    {
        $this->atVersionTwo();

        $this->assertTrue((bool) Cubes::create(self::NO_CUBE));
        $this->assertSame(2, Schema::recorded(self::NO_CUBE, 'mysql'));
    }

    public function testNothingIsLoadedIntoAStoreAtAnotherVersion(): void
    {
        $this->atVersionTwo();

        $this->assertSame(['loaded' => 0, 'error' => ''],
            Loads::run((string) self::PROPERTY, new MysqlStore((string) self::PROPERTY), 'mysql'),
            'not an error: its outputs wait until its steps have run');
    }

    public function testACubeLackingAColumnIsSentBackThroughEveryStep(): void
    {
        $store = new MysqlStore((string) self::PROPERTY);

        $this->assertSame('', Loads::shapeRefusal((string) self::PROPERTY, $store, 'mysql'));

        $this->assertTrue((bool) $store->alterColumns([], ['page_title']));

        $refusal = Loads::shapeRefusal((string) self::PROPERTY, new MysqlStore((string) self::PROPERTY), 'mysql');

        $this->assertStringContainsString('lacks the columns page_title', $refusal);
        $this->assertSame(Schema::BASELINE - 1, Schema::recorded(self::PROPERTY, 'mysql'));
        $this->assertFalse(Schema::isCurrent(self::PROPERTY, 'mysql'));
    }

    public function testReportsWaitWhileTheirStoreIsAtAnotherVersion(): void
    {
        $this->assertNull(Status::readinessOfProperty((string) self::PROPERTY));

        $this->atVersionTwo();

        $readiness = Status::readinessOfProperty((string) self::PROPERTY);

        $this->assertSame('updating', $readiness['state'] ?? null);
        $this->assertStringContainsString('has not been updated yet', $readiness['message']);

        Schema::record(self::PROPERTY, 'mysql', 3);

        $this->assertStringContainsString('newer release', Status::readinessOfProperty((string) self::PROPERTY)['message']);
    }

    public function testCubeStatusSaysWhichStoreIsAtAnotherVersion(): void
    {
        $this->assertSame([], Status::cubeVersionChecks((string) self::PROPERTY));

        $this->atVersionTwo();

        $checks = Status::cubeVersionChecks((string) self::PROPERTY);

        $this->assertSame(Status::YELLOW, $checks[0]['level']);
        $this->assertStringContainsString('At version 1 of 2.', $checks[0]['detail']);

        Schema::record(self::PROPERTY, 'mysql', 3);

        $this->assertSame(Status::RED, Status::cubeVersionChecks((string) self::PROPERTY)[0]['level']);
    }

    /** The code at cube version 2, whose step adds the probe column. */
    private function atVersionTwo(): void
    {
        CubeSchemaTestStep::$ran = 0;
        Schema::$required        = 2;
        Schema::$steps           = [2 => new CubeSchemaTestStep()];
        Schema::$steps[2]->number = 2;
    }

    private function apply(array $params): string
    {
        return $this->applyWith($params)[1];
    }

    /** @return array{0: StorageReportingUpdateSchemaCli, 1: string} */
    private function applyWith(array $params): array
    {
        \OWA\Core\Controller\Cli::$exit_code = 0;

        $cli = new StorageReportingUpdateSchemaCli($params);

        return [$cli, $this->saidDuring(fn () => $cli->doAction())];
    }

    /** @return list<string> */
    private function columns(): array
    {
        return (new MysqlStore((string) self::PROPERTY))->columns();
    }

    private function queued(int $property_id): int
    {
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE dedupe_key = '%s' AND status = 'pending'",
            \OWA\Module\Base\Classes\JobQueue::table(), Schema::JOB_KEY . $property_id . ':mysql'));

        return (int) ($row['n'] ?? 0);
    }

    private function forgetQueued(int $property_id): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf("DELETE FROM %s WHERE dedupe_key LIKE '%s%%'",
            \OWA\Module\Base\Classes\JobQueue::table(), Schema::JOB_KEY . $property_id . ':'));
    }

    private static function dropFixtures(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ([self::PROPERTY, self::NO_CUBE] as $id) {
            $db->query(sprintf('DELETE FROM %s WHERE id = %d',
                \OWA\Core\CoreAPI::entityFactory('base.property')->getTableName(), $id));
            $db->query(sprintf("DELETE FROM %s WHERE dedupe_key LIKE '%s%%'",
                \OWA\Module\Base\Classes\JobQueue::table(), Schema::JOB_KEY . $id . ':'));
            \OWA\Core\CoreAPI::clearScopedSetting('property', (string) $id, 'base', Schema::SETTING);

            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor($id), $suffix));
            }
        }

        Cubes::forgetExistence();
    }
}

/** Cube step 2 of the tests: adds the probe column, and drops it again. */
final class CubeSchemaTestStep extends CubeUpdate
{
    public static int $ran = 0;

    public static bool $fails = false;

    public function up(Store $store)
    {
        self::$ran++;

        if (self::$fails) {
            return false;
        }

        return in_array(CubeSchemaTest::COLUMN, $store->columns(), true)
            || $store->alterColumns([CubeSchemaTest::COLUMN => 'INT NULL'], []);
    }

    public function down(Store $store)
    {
        return $this->dropColumns($store, [CubeSchemaTest::COLUMN]);
    }

    public function describe()
    {
        return 'adds ' . CubeSchemaTest::COLUMN;
    }
}
