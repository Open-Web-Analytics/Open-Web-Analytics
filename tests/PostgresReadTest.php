<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/fixtures/PostgresReader.php';

use OWA\Core\Db\DriverDialect;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\MysqlStore;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Base\Classes\ResultSetManager;
use OWA\Module\Redshift\Classes\RedshiftDialect;

/**
 * Reports read in RedshiftDialect on a Postgres server answer as they do from
 * MySQL.
 *
 * The fixture cube is written in MySQL and copied, row for row, into a table
 * of the same name on Postgres, its columns typed by
 * RedshiftDialect::columnType(). Each query runs twice through
 * ResultSetManager: once on the MySQL cube, once through a `cube_stores` filter
 * whose store reads the Postgres one, and the two answers must be the same.
 * RedshiftDataApiReadTest runs every test here again with the Postgres reads
 * made through DataApiDb.
 *
 * Needs both the OWA database and OWA_TEST_PGSQL_DSN (fixtures/PostgresReader.php),
 * and skips without either, unless OWA_TEST_PGSQL_REQUIRED is set, as CI's
 * Postgres job sets it: there a missing server fails.
 *
 * The fixture keeps one spelling of each value. MySQL groups and compares text
 * case-blind; Postgres, unlike a Redshift database created CASE_INSENSITIVE,
 * does not, so values differing only in case would answer differently here for
 * a reason that is not the dialect's.
 */
class PostgresReadTest extends TestCase
{
    const PROPERTY = 7794000000000001;
    const SITE     = 'postgres-read-fixture';

    private static ?PostgresReader $postgres = null;

    /** What the reads run on: the Postgres connection, or what readerOn() makes of it. */
    private static ?\OWA\Core\Db $reader = null;

    private static string $skip = '';

    public static function setUpBeforeClass(): void
    {
        \OWA\Core\CoreAPI::registerFilter('cube_stores', [PostgresReadTestPicker::class, 'types']);

        self::$postgres = PostgresReader::fromEnvironment();

        if (!owa_test_db_available()) {
            self::$skip = 'OWA database not reachable; the fixture cube is built in it.';
            return;
        }

        if (self::$postgres === null || !self::$postgres->connect()) {
            self::$skip = 'No Postgres server: set OWA_TEST_PGSQL_DSN, with pdo_pgsql loaded.';
            self::$postgres = null;
            return;
        }

        self::$reader = static::readerOn(self::$postgres);

        self::dropFixture();
        self::createFixture();
    }

    /**
     * The connection the reads run on, given the Postgres one; it in this
     * class. RedshiftDataApiReadTest gives a DataApiDb whose Data API is
     * this server.
     */
    protected static function readerOn(PostgresReader $postgres): \OWA\Core\Db
    {
        return $postgres;
    }

    public static function tearDownAfterClass(): void
    {
        PostgresReadTestPicker::use(null);

        if (owa_test_db_available()) {
            self::dropFixture();
        }

        self::$postgres?->query(sprintf('DROP TABLE IF EXISTS %s', Cubes::tableFor(self::PROPERTY)));

        self::$reader = null;
    }

    protected function setUp(): void
    {
        PostgresReadTestPicker::use(null);

        if (self::$skip !== '') {
            if (getenv('OWA_TEST_PGSQL_REQUIRED')) {
                $this->fail(self::$skip);
            }

            $this->markTestSkipped(self::$skip);
        }
    }

    protected function tearDown(): void
    {
        PostgresReadTestPicker::use(null);
    }

    // ---- the dialect, method by method ----------------------------------

