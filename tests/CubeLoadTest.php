<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Batches;
use OWA\Module\Base\Classes\Cube\Builder;
use OWA\Module\Base\Classes\Cube\BuildOutput;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Export;
use OWA\Module\Base\Classes\Cube\MysqlStore;
use OWA\Module\Base\Classes\Cube\Outputs;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Base\Controller\CubeLoadCli;
use OWA\Module\Base\Controller\CubeRebuildCli;

/**
 * One build of each batch, then a load per store.
 *
 * A build leaves a build output: a table in this database for the store that
 * takes it (MySQL), files for a store elsewhere. The scheduled build queues
 * a load (cmd=storage-reporting-load) per store; a build run by hand loads them before it
 * returns. A store never loads an older build over a newer one.
 */
final class CubeLoadTest extends TestCase
{
    use CapturesLog;

    const PROPERTY = 7799200000000001;
    const SITE     = 'storage-reporting-load-fixture';
    const VISITOR  = 8899700000000001;

    private static int $day;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::$day = (int) date('Ymd', strtotime('-2 days'));

        owa_test_remove_property(self::PROPERTY);

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Cube load fixture',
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
            'name'        => 'Cube load fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        \OWA\Core\CoreAPI::forgetRegisteredSites();

        self::seedRaw(self::$day, 1);

