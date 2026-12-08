<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

/**
 * A build, end to end: raw rows in, cube rows out of one Property's cube.
 *
 * THE FIXTURE OWNS A PROPERTY. There is no owa_event -- a cube belongs to a
 * Property and holds the rows of that Property's profiles -- so the fixture
 * creates a Property, a profile under it, and the cube, and drops all three
 * afterwards. That also makes the site filter testable: raw is shared, and
 * everything else in it has to stay out of this cube.
 *
 * Runs the real statement and the real swap against the configured database,
 * because every interesting part of this is SQL -- the window frames, the
 * classifier, the join to the visitor store -- and none of it can be asserted
 * by reading PHP.
 *
 * THE FIXTURE IS ASYMMETRIC ON PURPOSE. Three visitors that differ in what they
 * arrived with and in whether the visitor store knows them, and one session
 * still running. A fixture where every row carries the same shape passes
 * against a statement that stamps one row's values onto all of them.
 *
 * It rebuilds a whole partition, which is the unit the swap works in, so the
 * fixture rows are removed and the partition rebuilt again in tearDown.
 */
final class CubeBuildTest extends TestCase
{
    /** Visitors, sessions and events of the fixture, all numeric ids. */
    const SITE = 'owa-denorm-test-site';

    /** A second profile of the SAME Property: its rows belong in the same cube. */
    const OTHER_SITE = 'owa-denorm-other-site';

    /** A profile of a DIFFERENT Property: its rows must stay out of it. */
    const FOREIGN_SITE = 'owa-denorm-foreign-site';

    /** The Property the fixture's cube belongs to, and the one beside it. */
    const PROPERTY         = 7779000000000001;
    const FOREIGN_PROPERTY = 7779000000000002;

    const VISITOR_TAGGED  = 7771000000000001;
    const VISITOR_REFERRED = 7771000000000002;
    const VISITOR_DIRECT  = 7771000000000003;
    const VISITOR_OPEN    = 7771000000000004;
    const VISITOR_LONG_REF = 7771000000000005;
    const VISITOR_LONG_HOST = 7771000000000006;
    const VISITOR_SEARCHER  = 7771000000000007;
    const VISITOR_TAGGED_SEARCH = 7771000000000008;
    /** Its events arrive in the wrong order; event_seq says the right one. */
    const VISITOR_LATE_BEACON    = 7771000000000014;

    /** Its newest ARRIVAL is not its last event by sequence. */
    const VISITOR_OPEN_LATE      = 7771000000000016;

    /** A session spanning a tracker upgrade: some rows sequenced, some not. */
    const VISITOR_MIXED_SEQ      = 7771000000000015;

    const VISITOR_FIRST_SESSION  = 7771000000000012;
    const VISITOR_RETURNING      = 7771000000000013;
    const VISITOR_SECOND_PROFILE = 7771000000000010;
    const VISITOR_FOREIGN        = 7771000000000011;

    /** @var array id => row, as seeded */
    private $seeded = [];

    /** @var int */
    private $yyyymmdd;

    /**
     * The fixture's clock, fixed once per test.
     *
     * An event id is derived from its ts, so a helper calling time() again
     * would compute a different id the moment the second ticked over -- and
     * look up a row that was never seeded.
     *
     * @var int microseconds, two hours ago, so the seeded sessions read closed
     */
    private $t0;

    /** @var int microseconds, now: a session still inside the idle timeout */
    private $t_open;

