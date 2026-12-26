<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Builder;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\MysqlStore;
use OWA\Module\Base\Classes\Cube\Store;

/**
 * Where a Property's cube lives: Cubes::store() picks the store, and a build,
 * the status screen, custom dimensions and report queries reach the cube only
 * through it.
 *
 * MysqlStore is asserted against a real cube. The build is asserted through a
 * store a `cube_store` filter supplies, which records what the build asked of
 * it and passes everything to the MysqlStore underneath.
 */
final class CubeStoreTest extends TestCase
{
    const PROPERTY = 7793000000000001;
    const SITE     = 'cube-store-fixture';
    const VISITOR  = 8896000000000001;

    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        \OWA\Core\CoreAPI::registerFilter('cube_store', [CubeStoreTestPicker::class, 'pick']);

        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Cube store fixture',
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
            'name'        => 'Cube store fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        owa_test_daily_partitions(Cubes::tableFor(self::PROPERTY), self::day(10));
    }

    public static function tearDownAfterClass(): void
    {
        CubeStoreTestPicker::$store = null;

        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
    }

    protected function setUp(): void
    {
        CubeStoreTestPicker::$store     = null;
        CubeStoreTestPicker::$asked_for = [];
        Cubes::forgetExistence();

        if ($this->needsDatabase() && !owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this reads a cube.');
        }

        if (owa_test_db_available()) {
            $db = \OWA\Core\CoreAPI::dbSingleton();
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), self::SITE));
            $db->query(sprintf('DELETE FROM %s', Cubes::tableFor(self::PROPERTY)));
        }
    }

    protected function tearDown(): void
    {
        CubeStoreTestPicker::$store = null;
    }

    public function testAReportReadsTheCubeOnItsStoresConnection(): void
    {
        $day = self::day(3);

        self::seedRaw($day);
        $this->assertTrue($this->rebuild($day)['ok']);

        $reader    = \OWA\Core\CoreAPI::dbFactory();
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $recording->reader = $reader;
        CubeStoreTestPicker::$store = $recording;

        $runner = new \OWA\Module\Base\Classes\ReportQueryRunner([
            'metrics'   => ['pageViews'],
            'siteId'    => self::SITE,
            'period'    => 'date_range',
            'startDate' => (string) $day,
            'endDate'   => (string) $day,
        ]);
        $rs = $runner->getResultSet();

        $this->assertSame([], (array) $rs->request_errors);
        $this->assertSame(1, (int) $rs->aggregates['pageViews']['value']);
        $this->assertGreaterThan(0, $reader->num_queries, 'the aggregate ran on the store\'s connection');
    }

    public function testAConnectionGivenToTheQueryServesItWhateverTheStore(): void
    {
        $given     = \OWA\Core\CoreAPI::dbFactory();
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $recording->reader = \OWA\Core\CoreAPI::dbFactory();
        CubeStoreTestPicker::$store = $recording;

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager($given);
        $rsm->setSiteId(self::SITE);

        $this->assertSame($given, $rsm->reader());

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager();
        $rsm->setSiteId(self::SITE);

        $this->assertSame($recording->reader, $rsm->reader());
    }

    public function testAQueryIsWrittenInItsStoresDialect(): void
    {
        require_once __DIR__ . '/ReadDialectTest.php';

        $reader = \OWA\Core\CoreAPI::dbFactory();
        $reader->useDialect(new ReadDialectTestFake());

        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $recording->reader = $reader;
        CubeStoreTestPicker::$store = $recording;

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager();
        $rsm->setSiteId(self::SITE);
        $rsm->setMetrics(['pageViews']);
        $rsm->setDimensions(['dayOfWeek', 'pagePathPlusQuery']);

        $entity = $rsm->loadBaseEntity();
        $alias  = $entity->getTableAlias();

        $this->assertSame("dayOfWeek<$alias.yyyymmdd>", $rsm->lookupDimension('dayOfWeek', $entity)['column']);
        $this->assertStringStartsWith('NULLIF(concat<', $rsm->lookupDimension('pagePathPlusQuery', $entity)['column']);

        $key = (string) $rsm->groupKeySql();

        $this->assertStringStartsWith("groupKey<COALESCE(concat<'v'|dayOfWeek<$alias.yyyymmdd>>, 'n')|", $key);

        $rsm->addFilter('pagePath', '/a', '=@');

        $inner = (array) $rsm->groupKeysQuery();

        $this->assertStringContainsString('contains<?|', (string) $inner[0]);
        $this->assertStringNotContainsString('LOCATE', (string) $inner[0]);
    }

    public function testWhetherACubeExistsIsTheStoresAnswer(): void
    {
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $recording->exists = false;
        CubeStoreTestPicker::$store = $recording;

        // The MySQL table is there; the store says the cube is not.
        $this->assertTrue((new MysqlStore(self::PROPERTY))->exists());
        $this->assertFalse(Cubes::exists(self::PROPERTY));
        $this->assertFalse(\OWA\Module\Base\Controller\CustomDimensions::cubeState((string) self::PROPERTY)['exists']);
    }

    private function needsDatabase(): bool
    {
        return !in_array($this->name(), [
            'testAPropertysCubeIsInMysqlByDefault',
            'testAStoreAFilterReturnsIsTheOneUsed',
            'testAFilterReturningSomethingElseLeavesTheCubeInMysql',
            'testOnlyAPropertyIdIsHandedToAStore',
            'testAStoreForAnotherPropertyIsRefused',
        ], true);
    }

    public function testAPropertysCubeIsInMysqlByDefault(): void
    {
        $store = Cubes::store(self::PROPERTY);

        $this->assertInstanceOf(MysqlStore::class, $store);
        $this->assertSame(Cubes::tableFor(self::PROPERTY), $store->table());
    }

    public function testAStoreAFilterReturnsIsTheOneUsed(): void
    {
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        CubeStoreTestPicker::$store = $recording;

        $this->assertSame($recording, Cubes::store(self::PROPERTY));
        $this->assertSame([(string) self::PROPERTY], CubeStoreTestPicker::$asked_for);
    }

    public function testOnlyAPropertyIdIsHandedToAStore(): void
    {
        CubeStoreTestPicker::$store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        foreach (['', '0', '007', 'abc', '1 OR 1=1', '7793000000000001; DROP TABLE x', '-5', '1.5'] as $id) {
            $store = Cubes::store($id);

            $this->assertInstanceOf(MysqlStore::class, $store, var_export($id, true));
            $this->assertSame($id, $store->propertyId());
        }

        $this->assertSame([], CubeStoreTestPicker::$asked_for, 'no filter was asked');
    }

    public function testAStoreForAnotherPropertyIsRefused(): void
    {
        $other = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $other->property = '7793000000000002';
        CubeStoreTestPicker::$store = $other;

        $store = Cubes::store(self::PROPERTY);

        $this->assertInstanceOf(MysqlStore::class, $store);
        $this->assertSame((string) self::PROPERTY, $store->propertyId());
    }

    public function testAFilterReturningSomethingElseLeavesTheCubeInMysql(): void
    {
        CubeStoreTestPicker::$store = 'not a store';

        $this->assertInstanceOf(MysqlStore::class, Cubes::store(self::PROPERTY));
    }

    public function testTheMysqlStoreDescribesItsCube(): void
    {
        $store = new MysqlStore(self::PROPERTY);
        $spans = $store->spans();

        $this->assertTrue($store->exists());
        $this->assertSame('', $store->replaceRefusal());
        $this->assertNotEmpty($spans);
        $this->assertSame(['name' => 'pmax', 'rows' => 0], $store->outsideSpans());
        $this->assertContains('built_at', $store->columns());
        $this->assertSame([], $store->columns('cd_'));

        foreach ($spans as $span) {
            $this->assertNotSame('pmax', $span['name'], 'the catch-all is not a span');
        }

        $this->assertFalse((new MysqlStore(7793000000000099))->exists());
    }

    public function testReplacingASpanMakesTheStagingRowsItsContents(): void
    {
        $day   = self::day(3);
        $store = new MysqlStore(self::PROPERTY);
        $span  = $this->spanFor($store, $day);

        self::seedRaw($day);
        $this->assertTrue($this->rebuild($day)['ok']);

        $built_at = $store->builtAt($span);

        $this->assertNotNull($built_at);
        $this->assertSame([$day => 1], $store->countsByDay($day, $day));
        $this->assertSame($day, $store->firstDay([self::SITE]));
        $this->assertNull($store->firstDay([]));
        $this->assertFalse($store->holdsDaysBefore($span, $day));
        $this->assertTrue($store->holdsDaysBefore($span, $day + 1));

        // An empty staging table, swapped in, empties the span.
        $staging = Cubes::tableFor(self::PROPERTY) . '_store_probe';
        $db      = \OWA\Core\CoreAPI::dbSingleton();

        $db->query('DROP TABLE IF EXISTS ' . $staging);

        try {
            $this->assertTrue($store->createStaging($staging));
            $this->assertSame(Store::REPLACED, $store->replace($span, $staging));
            $this->assertSame([], $store->countsByDay($day, $day));
            $this->assertNull($store->builtAt($span));
        } finally {
            $db->query('DROP TABLE IF EXISTS ' . $staging);
        }
    }

    public function testAFailedReplaceNamesWhatFailed(): void
    {
        $store = new MysqlStore(self::PROPERTY);

        $this->assertSame('EXCHANGE PARTITION failed',
            $store->replace($this->spanFor($store, self::day(3)), 'owa_no_such_staging_table'));
    }

    public function testAddingAndDroppingAColumnGoesThroughTheStore(): void
    {
        $store = new MysqlStore(self::PROPERTY);

        $this->assertTrue($store->alterColumns(['cd_store_probe' => OWA_DTD_BIGINT . ' NULL'], []));
        $this->assertSame(['cd_store_probe'], $store->columns('cd_'));
        $this->assertTrue($store->alterColumns([], ['cd_store_probe']));
        $this->assertSame([], $store->columns('cd_'));
    }

    /**
     * THE BUILD PUBLISHES THROUGH THE STORE: it asks the Property's store for
     * staging and hands the finished table to replace(). The working tables
     * stay named after the Property, in the database the build runs on.
     */
    public function testABuildStagesAndReplacesThroughThePropertysStore(): void
    {
        $day       = self::day(4);
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        CubeStoreTestPicker::$store = $recording;

        self::seedRaw($day);

        $result  = $this->rebuild($day);
        $staging = Cubes::tableFor(self::PROPERTY) . '_rebuild';

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertContains('createStaging ' . $staging, $recording->calls);
        $this->assertContains('replace ' . $this->spanFor($recording, $day)['name'] . ' ' . $staging,
            $recording->calls);
        $this->assertSame([$day => 1], $recording->countsByDay($day, $day));
    }

    /** A store that is busy leaves the span as it was, and the build says the next run swaps it. */
    public function testABusyStoreLeavesTheSpanForTheNextRun(): void
    {
        $day   = self::day(5);
        $mysql = new MysqlStore(self::PROPERTY);

        self::seedRaw($day);
        $this->assertTrue($this->rebuild($day)['ok']);

        $before = $mysql->builtAt($this->spanFor($mysql, $day));

        self::seedRaw($day);

        $busy = new CubeStoreTestRecorder($mysql);
        $busy->answer = Store::BUSY;

        CubeStoreTestPicker::$store = $busy;

        $result = $this->rebuild($day);

        $this->assertFalse($result['ok']);
        $this->assertSame('the cube was in use; the next run swaps it', $result['error']);
        $this->assertSame([$day => 1], $mysql->countsByDay($day, $day));
        $this->assertSame($before, $mysql->builtAt($this->spanFor($mysql, $day)));
        $this->assertFalse(\OWA\Core\CoreAPI::dbSingleton()->tableExists(Cubes::tableFor(self::PROPERTY) . '_rebuild'),
            'the staging table is dropped');
    }

    /** The daily rotate gives a cube kept outside MySQL its retention window through its store. */
    public function testTheRotateAppliesACubesWindowThroughAStoreOutsideMysql(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;
        $store->pruned = 42;

        CubeStoreTestPicker::$store = $store;

        $cutoff = \OWA\Module\Base\Classes\Retention::cutoff(3);
        $out    = $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], false);

        $this->assertSame(['pruneBefore ' . $cutoff], $store->calls);
        $this->assertStringContainsString(sprintf('%s: deleted 42 rows before %d.', Cubes::tableFor(self::PROPERTY), $cutoff), $out);
    }

    public function testADryRunSaysWhatItWouldDelete(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;

        CubeStoreTestPicker::$store = $store;

        $out = $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], true);

        $this->assertSame([], $store->calls);
        $this->assertStringContainsString(sprintf('%s: would delete every day before %d.', Cubes::tableFor(self::PROPERTY),
            \OWA\Module\Base\Classes\Retention::cutoff(3)), $out);
    }

    public function testACubeKeptWholeOrInMysqlIsNotPrunedThere(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;

        CubeStoreTestPicker::$store = $store;

        $this->prune(['cube' => 0, 'property' => (string) self::PROPERTY], false);
        $this->assertSame([], $store->calls, 'no window: everything is kept');

        CubeStoreTestPicker::$store = null;

        $this->assertNull((new MysqlStore(self::PROPERTY))->pruneBefore(20200101), 'partition-rotate drops a MySQL cube\'s partitions');
        $this->assertSame('', $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], false));
    }

    /**
     * PartitionRotateCli's step for cubes outside MySQL, and what it wrote.
     *
     * @param array<string, int|string> $whatif
     */
    private function prune(array $whatif, bool $dry_run): string
    {
        $class = new ReflectionClass(\OWA\Module\Base\Controller\PartitionRotateCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $class->getProperty('params')->setValue($cli, []);

        $stream = fopen('php://memory', 'w+');
        $was    = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            (new ReflectionMethod($cli, 'pruneOtherStores'))->invoke($cli, $whatif, 0, $dry_run);
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($stream);

        $lines = array_filter(explode("\n", (string) stream_get_contents($stream)),
            fn ($line) => str_contains($line, Cubes::tableFor(self::PROPERTY)));

        return implode("\n", $lines);
    }

    /** @return array{ok: bool, error: string} */
    private function rebuild(int $day): array
    {
        $builder = new Builder(self::PROPERTY);

        return $builder->rebuild($builder->partitions($day, $day)[0]);
    }

    /** @return array{name: string, start: string, less_than: string} */
    private function spanFor(Store $store, int $day): array
    {
        foreach ($store->spans() as $span) {
            if ((int) $span['start'] <= $day && $day < (int) $span['less_than']) {
                return $span;
            }
        }

        throw new \RuntimeException("no span holds $day");
    }

    private static function seedRaw(int $yyyymmdd): void
    {
        $n       = ++self::$seq;
        $ts      = strtotime((string) $yyyymmdd . ' 12:00:00') * 1000000 + $n;
        $session = 8896000000000100 + $n;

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

    private static function day(int $ago): int
    {
        return (int) date('Ymd', strtotime("-$ago days"));
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['base.event_raw', 'base.visitor_acquisition', 'base.site'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), self::SITE));
        }

        owa_test_remove_property(self::PROPERTY);

        foreach (['', '_rebuild', '_computed', '_lists', '_store_probe'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }
    }
}

