<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Batches;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\MysqlStore;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Base\Controller\CubeRebuildCli;

/**
 * A MySQL cube fits the build's batches to its partitions.
 *
 * A batch that is a partition is exchanged straight in. Batches inside a
 * larger partition are kept until the batches reach past it, or the run ends;
 * then the days no batch named are copied in from the cube as they were and
 * the partition is exchanged once.
 */
final class CubeBatchLoadTest extends TestCase
{
    use CapturesLog;

    const PROPERTY = 7799000000000001;
    const SITE     = 'cube-batch-load';
    const VISITOR  = 8899500000000001;

    /** Three days of a month old enough to be one monthly partition, five days apart. */
    private static int $d1;
    private static int $d2;
    private static int $d3;

    /** A day of an older month: the first day raw holds. */
    private static int $older;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        $month       = (int) date('Ym01', strtotime('first day of -3 months'));
        self::$d1    = $month + 9;
        self::$d2    = $month + 14;
        self::$d3    = $month + 19;
        self::$older = (int) date('Ym10', strtotime('first day of -5 months'));

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Cube batch load fixture',
            'domain'        => owa_test_property_domain(self::PROPERTY),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ]);

        if (!$property->create()) {
            throw new \RuntimeException('seeding owa_property failed');
        }

        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id'          => self::PROPERTY * 10,
            'site_id'     => self::SITE,
            'property_id' => self::PROPERTY,
            'name'        => 'Cube batch load fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        foreach ([self::$older, self::$d1, self::$d2, self::$d3] as $n => $day) {
            self::seedRaw($day, $n + 1);
        }

        \OWA\Core\CoreAPI::forgetRegisteredSites();

        // The first build creates the cube and reads back to the first day in raw.
        self::rebuild([]);
    }

    public static function tearDownAfterClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this builds a cube.');
        }
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['base.event_raw', 'base.visitor_acquisition', 'base.site'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), $db->prepare(self::SITE)));
        }

        foreach ($db->listTables(Cubes::tableFor(self::PROPERTY) . '_') as $table) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        owa_test_remove_property(self::PROPERTY);
    }

    /** One page view at noon on a day, in its own session. */
    private static function seedRaw(int $yyyymmdd, int $n): void
    {
        $ts      = strtotime((string) $yyyymmdd . ' 12:00:00') * 1000000 + $n;
        $session = 8899600000000000 + $n;

        $entity = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $entity->setProperties([
            'id'            => \OWA\Module\Base\Classes\V2Event::id(self::SITE, self::VISITOR, $session, $ts, 'page_view'),
            'event_type'    => 'page_view',
            'site_id'       => self::SITE,
            'visitor_id'    => self::VISITOR,
            'session_id'    => $session,
            'ts'            => $ts,
            'yyyymmdd'      => $yyyymmdd,
            'page_location' => 'https://example.test/',
            'page_path'     => '/',
            'is_goal_event' => 0,
        ]);

        if (!$entity->create()) {
            throw new \RuntimeException('seeding owa_event_raw failed');
        }
    }

    private static function rebuild(array $params): void
    {
        $class = new ReflectionClass(CubeRebuildCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $p     = $class->getProperty('params');
        $p->setValue($cli, $params + ['property' => (string) self::PROPERTY]);

        $was = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = fopen('php://memory', 'w+');

        try {
            $cli->action();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }
    }

    private function cube(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    /** @return array<int, int> yyyymmdd => built_at, for every day the cube holds */
    private function builtAtByDay(): array
    {
        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf(
                'SELECT yyyymmdd, MIN(built_at) AS b, COUNT(*) AS n FROM %s GROUP BY yyyymmdd', $this->cube())) as $row) {
            $out[(int) $row['yyyymmdd']] = (int) $row['b'];
        }

        return $out;
    }

    /** The partition holding a day. */
    private function partitionOf(int $day): array
    {
        foreach ((new MysqlStore(self::PROPERTY))->spans() as $span) {
            if ((int) $span['start'] <= $day && $day < (int) $span['less_than']) {
                return $span;
            }
        }

        $this->fail('no partition holds ' . $day);
    }

    /** A staging table holding the cube's rows for $from to $to, stamped $built_at. */
    private function staging(int $from, int $to, int $built_at): string
    {
        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $name = $this->cube() . '_t';

        $db->query(sprintf('DROP TABLE IF EXISTS %s', $name));
        $this->assertTrue((new MysqlStore(self::PROPERTY))->createStaging($name));
        $db->query(sprintf('INSERT INTO %s SELECT * FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d',
            $name, $this->cube(), $from, $to));
        $db->query(sprintf('UPDATE %s SET built_at = %d', $name, $built_at));

        return $name;
    }

    private function heldTables(): array
    {
        return \OWA\Core\CoreAPI::dbSingleton()->listTables($this->cube() . MysqlStore::HELD_INFIX);
    }

    public function testTheFirstBuildFillsEachMonthlyPartitionOnce(): void
    {
        $built = $this->builtAtByDay();

        foreach ([self::$older, self::$d1, self::$d2, self::$d3] as $day) {
            $this->assertArrayHasKey($day, $built, $day . ' is built');
        }

        $partition = $this->partitionOf(self::$d2);

        $this->assertGreaterThan((int) $partition['start'], self::$d1, 'the fixture needs a partition of several days');
        $this->assertLessThan((int) $partition['less_than'], self::$d3);
        $this->assertSame([], $this->heldTables(), 'nothing is left behind');
    }

    /**
     * Rebuilding one old day by hand rebuilds it and a day either side. The
     * other days of its partition are copied in as they were.
     */
    public function testRebuildingOneOldDayLeavesTheRestOfItsPartitionAsBuilt(): void
    {
        $before = $this->builtAtByDay();

        self::rebuild(['from' => (string) self::$d2, 'to' => (string) self::$d2]);

        $after = $this->builtAtByDay();

        $this->assertGreaterThan($before[self::$d2], $after[self::$d2] ?? null, 'the named day is rebuilt');
        $this->assertSame($before[self::$d1], $after[self::$d1] ?? null, 'five days before: copied as built');
        $this->assertSame($before[self::$d3], $after[self::$d3] ?? null, 'five days after: copied as built');
        $this->assertSame($before[self::$older], $after[self::$older] ?? null);
        $this->assertSame(array_keys($before), array_keys($after), 'no day lost or added');
        $this->assertSame([], $this->heldTables());
    }

    /** A caller that builds one batch on its own gets it published before rebuild() returns. */
    public function testARebuildOnItsOwnPublishesWhatItBuilt(): void
    {
        $before  = $this->builtAtByDay();
        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $result  = $builder->rebuild($builder->batches(self::$d3, self::$d3)[0]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertGreaterThan($before[self::$d3], $this->builtAtByDay()[self::$d3] ?? 0);
        $this->assertSame($before[self::$d1], $this->builtAtByDay()[self::$d1] ?? null);
        $this->assertSame([], $this->heldTables());
    }

    public function testABatchInsideAPartitionIsHeldUntilTheRunFinishes(): void
    {
        $store  = new MysqlStore(self::PROPERTY);
        $before = $this->builtAtByDay();
        $stamp  = $before[self::$d2] + 1000;

        $answer = $store->replace(['name' => 'p' . self::$d2, 'start' => (string) self::$d2,
            'less_than' => (string) Batches::dayAfter(self::$d2)], $this->staging(self::$d2, Batches::dayAfter(self::$d2), $stamp));

        $this->assertSame(Store::HELD, $answer);
        $this->assertSame($before, $this->builtAtByDay(), 'nothing is published yet');
        $this->assertCount(1, $this->heldTables());

        $this->assertSame(Store::REPLACED, $store->finish());

        $after = $this->builtAtByDay();

        $this->assertSame($stamp, $after[self::$d2] ?? null);
        $this->assertSame($before[self::$d1], $after[self::$d1] ?? null);
        $this->assertSame($before[self::$d3], $after[self::$d3] ?? null);
        $this->assertSame([], $this->heldTables());
    }

    public function testAPartitionIsPublishedOnceTheBatchesReachPastIt(): void
    {
        $store = new MysqlStore(self::PROPERTY);
        $stamp = $this->builtAtByDay()[self::$d2] + 2000;
        $next  = (int) $this->partitionOf(self::$d2)['less_than'];

        $this->assertSame(Store::HELD, $store->replace(['name' => 'p' . self::$d2, 'start' => (string) self::$d2,
            'less_than' => (string) Batches::dayAfter(self::$d2)], $this->staging(self::$d2, Batches::dayAfter(self::$d2), $stamp)));

        // A batch of the next month, which holds nothing.
        $store->replace(['name' => 'p' . $next, 'start' => (string) $next, 'less_than' => (string) Batches::dayAfter($next)],
            $this->staging($next, Batches::dayAfter($next), $stamp));

        $this->assertSame($stamp, $this->builtAtByDay()[self::$d2], 'published before the run ends');
        $this->assertSame(Store::REPLACED, $store->finish());
    }

    public function testBatchesThatCoverAPartitionAreExchangedOnce(): void
    {
        $store = new CubeBatchLoadTestStore(self::PROPERTY);
        $part  = $this->partitionOf(self::$d2);
        $mid   = Batches::dayAfter(self::$d2);
        $stamp = $this->builtAtByDay()[self::$d2] + 3000;

        $this->assertSame(Store::HELD, $store->replace(['name' => $part['name'], 'start' => $part['start'], 'less_than' => (string) $mid],
            $this->staging((int) $part['start'], $mid, $stamp)));
        $this->assertSame(0, $store->exchanges);

        $this->assertSame(Store::REPLACED, $store->replace(['name' => 'p' . $mid, 'start' => (string) $mid, 'less_than' => $part['less_than']],
            $this->staging($mid, (int) $part['less_than'], $stamp)), 'the last batch of the partition publishes it');
        $this->assertSame(1, $store->exchanges);

        $built = $this->builtAtByDay();

        foreach ([self::$d1, self::$d2, self::$d3] as $day) {
            $this->assertSame($stamp, $built[$day] ?? null);
        }

        $this->assertSame(Store::REPLACED, $store->finish());
        $this->assertSame(1, $store->exchanges, 'nothing was left to publish');
    }

    public function testABatchThatIsAPartitionIsExchangedStraightIn(): void
    {
        $store = new CubeBatchLoadTestStore(self::PROPERTY);
        $today = (int) date('Ymd');
        $part  = $this->partitionOf($today);

        $this->assertSame((string) $today, $part['start'], "today is a partition of its own");

        $this->assertSame(Store::REPLACED, $store->replace($part, $this->staging($today, Batches::dayAfter($today), 1)));
        $this->assertSame(1, $store->exchanges);
        $this->assertSame([], $this->heldTables(), 'no held table for it');
    }

    public function testDaysNoDatedPartitionHoldsAreRefused(): void
    {
        $store  = new MysqlStore(self::PROPERTY);
        $before = $this->builtAtByDay();

        $staging = $this->staging(20990101, 20990102, 1);
        $answer  = null;
        $log     = $this->logDuring(function () use ($store, $staging, &$answer) {
            $answer = $store->replace(['name' => 'p20990101', 'start' => '20990101', 'less_than' => '20990102'], $staging);
        });

        $this->assertSame('no dated partition holds those days', $answer);
        $this->assertStringContainsString('partition-rotate', $log);
        $this->assertSame($before, $this->builtAtByDay());
    }

    public function testFinishingDropsAHeldTableAnEarlierRunLeftBehind(): void
    {
        $store = new MysqlStore(self::PROPERTY);

        $this->assertTrue(\OWA\Core\CoreAPI::dbSingleton()->createUnpartitionedCopy($store->heldTable('p20000101'), $this->cube()));
        $this->assertCount(1, $this->heldTables());

        $this->assertSame(Store::REPLACED, $store->finish());
        $this->assertSame([], $this->heldTables());
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s_t', $this->cube()));
        }
    }
}

/** Counts its exchanges. */
final class CubeBatchLoadTestStore extends MysqlStore
{
    public int $exchanges = 0;

    protected function exchange($partition, $with)
    {
        $this->exchanges++;

        return parent::exchange($partition, $with);
    }
}