    /** Each Dialect method answers on Postgres in RedshiftDialect as it does on MySQL. */
    public function testEachSpellingMeansWhatMysqlsDoes(): void
    {
        $cases = [
            'contains, a % in the needle is a character' => fn ($d) => $d->contains($d->literal('a%b'), $d->literal('xa%by')),
            'contains, not a wildcard'                    => fn ($d) => $d->contains($d->literal('a%b'), $d->literal('axxb')),
            'contains, an _ is a character'               => fn ($d) => $d->contains($d->literal('a_b'), $d->literal('axb')),
            'contains, case-blind'                        => fn ($d) => $d->contains($d->literal('PRICING'), $d->literal('/pricing/plans')),
            'contains, in NULL'                           => fn ($d) => $d->contains($d->literal('a'), 'NULL'),
            'notContains'                                 => fn ($d) => $d->notContains($d->literal('zz'), $d->literal('/pricing')),
            'notContains, present'                        => fn ($d) => $d->notContains($d->literal('ric'), $d->literal('/pricing')),
            'startsWith'                                  => fn ($d) => $d->startsWith($d->literal('/Blog'), $d->literal('/blog/one')),
            'startsWith, later'                           => fn ($d) => $d->startsWith($d->literal('one'), $d->literal('/blog/one')),
            'matches, anchored, case-blind'               => fn ($d) => $d->matches($d->literal('/Blog/One'), $d->literal('^/blog/[a-z]+$')),
            'matches, alternation'                        => fn ($d) => $d->matches($d->literal('/b'), $d->literal('^/(a|b)$')),
            'matches, no'                                 => fn ($d) => $d->matches($d->literal('/c'), $d->literal('^/(a|b)$')),
            'matches, the numeric pattern'                => fn ($d) => $d->matches($d->literal('-12.5'), $d->literal('^[-+]?[0-9]*[.]?[0-9]+$')),
            'matches, NULL'                               => fn ($d) => $d->matches('NULL', $d->literal('a')),
            'notMatches'                                  => fn ($d) => $d->notMatches($d->literal('/c'), $d->literal('^/(a|b)$')),
        ];

        foreach ($cases as $name => $condition) {
            $this->assertSame(
                $this->truth($this->mysql(), $condition(new DriverDialect())),
                $this->truth(self::$reader, $condition(new RedshiftDialect())),
                $name);
        }

        $values = [
            'literal, a quote and a backslash' => fn ($d) => $d->literal("it's a\\b"),
            'literal, backslashes only'        => fn ($d) => $d->literal('\\\\'),
            'text of a bigint'                 => fn ($d) => $d->text('9007199254740993'),
            'text of NULL'                     => fn ($d) => $d->text('NULL'),
            'concat'                           => fn ($d) => $d->concat([$d->literal('v'), '42', $d->literal('/x')]),
            'concat, NULL'                     => fn ($d) => $d->concat([$d->literal('v'), 'NULL']),
            'groupKey'                         => fn ($d) => $d->groupKey([$d->literal('va'), $d->literal('n'), '7']),
            // A bigint column with no value, as the funnel's subject reads it.
            'the funnel subject'               => fn ($d) => sprintf('(SELECT MIN(%s) FROM %s e)',
                $d->concat(['COALESCE(' . $d->text('NULLIF(e.visitor_id, e.visitor_id)') . ", '')",
                    $d->literal(':'), 'e.session_id']), Cubes::tableFor(self::PROPERTY)),
            'the funnel tie'                   => fn ($d) => sprintf('(SELECT MIN(%s) FROM %s e)', $d->text('e.ts'),
                Cubes::tableFor(self::PROPERTY)),
        ];

        foreach ($values as $name => $expression) {
            $this->assertSame(
                $this->value($this->mysql(), $expression(new DriverDialect())),
                $this->value(self::$reader, $expression(new RedshiftDialect())),
                $name);
        }
    }

    /** The calendar parts, over the days where they are easiest to get wrong. */
    public function testCalendarPartsMatchMysqlsOnEveryKindOfDay(): void
    {
        $days = [
            20210101, // a Friday in ISO week 53 of 2020
            20210103, // a Sunday, still week 53
            20210104, // Monday of week 1
            20241229, // Sunday
            20241230, // a Monday in December that is week 1 of 2025
            20240229, // leap day
            20241231, // day 366
            20261231, // a Thursday in week 53
            20270101,
        ];

        foreach (['dayOfWeek', 'dayOfYear', 'weekOfYear'] as $part) {
            foreach ($days as $day) {
                $mysql    = $this->value($this->mysql(), (new DriverDialect())->calendarPart($part, (string) $day));
                $postgres = $this->value(self::$reader, (new RedshiftDialect())->calendarPart($part, (string) $day));

                $this->assertSame($mysql, $postgres, "$part of $day");
            }
        }

        $this->assertSame('6', $this->value(self::$reader, (new RedshiftDialect())->calendarPart('dayOfWeek', '20210101')),
            'Friday is 6, counting Sunday as 1');
    }

