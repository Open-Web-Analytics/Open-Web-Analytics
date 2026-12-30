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
 * store a `cube_stores` filter adds, "probe", which records what the build
 * asked of it and passes everything to the MysqlStore underneath.
 */
final class CubeStoreTest extends TestCase
{
    const PROPERTY = 7793000000000001;
    const SITE     = 'cube-store-fixture';
    const VISITOR  = 8896000000000001;

    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        \OWA\Core\CoreAPI::registerFilter('cube_stores', [CubeStoreTestPicker::class, 'types']);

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
        CubeStoreTestPicker::reset();

        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
    }

    protected function setUp(): void
    {
        CubeStoreTestPicker::reset();
        Cubes::forgetExistence();
        Cubes::forgetRefusals();

        if ($this->needsDatabase() && !owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this reads a cube.');
        }

        if (owa_test_db_available()) {
            $db = \OWA\Core\CoreAPI::dbSingleton();
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), self::SITE));
            $db->query(sprintf('DELETE FROM %s', Cubes::tableFor(self::PROPERTY)));
            \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);
        }
    }

    protected function tearDown(): void
    {
        CubeStoreTestPicker::reset();
    }

    public function testAReportReadsTheCubeOnItsStoresConnection(): void
    {
        $day = self::day(3);

        self::seedRaw($day);
        $this->assertTrue($this->rebuild($day)['ok']);

        $reader    = \OWA\Core\CoreAPI::dbFactory();
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        $recording->reader = $reader;
        CubeStoreTestPicker::use($recording);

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
        CubeStoreTestPicker::use($recording);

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
        CubeStoreTestPicker::use($recording);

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
        CubeStoreTestPicker::use($recording);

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
            'testAPropertyKeptInSeveralStoresReadsFromItsDefault',
            'testReportsAreReadFromAnotherStoreWhenTheDefaultIsNotActive',
            'testAPropertyKeptNowhereHasNoCube',
            'testAStoreThatCannotBeReachedIsNotWritten',
            'testAModuleCannotReplaceMysql',
            'testWhatAStoreChoiceRefuses',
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

        CubeStoreTestPicker::use($recording);

        $this->assertSame($recording, Cubes::store(self::PROPERTY));
        $this->assertSame([(string) self::PROPERTY], CubeStoreTestPicker::$asked_for);
    }

    public function testOnlyAPropertyIdIsHandedToAStore(): void
    {
        CubeStoreTestPicker::use(new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY)));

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
        CubeStoreTestPicker::use($other);

        $store = Cubes::store(self::PROPERTY);

        $this->assertInstanceOf(MysqlStore::class, $store);
        $this->assertSame((string) self::PROPERTY, $store->propertyId());
    }

    public function testAFilterReturningSomethingElseLeavesTheCubeInMysql(): void
    {
        CubeStoreTestPicker::use('not a store');

        $this->assertInstanceOf(MysqlStore::class, Cubes::store(self::PROPERTY));
    }

    /**
     * @covers-setting base.cube_default_store
     * @covers-setting base.cube_mysql_active
     */
    public function testAPropertyKeptInSeveralStoresReadsFromItsDefault(): void
    {
        $probe = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        CubeStoreTestPicker::use($probe, 'mysql');

        $this->assertSame(['mysql', 'probe'], Cubes::activeStores(self::PROPERTY));
        $this->assertInstanceOf(MysqlStore::class, Cubes::store(self::PROPERTY));
        $this->assertSame(['mysql', 'probe'], array_keys(Cubes::writeStores(self::PROPERTY)));

        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', 'probe');

        $this->assertSame($probe, Cubes::store(self::PROPERTY));
        $this->assertSame(['probe', 'mysql'], array_keys(Cubes::writeStores(self::PROPERTY)), 'the default is built first');

        \OWA\Core\CoreAPI::setSetting('base', 'cube_mysql_active', false);

        $this->assertSame(['probe'], Cubes::activeStores(self::PROPERTY));
        $this->assertSame(['probe'], array_keys(Cubes::writeStores(self::PROPERTY)));
    }

    public function testReportsAreReadFromAnotherStoreWhenTheDefaultIsNotActive(): void
    {
        $probe = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        CubeStoreTestPicker::use($probe);
        CubeStoreTestPicker::$active = false;

        $this->assertInstanceOf(MysqlStore::class, Cubes::store(self::PROPERTY));
        $this->assertSame(['mysql'], array_keys(Cubes::writeStores(self::PROPERTY)));

        CubeStoreTestPicker::$active = true;
        \OWA\Core\CoreAPI::setSetting('base', 'cube_mysql_active', false);
        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', 'mysql');

        $this->assertSame($probe, Cubes::store(self::PROPERTY), 'the only store it is kept in');
    }

    public function testAPropertyKeptNowhereHasNoCube(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'cube_mysql_active', false);

        $store = Cubes::store(self::PROPERTY);

        $this->assertInstanceOf(\OWA\Module\Base\Classes\Cube\UnavailableStore::class, $store);
        $this->assertFalse($store->exists());
        $this->assertFalse(Cubes::exists(self::PROPERTY), 'its reports say they are not ready');
        $this->assertSame([], Cubes::writeStores(self::PROPERTY));
        $this->assertNotSame(Store::REPLACED, $store->load(new \OWA\Module\Base\Classes\Cube\BuildOutput(self::PROPERTY,
            ['start' => '20260101', 'less_than' => '20260102'], 1)));
    }

    public function testAStoreThatCannotBeReachedIsNotWritten(): void
    {
        CubeStoreTestPicker::use(null, 'mysql');
        CubeStoreTestPicker::$active = true;

        $this->assertSame(['mysql', 'probe'], Cubes::activeStores(self::PROPERTY));
        $this->assertSame(['mysql'], array_keys(Cubes::writeStores(self::PROPERTY)));
        $this->assertSame([], array_diff(array_keys(Cubes::reachableStores(self::PROPERTY)), ['mysql']));
    }

    public function testAModuleCannotReplaceMysql(): void
    {
        \OWA\Core\CoreAPI::registerFilter('cube_stores', [CubeStoreTestHijack::class, 'types']);

        try {
            CubeStoreTestHijack::$on = true;

            $types = Cubes::storeTypes();

            $this->assertSame('MySQL', $types['mysql']['label']);
            $this->assertArrayNotHasKey('Bad Name', $types);
            $this->assertInstanceOf(MysqlStore::class, Cubes::storeNamed('mysql', self::PROPERTY));
        } finally {
            CubeStoreTestHijack::$on = false;
        }
    }

    public function testWhatAStoreChoiceRefuses(): void
    {
        $choice = \OWA\Module\Base\Classes\Cube\StoreChoice::class;

        $this->assertSame('', $choice::problem(['mysql'], 'mysql'));
        $this->assertSame('', $choice::problem(['mysql', 'redshift'], 'redshift'));
        $this->assertSame('A Property needs at least one reporting store.', $choice::problem([], 'mysql'));
        $this->assertSame('Reports can only be read from one of the Property\'s reporting stores.', $choice::problem(['mysql'], 'redshift'));
        $this->assertSame('Reports can only be read from one of the Property\'s reporting stores.', $choice::problem(['mysql'], ''));
    }

    /**
     * A PROPERTY KEPT IN TWO STORES IS BUILT IN BOTH, under one lock, and
     * each store's last build is recorded on its own.
     *
     * @covers-setting base.cube_last_build
     */
    public function testABuildWritesEveryStoreThePropertyIsKeptIn(): void
    {
        $day   = self::day(3);
        $probe = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        // A store elsewhere, holding nothing yet: it reads the build's files, and loads by answering.
        $probe->takes  = false;
        $probe->files  = true;
        $probe->answer = Store::REPLACED;
        $probe->built  = null;

        CubeStoreTestPicker::use($probe, 'mysql');

        self::seedRaw($day);

        $out  = $this->runRebuild(['from' => (string) $day, 'to' => (string) $day]);
        $span = $this->spanFor(new MysqlStore(self::PROPERTY), $day);

        $this->assertCount(1, preg_grep('/^load ' . $span['name'] . ' owa_co_/', $probe->calls), 'the build is loaded into the other store');
        $this->assertSame([$day => 1], (new MysqlStore(self::PROPERTY))->countsByDay($day, $day), 'and into MySQL');
        $this->assertStringContainsString(Cubes::tableFor(self::PROPERTY) . ' in Probe: 1 batch loaded.', $out, 'the second store is named');
        $this->assertStringContainsString('1 batch across 1 cube rebuilt.', $out, 'built once, for both');
        $this->assertSame([], \OWA\Module\Base\Classes\Cube\Export::outputs((string) self::PROPERTY), 'its files, loaded everywhere, are gone');
        $this->assertSame([], \OWA\Module\Base\Classes\Cube\Outputs::tables((string) self::PROPERTY), 'and its table, which MySQL took');

        $last = \OWA\Core\CoreAPI::getScopedSettingRow('property', (string) self::PROPERTY, 'base', Builder::LAST_BUILD_SETTING);

        $this->assertSame($span['name'], $last['stores']['mysql']['partition'], 'MySQL\'s record');
        $this->assertSame($span['name'], $last['stores']['probe']['partition'], 'the other store\'s');

        \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', Builder::LAST_BUILD_SETTING);
    }

    /** A store the Property is no longer kept in still has its retention window applied. */
    public function testThePrunePrunesAStoreThePropertyIsNoLongerKeptIn(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;
        $store->pruned = 1;

        CubeStoreTestPicker::use($store, 'mysql');
        CubeStoreTestPicker::$active = false;

        $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], false);

        $this->assertSame(['pruneBefore ' . \OWA\Module\Base\Classes\Retention::cutoff(3)], $store->calls);
    }

    /** Each store a Property is kept in says whether its cube is up to date, and the newest day it holds a build of. */
    public function testEachStoreSaysWhetherItIsUpToDate(): void
    {
        $day = self::day(3);

        self::seedRaw($day);
        $this->assertTrue($this->rebuild($day)['ok']);

        $missing = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $missing->exists = false;

        CubeStoreTestPicker::use($missing, 'mysql');

        $states = array_column(\OWA\Module\Base\Classes\Cube\Status::stores((string) self::PROPERTY), null, 'name');

        $this->assertSame(['mysql', 'probe'], array_keys($states));
        $this->assertSame('current', $states['mysql']['state']);
        $this->assertTrue($states['mysql']['default']);
        $this->assertSame($day, $states['mysql']['built_through']);
        $this->assertSame('Up to date. Built through ' . \OWA\Module\Base\Classes\Cube\Status::day($day) . '.', $states['mysql']['detail']);
        $this->assertSame(['missing', 'yellow'], [$states['probe']['state'], $states['probe']['level']]);

        $summary = \OWA\Module\Base\Classes\Cube\Status::summary((string) self::PROPERTY);
        $checks  = array_column($summary['checks'], null, 'key');

        $this->assertSame('Probe', $checks['store_probe']['label'], 'the other store is one of the cube\'s checks');
        $this->assertArrayNotHasKey('store_mysql', $checks, 'the default store has its own checks');
        // Red, not yellow, when the scheduler is down, as it is where nothing runs cron.
        $this->assertContains($checks['store_probe']['level'], ['yellow', 'red']);
        $this->assertNotSame('green', $summary['level'], 'it counts towards the cube\'s level');
    }

    public function testAStoreThatCannotBeReachedIsRedWhenReportsShouldBeReadFromIt(): void
    {
        CubeStoreTestPicker::use(null, 'mysql');
        CubeStoreTestPicker::$active = true;

        $states = array_column(\OWA\Module\Base\Classes\Cube\Status::stores((string) self::PROPERTY), null, 'name');
        $this->assertSame(['unreachable', 'yellow'], [$states['probe']['state'], $states['probe']['level']]);

        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', 'probe');

        $states = array_column(\OWA\Module\Base\Classes\Cube\Status::stores((string) self::PROPERTY), null, 'name');
        $this->assertSame(['unreachable', 'red'], [$states['probe']['state'], $states['probe']['level']]);
        $this->assertStringContainsString('reports are read from another store', $states['probe']['detail']);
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

        // An empty build output, loaded, empties the span, and is dropped: it now holds the span's old rows.
        $output = new \OWA\Module\Base\Classes\Cube\BuildOutput(self::PROPERTY, $span, 1);
        $db     = \OWA\Core\CoreAPI::dbSingleton();

        $db->query('DROP TABLE IF EXISTS ' . $output->table());

        try {
            $this->assertTrue($store->createStaging($output->table()));
            $this->assertSame(Store::REPLACED, $store->load($output));
            $this->assertSame([], $store->countsByDay($day, $day));
            $this->assertNull($store->builtAt($span));
            $this->assertFalse($db->tableExists($output->table()));
        } finally {
            $db->query('DROP TABLE IF EXISTS ' . $output->table());
        }
    }

    public function testAFailedLoadNamesWhatFailed(): void
    {
        $store = new MysqlStore(self::PROPERTY);

        // An output whose table is not there.
        $this->assertSame('EXCHANGE PARTITION failed',
            $store->load(new \OWA\Module\Base\Classes\Cube\BuildOutput(self::PROPERTY, $this->spanFor($store, self::day(3)), 1)));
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
     * staging, keeps the finished table as a build output, and the store
     * loads it (load()). The working tables stay named after the Property, in
     * the database the build runs on.
     */
    public function testABuildStagesAndReplacesThroughThePropertysStore(): void
    {
        $day       = self::day(4);
        $recording = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));

        CubeStoreTestPicker::use($recording);

        self::seedRaw($day);

        $result  = $this->rebuild($day);
        $staging = Cubes::tableFor(self::PROPERTY) . '_rebuild';

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertContains('createStaging ' . $staging, $recording->calls);
        $this->assertCount(1, preg_grep('/^load ' . $this->spanFor($recording, $day)['name'] . ' owa_co_' . self::PROPERTY . '_/', $recording->calls));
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

        CubeStoreTestPicker::use($busy);

        $result = $this->rebuild($day);

        $this->assertFalse($result['ok']);
        $this->assertStringEndsWith('the cube was in use; the next load swaps it', $result['error']);
        $this->assertCount(1, \OWA\Module\Base\Classes\Cube\Outputs::tables((string) self::PROPERTY), 'the build waits for the next load');
        $this->assertSame([$day => 1], $mysql->countsByDay($day, $day));
        $this->assertSame($before, $mysql->builtAt($this->spanFor($mysql, $day)));
        $this->assertFalse(\OWA\Core\CoreAPI::dbSingleton()->tableExists(Cubes::tableFor(self::PROPERTY) . '_rebuild'),
            'the staging table is dropped');
    }

    /** The daily prune gives a cube its retention window through each store it is in. */
    public function testThePruneAppliesACubesWindowThroughEachStore(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;
        $store->pruned = 42;

        CubeStoreTestPicker::use($store);

        $cutoff = \OWA\Module\Base\Classes\Retention::cutoff(3);
        $out    = $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], false);

        $this->assertSame(['pruneBefore ' . $cutoff], $store->calls);
        $this->assertStringContainsString(sprintf('%s in Probe: deleted 42 rows before %d.', Cubes::tableFor(self::PROPERTY), $cutoff), $out);
    }

    public function testADryRunSaysWhatItWouldDelete(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;

        CubeStoreTestPicker::use($store);

        $out = $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], true);

        $this->assertSame([], $store->calls);
        $this->assertStringContainsString(sprintf('%s in Probe: would delete every day before %d.', Cubes::tableFor(self::PROPERTY),
            \OWA\Module\Base\Classes\Retention::cutoff(3)), $out);
    }

    public function testACubeKeptWholeOrInMysqlIsNotPrunedThere(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;

        CubeStoreTestPicker::use($store);

        $this->prune(['cube' => 0, 'property' => (string) self::PROPERTY], false);
        $this->assertSame([], $store->calls, 'no window: everything is kept');

        CubeStoreTestPicker::reset();

        $this->assertSame(0, (new MysqlStore(self::PROPERTY))->pruneBefore(20200101), 'no partition holds only days before 2020');
        $this->assertStringContainsString(sprintf('%s: nothing before %d.', Cubes::tableFor(self::PROPERTY), \OWA\Module\Base\Classes\Retention::cutoff(3)),
            $this->prune(['cube' => 3, 'property' => (string) self::PROPERTY], false), 'a MySQL cube is pruned as every store is');
    }

    /**
     * cmd=storage-reporting-optimize asks every store the Property's cube is
     * in to keep it in shape: MySQL keeps its partitions, and another store
     * does its own. store= narrows it to one.
     */
    public function testOptimizeReachesEveryStoreTheCubeIsIn(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;

        CubeStoreTestPicker::use($store);

        $out = $this->runOptimize(['dry-run' => true]);

        $this->assertContains('optimize', $store->calls, 'the other store');
        $this->assertStringContainsString(Cubes::tableFor(self::PROPERTY) . ':', $out, 'and MySQL, whose partitions it keeps');
        $this->assertStringContainsString('checked; nothing was changed', $out);

        $store->calls = [];
        $this->runOptimize(['dry-run' => true, 'store' => 'mysql']);

        $this->assertSame([], $store->calls, 'store=mysql leaves the other alone');
    }

    /** A what-if needs --dry-run, and is one way to give a cutoff, not two. */
    public function testThePruneRefusesAWhatIfRunForRealOrBesideACutoff(): void
    {
        foreach ([['cube-months' => 6], ['cube-months' => 6, 'older-than' => '20250101', 'dry-run' => true]] as $params) {
            $class = new ReflectionClass(\OWA\Module\Base\Controller\StorageReportingPruneCli::class);
            $cli   = $class->newInstanceWithoutConstructor();
            $class->getProperty('params')->setValue($cli, $params + ['property' => (string) self::PROPERTY]);

            $cli->action();

            $this->assertSame('failed', $cli->getCliOutcome()['outcome'], json_encode($params));
            \OWA\Core\Controller\Cli::$exit_code = 0;
        }
    }

    /** cmd=storage-reporting-prune older-than= deletes the days before its cutoff from a cube in another store. */
    public function testAOneOffPruneReachesACubeInAnotherStore(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;
        $store->pruned = 7;

        CubeStoreTestPicker::use($store, 'mysql');

        $out = $this->drop([], 20250101);

        $this->assertSame(['pruneBefore 20250101'], $store->calls);
        $this->assertStringContainsString(Cubes::tableFor(self::PROPERTY) . ' in Probe: deleted 7 rows before 20250101.', $out);

        $store->calls = [];
        $out = $this->drop([], 29990101);

        $this->assertSame(['pruneBefore ' . date('Ymd')], $store->calls, 'today is kept');
    }

    public function testAOneOffPruneNeedsForceToEmptyACube(): void
    {
        $store = new CubeStoreTestRecorder(new MysqlStore(self::PROPERTY));
        $store->exists = true;
        $store->first  = 20240101;

        CubeStoreTestPicker::use($store, 'mysql');

        $out = $this->drop([], 20250101);

        $this->assertSame([], $store->calls);
        $this->assertStringContainsString(Cubes::tableFor(self::PROPERTY) . ' in Probe: 20250101 would delete every day it holds. '
            . 'If that is intended, re-run with --force.', $out);

        $this->drop(['force' => true], 20250101);
        $this->assertSame(['pruneBefore 20250101'], $store->calls);
    }

    /**
     * cmd=storage-reporting-prune older-than=$cutoff for the fixture
     * Property, and what it wrote.
     *
     * @param array<string, mixed> $params
     */
    private function drop(array $params, int $cutoff): string
    {
        return $this->runPrune(['older-than' => (string) $cutoff] + $params);
    }

    /**
     * cmd=storage-reporting-prune for the fixture Property with a window of
     * $whatif['cube'] months: the what-if on a dry run, the Property's
     * setting otherwise. What it wrote about the fixture's cube.
     *
     * @param array<string, int|string> $whatif
     */
    private function prune(array $whatif, bool $dry_run): string
    {
        if ($dry_run) {
            $out = $this->runPrune(['cube-months' => (int) $whatif['cube'], 'dry-run' => true]);
        } else {
            \OWA\Core\CoreAPI::setScopedSetting('property', (string) self::PROPERTY, 'base', 'cube_retention_months', (int) $whatif['cube']);

            try {
                $out = $this->runPrune([]);
            } finally {
                \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', 'cube_retention_months');
            }
        }

        $lines = array_filter(explode("\n", $out), fn ($line) => str_contains($line, Cubes::tableFor(self::PROPERTY)));

        return implode("\n", $lines);
    }

    /** cmd=storage-reporting-optimize for the fixture Property, and what it wrote. */
    private function runOptimize(array $params): string
    {
        $class = new ReflectionClass(\OWA\Module\Base\Controller\StorageReportingOptimizeCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $class->getProperty('params')->setValue($cli, $params + ['property' => (string) self::PROPERTY, 'months-ahead' => \OWA\Core\Db::PARTITION_MONTHS_AHEAD]);

        $stream = fopen('php://memory', 'w+');
        $was    = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            $cli->action();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** cmd=storage-reporting-prune for the fixture Property, and what it wrote; any rebuild it queued is forgotten. */
    private function runPrune(array $params): string
    {
        $class = new ReflectionClass(\OWA\Module\Base\Controller\StorageReportingPruneCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $class->getProperty('params')->setValue($cli, $params + ['property' => (string) self::PROPERTY]);

        $stream = fopen('php://memory', 'w+');
        $was    = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            $cli->action();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
            \OWA\Core\CoreAPI::dbSingleton()->query(sprintf("DELETE FROM %s WHERE dedupe_key = ?",
                \OWA\Core\CoreAPI::entityFactory('base.job_queue')->getTableName()), ['cube-backfill:' . self::PROPERTY]);
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** cmd=storage-reporting-build for the fixture Property, and what it wrote. */
    private function runRebuild(array $params): string
    {
        $class = new ReflectionClass(\OWA\Module\Base\Controller\CubeRebuildCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $class->getProperty('params')->setValue($cli, $params + ['property' => (string) self::PROPERTY]);

        $stream = fopen('php://memory', 'w+');
        $was    = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            $cli->action();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** @return array{ok: bool, error: string} */
    private function rebuild(int $day): array
    {
        $builder = new Builder(self::PROPERTY);

        return $builder->rebuild($builder->batches($day, $day)[0]);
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

/**
 * The `cube_stores` listener these tests attach: a store named probe, there
 * and active while use() has given it a store, and the Property's default.
 */
final class CubeStoreTestPicker
{
    /** @var mixed what the probe store's factory returns */
    public static $store = null;

    /** @var bool|null whether probe is active; null: while a store is set */
    public static ?bool $active = null;

    /** @var list<string> */
    public static array $asked_for = [];

    public static function use($store, string $default = 'probe'): void
    {
        self::$store = $store;
        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', $default);
    }

    public static function reset(): void
    {
        self::$store     = null;
        self::$active    = null;
        self::$asked_for = [];
        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', 'mysql');
        \OWA\Core\CoreAPI::setSetting('base', 'cube_mysql_active', true);
    }

    public static function types($types)
    {
        // Only while a test uses it, since the filter stays for the rest of the run.
        if (self::$store === null && self::$active === null) {
            return $types;
        }

        $types['probe'] = [
            'label'  => 'Probe',
            'active' => fn ($id) => self::$active ?? self::$store !== null,
            'store'  => [self::class, 'make'],
            'page'   => '',
        ];

        return $types;
    }

    public static function make($property_id)
    {
        if (self::$store === null) {
            return null;
        }

        self::$asked_for[] = $property_id;

        return self::$store;
    }
}

/** A store that records each call and passes it to another, or answers load() itself. */
final class CubeStoreTestRecorder implements Store
{
    /** @var list<string> */
    public array $calls = [];

    /** @var string|null what load() returns without loading; null passes it on */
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
    /** @var int|null|false what builtAt() answers; false passes it on */
    public $built = false;

    public function builtAt(array $span) { return $this->built !== false ? $this->built : $this->inner->builtAt($span); }
    public function holdsDaysBefore(array $span, $day) { return $this->inner->holdsDaysBefore($span, $day); }
    /** @var int|null what firstDay() answers; null passes it on */
    public ?int $first = null;

    public function firstDay(array $sites) { return $this->first ?? $this->inner->firstDay($sites); }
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

    /** @var bool|null what takesTable() answers; null passes it on */
    public ?bool $takes = null;

    /** @var bool|null what wantsFile() answers; null passes it on */
    public ?bool $files = null;

    public function takesTable() { return $this->takes ?? $this->inner->takesTable(); }
    public function wantsFile() { return $this->files ?? $this->inner->wantsFile(); }

    public function load(\OWA\Module\Base\Classes\Cube\BuildOutput $output)
    {
        $this->calls[] = 'load ' . $output->span['name'] . ' ' . $output->table();

        return $this->answer ?? $this->inner->load($output);
    }

    public function optimize(array $options, callable $report)
    {
        $this->calls[] = 'optimize';

        return $this->inner->optimize($options, $report);
    }

    public function finish()
    {
        $this->calls[] = 'finish';

        return $this->inner->finish();
    }
}

/** A `cube_stores` listener that tries to replace MySQL and to add a store under a name no store may have. */
final class CubeStoreTestHijack
{
    public static bool $on = false;

    public static function types($types)
    {
        if (!self::$on) {
            return $types;
        }

        $types['mysql']    = ['label' => 'Hijacked', 'active' => fn () => true, 'store' => fn () => null, 'page' => ''];
        $types['Bad Name'] = ['label' => 'Bad', 'active' => fn () => true, 'store' => fn () => null, 'page' => ''];

        return $types;
    }
}
