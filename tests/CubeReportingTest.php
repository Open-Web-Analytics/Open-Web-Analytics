<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * Reporting reads a Property's cube.
 *
 * THE PROBLEM THIS SOLVES. There is no `owa_event`: one cube per Property, so
 * `Entity\Event` is a shape whose getTableName() throws until something says
 * which Property. The reporting layer resolves a table by asking an entity for
 * its name, and it builds entities in seven places -- so the binding has to
 * happen somewhere every one of them goes through, from something the request
 * already carries. That is `ResultSetManager`, and a siteId.
 *
 * WHAT IS ASSERTED. That the right cube is read, that an unresolvable Property
 * fails LOUDLY rather than reading the wrong one, that a non-cube entity is
 * untouched, and that a query returns the numbers the table itself holds. The
 * fixture is built rather than looked for: a cube only exists once a Property
 * has collected something, and a test that skipped without one would be silent
 * on the install that has none.
 */
final class CubeReportingTest extends TestCase
{
    const SITE     = 'owa-cube-reporting-site';
    const PROPERTY = 7775000000000077;

    const VISITOR = 7775100000000077;
    const SESSION = 8885100000000077;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Cube reporting fixture',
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
            'name'        => 'Cube reporting fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        self::seedRows();
    }

    public static function tearDownAfterClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
    }

    /**
     * Four events on one day: three page views and a session_start.
     *
     * Written straight into the cube rather than collected and built. What is
     * under test is the READ path, and a build would make the fixture depend on
     * ingest, the pass and the partition swap to assert a GROUP BY.
     */
    private static function seedRows(): void
    {
        $day = (int) date('Ymd');
        $ts  = time() * 1000000;

        /*
         * Two visitors, one of them returning, and engagement on every row --
         * so the metrics have something to distinguish. An all-identical
         * fixture makes visits, uniqueVisitors and newVisitors agree by
         * accident and proves none of them.
         */
        $rows = [
            // event_type,      path,   visitor,           session,           prior, msec, revenue, outbound
            ['page_view',     '/one', self::VISITOR,     self::SESSION,     0, 100, null],
            ['page_view',     '/one', self::VISITOR,     self::SESSION,     0, 250, null],
            ['page_view',     '/two', self::VISITOR,     self::SESSION,     0, 400, null],
            ['session_start', '/one', self::VISITOR,     self::SESSION,     0,   0, null],
            ['page_view',     '/two', self::VISITOR + 1, self::SESSION + 1, 3, 750, null],
            /*
             * THE ONE OUTBOUND ROW. Not a second click: the click count and the
             * event total are asserted elsewhere, and a fixture that changes them
             * to test a grouping makes two tests disagree about the same fixture.
             * One row of eight in the Yes bucket is enough to tell a split from a
             * total, and it is deliberately the minority.
             */
            ['click',         '/two', self::VISITOR + 1, self::SESSION + 1, 3,   0, null, 1],

            /*
             * Two purchases, BOTH in one of the two sessions. That asymmetry is
             * the point: transactions (2) differs from the sessions that
             * converted (1), so a conversion rate computed against the wrong
             * denominator gives 200% instead of 50% and the fixture says which.
             * Revenue differs between them so a sum is not a doubled single.
             */
            ['purchase',      '/buy', self::VISITOR + 1, self::SESSION + 1, 3,   0, 2500],
            ['purchase',      '/buy', self::VISITOR + 1, self::SESSION + 1, 3,   0, 1500],
        ];

        foreach ($rows as $i => $row) {

            /*
             * Through the ENTITY, not a hand-written INSERT. The cube declares
             * NOT NULL columns with no default -- `source` is the first of them
             * -- and under STRICT_ALL_TABLES a statement omitting one is
             * refused outright. applyStorageDefault() is what fills them, and
             * it runs on the entity's write path.
             */
            $event = Cubes::entityFor(self::PROPERTY);

            $event->setProperties([
                'id'              => 900000 + $i,
                'event_type'      => $row[0],
                'site_id'         => self::SITE,
                'visitor_id'      => $row[2],
                'session_id'      => $row[3],
                'prior_sessions'  => $row[4],
                'engagement_msec' => $row[5],
                'ts'              => $ts + $i,
                'yyyymmdd'        => $day,
                'page_path'       => $row[1],
                'revenue'         => $row[6],
                'is_outbound'     => $row[7] ?? 0,
                /*
                 * What a build would stamp: the first session has three page
                 * views, so it is engaged; the second has one page view, 750 ms
                 * and no goal, so it is not. One of two, so each rate is 50%.
                 */
                'is_engaged_session' => $row[3] === self::SESSION ? 1 : 0,
                /*
                 * The first and last page views of each session, as a build
                 * stamps them: the first session enters on /one (row 0) and
                 * exits on /two (row 2); the second has one page view, /two
                 * (row 4), which is both.
                 */
                'is_entrance' => in_array($i, [0, 4], true) ? 1 : 0,
                'is_exit'     => in_array($i, [2, 4], true) ? 1 : 0,
            ]);

            if (!$event->create()) {
                throw new \RuntimeException(sprintf(
                    'seeding the fixture cube failed (%s): %s', $row[0],
                    \OWA\Core\CoreAPI::dbSingleton()->lastQueryError()));
            }
        }
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), $db->prepare(self::SITE)));

        owa_test_remove_property(self::PROPERTY);

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this reads a real cube.');
        }
    }

    /**
     * The vocabulary as the FILE declares it.
     *
     * Read from the config file rather than from the registry, because the file
     * is the artifact under test -- a column that is not on the cube has to be
     * caught in what someone wrote, not in what survived registration.
     */
    private static function declaredDimensions(): array
    {
        $declaration = include \OWA\Core\Env::root() . '/modules/Base/config/dimensions.php';

        return (array) $declaration['dimensions'];
    }

    /** A manager set up to read the fixture's day. */
    /** @param object|'' $db the connection the query runs on; '' for the cube store's */
    private function manager(string $metrics, string $dimensions, string $siteId = self::SITE, $db = '')
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager($db);

        $rsm->setMetrics(explode(',', $metrics));
        $rsm->setDimensions(explode(',', $dimensions));
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId($siteId);
        $rsm->setLimit(25);

        return $rsm;
    }

    /**
     * Seed rows on top of the shared fixture, run $read, and remove them again.
     *
     * The shared fixture's counts are what most cases here assert on, so a
     * case that needs more rows adds them for itself.
     *
     * @param array<int, array<string, mixed>> $rows  each a row's properties, `id` among them
     * @return mixed what $read returns
     */
    private function withRows(array $rows, callable $read)
    {

        $ids = [];

        try {
            foreach ($rows as $row) {

                $ids[] = (int) $row['id'];

                $event = Cubes::entityFor(self::PROPERTY);
                $event->setProperties(array_merge([
                    'site_id'  => self::SITE,
                    'ts'       => time() * 1000000,
                    'yyyymmdd' => (int) date('Ymd'),
                ], $row));

                $this->assertTrue((bool) $event->create(), sprintf('seeding row %d: %s', $row['id'],
                    \OWA\Core\CoreAPI::dbSingleton()->lastQueryError()));
            }

            return $read();

        } finally {
            if ($ids) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DELETE FROM %s WHERE id IN (%s)',
                    Cubes::tableFor(self::PROPERTY), implode(', ', $ids)));
            }
        }
    }

    /**
     * The fixture's aggregates for $metrics, with the rows of thirdSession().
     *
     * @return array<string, mixed> metric => value
     */
    private function aggregatesWithAThirdSession(string $metrics): array
    {

        return $this->withRows(self::thirdSession(), function () use ($metrics) {

            $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

            $rsm->setMetrics(explode(',', $metrics));
            $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
            $rsm->setSiteId(self::SITE);
            $rsm->setLimit(25);

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors, $metrics);

            $out = [];

            foreach ((array) $rs->aggregates as $name => $a) {
                $out[$name] = $a['value'];
            }

            return $out;
        });
    }

    /**
     * USERS ARE NOT SESSIONS. The shared fixture has two of each, so a per-user
     * ratio dividing by sessions would pass on it. These rows give the first
     * visitor a second session, and the goal events the shared fixture has
     * none of:
     *
     *   third session (first visitor)  a session_start, a purchase of 2001
     *                                  that is NOT a goal event but carries a
     *                                  value, a goal event worth 500 USD and one
     *                                  worth 1000 JPY
     *   second session                 two goal events worth nothing
     *
     * With the shared fixture: 14 events, 4 page views, 3 sessions, 2 users,
     * 1500 ms engaged, 3 transactions, 6001 revenue, 4 goal events.
     */
    private static function thirdSession(): array
    {

        $first  = ['visitor_id' => self::VISITOR, 'session_id' => self::SESSION + 2, 'prior_sessions' => 1, 'page_path' => '/one'];
        $second = ['visitor_id' => self::VISITOR + 1, 'session_id' => self::SESSION + 1, 'prior_sessions' => 3, 'page_path' => '/buy'];

        return [
            $first + ['id' => 909800, 'event_type' => 'session_start', 'engagement_msec' => 0],
            /*
             * GoalMarking deletes `value` from the event that met a goal. This one
             * keeps it, so a goalValue that summed every row would count it.
             */
            $first + ['id' => 909801, 'event_type' => 'purchase', 'revenue' => 2001, 'value' => 2001],
            $first + ['id' => 909802, 'event_type' => 'signup', 'is_goal_event' => 1, 'value' => 500, 'currency' => 'USD'],
            $first + ['id' => 909803, 'event_type' => 'signup', 'is_goal_event' => 1, 'value' => 1000, 'currency' => 'JPY'],
            $second + ['id' => 909804, 'event_type' => 'newsletter', 'is_goal_event' => 1],
            $second + ['id' => 909805, 'event_type' => 'download', 'is_goal_event' => 1],
        ];
    }

    private function entityFor($rsm, string $name)
    {
        $m = new ReflectionMethod($rsm, 'entityFor');

        return $m->invoke($rsm, $name);
    }

    /**
     * The binding itself: the cube entity comes back naming THIS site's
     * Property's table, from nothing but the siteId on the query.
     */
    public function testTheCubeEntityIsBoundToThePropertyTheQueryNames(): void
    {
        $entity = $this->entityFor($this->manager('eventCount', 'eventName'), 'base.event');

        $this->assertSame(Cubes::tableFor(self::PROPERTY), $entity->getTableName());
        $this->assertSame((string) self::PROPERTY, (string) $entity->getPropertyId());
    }

    /**
     * An unresolvable Property leaves it UNBOUND, so the next getTableName()
     * throws. A wrong table would be answered silently; this cannot be.
     */
    public function testAnUnknownSiteLeavesTheEntityUnboundRatherThanGuessing(): void
    {
        $entity = $this->entityFor(
            $this->manager('eventCount', 'eventName', 'owa-no-such-site-at-all'), 'base.event');

        $this->expectException(\RuntimeException::class);
        $entity->getTableName();
    }

    /** An entity that is not a cube is returned exactly as it was built. */
    public function testANonCubeEntityIsUntouched(): void
    {
        $entity = $this->entityFor($this->manager('pageViews', 'pagePath'), 'base.event_raw');

        $this->assertSame(
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(),
            $entity->getTableName());
    }

    /**
     * The alias does NOT vary with the Property, and must not.
     *
     * Metrics and dimensions build their column references at registration,
     * from their own entity instance, before any Property is known -- so a
     * per-Property alias would make every one of those references wrong for
     * every Property but one.
     */
    public function testTheAliasIsTheSameWhicheverPropertyIsBound(): void
    {
        $a = \OWA\Core\CoreAPI::entityFactory('base.event');
        $b = \OWA\Core\CoreAPI::entityFactory('base.event');

        $unbound = $a->getTableAlias();

        $a->bindToProperty(self::PROPERTY);
        $b->bindToProperty(self::PROPERTY + 1);

        $this->assertSame($unbound, $a->getTableAlias(),
            'binding must not change the alias');

        $this->assertSame($a->getTableAlias(), $b->getTableAlias(),
            'two Properties must be read under the same alias');

        $this->assertNotSame($a->getTableName(), $b->getTableName(),
            'while still naming different tables -- which is the point');
    }

    /** Both of a query's statements run under the report time limit. */
    public function testTheTotalsAndTheRowsAreBothBounded(): void
    {
        $proxy = new class (\OWA\Core\CoreAPI::dbSingleton()) {
            public $inner;
            public $inLimit = false;
            /** @var list<array{string, bool}> */
            public $reads = [];

            public function __construct($inner)
            {
                $this->inner = $inner;
            }

            public function __call($name, $args)
            {
                return $this->inner->$name(...$args);
            }

            public function __get($name)
            {
                return $this->inner->$name;
            }

            public function withSelectTimeLimit($seconds, callable $fn)
            {
                $this->inLimit = true;

                try {
                    return $this->inner->withSelectTimeLimit($seconds, $fn);
                } finally {
                    $this->inLimit = false;
                }
            }

            public function getOneRow()
            {
                $this->reads[] = ['getOneRow', $this->inLimit];

                return $this->inner->getOneRow();
            }

            public function getAllRows()
            {
                $this->reads[] = ['getAllRows', $this->inLimit];

                return $this->inner->getAllRows();
            }
        };

        $rs = $this->manager('eventCount', 'eventName', self::SITE, $proxy)->getResults();

        $this->assertSame(8, (int) $rs->aggregates['eventCount']['value']);
        $this->assertSame([['getOneRow', true], ['getAllRows', true]], $proxy->reads);
        $this->assertNull($rs->unavailable);
    }

    /** @return list<array{string}> */
    public static function readsOfAnAnswer(): array
    {
        return [['getOneRow'], ['getAllRows']];
    }

    /**
     * A statement the database refuses, or stops at the report limit, leaves
     * its part of the answer empty: the result set says why in place of
     * numbers that would read as zeros.
     *
     * @dataProvider readsOfAnAnswer
     */
    public function testAReadTheDatabaseRefusesAnswersUnavailableWithNoNumbers(string $refused): void
    {
        $proxy = new class (\OWA\Core\CoreAPI::dbSingleton(), $refused) {
            public $inner;
            public $refused;

            public function __construct($inner, string $refused)
            {
                $this->inner   = $inner;
                $this->refused = $refused;
            }

            public function __call($name, $args)
            {
                if ($name === $this->refused) {
                    $this->inner->query('SELECT 1 FROM owa_no_such_table_phpunit');

                    return false;
                }

                return $this->inner->$name(...$args);
            }

            public function __get($name)
            {
                return $this->inner->$name;
            }
        };

        $rs = $this->manager('eventCount', 'eventName', self::SITE, $proxy)->getResults();

        $this->assertSame(\OWA\Module\Base\Classes\ResultSetManager::unavailableMessage(), $rs->unavailable);
        $this->assertEmpty($rs->resultsRows, 'no rows');
        $this->assertEmpty($rs->aggregates, 'and no totals');
    }

    /**
     * A segment whose read fails says so, rather than selecting nobody: a
     * funnel or a Domstreams list drawn from no one reads as "nobody did this".
     */
    public function testASegmentWhoseReadFailsSaysSo(): void
    {
        $db     = \OWA\Core\CoreAPI::dbSingleton();
        $table  = Cubes::tableFor(self::PROPERTY);
        $filter = ['dimensionFilters' => [['dimension' => 'eventName', 'value' => 'page_view']], 'metricFilters' => []];

        $segment = new \OWA\Module\Base\Classes\ReportSegment(self::PROPERTY, 'date_range', date('Ymd'), date('Ymd'), $filter);

        $this->assertNotEmpty($segment->subjects('session'), 'the fixture has sessions with a page view');
        $this->assertNull($segment->getError());

        // Known to exist, then gone: the read itself fails.
        $this->assertTrue(Cubes::exists(self::PROPERTY));
        $this->assertNotFalse($db->query(sprintf('RENAME TABLE %1$s TO %1$s_hidden', $table)), $db->lastQueryError());

        try {
            $this->assertSame([], $segment->subjects('session'));
            $this->assertSame(\OWA\Module\Base\Classes\ResultSetManager::unavailableMessage(), $segment->getError());
        } finally {
            $db->query(sprintf('RENAME TABLE %1$s_hidden TO %1$s', $table));
        }
    }

    /** Rows past the page are counted for the pager and not formatted. */
    public function testOnlyThePagesRowsAreFormatted(): void
    {
        $rsm = new class extends \OWA\Module\Base\Classes\ResultSetManager {
            public $formatted = 0;

            public function applyMetaDataToSingleResultRow($row)
            {
                $this->formatted++;

                return parent::applyMetaDataToSingleResultRow($row);
            }
        };

        $rsm->setMetrics( [ 'eventCount' ] );
        $rsm->setDimensions( [ 'eventName' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(1);

        $rs = $rsm->getResults();

        $this->assertGreaterThan(1, (int) $rs->rowsRead, 'the fixture has more than one event name');
        $this->assertCount(1, (array) $rs->resultsRows);
        $this->assertSame(2, $rsm->formatted, 'the totals and the one row on the page');
        $this->assertTrue((bool) $rs->more);
    }

    /**
     * End to end: the numbers a query returns are the ones in the table.
     */
    public function testAQueryOverTheCubeReturnsWhatTheTableHolds(): void
    {
        $rs = $this->manager('eventCount', 'eventName')->getResults();

        $this->assertSame([], (array) $rs->errors);

        $this->assertSame(8, (int) $rs->aggregates['eventCount']['value'],
            'the fixture holds six events');

        $byName = [];
        $sum    = 0;

        foreach ((array) $rs->resultsRows as $row) {

            $byName[$row['eventName']['value']] = (int) $row['eventCount']['value'];
            $sum += (int) $row['eventCount']['value'];
        }

        /*
         * SORTED, because the query asks for no order and two of these counts
         * tie. Row order is then the server's to choose and it differs between
         * drivers -- asserting it would be asserting something the query never
         * promised. What is under test is the grouping, not the ordering.
         */
        ksort($byName);

        $this->assertSame(['click' => 1, 'page_view' => 4, 'purchase' => 2, 'session_start' => 1], $byName);

        $this->assertSame((int) $rs->aggregates['eventCount']['value'], $sum,
            'the breakdown must sum to its total');
    }

    /**
     * A name v1 also registers resolves against the CUBE.
     *
     * v1 registers `pagePath` normalised against base.document -- a join to a
     * document table keyed by `uri`. The cube's is denormalised, because the
     * path is a column on the event row. The name is therefore registered in
     * both shapes, and the unscoped accessor answers with the cube's.
     *
     * That is the direction rather than a collision: v2's dimensions replace
     * v1's, because v1's history is migrated into v2's raw store and no v1
     * reporting path survives it. There is no v1 registry to keep working.
     */
    public function testANameV1AlsoRegistersResolvesAgainstTheCube(): void
    {
        $rs = $this->manager('eventCount', 'pagePath')->getResults();

        $this->assertSame([], (array) $rs->errors);

        $byPath = [];

        foreach ((array) $rs->resultsRows as $row) {

            $byPath[$row['pagePath']['value']] = (int) $row['eventCount']['value'];
        }

        // Sorted for the same reason as above: both counts are 3, the query
        // orders by nothing, and the two drivers returned the tie differently.
        ksort($byPath);

        $this->assertSame(['/buy' => 2, '/one' => 3, '/two' => 3], $byPath,
            'the cube answers, with its own column and no join');

        $this->assertSame('base.event',
            \OWA\Core\CoreAPI::getAllDimensions()['pagePath']['entity'] ?? null,
            'and the unscoped accessor answers with it too');
    }

    /**
     * The two names the ENGINE requires do resolve against the cube, because
     * without them it refuses every cube query.
     */
    public function testTheCubeCarriesTheDimensionsEveryQueryFiltersOn(): void
    {
        $registry = \OWA\Core\CoreAPI::serviceSingleton();

        $r = new ReflectionObject($registry);
        $p = $r->getProperty('denormalizedDimensions');

        $denormalized = (array) $p->getValue($registry);

        foreach (['date', 'siteId', 'eventName'] as $name) {

            $this->assertArrayHasKey('base.event', (array) ($denormalized[$name] ?? []),
                $name . ' must be registered against the cube');
        }

        $this->assertSame('yyyymmdd', $denormalized['date']['base.event']['data_type'],
            "the cube's date must declare the same type v1's does, or it formats differently");
    }

    /**
     * EVERY declared dimension names a column the cube actually has.
     *
     * The one that matters, and it matters because the failure is SILENT.
     * With a column name misspelled, the result set
     * carries NO error, the aggregate is still right, and the breakdown comes
     * back with zero rows -- MySQL refuses the dimensional query with "Unknown
     * column", and that refusal is swallowed. The report renders an empty grid
     * under a correct total, on whichever screen happens to ask for it.
     *
     * Checked against the real table rather than against the entity's
     * declaration, because the table is what the query hits.
     */
    public function testEveryDeclaredDimensionNamesARealCubeColumn(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $columns = [];

        foreach ((array) $db->get_results(
                     sprintf('SHOW COLUMNS FROM %s', Cubes::tableFor(self::PROPERTY))) as $row) {

            $columns[$row['Field']] = true;
        }

        $declared = self::declaredDimensions();

        $this->assertGreaterThan(40, count($declared),
            'the table must not be able to empty itself unnoticed');

        $missing = [];
        $joined  = 0;

        foreach ($declared as $name => $d) {

            // A dimension is a column, several columns joined, or a component
            // of a date. Whichever it is, every column it reads has to exist --
            // the expression is built from them without anything checking.
            if (isset($d['parts'])) {

                $joined++;

                foreach ((array) $d['parts'] as $part) {

                    if (!isset($columns[$part])) {
                        $missing[$name . '.' . $part] = $part;
                    }
                }

                continue;
            }

            // A date part defaults to reading yyyymmdd; naming a column means
            // reading that one instead, which is how the clock parts get `ts`.
            $column = isset($d['datePart'])
                ? ($d['column'] ?? 'yyyymmdd')
                : $d['column'];

            if (!isset($columns[$column])) {
                $missing[$name] = $column;
            }
        }

        $this->assertSame([], $missing,
            'these dimensions name columns the cube does not have');

        $this->assertGreaterThan(0, $joined,
            'the joined form must stay exercised here, not merely supported');
    }

    /** And each declaration carries what registerDimension() is given. */
    public function testEveryDeclarationIsComplete(): void
    {
        foreach (self::declaredDimensions() as $name => $d) {

            if (isset($d['parts'])) {
                $required = ['parts'];
            } elseif (isset($d['datePart'])) {
                $required = ['datePart'];
            } else {
                $required = ['column'];
            }

            foreach (array_merge($required, ['label', 'family', 'description']) as $key) {

                $this->assertArrayHasKey($key, $d, $name . ' is missing ' . $key);
                $this->assertNotEmpty($d[$key], $name . ' has an empty ' . $key);
            }

            // The three forms are alternatives. A declaration carrying two says
            // one thing to the registry and another to a reader.
            if (isset($d['parts'])) {

                $this->assertArrayNotHasKey('column', $d,
                    $name . ' declares both parts and a column; only parts is read.');

                $this->assertArrayNotHasKey('datePart', $d,
                    $name . ' declares two kinds of expression.');

                $this->assertGreaterThan(1, count((array) $d['parts']),
                    $name . ' joins fewer than two columns, so it is just a column.');

            } elseif (isset($d['datePart'])) {

                // A date part MAY name a column -- that is how the clock parts
                // read `hhmm` rather than the yyyymmdd default -- so unlike the
                // joined form the two are not in conflict.
                $this->assertArrayNotHasKey('separator', $d,
                    $name . ' declares a separator but nothing to separate.');

                $this->assertContains($d['datePart'], array_merge(
                    array_keys(\OWA\Module\Base\Classes\DimensionExpression::PARTS),
                    array_keys(\OWA\Module\Base\Classes\DimensionExpression::CLOCK_PARTS)),
                    $name . ' names a date part nothing can render.');

            } else {

                $this->assertArrayNotHasKey('separator', $d,
                    $name . ' declares a separator but nothing to separate.');
            }
        }
    }

    /**
     * They resolve in a real query, not merely in the registry.
     *
     * One per family, because the families differ in nothing the query builder
     * sees -- what is being checked is that a registered name reaches the right
     * column with the cube bound underneath it.
     */
    public function testTheColumnDimensionsResolveInAQuery(): void
    {
        /*
         * fileName and fileExtension are here because they are the two properties
         * promoted out of `params` into columns (Update054), and a promotion that
         * did not actually resolve as a dimension would have bought nothing. The
         * fixture has no download, so both group into one NULL bucket -- which is
         * exactly what proves they group rather than filter.
         */
        foreach (['pageTitle', 'sessionMedium', 'deviceType', 'country', 'clientId',
                  'fileName', 'fileExtension', 'scrollDepth'] as $dim) {

            $rs = $this->manager('eventCount', $dim)->getResults();

            $this->assertSame([], (array) $rs->errors, $dim . ' did not resolve');

            $this->assertSame(8, (int) $rs->aggregates['eventCount']['value'],
                $dim . ' changed the total, so it is filtering rather than grouping');
        }
    }

    /**
     * isOutbound splits the rows into Yes and No, not into three buckets.
     *
     * THE WHOLE REASON is_outbound IS NOT NULL. A boolean dimension is rendered
     * by booleanFormatter(), which answers 'No' for 0 AND for NULL -- so a
     * nullable flag groups into three buckets of which two carry the same label.
     * That is the isNewVisitor defect: a pie with two slices called New, which
     * cost a v1 dimension pair and a valueLabels map to work around.
     *
     * Asserted as the WHOLE bucket set, so a third bucket appearing is a failure
     * rather than something an arrayContaining would step over.
     */
    public function testIsOutboundGroupsIntoTwoNamedBuckets(): void
    {
        $rs = $this->manager('eventCount', 'isOutbound')->getResults();

        $this->assertSame([], (array) $rs->errors, 'isOutbound did not resolve');

        /*
         * formatted_value, not value. `value` is what the column holds -- 0 and 1
         * -- and the formatter is what a grid cell and a pie slice are labelled
         * with, so that is where two buckets under one name would show.
         */
        $buckets = [];

        foreach ((array) $rs->resultsRows as $row) {

            $buckets[(string) $row['isOutbound']['formatted_value']]
                = (int) $row['eventCount']['value'];
        }

        ksort($buckets);

        $this->assertSame(['No' => 7, 'Yes' => 1], $buckets,
            'the one outbound row must be its own bucket, and the other seven must '
            . 'share one -- a third bucket, or two called No, means the column went '
            . 'nullable.');

        $this->assertSame(8, (int) $rs->aggregates['eventCount']['value'],
            'grouping by isOutbound must not filter anything out');
    }

    /**
     * A report can be FILTERED by a metric, not only sorted by one.
     *
     * Every v2 metric that counts a kind of event carries a condition, and the
     * SQL it generates for itself therefore contains a string literal:
     * `sum(CASE WHEN event.event_type = 'page_view' THEN 1 ELSE 0 END)`. That
     * expression is the operand of the HAVING clause and reaches it unescaped.
     * Through the value escaper every quote becomes an escaped one, the added
     * backslashes desynchronise the placeholder count, and the driver's binding
     * guard refuses the statement -- so `pageViews > 1`, the ordinary act of
     * hiding the long tail of a report, returns nothing at all.
     */
    public function testAReportCanBeFilteredByAConditionalMetric(): void
    {
        $rows = function (array $filters): array {

            $rsm = $this->manager('pageViews', 'pagePath');
            owa_test_set_filters($rsm, $filters);

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors, json_encode($filters) . ' did not resolve');

            $out = [];

            foreach ($rs->getResultsRows() as $row) {
                $out[$row['pagePath']['value']] = (int) $row['pageViews']['value'];
            }

            /*
             * Sorted by key, because the query carries no ORDER BY and a
             * GROUP BY promises no row order. Comparing with assertSame made
             * this depend on the order the engine happened to return -- which
             * is not the same under PDO and mysqli, so it passed on one driver
             * and failed on the other for a reason that has nothing to do with
             * what the case is about.
             */
            ksort($out);

            return $out;
        };

        // The fixture: /one has two page views, /two has two, /buy has none.
        $this->assertSame(['/one' => 2, '/two' => 2], $rows([['metric' => 'pageViews', 'operator' => '>', 'value' => '1']]));

        // A threshold nothing clears returns nothing -- which is the answer the
        // broken clause also gave, so the assertion above is what distinguishes
        // them and this one only guards the boundary.
        $this->assertSame([], $rows([['metric' => 'pageViews', 'operator' => '>', 'value' => '2']]));

        // And the filter is on the metric, not on the rows it counts: /buy has
        // events but no page views, so it is absent above and present here.
        $this->assertArrayHasKey('/buy', $rows([['metric' => 'eventCount', 'operator' => '>', 'value' => '1']]));
    }

    /**
     * A filter on a metric keeps groups, and the totals are of the groups it
     * keeps: summed for a count, distinct across them for a distinct count,
     * and a ratio of those. eventCount>2 keeps /one (three events, the first
     * visitor's) and /two (three, both visitors'); /buy (two) goes.
     */
    public function testTheTotalsOfAMetricFilteredGridAreOfTheGroupsItKeeps(): void
    {
        $totals = function (array $filters, string $dimensions = 'pagePath'): array {

            $rsm = $this->manager('eventCount,totalUsers,sessions,eventsPerSession', $dimensions);
            owa_test_set_filters($rsm, $filters);

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors, json_encode($filters));

            $out = [];

            foreach (['eventCount', 'totalUsers', 'sessions', 'eventsPerSession'] as $name) {
                $out[$name] = isset($rs->aggregates[$name]) ? (float) $rs->aggregates[$name]['value'] : null;
            }

            return $out;
        };

        $this->assertSame(['eventCount' => 6.0, 'totalUsers' => 2.0, 'sessions' => 2.0, 'eventsPerSession' => 3.0],
            $totals([['metric' => 'eventCount', 'operator' => '>', 'value' => '2']]), 'the first visitor is in both groups and counted once');

        $this->assertSame(['eventCount' => 2.0, 'totalUsers' => 1.0, 'sessions' => 1.0, 'eventsPerSession' => 2.0],
            $totals([['metric' => 'eventCount', 'operator' => '<', 'value' => '3']]), 'a total below the grand total\'s');

        // Beside a dimension filter, and by two dimensions.
        $this->assertSame(['eventCount' => 3.0, 'totalUsers' => 2.0, 'sessions' => 2.0, 'eventsPerSession' => 1.5],
            $totals([['metric' => 'eventCount', 'operator' => '>', 'value' => '2'], ['dimension' => 'pagePath', 'value' => '/two']]));
        $this->assertSame(['eventCount' => 6.0, 'totalUsers' => 2.0, 'sessions' => 2.0, 'eventsPerSession' => 3.0],
            $totals([['metric' => 'eventCount', 'operator' => '>', 'value' => '1']], 'pagePath,eventName'), 'the session_start and the click go');
    }

    /**
     * Metrics that all count by one condition read only the rows it holds
     * for: page views by page path lists the pages that were viewed. /buy has
     * events but no page view, and came back at 0 when the condition was
     * tested only inside the count. Every count and the total are unchanged.
     *
     * When the metrics differ -- page views beside every event, or a ratio
     * over sessions, or a filter on another metric -- the rows are every
     * row, as before.
     */
    public function testMetricsSharingAConditionReadOnlyItsRows(): void
    {
        $rows = function (string $metrics, array $filters = []): array {

            $rsm = $this->manager($metrics, 'pagePath');

            owa_test_set_filters($rsm, $filters);

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors, $metrics);

            $out = [];

            foreach ($rs->getResultsRows() as $row) {
                $out[$row['pagePath']['value']] = (int) $row[ explode(',', $metrics)[0] ]['value'];
            }

            ksort($out);

            return [$out, (int) $rs->aggregates[ explode(',', $metrics)[0] ]['value']];
        };

        $this->assertSame([['/one' => 2, '/two' => 2], 4], $rows('pageViews'));

        // Not shared: every path, /buy at 0 page views.
        $this->assertArrayHasKey('/buy', $rows('pageViews,eventCount')[0]);
        $this->assertArrayHasKey('/buy', $rows('pageViewsPerSession')[0]);
        $this->assertArrayHasKey('/buy', $rows('pageViews', [['metric' => 'eventCount', 'operator' => '>', 'value' => '0']])[0]);

        $rsm = $this->manager('pageViews', 'pagePath');
        $rsm->getResults();
        $this->assertNotNull($rsm->sharedMetricCondition());

        $rsm = $this->manager('pageViews,eventCount', 'pagePath');
        $rsm->getResults();
        $this->assertNull($rsm->sharedMetricCondition());
    }

    /**
     * The metrics compute what the fixture holds.
     *
     * Six events over two visitors -- one new with a four-event session, one
     * returning with two -- so every number below differs from its neighbours.
     * A fixture where they agreed would prove none of them.
     */
    public function testTheMetricsComputeWhatTheFixtureHolds(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'eventCount', 'pageViews', 'sessions', 'totalUsers', 'newUsers', 'totalEngagementTime' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        $got = [];

        foreach ((array) $rs->aggregates as $name => $a) {
            $got[$name] = (int) $a['value'];
        }

        // Compared by name rather than by position, for the same reason.
        ksort($got);

        $expected = [
            'eventCount'        => 8,   // every row
            'pageViews'         => 4,   // event_type = page_view
            'sessions'            => 2,   // distinct session_id
            'totalUsers'    => 2,   // distinct visitor_id
            'newUsers'       => 1,   // prior_sessions = 0
            'totalEngagementTime' => 1500, // 100 + 250 + 400 + 750
        ];

        ksort($expected);

        $this->assertSame($expected, $got);
    }

    /** The engaged-session counts and rates, over the fixture's two sessions. */
    public function testTheEngagedSessionMetricsComputeWhatTheFixtureHolds(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'engagedSessions', 'bouncedSessions', 'engagementRate', 'bounceRate', 'engagedSessionsPerUser' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        $got = [];

        foreach ((array) $rs->aggregates as $name => $a) {
            $got[$name] = (float) $a['value'];
        }

        ksort($got);

        $this->assertEqualsWithDelta([
            'bounceRate'             => 0.5,
            'bouncedSessions'        => 1.0,
            'engagedSessions'        => 1.0,
            'engagedSessionsPerUser' => 0.5,
            'engagementRate'         => 0.5,
        ], $got, 0.0001);
    }

    /**
     * The per-user and per-session ratios no shipped report shows, reachable
     * from custom reports and REST, over the fixture: 8 events, 4 page views,
     * 2 sessions, 2 users, 1 engaged session, 1500 ms of engagement and two
     * entrances.
     */
    public function testTheRatiosNoShippedReportShowsComputeWhatTheFixtureHolds(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics([
            'entrances', 'eventCountPerUser', 'pageViewsPerUser', 'averageEngagementTimePerUser', 'revenuePerUser',
            'sessionsPerUser', 'eventsPerSession', 'averageEngagementTimePerPageView', 'engagedSessionsPerUser',
            'transactionRevenue', 'totalUsers']);
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        $got = [];

        foreach ((array) $rs->aggregates as $name => $a) {
            $got[$name] = (float) $a['value'];
        }

        // Revenue per user is checked against its own two sides: what revenue reads as is the currency metrics' business.
        $this->assertGreaterThan(0.0, $got['transactionRevenue']);
        $this->assertEqualsWithDelta($got['transactionRevenue'] / $got['totalUsers'], $got['revenuePerUser'], 0.5, 'revenue / 2 users');

        unset($got['transactionRevenue'], $got['totalUsers'], $got['revenuePerUser']);
        ksort($got);

        $this->assertEqualsWithDelta([
            'averageEngagementTimePerPageView' => 375.0,   // 1500 / 4 page views
            'averageEngagementTimePerUser'     => 750.0,   // 1500 / 2 users
            'engagedSessionsPerUser'           => 0.5,     // 1 / 2
            'entrances'                        => 2.0,     // rows 0 and 4
            'eventCountPerUser'                => 4.0,     // 8 / 2
            'eventsPerSession'                 => 4.0,     // 8 / 2
            'pageViewsPerUser'                 => 2.0,     // 4 / 2
            'sessionsPerUser'                  => 1.0,     // 2 / 2
        ], $got, 0.0001);
    }

    /**
     * Entrances, exits and the exit rate, by page. /one is viewed twice and
     * never last; /two is viewed twice and last both times.
     */
    public function testEntrancesExitsAndExitRateByPage(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'entrances', 'exits', 'pageViews', 'exitRate' ] );
        $rsm->setDimensions( [ 'pagePath' ] );
        $rsm->setFilters( [ [ 'dimension' => 'eventName', 'value' => 'page_view' ] ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        $byPath = [];

        foreach ((array) $rs->resultsRows as $row) {
            $byPath[$row['pagePath']['value']] = [
                'entrances' => (int) $row['entrances']['value'],
                'exits'     => (int) $row['exits']['value'],
                'pageViews' => (int) $row['pageViews']['value'],
                'exitRate'  => round((float) $row['exitRate']['value'], 4),
            ];
        }

        ksort($byPath);

        $this->assertSame([
            '/one' => ['entrances' => 1, 'exits' => 0, 'pageViews' => 2, 'exitRate' => 0.0],
            '/two' => ['entrances' => 1, 'exits' => 2, 'pageViews' => 2, 'exitRate' => 1.0],
        ], $byPath);

        $this->assertEqualsWithDelta(0.5, (float) $rs->aggregates['exitRate']['value'], 0.0001,
            'ungrouped: two exits over four page views');
    }

    /**
     * A condition restricts the count WITHOUT restricting the query.
     *
     * The distinction that matters: `pageViews` must not filter rows out of the
     * result set, or every other metric beside it would be computed over the
     * filtered rows too. It is a conditional aggregate over the same scan, so
     * asking for it alongside `eventCount` must leave `eventCount` alone.
     */
    public function testAConditionNarrowsTheCountAndNotTheQuery(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'pageViews', 'eventCount' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame(4, (int) $rs->aggregates['pageViews']['value']);

        $this->assertSame(8, (int) $rs->aggregates['eventCount']['value'],
            'the condition on one metric must not narrow the rows the others see');
    }

    /**
     * The expression does NOT need a database connection.
     *
     * A metric's SELECT is a property of its definition, built once at
     * registration. Escaping the condition's value through the driver made it
     * depend on a live connection -- Mysql::prepare() calls
     * mysqli_real_escape_string( $this->connection, ... ) -- so with no
     * database it rendered `event_type = ''`: a metric that silently counts
     * nothing. CI's unit job has no database, which is where it surfaced.
     */
    public function testTheConditionRendersWithoutADatabaseConnection(): void
    {
        $metric = \OWA\Core\CoreAPI::metricFactory('base.configurableMetric', [
            'name' => 'zzProbe', 'label' => 'Probe', 'data_type' => 'integer',
            'metric_type' => 'count', 'entity' => 'base.event', 'column' => 'id',
            'condition' => ['column' => 'event_type', 'value' => 'page_view'],
        ]);

        $m = new ReflectionMethod($metric, 'renderCondition');

        $this->assertStringContainsString("= 'page_view'", $m->invoke($metric),
            'the value must reach the statement without being escaped against a connection');
    }

    /**
     * A value that cannot be a literal is refused, and the metric goes MISSING
     * rather than counting every row.
     */
    public function testAValueThatCannotBeALiteralIsRefused(): void
    {
        $metric = \OWA\Core\CoreAPI::metricFactory('base.configurableMetric', [
            'name' => 'zzProbe', 'label' => 'Probe', 'data_type' => 'integer',
            'metric_type' => 'count', 'entity' => 'base.event', 'column' => 'id',
            'condition' => ['column' => 'event_type', 'value' => "x' OR '1'='1"],
        ]);

        $m = new ReflectionMethod($metric, 'renderCondition');

        $this->assertSame('', $m->invoke($metric));

        [$statement] = $metric->getSelect();

        $this->assertNull($statement,
            'counting every row instead would be a metric answering a different question');
    }

    /** An operator that is not a comparison never reaches the statement. */
    public function testAnUnknownOperatorIsRefusedRatherThanInterpolated(): void
    {
        $metric = \OWA\Core\CoreAPI::metricFactory('base.configurableMetric', [
            'name' => 'zzProbe', 'label' => 'Probe', 'data_type' => 'integer',
            'metric_type' => 'count', 'entity' => 'base.event', 'column' => 'id',
            'condition' => ['column' => 'event_type', 'operator' => ') OR 1=1 --', 'value' => 'x'],
        ]);

        $m = new ReflectionMethod($metric, 'renderCondition');

        $sql = $m->invoke($metric);

        $this->assertStringNotContainsString('OR 1=1', $sql,
            'the operator is matched against a list; it is never interpolated');

        $this->assertStringContainsString('=', $sql);
    }

    /**
     * A ratio divides two metrics, and says so without an expression.
     *
     * Six pageviews over two sessions and two visitors, so the three ratios
     * differ from each other and from 1 -- a fixture where they agreed would
     * prove none of them.
     */
    public function testARatioDividesItsTwoSides(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'pageViews', 'sessions', 'totalUsers', 'eventCount', 'pageViewsPerSession', 'sessionsPerUser', 'eventsPerSession' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        // 4 page views, 2 sessions, 2 visitors, 8 events
        $this->assertSame(2.0, (float) $rs->aggregates['pageViewsPerSession']['value'],  '4 / 2');
        $this->assertSame(1.0, (float) $rs->aggregates['sessionsPerUser']['value'], '2 / 2');
        $this->assertSame(4.0, (float) $rs->aggregates['eventsPerSession']['value'], '8 / 2');
    }

    /**
     * The commerce metrics compute what the fixture holds.
     *
     * TWO PURCHASES IN ONE OF THE TWO SESSIONS, deliberately. If both numbers
     * agreed, a conversion rate computed against the wrong denominator would
     * pass: 2 transactions over 2 sessions is 100% whichever way you read it.
     * With the purchases in one session, transactions (2) and converting
     * sessions (1) differ, and 2/2 = 100% is visibly wrong against the 50% a
     * per-session rate would give.
     *
     * The rate is purchasingSessions/sessions (modules/Base/config/metrics.php):
     * one purchasing session of two, 50%.
     */
    public function testTheCommerceMetricsComputeWhatTheFixtureHolds(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'transactions', 'transactionRevenue', 'revenuePerTransaction', 'revenuePerSession', 'purchasingSessions', 'ecommerceConversionRate' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        $this->assertSame(2, (int) $rs->aggregates['transactions']['value'],
            'two purchase rows');

        // 2500 + 1500, in minor units. Different amounts, so a sum cannot pass
        // by doubling one of them.
        $this->assertSame(4000, (int) $rs->aggregates['transactionRevenue']['value']);

        $this->assertSame(2000.0, (float) $rs->aggregates['revenuePerTransaction']['value'],
            '4000 / 2');

        $this->assertSame(2000.0, (float) $rs->aggregates['revenuePerSession']['value'],
            '4000 / 2 visits');

        $this->assertSame(1, (int) $rs->aggregates['purchasingSessions']['value'],
            'both purchases are in one session');

        $this->assertSame(0.5, (float) $rs->aggregates['ecommerceConversionRate']['value'],
            'one purchasing session of two -- not 2 transactions / 2 sessions, which read 100%');
    }

    /** Refunds are their own events; net revenue is what was sold less them. */
    public function testRefundsAndNetRevenue(): void
    {
        /*
         * One refund, of part of the fixture's purchases: 600 back of the 4000
         * sold. Added here and removed after, because the shared fixture's row
         * count is what six other cases assert on.
         */
        $refund = Cubes::entityFor(self::PROPERTY);
        $refund->setProperties([
            'id'             => 909999,
            'event_type'     => 'refund',
            'site_id'        => self::SITE,
            'visitor_id'     => self::VISITOR + 1,
            'session_id'     => self::SESSION + 1,
            'prior_sessions' => 3,
            'ts'             => time() * 1000000,
            'yyyymmdd'       => (int) date('Ymd'),
            'page_path'      => '/buy',
            'revenue'        => 600,
        ]);
        $this->assertTrue((bool) $refund->create(), 'seeding the refund');

        try {
            $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

            $rsm->setMetrics( [ 'transactionRevenue', 'refunds', 'refundAmount', 'netRevenue' ] );
            $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
            $rsm->setSiteId(self::SITE);
            $rsm->setLimit(25);

            $rs = $rsm->getResults();
        } finally {
            \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DELETE FROM %s WHERE id = 909999',
                Cubes::tableFor(self::PROPERTY)));
        }

        $this->assertSame([], (array) $rs->errors);

        $this->assertSame(4000, (int) $rs->aggregates['transactionRevenue']['value'],
            'what was sold: the refund is not a purchase');
        $this->assertSame(1, (int) $rs->aggregates['refunds']['value']);
        $this->assertSame(600, (int) $rs->aggregates['refundAmount']['value']);
        $this->assertSame(3400, (int) $rs->aggregates['netRevenue']['value'], '4000 - 600');
    }

    /**
     * Purchases in other currencies are added as reported, in minor units of
     * the Property's: €19.99 is 1999 cents, ¥1000 is 1000.00 dollars (100000
     * cents) and 12.345 KWD is 1234.5 cents, rounded to 1235. The fixture's
     * own purchases carry no currency and count as the Property's.
     *
     * Shipping the same: €5.00, ¥50 and 1.500 KWD are 500 + 5000 + 150 cents.
     * The refund's shipping is not a purchase's and is not counted.
     */
    public function testOtherCurrenciesAreAddedAsReportedWithTheirDecimals(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = Cubes::tableFor(self::PROPERTY);

        \OWA\Core\CoreAPI::setScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3', 'USD');

        $purchases = [
            // id,     type,       currency, revenue, tax,  shipping
            [909990, 'purchase', 'EUR',  1999, 199,  500],
            [909991, 'purchase', 'JPY',  1000, 100,  50],
            [909992, 'purchase', 'KWD', 12345, null, 1500],
            [909993, 'refund',   'EUR',  null, null, 700],
        ];

        try {
            foreach ($purchases as [$id, $type, $currency, $revenue, $tax, $shipping]) {

                $event = Cubes::entityFor(self::PROPERTY);
                $event->setProperties([
                    'id'             => $id,
                    'event_type'     => $type,
                    'site_id'        => self::SITE,
                    'visitor_id'     => self::VISITOR + 1,
                    'session_id'     => self::SESSION + 1,
                    'prior_sessions' => 3,
                    'ts'             => time() * 1000000,
                    'yyyymmdd'       => (int) date('Ymd'),
                    'page_path'      => '/buy',
                    'revenue'        => $revenue,
                    'tax'            => $tax,
                    'shipping'       => $shipping,
                    'currency'       => $currency,
                ]);
                $this->assertTrue((bool) $event->create(), 'seeding the ' . $currency . ' purchase');
            }

            $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

            $rsm->setMetrics( [ 'transactions', 'transactionRevenue', 'taxRevenue', 'shippingRevenue', 'revenuePerTransaction' ] );
            $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
            $rsm->setSiteId(self::SITE);
            $rsm->setLimit(25);

            $rs = $rsm->getResults();

            $byCurrency = $this->manager('transactionRevenue', 'currencyCode')->getResults();

        } finally {
            $db->query(sprintf('DELETE FROM %s WHERE id IN (909990, 909991, 909992, 909993)', $table));
            \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3');
        }

        $this->assertSame([], (array) $rs->errors);

        $this->assertSame(5, (int) $rs->aggregates['transactions']['value']);

        $this->assertSame(4000 + 1999 + 100000 + 1235, (int) $rs->aggregates['transactionRevenue']['value'],
            'the fixture\'s 4000 cents, €19.99, ¥1000 and 12.345 KWD, each in cents');

        $this->assertSame(199 + 10000, (int) $rs->aggregates['taxRevenue']['value'],
            '€1.99 and ¥100 of tax');

        $this->assertSame(500 + 5000 + 150, (int) $rs->aggregates['shippingRevenue']['value'],
            '€5.00, ¥50 and 1.500 KWD of shipping; the refund\'s €7.00 is not a purchase\'s');

        $this->assertSame(round(107234 / 5), (float) $rs->aggregates['revenuePerTransaction']['value']);

        $this->assertSame([], (array) $byCurrency->errors);

        $rows = [];

        foreach ((array) $byCurrency->resultsRows as $row) {
            $rows[(string) $row['currencyCode']['value']] = (int) $row['transactionRevenue']['value'];
        }

        $this->assertSame(1999, $rows['EUR'] ?? null);
        $this->assertSame(100000, $rows['JPY'] ?? null, '¥1000 is not $10.00');
        $this->assertSame(1235, $rows['KWD'] ?? null);
    }

    /** A difference with nothing to subtract is the first side; with neither, nothing. */
    public function testADifferenceTreatsAMissingSideAsZero(): void
    {
        $m = new \OWA\Core\Metric;

        $this->assertSame(4000, $m->computeDifference(4000, null));
        $this->assertSame(3400, $m->computeDifference('4000', '600'));
        $this->assertNull($m->computeDifference(null, null));
    }

    /**
     * Revenue is summed only over PURCHASES, not over every row.
     *
     * The condition is the whole point: `sum(revenue)` unconditioned happens to
     * be right today only because nothing else writes that column, which is a
     * property of the data rather than a statement of what the metric means.
     */
    public function testRevenueIgnoresRowsThatAreNotPurchases(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = Cubes::tableFor(self::PROPERTY);

        // Put revenue on a PAGE VIEW, which no purchase metric should see.
        $db->query(sprintf(
            "UPDATE %s SET revenue = 9999 WHERE event_type = 'page_view' LIMIT 1", $table));

        try {
            $rsm = new \OWA\Module\Base\Classes\ResultSetManager;
            $rsm->setMetrics( [ 'transactionRevenue' ] );
            $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
            $rsm->setSiteId(self::SITE);

            $rs = $rsm->getResults();

            $this->assertSame(4000, (int) $rs->aggregates['transactionRevenue']['value'],
                'a page view carrying revenue must not reach a purchase metric');
        } finally {
            $db->query(sprintf(
                "UPDATE %s SET revenue = NULL WHERE event_type = 'page_view'", $table));
        }
    }

    /**
     * goalEvents counts the rows flagged is_goal_event, and goalValue sums
     * their `value`: 500 USD cents and ¥1000 as 100000 cents. The two goal
     * events worth nothing add nothing, and the purchase is not a goal event,
     * so neither its revenue nor the value it carries is counted.
     */
    public function testGoalEventsAndGoalValueReadOnlyTheGoalRows(): void
    {

        \OWA\Core\CoreAPI::setScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3', 'USD');

        try {
            $got = $this->aggregatesWithAThirdSession('eventCount,goalEvents,goalValue');
        } finally {
            \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3');
        }

        $this->assertSame(14, (int) $got['eventCount'], 'ten of the fourteen rows are not goal events');
        $this->assertSame(4, (int) $got['goalEvents']);
        $this->assertSame(500 + 100000, (int) $got['goalValue'],
            '¥1000 is 100000 cents; the purchase\'s 2001 is not a goal event\'s');
    }

    /**
     * The per-user ratios divide by users: 2, against 3 sessions. Each value
     * differs from the one the session count would give (in brackets).
     */
    public function testThePerUserRatiosDivideByUsersNotSessions(): void
    {

        $got = $this->aggregatesWithAThirdSession(
            'sessions,totalUsers,eventCountPerUser,pageViewsPerUser,averageEngagementTimePerUser,'
            . 'revenuePerUser,goalEventsPerUser');

        $this->assertSame(3, (int) $got['sessions']);
        $this->assertSame(2, (int) $got['totalUsers']);

        $this->assertSame(7.0, (float) $got['eventCountPerUser'], '14 / 2 (4.67)');
        $this->assertSame(2.0, (float) $got['pageViewsPerUser'], '4 / 2 (1.33), not the 14 events');
        $this->assertSame(750.0, (float) $got['averageEngagementTimePerUser'], '1500 / 2 (500)');
        $this->assertSame(3001.0, (float) $got['revenuePerUser'], '6001 / 2 is 3000.5, rounded (2000)');
        $this->assertSame(2.0, (float) $got['goalEventsPerUser'], '4 / 2 (1.33)');
    }

    /**
     * The per-session and per-page-view ratios, over the same rows. Each
     * differs from the per-user value (in brackets).
     */
    public function testThePerSessionAndPerPageViewRatios(): void
    {

        $got = $this->aggregatesWithAThirdSession(
            'goalEventsPerSession,averageEngagementTimePerSession,averageEngagementTimePerPageView');

        $this->assertSame(1.33, (float) $got['goalEventsPerSession'], '4 / 3 (2.0)');
        $this->assertSame(500.0, (float) $got['averageEngagementTimePerSession'], '1500 / 3 (750)');
        $this->assertSame(375.0, (float) $got['averageEngagementTimePerPageView'], '1500 / 4 page views');
    }

    /**
     * attributedSourceMedium joins the attributed source and medium. Three
     * sessions attributed to google / organic, one of them with two page views,
     * and one to example.com / referral, largest first.
     */
    public function testAttributedSourceMediumJoinsTheTwoAndCountsSessions(): void
    {

        $session = function (int $n, string $source, string $medium): array {

            return [
                'event_type'        => 'page_view',
                'visitor_id'        => self::VISITOR + 10 + $n,
                'session_id'        => self::SESSION + 10 + $n,
                'prior_sessions'    => 0,
                'page_path'         => '/attributed',
                'attributed_source' => $source,
                'attributed_medium' => $medium,
            ];
        };

        $rows = [
            ['id' => 909810] + $session(0, 'google', 'organic'),
            ['id' => 909811] + $session(0, 'google', 'organic'),
            ['id' => 909812] + $session(1, 'google', 'organic'),
            ['id' => 909813] + $session(2, 'google', 'organic'),
            ['id' => 909814] + $session(3, 'example.com', 'referral'),
        ];

        $got = $this->withRows($rows, function () {

            $rsm = $this->manager('sessions', 'attributedSourceMedium');
            $rsm->setFilters( [ [ 'dimension' => 'pagePath', 'value' => '/attributed' ] ] );
            $rsm->setSort( [ [ 'name' => 'sessions', 'descending' => true ] ] );

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors);

            $out = [];

            foreach ((array) $rs->resultsRows as $row) {
                $out[] = [(string) $row['attributedSourceMedium']['value'], (int) $row['sessions']['value']];
            }

            return $out;
        });

        $this->assertSame([['google / organic', 3], ['example.com / referral', 1]], $got);
    }

    /**
     * The tagged dimensions read the SESSION's tags, stamped on every row of
     * it. Only the landing row carries the tags it arrived with
     * (tagged_source and the rest); a dimension reading those would put the
     * other two page views under (not set).
     */
    public function testTheTaggedDimensionsReadEveryRowOfTheTaggedSession(): void
    {

        $rows = [];

        foreach ([909820, 909821, 909822] as $i => $id) {

            $row = [
                'id'                      => $id,
                'event_type'              => 'page_view',
                'visitor_id'              => self::VISITOR + 20,
                'session_id'              => self::SESSION + 20,
                'prior_sessions'          => 0,
                'page_path'               => '/tagged',
                'session_tagged_source'   => 'newsletter',
                'session_tagged_medium'   => 'email',
                'session_tagged_campaign' => 'spring',
            ];

            if ($i === 0) {
                $row += ['tagged_source' => 'newsletter', 'tagged_medium' => 'email', 'tagged_campaign' => 'spring'];
            }

            $rows[] = $row;
        }

        $got = $this->withRows($rows, function () {

            $out = [];

            foreach (['taggedSource', 'taggedMedium', 'taggedCampaign'] as $dim) {

                $rsm = $this->manager('pageViews', $dim);
                $rsm->setFilters( [ [ 'dimension' => 'pagePath', 'value' => '/tagged' ] ] );

                $rs = $rsm->getResults();

                $this->assertSame([], (array) $rs->errors, $dim);

                foreach ((array) $rs->resultsRows as $row) {
                    $out[$dim][(string) $row[$dim]['value']] = (int) $row['pageViews']['value'];
                }
            }

            return $out;
        });

        $this->assertSame([
            'taggedSource'   => ['newsletter' => 3],
            'taggedMedium'   => ['email' => 3],
            'taggedCampaign' => ['spring' => 3],
        ], $got);
    }

    /**
     * operatingSystemWithVersion is the name alone when the version is
     * absent (frozen agents store none), and the two with a space otherwise.
     */
    public function testOperatingSystemWithVersionDropsAnAbsentVersion(): void
    {

        $os = function (int $id, string $name, ?string $version): array {

            return [
                'id'             => $id,
                'event_type'     => 'page_view',
                'visitor_id'     => self::VISITOR + 30,
                'session_id'     => self::SESSION + 30,
                'prior_sessions' => 0,
                'page_path'      => '/os',
                'os'             => $name,
                'os_version'     => $version,
            ];
        };

        $got = $this->withRows([
            $os(909830, 'Windows', null),
            $os(909831, 'Windows', null),
            $os(909832, 'Android', '13'),
        ], function () {

            $rsm = $this->manager('eventCount', 'operatingSystemWithVersion');
            $rsm->setFilters( [ [ 'dimension' => 'pagePath', 'value' => '/os' ] ] );

            $rs = $rsm->getResults();

            $this->assertSame([], (array) $rs->errors);

            $out = [];

            foreach ((array) $rs->resultsRows as $row) {
                $out[(string) $row['operatingSystemWithVersion']['value']] = (int) $row['eventCount']['value'];
            }

            ksort($out);

            return $out;
        });

        $this->assertSame(['Android 13' => 1, 'Windows' => 2], $got);
    }

    /**
     * Precision rounds, and a ratio without one does not.
     *
     * Driven directly because the fixture's ratios divide exactly -- 4/2 and
     * 6/2 round to themselves, so a declared precision that was being ignored
     * would change none of them. A value that needs rounding is the only thing
     * that tests rounding.
     */
    public function testPrecisionRoundsAndItsAbsenceDoesNot(): void
    {
        $rounded = \OWA\Core\CoreAPI::metricFactory('base.configurableMetric', [
            'name' => 'zzRounded', 'label' => 'R', 'data_type' => 'decimal',
            'metric_type' => 'ratio', 'entity' => 'base.event',
            'numerator' => 'eventCount', 'denominator' => 'sessions', 'precision' => 2,
        ]);

        $this->assertSame(0.33, $rounded->computeRatio(1, 3));
        $this->assertSame(66.67, $rounded->computeRatio(200, 3));

        $exact = \OWA\Core\CoreAPI::metricFactory('base.configurableMetric', [
            'name' => 'zzExact', 'label' => 'E', 'data_type' => 'decimal',
            'metric_type' => 'ratio', 'entity' => 'base.event',
            'numerator' => 'eventCount', 'denominator' => 'sessions',
        ]);

        $this->assertEqualsWithDelta(1 / 3, $exact->computeRatio(1, 3), 0.0000001,
            'without a declared precision the division is not rounded at all');

        // And a zero numerator is an ordinary zero, not the absent case.
        $this->assertSame(0.0, $rounded->computeRatio(0, 3));
    }

    /**
     * A zero denominator is 0: a day with no sessions has a pages per session
     * of 0, as a trend's empty interval does, and the formatted value says so.
     */
    public function testAZeroDenominatorIsZero(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'sessions', 'pageViewsPerSession' ] );
        // A day the fixture wrote nothing on.
        $rsm->setTimePeriod('date_range', '20200101', '20200101');
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(5);

        $rs = $rsm->getResults();

        $this->assertSame(0, (int) $rs->aggregates['sessions']['value']);

        $this->assertSame(0, $rs->aggregates['pageViewsPerSession']['value']);
        $this->assertSame('0.00', (string) $rs->aggregates['pageViewsPerSession']['formatted_value']);
        $this->assertSame(0, (new \OWA\Core\Metric)->computeRatio(5, null), 'a missing denominator');
    }

    /**
     * The SORT is rendered in SQL, because it has to be.
     *
     * Computing the value in PHP and sorting that would order the page rather
     * than the result -- LIMIT is applied by the server, before PHP sees a row.
     */
    public function testARatioSortsInSqlRatherThanInPhp(): void
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'pageViewsPerSession' ] );
        $rsm->setDimensions( [ 'pagePath' ] );
        $rsm->setSort( [ [ 'name' => 'pageViewsPerSession', 'descending' => true ] ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(5);

        /*
         * Generating the set is what chooses the entity the children resolve
         * against; applySorts() is then called explicitly because the query
         * builder clears its parameters once it has produced a statement, so
         * there is nothing left to read afterwards.
         */
        $rsm->getResults();

        $sorts = new ReflectionMethod($rsm, 'applySorts');
        $sorts->invoke($rsm);

        $db = new ReflectionProperty(\OWA\Module\Base\Classes\ResultSetManager::class, 'db');

        $params = new ReflectionProperty(\OWA\Core\Db::class, '_sqlParams');

        $orderBy = (array) ($params->getValue($db->getValue($rsm))['orderby'] ?? []);

        $this->assertNotEmpty($orderBy, 'the sort never reached the query');

        $column = (string) $orderBy[0][0];

        /*
         * The division itself is in the ORDER BY -- not the metric's alias, and
         * not a value PHP computed afterwards.
         */
        $this->assertStringContainsString('NULLIF', $column,
            'a zero denominator must not be a division error in SQL');
        $this->assertStringStartsWith('round(COALESCE(', $column,
            'and sorts as the 0 the value is');

        $this->assertStringContainsString('COUNT', $column,
            "the children's own expressions must be rendered into the sort");

        $this->assertStringContainsString('round(', $column,
            'and the declared precision with them');

        $this->assertStringNotContainsString('pageViewsPerSession', $column,
            'sorting by the alias would sort on a column the query does not select');
    }

    /**
     * A segment selects the rows the report reads. Its conditions are bound
     * values in a subselect, and the statement that embeds it binds them.
     * Three rows of the fixture are on /two: two page views and the click.
     */
    public function testASegmentReportReadsOnlyTheSegmentsRows(): void
    {
        $rsm = $this->manager('eventCount', 'eventName');
        $rsm->setSegment( [ [ 'dimension' => 'pagePath', 'value' => '/two' ] ] );

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);
        $this->assertSame(3, (int) $rs->aggregates['eventCount']['value']);

        $byName = [];

        foreach ((array) $rs->resultsRows as $row) {

            $byName[$row['eventName']['value']] = (int) $row['eventCount']['value'];
        }

        ksort($byName);

        $this->assertSame(['click' => 1, 'page_view' => 2], $byName);
    }

    /** The site-to-Property lookup, which is what the binding rests on. */
    public function testThePropertyLookupAnswersAndRefuses(): void
    {
        $this->assertSame((string) self::PROPERTY, Cubes::propertyIdForSite(self::SITE));

        $this->assertSame('', Cubes::propertyIdForSite('owa-no-such-site-at-all'),
            'an unknown site has no Property, and says so rather than guessing');

        $this->assertSame('', Cubes::propertyIdForSite(''));
    }
}