    // ---- reports ---------------------------------------------------------

    /** Every declared dimension, with the metrics a report puts beside it. */
    public function testEveryDimensionReadsTheSameFromBothStores(): void
    {
        $declaration = include \OWA\Core\Env::root() . '/modules/Base/config/dimensions.php';
        $dimensions  = array_keys((array) $declaration['dimensions']);

        $this->assertGreaterThan(40, count($dimensions));

        $read = 0;

        foreach ($dimensions as $dimension) {
            $mysql = $this->read(false, self::METRICS, [$dimension]);

            if ($mysql['errors']) {
                // A dimension these metrics do not go with is refused before any SQL.
                $this->assertSame($mysql, $this->read(true, self::METRICS, [$dimension]), $dimension);
                continue;
            }

            $this->assertSame($mysql, $this->read(true, self::METRICS, [$dimension]), $dimension);
            $read++;
        }

        $this->assertGreaterThan(40, $read, 'most dimensions must have been read, not refused');
    }

    /** Two dimensions at once, and every metric with none. */
    public function testTheTotalsAndAPairOfDimensionsReadTheSame(): void
    {
        foreach ([[], ['date', 'pagePath'], ['sessionChannel', 'dayOfWeek'], ['pagePathPlusQuery', 'eventName']] as $dimensions) {
            $mysql = $this->read(false, self::ALL_METRICS, $dimensions);

            $this->assertSame([], $mysql['errors'], implode(', ', $dimensions));
            $this->assertSame($mysql, $this->read(true, self::ALL_METRICS, $dimensions), implode(', ', $dimensions));
        }
    }

    /** Each filter operator, on a dimension and on a metric. */
    public function testEveryFilterOperatorReadsTheSame(): void
    {
        $filters = [
            ['pagePath', '/pricing', '=='],
            ['pagePath', '/pricing', '!='],
            ['pagePath', 'PRIC', '=@'],
            ['pagePath', 'pric', '!@'],
            ['pagePath', 'a%b_c', '=@'],
            ['pagePath', '^/(pricing|blog)', '=~'],
            ['pagePath', '^/BLOG/', '!~'],
            ['eventName', 'page_view', '=='],
            ['pageViews', '1', '>'],
            ['eventCount', '3', '<='],
            ['isOutbound', 'yes', '=='],
        ];

        foreach ($filters as [$name, $value, $operator]) {
            $label = "$name $operator $value";
            $mysql = $this->read(false, ['eventCount', 'pageViews', 'sessions'], ['pagePath'], [[$name, $value, $operator]]);

            $this->assertSame([], $mysql['errors'], $label);
            $this->assertNotSame([], $mysql['rows'], "$label: the fixture must have rows to keep");
            $this->assertSame($mysql, $this->read(true, ['eventCount', 'pageViews', 'sessions'], ['pagePath'],
                [[$name, $value, $operator]]), $label);
        }
    }

    /** A ratio sorts in SQL, and an integer quotient would put the rows in another order. */
    public function testARatioSortsTheSame(): void
    {
        $sort = [['name' => 'pageViewsPerSession', 'descending' => true]];

        $mysql = $this->read(false, ['pageViewsPerSession', 'pageViews', 'sessions'], ['pagePath'], [], $sort, true);

        $this->assertGreaterThan(2, count(array_unique(array_column($mysql['rows'], 'pageViewsPerSession'))),
            'the fixture must give the pages different ratios');
        $this->assertSame($mysql, $this->read(true, ['pageViewsPerSession', 'pageViews', 'sessions'], ['pagePath'],
            [], $sort, true));
    }

