<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';
require_once __DIR__ . '/fixtures/DataApiOnPostgres.php';
require_once __DIR__ . '/fixtures/PostgresReader.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\BuildOutput;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Export;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Redshift\Classes\DataApiDb;
use OWA\Module\Redshift\Classes\RedshiftStore;

/**
 * RedshiftStore writing a cube on a Postgres server through the Data API:
 * fixtures/DataApiOnPostgres.php, whose COPY reads the store's files from an
 * S3 bucket in memory. A span built in MySQL staging, exported as a build
 * output's files, must come back from the cube value for value, by COPY and
 * by INSERT, and a failed load must leave the span as it was.
 *
 * Needs both the OWA database and OWA_TEST_PGSQL_DSN, and skips without
 * either, unless OWA_TEST_PGSQL_REQUIRED is set, as CI's Postgres job sets it.
 */
final class RedshiftStorePostgresTest extends TestCase
{
    const PROPERTY = 7796000000000001;


    /** Text a load could mangle: quotes, a backslash, a line break, UTF-8, a literal \N. */
    const AWKWARD = "it's \"quoted\", a \\ path\nand a new line, caf\u{e9} \\N";

    private ?DataApiOnPostgres $api = null;

    private ?PostgresReader $postgres = null;

    private S3Memory $s3;

    /** @var array<string, mixed> */
    private array $was = [];

    protected function setUp(): void
    {
        $skip = '';

        if (!owa_test_db_available()) {
            $skip = 'OWA database not reachable; staging is built in it.';
        } else {
            $this->postgres = PostgresReader::fromEnvironment();
            $this->api      = DataApiOnPostgres::fromEnvironment();

            if (!$this->postgres || !$this->api || !$this->postgres->connect()) {
                $skip = 'No Postgres server: set OWA_TEST_PGSQL_DSN, with pdo_pgsql loaded.';
            }
        }

        if ($skip !== '') {
            if (getenv('OWA_TEST_PGSQL_REQUIRED')) {
                $this->fail($skip);
            }

            $this->markTestSkipped($skip);
        }

        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_prefix'] as $name) {
            $this->was[$name] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('base', 'aws_s3_prefix', 'owa/');

        $this->s3      = new S3Memory();
        $this->api->s3 = $this->s3;

        \OWA\Module\Redshift\Classes\CopyAccess::$sts_handler = new StsMemory();
        \OWA\Module\Redshift\Classes\CopyAccess::forget();

        $this->postgres->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
        $this->postgres->query(sprintf('DROP TABLE IF EXISTS %s_load', $this->table()));
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $name => $value) {
            CoreAPI::setSetting('base', $name, $value);
        }

        \OWA\Module\Redshift\Classes\CopyAccess::$sts_handler = null;
        \OWA\Module\Redshift\Classes\CopyAccess::forget();

        if ($this->postgres) {
            $this->postgres->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
            $this->postgres->query(sprintf('DROP TABLE IF EXISTS %s_load', $this->table()));
        }