/** The `cube_store` listener these tests attach: returns $store when one is set. */
final class CubeStoreTestPicker
{
    /** @var mixed */
    public static $store = null;

    /** @var list<string> */
    public static array $asked_for = [];

    public static function pick($mysql, $property_id)
    {
        if (self::$store === null) {
            return $mysql;
        }

        self::$asked_for[] = $property_id;

        return self::$store;
    }
}

/** A store that records each call and passes it to another, or answers replace() itself. */
final class CubeStoreTestRecorder implements Store
{
    /** @var list<string> */
    public array $calls = [];

    /** @var string|null what replace() returns without replacing; null passes it on */
    public ?string $answer = null;

    /** @var \OWA\Core\Db|null what reader() returns; null passes it on */
    public ?\OWA\Core\Db $reader = null;

    /** @var bool|null what exists() answers; null passes it on */
    public ?bool $exists = null;

    public function __construct(private Store $inner)
    {
    }

    /** @var string|null what propertyId() answers; null passes it on */
    public ?string $property = null;

    public function propertyId() { return $this->property ?? $this->inner->propertyId(); }
    public function table() { return $this->inner->table(); }
    public function exists() { return $this->exists ?? $this->inner->exists(); }
    public function reader() { return $this->reader ?? $this->inner->reader(); }
    public function create() { return $this->inner->create(); }
    public function replaceRefusal() { return $this->inner->replaceRefusal(); }
    public function spans() { return $this->inner->spans(); }
    public function coverFrom($day) { return $this->inner->coverFrom($day); }
    public function builtAt(array $span) { return $this->inner->builtAt($span); }
    public function holdsDaysBefore(array $span, $day) { return $this->inner->holdsDaysBefore($span, $day); }
    public function firstDay(array $sites) { return $this->inner->firstDay($sites); }
    public function countsByDay($from, $to) { return $this->inner->countsByDay($from, $to); }
    public function outsideSpans() { return $this->inner->outsideSpans(); }
    public function columns($prefix = '') { return $this->inner->columns($prefix); }
    public function alterColumns(array $add, array $drop) { return $this->inner->alterColumns($add, $drop); }

    /** @var int|null|false what pruneBefore() answers without pruning; null passes it on */
    public $pruned = null;

    public function pruneBefore($day)
    {
        $this->calls[] = 'pruneBefore ' . $day;

        return $this->pruned ?? $this->inner->pruneBefore($day);
    }

    public function createStaging($name)
    {
        $this->calls[] = 'createStaging ' . $name;

        return $this->inner->createStaging($name);
    }

    public function replace(array $span, $staging)
    {
        $this->calls[] = 'replace ' . $span['name'] . ' ' . $staging;

        return $this->answer ?? $this->inner->replace($span, $staging);
    }
}