    /**
     * A revenue amount converted at the rates of the last day before its own
     * (CurrencyConversion\Classes\Conversion), summed: the same total from
     * both stores, with the rates table copied as a Redshift cube's load
     * copies it.
     */
    public function testConvertedRevenueSumsTheSame(): void
    {
        $rates = \OWA\Module\CurrencyConversion\Classes\Rates::table();
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $rows  = 'zz_postgres_fx_rows';

        if ($db->tableExists($rates)) {
            $this->markTestSkipped('owa_exchange_rate already exists; this test creates and drops its own.');
        }

        $create = [
            $rates => '(day INTEGER NOT NULL, currency %s NOT NULL, rate DECIMAL(20,10) NOT NULL)',
            $rows  => '(currency %s, yyyymmdd INTEGER NOT NULL, amount BIGINT NOT NULL)',
        ];
        $insert = [
            sprintf("INSERT INTO %s (day, currency, rate) VALUES (20261218, 'USD', 1.0817), (20261218, 'JPY', 160.12), "
              . "(20261221, 'USD', 1.0901), (20261221, 'JPY', 161.40)", $rates),
            // A Monday after a weekend, a Tuesday, a day before any rate, the Property's own currency, none, and the euro.
            sprintf("INSERT INTO %s (currency, yyyymmdd, amount) VALUES ('JPY', 20261221, 100000), ('JPY', 20261222, 250000), "
              . "('JPY', 20261201, 5000), ('USD', 20261222, 1999), (NULL, 20261222, 700), ('EUR', 20261222, 1000)", $rows),
        ];

        try {
            foreach ([[$db, 'CHAR(3)'], [self::$postgres, 'VARCHAR(12)']] as [$conn, $char]) {
                foreach ($create as $table => $shape) {
                    $conn->query(sprintf('DROP TABLE IF EXISTS %s', $table));
                    $this->assertNotFalse($conn->query(sprintf('CREATE TABLE %s ' . $shape, $table, $char)), $conn->lastQueryError());
                }

                foreach ($insert as $sql) {
                    $this->assertNotFalse($conn->query($sql), $conn->lastQueryError());
                }
            }

            $sql = sprintf('SELECT SUM(round(r.amount * %s)) AS total FROM %s r',
                \OWA\Module\CurrencyConversion\Classes\Conversion::factorSql('r.currency', 'r.yyyymmdd', 'USD'), $rows);

            $mysql = (int) ($db->get_row($sql)['total'] ?? -1);

            // 100000 at the 18th's rates, 250000 at the 21st's, 5000 as reported, then USD and none as they are, and the euro at the 21st's.
            $this->assertSame(676 + 1689 + 5000 + 1999 + 700 + 1090, $mysql);
            $this->assertSame($mysql, (int) (self::$reader->get_row($sql)['total'] ?? -2), self::$reader->lastQueryError());
        } finally {
            foreach (array_keys($create) as $table) {
                $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));
                self::$postgres?->query(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
        }
    }

    // ---- reading -----------------------------------------------------------

    const METRICS = ['eventCount', 'pageViews', 'sessions', 'totalUsers', 'newUsers', 'entrances', 'exits',
        'engagedSessions', 'totalEngagementTime', 'transactionRevenue', 'exitRate', 'pageViewsPerSession'];

    const ALL_METRICS = ['eventCount', 'pageViews', 'exits', 'exitRate', 'entrances', 'goalEvents', 'goalValue',
        'formStarts', 'formSubmits', 'formSubmitRate', 'transactions', 'taxRevenue', 'shippingRevenue',
        'transactionRevenue', 'sessions', 'totalUsers', 'newUsers', 'scrolledUsers', 'pageViewsPerSession',
        'refunds', 'refundAmount', 'netRevenue', 'revenuePerTransaction', 'revenuePerSession', 'purchasingSessions',
        'ecommerceConversionRate', 'goalEventsPerSession', 'eventCountPerUser', 'pageViewsPerUser',
        'averageEngagementTimePerUser', 'revenuePerUser', 'goalEventsPerUser', 'sessionsPerUser', 'eventsPerSession',
        'totalEngagementTime', 'averageEngagementTimePerSession', 'averageEngagementTimePerPageView',
        'engagedSessions', 'bouncedSessions', 'engagementRate', 'bounceRate', 'engagedSessionsPerUser'];