        if (owa_test_db_available()) {
            CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s', $this->staging()));
            \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);
        }
    }

    public function testASpanCopiedFromS3ComesBackValueForValue(): void
    {
        $store = $this->created();

        $staged = $this->stage(self::rows(20261224, 1700));

        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)));
        $this->assertSame($staged, $this->held(20261224));
        $this->assertSame([], $this->s3->objects, 'the file is deleted once loaded');
    }

    public function testASpanInsertedWithoutABucketComesBackValueForValue(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        $store  = $this->created();
        $staged = $this->stage(self::rows(20261224, 1700));

        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)));
        $this->assertSame($staged, $this->held(20261224));
        $this->assertFalse($this->tableExists($this->table() . '_load'), 'the load table is dropped in the swap');
    }

    public function testLoadingAnOutputReplacesOnlyItsDays(): void
    {
        $store = $this->created();

        $this->stage(self::rows(20261223, 1500));
        $store->load($this->exported(20261223));

        $this->stage(self::rows(20261224, 1600));
        $store->load($this->exported(20261224));

        $staged = $this->stage([['id' => 9, 'built_at' => 1700, 'yyyymmdd' => 20261224]]);
        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)));

        $this->assertSame($staged, $this->held(20261224), 'the old rows of the day are gone');
        $this->assertCount(3, $this->held(20261223), 'the day before is untouched');

        $fresh = $this->store();
        $this->assertSame(1700, $fresh->builtAt($this->day(20261224)));
        $this->assertSame(1500, $fresh->builtAt(['name' => 'p20261201', 'start' => '20261201', 'less_than' => '20261301']));
        $this->assertSame([20261223 => 3, 20261224 => 1], $fresh->countsByDay(20261201, 20261231));
        $this->assertSame(20261223, $fresh->firstDay(['site-1']));
        $this->assertNull($fresh->firstDay(['site-nobody']));
    }

    public function testPruningLeavesOnlyTheDaysFromTheCutoff(): void
    {
        $store = $this->created();

        $this->stage(self::rows(20261223, 1500));
        $store->load($this->exported(20261223));

        $kept = $this->stage(self::rows(20261224, 1600));
        $store->load($this->exported(20261224));

        $this->assertSame(3, $store->pruneBefore(20261224));
        $this->assertSame([], $this->held(20261223));
        $this->assertSame($kept, $this->held(20261224));
    }

    public function testAFailedLoadLeavesTheSpanAsItWas(): void
    {
        $store  = $this->created();
        $before = $this->stage(self::rows(20261224, 1600));
        $store->load($this->exported(20261224));

        $this->stage([['id' => 1, 'built_at' => 1700, 'yyyymmdd' => 20261224, 'page_title' => 'new']]);

        $this->s3->fail = 'PutObject';
        $this->assertNotSame(Store::REPLACED, $store->load($this->exported(20261224)));
        $this->assertSame($before, $this->held(20261224), 'nothing deleted when the upload failed');

        $this->s3->fail = '';
        $this->api->s3  = new S3Memory();   // COPY finds no file: the DELETE before it is rolled back
        $this->assertStringContainsString('The specified key does not exist',
            $store->load($this->exported(20261224)));
        $this->assertSame($before, $this->held(20261224), 'the DELETE was rolled back with the COPY');
    }

    public function testTheCubeExistsWithTheEntitysColumnsAndTakesNewOnes(): void
    {
        $store = $this->store();

        $this->assertFalse($store->exists());
        $this->assertTrue($store->create());
        $this->assertTrue($store->exists());
        $this->assertSame(array_values(Cubes::entityFor(self::PROPERTY)->getColumns()), $this->store()->columns());

        $this->assertTrue($store->alterColumns(['cd_plan' => 'VARCHAR(64) NULL', 'cd_seats' => 'BIGINT NULL'], []));
        $this->assertSame(['cd_plan', 'cd_seats'], $this->store()->columns('cd_'));

        $this->assertTrue($store->alterColumns([], ['cd_plan']));
        $this->assertSame(['cd_seats'], $this->store()->columns('cd_'));
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * Three rows of one day: every awkward value, a NULL and an empty string.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(int $day, int $built_at): array
    {
        return [
            ['id' => 1, 'built_at' => $built_at, 'yyyymmdd' => $day, 'page_title' => self::AWKWARD, 'page_query' => '',
                'params' => json_encode(['plan' => self::AWKWARD]), 'revenue' => '9007199254740993'],
            ['id' => 2, 'built_at' => $built_at, 'yyyymmdd' => $day, 'page_title' => null, 'page_query' => null],
            ['id' => 3, 'built_at' => $built_at + 1, 'yyyymmdd' => $day, 'page_title' => 'NULL', 'scroll_depth' => 100],
        ];
    }

    private function created(): RedshiftStore
    {
        $store = $this->store();

        $this->assertTrue($store->create(), 'created: ' . $this->postgres->lastQueryError());

        return $store;
    }

    private function store(): RedshiftStore
    {
        $target = ['workgroup' => 'owa-ci', 'database' => 'owa', 'region' => 'us-east-1'];

        return new RedshiftStore(self::PROPERTY, new DataApiDb($target, $this->api), new DataApiDb($target, $this->api),
            $this->s3);
    }

    /**
     * Fill staging with these rows, site-1's page views unless they say
     * otherwise, and return them as MySQL holds them.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string|null>>
     */
    private function stage(array $rows): array
    {
        $db     = CoreAPI::dbSingleton();
        $entity = Cubes::entityFor(self::PROPERTY);

        $db->query(sprintf('DROP TABLE IF EXISTS %s', $this->staging()));
        $this->assertTrue($this->store()->createStaging($this->staging()), 'staging created');

        foreach ($rows as $row) {
            $row += ['event_type' => 'page_view', 'site_id' => 'site-1'];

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

        return self::strings((array) $db->get_results(sprintf('SELECT * FROM %s ORDER BY id', $this->staging())));
    }

    /**
     * The cube's rows of one day, as Postgres holds them.
     *
     * @return list<array<string, string|null>>
     */
    private function held(int $day): array
    {
        $columns = implode(', ', Cubes::entityFor(self::PROPERTY)->getColumns());

        return self::strings((array) $this->postgres->get_results(sprintf('SELECT %s FROM %s WHERE yyyymmdd = %d ORDER BY id',
            $columns, $this->table(), $day)));
    }

    /**
     * Rows with every value as text, so both servers' rows compare.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string|null>>
     */
    private static function strings(array $rows): array
    {
        return array_map(fn ($row) => array_map(fn ($v) => $v === null ? null : (string) $v, $row), $rows);
    }

    private function tableExists(string $table): bool
    {
        $row = $this->postgres->get_row(sprintf("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_name = '%s'", $table));

        return (int) ($row['n'] ?? 0) > 0;
    }

    /** @return array{name: string, start: string, less_than: string} */
    private function day(int $day): array
    {
        return ['name' => "p$day", 'start' => (string) $day, 'less_than' => date('Ymd', strtotime("$day +1 day"))];
    }

    private function table(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    private function staging(): string
    {
        return $this->table() . '_rebuild';
    }

    /** @var int a build time for each export, so no two share a name */
    private static int $exports = 1000;

    /** What is staged, as a build output's files for one day. */
    private function exported(int $day): BuildOutput
    {
        $output = new BuildOutput(self::PROPERTY, $this->day($day), ++self::$exports);

        $this->assertTrue(Export::write($output, $this->staging()), 'the files are written');

        return $output;
    }
}
