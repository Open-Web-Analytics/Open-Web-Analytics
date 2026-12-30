<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\BuildOutput;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Export;
use OWA\Module\Base\Classes\Cube\Store;
use OWA\Module\Redshift\Classes\DataApiDb;
use OWA\Module\Redshift\Classes\Redshift;
use OWA\Module\Redshift\Classes\RedshiftCheck;
use OWA\Module\Redshift\Classes\RedshiftStore;

/**
 * RedshiftStore against a real Redshift Serverless workgroup: what the
 * Postgres stand-in (RedshiftStorePostgresTest) cannot show.
 *
 *   - a database made COLLATE CASE_INSENSITIVE answers DB_COLLATION() as
 *     the Redshift page's check reads it, and the check passes;
 *   - a build output's gzipped JSON lines COPY in value for value: quotes,
 *     a backslash, a line break, UTF-8, a literal \N, a BIGINT past 2^53,
 *     a NULL and an empty string;
 *   - the same rows by INSERT, without a bucket;
 *   - COPY's JSON 'auto' passes over a key with no column, and
 *     TRUNCATECOLUMNS cuts text longer than its column;
 *   - revenue converted with the exchange rates sums as it does in MySQL;
 *
 * each logged in as the AWS identity the run has, with no login secret, as
 * cmd=redshift-provision sets an install up, and loaded by COPY with that
 * identity's own credentials.
 *
 * Run by .github/workflows/redshift.yml, which creates the workgroup with
 * cmd=redshift-provision (ci/redshift/run.sh) and sets OWA_TEST_REDSHIFT_*;
 * skipped without them, and failed instead with OWA_TEST_REDSHIFT_REQUIRED.
 */
final class RedshiftLiveTest extends TestCase
{
    const PROPERTY = 7797000000000001;

    /** Text a load could mangle. */
    const AWKWARD = "it's \"quoted\", a \\ path\nand a new line, caf\u{e9} \\N";

    /** @var array<string, string> */
    private array $env = [];

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var mixed the s3_folders service map before the test */
    private $folders_was = null;

    private static int $exports = 1000;