    /**
     * One report, read from MySQL or from Postgres.
     *
     * @param list<string> $metrics
     * @param list<string> $dimensions
     * @param list<array{0: string, 1: string, 2: string}> $filters
     * @param list<array{name: string, descending?: bool}> $sort
     * @param bool $ordered whether the rows' order is part of the answer
     * @return array{errors: list<string>, rows: list<array<string, mixed>>, aggregates: array<string, mixed>}
     */
    private function read(bool $postgres, array $metrics, array $dimensions, array $filters = [], array $sort = [],
            bool $ordered = false): array
    {
        PostgresReadTestPicker::use($postgres ? new PostgresReadTestStore(self::$reader) : null);
        Cubes::forgetExistence();

        $before  = self::$reader->queryErrorCount();
        $queries = self::$reader->num_queries;

        $rsm = new ResultSetManager();
        $rsm->setMetrics($metrics);
        $rsm->setDimensions($dimensions ?: null);
        $rsm->setTimePeriod('date_range', self::day(1), self::day(0));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(100);

        foreach ($filters as [$name, $value, $operator]) {
            $rsm->addFilter($name, $value, $operator);
        }

        if ($sort) {
            $rsm->setSort($sort);
        }

        $rs = $rsm->getResults();

        if ($postgres) {
            $this->assertSame($before, self::$reader->queryErrorCount(),
                'Postgres refused a query: ' . self::$reader->lastQueryError());
        }

        // Each read is answered where it was meant to be, or the two could agree by both being MySQL's.
        if ($postgres && !$rs->errors) {
            $this->assertGreaterThan($queries, self::$reader->num_queries, 'the read ran on Postgres');
        } else {
            $this->assertSame($queries, self::$reader->num_queries, 'the read ran on MySQL');
        }

        $rows = array_map([self::class, 'values'], array_values((array) $rs->resultsRows));

        if (!$ordered) {
            usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
        }

        return [
            'errors'     => array_values((array) $rs->errors),
            'rows'       => $rows,
            'aggregates' => self::values((array) $rs->aggregates),
        ];
    }

    /**
     * A row's values, numbers compared as numbers: MySQL answers a SUM as
     * "4" where Postgres may answer "4.0000000000".
     *
     * @param array<string, mixed> $row name => cell
     * @return array<string, mixed>
     */
    private static function values(array $row): array
    {
        $values = [];

        foreach ($row as $name => $cell) {
            $value = is_array($cell) ? ($cell['value'] ?? null) : $cell;

            $values[$name] = is_numeric($value) ? round((float) $value, 6) : $value;
        }

        ksort($values);

        return $values;
    }

    private function mysql(): \OWA\Core\Db
    {
        return \OWA\Core\CoreAPI::dbSingleton();
    }

    /** '1', '0' or null: what the condition is on $db. */
    private function truth(\OWA\Core\Db $db, string $condition): ?string
    {
        return $this->value($db, "CASE WHEN $condition THEN 1 WHEN NOT ($condition) THEN 0 END");
    }

    /** One expression's value on $db, as text. */
    private function value(\OWA\Core\Db $db, string $expression): ?string
    {
        $before = $db->queryErrorCount();
        $row    = $db->get_row("SELECT $expression AS v");

        $this->assertSame($before, $db->queryErrorCount(), "refused: $expression: " . $db->lastQueryError());

        return $row['v'] === null ? null : (string) $row['v'];
    }

    // ---- the fixture -------------------------------------------------------

    private static function createFixture(): void
    {
        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Postgres read fixture',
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
            'name'        => 'Postgres read fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        owa_test_daily_partitions(Cubes::tableFor(self::PROPERTY), (int) self::day(3));

        foreach (self::rows() as $i => $row) {
            $event = Cubes::entityFor(self::PROPERTY);
            $event->setProperties($row + ['id' => 7794100000000000 + $i, 'site_id' => self::SITE]);

            if (!$event->create()) {
                throw new \RuntimeException('seeding the fixture cube failed: '
                    . \OWA\Core\CoreAPI::dbSingleton()->lastQueryError());
            }
        }

        self::copyToPostgres();
    }

