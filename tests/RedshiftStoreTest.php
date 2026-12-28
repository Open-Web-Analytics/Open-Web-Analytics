<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\BuildOutput;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Export;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Redshift\Classes\DataApiDb;
use OWA\Module\Redshift\Classes\RedshiftDialect;
use OWA\Module\Redshift\Classes\RedshiftStore;

/**
 * RedshiftStore against a scripted Data API and an S3 bucket in memory: the
 * spans it computes, what it sends to load a build output's files, and the
 * staging table it makes in MySQL. What those statements do on a server is
 * RedshiftStorePostgresTest's.
 */
final class RedshiftStoreTest extends TestCase
{
    const PROPERTY = 7795000000000001;


    const TARGET = ['workgroup' => 'owa-ci', 'database' => 'owa', 'region' => 'us-east-1'];

    /** @var list<array{yyyymmdd: int, built_at: int}> what the GROUP BY of days answers */
    private array $days = [];

    /** @var array<string, string> column => the answer to replace a batch statement starting with it */
    private array $failing = [];

    /** @var array<string, int> column => its Redshift VARCHAR bytes, in place of the entity's */
    private array $narrow = [];

    /** @var list<string> custom dimension columns the Redshift cube carries */
    private array $extra = [];

    private DataApiScript $api;

    private S3Memory $s3;

    /** @var array<string, mixed> */
    private array $was = [];

    protected function setUp(): void
    {
        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_prefix', 'cube_rebuild_window_days'] as $name) {
            $this->was[$name] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('base', 'aws_s3_prefix', 'owa/');
        CoreAPI::setSetting('base', 'cube_rebuild_window_days', 7);

        $this->api = new DataApiScript(fn (string $sql) => $this->answer($sql));
        $this->s3  = new S3Memory();

        \OWA\Module\Redshift\Classes\CopyAccess::$sts_handler = new StsMemory();
        \OWA\Module\Redshift\Classes\CopyAccess::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $name => $value) {
            CoreAPI::setSetting('base', $name, $value);
        }

        \OWA\Module\Redshift\Classes\CopyAccess::$sts_handler = null;
        \OWA\Module\Redshift\Classes\CopyAccess::forget();