    protected function setUp(): void
    {
        foreach (['WORKGROUP', 'DATABASE', 'BUCKET', 'REGION'] as $name) {
            $this->env[$name] = (string) getenv('OWA_TEST_REDSHIFT_' . $name);
        }

        $skip = in_array('', $this->env, true) ? 'No Redshift workgroup: .github/workflows/redshift.yml sets OWA_TEST_REDSHIFT_*.' : '';

        if ($skip === '' && !owa_test_db_available()) {
            $skip = 'OWA database not reachable; staging is built in it.';
        }

        if ($skip !== '') {
            if (getenv('OWA_TEST_REDSHIFT_REQUIRED')) {
                $this->fail($skip);
            }

            $this->markTestSkipped($skip);
        }

        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_setup'] as $name) {
            $this->was['base'][$name] = CoreAPI::getSetting('base', $name);
        }

        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'load_secret_arn'] as $name) {
            $this->was['redshift'][$name] = CoreAPI::getSetting('redshift', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', $this->env['REGION']);
        CoreAPI::setSetting('base', 'aws_s3_bucket', $this->env['BUCKET']);

        /*
         * The stack's bucket has its own lifecycle rule (ci/redshift/run.sh
         * provisions with bucket=none), so its folder is recorded as set up
         * as cmd=redshift-setup-storage would record it.
         */
        $services = CoreAPI::serviceSingleton();
        $this->folders_was = $services->getMap('s3_folders');
        $services->setMapValue('s3_folders', 'redshift', (include __DIR__ . '/../modules/Redshift/config/aws.php')['s3_folder']);
        CoreAPI::setSetting('base', 'aws_s3_setup', ['redshift' => ['ok' => true, 'error' => null, 'bucket' => $this->env['BUCKET'],
            'created' => false, 'rule' => '', 'at' => time()]]);
        CoreAPI::setSetting('redshift', 'workgroup', $this->env['WORKGROUP']);
        CoreAPI::setSetting('redshift', 'cluster', '');
        CoreAPI::setSetting('redshift', 'database', $this->env['DATABASE']);
        CoreAPI::setSetting('redshift', 'region', $this->env['REGION']);
        CoreAPI::setSetting('redshift', 'read_secret_arn', '');
        CoreAPI::setSetting('redshift', 'load_secret_arn', '');
        Redshift::forget();

        $this->loader()->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
        $this->loader()->query(sprintf('DROP TABLE IF EXISTS %s_load', $this->table()));
    }

    protected function tearDown(): void
    {
        if ($this->was === []) {
            return;
        }

        $this->loader()->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
        $this->loader()->query(sprintf('DROP TABLE IF EXISTS %s_load', $this->table()));
        CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s', $this->staging()));
        \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);

        foreach ($this->was as $module => $settings) {
            foreach ($settings as $name => $value) {
                CoreAPI::setSetting($module, $name, $value);
            }
        }

        CoreAPI::serviceSingleton()->setMap('s3_folders', is_array($this->folders_was) ? $this->folders_was : []);

        Redshift::forget();
    }

    /** cmd=redshift-provision set the install to the workgroup it made, logging in as the identity. */
    public function testTheProvisionCommandSetTheConnection(): void
    {
        $this->assertSame($this->env['WORKGROUP'], $this->was['redshift']['workgroup']);
        $this->assertSame($this->env['DATABASE'], $this->was['redshift']['database']);
        $this->assertSame($this->env['REGION'], $this->was['redshift']['region']);
        $this->assertSame('', (string) $this->was['redshift']['read_secret_arn']);
        $this->assertSame('', (string) $this->was['redshift']['load_secret_arn']);
    }

    public function testTheRedshiftPagesCheckPasses(): void
    {
        $result = RedshiftCheck::check();

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('copy', $result['load'], 'with the bucket and the COPY role');
        $this->assertSame(array_fill_keys(RedshiftCheck::STEPS, true), array_map(fn ($step) => $step['ok'], $result['steps']));
    }

    public function testAnOutputCopiedFromS3ComesBackValueForValue(): void
    {
        $store  = $this->created();
        $staged = $this->stage(self::rows(20261224, 1700));

        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)), $this->loader()->lastQueryError());
        $this->assertSame($staged, $this->held(20261224));
    }

    public function testAnOutputInsertedWithoutABucketComesBackValueForValue(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        $store  = $this->created();
        $staged = $this->stage(self::rows(20261224, 1700));

        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)), $this->loader()->lastQueryError());
        $this->assertSame($staged, $this->held(20261224));
    }

    /**
     * A key with no column is passed over: a build's file carries every
     * column of the cube in MySQL, and the cube in Redshift may lack one.
     * Text longer than its Redshift column is cut to fit. The Redshift column
     * is added after staging: createStaging() refuses a cube column that no
     * custom dimension of the Property declares.
     */
    public function testCopyPassesOverAKeyWithNoColumnAndCutsTextToItsColumn(): void
    {
        $store = $this->created();

        $db = CoreAPI::dbSingleton();
        $this->stage([['id' => 1, 'built_at' => 1700, 'yyyymmdd' => 20261224]]);

        foreach (['cd_live_absent', 'cd_live_narrow'] as $column) {
            $this->assertNotFalse($db->query(sprintf('ALTER TABLE %s ADD COLUMN %s VARCHAR(16) NULL', $this->staging(), $column)), $db->lastQueryError());
        }

        $this->assertNotFalse($db->query(sprintf("UPDATE %s SET cd_live_absent = 'not in redshift', cd_live_narrow = 'abcdefgh'", $this->staging())));
        // VARCHAR(1) is 1 character in MySQL and 4 bytes in Redshift (RedshiftDialect::columnType()).
        $this->assertTrue($store->alterColumns(['cd_live_narrow' => 'VARCHAR(1) NULL'], []), $this->loader()->lastQueryError());

        $store = $this->store();

        $this->assertSame(Store::REPLACED, $store->load($this->exported(20261224)), $this->loader()->lastQueryError());

        $row = (array) $store->reader()->get_row(sprintf('SELECT id, cd_live_narrow FROM %s WHERE yyyymmdd = 20261224', $this->table()));

        $this->assertSame('1', (string) ($row['id'] ?? ''));
        $this->assertSame('abcd', (string) ($row['cd_live_narrow'] ?? ''));
    }

    /**
     * Revenue converted at the day's rate, or the latest before it, sums in
     * Redshift as it does in MySQL (Conversion::factorSql()).
     */
    public function testConvertedRevenueSumsAsInMysql(): void
    {
        $rates  = 'zz_live_fx_rates';
        $rows   = 'zz_live_fx_rows';
        $db     = CoreAPI::dbSingleton();
        $create = [
            $rates => '(day INTEGER NOT NULL, currency %s NOT NULL, rate DECIMAL(20,10) NOT NULL)',
            $rows  => '(currency %s, yyyymmdd INTEGER NOT NULL, amount BIGINT NOT NULL)',
        ];
        $insert = [
            sprintf("INSERT INTO %s (day, currency, rate) VALUES (20261218, 'USD', 1.0817), (20261218, 'JPY', 160.12), "
              . "(20261221, 'USD', 1.0901), (20261221, 'JPY', 161.40)", $rates),
            sprintf("INSERT INTO %s (currency, yyyymmdd, amount) VALUES ('JPY', 20261221, 100000), ('JPY', 20261222, 250000), "
              . "('JPY', 20261201, 5000), ('USD', 20261222, 1999), (NULL, 20261222, 700), ('EUR', 20261222, 1000)", $rows),
        ];

        try {
            foreach ([[$db, 'CHAR(3)'], [$this->loader(), 'VARCHAR(12)']] as [$conn, $char]) {
                foreach ($create as $table => $shape) {
                    $conn->query(sprintf('DROP TABLE IF EXISTS %s', $table));
                    $this->assertNotFalse($conn->query(sprintf('CREATE TABLE %s ' . $shape, $table, $char)), $conn->lastQueryError());
                }

                foreach ($insert as $sql) {
                    $this->assertNotFalse($conn->query($sql), $conn->lastQueryError());
                }
            }

            $sql = sprintf('SELECT SUM(round(r.amount * %s)) AS total FROM %s r',
                str_replace(\OWA\Module\CurrencyConversion\Classes\Rates::table(), $rates,
                    \OWA\Module\CurrencyConversion\Classes\Conversion::factorSql('r.currency', 'r.yyyymmdd', 'USD')), $rows);

            $mysql = (int) ($db->get_row($sql)['total'] ?? -1);

            $this->assertSame(676 + 1689 + 5000 + 1999 + 700 + 1090, $mysql);
            $this->assertSame($mysql, (int) ($this->loader()->get_row($sql)['total'] ?? -2), $this->loader()->lastQueryError());
        } finally {
            foreach (array_keys($create) as $table) {
                $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));
                $this->loader()->query(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
        }
    }

    // ---- helpers ------------------------------------------------------------

    /** @return list<array<string, mixed>> three rows of one day: every awkward value, a NULL and an empty string */
    private static function rows(int $day, int $built_at): array
    {
        return [
            ['id' => 1, 'built_at' => $built_at, 'yyyymmdd' => $day, 'page_title' => self::AWKWARD, 'page_query' => '',
                'params' => json_encode(['plan' => self::AWKWARD]), 'revenue' => '9007199254740993'],
            ['id' => 2, 'built_at' => $built_at, 'yyyymmdd' => $day, 'page_title' => null, 'page_query' => null],
            ['id' => 3, 'built_at' => $built_at + 1, 'yyyymmdd' => $day, 'page_title' => 'NULL', 'scroll_depth' => 100],
        ];
    }

    private function loader(): DataApiDb
    {
        return Redshift::connection('load');
    }

    private function store(): RedshiftStore
    {
        return new RedshiftStore(self::PROPERTY, Redshift::connection('read'), Redshift::connection('load'));
    }

    private function created(): RedshiftStore
    {
        $store = $this->store();

        $this->assertTrue($store->create(), 'created: ' . $this->loader()->lastQueryError());

        return $store;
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
     * The cube's rows of one day, as Redshift gives them back.
     *
     * @return list<array<string, string|null>>
     */
    private function held(int $day): array
    {
        $columns = implode(', ', Cubes::entityFor(self::PROPERTY)->getColumns());

        return self::strings((array) $this->store()->reader()->get_results(sprintf('SELECT %s FROM %s WHERE yyyymmdd = %d ORDER BY id',
            $columns, $this->table(), $day)));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string|null>>
     */
    private static function strings(array $rows): array
    {
        return array_map(fn ($row) => array_map(fn ($v) => $v === null ? null : (string) $v, (array) $row), $rows);
    }

    /** What is staged, as a build output's files for one day. */
    private function exported(int $day): BuildOutput
    {
        $span   = ['name' => "p$day", 'start' => (string) $day, 'less_than' => date('Ymd', strtotime("$day +1 day"))];
        $output = new BuildOutput(self::PROPERTY, $span, ++self::$exports);

        $this->assertTrue(Export::write($output, $this->staging()), 'the files are written');

        return $output;
    }

    private function table(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    private function staging(): string
    {
        return $this->table() . '_rebuild';
    }
}