    /**
     * Three visitors, four sessions over two days: page views, a click out, a
     * form, a goal and purchases in two currencies, with some text columns
     * NULL and a path holding % and _.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(): array
    {
        $today     = (int) self::day(0);
        $yesterday = (int) self::day(1);
        $ts        = strtotime(self::day(1) . ' 09:00:00') * 1000000;

        $v1 = 7794200000000001;
        $v2 = 7794200000000002;
        $v3 = 7794200000000003;

        $s1 = 7794300000000001;
        $s2 = 7794300000000002;
        $s3 = 7794300000000003;
        $s4 = 7794300000000004;

        // visitor, session, day, event, path, query, numbered, extra
        $events = [
            [$v1, $s1, $yesterday, 'session_start', '/pricing', null, 1, []],
            [$v1, $s1, $yesterday, 'page_view', '/pricing', null, 2, ['is_entrance' => 1, 'engagement_msec' => 4000]],
            [$v1, $s1, $yesterday, 'page_view', '/pricing', null, 3, ['engagement_msec' => 1000]],
            [$v1, $s1, $yesterday, 'page_view', '/blog/one', 'ref=nav', 3, ['engagement_msec' => 12000]],
            [$v1, $s1, $yesterday, 'page_view', '/blog/two', null, 4, ['is_exit' => 1, 'engagement_msec' => 2500,
                'is_deepest_scroll' => 1, 'scroll_depth' => 90]],
            [$v1, $s1, $yesterday, 'click', '/blog/two', null, 5, ['is_outbound' => 1,
                'target_url' => 'https://elsewhere.example/', 'target_host' => 'elsewhere.example']],
            [$v2, $s2, $yesterday, 'session_start', '/a%b_c', null, 1, []],
            [$v2, $s2, $yesterday, 'page_view', '/a%b_c', 'q=1', 2, ['is_entrance' => 1, 'is_exit' => 1,
                'engagement_msec' => 300]],
            [$v2, $s3, $today, 'session_start', '/pricing', null, null, ['prior_sessions' => 1]],
            [$v2, $s3, $today, 'page_view', '/pricing', null, null, ['prior_sessions' => 1, 'is_entrance' => 1]],
            [$v2, $s3, $today, 'form_start', '/signup', null, null, ['prior_sessions' => 1]],
            [$v2, $s3, $today, 'form_submit', '/signup', null, null, ['prior_sessions' => 1, 'is_goal_event' => 1,
                'value' => 500]],
            [$v2, $s3, $today, 'page_view', '/signup', null, null, ['prior_sessions' => 1, 'is_exit' => 1,
                'engagement_msec' => 9000]],
            [$v3, $s4, $today, 'session_start', '/', null, 1, []],
            [$v3, $s4, $today, 'page_view', '/', null, 2, ['is_entrance' => 1, 'engagement_msec' => 1500]],
            [$v3, $s4, $today, 'page_view', '/checkout', null, 3, ['engagement_msec' => 6000]],
            [$v3, $s4, $today, 'page_view', '/checkout', null, 3, ['engagement_msec' => 2000]],
            [$v3, $s4, $today, 'page_view', '/checkout', null, 3, ['is_exit' => 1, 'engagement_msec' => 500]],
            [$v3, $s4, $today, 'purchase', '/checkout', null, 4, ['transaction_id' => 'T-1', 'revenue' => 2500,
                'tax' => 200, 'shipping' => 300, 'currency' => 'USD']],
            [$v3, $s4, $today, 'purchase', '/checkout', null, 5, ['transaction_id' => 'T-2', 'revenue' => 1200,
                'currency' => 'JPY']],
        ];

        $engaged = [$s1 => 1, $s2 => 0, $s3 => 1, $s4 => 1];
        $source  = [$s1 => ['search.example', 'organic', 'Organic Search'], $s2 => ['(direct)', '(none)', 'Direct'],
            $s3 => ['news.example', 'referral', 'Referral'], $s4 => ['mail', 'email', 'Email']];

        $rows = [];
        $seqs = [];

        // A session's events numbered in order, where its beacons number them.
        foreach ($events as $i => [$visitor, $session, $day, $type, $path, $query, $seq, $extra]) {
            $seqs[$session] = ($seqs[$session] ?? 0) + 1;

            $rows[] = $extra + [
                'event_type'         => $type,
                'visitor_id'         => $visitor,
                'session_id'         => $session,
                'ts'                 => $ts + $i * 60000000 + ($day === $today ? 86400000000 : 0),
                'yyyymmdd'           => $day,
                'hhmm'               => 900 + $i,
                'event_seq'          => $seq === null ? null : $seqs[$session],
                'prior_sessions'     => 0,
                'page_path'          => $path,
                'page_query'         => $query,
                'page_location'      => 'https://example.test' . $path . ($query === null ? '' : '?' . $query),
                'host'               => 'example.test',
                'page_title'         => $path === '/' ? 'Home' : ucfirst(trim($path, '/')),
                'is_engaged_session' => $engaged[$session],
                'source'             => $source[$session][0],
                'medium'             => $source[$session][1],
                'channel'            => $source[$session][2],
                'device_type'        => $visitor === $v3 ? 'mobile' : 'desktop',
                'browser_type'       => $visitor === $v1 ? 'Firefox' : 'Chrome',
                'country'            => $visitor === $v2 ? 'France' : null,
                'built_at'           => 1,
            ];
        }

        return $rows;
    }

    /** The MySQL cube's rows, into a Postgres table of the same name and shape. */
    private static function copyToPostgres(): void
    {
        $table  = Cubes::tableFor(self::PROPERTY);
        $entity = Cubes::entityFor(self::PROPERTY);

        $columns = [];

        foreach ($entity->getColumns() as $name) {
            $columns[] = sprintf('%s %s', $name, RedshiftDialect::columnType($entity->getColumn($name)->get('data_type')));
        }

        $pg = self::$postgres;

        $pg->query(sprintf('DROP TABLE IF EXISTS %s', $table));

        if ($pg->query(sprintf('CREATE TABLE %s (%s)', $table, implode(', ', $columns))) === false) {
            throw new \RuntimeException('creating the Postgres cube failed: ' . $pg->lastQueryError());
        }

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf('SELECT * FROM %s', $table)) as $row) {
            $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($row)),
                \OWA\Core\Db::placeholders(count($row)));

            if ($pg->query($sql, array_values($row)) === false) {
                throw new \RuntimeException('copying a row to Postgres failed: ' . $pg->lastQueryError());
            }
        }
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), self::SITE));

        owa_test_remove_property(self::PROPERTY);

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }
    }

    private static function day(int $ago): string
    {
        return date('Ymd', strtotime("-$ago days"));
    }
}