        // Created and built once by hand, so each test starts from a cube.
        self::rebuild(['from' => (string) self::$day, 'to' => (string) self::$day]);
    }

    public static function tearDownAfterClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['base.event_raw', 'base.visitor_acquisition'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), $db->prepare(self::SITE)));
        }

        self::forgetJobs();
        owa_test_remove_property(self::PROPERTY);
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this builds a cube.');
        }
    }

    protected function tearDown(): void
    {
        Outputs::dropAll((string) self::PROPERTY);
        self::forgetJobs();
    }

    private static function forgetJobs(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->query(sprintf("DELETE FROM %s WHERE command = 'storage-reporting-load' AND dedupe_key LIKE ?",
            \OWA\Core\CoreAPI::entityFactory('base.job_queue')->getTableName()), ['storage-reporting-load:' . self::PROPERTY . ':%']);
    }

    private static function seedRaw(int $yyyymmdd, int $n): void
    {
        $ts      = strtotime((string) $yyyymmdd . ' 12:00:00') * 1000000 + $n;
        $session = 8899800000000000 + $n;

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

    /** @return string what the command printed */
    private static function rebuild(array $params): string
    {
        $class = new ReflectionClass(CubeRebuildCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $p     = $class->getProperty('params');
        $p->setValue($cli, $params + ['property' => (string) self::PROPERTY]);

        return self::printed(fn () => $cli->action());
    }

    /** @return array{out: string, outcome: array<string, mixed>} */
    private static function load(string $store): array
    {
        $class = new ReflectionClass(CubeLoadCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $p     = $class->getProperty('params');
        $p->setValue($cli, ['property' => (string) self::PROPERTY, 'store' => $store]);

        $out = self::printed(fn () => $cli->action());

        return ['out' => $out, 'outcome' => $cli->getCliOutcome()];
    }

    private static function printed(callable $fn): string
    {
        $was    = \OWA\Core\Controller\Cli::$output_stream;
        $stream = fopen('php://memory', 'w+');
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            $fn();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    private function builtAt(): ?int
    {
        return (new MysqlStore(self::PROPERTY))->builtAt(Batches::covering(self::$day, self::$day)[0]);
    }

    /** @return list<array<string, mixed>> the storage-reporting-load jobs queued for the fixture */
    private function queued(): array
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        return (array) $db->get_results(sprintf("SELECT params FROM %s WHERE command = 'storage-reporting-load' AND dedupe_key LIKE ?",
            \OWA\Core\CoreAPI::entityFactory('base.job_queue')->getTableName()), ['storage-reporting-load:' . self::PROPERTY . ':%']);
    }

    /**
     * THE SCHEDULED BUILD LEAVES THE LOAD TO ITS OWN JOB: the cube is as it
     * was until cmd=storage-reporting-load runs, which takes the build's table in.
     */
    public function testAQueuedLoadPublishesTheBuildAndABuildByHandLoadsBeforeItReturns(): void
    {
        $before = $this->builtAt();

        self::rebuild(['from' => (string) self::$day, 'to' => (string) self::$day, 'queue-loads' => true]);

        $this->assertSame($before, $this->builtAt(), 'built, not loaded');
        $this->assertCount(1, Outputs::tables((string) self::PROPERTY), 'the build waits as its table');
        $this->assertSame([['params' => json_encode(['property' => (string) self::PROPERTY, 'store' => 'mysql'])]], $this->queued());

        $loaded = self::load('mysql');

        $this->assertSame('ok', $loaded['outcome']['outcome'], (string) $loaded['outcome']['message']);
        $this->assertStringContainsString('1 batch loaded', $loaded['out']);
        $this->assertGreaterThan($before, $this->builtAt());
        $this->assertSame([], Outputs::tables((string) self::PROPERTY), 'the table was taken in');

        $again = $this->builtAt();
        $out   = self::rebuild(['from' => (string) self::$day, 'to' => (string) self::$day]);

        $this->assertGreaterThan($again, $this->builtAt(), 'by hand, loaded before it returned');
        $this->assertSame([], Outputs::tables((string) self::PROPERTY), 'nothing left to load');
        $this->assertStringContainsString('1 batch across 1 cube rebuilt.', $out);
    }

    public function testALoadOfAStoreThePropertyIsNotKeptInIsRefused(): void
    {
        $loaded = self::load('nowhere');

        $this->assertSame('failed', $loaded['outcome']['outcome']);
        $this->assertStringContainsString('has no nowhere reporting store', (string) $loaded['outcome']['message']);
    }

    /** A routine build counts a build waiting to be loaded as built: it is not built again meanwhile. */
    public function testABuildWaitingToBeLoadedIsNotBuiltAgain(): void
    {
        self::rebuild(['from' => (string) self::$day, 'to' => (string) self::$day, 'queue-loads' => true]);

        $waiting = Outputs::tables((string) self::PROPERTY)[0];
        $stores  = Cubes::writeStores((string) self::PROPERTY);

        $this->assertSame($waiting->built_at, Builder::forStores(self::PROPERTY, $stores)->builtAt(Batches::covering(self::$day, self::$day)[0]),
            'the build counts what is waiting');
        $this->assertNotSame($waiting->built_at, (new Builder(self::PROPERTY))->builtAt(Batches::covering(self::$day, self::$day)[0]),
            'a store\'s status counts only what it has');
    }

    /** An output older than what the store has is put aside, never loaded over it. */
    public function testAnOlderBuildIsNeverLoadedOverANewerOne(): void
    {
        $store = new MysqlStore(self::PROPERTY);
        $span  = Batches::covering(self::$day, self::$day)[0];
        $old   = new BuildOutput(self::PROPERTY, $span, (int) $this->builtAt() - 1);

        $this->assertTrue($store->createStaging($old->table()));

        $this->assertSame([], Outputs::pendingFor((string) self::PROPERTY, $store, 'mysql'));

        Outputs::pendingFor((string) self::PROPERTY, $store, 'mysql', true);

        $this->assertSame([], Outputs::tables((string) self::PROPERTY), 'a load puts it aside');
    }

    /** Of two outputs of the same days, only the newer is loaded. */
    public function testAnOutputANewerOneHoldsIsPutAside(): void
    {
        $store = new MysqlStore(self::PROPERTY);
        $span  = Batches::covering(self::$day, self::$day)[0];
        $newer = (int) round(microtime(true) * 1000000);
        $a     = new BuildOutput(self::PROPERTY, $span, $newer);
        $b     = new BuildOutput(self::PROPERTY, $span, $newer + 1);

        $this->assertTrue($store->createStaging($a->table()));
        $this->assertTrue($store->createStaging($b->table()));

        $pending = Outputs::pendingFor((string) self::PROPERTY, $store, 'mysql');

        $this->assertSame([$b->table()], array_map(fn ($o) => $o->table(), $pending));
    }

    /**
     * THE FILES: a gzipped JSON line per row, every value a string and a NULL
     * left out, under a directory only its owner reads, with datasets.json
     * saying what is there. Deleted once every store that reads files has.
     */
    public function testAnOutputsFilesAreItsRowsAndGoOnceEveryReaderHasLoadedThem(): void
    {
        $span   = Batches::covering(self::$day, self::$day)[0];
        $output = new BuildOutput(self::PROPERTY, $span, 1234567890123456);
        $db     = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertTrue((new MysqlStore(self::PROPERTY))->createStaging($output->table()));
        $db->query(sprintf('INSERT INTO %s SELECT * FROM %s WHERE yyyymmdd = %d', $output->table(), Cubes::tableFor(self::PROPERTY), self::$day));

        $this->assertTrue(Export::write($output, $output->table()));
        $this->assertSame([$output->key()], array_map(fn ($o) => $o->key(), Export::outputs((string) self::PROPERTY)));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(rtrim($output->dir(), '/'))), -4), 'owner-only');

        $rows = iterator_to_array(Export::rows($output->dir() . Export::CUBE), false);

        $this->assertCount(1, $rows);
        $this->assertSame((string) self::$day, $rows[0]['yyyymmdd'], 'a number, as a string');
        $this->assertSame(['file' => Export::CUBE, 'from' => (int) $span['start'], 'less_than' => (int) $span['less_than']],
            Export::datasets($output)['cube']);

        // No store that reads files is active: nobody is waiting for them.
        Outputs::collect((string) self::PROPERTY);

        $this->assertSame([], Export::outputs((string) self::PROPERTY));
    }

    public function testRetentionDropsTheOutputsBeforeItsCutoff(): void
    {
        $store = new MysqlStore(self::PROPERTY);
        $early = new BuildOutput(self::PROPERTY, ['start' => 20200101, 'less_than' => 20200102], 1);
        $late  = new BuildOutput(self::PROPERTY, ['start' => 20260101, 'less_than' => 20260102], 1);

        $this->assertTrue($store->createStaging($early->table()));
        $this->assertTrue($store->createStaging($late->table()));

        Outputs::dropBefore((string) self::PROPERTY, 20250101);

        $this->assertSame([$late->table()], array_map(fn ($o) => $o->table(), Outputs::tables((string) self::PROPERTY)));
    }

    public function testAnOutputsNameCarriesItsDaysAndItsBuild(): void
    {
        $output = new BuildOutput(self::PROPERTY, ['start' => 20261224, 'less_than' => 20261225], 1798301409753990);
        $back   = BuildOutput::fromKey((string) self::PROPERTY, $output->key());

        $this->assertSame($output->table(), $back->table());
        $this->assertSame(1798301409753990, $back->built_at);
        $this->assertSame('p20261224', $back->span['name']);
        $this->assertLessThanOrEqual(64, strlen((new BuildOutput('9223372036854775807', ['start' => 20261224, 'less_than' => 20270101], 9999999999999999))->table()),
            'a table name MySQL takes, for the longest Property id');
        $this->assertNull(BuildOutput::fromKey('1', '20261225_20261224_abc'), 'backwards');
        $this->assertNull(BuildOutput::fromKey('1', 'not-a-key'));
    }
}
