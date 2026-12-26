<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Builder;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Controller\CubeRebuildCli;

/**
 * A routine build catches up on partitions an outage, or a failed run, left
 * behind -- with nothing recording how far a build got.
 *
 * A routine run covers yesterday and today. Builder::catchUpFrom() walks back
 * from yesterday: a partition last built before its period ended (unsettled),
 * or empty in the cube while raw has rows, is rebuilt; the first settled one
 * ends the walk. That is sound because a build goes oldest first and stops at
 * its first failure, so what a run leaves built is contiguous.
 *
 * A build stamps built_at with the current time, so "built during an outage"
 * is made by building a partition and then setting its built_at back.
 */
final class CubeCatchUpTest extends TestCase
{
    const PROPERTY = 7781000000000001;
    const SITE     = 'cube-catch-up-fixture';
    const VISITOR  = 8892000000000001;

    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Cube catch-up fixture',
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
            'name'        => 'Cube catch-up fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        // A day partition for every day these tests use, on any date.
        owa_test_daily_partitions(Cubes::tableFor(self::PROPERTY), self::day(20));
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

        $db = \OWA\Core\CoreAPI::dbSingleton();

        // Every test starts from an empty cube and no raw rows of ours.
        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), self::SITE));
        $db->query(sprintf('DELETE FROM %s', Cubes::tableFor(self::PROPERTY)));
        \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['base.event_raw', 'base.visitor_acquisition', 'base.site'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), self::SITE));
        }

        owa_test_remove_property(self::PROPERTY);

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }
    }

    private static function day(int $ago): int
    {
        return (int) date('Ymd', strtotime("-$ago days"));
    }

    private static function seedRaw(int $yyyymmdd): void
    {
        $n       = ++self::$seq;
        $ts      = strtotime((string) $yyyymmdd . ' 12:00:00') * 1000000 + $n;
        $session = 8893000000000000 + $n;

        $entity = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $entity->setProperties([
            'id'            => \OWA\Module\Base\Classes\V2Event::id(
                                   self::SITE, self::VISITOR, $session, $ts, 'page_view'),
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

    /** The cube partition holding a day. */
    private function spanFor(int $yyyymmdd): array
    {
        $spans = (new Builder(self::PROPERTY))->batches($yyyymmdd, $yyyymmdd);

        $this->assertCount(1, $spans, "one partition holds $yyyymmdd");

        return $spans[0];
    }

    /** Build exactly one day, as an operator naming a range would. */
    private function buildDay(int $yyyymmdd): CubeRebuildCli
    {
        return $this->runBuild(['property' => (string) self::PROPERTY,
                           'from' => (string) $yyyymmdd, 'to' => (string) $yyyymmdd]);
    }

    /** A routine run: no dates, as the scheduler runs it. */
    private function routine(): CubeRebuildCli
    {
        return $this->runBuild(['property' => (string) self::PROPERTY]);
    }

    private function runBuild(array $params): CubeRebuildCli
    {
        $class = new ReflectionClass(CubeRebuildCli::class);
        $cli   = $class->newInstanceWithoutConstructor();

        $p = $class->getProperty('params');
        $p->setValue($cli, $params);

        $cli->action();

        return $cli;
    }

    /** Pretend a partition was last built at a given moment. */
    private function setBuiltAt(array $span, int $usec): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(
            'UPDATE %s SET built_at = %d WHERE yyyymmdd >= %d AND yyyymmdd < %d',
            Cubes::tableFor(self::PROPERTY), $usec, (int) $span['start'], (int) $span['less_than']));
    }

    private function cubeRowsOn(int $yyyymmdd): int
    {
        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT COUNT(*) AS n FROM %s WHERE yyyymmdd = %d',
            Cubes::tableFor(self::PROPERTY), $yyyymmdd));

        return (int) ($row['n'] ?? 0);
    }

    /**
     * The day is outside the routine window, or the window would build it
     * anyway and the test would prove nothing. Day partitions make it so on
     * any date; this fails if the fixture stops providing them.
     */
    private function requireOutsideTheWindow(int $yyyymmdd): void
    {
        $this->assertLessThanOrEqual(self::day(1), (int) $this->spanFor($yyyymmdd)['less_than'],
            "$yyyymmdd shares a partition with yesterday");
    }

    public function testAPartitionIsSettledOnlyOnceBuiltAfterItsPeriodAndItsSessionsEnded(): void
    {
        $span    = ['name' => 'p', 'start' => '20260901', 'less_than' => '20260902'];
        $ended   = strtotime('20260902') * 1000000;
        $session = ((int) \OWA\Core\CoreAPI::getSetting('base', 'session_length') ?: 1800) * 1000000;
        $builder = new Builder(self::PROPERTY);

        $this->assertFalse($builder->isSettled($span, null), 'never built');
        $this->assertFalse($builder->isSettled($span, $ended - 1), 'built while the day was open');
        $this->assertFalse($builder->isSettled($span, $ended + $session - 1),
            'built after midnight, while its last sessions could still be open');
        $this->assertTrue($builder->isSettled($span, $ended + $session));
    }

    /**
     * THE OUTAGE. Day A was last built during A itself, then nothing ran;
     * day B collected in the meantime and was never built. A routine run
     * starts at A and B reaches the cube.
     */
    public function testARoutineRunCatchesUpAfterAnOutage(): void
    {
        $a = self::day(6);
        $b = self::day(4);

        $this->requireOutsideTheWindow($b);

        self::seedRaw($a);
        $this->buildDay($a);
        $this->setBuiltAt($this->spanFor($a), strtotime("$a 15:00:00") * 1000000);

        self::seedRaw($b);

        $this->assertSame(0, $this->cubeRowsOn($b), 'B has not been built');

        $this->routine();

        $this->assertSame(1, $this->cubeRowsOn($b), 'the catch-up reached B');
        $this->assertTrue((new Builder(self::PROPERTY))->isSettled(
            $this->spanFor($a), (new Builder(self::PROPERTY))->builtAt($this->spanFor($a))),
            'A was rebuilt, and is now settled');
    }

    /**
     * A SETTLED PARTITION ENDS THE WALK. A late row arriving on a settled day
     * is left alone by a routine run -- that is the lateness policy, not this
     * catch-up -- and an operator's from= picks it up.
     */
    public function testASettledPartitionIsNotRebuiltByARoutineRun(): void
    {
        $a = self::day(6);

        $this->requireOutsideTheWindow($a);

        self::seedRaw($a);
        $this->buildDay($a);

        $this->assertTrue((new Builder(self::PROPERTY))->isSettled(
            $this->spanFor($a), (new Builder(self::PROPERTY))->builtAt($this->spanFor($a))),
            'built today, after A ended');

        self::seedRaw($a);
        $this->routine();

        $this->assertSame(1, $this->cubeRowsOn($a), 'the routine run did not reach back');
        $this->assertNull((new Builder(self::PROPERTY))->catchUpFrom(self::day(1)));
    }

    /**
     * The walk ENDS at the first settled partition, even with an unsettled one
     * older than it: a run only leaves a contiguous stretch built, so anything
     * behind a settled partition is not this catch-up's to find.
     */
    public function testTheWalkEndsAtTheFirstSettledPartition(): void
    {
        $old = self::day(8);
        $a   = self::day(6);

        $this->requireOutsideTheWindow($a);

        $this->assertNotSame($this->spanFor($old)['name'], $this->spanFor($a)['name'],
            'both days share one partition');

        self::seedRaw($old);
        self::seedRaw($a);
        $this->runBuild(['property' => (string) self::PROPERTY,
                         'from' => (string) $old, 'to' => (string) $a]);
        $this->setBuiltAt($this->spanFor($old), strtotime("$old 15:00:00") * 1000000);

        $this->assertNull((new Builder(self::PROPERTY))->catchUpFrom(self::day(1)),
            'A is settled, so the walk stops there');
    }

    /**
     * A QUIET EVENING. Day A's last beacon came at 23:00 and A was built a
     * session length later, before midnight: current, so a routine run would
     * skip it, and never settled. A routine run rebuilds it once, since a
     * build now settles it, and the walk then has nothing to find.
     */
    public function testACurrentButUnsettledPartitionIsBuiltOnceItCanSettle(): void
    {
        $a = self::day(6);

        $this->requireOutsideTheWindow($a);

        self::seedRaw($a);
        $this->buildDay($a);

        $session = ((int) \OWA\Core\CoreAPI::getSetting('base', 'session_length') ?: 1800) * 1000000;
        $arrived = strtotime("$a 23:00:00") * 1000000;
        $built   = $arrived + $session;

        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf("UPDATE %s SET created_at = %d WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), $arrived, self::SITE));
        $this->setBuiltAt($this->spanFor($a), $built);

        $builder = new Builder(self::PROPERTY);

        $this->assertTrue($builder->isCurrent($this->spanFor($a)), 'nothing arrived after the build');
        $this->assertSame((int) $this->spanFor($a)['start'], $builder->catchUpFrom(self::day(1)),
            'not settled, so the cube reads as behind from A');

        $this->routine();

        $this->assertNotSame($built, $builder->builtAt($this->spanFor($a)), 'the routine run rebuilt A');
        $this->assertNull($builder->catchUpFrom(self::day(1)), 'and the cube is no longer behind');
        $this->assertSame(1, $this->cubeRowsOn($a));
    }

    /**
     * A day is current only while the sessions it holds have not gone on
     * into the next day since it was built.
     *
     * The build reads a day ahead (Builder::LOOKAHEAD_DAYS), so a session
     * continuing past midnight changes the earlier day's rows -- its exit, its
     * next page -- and has to rebuild it. Only those sessions: the next day's
     * other traffic changes nothing there.
     */
    public function testAContinuationIntoTheNextDayMakesADayStale(): void
    {
        $day  = self::day(6);
        $next = self::day(5);

        $session = 8893000000099001;
        $t1 = strtotime(date('Y-m-d', strtotime('-6 days')) . ' 23:50:00') * 1000000;

        $this->seedRow($day, $session, $t1);
        $this->buildDay($day);

        $span   = $this->spanFor($day);
        $before = (int) round(microtime(true) * 1000000) - 3 * 3600 * 1000000;

        // Its rows arrived three hours ago, and it was built an hour after.
        $this->setCreatedAt($day, $before);
        $this->setBuiltAt($span, $before + 3600 * 1000000);

        $builder = new Builder(self::PROPERTY);

        $this->assertTrue($builder->isCurrent($span), 'built after its rows and their sessions closed');

        // Another session the next day, arriving after the build.
        $this->seedRow($next, 8893000000099002, $t1 + 3600 * 1000000);
        $this->setCreatedAt($next, $before + 2 * 3600 * 1000000);

        $this->assertTrue($builder->isCurrent($span), 'the next day\'s other sessions do not touch this day');

        // The same session, continuing after midnight.
        $this->seedRow($next, $session, $t1 + 20 * 60 * 1000000);
        $this->setCreatedAt($next, $before + 2 * 3600 * 1000000);

        $this->assertFalse($builder->isCurrent($span), 'its session went on after it was built');
    }

    /** One page view, in a session of the caller's choosing. */
    private function seedRow(int $yyyymmdd, int $session, int $ts): void
    {
        $entity = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $entity->setProperties([
            'id'            => \OWA\Module\Base\Classes\V2Event::id(
                                   self::SITE, self::VISITOR, $session, $ts, 'page_view'),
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

        $this->assertTrue($entity->create(), 'seeding owa_event_raw');
    }

    /** Pretend a day's raw rows reached raw at a given moment. */
    private function setCreatedAt(int $yyyymmdd, int $usec): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(
            "UPDATE %s SET created_at = %d WHERE site_id = '%s' AND yyyymmdd = %d",
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), $usec, self::SITE, $yyyymmdd));
    }

    /** A named range is built as named, with no catch-up. */
    public function testANamedRangeDoesNotCatchUp(): void
    {
        $a = self::day(6);
        $b = self::day(4);

        $this->requireOutsideTheWindow($b);

        self::seedRaw($a);
        self::seedRaw($b);

        $this->buildDay(self::day(1));

        $this->assertSame(0, $this->cubeRowsOn($a));
        $this->assertSame(0, $this->cubeRowsOn($b));
    }

    /**
     * A DORMANT CUBE costs nothing: empty in raw and in the cube since its last
     * settled day, so there is nothing to catch up.
     */
    public function testADormantCubeHasNothingToCatchUp(): void
    {
        $a = self::day(15);

        $this->requireOutsideTheWindow($a);

        self::seedRaw($a);
        $this->buildDay($a);

        $this->assertNull((new Builder(self::PROPERTY))->catchUpFrom(self::day(1)));
    }

    /**
     * A RUN STOPS AT ITS FIRST FAILURE, oldest first, and says where.
     *
     * Forced with a NOT NULL column that has no default: the build copies
     * only the columns raw also has, so under STRICT_ALL_TABLES every build
     * statement is refused. That fails the same way on MySQL and MariaDB,
     * where an instant column (1731 at the swap) is MySQL's alone. The later
     * partition keeps the built_at it had, so it is still unsettled for the
     * next run, and the message the scheduler keeps names the cube, the
     * partition and the reason.
     */
    public function testARunStopsAtItsFirstFailureAndSaysWhere(): void
    {
        $a = self::day(6);
        $b = self::day(4);

        $this->requireOutsideTheWindow($b);

        $this->assertNotSame($this->spanFor($a)['name'], $this->spanFor($b)['name'],
            'both days share one partition');

        self::seedRaw($a);
        self::seedRaw($b);
        $this->runBuild(['property' => (string) self::PROPERTY,
                    'from' => (string) $a, 'to' => (string) $b]);

        $was = strtotime("$b 15:00:00") * 1000000;
        $this->setBuiltAt($this->spanFor($a), strtotime("$a 15:00:00") * 1000000);
        $this->setBuiltAt($this->spanFor($b), $was);

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = Cubes::tableFor(self::PROPERTY);

        $this->assertStringContainsString('STRICT_ALL_TABLES',
            (string) ($db->get_row('SELECT @@SESSION.sql_mode AS m')['m'] ?? ''),
            'the probe relies on the default sql_mode; an earlier test left it changed');

        $this->assertNotFalse($db->query(sprintf(
            'ALTER TABLE %s ADD COLUMN catch_up_probe INT NOT NULL, FORCE, ALGORITHM=INPLACE', $table)),
            'adding the probe column: ' . $db->lastQueryError());

        try {
            $cli = $this->routine();

            $outcome = $cli->getCliOutcome();

            $this->assertSame('failed', $outcome['outcome']);
            $this->assertStringStartsWith(
                $table . ' stopped at ' . $this->spanFor($a)['name'] . ': ', $outcome['message']);
            $this->assertLessThanOrEqual(250, strlen($outcome['message']),
                'the scheduler keeps 250 characters');

            $this->assertSame($was, (new Builder(self::PROPERTY))->builtAt($this->spanFor($b)),
                'the partition after the failure was not built');
        } finally {
            $db->query(sprintf('ALTER TABLE %s DROP COLUMN catch_up_probe, FORCE, ALGORITHM=INPLACE', $table));
        }
    }
}