/**
 * The `cube_stores` listener: a store named postgres, the Property's default,
 * while a read asks for it.
 */
final class PostgresReadTestPicker
{
    public static ?Store $store = null;

    public static function use(?Store $store): void
    {
        self::$store = $store;
        \OWA\Core\CoreAPI::setSetting('base', 'cube_default_store', $store ? 'postgres' : 'mysql');
    }

    public static function types($types)
    {
        if (self::$store !== null) {
            $types['postgres'] = ['label' => 'Postgres', 'active' => fn () => true, 'store' => fn () => self::$store, 'page' => ''];
        }

        return $types;
    }
}

/** The fixture's MySQL store, read on Postgres. */
final class PostgresReadTestStore implements Store
{
    private MysqlStore $inner;

    public function __construct(private \OWA\Core\Db $postgres)
    {
        $this->inner = new MysqlStore(PostgresReadTest::PROPERTY);
    }

    public function reader() { return $this->postgres; }
    public function exists() { return true; }
    public function propertyId() { return $this->inner->propertyId(); }
    public function table() { return $this->inner->table(); }
    public function create() { return $this->inner->create(); }
    public function replaceRefusal() { return $this->inner->replaceRefusal(); }
    public function spans() { return $this->inner->spans(); }
    public function coverFrom($day) { return $this->inner->coverFrom($day); }
    public function builtAt(array $span) { return $this->inner->builtAt($span); }
    public function holdsDaysBefore(array $span, $day) { return $this->inner->holdsDaysBefore($span, $day); }
    public function firstDay(array $sites) { return $this->inner->firstDay($sites); }
    public function countsByDay($from, $to) { return $this->inner->countsByDay($from, $to); }
    public function outsideSpans() { return $this->inner->outsideSpans(); }
    public function createStaging($name) { return $this->inner->createStaging($name); }
    public function takesTable() { return $this->inner->takesTable(); }
    public function wantsFile() { return $this->inner->wantsFile(); }
    public function load(\OWA\Module\Base\Classes\Cube\BuildOutput $output) { return $this->inner->load($output); }
    public function finish() { return $this->inner->finish(); }
    public function optimize(array $options, callable $report) { return $this->inner->optimize($options, $report); }
    public function columns($prefix = '') { return $this->inner->columns($prefix); }
    public function alterColumns(array $add, array $drop) { return $this->inner->alterColumns($add, $drop); }
    public function pruneBefore($day) { return $this->inner->pruneBefore($day); }
}