        if (owa_test_db_available()) {
            CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s', $this->staging()));
            \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);
        }
    }

    // ---- spans --------------------------------------------------------------

    public function testSpansAreDailyFromTheMonthTheWindowReachesAndMonthlyBefore(): void
    {
        $this->days = [['yyyymmdd' => 20260310, 'built_at' => 5], ['yyyymmdd' => 20261120, 'built_at' => 6]];

        $spans = $this->store()->spans();

        $this->assertSame(['name' => 'p20260301', 'start' => '20260301', 'less_than' => '20260401'], $spans[0]);
        $this->assertSame(['name' => 'p20261101', 'start' => '20261101', 'less_than' => '20261201'], $spans[8],
            'November is before the window (December 18 on)');
        $this->assertSame(['name' => 'p20261201', 'start' => '20261201', 'less_than' => '20261202'], $spans[9]);
        $this->assertSame(['name' => 'p20270131', 'start' => '20270131', 'less_than' => '20270201'], end($spans),
            'through the month after this one');
        $this->assertCount(9 + 31 + 31, $spans);

        for ($i = 1; $i < count($spans); $i++) {
            $this->assertSame($spans[$i - 1]['less_than'], $spans[$i]['start'], 'no gap and no overlap');
        }
    }

    public function testTheWindowReachingBackIntoLastMonthMakesItDaily(): void
    {
        $store = $this->store('20261203');

        $this->assertSame('p20261101', $store->spans()[0]['name']);
        $this->assertSame('20261102', $store->spans()[0]['less_than']);
    }

    public function testSpansReachAnyLaterDayTheCubeHolds(): void
    {
        $this->days = [['yyyymmdd' => 20270415, 'built_at' => 1]];

        $spans = $this->store()->spans();

        $this->assertSame('20270501', end($spans)['less_than']);
    }

    public function testCoverFromReachesBackWithoutAddingAnything(): void
    {
        $store  = $this->store();
        $result = $store->coverFrom(20250615);

        $this->assertSame(['added' => [], 'start' => '20250601', 'covered' => true], $result);
        $this->assertSame('p20250601', $store->spans()[0]['name']);
        $this->assertSame(['name' => '', 'rows' => 0], $store->outsideSpans());
    }

    public function testBuiltAtIsTheEarliestOfTheSpansDaysAndTheDaysAreReadOnce(): void
    {
        $this->days = [
            ['yyyymmdd' => 20260302, 'built_at' => 900],
            ['yyyymmdd' => 20260320, 'built_at' => 700],
            ['yyyymmdd' => 20261224, 'built_at' => 800],
        ];

        $store = $this->store();

        $this->assertSame(700, $store->builtAt(['name' => 'p20260301', 'start' => '20260301', 'less_than' => '20260401']));
        $this->assertSame(800, $store->builtAt(['name' => 'p20261224', 'start' => '20261224', 'less_than' => '20261225']));
        $this->assertNull($store->builtAt(['name' => 'p20261225', 'start' => '20261225', 'less_than' => '20261226']));
        $this->assertTrue($store->holdsDaysBefore(['name' => 'p20260301', 'start' => '20260301', 'less_than' => '20260401'], 20260303));
        $this->assertFalse($store->holdsDaysBefore(['name' => 'p20260301', 'start' => '20260301', 'less_than' => '20260401'], 20260302));

        $this->assertCount(1, array_filter($this->api->sql, fn ($sql) => str_contains($sql, 'GROUP BY yyyymmdd')));
    }

    // ---- load ---------------------------------------------------------------

    public function testASpanIsReplacedByDeleteAndCopyInOneTransactionAndTheFileIsDeleted(): void
    {
        $this->needsDb();

        $store = $this->store();
        $this->stage([
            ['id' => 1, 'built_at' => 1700, 'page_title' => "Caf\u{e9} \"quoted\" it's a \\ path\nline", 'page_query' => ''],
            ['id' => 2, 'built_at' => 1600, 'page_title' => null],
        ]);

        $this->assertSame(Store::REPLACED, $store->load($this->exported()));

        $batch = $this->api->batches[0];
        $this->assertCount(2, $batch);
        $this->assertSame(sprintf('DELETE FROM %s WHERE yyyymmdd >= 20261224 AND yyyymmdd < 20261225', $this->table()), $batch[0]);
        $this->assertMatchesRegularExpression(sprintf(
            "~^COPY %s \\(id, event_type, .*, is_deepest_scroll\\) FROM 's3://owa-example-bucket/owa/redshift/%s/20261224_20261225_[0-9a-z]+-cube\\.json\\.gz' "
          . "ACCESS_KEY_ID 'ASIASESSION1' SECRET_ACCESS_KEY 'session/secret\\+1' SESSION_TOKEN 'session-token-1' FORMAT AS JSON 'auto' GZIP TRUNCATECOLUMNS$~",
            $this->table(), $this->table()), $batch[1]);

        [$put, $delete] = $this->s3->log;
        $this->assertStringStartsWith('PutObject owa-example-bucket/owa/redshift/', $put);
        $this->assertSame(str_replace('PutObject', 'DeleteObject', $put), $delete);
        $this->assertSame([], $this->s3->objects, 'deleted once loaded');
    }

    /**
     * A load brings the rows of the tables its queries also read, for its days
     * and the lookback before them -- the exchange rates -- in the same
     * transaction as the cube's rows.
     */
    public function testALoadBringsTheRatesItsDaysAreConvertedWith(): void
    {
        $this->needsDb();
        $this->withRates(function () {
            $this->s3->fail = 'DeleteObject';   // keeps the files to read
            $this->stage([['id' => 1, 'built_at' => 1700]]);

            $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));

            $rates = \OWA\Module\CurrencyConversion\Classes\Rates::table();

            $this->assertCount(1, array_filter($this->api->sql, fn ($sql) => $sql === sprintf(
                'CREATE TABLE IF NOT EXISTS %s (day INTEGER NOT NULL, currency VARCHAR(12) NOT NULL, rate DECIMAL(20,10) NOT NULL, '
              . 'source VARCHAR(64) NOT NULL, fetched_at BIGINT NOT NULL) DISTSTYLE ALL SORTKEY (day)', $rates)));

            $batch = $this->api->batches[0];

            $this->assertCount(4, $batch, 'the cube and the rates, one transaction');
            $this->assertSame(sprintf('DELETE FROM %s WHERE day >= 20261214 AND day < 20261225', $rates), $batch[2],
                'the day and the ten days before it');
            $this->assertMatchesRegularExpression(sprintf("~^COPY %s \\(day, currency, rate, source, fetched_at\\) FROM '.*-lookup-%s\\.json\\.gz' "
              . "ACCESS_KEY_ID '.*' FORMAT AS JSON 'auto' GZIP$~", $rates, preg_quote(\OWA\Module\CurrencyConversion\Classes\Rates::ENTITY, '~')), $batch[3]);

            $file = '';

            foreach ($this->s3->objects as $key => $body) {
                $file = str_contains($key, '-lookup-') ? (string) gzdecode((string) $body) : $file;
            }

            $this->assertSame([20261220, 20261223], array_map(fn ($line) => (int) json_decode($line, true)['day'],
                explode("\n", rtrim($file, "\n"))), 'not 20261201, before the lookback, nor 20261225, after the day');
        });
    }

    /** Without a bucket, the rates are inserted once the cube's rows are in. */
    public function testWithoutABucketTheRatesAreInsertedAfterTheCube(): void
    {
        $this->needsDb();
        $this->withRates(function () {
            CoreAPI::setSetting('base', 'aws_s3_bucket', '');
            $this->stage([['id' => 1, 'built_at' => 1700]]);

            $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));

            $rates = \OWA\Module\CurrencyConversion\Classes\Rates::table();

            $this->assertSame([
                sprintf('DELETE FROM %s WHERE day >= 20261214 AND day < 20261225', $rates),
                sprintf("INSERT INTO %s (day, currency, rate, source, fetched_at) VALUES "
                  . "(20261220, 'USD', 1.0817000000, 'ecb', 1), (20261223, 'USD', 1.0901000000, 'ecb', 1)", $rates),
            ], $this->api->batches[1]);
        });
    }

    public function testRatesThatCannotBeInsertedLeaveTheCubeLoadedAndAreLogged(): void
    {
        $this->needsDb();
        $this->withRates(function () {
            CoreAPI::setSetting('base', 'aws_s3_bucket', '');

            $rates = \OWA\Module\CurrencyConversion\Classes\Rates::table();

            $this->failing = ['DELETE FROM ' . $rates => 'permission denied for relation ' . $rates];
            $this->stage([['id' => 1, 'built_at' => 1700]]);

            $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));
        });
    }

    /**
     * Runs $fn with owa_exchange_rate holding a few rates and the conversion
     * module's lookup table listed; skipped where the table already exists.
     */
    private function withRates(callable $fn): void
    {
        $entity = CoreAPI::entityFactory(\OWA\Module\CurrencyConversion\Classes\Rates::ENTITY);
        $db     = CoreAPI::dbSingleton();

        if ($db->tableExists($entity->getTableName())) {
            $this->markTestSkipped('owa_exchange_rate already exists; this test creates and drops its own.');
        }

        $this->assertTrue((bool) $entity->createTable());

        $listeners = CoreAPI::getEventDispatch()->listenersByFilterType;
        CoreAPI::registerFilter('cube_lookup_tables', \OWA\Module\CurrencyConversion\Classes\Conversion::class . '::lookupTables');

        try {
            foreach ([[20261201, '1.0500'], [20261220, '1.0817'], [20261223, '1.0901'], [20261225, '1.1000']] as [$day, $rate]) {
                $db->query(sprintf("INSERT INTO %s (day, currency, rate, source, fetched_at) VALUES (%d, 'USD', %s, 'ecb', 1)",
                    $entity->getTableName(), $day, $rate));
            }

            $fn();
        } finally {
            CoreAPI::getEventDispatch()->listenersByFilterType = $listeners;
            $db->query(sprintf('DROP TABLE IF EXISTS %s', $entity->getTableName()));
        }
    }

    public function testEachRowIsAJsonObjectOfStringsWithANullLeftOut(): void
    {
        $this->needsDb();

        $this->s3->fail = 'DeleteObject';   // keeps the file to read
        $this->stage([
            ['id' => 1, 'built_at' => 1700, 'page_title' => "Caf\u{e9} \"quoted\" it's a \\ path\nline", 'page_query' => ''],
            ['id' => 2, 'built_at' => 1600, 'page_title' => null],
        ]);

        $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));

        $lines = explode("\n", rtrim((string) gzdecode((string) reset($this->s3->objects)), "\n"));
        $this->assertCount(2, $lines);

        $first  = json_decode($lines[0], true);
        $second = json_decode($lines[1], true);

        $this->assertSame("Caf\u{e9} \"quoted\" it's a \\ path\nline", $first['page_title']);
        $this->assertSame('', $first['page_query'], 'an empty string is kept');
        $this->assertSame('1', $first['id'], 'a number is a string');
        $this->assertSame('20261224', $first['yyyymmdd']);
        $this->assertArrayNotHasKey('page_title', $second, 'a NULL is left out');
        $this->assertStringContainsString("Caf\u{e9}", $lines[0], 'UTF-8 as it is');
    }

    public function testAfterALoadTheDaysAreReadAgain(): void
    {
        $this->needsDb();

        $this->days = [['yyyymmdd' => 20261224, 'built_at' => 10]];

        $store = $this->store();
        $this->assertSame(10, $store->builtAt($this->day()));

        $this->stage([['id' => 1, 'built_at' => 1700]]);
        $store->load($this->exported());

        $this->days = [['yyyymmdd' => 20261224, 'built_at' => 1700]];

        $this->assertSame(1700, $store->builtAt($this->day()));
        $this->assertCount(2, array_filter($this->api->sql, fn ($sql) => str_contains($sql, 'GROUP BY yyyymmdd')));
    }

    public function testAnEmptySpanIsOnlyDeleted(): void
    {
        $this->needsDb();

        $this->stage([]);

        $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));
        $this->assertSame([[sprintf('DELETE FROM %s WHERE yyyymmdd >= 20261224 AND yyyymmdd < 20261225', $this->table())]],
            $this->api->batches);
        $this->assertSame([], $this->s3->log);
    }

    public function testAnotherWriteToTheSameRowsIsBusyAndTheFileIsStillDeleted(): void
    {
        $this->needsDb();

        $this->failing['COPY'] = 'ERROR: 1023 DETAIL: Serializable isolation violation on table - 100123';
        $this->stage([['id' => 1, 'built_at' => 1700]]);

        $this->assertSame(Store::BUSY, $this->store()->load($this->exported()));
        $this->assertSame([], $this->s3->objects);
    }

    public function testAFailedCopySaysWhyAndTheFileIsStillDeleted(): void
    {
        $this->needsDb();

        $this->failing['COPY'] = "ERROR: Load into table failed. Check 'sys_load_error_detail'";
        $this->stage([['id' => 1, 'built_at' => 1700]]);

        $error = $this->store()->load($this->exported());

        $this->assertStringContainsString('loading Redshift failed: ERROR: Load into table failed', $error);
        $this->assertSame([], $this->s3->objects);
    }

    public function testWithoutCredentialsForCopyNothingIsUploadedOrLoaded(): void
    {
        $this->needsDb();

        \OWA\Module\Redshift\Classes\CopyAccess::$sts_handler = static fn () => \GuzzleHttp\Promise\Create::rejectionFor(new \RuntimeException('no credentials'));
        $this->stage([['id' => 1, 'built_at' => 1700]]);

        $this->assertStringContainsString('no credentials for COPY to read S3 with: no credentials',
            $this->store()->load($this->exported()));
        $this->assertSame([], $this->s3->log);
        $this->assertSame([], $this->api->batches);
    }

    public function testAFailedUploadLoadsNothing(): void
    {
        $this->needsDb();

        $this->s3->fail = 'PutObject';
        $this->stage([['id' => 1, 'built_at' => 1700]]);

        $this->assertStringContainsString('uploading s3://owa-example-bucket/owa/redshift/',
            $this->store()->load($this->exported()));
        $this->assertSame([], $this->api->batches);
    }

    /** Read row by row only by INSERT: COPY takes the file whole. */
    public function testARowOutsideTheOutputsDaysIsRefusedWhenInserting(): void
    {
        $this->needsDb();

        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        $this->stage([['id' => 1, 'built_at' => 1700, 'yyyymmdd' => 20261223]]);

        $this->assertStringContainsString('holds 20261223, outside its days',
            $this->store()->load($this->exported()));
        $this->assertSame([], $this->api->batches);
    }

    /** COPY cuts it (TRUNCATECOLUMNS); an INSERT is cut here, at a character boundary. */
    public function testTextLongerThanItsColumnIsCutAtACharacterBoundaryWhenInserting(): void
    {
        $this->needsDb();

        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        $this->narrow = ['page_title' => 5];
        $this->stage([['id' => 1, 'built_at' => 1700, 'page_title' => "ab\u{e9}\u{e9}"]]);

        $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));

        $inserts = array_values(array_filter($this->api->sql, fn ($sql) => str_starts_with($sql, 'INSERT INTO ' . $this->table() . '_load ')));
        $this->assertStringContainsString("'ab\u{e9}'", $inserts[0], 'the second é would be the 6th and 7th bytes');
        $this->assertStringNotContainsString("'ab\u{e9}\u{e9}'", $inserts[0]);
    }

    public function testWithoutABucketTheRowsAreInsertedIntoALoadTableAndSwappedInOneTransaction(): void
    {
        $this->needsDb();

        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        $title = str_repeat('x', 500);
        $rows  = [];

        for ($i = 1; $i <= 400; $i++) {
            $rows[] = ['id' => $i, 'built_at' => 1700, 'page_title' => $i === 1 ? "it's a \\ path" : $title];
        }

        $rows[] = ['id' => 401, 'built_at' => 1700, 'page_title' => null];

        $this->stage($rows);

        $this->assertSame(Store::REPLACED, $this->store()->load($this->exported()));

        $load    = $this->table() . '_load';
        $inserts = array_values(array_filter($this->api->sql, fn ($sql) => str_starts_with($sql, "INSERT INTO $load ")));

        $this->assertContains("DROP TABLE IF EXISTS $load", $this->api->sql);
        $this->assertContains(sprintf('CREATE TABLE %s (LIKE %s)', $load, $this->table()), $this->api->sql);
        $this->assertGreaterThan(1, count($inserts), 'cut into statements the Data API takes');

        foreach ($inserts as $insert) {
            $this->assertLessThan(DataApiDb::MAX_SQL_BYTES, strlen($insert));
        }

        $this->assertSame(401, array_sum(array_map(fn ($sql) => substr_count($sql, ", 'page_view', 'site-1', "), $inserts)),
            'every row, once');
        $this->assertStringContainsString("(1, 'page_view', 'site-1', ", $inserts[0], 'numbers bare, text quoted');
        $this->assertStringContainsString("('it''s a ' || CHR(92) || ' path')", $inserts[0]);
        $this->assertStringContainsString('NULL', end($inserts));

        $this->assertSame([
            sprintf('DELETE FROM %s WHERE yyyymmdd >= 20261224 AND yyyymmdd < 20261225', $this->table()),
            sprintf('INSERT INTO %1$s (%2$s) SELECT %2$s FROM %3$s', $this->table(),
                implode(', ', $this->entityColumns()), $load),
            "DROP TABLE $load",
        ], $this->api->batches[0]);
        $this->assertSame([], $this->s3->log);
    }

    public function testAFailedInsertDropsTheLoadTableAndLeavesTheCube(): void
    {
        $this->needsDb();

        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        $this->failing['INSERT INTO ' . $this->table() . '_load'] = 'ERROR: value too long';
        $this->stage([['id' => 1, 'built_at' => 1700]]);

        $this->assertStringContainsString('value too long', $this->store()->load($this->exported()));
        $this->assertSame([], $this->api->batches);
        $this->assertSame('DROP TABLE IF EXISTS ' . $this->table() . '_load', end($this->api->sql));
    }

    // ---- retention ----------------------------------------------------------

    public function testPruningDeletesTheDaysBeforeTheCutoffAndForgetsThem(): void
    {
        $this->days = [['yyyymmdd' => 20250105, 'built_at' => 1], ['yyyymmdd' => 20261224, 'built_at' => 2]];

        $store = $this->store();
        $this->assertSame(1, $store->builtAt(['name' => 'p20250101', 'start' => '20250101', 'less_than' => '20250201']));

        $this->assertSame(0, $store->pruneBefore(20260101));
        $this->assertContains(sprintf('DELETE FROM %s WHERE yyyymmdd < 20260101', $this->table()), $this->api->sql);
        $this->assertNull($store->builtAt(['name' => 'p20250101', 'start' => '20250101', 'less_than' => '20250201']));
        $this->assertSame(2, $store->builtAt($this->day()));
        $this->assertSame('p20261201', $store->spans()[0]['name'], 'the spans start at the first day kept');
    }

    public function testAFailedPruneIsFalse(): void
    {
        $this->failing['DELETE FROM ' . $this->table() . ' WHERE yyyymmdd <'] = 'ERROR: permission denied';

        $this->assertFalse($this->store()->pruneBefore(20260101));
    }

    // ---- shape --------------------------------------------------------------

    public function testTheCubeIsCreatedInRedshiftTypesSortedByDay(): void
    {
        $this->assertTrue($this->store()->create());

        $sql = (string) end($this->api->sql);

        $this->assertStringStartsWith(sprintf('CREATE TABLE IF NOT EXISTS %s (id BIGINT NOT NULL, ', $this->table()), $sql);
        $this->assertStringContainsString(', page_title VARCHAR(2048), ', $sql, 'four bytes a character');
        $this->assertStringContainsString(', params VARCHAR(65535), ', $sql);
        $this->assertStringContainsString(', is_deepest_scroll SMALLINT NOT NULL', $sql);
        $this->assertStringEndsWith(') DISTSTYLE AUTO SORTKEY (yyyymmdd)', $sql);
    }

    public function testColumnsAreAddedAndDroppedOneAStatementInBatchesTheDataApiTakes(): void
    {
        $add = [];

        for ($i = 1; $i <= 41; $i++) {
            $add["cd_text_$i"] = 'VARCHAR(255) NULL';
        }

        $add['cd_number'] = 'BIGINT NULL';
        $add['cd_ratio']  = 'DOUBLE NULL';

        $this->assertTrue($this->store()->alterColumns($add, ['cd_gone']));

        $this->assertCount(2, $this->api->batches);
        $this->assertCount(40, $this->api->batches[0]);
        $this->assertSame(sprintf('ALTER TABLE %s ADD COLUMN cd_text_1 VARCHAR(1020)', $this->table()), $this->api->batches[0][0]);
        $this->assertSame([
            sprintf('ALTER TABLE %s ADD COLUMN cd_text_41 VARCHAR(1020)', $this->table()),
            sprintf('ALTER TABLE %s ADD COLUMN cd_number BIGINT', $this->table()),
            sprintf('ALTER TABLE %s ADD COLUMN cd_ratio DOUBLE PRECISION', $this->table()),
            sprintf('ALTER TABLE %s DROP COLUMN cd_gone', $this->table()),
        ], $this->api->batches[1]);
    }

    public function testStagingIsAFlatMysqlTableOfTheCubesColumns(): void
    {
        $this->needsDb();

        $this->assertTrue($this->store()->createStaging($this->staging()));

        $db = CoreAPI::dbSingleton();

        $this->assertSame($this->entityColumns(), $db->listColumns($this->staging()));
        $this->assertFalse($db->isPartitioned($this->staging()));
    }

    public function testStagingCarriesTheCustomDimensionsRedshiftHoldsAndRefusesOneNoneDeclares(): void
    {
        $this->needsDb();

        $this->extra = ['cd_undeclared'];

        $this->assertFalse($this->store()->createStaging($this->staging()));
    }

    // ---- helpers ------------------------------------------------------------

    /** @return list<array<string, mixed>>|true|string */
    private function answer(string $sql)
    {
        foreach ($this->failing as $start => $error) {
            if (str_starts_with($sql, $start)) {
                return $error;
            }
        }

        if (str_contains($sql, 'information_schema.tables')) {
            return [['n' => '1']];
        }

        if (str_contains($sql, 'information_schema.columns')) {
            return $this->redshiftColumns();
        }

        if (str_contains($sql, 'GROUP BY yyyymmdd')) {
            return $this->days;
        }

        return true;
    }

    /** @return list<array<string, mixed>> as information_schema.columns answers for the cube */
    private function redshiftColumns(): array
    {
        $entity = Cubes::entityFor(self::PROPERTY);
        $rows   = [];

        foreach ($entity->getColumns() as $name) {
            $type = RedshiftDialect::columnType($entity->getColumn($name)->get('data_type'));
            $rows[] = self::column($name, $type, $this->narrow[$name] ?? null);
        }

        foreach ($this->extra as $name) {
            $rows[] = self::column($name, 'VARCHAR(1020)', null);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function column(string $name, string $type, ?int $bytes): array
    {
        if (preg_match('/^VARCHAR\((\d+)\)$/', $type, $m)) {
            return ['column_name' => $name, 'data_type' => 'character varying', 'character_maximum_length' => $bytes ?? (int) $m[1]];
        }

        $types = ['DOUBLE PRECISION' => 'double precision'];

        return ['column_name' => $name, 'data_type' => $types[$type] ?? strtolower(preg_replace('/\(.*$/', '', $type)),
            'character_maximum_length' => null];
    }

    /**
     * A staging table holding these rows: a page view on 2026-12-24 of
     * site-1 unless a row says otherwise.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function stage(array $rows): void
    {
        $db = CoreAPI::dbSingleton();

        $db->query(sprintf('DROP TABLE IF EXISTS %s', $this->staging()));
        $this->assertTrue($this->store()->createStaging($this->staging()), 'staging created');

        $entity = Cubes::entityFor(self::PROPERTY);

        foreach ($rows as $row) {
            $row += ['event_type' => 'page_view', 'site_id' => 'site-1', 'yyyymmdd' => 20261224];

            foreach ($entity->getColumns() as $name) {
                $definition = (string) $entity->getColumnDefinition($name, true);

                if (!array_key_exists($name, $row) && stripos($definition, 'NOT NULL') !== false && stripos($definition, 'DEFAULT') === false) {
                    $row[$name] = '';
                }
            }

            $this->assertNotFalse($db->query(sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->staging(),
                implode(', ', array_keys($row)), \OWA\Core\Db::placeholders(count($row))), array_values($row)),
                'staged: ' . $db->lastQueryError());
        }
    }

    private function store(string $today = '20261225'): RedshiftStore
    {
        $store = new RedshiftStore(self::PROPERTY, new DataApiDb(self::TARGET, $this->api),
            new DataApiDb(self::TARGET, $this->api), $this->s3);

        $store->setToday((int) $today);

        return $store;
    }

    /** @return array{name: string, start: string, less_than: string} */
    private function day(): array
    {
        return ['name' => 'p20261224', 'start' => '20261224', 'less_than' => '20261225'];
    }

    /** @return list<string> */
    private function entityColumns(): array
    {
        return array_values(Cubes::entityFor(self::PROPERTY)->getColumns());
    }

    private function table(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    private function staging(): string
    {
        return $this->table() . '_rebuild';
    }

    /** The staged rows as a build output's files, as a build writes them. */
    private function exported(int $built_at = 1700): BuildOutput
    {
        $output = new BuildOutput(self::PROPERTY, $this->day(), $built_at);

        Export::remove($output->dir());
        $this->assertTrue(Export::write($output, $this->staging()), 'the files are written');

        return $output;
    }

    private function needsDb(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The staging table is built in the OWA database.');
        }
    }
}