    /**
     * The Property, its profiles and its cube: made ONCE for the whole class.
     *
     * Creating a cube is seventy-odd partitions and about 2.7 seconds. Per test
     * that was 26 creates and 26 drops -- most of the file's runtime spent on
     * DDL that no test is about. What each test does need is its own rows, and
     * a rebuild REPLACES a partition, so re-seeding and rebuilding gives every
     * test a clean cube without the table going anywhere.
     */
    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();
        self::seedProperty();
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
            $this->markTestSkipped('OWA database not reachable; skipping cube build test.');
        }

        $this->yyyymmdd = (int) date('Ymd');
        $this->t0       = (time() - 7200) * 1000000;
        $this->t_open   = time() * 1000000;

        self::clearRows();
        $this->seedRaw();
        $this->seedVisitorStore();
        $this->rebuild();
    }

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::clearRows();

        // The cube stays, holding what raw now says, which is nothing of ours.
        $this->rebuild();
    }

    /** The fixture's rows in the two shared tables. */
    private static function clearRows(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ([self::SITE, self::OTHER_SITE, self::FOREIGN_SITE] as $site) {
            foreach (['base.event_raw', 'base.visitor_acquisition'] as $entity) {
                $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                    \OWA\Core\CoreAPI::entityFactory($entity)->getTableName(), $db->prepare($site)));
            }
        }
    }

    /**
     * Everything the fixture makes, in any order it may be in.
     *
     * Run before seeding as well as after, so a crashed run does not leave the
     * next one failing on a duplicate key or an existing table.
     */
    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        self::clearRows();

        foreach ([self::SITE, self::OTHER_SITE, self::FOREIGN_SITE] as $site) {
            $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
                \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), $db->prepare($site)));
        }

        foreach ([self::PROPERTY, self::FOREIGN_PROPERTY] as $property_id) {
            owa_test_remove_property($property_id);

            // The cube goes with the Property, and so do its working tables.
            // One per Property means a fixture that leaves its own behind
            // leaves seventy partitions on the developer's installation.
            $cube = \OWA\Module\Base\Classes\Cube\Cubes::tableFor($property_id);

            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                $db->query(sprintf('DROP TABLE IF EXISTS %s%s', $cube, $suffix));
            }
        }
    }

    /**
     * Two Properties: the fixture's, with two profiles, and one beside it.
     *
     * Both halves are the point. Raw is shared and the cubes are not, so a
     * build has to take every profile of ITS Property -- which is why there are
     * two -- and nothing from any other, which is why there is a second
     * Property whose rows sit in the same partition of raw.
     */
    private static function seedProperty(): void
    {
        foreach ([
            self::PROPERTY         => [self::SITE, self::OTHER_SITE],
            self::FOREIGN_PROPERTY => [self::FOREIGN_SITE],
        ] as $property_id => $sites) {

            $property = \OWA\Core\CoreAPI::entityFactory('base.property');
            $property->setProperties([
                'id'            => $property_id,
                'name'          => 'Cube build fixture',
                'domain'        => owa_test_property_domain($property_id),
                'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
                'creation_date' => time(),
            ]);

            if (!$property->create()) {
                throw new \RuntimeException('seeding owa_property failed');
            }

            foreach ($sites as $i => $site_id) {
                $site = \OWA\Core\CoreAPI::entityFactory('base.site');
                $site->setProperties([
                    // A profile's primary key is `id`; site_id is the string
                    // the beacon quotes. Derived from the Property's, and from
                    // the position under it, so a crashed run leaves nothing
                    // for the next one to collide with.
                    'id'          => $property_id * 10 + $i,
                    'site_id'     => $site_id,
                    'property_id' => $property_id,
                    // Named apart, so a build stamping one Profile's name on
                    // every row is visible.
                    'name'        => 'Cube build fixture profile ' . $site_id,
                    'domain'      => 'example.test',
                ]);

                if (!$site->create()) {
                    throw new \RuntimeException('seeding owa_site failed');
                }
            }
        }

        if (!\OWA\Module\Base\Classes\Cube\Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture Property\'s cube failed');
        }

        // Day partitions for the days counted back from today, on any date.
        owa_test_daily_partitions(\OWA\Module\Base\Classes\Cube\Cubes::tableFor(self::PROPERTY),
            (int) date('Ymd', strtotime('-7 days')));
    }

    private function table(string $entity): string
    {
        return \OWA\Core\CoreAPI::entityFactory($entity)->getTableName();
    }

    /** The fixture Property's cube. */
    private function cube(): string
    {
        return \OWA\Module\Base\Classes\Cube\Cubes::tableFor(self::PROPERTY);
    }

    private function seedRaw(): void
    {
        $t = $this->t0;

        // A tagged arrival, three events, one session. Only the landing event
        // carries tags -- which is the whole reason a build exists.
        $this->seed('page_view', self::VISITOR_TAGGED, 8881000000000001, $t, [
            'page_location'   => 'https://example.test/landing?utm_source=newsletter',
            'page_path'       => '/landing',
            'page_query'      => 'utm_source=newsletter',
            'page_title'      => 'Landing',
            'tagged_source'   => 'newsletter',
            'tagged_medium'   => 'email',
            'tagged_campaign' => 'spring',
            'tagged_ad'       => 'banner-a',
        ]);

        $this->seed('page_view', self::VISITOR_TAGGED, 8881000000000001, $t + 60000000, [
            'page_location' => 'https://example.test/two',
            'page_path'     => '/two',
            'page_title'    => 'Two',
        ]);

        $this->seed('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000, [
            'page_location' => 'https://example.test/two',
            'page_path'     => '/two',
            'page_title'    => 'Two',
        ]);

        // No tags, a search engine referrer, and no row in the visitor store.
        $this->seed('page_view', self::VISITOR_REFERRED, 8881000000000002, $t, [
            'page_location' => 'https://example.test/from-search',
            'page_path'     => '/from-search',
            'page_title'    => 'From search',
            'referer_url'   => 'https://www.google.com/search?q=web+analytics',
            // As deriveRefererHost() stores it: the host as it arrived.
            'referer_host'  => 'www.google.com',
            // No referer_query: modern engines send the host and nothing else,
            // which is the case the fallback has to answer NULL for.
        ]);

        // Nothing at all: no tags, no referrer.
        $this->seed('page_view', self::VISITOR_DIRECT, 8881000000000003, $t, [
            'page_location' => 'https://example.test/direct',
            'page_path'     => '/direct',
            'page_title'    => 'Direct',
        ]);

        // A referrer that is not a URL at all: no scheme, so there is no host
        // in it to read.
        $this->seed('page_view', self::VISITOR_LONG_REF, 8881000000000005, $t, [
            'page_location' => 'https://example.test/long-referrer',
            'page_path'     => '/long-referrer',
            'page_title'    => 'Long referrer',
            // No scheme, so V2Event::parseUrl() finds no host and ingest
            // stores NULL. A build must answer direct, not invent a source.
            'referer_url'   => str_repeat('a', 900),
        ]);

        // A syntactically plausible host, longer than a domain name may be.
        $this->seed('page_view', self::VISITOR_LONG_HOST, 8881000000000006, $t, [
            'page_location' => 'https://example.test/long-host',
            'page_path'     => '/long-host',
            'page_title'    => 'Long host',
            // parse_url() calls this a host; it is longer than a domain name
            // may be, so parseUrl() refuses it and ingest stores NULL.
            'referer_url'   => 'https://' . str_repeat('b', 300) . '/x',
        ]);

        // An engine that still puts the term in its referrer, as Yandex does.
        $this->seed('page_view', self::VISITOR_SEARCHER, 8881000000000007, $t, [
            'page_location' => 'https://example.test/found',
            'page_path'     => '/found',
            'page_title'    => 'Found',
            // Cyrillic, as a Yandex query mostly is: the computed table it is
            // written to must hold more than Latin-1.
            'referer_url'   => 'https://yandex.ru/search/?text=%D0%B2%D0%B5%D0%B1+%D0%B0%D0%BD%D0%B0%D0%BB%D0%B8%D1%82%D0%B8%D0%BA%D0%B0',
            'referer_host'  => 'yandex.ru',
            'referer_query' => 'text=%D0%B2%D0%B5%D0%B1+%D0%B0%D0%BD%D0%B0%D0%BB%D0%B8%D1%82%D0%B8%D0%BA%D0%B0',
        ]);

        // A tagged arrival that ALSO has an engine query. The tag wins: a
        // compute step fills, it never overwrites.
        $this->seed('page_view', self::VISITOR_TAGGED_SEARCH, 8881000000000008, $t, [
            'page_location'       => 'https://example.test/both',
            'page_path'           => '/both',
            'page_title'          => 'Both',
            'referer_url'         => 'https://yandex.ru/search/?text=from+the+referrer',
            'referer_host'        => 'yandex.ru',
            'referer_query'       => 'text=from+the+referrer',
            'tagged_search_terms' => 'from the tag',
        ]);

        // Still inside the idle timeout, so its last event is not an exit yet.
        $this->seed('page_view', self::VISITOR_OPEN, 8881000000000004, $this->t_open, [
            'page_location' => 'https://example.test/open',
            'page_path'     => '/open',
            'page_title'    => 'Open',
        ]);

        // The two new_vs_returning cases that have an answer. Every other row
        // in this fixture leaves prior_sessions unset, which is the third.
        $this->seed('page_view', self::VISITOR_FIRST_SESSION, 8881000000000012, $t, [
            'page_location'  => 'https://example.test/first',
            'page_path'      => '/first',
            'page_title'     => 'First',
            'prior_sessions' => 0,
        ]);

        $this->seed('page_view', self::VISITOR_RETURNING, 8881000000000013, $t, [
            'page_location'  => 'https://example.test/again',
            'page_path'      => '/again',
            'page_title'     => 'Again',
            'prior_sessions' => 4,
        ]);

        /*
         * A session whose beacons ARRIVE in the wrong order.
         *
         * Two page views. /second happened second -- event_seq 2 says so -- but
         * its beacon was deferred and reached the edge FIRST, so /second holds
         * the EARLIER ts. Sorting on ts alone therefore makes /first the
         * session's last event and stamps is_exit on it, which is the bug.
         */
        $this->seed('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t, [
            'page_location' => 'https://example.test/second',
            'page_path'     => '/second',
            'page_title'    => 'Second',
            'event_seq'     => 2,
        ]);

        $this->seed('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t + 30000000, [
            'page_location' => 'https://example.test/first',
            'page_path'     => '/first',
            'page_title'    => 'First',
            'event_seq'     => 1,
        ]);

        /*
         * A session that spans a tracker upgrade: its first beacon went out
         * before event_seq existed and carries none, the next two carry 1 and
         * 2. The un-sequenced row must sort FIRST -- it arrived first and
         * nothing says otherwise -- so the exit is still the highest sequence.
         * Coalescing a missing sequence to anything ABOVE a real position would
         * hand the exit to the oldest event in the session.
         */
        $this->seed('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t, [
            'page_location' => 'https://example.test/pre-upgrade',
            'page_path'     => '/pre-upgrade',
            'page_title'    => 'Pre upgrade',
        ]);

        $this->seed('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t + 10000000, [
            'page_location' => 'https://example.test/mid',
            'page_path'     => '/mid',
            'page_title'    => 'Mid',
            'event_seq'     => 1,
        ]);

        $this->seed('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t + 20000000, [
            'page_location' => 'https://example.test/last',
            'page_path'     => '/last',
            'page_title'    => 'Last',
            'event_seq'     => 2,
        ]);

        /*
         * Still OPEN, but its last event by sequence is old.
         *
         * seq 2 happened long ago; seq 1's beacon was deferred and only just
         * arrived, so the session's most recent ARRIVAL is inside the idle
         * window even though its final event is not. The idle test must read
         * the newest arrival -- MAX(ts) -- and leave the session open. Reading
         * the ts of the last event BY SEQUENCE would call it closed and stamp
         * an exit on a session that received a beacon seconds ago.
         */
        $this->seed('page_view', self::VISITOR_OPEN_LATE, 8881000000000016, $t, [
            'page_location' => 'https://example.test/open-late-end',
            'page_path'     => '/open-late-end',
            'page_title'    => 'Open late end',
            'event_seq'     => 2,
        ]);

        $this->seed('page_view', self::VISITOR_OPEN_LATE, 8881000000000016, $this->t_open, [
            'page_location' => 'https://example.test/open-late-start',
            'page_path'     => '/open-late-start',
            'page_title'    => 'Open late start',
            'event_seq'     => 1,
        ]);

        // The SAME Property's second profile. Its rows belong in this cube.
        $this->seed('page_view', self::VISITOR_SECOND_PROFILE, 8881000000000010, $t, [
            'page_location' => 'https://example.test/second-profile',
            'page_path'     => '/second-profile',
            'page_title'    => 'Second profile',
        ], self::OTHER_SITE);

        // A DIFFERENT Property's, in the same partition of the same raw table.
        // Its rows must not reach this cube.
        $this->seed('page_view', self::VISITOR_FOREIGN, 8881000000000011, $t, [
            'page_location' => 'https://example.test/foreign',
            'page_path'     => '/foreign',
            'page_title'    => 'Foreign',
        ], self::FOREIGN_SITE);
    }

    /**
     * One raw row, with the id a build will find it under.
     */
    private function seed(string $type, int $visitor, int $session, int $ts, array $row,
                          string $site = self::SITE): void
    {
        $id = \OWA\Module\Base\Classes\V2Event::id($site, $visitor, $session, $ts, $type);

        $row += [
            'id'            => $id,
            'event_type'    => $type,
            'site_id'       => $site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'ts'            => $ts,
            'yyyymmdd'      => $this->yyyymmdd,
            'is_goal_event' => 0,
        ];

        $entity = \OWA\Core\CoreAPI::entityFactory('base.event_raw');
        $entity->setProperties($row);

        $this->assertTrue($entity->create(), 'seeding owa_event_raw');

        $this->seeded[$id] = $row;
    }

    /**
     * An acquisition for the tagged visitor only. The others have no row, which
     * is what the sentinel is for.
     */
    private function seedVisitorStore(): void
    {
        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id'   => self::VISITOR_TAGGED,
            'site_id'      => self::SITE,
            'acq_source'   => 'partner-site',
            'acq_medium'   => 'referral',
            'acq_campaign' => 'launch',
            'acq_ad'       => 'tile-b',
            'acq_referer_host' => null,
            'acq_ts'       => $this->t0,
            'last_seen'    => (int) substr((string) $this->yyyymmdd, 0, 6),
        ]);

        $this->assertTrue($entity->create(), 'seeding owa_visitor_acquisition');
    }

    private function rebuild(): void
    {
        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $spans = $builder->partitions($this->yyyymmdd, $this->yyyymmdd);

        $this->assertNotEmpty($spans, $this->cube() . ' has no dated partition covering today');

        foreach ($spans as $span) {
            $result = $builder->rebuild($span);
            $this->assertTrue($result['ok'], 'rebuild of ' . $span['name'] . ' failed');
        }
    }

    /**
     * One cube row, by the id its raw row was seeded under.
     */
    private function built(string $type, int $visitor, int $session, int $ts): array
    {
        $id = \OWA\Module\Base\Classes\V2Event::id(self::SITE, $visitor, $session, $ts, $type);

        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT * FROM %s WHERE id = %d AND yyyymmdd = %d',
            $this->cube(), $id, $this->yyyymmdd));

        $this->assertNotEmpty($row, "no cube row for $type/$visitor");

        return $row;
    }

    /**
     * The staging table is created UNPARTITIONED, and cheaply.
     *
     * EXCHANGE PARTITION refuses a partitioned table, so the partitions have to
     * go -- and CREATE TABLE LIKE then REMOVE PARTITIONING created all 72 of
     * the cube's only to delete them again: 4,181ms of a 4,317ms build, against
     * 136ms for everything that does actual work. Taking the cube's own DDL and
     * cutting the partition clause off costs 55ms.
     *
     * Derived from the LIVE table rather than from the entity, because the swap
     * compares column for column and the cube may carry columns no entity
     * declares -- a registered custom dimension is added at runtime.
     */
    public function testStagingIsBuiltFlatFromTheCubesOwnShape(): void
    {
        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $cube    = $this->cube();
        $staging = $cube . '_rebuild';

        $db->query("DROP TABLE IF EXISTS $staging");
        $this->assertTrue($db->createUnpartitionedCopy($staging, $cube));

        $parts = $db->get_row(
            "SELECT COUNT(*) AS n FROM information_schema.PARTITIONS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$staging'
                AND PARTITION_NAME IS NOT NULL");

        $this->assertSame(0, (int) $parts['n'], 'the swap refuses a partitioned table');

        // Same columns, same order, same types -- which is what 1736 checks.
        $shape = function ($table) use ($db) {
            $out = [];
            foreach ($db->get_results(
                "SELECT COLUMN_NAME c, COLUMN_TYPE t FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'
               ORDER BY ORDINAL_POSITION") as $row) {
                $row = (array) $row;
                $out[] = $row['c'] . ':' . $row['t'];
            }
            return $out;
        };

        $this->assertSame($shape($cube), $shape($staging),
            'column for column, or EXCHANGE PARTITION refuses it');

        $db->query("DROP TABLE IF EXISTS $staging");
    }

    /** It copies a column the entity never declared, which is the point. */
    public function testStagingCopiesARuntimeAddedColumn(): void
    {
        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $cube    = $this->cube();
        $staging = $cube . '_rebuild';

        $db->query("ALTER TABLE $cube ADD COLUMN cd_probe VARCHAR(32) NULL, ALGORITHM=INPLACE");
        $db->query("DROP TABLE IF EXISTS $staging");

        try {
            $this->assertTrue($db->createUnpartitionedCopy($staging, $cube));

            $found = $db->get_row("SHOW COLUMNS FROM $staging LIKE 'cd_probe'");

            $this->assertNotNull($found,
                'a registered custom dimension is added at runtime; staging has to carry it');
        } finally {
            $db->query("DROP TABLE IF EXISTS $staging");
            $db->query("ALTER TABLE $cube DROP COLUMN cd_probe, ALGORITHM=INPLACE");
        }
    }

    public function testOwaEventCarriesNoInstantColumnHistory(): void
    {
        // MySQL 8 adds a column instantly by default, and the row-format
        // metadata that leaves behind makes EXCHANGE PARTITION refuse the
        // table against a CREATE TABLE ... LIKE copy of it:
        //
        //   1731 Non matching attribute 'INSTANT COLUMN(s)'
        //
        // A build then fails every run having published nothing. Any update
        // touching owa_event has to recreate it rather than ALTER it.
        //
        // Only an UPGRADED install can fail this -- a fresh one never has an
        // ALTER in its history -- which is why CI alone would not have caught
        // the change that introduced it.
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $columns = $db->get_results(
            "SELECT COLUMN_NAME c FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = 'information_schema'
                AND TABLE_NAME = 'INNODB_TABLES'
                AND COLUMN_NAME IN ('INSTANT_COLS', 'TOTAL_ROW_VERSIONS')");

        $available = array_map(function ($r) { return $r['c']; }, (array) $columns);

        if (!$available) {
            $this->markTestSkipped('This server does not report instant-column history.');
        }

        $table = $this->cube();
        $tests = [];

        foreach ($available as $column) {
            $tests[] = $column . ' > 0';
        }

        // Exactly this table and its partitions -- `owa_event%` would also
        // match owa_event_raw, which is never a swap target and may carry all
        // the instant history it likes.
        $rows = $db->get_results(sprintf(
            "SELECT NAME FROM information_schema.INNODB_TABLES
              WHERE (NAME LIKE '%%/%s' OR NAME LIKE '%%/%s#p#%%') AND (%s)",
            $table, $table, implode(' OR ', $tests)));

        $this->assertEmpty((array) $rows, sprintf(
            '%s carries instant-column history, so the partition swap will be refused. '
          . 'An update that adds a column to it must drop and recreate it.', $table));
    }

    public function testTheCubeCarriesEveryRawColumnPhysically(): void
    {
        // The cube is raw's columns verbatim plus the derived ones, and the
        // ENTITY says so -- but an update that adds a column to raw and forgets
        // the cube leaves the two tables disagreeing, and the next build dies
        // on "Unknown column in field list". That has happened twice.
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $columns = function (string $table) use ($db): array {
            $names = [];
            foreach ((array) $db->get_results(
                "SELECT COLUMN_NAME c FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'") as $row) {
                $names[] = $row['c'];
            }
            sort($names);
            return $names;
        };

        $missing = array_diff($columns($this->table('base.event_raw')),
                              $columns($this->cube()));

        // Except what the cube entity deliberately leaves out: created_at, when
        // a row reached raw, which is ingest provenance and no report reads, and
        // the stamped prior touch, which attributed_* is the reading of, the
        // spam score, which is about the request (Update082 is raw only), and a
        // goal event's trigger, which the build reads on raw (Update105).
        // Anything else missing is an update that forgot the cubes.
        $dropped = array_diff(\OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns(),
                              \OWA\Module\Base\Classes\Cube\Cubes::entityFor(self::PROPERTY)->getColumns());

        $this->assertSame(['created_at', 'prior_touch_source', 'prior_touch_medium', 'prior_touch_campaign',
            'prior_touch_ad', 'prior_touch_referer_host', 'prior_touch_ts', 'spam_score', 'spam_rules',
            'goal_trigger_event_name'], array_values($dropped),
            'the cube leaves out exactly the columns it means to');

        $expected = array_values($dropped);
        sort($expected);

        $this->assertSame($expected, array_values($missing), sprintf(
            '%s is missing columns %s has. An update added them to raw only.',
            $this->cube(), $this->table('base.event_raw')));
    }

    /**
     * A cube holds EVERY profile of its Property.
     *
     * A Property may be measured more than one way -- that is what a profile is
     * -- and a report over the Property has to see all of it. So the build's
     * filter is the Property's site ids, not one site id.
     */
    public function testEveryProfileOfThePropertyIsInItsCube(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $row = $db->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE site_id = '%s'",
            $this->cube(), $db->prepare(self::OTHER_SITE)));

        $this->assertSame(1, (int) $row['n'],
            'the second profile of this Property is measured by the same cube');
    }

    /**
     * Each row carries the name of the Profile it was collected for, read off
     * the Profile row at build time -- Profile Name beside Profile ID.
     */
    public function testEachRowCarriesItsProfilesName(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $names = [];

        foreach ((array) $db->get_results(sprintf(
                'SELECT site_id, profile_name, COUNT(*) AS n FROM %s WHERE yyyymmdd = %d GROUP BY site_id, profile_name',
                $this->cube(), $this->yyyymmdd)) as $row) {
            $names[$row['site_id']][] = $row['profile_name'];
        }

        $this->assertSame(['Cube build fixture profile ' . self::SITE], $names[self::SITE] ?? null);
        $this->assertSame(['Cube build fixture profile ' . self::OTHER_SITE], $names[self::OTHER_SITE] ?? null);
    }

    /**
     * And NOTHING of any other Property's.
     *
     * Raw is shared: the foreign row sits in the same partition of the same
     * table, one row away. Without the site filter a build would publish every
     * Property's traffic into every Property's cube, and the row-count check
     * would not catch it -- rows in would equal rows out, just the wrong rows.
     */
    public function testAnotherPropertysRowsStayOutOfThisCube(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $foreign = $db->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE site_id = '%s' AND yyyymmdd = %d",
            $this->table('base.event_raw'), $db->prepare(self::FOREIGN_SITE), $this->yyyymmdd));

        $this->assertSame(1, (int) $foreign['n'],
            'the foreign row has to BE in raw for its absence from the cube to mean anything');

        $row = $db->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE site_id = '%s'",
            $this->cube(), $db->prepare(self::FOREIGN_SITE)));

        $this->assertSame(0, (int) $row['n']);

        // And the cube holds nothing else either -- the installation's own
        // traffic is in raw too, and a missing filter would sweep that in.
        $stray = $db->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM %s WHERE site_id NOT IN ('%s', '%s')",
            $this->cube(), $db->prepare(self::SITE), $db->prepare(self::OTHER_SITE)));

        $this->assertSame(0, (int) $stray['n'],
            'a cube holds its own Property and nothing else');
    }

    /**
     * A Property with no profiles left builds an EMPTY partition.
     *
     * The filter is a list of site ids, and an empty list has to mean "nothing
     * matches" rather than "no restriction" -- the second reading would hand a
     * Property that has lost its profiles every other Property's traffic, and
     * the row-count check would agree with it, because rows in would equal rows
     * out.
     *
     * It is a state a cube really reaches: profiles get deleted or moved, and
     * the cube outlives them until somebody removes it.
     */
    public function testACubeWhoseProfilesAreGoneGetsNothingRatherThanEverything(): void
    {
        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $site = $this->table('base.site');

        $db->query(sprintf('UPDATE %s SET property_id = NULL WHERE property_id = %d',
            $site, self::PROPERTY));

        try {
            $this->rebuild();

            $row = $db->get_row(sprintf('SELECT COUNT(*) AS n FROM %s', $this->cube()));

            $this->assertSame(0, (int) $row['n'],
                'no profiles means no rows, not every row in raw');
        } finally {
            $db->query(sprintf('UPDATE %s SET property_id = %d WHERE site_id IN (\'%s\', \'%s\')',
                $site, self::PROPERTY,
                $db->prepare(self::SITE), $db->prepare(self::OTHER_SITE)));
        }
    }

    public function testEveryRawRowBecomesExactlyOneEventRow(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $in = $db->get_row(sprintf("SELECT COUNT(*) AS n FROM %s WHERE site_id = '%s' AND yyyymmdd = %d",
            $this->table('base.event_raw'), $db->prepare(self::SITE), $this->yyyymmdd));

        $out = $db->get_row(sprintf("SELECT COUNT(*) AS n FROM %s WHERE site_id = '%s' AND yyyymmdd = %d",
            $this->cube(), $db->prepare(self::SITE), $this->yyyymmdd));

        $this->assertSame(19, (int) $in['n']);
        $this->assertSame((int) $in['n'], (int) $out['n'],
            'A build enriches. It creates nothing and drops nothing.');
    }

    /**
     * A builder that writes a raw row after its build statement has read raw
     * and before it checks staging against it -- where log.php's writes land
     * while a real build runs.
     */
    private function builderWithArrival(callable $arrive): \OWA\Module\Base\Classes\Cube\Builder
    {
        return new class(self::PROPERTY, $arrive) extends \OWA\Module\Base\Classes\Cube\Builder {

            private $arrive;

            public function __construct($property_id, callable $arrive)
            {
                parent::__construct($property_id);
                $this->arrive = $arrive;
            }

            protected function countRaw(array $span)
            {
                if ($this->arrive) {
                    ($this->arrive)();
                    $this->arrive = null;
                }

                return parent::countRaw($span);
            }
        };
    }

    private function today(\OWA\Module\Base\Classes\Cube\Builder $builder): array
    {
        $spans = $builder->partitions($this->yyyymmdd, $this->yyyymmdd);
        $this->assertCount(1, $spans);

        return $builder->rebuild($spans[0]);
    }

    private function inCube(int $id): bool
    {
        return (bool) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT id FROM %s WHERE id = %d AND yyyymmdd = %d', $this->cube(), $id, $this->yyyymmdd));
    }

    /**
     * A row a visitor sends during the build -- a first visit's three rows, say
     * -- does not stop the swap.
     */
    public function testARowArrivingDuringTheBuildDoesNotStopTheSwap(): void
    {
        $ts = $this->t0 + 300000000;
        $id = \OWA\Module\Base\Classes\V2Event::id(self::SITE, self::VISITOR_DIRECT, 8881000000000003, $ts, 'click');

        $result = $this->today($this->builderWithArrival(function () use ($ts) {
            $this->seed('click', self::VISITOR_DIRECT, 8881000000000003, $ts, ['page_path' => '/direct']);
        }));

        $this->assertTrue($result['ok'], 'refused: ' . $result['error']);
        $this->assertTrue($this->inCube(\OWA\Module\Base\Classes\V2Event::id(
            self::SITE, self::VISITOR_DIRECT, 8881000000000003, $this->t0, 'page_view')), 'the build was swapped in');
        $this->assertFalse($this->inCube($id), 'the arrival came after the build read raw');

        $this->rebuild();

        $this->assertTrue($this->inCube($id), 'the next run builds it in');
    }

    /**
     * A row that was in raw before the build began and is not in staging is
     * what a predicate excluding rows looks like.
     */
    public function testARowThereBeforeTheBuildButNotBuiltStopsTheSwap(): void
    {
        $ts = $this->t0 + 300000000;
        $id = \OWA\Module\Base\Classes\V2Event::id(self::SITE, self::VISITOR_DIRECT, 8881000000000003, $ts, 'click');

        $result = $this->today($this->builderWithArrival(function () use ($ts) {
            $this->seed('click', self::VISITOR_DIRECT, 8881000000000003, $ts,
                ['page_path' => '/direct', 'created_at' => $this->t0]);
        }));

        $this->assertFalse($result['ok']);
        $this->assertMatchesRegularExpression('/^built (\d+) rows from (\d+) raw rows$/', $result['error']);
        preg_match('/^built (\d+) rows from (\d+) raw rows$/', $result['error'], $n);
        $this->assertSame((int) $n[1] + 1, (int) $n[2], 'one row short');
        $this->assertFalse($this->inCube($id));
    }

    /**
     * A beacon partway through its transaction does not hold the build up.
     *
     * The other connection is log.php in the middle of a landing page: a raw
     * row inserted and not committed. At REPEATABLE READ the build's read of
     * raw waits for that row's lock, and a beacon that then needs a gap the
     * build holds is a deadlock. The lock wait is cut to a
     * second, so a build that waits fails rather than stalling the suite.
     */
    public function testAnUncommittedBeaconDoesNotHoldTheBuildUp(): void
    {
        $other = mysqli_init();
        if (!@mysqli_real_connect($other, OWA_DB_HOST, OWA_DB_USER, OWA_DB_PASSWORD, OWA_DB_NAME, (int) OWA_DB_PORT)) {
            $this->markTestSkipped('needs a second connection');
        }

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $timeout = (int) $db->get_row('SELECT @@SESSION.innodb_lock_wait_timeout AS t')['t'];
        $ts      = $this->t0 + 300000000;
        $id      = \OWA\Module\Base\Classes\V2Event::id(self::SITE, self::VISITOR_DIRECT, 8881000000000003, $ts, 'click');

        try {
            $other->begin_transaction();
            $this->assertTrue((bool) $other->query(sprintf(
                "INSERT INTO %s (id, event_type, site_id, visitor_id, session_id, ts, yyyymmdd, is_goal_event, page_path)"
              . " VALUES (%d, 'click', '%s', %d, %d, %d, %d, 0, '/direct')",
                $this->table('base.event_raw'), $id, self::SITE, self::VISITOR_DIRECT, 8881000000000003,
                $ts, $this->yyyymmdd)), 'the open beacon\'s insert');

            $db->query('SET SESSION innodb_lock_wait_timeout = 1');

            $result = $this->today(new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY));

            $this->assertTrue($result['ok'], 'the build waited for the beacon: ' . $result['error']);
            $this->assertFalse($this->inCube($id), 'an uncommitted row is not built in');

        } finally {
            $other->rollback();
            $other->close();
            $db->query(sprintf('SET SESSION innodb_lock_wait_timeout = %d', $timeout));
        }
    }

    /**
     * The scheduler drains the ingest queue on the same connection, so a build
     * leaves it at the level it found -- after a build that threw, too.
     */
    public function testTheBuildLeavesTheConnectionAtTheLevelItFound(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        // MariaDB before 11.1 has only tx_isolation; MySQL 8 has only transaction_isolation.
        $level = function () use ($db): string {
            return $db->get_row("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")['Value'];
        };

        $found = $level();
        $this->assertSame('REPEATABLE-READ', $found, 'the suite runs at the server default');

        $this->rebuild();
        $this->assertSame($found, $level(), 'after a build');

        try {
            $this->today($this->builderWithArrival(function () {
                throw new \LogicException('the build stopped');
            }));
            $this->fail('the build should have thrown');
        } catch (\LogicException $e) {
            $this->assertSame('the build stopped', $e->getMessage());
        }

        $this->assertSame($found, $level(), 'after a build that threw');

        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        try {
            $this->rebuild();
            $this->assertSame('READ-COMMITTED', $level(), 'a connection already there stays there');
        } finally {
            $db->query('SET SESSION TRANSACTION ISOLATION LEVEL ' . str_replace('-', ' ', $found));
        }
    }

    /**
     * A report reading the cube holds the swap off for a bounded time only.
     *
     * The other connection is a report query still open on the cube. The swap
     * gives up rather than waiting it out -- every report query arriving while
     * it waited would queue behind it -- and the cube is left as it was for
     * the next run. The session limit is cut to a second to keep this quick.
     */
    public function testASwapGivesUpWhileAReportReadsTheCube(): void
    {
        $other = mysqli_init();
        if (!@mysqli_real_connect($other, OWA_DB_HOST, OWA_DB_USER, OWA_DB_PASSWORD, OWA_DB_NAME, (int) OWA_DB_PORT)) {
            $this->markTestSkipped('needs a second connection');
        }

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $found = (int) $db->get_row('SELECT @@SESSION.lock_wait_timeout AS s')['s'];
        $ts    = $this->t0 + 300000000;
        $id    = \OWA\Module\Base\Classes\V2Event::id(self::SITE, self::VISITOR_DIRECT, 8881000000000003, $ts, 'click');

        $this->seed('click', self::VISITOR_DIRECT, 8881000000000003, $ts, ['page_path' => '/direct']);

        try {
            $other->begin_transaction();
            $other->query(sprintf('SELECT id FROM %s LIMIT 1', $this->cube()));

            $db->query('SET SESSION lock_wait_timeout = 1');

            $result = $this->today(new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY));

            $this->assertFalse($result['ok']);
            $this->assertSame('the cube was in use; the next run swaps it', $result['error']);

        } finally {
            $other->rollback();
            $other->close();
            $db->query(sprintf('SET SESSION lock_wait_timeout = %d', $found));
        }

        $this->assertFalse($this->inCube($id), 'the cube is as it was');

        $this->rebuild();

        $this->assertTrue($this->inCube($id), 'the next run swaps it');
    }

    /**
     * new_vs_returning is stamped as the LABEL a report groups by.
     *
     * Asserted on the stored strings rather than on a flag, because the label
     * IS the contract: the reporting engine emits `GROUP BY <column>` and
     * nothing else, and the dimension registry has no slot for value labels --
     * so anything but a label here cannot be grouped into named buckets at all.
     * v1 spelled it as two booleans over a nullable tinyint and the dashboard
     * pie drew two slices both called New.
     */
    public function testNewVsReturningIsStampedAsTheLabelAReportGroupsBy(): void
    {
        $t = $this->t0;

        $this->assertSame('New',
            $this->built('page_view', self::VISITOR_FIRST_SESSION, 8881000000000012, $t)['new_vs_returning'],
            'prior_sessions = 0 is the visitor\'s first session');

        $this->assertSame('Returning',
            $this->built('page_view', self::VISITOR_RETURNING, 8881000000000013, $t)['new_vs_returning'],
            'prior_sessions > 0 is any session after it');
    }

    /**
     * A row whose prior_sessions never arrived is UNKNOWN, not New.
     *
     * ingest writes NULL when the tracker sent nothing numeric for it
     * (Handler\EventRawHandlers::number()). Reading that as a first visit would
     * turn a gap in the beacon into a claim about the visitor, and it would do
     * it silently -- the New bucket would just be bigger. The acquisition
     * columns answer an unknown with the same sentinel.
     */
    public function testAMissingPriorSessionsIsUnknownRatherThanNew(): void
    {
        $row = $this->built('page_view', self::VISITOR_DIRECT, 8881000000000003, $this->t0);

        $this->assertSame(\OWA\Module\Base\Classes\V2Event::UNRESOLVED, $row['new_vs_returning'],
            'NULL prior_sessions is an unknown, and an unknown is the sentinel');

        $this->assertNotSame('New', $row['new_vs_returning']);
    }

    /**
     * And the column holds nothing else. Three values, so a GROUP BY has three
     * buckets and a chart needs no map folding them together.
     */
    public function testNewVsReturningHoldsOnlyTheThreeKnownValues(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $found = [];

        foreach ((array) $db->get_results(sprintf(
                'SELECT DISTINCT new_vs_returning AS v FROM %s', $this->cube())) as $row) {

            $found[] = $row['v'];
        }

        sort($found);

        $expected = ['New', 'Returning', \OWA\Module\Base\Classes\V2Event::UNRESOLVED];
        sort($expected);

        $this->assertSame($expected, $found);
    }

    /**
     * is_exit follows DEVICE order, not arrival order.
     *
     * The fixture's late-beacon session arrives back to front: the event that
     * happened second reaches the edge first and so carries the earlier `ts`.
     * Sorting on ts alone calls the wrong event the session's last one.
     *
     * This is the whole reason event_seq exists, so it is asserted on the
     * stored is_exit rather than on the SQL: what matters is which row a report
     * will count as an exit.
     */
    public function testIsExitFollowsDeviceOrderRatherThanArrivalOrder(): void
    {
        $t = $this->t0;

        $second = $this->built('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t);
        $first  = $this->built('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t + 30000000);

        // Sanity: the fixture really is back to front, or this asserts nothing.
        $this->assertSame('/second', $second['page_path']);
        $this->assertSame('/first', $first['page_path']);
        $this->assertLessThan((int) $first['ts'], (int) $second['ts'],
            'the later event must hold the EARLIER ts for this to be the case under test');

        $this->assertSame(1, (int) $second['is_exit'],
            'the event with the highest event_seq is the exit, whatever order it arrived in');

        $this->assertSame(0, (int) $first['is_exit'],
            'and the one that arrived last is not, despite holding the latest ts');
    }

    /**
     * A session with no sequence at all still orders by arrival.
     *
     * Every other visitor in this fixture is seeded without event_seq, as an older
     * cached tracker sends. The COALESCE puts them all at 0 together, so ts
     * decides.
     */
    public function testASessionWithNoSequenceKeepsArrivalOrder(): void
    {
        $t = $this->t0;

        $this->assertNull($this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t)['event_seq'],
            'this session carries no sequence, or it is not the case under test');

        $this->assertSame(1, (int) $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t + 60000000)['is_exit'],
            'the latest page view by arrival is still the exit when nothing says otherwise');
    }

    /**
     * A session spanning a tracker upgrade puts its UN-sequenced rows first.
     *
     * They arrived first and nothing says otherwise, so 0 is the only safe
     * floor: a missing sequence treated as ABOVE a real position would make the
     * oldest event in the session its exit. Bounded to the one session that
     * spans the upgrade, which is why it needs asserting rather than reasoning
     * about.
     */
    public function testAnUnsequencedRowSortsBelowEverySequencedOne(): void
    {
        $t = $this->t0;

        $pre  = $this->built('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t);
        $last = $this->built('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t + 20000000);

        $this->assertNull($pre['event_seq'], 'the pre-upgrade row must carry no sequence');
        $this->assertSame(2, (int) $last['event_seq']);

        $this->assertSame(1, (int) $last['is_exit'],
            'the highest sequence is the exit');

        $this->assertSame(0, (int) $pre['is_exit'],
            'a row with NO sequence must not outrank one that has it');
    }

    /**
     * The idle test reads the newest ARRIVAL, not the last event by sequence.
     *
     * Two different questions, and they stopped having the same answer the
     * moment the window's sort moved off ts. "Which event is last" is device
     * order; "has this session gone quiet" is wall-clock recency. This session
     * ends (by sequence) on an old event while its most recent beacon landed
     * seconds ago -- so it is still open, and nothing in it is an exit yet.
     */
    public function testAnOpenSessionIsJudgedOnItsNewestArrival(): void
    {
        $end = $this->built('page_view', self::VISITOR_OPEN_LATE, 8881000000000016, $this->t0);

        $this->assertSame(2, (int) $end['event_seq'],
            'this is the session\'s last event by sequence, or the case is not set up');

        $this->assertSame(0, (int) $end['is_exit'],
            'the session received a beacon seconds ago, so its exit is not settled -- '
          . 'reading the last-by-sequence timestamp instead of the newest arrival '
          . 'would close it early');
    }

    /**
     * A page view knows its place in the session and the pages either side.
     *
     * /landing then /two, then a click on /two, in a session that has closed:
     * the landing page came from (entrance), the last page went to (exit), and
     * the click is on page 2, whose neighbours it carries: it happened on the
     * last page, so its next page is (exit).
     */
    public function testAPageViewKnowsItsDepthAndItsNeighbours(): void
    {
        $t = $this->t0;

        $landing = $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t);
        $two     = $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t + 60000000);
        $click   = $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000);

        $this->assertSame([1, '(entrance)', '/two'],
            [(int) $landing['page_depth'], $landing['previous_page_path'], $landing['next_page_path']]);
        $this->assertSame([2, '/landing', '(exit)'],
            [(int) $two['page_depth'], $two['previous_page_path'], $two['next_page_path']]);
        $this->assertSame([2, '/landing', '(exit)'],
            [(int) $click['page_depth'], $click['previous_page_path'], $click['next_page_path']]);

        // A one-page session is its own entrance and exit.
        $only = $this->built('page_view', self::VISITOR_DIRECT, 8881000000000003, $t);

        $this->assertSame([1, '(entrance)', '(exit)'],
            [(int) $only['page_depth'], $only['previous_page_path'], $only['next_page_path']]);
    }

    /**
     * The order is the DEVICE's, as for is_exit: /second's beacon arrived
     * first, but event_seq says /first came before it.
     */
    public function testNeighboursFollowDeviceOrderRatherThanArrivalOrder(): void
    {
        $t = $this->t0;

        $second = $this->built('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t);
        $first  = $this->built('page_view', self::VISITOR_LATE_BEACON, 8881000000000014, $t + 30000000);

        $this->assertSame([1, '(entrance)', '/second'],
            [(int) $first['page_depth'], $first['previous_page_path'], $first['next_page_path']]);
        $this->assertSame([2, '/first', '(exit)'],
            [(int) $second['page_depth'], $second['previous_page_path'], $second['next_page_path']]);
    }

    /**
     * EVERY EVENT OF A PAGE carries the page's neighbours, so the terms
     * searched from /pricing are a filter on it: the term is sent from /search,
     * which /pricing came before. The click on /pricing has /search after it,
     * and the search on the last page has (exit). A session_start materialized
     * beside the landing page view sorts ahead of it here (its id is lower), so
     * it is on no page yet and has neither, as it has no page_depth.
     */
    public function testEveryEventOfAPageCarriesThePagesNeighbours(): void
    {
        $t = $this->t0;
        $v = 7771000000000113;
        $s = 8881000000000113;

        $this->seed('page_view', $v, $s, $t, ['page_path' => '/pricing', 'event_seq' => 1]);
        $this->seed('click', $v, $s, $t + 5000000, ['page_path' => '/pricing', 'event_seq' => 2]);
        $this->seed('page_view', $v, $s, $t + 30000000, ['page_path' => '/search', 'event_seq' => 3]);
        $this->seed('view_search_results', $v, $s, $t + 30100000,
            ['page_path' => '/search', 'search_term' => 'shoes', 'event_seq' => 4]);

        $before = \OWA\Module\Base\Classes\V2Event::id(self::SITE, $v, $s, $t - 1, 'session_start');
        $this->seed('session_start', $v, $s, $t - 1, ['page_path' => '/pricing', 'event_seq' => 0]);

        $this->rebuild();

        $row = fn (string $type, int $ts): array => $this->built($type, $v, $s, $ts);

        $this->assertSame('(entrance)', $row('page_view', $t)['previous_page_path']);
        $this->assertSame(['(entrance)', '/search'], [
            $row('click', $t + 5000000)['previous_page_path'],
            $row('click', $t + 5000000)['next_page_path'],
        ], 'a click on the landing page has its page\'s (entrance) and the page after it');
        $this->assertSame('/pricing', $row('page_view', $t + 30000000)['previous_page_path']);
        $this->assertSame(['/pricing', 'shoes', '(exit)'], [
            $row('view_search_results', $t + 30100000)['previous_page_path'],
            $row('view_search_results', $t + 30100000)['search_term'],
            $row('view_search_results', $t + 30100000)['next_page_path'],
        ], 'the search term carries the page searched from, and the session ended on it');

        $start = $row('session_start', $t - 1);
        $this->assertSame((string) $before, (string) $start['id']);
        $this->assertSame([null, null, null],
            [$start['page_depth'], $start['previous_page_path'], $start['next_page_path']],
            'before the first page view: no page, so no depth and no neighbours');
    }

    /**
     * An open session's newest page has no next page yet -- not (exit), which
     * would be a claim the next beacon could contradict. Its other pages do.
     */
    public function testTheLastPageOfAnOpenSessionHasNoNextPageYet(): void
    {
        $end   = $this->built('page_view', self::VISITOR_OPEN_LATE, 8881000000000016, $this->t0);
        $start = $this->built('page_view', self::VISITOR_OPEN_LATE, 8881000000000016, $this->t_open);

        $this->assertNull($end['next_page_path']);
        $this->assertSame('/open-late-end', $start['next_page_path']);
        $this->assertSame('/open-late-start', $end['previous_page_path']);
    }

    /**
     * An event on an open session's newest page has no next page either; one
     * on an earlier page has the page after it.
     */
    public function testAnEventOnTheLastPageOfAnOpenSessionHasNoNextPageYet(): void
    {
        $t = $this->t_open;
        $v = 7771000000000114;
        $s = 8881000000000114;

        $this->seed('page_view', $v, $s, $t - 20000000, ['page_path' => '/open-a', 'event_seq' => 1]);
        $this->seed('click', $v, $s, $t - 15000000, ['page_path' => '/open-a', 'event_seq' => 2]);
        $this->seed('page_view', $v, $s, $t - 10000000, ['page_path' => '/open-b', 'event_seq' => 3]);
        $this->seed('click', $v, $s, $t, ['page_path' => '/open-b', 'event_seq' => 4]);

        $this->rebuild();

        $this->assertSame('/open-b', $this->built('click', $v, $s, $t - 15000000)['next_page_path']);
        $this->assertNull($this->built('click', $v, $s, $t)['next_page_path'],
            'the session may still go on to another page');
    }

    /**
     * A session that runs across midnight is one session on both days.
     *
     * /before at 23:50, /after at 00:10 the next day. A build reading a day back
     * and none forward would see the session end at midnight on the first day:
     * /before an exit there, /after one on the next day -- two exits for one
     * session -- and /before with no next page. Each day is built on its own,
     * as the scheduler builds them.
     */
    public function testASessionAcrossMidnightIsOneSessionOnBothDays(): void
    {
        $day1 = (int) date('Ymd', strtotime('-3 days'));
        $day2 = (int) date('Ymd', strtotime('-2 days'));
        $t1   = strtotime(date('Y-m-d', strtotime('-3 days')) . ' 23:50:00') * 1000000;
        $t2   = strtotime(date('Y-m-d', strtotime('-2 days')) . ' 00:10:00') * 1000000;

        $session = 8881000000000099;
        $today   = $this->yyyymmdd;

        $this->yyyymmdd = $day1;
        $this->seed('page_view', self::VISITOR_DIRECT, $session, $t1, ['page_path' => '/before', 'event_seq' => 1]);

        $this->yyyymmdd = $day2;
        $this->seed('page_view', self::VISITOR_DIRECT, $session, $t2, ['page_path' => '/after', 'event_seq' => 2]);

        $this->yyyymmdd = $today;

        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);

        foreach ([$day1, $day2] as $day) {
            foreach ($builder->partitions($day, $day) as $span) {
                $this->assertTrue($builder->rebuild($span)['ok'], 'rebuilding ' . $span['name']);
            }
        }

        $rows = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf(
            'SELECT page_path, is_entrance, is_exit, is_engaged_session, page_depth, previous_page_path, next_page_path'
          . ' FROM %s WHERE session_id = %d ORDER BY ts', $this->cube(), $session));

        $this->assertSame([
            ['/before', 1, 0, 1, 1, '(entrance)', '/after'],
            ['/after', 0, 1, 1, 2, '/before', '(exit)'],
        ], array_map(function ($r) {
            return [$r['page_path'], (int) $r['is_entrance'], (int) $r['is_exit'], (int) $r['is_engaged_session'],
                (int) $r['page_depth'], $r['previous_page_path'], $r['next_page_path']];
        }, $rows), 'one entrance, one exit, and two page views make it engaged on both days');
    }

    public function testTheSessionsTagsAreStampedOnEveryRowOfIt(): void
    {
        $t = $this->t0;

        // The second and third events carry no tags of their own.
        foreach ([
            ['page_view', $t + 60000000],
            ['click', $t + 120000000],
        ] as [$type, $ts]) {

            $row = $this->built($type, self::VISITOR_TAGGED, 8881000000000001, $ts);

            $this->assertSame('newsletter', $row['source'], "$type source");
            $this->assertSame('email', $row['medium'], "$type medium");
            $this->assertSame('spring', $row['campaign'], "$type campaign");
            $this->assertSame('banner-a', $row['ad'], "$type ad");

            $this->assertNull($row['tagged_source'],
                'raw still says what it observed: no tags on a mid-session row');
        }

        // The tags as collected, at session scope: on every row, the landing included.
        foreach ([
            ['page_view', $t],
            ['page_view', $t + 60000000],
            ['click', $t + 120000000],
        ] as [$type, $ts]) {

            $row = $this->built($type, self::VISITOR_TAGGED, 8881000000000001, $ts);

            $this->assertSame(['newsletter', 'email', 'spring'],
                [$row['session_tagged_source'], $row['session_tagged_medium'], $row['session_tagged_campaign']],
                "$type at $ts");
        }

        $untagged = $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $t);

        $this->assertSame([null, null, null],
            [$untagged['session_tagged_source'], $untagged['session_tagged_medium'], $untagged['session_tagged_campaign']],
            'an untagged session has none');
    }

    public function testTheLandingPageIsStampedOnEveryRowOfTheSession(): void
    {
        $row = $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $this->t0 + 120000000);

        $this->assertSame('https://example.test/landing?utm_source=newsletter',
            $row['landing_page_location']);
        $this->assertSame('/landing', $row['landing_page_path']);
        $this->assertSame('utm_source=newsletter', $row['landing_page_query']);
        $this->assertSame('Landing', $row['landing_page_title']);

        // The row's own page is unchanged: the landing page is a second fact
        // about it, not a replacement.
        $this->assertSame('/two', $row['page_path']);
    }

    public function testAnUntaggedReferrerIsClassified(): void
    {
        $row = $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $this->t0);

        $this->assertSame('google.com', $row['source'], 'the referring host, without www');
        $this->assertSame('organic', $row['medium'], 'the medium of a recognised search engine');
        $this->assertSame('(organic)', $row['campaign'], 'an untagged campaign mirrors the medium');
        $this->assertSame('Organic Search', $row['channel']);
    }

    /**
     * WEBMAIL IS A REFERRAL. mail.google.com matches the search list's `google`,
     * but the webmail list's longer entry decides: an untagged click from an
     * email is not organic search, and only a tagged one is Email.
     */
    public function testAnUntaggedWebmailReferrerIsAReferral(): void
    {
        $this->seed('page_view', 7771000000000061, 8881000000000061, $this->t0, [
            'page_location' => 'https://example.test/from-mail',
            'page_path'     => '/from-mail',
            'referer_url'   => 'https://mail.google.com/mail/u/0/',
            'referer_host'  => 'mail.google.com',
        ]);

        $this->rebuild();

        $row = $this->built('page_view', 7771000000000061, 8881000000000061, $this->t0);

        $this->assertSame('mail.google.com', $row['source']);
        $this->assertSame('referral', $row['medium'], 'not organic');
        $this->assertSame('(referral)', $row['campaign']);
        $this->assertSame('Referral', $row['channel']);
    }

    /**
     * Only a leading www. is dropped. Another subdomain names a different part
     * of a site (m.facebook.com, en.wikipedia.org), and a tagged source is
     * what the person tagging wrote.
     *
     * An Android app's package is its site where SourceStep::APP_SOURCES names
     * one, and kept as it is where not.
     */
    public function testOnlyALeadingWwwIsDroppedFromAReferringHost(): void
    {
        $cases = [
            8881000000000021 => [['acq_referer_host' => 'WWW.Partner.Example'], 'partner.example'],
            8881000000000023 => [['acq_referer_host' => 'm.facebook.com'], 'm.facebook.com'],
            8881000000000025 => [['acq_referer_host' => 'wwwexample.org'], 'wwwexample.org'],
            8881000000000029 => [['acq_referer_host' => 'com.google.android.googlequicksearchbox'], 'google.com'],
            8881000000000031 => [['acq_referer_host' => 'com.pinterest'], 'com.pinterest'],
            8881000000000027 => [['acq_source' => 'www.newsletter.example', 'acq_medium' => 'email',
                                  'acq_referer_host' => 'www.mail.example'], 'www.newsletter.example'],
        ];

        foreach ($cases as $visitor => list($acquisition)) {
            $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
            $entity->setProperties(array_merge([
                'visitor_id'       => $visitor,
                'site_id'          => self::SITE,
                'acq_source'       => null,
                'acq_medium'       => null,
                'acq_campaign'     => null,
                'acq_ad'           => null,
                'acq_referer_host' => null,
                'acq_ts'           => $this->t0,
                'last_seen'        => (int) substr((string) $this->yyyymmdd, 0, 6),
            ], $acquisition));
            $this->assertTrue($entity->create(), "seeding visitor $visitor");

            $this->seed('page_view', $visitor, $visitor + 1, $this->t0, [
                'page_location' => 'https://example.test/www',
                'page_path'     => '/www',
                'page_title'    => 'www',
            ]);
        }

        $this->rebuild();

        foreach ($cases as $visitor => list($acquisition, $expected)) {
            $this->assertSame($expected, $this->built('page_view', $visitor, $visitor + 1, $this->t0)['acq_source'],
                'acquired from ' . json_encode($acquisition));
        }
    }

    public function testNoReferrerAndNoTagsIsDirect(): void
    {
        $row = $this->built('page_view', self::VISITOR_DIRECT, 8881000000000003, $this->t0);

        // In parentheses because OWA generated them.
        $this->assertSame('(direct)', $row['source']);
        $this->assertSame('(none)', $row['medium']);
        $this->assertSame('(direct)', $row['campaign']);
        $this->assertSame('Direct', $row['channel']);
    }

    /**
     * EVERY ROW HAS A CHANNEL, AND NO PLACEHOLDER DISAGREES WITH ITS MEDIUM.
     *
     * The channel is written by the statement after the build (Step::after()),
     * so a row still holding the INSERT's placeholder would mean it never ran.
     * An untagged campaign mirrors the medium from the same expression, so a
     * campaign row and its medium row count the same sessions.
     */
    public function testEveryRowHasAChannelAndPlaceholdersMirrorTheMedium(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $row = (array) $db->get_row(sprintf(
            "SELECT COUNT(*) AS rows_built, SUM(channel = '') AS no_channel, SUM(acq_channel = '') AS no_acq_channel,"
          . " SUM((campaign = '(direct)' AND medium <> '(none)') OR (campaign = '(organic)' AND medium <> 'organic')"
          . " OR (campaign = '(referral)' AND medium <> 'referral')"
          . " OR (campaign = '(ai-agent)' AND medium <> 'ai-agent')) AS disagree"
          . ' FROM %s WHERE yyyymmdd = %d', $this->cube(), $this->yyyymmdd));

        $this->assertGreaterThan(0, (int) $row['rows_built']);
        $this->assertSame(0, (int) $row['no_channel'], 'the channel statement ran');
        $this->assertSame(0, (int) $row['no_acq_channel']);
        $this->assertSame(0, (int) $row['disagree']);

        $channels = array_column((array) $db->get_results(sprintf(
            'SELECT DISTINCT channel FROM %s WHERE yyyymmdd = %d', $this->cube(), $this->yyyymmdd)), 'channel');

        $this->assertSame([], array_values(array_diff($channels,
            \OWA\Module\Base\Classes\Cube\ChannelStep::channels())), 'only channels the rules name');
    }

    public function testAcquisitionIsStampedFromTheVisitorStore(): void
    {
        // Seeded acquisition differs from the session's own attribution, so a
        // statement copying `source` into acq_source would fail here.
        $row = $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $this->t0 + 120000000);

        $this->assertSame('partner-site', $row['acq_source']);
        $this->assertSame('referral', $row['acq_medium']);
        $this->assertSame('launch', $row['acq_campaign']);
        $this->assertSame('tile-b', $row['acq_ad']);
    }

    /**
     * A visitor whose store row carries no campaign gets NULL, not the sentinel
     * -- and above all does not fail the build.
     *
     * THE DISTINCTION THE SENTINEL EXISTS FOR. "No row in the store" is
     * unresolved; "a row that recorded no campaign" is an ordinary absence, and
     * most first visits are untagged so it is the common case, not the edge.
     *
     * Declared NOT NULL, acq_campaign and acq_ad would fail the INSERT for the
     * WHOLE partition on one untagged visitor -- "Column 'acq_campaign' cannot
     * be null" -- leaving the partition at whatever the last good build wrote,
     * because a failed build does not swap.
     */
    public function testAnUntaggedVisitorGetsNullAcquisitionAndDoesNotFailTheBuild(): void
    {
        $visitor = 8881000000000009;

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id'       => $visitor,
            'site_id'          => self::SITE,
            'acq_source'       => null,
            'acq_medium'       => null,
            'acq_campaign'     => null,   // untagged: the common case
            'acq_ad'           => null,
            'acq_referer_host' => null,
            'acq_ts'           => $this->t0,
            'last_seen'        => (int) substr((string) $this->yyyymmdd, 0, 6),
        ]);

        $this->assertTrue($entity->create(), 'seeding an untagged visitor');

        $this->seed('page_view', $visitor, 8881000000000010, $this->t0, [
            'page_location' => 'https://example.test/untagged',
            'page_path'     => '/untagged',
            'page_title'    => 'Untagged',
        ]);

        // The build has to survive it rather than throw the whole partition away.
        $this->rebuild();

        $row = $this->built('page_view', $visitor, 8881000000000010, $this->t0);

        $sentinel = \OWA\Module\Base\Classes\V2Event::UNRESOLVED;

        // Untagged, so the campaign is the placeholder for how it arrived --
        // a value, not "unresolved" -- and the ad is an ordinary absence.
        $this->assertSame('(direct)', $row['acq_campaign']);
        $this->assertNull($row['acq_ad']);
        $this->assertNull($row['acq_search_terms'], 'captured without terms: an ordinary absence');
        $this->assertNotSame($sentinel, $row['acq_campaign']);

        // The two that RESOLVE still do: no referring host is (direct) /
        // (none), which are values, so they stay NOT NULL. This is the row a
        // direct landing writes at ingest (EventRawHandlers::
        // writeVisitorAcquisition), so it must read as direct, never as the
        // sentinel.
        $this->assertSame('(direct)', $row['acq_source']);
        $this->assertSame('(none)', $row['acq_medium']);
        $this->assertSame('Direct', $row['acq_channel']);
    }

    /**
     * A row with no acquisition is still "unresolved".
     *
     * THE TEST IS acq_ts, NOT THE ROW. A user property can create a visitor row
     * for someone whose acquisition is unknown; if the sentinel still keyed on
     * row presence, the build would resolve acq_source to `direct` -- an
     * unknown silently becoming a claim -- because a NULL referring host
     * classifies as direct.
     */
    public function testAVisitorRowWithNoAcquisitionStillGetsTheSentinel(): void
    {
        $visitor = 8881000000000011;

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id' => $visitor,
            'site_id'    => self::SITE,
            'acq_ts'     => null,          // never captured
            'properties' => json_encode(['plan' => ['v' => 'enterprise', 'ts' => $this->t0]]),
            'last_seen'  => (int) substr((string) $this->yyyymmdd, 0, 6),
        ]);

        $this->assertTrue($entity->create(), 'seeding a property-only visitor row');

        $this->seed('page_view', $visitor, 8881000000000012, $this->t0, [
            'page_location' => 'https://example.test/props',
            'page_path'     => '/props',
            'page_title'    => 'Props',
        ]);

        $this->rebuild();

        $row      = $this->built('page_view', $visitor, 8881000000000012, $this->t0);
        $sentinel = \OWA\Module\Base\Classes\V2Event::UNRESOLVED;

        $this->assertSame($sentinel, $row['acq_source'],
            'the row exists but the acquisition does not, so this is unresolved');
        $this->assertSame($sentinel, $row['acq_medium']);
        $this->assertNotSame('direct', $row['acq_source'],
            'the failure this guards: unknown resolving to a claim');
    }

    public function testAVisitorWithNoStoreRowGetsTheSentinel(): void
    {
        $row = $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $this->t0);

        $sentinel = \OWA\Module\Base\Classes\V2Event::UNRESOLVED;

        $this->assertSame($sentinel, $row['acq_source']);
        $this->assertSame($sentinel, $row['acq_medium']);
        $this->assertSame($sentinel, $row['acq_campaign']);
        $this->assertSame($sentinel, $row['acq_ad']);
        $this->assertSame($sentinel, $row['acq_search_terms'],
            'no acquisition is (unknown), as the other acquisition columns are');
    }

    /** An acquisition's search terms are stamped as stored, the engine's included. */
    public function testAnAcquisitionsSearchTermsAreStamped(): void
    {
        $visitor = 7771000000000081;

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id'       => $visitor,
            'site_id'          => self::SITE,
            'acq_search_terms' => 'open web analytics',
            'acq_referer_host' => 'yandex.ru',
            'acq_ts'           => $this->t0,
            'last_seen'        => (int) substr((string) $this->yyyymmdd, 0, 6),
        ]);

        $this->assertTrue($entity->create(), 'seeding an organic acquisition');

        $this->seed('page_view', $visitor, 8881000000000081, $this->t0, ['page_path' => '/later']);

        $this->rebuild();

        $row = $this->built('page_view', $visitor, 8881000000000081, $this->t0);

        $this->assertSame('open web analytics', $row['acq_search_terms']);
        $this->assertSame('organic', $row['acq_medium']);
    }

    public function testAReferrerThatIsNotAUrlResolvesToDirect(): void
    {
        // parse_url() finds no host without `://`, and v1 answers direct.
        // SUBSTRING_INDEX would hand back the whole 900-character string, which
        // is both a fake domain and too wide for the column -- and under
        // STRICT_ALL_TABLES too wide aborts the INSERT, so setUp()'s rebuild
        // would fail before reaching this.
        $row = $this->built('page_view', self::VISITOR_LONG_REF, 8881000000000005, $this->t0);

        $this->assertSame('(direct)', $row['source']);
        $this->assertSame('(none)', $row['medium']);
    }

    public function testAHostLongerThanADomainNameCanBeIsRefused(): void
    {
        // Well-formed enough for parse_url to call it a host, but longer than
        // RFC 1035 allows a domain name to be, so it is not one.
        $row = $this->built('page_view', self::VISITOR_LONG_HOST, 8881000000000006, $this->t0);

        $this->assertSame('(direct)', $row['source']);
    }

    public function testAComputeStepFillsWhatSqlCannot(): void
    {
        // Pulling a named parameter out of a referring URL and percent-decoding
        // it is PHP -- MySQL has no URL decode -- so before compute steps this
        // reading had nowhere to go but ingest, the one layer a corrected
        // engine list never reaches.
        $row = $this->built('page_view', self::VISITOR_SEARCHER, 8881000000000007, $this->t0);

        $this->assertSame('веб аналитика', $row['search_terms'],
            'the + separators and %-escapes decode, which is the half SQL cannot do');
    }

    /**
     * ONCE PER SESSION: the engine's terms are read from the session's first
     * row and stamped on every row of it, as the tags are.
     */
    public function testEngineTermsAreTheSessionsOnEveryRow(): void
    {
        $t = $this->t0;

        $this->seed('page_view', 7771000000000071, 8881000000000071, $t, [
            'page_path'     => '/found',
            'referer_url'   => 'https://yandex.ru/search/?text=open+web+analytics',
            'referer_host'  => 'yandex.ru',
            'referer_query' => 'text=open+web+analytics',
        ]);
        // The next page's referrer is the site's own page.
        $this->seed('page_view', 7771000000000071, 8881000000000071, $t + 60000000, [
            'page_path'     => '/next',
            'referer_url'   => 'https://example.test/found?q=internal',
            'referer_host'  => 'example.test',
            'referer_query' => 'q=internal',
        ]);
        $this->seed('click', 7771000000000071, 8881000000000071, $t + 90000000, ['page_path' => '/next']);

        // `live` is a search engine; olive.example is not.
        $this->seed('page_view', 7771000000000072, 8881000000000072, $t, [
            'page_path'     => '/olive',
            'referer_url'   => 'https://olive.example/?q=x',
            'referer_host'  => 'olive.example',
            'referer_query' => 'q=x',
        ]);

        $this->rebuild();

        foreach ([['page_view', $t], ['page_view', $t + 60000000], ['click', $t + 90000000]] as [$type, $ts]) {
            $this->assertSame('open web analytics',
                $this->built($type, 7771000000000071, 8881000000000071, $ts)['search_terms'], "$type at $ts");
        }

        $this->assertNull($this->built('page_view', 7771000000000072, 8881000000000072, $t)['search_terms'],
            'engines match as whole labels');
    }

    public function testCandidatesArePagedRatherThanCapped(): void
    {
        // A busy partition has more candidates than one query should return.
        // A page of one row puts each candidate on its own page, and every
        // page's values must still reach the build.
        $searchers = [];
        foreach (['alpha', 'bravo', 'charlie'] as $i => $term) {
            $visitor = 7771000000000091 + $i;
            $session = 8881000000000091 + $i;
            $this->seed('page_view', $visitor, $session, $this->t0, [
                'page_location' => 'https://example.test/found',
                'page_path'     => '/found',
                'referer_url'   => 'https://yandex.ru/search/?text=' . $term,
                'referer_host'  => 'yandex.ru',
                'referer_query' => 'text=' . $term,
            ]);
            $searchers[$term] = [$visitor, $session];
        }

        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $builder->candidate_page = 1;

        foreach ($builder->partitions($this->yyyymmdd, $this->yyyymmdd) as $span) {
            $this->assertTrue($builder->rebuild($span)['ok'], 'rebuild of ' . $span['name'] . ' failed');
        }

        $row = $this->built('page_view', self::VISITOR_SEARCHER, 8881000000000007, $this->t0);
        $this->assertSame('веб аналитика', $row['search_terms']);

        foreach ($searchers as $term => [$visitor, $session]) {
            $row = $this->built('page_view', $visitor, $session, $this->t0);
            $this->assertSame($term, $row['search_terms'], "the candidate searching for $term");
        }
    }

    /**
     * The site lists classify each distinct value once, in PHP, a page of
     * values at a time. A page of one value puts each host on its own page,
     * and every page's values must still reach the medium and the channel:
     * a session host (medium, in the build statement), a visitor's
     * acquisition host (acq_medium), and the sources the channel rules read
     * after it.
     */
    public function testSiteListValuesArePagedRatherThanCapped(): void
    {
        $hosts = [
            'chatgpt.com'       => ['ai-agent', 'AI Agent'],
            'gemini.google.com' => ['ai-agent', 'AI Agent'],
            'mail.google.com'   => ['referral', 'Referral'],
            'm.facebook.com'    => ['referral', 'Organic Social'],
            'www.bing.com'      => ['organic', 'Organic Search'],
            'blog.example'      => ['referral', 'Referral'],
        ];

        $i = 0;
        foreach (array_keys($hosts) as $host) {
            $visitor = 7771000000000101 + $i;
            $entity  = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
            $entity->setProperties([
                'visitor_id'       => $visitor,
                'site_id'          => self::SITE,
                'acq_source'       => null,
                'acq_medium'       => null,
                'acq_campaign'     => null,
                'acq_ad'           => null,
                'acq_referer_host' => $host,
                'acq_ts'           => $this->t0,
                'last_seen'        => (int) substr((string) $this->yyyymmdd, 0, 6),
            ]);
            $this->assertTrue($entity->create(), "seeding visitor $visitor");

            $this->seed('page_view', $visitor, 8881000000000101 + $i, $this->t0, [
                'page_location' => 'https://example.test/listed',
                'page_path'     => '/listed',
                'referer_url'   => 'https://' . $host . '/',
                'referer_host'  => $host,
            ]);
            $i++;
        }

        $builder = new \OWA\Module\Base\Classes\Cube\Builder(self::PROPERTY);
        $builder->list_page = 1;

        foreach ($builder->partitions($this->yyyymmdd, $this->yyyymmdd) as $span) {
            $this->assertTrue($builder->rebuild($span)['ok'], 'rebuild of ' . $span['name'] . ' failed');
        }

        $i = 0;
        foreach ($hosts as $host => [$medium, $channel]) {
            $row = $this->built('page_view', 7771000000000101 + $i, 8881000000000101 + $i, $this->t0);
            $this->assertSame($medium, $row['medium'], "medium from $host");
            $this->assertSame($channel, $row['channel'], "channel from $host");
            $this->assertSame($medium, $row['acq_medium'], "acq_medium from $host");
            $this->assertSame($channel, $row['acq_channel'], "acq_channel from $host");
            $i++;
        }
    }

    /** The lists table is a working table: dropped after a build, as staging is. */
    public function testTheListsTableIsDroppedAfterABuild(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertSame([], (array) $db->get_results(sprintf("SHOW TABLES LIKE '%s'",
            $db->prepare($this->cube() . \OWA\Module\Base\Classes\Cube\Builder::LISTS_SUFFIX))));
    }

    /** A values query the database refuses fails the build, and the cube is unchanged. */
    public function testARefusedSiteListQueryFailsTheBuild(): void
    {
        $before = $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $this->t0)['built_at'];

        $builder = new class(self::PROPERTY) extends \OWA\Module\Base\Classes\Cube\Builder {

            protected function sourceSelects(array $span, array $sources)
            {
                return ['SELECT no_such_column_phpunit AS list_value FROM ' . $this->tables['raw']];
            }
        };

        foreach ($builder->partitions($this->yyyymmdd, $this->yyyymmdd) as $span) {
            $result = $builder->rebuild($span);
            $this->assertFalse($result['ok']);
            $this->assertSame('classifying the site list values failed', $result['error']);
        }

        $this->assertSame($before,
            $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $this->t0)['built_at'],
            'the cube is unchanged');
    }

    /**
     * A lookup of a value the build does not collect would read every row as
     * on no list. The build refuses it.
     */
    public function testALookupTheBuildDoesNotCollectIsRefused(): void
    {
        $builder = new class(self::PROPERTY) extends \OWA\Module\Base\Classes\Cube\Builder {

            public function collected(array $listed)
            {
                return $this->collectedLists($listed);
            }
        };

        $this->assertArrayHasKey('session.referer_host',
            $builder->collected(['LOWER(s.s_referer_host)' => true]));
        $this->assertSame([], $builder->collected([]), 'nothing looked up, nothing to collect');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('LOWER(r.page_path)');

        $builder->collected(['LOWER(r.page_path)' => true]);
    }

    /** A candidate page the database refuses fails the build, and the cube is unchanged; it read as the last page. */
    public function testARefusedCandidatePageFailsTheBuild(): void
    {
        $builder = new class(self::PROPERTY) extends \OWA\Module\Base\Classes\Cube\Builder {

            protected function siteFilter($alias)
            {
                $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';

                return $caller === 'candidatePages' ? ' AND no_such_column_phpunit = 1' : parent::siteFilter($alias);
            }
        };

        $count = fn () => (int) ((array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT COUNT(*) AS n FROM %s WHERE yyyymmdd = %d', $this->cube(), $this->yyyymmdd)))['n'];
        $before = $count();

        $result = $this->today($builder);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('candidate query', (string) $result['error']);
        $this->assertSame($before, $count(), 'the cube is unchanged');
    }

    public function testTheCandidateQueryExcludesRowsSqlAlreadyAnswers(): void
    {
        // A tagged arrival that also carries an engine query. It is not a
        // candidate at all -- `when` says tagged_search_terms IS NULL -- so PHP
        // never sees it and the tag stands.
        //
        // This does NOT test the COALESCE: with the row excluded there is no
        // computed value, so the fallback wins whichever way round the two are.
        // CubeStepTest asserts the expression shape directly.
        $row = $this->built('page_view', self::VISITOR_TAGGED_SEARCH, 8881000000000008, $this->t0);

        $this->assertSame('from the tag', $row['search_terms']);
    }

    public function testAnEngineThatWithheldTheTermGetsNullNotASentinel(): void
    {
        // v1 writes '(not provided)' here, and it is the most common "search
        // term" on the demo install -- 10,773 of them against 1,530 for the
        // top real one. A sentinel that looks like an observation is what 2.11
        // refuses.
        $row = $this->built('page_view', self::VISITOR_REFERRED, 8881000000000002, $this->t0);

        $this->assertNull($row['search_terms']);
    }

    public function testIsExitMarksTheLastEventOfAClosedSession(): void
    {
        $t = $this->t0;

        $this->assertSame(0, (int) $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t)['is_exit']);
        $this->assertSame(1, (int) $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t + 60000000)['is_exit'],
            'the last PAGE VIEW is the exit');
        $this->assertSame(0, (int) $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000)['is_exit'],
            'a click after it happened on the same page; the exit is the page, not the last event');
    }

    public function testASessionStillInsideTheTimeoutHasNoExit(): void
    {
        // The last event of a running session is not the exit yet, and a later
        // rebuild is what settles it.
        $row = $this->built('page_view', self::VISITOR_OPEN, 8881000000000004, $this->t_open);

        $this->assertSame(0, (int) $row['is_exit']);
    }

    /*
     * ENGAGED SESSIONS. Stamped on every row of a session when it had ten
     * seconds of engagement, two page views, or a goal event that is not on a
     * materialized event -- see Classes\Cube\IsEngagedSessionStep.
     */
    public function testTheFixturesSessionsAreJudgedEngagedOrNot(): void
    {
        $t = $this->t0;

        // Two page views, so engaged -- on EVERY row, the click included.
        foreach ([['page_view', $t], ['page_view', $t + 60000000], ['click', $t + 120000000]] as [$type, $ts]) {
            $this->assertSame(1, (int) $this->built($type, self::VISITOR_TAGGED, 8881000000000001, $ts)['is_engaged_session'],
                "$type of a two-page-view session");
        }

        // One page view, no engagement time, no goal.
        $this->assertSame(0, (int) $this->built('page_view', self::VISITOR_DIRECT, 8881000000000003, $t)['is_engaged_session']);
    }

    /**
     * Engagement time is summed across the session's events, and ten seconds is
     * the threshold: 10000 ms is engaged, 9999 is not.
     */
    public function testTenSecondsOfEngagementAcrossEventsIsEngaged(): void
    {
        $t = $this->t0;

        $this->seed('page_view', 7771000000000051, 8881000000000051, $t, ['engagement_msec' => null, 'page_path' => '/read']);
        $this->seed('scroll', 7771000000000051, 8881000000000051, $t + 1000000, ['engagement_msec' => 4000, 'page_path' => '/read']);
        $this->seed('user_engagement', 7771000000000051, 8881000000000051, $t + 2000000, ['engagement_msec' => 6000, 'page_path' => '/read']);

        $this->seed('page_view', 7771000000000052, 8881000000000052, $t, ['page_path' => '/skim']);
        $this->seed('user_engagement', 7771000000000052, 8881000000000052, $t + 1000000, ['engagement_msec' => 9999, 'page_path' => '/skim']);

        $this->rebuild();

        $this->assertSame(1, (int) $this->built('page_view', 7771000000000051, 8881000000000051, $t)['is_engaged_session'],
            '4000 + 6000 ms on two events is ten seconds');
        $this->assertSame(0, (int) $this->built('page_view', 7771000000000052, 8881000000000052, $t)['is_engaged_session'],
            '9999 ms is under the threshold');
    }

    /**
     * A goal event makes a session engaged -- unless a materialized event met it.
     * A goal triggered by session_start or first_visit marks a session that
     * merely began, or belonged to a new visitor.
     *
     * Seeded as ingest writes them (GoalMarking::goalEvent()): the trigger and
     * its materialized events at is_goal_event 0, and a goal row of its own,
     * named by the definition, carrying the trigger's ts and event type.
     */
    public function testAGoalEngagesASessionUnlessAMaterializedEventMetIt(): void
    {
        $t = $this->t0;

        // A page_view goal: one page view, and the goal row it met.
        $this->seed('page_view', 7771000000000053, 8881000000000053, $t, ['page_path' => '/thanks']);
        $this->seed('Thanks_page', 7771000000000053, 8881000000000053, $t, ['page_path' => '/thanks',
            'is_goal_event' => 1, 'goal_trigger_event_name' => 'page_view']);

        // A session_start goal: the landing page view, the session_start
        // materialized beside it, and the goal row session_start met.
        $this->seed('page_view', 7771000000000054, 8881000000000054, $t, ['page_path' => '/landing']);
        $this->seed('session_start', 7771000000000054, 8881000000000054, $t, ['page_path' => '/landing']);
        $this->seed('Any_session', 7771000000000054, 8881000000000054, $t, ['page_path' => '/landing',
            'is_goal_event' => 1, 'goal_trigger_event_name' => 'session_start']);

        // The same for first_visit.
        $this->seed('page_view', 7771000000000055, 8881000000000055, $t, ['page_path' => '/landing']);
        $this->seed('first_visit', 7771000000000055, 8881000000000055, $t, ['page_path' => '/landing']);
        $this->seed('New_visitor', 7771000000000055, 8881000000000055, $t, ['page_path' => '/landing',
            'is_goal_event' => 1, 'goal_trigger_event_name' => 'first_visit']);

        // A goal row stored before Update105, with no trigger recorded: read by
        // its own event type, which is the definition's name, so it engages.
        $this->seed('page_view', 7771000000000056, 8881000000000056, $t, ['page_path' => '/old']);
        $this->seed('Old_goal', 7771000000000056, 8881000000000056, $t, ['page_path' => '/old',
            'is_goal_event' => 1]);

        $this->rebuild();

        $engaged = fn (int $visitor, int $session): int =>
            (int) $this->built('page_view', $visitor, $session, $t)['is_engaged_session'];

        $this->assertSame(1, $engaged(7771000000000053, 8881000000000053), 'a page_view goal engages');
        $this->assertSame(0, $engaged(7771000000000054, 8881000000000054), 'a goal met by session_start does not');
        $this->assertSame(0, $engaged(7771000000000055, 8881000000000055), 'a goal met by first_visit does not');
        $this->assertSame(1, $engaged(7771000000000056, 8881000000000056), 'a goal row with no trigger engages');

        $this->assertSame(0, (int) $this->built('Any_session', 7771000000000054, 8881000000000054, $t)['is_engaged_session'],
            'stamped on every row of the session, the goal row included');
    }

    /**
     * THE DEEPEST SCROLL OF EACH PAGE VIEW. A page view hidden and shown again
     * sends a second, deeper scroll; only the deepest is flagged, per page view,
     * so the Scroll Depth report counts each page view once.
     */
    public function testTheDeepestScrollOfEachPageViewIsFlagged(): void
    {
        $t = $this->t0;
        $v = 7771000000000091;
        $s = 8881000000000091;

        $this->seed('page_view', $v, $s, $t, ['page_path' => '/long', 'event_seq' => 1]);
        $this->seed('scroll', $v, $s, $t + 1000000, ['page_path' => '/long', 'scroll_depth' => 25, 'event_seq' => 2]);
        $this->seed('scroll', $v, $s, $t + 2000000, ['page_path' => '/long', 'scroll_depth' => 75, 'event_seq' => 3]);

        $this->seed('page_view', $v, $s, $t + 3000000, ['page_path' => '/next', 'event_seq' => 4]);
        // Two at one depth: one of them, the first, is the deepest.
        $this->seed('scroll', $v, $s, $t + 4000000, ['page_path' => '/next', 'scroll_depth' => 50, 'event_seq' => 5]);
        $this->seed('scroll', $v, $s, $t + 5000000, ['page_path' => '/next', 'scroll_depth' => 50, 'event_seq' => 6]);

        $this->rebuild();

        $flag = fn (string $type, int $ts): int => (int) $this->built($type, $v, $s, $ts)['is_deepest_scroll'];

        $this->assertSame(0, $flag('scroll', $t + 1000000), 'the shallower scroll of /long');
        $this->assertSame(1, $flag('scroll', $t + 2000000), 'the deeper scroll of /long');
        $this->assertSame(1, $flag('scroll', $t + 4000000), 'the first of two at the same depth');
        $this->assertSame(0, $flag('scroll', $t + 5000000));
        $this->assertSame(0, $flag('page_view', $t), 'only scroll events are flagged');
    }

    /** The session's first event is its entrance, and only that one. */
    public function testIsEntranceMarksTheFirstEventOfTheSession(): void
    {
        $t = $this->t0;

        $this->assertSame(1, (int) $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t)['is_entrance']);
        $this->assertSame(0, (int) $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t + 60000000)['is_entrance']);
        $this->assertSame(0, (int) $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000)['is_entrance']);
    }

    /**
     * DEVICE ORDER, as for is_exit: the event the device counted first is the
     * entrance, even when it arrived after another.
     */
    public function testIsEntranceFollowsDeviceOrderRatherThanArrivalOrder(): void
    {
        $t = $this->t0;

        // Arrived second, happened first.
        $this->seed('page_view', 7771000000000061, 8881000000000061, $t + 5000000, ['event_seq' => 1, 'page_path' => '/first']);
        $this->seed('page_view', 7771000000000061, 8881000000000061, $t, ['event_seq' => 2, 'page_path' => '/second']);

        $this->rebuild();

        $this->assertSame(1, (int) $this->built('page_view', 7771000000000061, 8881000000000061, $t + 5000000)['is_entrance']);
        $this->assertSame(0, (int) $this->built('page_view', 7771000000000061, 8881000000000061, $t)['is_entrance']);
    }

    /**
     * The landing page view is the entrance, not the session_start or first_visit
     * materialized beside it, which share its sequence and its instant: only a
     * page view can be an entrance.
     */
    public function testTheEntranceIsTheCarrierNotAMaterializedEvent(): void
    {
        $t = $this->t0;

        foreach (['page_view', 'session_start', 'first_visit'] as $type) {
            $this->seed($type, 7771000000000062, 8881000000000062, $t, ['event_seq' => 1, 'page_path' => '/landing']);
        }

        $this->rebuild();

        $this->assertSame(1, (int) $this->built('page_view', 7771000000000062, 8881000000000062, $t)['is_entrance']);
        $this->assertSame(0, (int) $this->built('session_start', 7771000000000062, 8881000000000062, $t)['is_entrance']);
        $this->assertSame(0, (int) $this->built('first_visit', 7771000000000062, 8881000000000062, $t)['is_entrance']);
    }

    /**
     * A session spanning a tracker upgrade enters on its UNSEQUENCED page view.
     * It happened first; a missing sequence counts as 0, not as absent -- a bare
     * MIN(event_seq) would skip it and name a later page the entrance.
     */
    public function testAMixedSessionEntersOnItsUnsequencedPageView(): void
    {
        $t = $this->t0;

        $pre  = $this->built('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t);
        $last = $this->built('page_view', self::VISITOR_MIXED_SEQ, 8881000000000015, $t + 20000000);

        $this->assertNull($pre['event_seq'], 'the pre-upgrade row must carry no sequence');

        $this->assertSame(1, (int) $pre['is_entrance']);
        $this->assertSame(0, (int) $last['is_entrance']);
    }

    /** A session with no page view has no entrance and no exit. */
    public function testASessionWithNoPageViewHasNoEntranceOrExit(): void
    {
        $t = $this->t0;

        $this->seed('purchase', 7771000000000063, 8881000000000063, $t, ['event_seq' => 1]);
        $this->seed('custom_signup', 7771000000000063, 8881000000000063, $t + 1000000, ['event_seq' => 2]);

        $this->rebuild();

        foreach ([['purchase', $t], ['custom_signup', $t + 1000000]] as [$type, $ts]) {
            $row = $this->built($type, 7771000000000063, 8881000000000063, $ts);
            $this->assertSame(0, (int) $row['is_entrance'], $type);
            $this->assertSame(0, (int) $row['is_exit'], $type);
        }
    }

    public function testBuiltAtIsStampedAndConstantWithinThePartition(): void
    {
        $t = $this->t0;

        $a = $this->built('page_view', self::VISITOR_TAGGED, 8881000000000001, $t);
        $b = $this->built('page_view', self::VISITOR_DIRECT, 8881000000000003, $t);

        $this->assertGreaterThan(0, (int) $a['built_at']);
        $this->assertSame($a['built_at'], $b['built_at'],
            'One run writes one partition, so the as-of is the same on all of it.');
    }

    public function testRebuildingTwiceProducesTheSameRows(): void
    {
        $t   = $this->t0;
        $before = $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000);

        $this->rebuild();

        $after = $this->built('click', self::VISITOR_TAGGED, 8881000000000001, $t + 120000000);

        unset($before['built_at'], $after['built_at']);

        $this->assertSame($before, $after,
            'Convergent: the scheduler runs a missed occurrence once, not once per occurrence.');
    }

    public function testLastSeenIsAdvancedForVisitorsInThePartition(): void
    {
        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT last_seen FROM %s WHERE visitor_id = %d',
            $this->table('base.visitor_acquisition'), self::VISITOR_TAGGED));

        $this->assertSame((int) substr((string) $this->yyyymmdd, 0, 6), (int) $row['last_seen']);
    }
}
