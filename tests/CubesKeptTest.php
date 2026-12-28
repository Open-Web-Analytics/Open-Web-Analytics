<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\RebuildAfterUpdate;

/**
 * Cubes::kept(): every Property with a cube in MySQL or kept in another store,
 * and what walks it to act on cubes wherever they are kept.
 *
 * Three Properties: one with a MySQL cube, one kept only in "elsewhere", a
 * store a `cube_stores` filter adds, and one with raw rows and no cube.
 */
final class CubesKeptTest extends TestCase
{
    const IN_MYSQL  = 7797000000000001;
    const ELSEWHERE = 7797000000000002;
    const NO_CUBE   = 7797000000000003;
    const SITE      = 'cubes-kept-fixture-';

    public static function setUpBeforeClass(): void
    {
        \OWA\Core\CoreAPI::registerFilter('cube_stores', [CubesKeptTestStores::class, 'types']);
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads owa_property and creates a cube');
        }

        self::dropFixtures();

        foreach ([self::IN_MYSQL, self::ELSEWHERE, self::NO_CUBE] as $id) {
            $this->seedProperty($id);
        }

        $this->assertTrue((bool) Cubes::create(self::IN_MYSQL), 'creating the MySQL cube');

        CubesKeptTestStores::$kept  = [(string) self::ELSEWHERE];
        CubesKeptTestStores::$asked = [];
        Cubes::forgetExistence();
    }

    protected function tearDown(): void
    {
        CubesKeptTestStores::$kept  = [];
        CubesKeptTestStores::$asked = [];

        if (owa_test_db_available()) {
            self::dropFixtures();
        }

        Cubes::forgetExistence();
    }

    public function testKeptListsMysqlCubesAndPropertiesKeptInAnotherStore(): void
    {
        $kept = array_map('strval', array_keys(Cubes::kept()));

        $this->assertContains((string) self::IN_MYSQL, $kept);
        $this->assertContains((string) self::ELSEWHERE, $kept);
        $this->assertNotContains((string) self::NO_CUBE, $kept);
        $this->assertSame(Cubes::tableFor(self::ELSEWHERE), Cubes::kept()[self::ELSEWHERE]);
        $this->assertSame([], CubesKeptTestStores::$asked, 'read from the settings: no store is contacted');

        $mysql = array_map('strval', array_keys(Cubes::existing()));

        $this->assertContains((string) self::IN_MYSQL, $mysql);
        $this->assertNotContains((string) self::ELSEWHERE, $mysql, 'existing() stays MySQL\'s tables');
    }

    public function testWithOnlyMysqlKeptIsExisting(): void
    {
        CubesKeptTestStores::$kept = [];

        $this->assertSame(Cubes::existing(), Cubes::kept());
    }

    public function testAPropertyKeptInAnotherStoreIsNotAwaitingItsFirstBuild(): void
    {
        foreach ([self::ELSEWHERE, self::NO_CUBE] as $i => $id) {
            $this->insertRaw($id, 9150001 + $i);
        }

        $awaiting = Cubes::awaitingFirstBuild();

        $this->assertContains((string) self::NO_CUBE, $awaiting);
        $this->assertNotContains((string) self::ELSEWHERE, $awaiting);
    }

    public function testTheScheduledBuildCoversAPropertyKeptInAnotherStore(): void
    {
        $cli     = self::withoutConstructor(\OWA\Module\Base\Controller\CubeRebuildCli::class);
        $resolve = new ReflectionMethod($cli, 'resolveProperties');
        $today   = (int) date('Ymd');

        $this->assertContains((string) self::ELSEWHERE,
            array_map('strval', $resolve->invoke($cli, ['from' => $today, 'to' => $today])),
            'built like a MySQL cube that has stopped collecting');
    }

    public function testAnUpdateQueuesTheRebuildOfAPropertyKeptInAnotherStore(): void
    {
        $this->insertRaw(self::ELSEWHERE, 9150011);

        RebuildAfterUpdate::queue(['Probe rows are stale']);

        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE dedupe_key = '%s' AND status = 'pending'",
            \OWA\Module\Base\Classes\JobQueue::table(), RebuildAfterUpdate::JOB_KEY . self::ELSEWHERE));

        $this->assertSame(1, (int) ($row['n'] ?? 0));
    }

    public function testALongerRetentionWindowBackfillsAPropertyKeptInAnotherStore(): void
    {
        \OWA\Core\CoreAPI::setScopedSetting('property', (string) self::ELSEWHERE, 'base', 'cube_mysql_active', false);
        Cubes::forgetExistence();

        $first = gmmktime(12, 0, 0, 1, 5, (int) date('Y') - 1);

        $this->insertRaw(self::ELSEWHERE, 9150021, $first);
        CubesKeptTestStores::$first_day = (int) date('Ymd', $first + 86400 * 30);

        $owed = array_values(array_filter(\OWA\Module\Base\Classes\Retention::backfills([(string) self::ELSEWHERE => 0]),
            static fn ($backfill) => $backfill['property_id'] === (string) self::ELSEWHERE));

        $this->assertCount(1, $owed);
        $this->assertSame((int) date('Ymd', $first), $owed[0]['from']);
        $this->assertSame(CubesKeptTestStores::$first_day, $owed[0]['held_from'], 'what its own store holds');
    }

    public function testCustomDimensionApplyReachesAPropertyKeptInAnotherStore(): void
    {
        $cli   = self::withoutConstructor(\OWA\Module\Base\Controller\CustomDimensionApplyCli::class);
        $cubes = (new ReflectionMethod($cli, 'cubesToApply'))->invoke($cli, (string) self::ELSEWHERE);

        $this->assertSame([(string) self::ELSEWHERE], array_map('strval', array_keys($cubes)));
    }

    /** A CLI controller with no params, its constructor skipped as the other cube CLI tests do. */
    private static function withoutConstructor(string $class): object
    {
        $reflection = new ReflectionClass($class);
        $cli        = $reflection->newInstanceWithoutConstructor();

        $reflection->getProperty('params')->setValue($cli, []);

        return $cli;
    }

    private function seedProperty(int $id): void
    {
        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => $id,
            'name'          => 'Cubes kept fixture',
            'domain'        => owa_test_property_domain($id),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ]);
        $this->assertTrue((bool) $property->create(), 'seeding owa_property');

        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id' => $id * 10, 'site_id' => self::SITE . $id, 'property_id' => $id,
            'name' => 'Cubes kept fixture profile', 'domain' => 'example.test',
        ]);
        $this->assertTrue((bool) $site->create(), 'seeding owa_site');
    }

    private function insertRaw(int $property_id, int $id, ?int $seconds = null): void
    {
        $seconds = $seconds ?? time();
        $event   = \OWA\Core\CoreAPI::entityFactory('base.event_raw');

        $event->setProperties([
            'id'         => $id,
            'event_type' => 'page_view',
            'site_id'    => self::SITE . $property_id,
            'visitor_id' => 7797100000000001,
            'session_id' => 8897100000000001,
            'ts'         => $seconds * 1000000 + 123456,
            'yyyymmdd'   => (int) date('Ymd', $seconds),
        ]);

        $this->assertTrue((bool) $event->create(), \OWA\Core\CoreAPI::dbSingleton()->lastQueryError());
    }

    private static function dropFixtures(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ([self::IN_MYSQL, self::ELSEWHERE, self::NO_CUBE] as $id) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), self::SITE . $id));
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), self::SITE . $id));
            $db->query(sprintf('DELETE FROM %s WHERE id = %d',
                \OWA\Core\CoreAPI::entityFactory('base.property')->getTableName(), $id));
            $db->query(sprintf("DELETE FROM %s WHERE dedupe_key = '%s'",
                \OWA\Module\Base\Classes\JobQueue::table(), RebuildAfterUpdate::JOB_KEY . $id));
            \OWA\Core\CoreAPI::clearScopedSetting('property', (string) $id, 'base', 'cube_mysql_active');

            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor($id), $suffix));
            }
        }
    }
}

/** Adds "elsewhere", a store that keeps the Properties listed in $kept. */
final class CubesKeptTestStores
{
    /** @var list<string> */
    public static array $kept = [];

    /** @var list<string> Properties whose store was asked for */
    public static array $asked = [];

    public static ?int $first_day = null;

    public static function types($types)
    {
        if (!self::$kept) {
            return $types;
        }

        $types['elsewhere'] = [
            'label'  => 'Elsewhere',
            'active' => static fn ($id) => in_array((string) $id, self::$kept, true),
            'store'  => static function ($id) {
                self::$asked[] = (string) $id;

                return new CubesKeptTestStore((string) $id);
            },
            'page'   => '',
        ];

        return $types;
    }
}

/** A cube that exists in "elsewhere" and holds days from $first_day. */
final class CubesKeptTestStore extends \OWA\Module\Base\Classes\Cube\UnavailableStore
{
    public function exists()
    {
        return true;
    }

    public function firstDay(array $sites)
    {
        return CubesKeptTestStores::$first_day;
    }
}
