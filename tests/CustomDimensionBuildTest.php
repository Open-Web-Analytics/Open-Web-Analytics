<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Dimensions;

/**
 * A registered dimension, end to end: set on a beacon, stored as JSON, promoted
 * to a column, filled by a build.
 *
 * The DDL and the arithmetic are covered by CustomDimensionsTest. This runs the
 * real ALTER against a real cube and then the real build, because everything
 * interesting between the two is SQL: the JSON path, the clamp, the join that
 * only appears when something user-scoped is registered, and whether
 * EXCHANGE PARTITION still accepts the table afterwards.
 *
 * That last one is the reason this is worth its runtime. An instant ADD COLUMN
 * -- MySQL's default -- leaves row-format metadata that makes the swap fail
 * with error 1731, and it fails on the NEXT build rather than on the ALTER. A
 * test that only checked the column existed would pass against a cube that
 * could never publish again.
 */
final class CustomDimensionBuildTest extends TestCase
{
    const SITE     = 'owa-cd-build-site';
    const PROPERTY = 7775000000000001;

    const VISITOR = 7775100000000001;
    const SESSION = 8885100000000001;

    /** @var int */
    private $yyyymmdd;

    /** @var int microseconds */
    private $t0;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Custom dimension fixture',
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
            'name'        => 'Custom dimension fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        self::trimToToday();
    }

    /**
     * Leave the fixture cube ONE dated partition, and the catch-all.
     *
     * Every ALTER here is a full table rebuild, and the rebuild's cost is the
     * partition count: adding a column takes about 4.4s across 72 dated
     * partitions and 0.13s across one. Twenty-odd ALTERs
     * is the difference between two minutes and four seconds.
     *
     * Nothing in this file is about the lead's shape -- that is
     * EventEntityTest's and PartitionOperationsTest's -- and the one thing that
     * has to be real is that EXCHANGE PARTITION still accepts the table after a
     * registration, which needs one partition to swap into.
     */
    private static function trimToToday(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $today = date('Ymd');
        $drop  = [];

        // getPartitionSpans() never returns the catch-all, so pmax survives
        // this and the cube keeps somewhere to put a stray row.
        foreach ($db->getPartitionSpans(Cubes::tableFor(self::PROPERTY)) as $span) {

            if (!($span['start'] <= $today && $today < $span['less_than'])) {
                $drop[] = $span['name'];
            }
        }

        foreach (array_chunk($drop, 40) as $chunk) {
            $db->query(sprintf('ALTER TABLE %s DROP PARTITION %s',
                Cubes::tableFor(self::PROPERTY), implode(',', $chunk)));
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['base.event_raw', 'base.visitor_acquisition', 'base.site'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), $db->prepare(self::SITE)));
        }

        owa_test_remove_property(self::PROPERTY);

        $db->query(sprintf('DELETE FROM %s WHERE property_id = %d',
            \OWA\Core\CoreAPI::entityFactory('base.custom_dimension')->getTableName(), self::PROPERTY));

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this runs a real ALTER and build.');
        }

        $this->yyyymmdd = (int) date('Ymd');
        $this->t0       = (time() - 7200) * 1000000;

        $db = \OWA\Core\CoreAPI::dbSingleton();

        // Every registration this Property has, so each test starts from none
        // -- in ONE ALTER, because each one is a full rebuild of a
        // 73-partition table and doing them singly is most of this file's
        // runtime.
        // Read off the TABLE, not the registry: a registration whose ALTER was
        // refused names a column that is not there, and DROPping it fails.
        $columns = Dimensions::registeredColumnsOn($this->cube());

        if (Dimensions::forProperty(self::PROPERTY) || $columns) {
            $db->query(sprintf('DELETE FROM %s WHERE property_id = %d',
                \OWA\Core\CoreAPI::entityFactory('base.custom_dimension')->getTableName(),
                self::PROPERTY));

            if ($columns) {
                $this->assertTrue($db->alterColumnsRebuilding($this->cube(), [], $columns));
            }
        }

        // Deleted under it, so the registry reads this Property's afresh.
        \OWA\Module\Base\Classes\DimensionRegistry::forget(self::PROPERTY);

        foreach (['base.event_raw', 'base.visitor_acquisition'] as $entity) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), $db->prepare(self::SITE)));
        }
    }

    private function cube(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    /**
     * One raw row carrying `params`, plus a visitor store row carrying
     * `properties`.
     */
    private function seed(array $params, array $properties = []): void
    {
        $id = \OWA\Module\Base\Classes\V2Event::id(
            self::SITE, self::VISITOR, self::SESSION, $this->t0, 'page_view');

        $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $raw->setProperties([
            'id'            => $id,
            'event_type'    => 'page_view',
            'site_id'       => self::SITE,
            'visitor_id'    => self::VISITOR,
            'session_id'    => self::SESSION,
            'ts'            => $this->t0,
            'yyyymmdd'      => $this->yyyymmdd,
            'is_goal_event' => 0,
            'page_location' => 'https://example.test/p',
            'page_path'     => '/p',
            'page_title'    => 'P',
            'params'        => $params ? json_encode($params, JSON_UNESCAPED_UNICODE) : null,
        ]);

        $this->assertTrue($raw->create(), 'seeding owa_event_raw');

        $visitor = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $visitor->setProperties([
            'visitor_id' => self::VISITOR,
            'site_id'    => self::SITE,
            'acq_ts'     => $this->t0,
            'acq_source' => 'partner',
            'acq_medium' => 'referral',
            'last_seen'  => (int) substr((string) $this->yyyymmdd, 0, 6),
            'properties' => $properties ? json_encode($properties, JSON_UNESCAPED_UNICODE) : null,
        ]);

        $this->assertTrue($visitor->create(), 'seeding owa_visitor_acquisition');
    }

    private function rebuild(): void
    {
        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $spans   = $builder->partitions($this->yyyymmdd, $this->yyyymmdd);

        $this->assertNotEmpty($spans);

        foreach ($spans as $span) {
            $result = $builder->rebuild($span);

            $this->assertTrue($result['ok'], sprintf(
                'rebuild of %s failed (%s; the server said: %s). If the server said 1731, a '
              . 'column was added to the cube instantly and EXCHANGE PARTITION will refuse '
              . 'every build from now on.',
                $span['name'], $result['error'], \OWA\Core\CoreAPI::dbSingleton()->lastQueryError()));
        }
    }

    /**
     * Register AND apply, which is two steps now.
     *
     * Registering writes a row; the column arrives at a reconcile, because the
     * ALTER is a full table rebuild and cannot happen inside the request that
     * asked for it. Most tests here want the column, so this does both --
     * testAPendingRegistrationIsNotBuiltUntilItIsApplied is the one that does
     * not.
     */
    private function register(array $request): void
    {
        $this->record($request);
        $this->apply();
    }

    private function record(array $request): void
    {
        $result = Dimensions::register(self::PROPERTY, [$request]);

        $this->assertTrue($result['ok'], (string) $result['error']);
    }

    private function apply(): array
    {
        $result = Dimensions::reconcile(self::PROPERTY);

        $this->assertTrue($result['ok'], sprintf('%s (the server said: %s)',
            $result['error'], \OWA\Core\CoreAPI::dbSingleton()->lastQueryError()));

        return $result;
    }

    /** @return string[] filler columns still on the cube */
    private function fillerLeft(): array
    {
        return \OWA\Core\CoreAPI::dbSingleton()->listColumns($this->cube(), 'filler');
    }

    /** @return array the registration row, as stored */
    private function registration(string $key): array
    {
        foreach (Dimensions::forProperty(self::PROPERTY) as $row) {
            if ($row['dimension_key'] === $key) {
                return $row;
            }
        }

        $this->fail("no registration for $key");
    }

    /** @return array|false the one built row */
    private function built()
    {
        return \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT * FROM %s WHERE visitor_id = %d', $this->cube(), self::VISITOR));
    }

    public function testAnEventPropertyReachesItsColumn(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $this->assertSame('gold', $this->built()['cd_tier']);
    }

    /**
     * A user property reaches its column, and so does when it was set.
     *
     * The set time is not a dimension -- a microsecond value has one bucket per
     * event -- but it is the only thing that can answer "was this value already
     * in force at this event", because a cube row carries the visitor's CURRENT
     * value on every event of theirs, including events from before they set it.
     */
    public function testAUserPropertyReachesItsColumnWithItsSetTime(): void
    {
        $this->register(['key' => 'plan', 'scope' => 'user']);
        $this->seed([], ['plan' => ['v' => 'enterprise', 'ts' => $this->t0]]);
        $this->rebuild();

        $row = $this->built();

        $this->assertSame('enterprise', $row['cd_plan']);
        $this->assertSame((string) $this->t0, (string) $row['cd_plan_set_ts']);
        $this->assertLessThanOrEqual((int) $row['ts'], (int) $row['cd_plan_set_ts'],
            'and it is comparable with the event time, which is what it is for');
    }

    /** Nothing reads an unregistered key, however faithfully it was stored. */
    public function testAnUnregisteredKeyIsCollectedAndNotQueryable(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->seed(['tier' => 'gold', 'unregistered' => 'stored anyway']);
        $this->rebuild();

        $row = $this->built();

        $this->assertSame('gold', $row['cd_tier']);
        $this->assertArrayNotHasKey('cd_unregistered', $row);

        // But it IS in raw, which is what makes registering it later and
        // rebuilding bring it back.
        $raw = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT params FROM %s WHERE visitor_id = %d',
            \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName(), self::VISITOR));

        $this->assertStringContainsString('unregistered', (string) $raw['params']);
    }

    /**
     * REGISTERING LATE AND BACKFILLING WORKS. A registration that only applied
     * going forward would leave everything collected before it permanently
     * unreportable.
     */
    public function testAKeyRegisteredAFTERCollectionBackfillsFromRaw(): void
    {
        $this->seed(['late' => 'was here all along']);
        $this->rebuild();

        $this->assertArrayNotHasKey('cd_late', (array) $this->built());

        $this->register(['key' => 'late', 'scope' => 'event']);

        // The column exists now and is NULL until a build fills it.
        $this->assertNull($this->built()['cd_late'],
            'registering adds the column; it does not reach backwards on its own');

        $this->rebuild();

        $this->assertSame('was here all along', $this->built()['cd_late'],
            'a rebuild over the range is what backfills it');
    }

    /**
     * AN OVER-LONG VALUE IS CLAMPED, NOT FATAL.
     *
     * Under STRICT_ALL_TABLES an over-long value does not truncate -- it aborts
     * the whole INSERT ... SELECT, and the partition keeps its last good
     * contents. One site setting a long string must not be able to stop a
     * Property's cube being built, so the clamp is in the expression.
     */
    public function testAValueLongerThanItsColumnIsClampedRatherThanFailingTheBuild(): void
    {
        $this->register(['key' => 'sku', 'scope' => 'event']);
        $this->seed(['sku' => str_repeat('x', 400)]);
        $this->rebuild();

        $this->assertSame(Dimensions::DIMENSION_LENGTH,
            strlen((string) $this->built()['cd_sku']));
    }

    /**
     * A value that will not convert is NULL, not a failed build.
     *
     * The declared type is the cube's decision and the JSON is the site's, so
     * they can disagree on any beacon. On 8.4, JSON_VALUE with
     * RETURNING answers NULL on a conversion error rather than raising one.
     */
    public function testANonNumericValueForANumericDimensionIsNull(): void
    {
        $this->register(['key' => 'qty', 'scope' => 'event', 'type' => 'integer']);
        $this->seed(['qty' => 'not a number']);
        $this->rebuild();

        $this->assertNull($this->built()['cd_qty']);
    }

    public function testANumberReachesANumericColumnAsANumber(): void
    {
        $this->register(['key' => 'qty', 'scope' => 'event', 'type' => 'integer']);
        $this->seed(['qty' => 42]);
        $this->rebuild();

        $this->assertSame(42, (int) $this->built()['cd_qty']);
    }

    /** A row that set nothing gets NULL, and does not fail the partition. */
    public function testARowCarryingNoPropertiesAtAllGetsNull(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->register(['key' => 'plan', 'scope' => 'user']);
        $this->seed([]);
        $this->rebuild();

        $row = $this->built();

        $this->assertNull($row['cd_tier']);
        $this->assertNull($row['cd_plan']);
        $this->assertNull($row['cd_plan_set_ts']);
    }

    /**
     * THE CUBE CAN STILL PUBLISH AFTER A REGISTRATION AND AFTER A DROP.
     *
     * The swap is what an instant column breaks, and it breaks on the build
     * after the ALTER rather than on the ALTER. Both directions are pinned to
     * ALGORITHM=INPLACE for this reason, and this is the assertion that would
     * catch either one being unpinned.
     */
    public function testTheSwapSurvivesBothTheAddAndTheDrop(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->register(['key' => 'plan', 'scope' => 'user']);
        $this->seed(['tier' => 'gold'], ['plan' => ['v' => 'pro', 'ts' => $this->t0]]);

        $this->rebuild();

        $this->assertSame('gold', $this->built()['cd_tier']);

        $result = Dimensions::deregister(self::PROPERTY, 'plan');

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame(['cd_plan', 'cd_plan_set_ts'], $result['columns']);

        $this->apply();

        // The build that would fail with 1731 if either ALTER had been instant.
        $this->rebuild();

        $row = $this->built();

        $this->assertSame('gold', $row['cd_tier']);
        $this->assertArrayNotHasKey('cd_plan', $row, 'the column went with the registration');
    }

    /**
     * THE VISITOR JOIN IS DEMAND-DRIVEN, and a registration is what can demand it.
     *
     * Asserted on the statement rather than the result, because the point is
     * what the build does NOT do: a cube with nothing user-scoped registered
     * must not pay for the visitor join on account of custom dimensions.
     */
    public function testAUserScopedRegistrationIsWhatAddsTheVisitorJoin(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);

        $event_only = $this->statement();

        $this->assertStringContainsString('r.params', $event_only);

        $this->register(['key' => 'plan', 'scope' => 'user']);

        $this->assertStringContainsString('v.properties', $this->statement(),
            'the user-scoped one reads the visitor store');
    }

    /** The composed statement for today's partition, without running it. */
    private function statement(): string
    {
        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $spans   = $builder->partitions($this->yyyymmdd, $this->yyyymmdd);

        return (string) $builder->rebuild($spans[0], true)['sql'];
    }

    /**
     * A PENDING REGISTRATION DOES NOT BREAK THE BUILD.
     *
     * This is the whole risk of deferring the DDL. The registry now names a
     * column the table does not have, and a build that trusted the registry
     * would put that name in its INSERT and fail with "Unknown column in field
     * list" -- one Property's entire cube stopping because somebody registered
     * a dimension a few minutes ago. So the build fills the intersection of
     * what is registered and what exists.
     */
    public function testAPendingRegistrationIsNotBuiltUntilItIsApplied(): void
    {
        $this->record(['key' => 'later', 'scope' => 'event']);
        $this->seed(['later' => 'value']);

        $this->assertSame('pending', $this->registration('later')['state']);

        // The build has to survive this, and produce rows.
        $this->rebuild();

        $row = $this->built();

        $this->assertNotEmpty($row, 'the partition still built');
        $this->assertArrayNotHasKey('cd_later', $row, 'and the column is not there yet');

        $this->apply();

        $this->assertSame('applied', $this->registration('later')['state']);

        $this->rebuild();

        $this->assertSame('value', $this->built()['cd_later']);
    }

    /**
     * A DE-REGISTERED COLUMN IS INERT BEFORE IT IS DROPPED.
     *
     * The other half of the same window: the row is gone and the column is
     * still there. A build must simply stop filling it rather than failing, so
     * that the drop can wait for a moment when something holds the cube's lock.
     */
    public function testADeregisteredColumnStopsBeingFilledBeforeItIsDropped(): void
    {
        $this->register(['key' => 'going', 'scope' => 'event']);
        $this->seed(['going' => 'value']);
        $this->rebuild();

        $this->assertSame('value', $this->built()['cd_going']);

        Dimensions::deregister(self::PROPERTY, 'going');

        // Still on the table, no longer in the registry.
        $this->assertContains('cd_going', Dimensions::registeredColumnsOn($this->cube()));

        $this->rebuild();

        $row = $this->built();

        $this->assertNotEmpty($row, 'the build survives a column nothing names');
        $this->assertNull($row['cd_going'], 'and stops filling it');

        $this->apply();

        $this->assertNotContains('cd_going', Dimensions::registeredColumnsOn($this->cube()));
    }

    /**
     * ONE ALTER CARRIES THE ADDS AND THE DROPS TOGETHER.
     *
     * On a 73-partition cube, one added column, two added, and one added with one
     * dropped each take about 4.2s. The rebuild is the cost and the clause count
     * is not, which is why changes accumulate rather than apply as each arrives.
     */
    public function testOneReconcileAppliesEverythingThatAccumulated(): void
    {
        $this->register(['key' => 'old', 'scope' => 'event']);

        Dimensions::deregister(self::PROPERTY, 'old');
        $this->record(['key' => 'new1', 'scope' => 'event']);
        $this->record(['key' => 'new2', 'scope' => 'event']);

        $result = $this->apply();

        $this->assertSame(['cd_new1', 'cd_new2'], $result['added']);
        $this->assertSame(['cd_old'], $result['dropped']);
        $this->assertTrue($result['changed']);

        // And a second one has nothing left to do, so a frequent job is free.
        $again = $this->apply();

        $this->assertFalse($again['changed']);
        $this->assertSame([], $again['added']);
        $this->assertSame([], $again['dropped']);
    }

    /**
     * AN ALTER THE SERVER REFUSES MARKS THE REGISTRATION AND SPARES THE BUILD.
     *
     * Nothing predicts whether a column will fit -- MySQL enforces its own row
     * limit and refusing to duplicate that arithmetic is deliberate (see
     * CustomDimensionsTest::testTheRowSizeIsLeftToTheServer). So the case that
     * has to work is the one where the server says no, and what matters is that
     * a Property does not lose its reporting over it.
     *
     * Provoked by padding the cube until one more column will not fit, which
     * takes a deliberate act: twenty dimensions need 4,020 bytes of the
     * 12,509 a cube leaves.
     */
    public function testAnAlterTheServerRefusesIsRecordedAndDoesNotBreakTheBuild(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        /*
         * Fill the row by ASKING rather than by arithmetic, which is the same
         * rule the code under test follows: add filler columns until the server
         * refuses one, and the row is then provably full whatever the cube's
         * shape has become since this was written.
         */
        $filler = [];
        $batch  = 32;

        // Halve the batch whenever one is refused, down to a single column, so
        // this converges on "full" from whatever headroom the cube has here
        // rather than assuming a number. A server whose charset spends more
        // bytes per character leaves far less room, and asserting a fixed first
        // batch fits is the assumption this exists to avoid making.
        while ($batch >= 1 && count($filler) < 400) {
            $add = [];

            for ($i = 0; $i < $batch; $i++) {
                $add['filler' . (count($filler) + $i)] = 'VARCHAR(64) NULL';
            }

            if ($db->alterColumnsRebuilding($this->cube(), $add)) {
                $filler += $add;
                continue;
            }

            $batch = (int) ($batch / 2);
        }

        // The filler comes off whatever happens here: left on, the cube has no
        // room for the columns every later test in this file registers.
        try {
            $this->assertLessThan(400, count($filler),
                'the server should have refused before we ran out of patience');

            $result = Dimensions::register(self::PROPERTY, [['key' => 'doomed', 'scope' => 'event']]);

            $this->assertTrue($result['ok'], 'registering is a write and still succeeds');

            $reconciled = Dimensions::reconcile(self::PROPERTY);

            $this->assertFalse($reconciled['ok']);
            $this->assertNotEmpty($reconciled['skipped']);
            $this->assertStringContainsString('1118', reset($reconciled['skipped']),
                'and names the error an operator will actually see');

            $this->assertSame('failed', $this->registration('doomed')['state']);
            $this->assertNotEmpty($this->registration('doomed')['state_message'],
                'with the reason, because whoever registered it is long gone');

            // The cube still builds. One refused registration must not cost a
            // Property its reporting.
            $this->seed(['doomed' => 'x']);
            $this->rebuild();

            $this->assertNotEmpty($this->built());
        } finally {
            // Not asserted: a failure here would replace the one that matters.
            if ($filler) {
                $db->alterColumnsRebuilding($this->cube(), [], array_keys($filler));
            }
        }

        $this->assertSame([], $this->fillerLeft(), 'the filler came off');
    }

    /**
     * An APPLIED registration names a column that is really there.
     *
     * The state is written from what the table shows rather than from what the
     * ALTER was asked to do, so it can never claim more than the cube can back
     * up.
     */
    public function testEveryAppliedRegistrationNamesAColumnThatExists(): void
    {
        $this->register(['key' => 'plan', 'scope' => 'user']);

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $present = [];

        foreach ((array) $db->get_results(sprintf(
                "SHOW COLUMNS FROM %s LIKE 'cd\\_%%'", $this->cube())) as $row) {
            $present[] = reset($row);
        }

        foreach (Dimensions::forProperty(self::PROPERTY) as $row) {
            foreach (array_keys(Dimensions::columnsOf($row)) as $column) {
                $this->assertContains($column, $present, $column);
            }
        }
    }

    // ---- reporting on it --------------------------------------------------

    /** dimension value => pageViews for today, from a real query. */
    private function report(string $dimension, array $filters = [], bool $bySite = false)
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'pageViews' ] );
        $rsm->setDimensions( [ $dimension ] );
        $rsm->setTimePeriod('date_range', (string) $this->yyyymmdd, (string) $this->yyyymmdd);

        if ($bySite) {
            $rsm->setSiteId(self::SITE);
        } else {
            $rsm->setPropertyId((string) self::PROPERTY);
        }

        owa_test_set_filters($rsm, $filters);

        return $rsm->getResults();
    }

    /**
     * A registered dimension is a dimension of its Property's reports.
     *
     * The column existed and a build filled it, but nothing named cd_ columns
     * in the dimension registry, so the query a report runs was refused with
     * "cd_tier is not a registered dimension" while the screen said
     * Reportable.
     */
    public function testAnAppliedDimensionCanBeGroupedAndFilteredBy(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $rs = $this->report('cd_tier', [['dimension' => 'cd_tier', 'value' => 'gold']]);

        $this->assertSame([], (array) $rs->errors);

        $rows = $rs->getResultsRows();

        $this->assertCount(1, $rows);
        $this->assertSame('gold', (string) $rows[0]['cd_tier']['value']);
        $this->assertSame(1, (int) $rows[0]['pageViews']['value']);

        $this->assertSame([], (array) $this->report('cd_tier', [['dimension' => 'cd_tier', 'value' => 'silver']])->getResultsRows(),
            'a constraint on it is applied, not dropped');
    }

    /** The grid's picker reads related dimensions, and offers it under custom. */
    public function testTheReportOffersItInThePicker(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event', 'label' => 'Tier']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $custom = array_column((array) ($this->report('cd_tier')->relatedDimensions['custom'] ?? []), null, 'name');

        $this->assertArrayHasKey('cd_tier', $custom);
        $this->assertSame(['name' => 'cd_tier', 'label' => 'Tier', 'description' => 'Custom dimension: the event property "tier".',
            'group_label' => 'Custom', 'data_type' => 'string'], $custom['cd_tier'], 'with what the chooser shows');
    }

    /** A query naming the Profile resolves its Property's dimensions too. */
    public function testAQueryBySiteIdResolvesItsPropertysDimensions(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $rs = $this->report('cd_tier', '', true);

        $this->assertSame([], (array) $rs->errors);
        $this->assertSame('gold', (string) $rs->getResultsRows()[0]['cd_tier']['value']);
    }

    /**
     * Only the named Property's, and only applied ones.
     *
     * Another Property's cube has no cd_tier column, and MySQL's refusal of
     * an unknown column is swallowed, so the name must not validate there. A
     * pending registration has no column yet either.
     */
    public function testItIsADimensionOnlyOfItsPropertyAndOnlyOnceApplied(): void
    {
        $this->record(['key' => 'late', 'scope' => 'event']);
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->record(['key' => 'later', 'scope' => 'event']);

        $dimensions = \OWA\Core\CoreAPI::getAllDimensions(null, self::PROPERTY);

        $this->assertArrayHasKey('cd_tier', $dimensions);
        $this->assertArrayHasKey('cd_late', $dimensions, 'applied by the same reconcile');
        $this->assertArrayNotHasKey('cd_later', $dimensions, 'pending');
        $this->assertArrayNotHasKey('cd_tier_set_ts', $dimensions);

        $this->assertArrayNotHasKey('cd_tier', \OWA\Core\CoreAPI::getAllDimensions(null, self::PROPERTY + 1),
            "another Property's are not its");
        $this->assertArrayNotHasKey('cd_tier', \OWA\Core\CoreAPI::getAllDimensions(),
            'nor are they among the modules\' dimensions');
    }

    /**
     * Applied and de-registered within one process: the registry follows,
     * though it memoises a Property's dimensions.
     */
    public function testTheRegistryFollowsARegistrationAppliedOrRemovedInTheSameProcess(): void
    {
        $registry = \OWA\Module\Base\Classes\DimensionRegistry::class;

        $this->assertFalse($registry::forProperty(self::PROPERTY)->has('cd_tier'));

        $this->register(['key' => 'tier', 'scope' => 'event']);

        $this->assertTrue($registry::forProperty(self::PROPERTY)->has('cd_tier'), 'applied');

        $this->assertTrue(Dimensions::deregister(self::PROPERTY, 'tier')['ok']);

        $this->assertFalse($registry::forProperty(self::PROPERTY)->has('cd_tier'), 'removed');
    }

    /**
     * A segment selects on one, and the segment filter offers it.
     *
     * DimensionRegistryTest has the other side: another Property's refused.
     */
    public function testASegmentSelectsOnIt(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event', 'label' => 'Tier']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $day = (string) $this->yyyymmdd;

        $segment = new \OWA\Module\Base\Classes\ReportSegment(self::PROPERTY, 'date_range', $day, $day,
            ['dimensionFilters' => [['dimension' => 'cd_tier', 'value' => 'gold']]]);

        $this->assertSame([(string) self::VISITOR], array_map('strval', (array) $segment->subjects('visitor')),
            (string) $segment->getError());

        $none = new \OWA\Module\Base\Classes\ReportSegment(self::PROPERTY, 'date_range', $day, $day,
            ['dimensionFilters' => [['dimension' => 'cd_tier', 'value' => 'silver']]]);

        $this->assertSame([], $none->subjects('visitor'));
        $this->assertNull($none->getError(), 'matched nobody, not refused');

        $this->assertContains('cd_tier',
            array_column((array) ($segment->options()['dimensions']['custom'] ?? []), 'name'));
    }

    /**
     * A REST query of the Profile groups and filters by one, the names checked
     * before its siteId filter is set. Its segment is checked the same way
     * (DimensionRegistryTest).
     */
    public function testARestQueryGroupsFiltersAndSegmentsByIt(): void
    {
        $this->register(['key' => 'tier', 'scope' => 'event']);
        $this->seed(['tier' => 'gold']);
        $this->rebuild();

        $day = (string) $this->yyyymmdd;

        $runner = new \OWA\Module\Base\Classes\ReportQueryRunner([
            'metrics'     => [ 'pageViews' ],
            'dimensions'  => [ 'cd_tier' ],
            'siteId'      => self::SITE,
            'period'      => 'date_range',
            'startDate'   => $day,
            'endDate'     => $day,
        ]);
        $runner->setFilters([['dimension' => 'cd_tier', 'value' => 'gold']]);
        $rs = $runner->getResultSet();

        $this->assertSame([], (array) $rs->request_errors);
        $this->assertSame('gold', (string) $rs->getResultsRows()[0]['cd_tier']['value']);
    }

    /** Its registry entry: what the query engine and the pickers read. */
    public function testItsEntryIsAColumnReadOfTheCube(): void
    {
        $this->assertSame([
            'family'           => 'custom',
            'name'             => 'cd_plan',
            'entity'           => 'base.event',
            'column'           => 'cd_plan',
            'label'            => 'plan',
            'description'      => 'Custom dimension: the visitor property "plan".',
            'foreign_key_name' => '',
            'data_type'        => 'integer',
            'denormalized'     => true,
        ], Dimensions::asDimension([
            'dimension_key' => 'plan', 'column_name' => 'cd_plan', 'label' => '',
            'scope' => 'user', 'data_type' => 'integer',
        ]));
    }

    protected function tearDown(): void
    {
        \OWA\Module\Base\Classes\DimensionRegistry::forget();
    }
}
