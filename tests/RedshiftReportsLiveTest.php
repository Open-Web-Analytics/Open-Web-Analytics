<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/BenchDataset.php';
require_once __DIR__ . '/BenchAnswers.php';
require_once __DIR__ . '/ReportCharacterizationHarness.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\ReportQueryRunner;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Every shipped report answers the same from Redshift as from MySQL, against
 * a real Redshift Serverless workgroup.
 *
 * The same rows go into the Property's cube in both stores, made where they
 * are kept by the same SQL (BenchDataset, as the store comparison makes
 * them). Then each widget of each report definition is asked of each store
 * as the report screens ask it (ReportQueryRunner): the widget's query, the
 * report's filters and the widget's own, and its metrics: the widget's, else
 * the report's, else each metric set's. The answers must be the same, row
 * for row and total for total (BenchAnswers::difference()).
 *
 * The dataset has page views, clicks and purchases; a report of something it
 * has none of (goals, forms, scroll depth, site search) answers no rows from
 * either store, which still has Redshift run its query.
 *
 * Run by .github/workflows/redshift.yml beside RedshiftLiveTest; skipped
 * without OWA_TEST_REDSHIFT_*, and failed instead with OWA_TEST_REDSHIFT_REQUIRED.
 */
final class RedshiftReportsLiveTest extends TestCase
{
    const PROPERTY = 7798600000000001;

    /** Rows in each store's cube, a multiple of BLOCK. */
    const ROWS = 4000;

    /** Rows each insert adds: bench_n's size, a power of ten. */
    const BLOCK = 1000;

    /** Rows asked of each widget, as a report's widest widget asks. */
    const ROWS_ASKED = 1000;

    /** @var array<string, string> */
    private array $env = [];

    /** @var array<string, array<string, mixed>> */
    private array $was = [];

    private string $yesterday = '';

    protected function setUp(): void
    {
        foreach (['WORKGROUP', 'DATABASE', 'BUCKET', 'REGION'] as $name) {
            $this->env[$name] = (string) getenv('OWA_TEST_REDSHIFT_' . $name);
        }

        $skip = in_array('', $this->env, true) ? 'No Redshift workgroup: .github/workflows/redshift.yml sets OWA_TEST_REDSHIFT_*.' : '';

        if ($skip === '' && !owa_test_db_available()) {
            $skip = 'OWA database not reachable; the MySQL cube is made in it.';
        }

        if ($skip !== '') {
            if (getenv('OWA_TEST_REDSHIFT_REQUIRED')) {
                $this->fail($skip);
            }

            $this->markTestSkipped($skip);
        }

        foreach (['aws_region', 'aws_s3_bucket', 'cube_default_store'] as $name) {
            $this->was['base'][$name] = CoreAPI::getSetting('base', $name);
        }

        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'load_secret_arn', 'cube_active'] as $name) {
            $this->was['redshift'][$name] = CoreAPI::getSetting('redshift', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', $this->env['REGION']);
        CoreAPI::setSetting('base', 'aws_s3_bucket', $this->env['BUCKET']);
        CoreAPI::setSetting('redshift', 'workgroup', $this->env['WORKGROUP']);
        CoreAPI::setSetting('redshift', 'cluster', '');
        CoreAPI::setSetting('redshift', 'database', $this->env['DATABASE']);
        CoreAPI::setSetting('redshift', 'region', $this->env['REGION']);
        CoreAPI::setSetting('redshift', 'read_secret_arn', '');
        CoreAPI::setSetting('redshift', 'load_secret_arn', '');
        CoreAPI::setSetting('redshift', 'cube_active', true);
        CoreAPI::registerFilter('cube_stores', [Redshift::class, 'cubeStores']);
        Redshift::forget();

        $this->yesterday = date('Ymd', strtotime('-1 day'));
    }

    protected function tearDown(): void
    {
        if ($this->was === []) {
            return;
        }

        $this->dropFixture();

        foreach ($this->was as $module => $settings) {
            foreach ($settings as $name => $value) {
                CoreAPI::setSetting($module, $name, $value);
            }
        }

        Redshift::forget();
        Cubes::forgetExistence();
    }

    public function testEveryReportAnswersTheSameFromRedshiftAsFromMysql(): void
    {
        $this->makeFixture();

        $asked       = 0;
        $withRows    = 0;
        $differences = [];

        foreach ($this->widgetQueries() as $label => $query) {
            $mysql    = $this->ask('mysql', $query);
            $redshift = $this->ask('redshift', $query);
            $asked++;

            foreach (['mysql' => $mysql, 'redshift' => $redshift] as $store => $answer) {
                if ($answer['errors']) {
                    $differences[] = sprintf('%s: %s refused it: %s', $label, $store, implode('; ', $answer['errors']));
                }
            }

            if ($mysql['errors'] || $redshift['errors']) {
                continue;
            }

            $difference = self::difference($mysql, $redshift, $query);

            if ($difference !== null) {
                $differences[] = "$label: $difference";
            }

            $withRows += $mysql['rows'] ? 1 : 0;
        }

        $this->assertSame([], $differences, sprintf('%d of %d widget queries differ', count($differences), $asked));
        $this->assertGreaterThan(100, $asked, 'every widget of every report was asked');
        $this->assertGreaterThan(50, $withRows, 'most answered rows: the comparison compared something');
    }

    /**
     * Every widget query of every shipped report, by "report / widget / metrics".
     *
     * @return array<string, array<string, mixed>>
     */
    private function widgetQueries(): array
    {
        $out = [];

        foreach (\OWA\Tests\ReportCharacterizationHarness::definitionIds() as $id) {
            $config  = \OWA\Tests\ReportCharacterizationHarness::snapshotConfigured($id)['config'];
            $filters = (array) ($config['filters'] ?? []);

            foreach ((array) ($config['widgets'] ?? []) as $widget) {
                $query = (array) ($widget['query'] ?? []);
                $sets  = isset($query['metrics']) ? ['own' => $query['metrics']]
                    : (isset($config['metrics']) ? ['report' => $config['metrics']]
                    : array_map(fn ($set) => $set['metrics'], \OWA\Core\MetricSets::SETS));

                foreach ($sets as $set => $metrics) {
                    $out[sprintf('%s / %s / %s', $id, $widget['id'] ?? '?', $set)] = [
                        'dimensions'       => array_values((array) ($query['dimensions'] ?? [])),
                        'sort'             => array_values((array) ($query['sort'] ?? [])),
                        'metrics'          => array_values((array) $metrics),
                        'dimensionFilters' => array_merge((array) ($filters['dimensionFilters'] ?? []), (array) ($widget['dimensionFilters'] ?? [])),
                        'metricFilters'    => (array) ($filters['metricFilters'] ?? []),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * One widget query of one store, as the report screens ask it.
     *
     * @param array<string, mixed> $query from widgetQueries()
     * @return array{rows: list<array<string, mixed>>, aggregates: array<string, mixed>, errors: list<string>}
     */
    private function ask(string $store, array $query): array
    {
        CoreAPI::setSetting('base', 'cube_default_store', $store);
        Cubes::forgetExistence();

        $runner = new ReportQueryRunner([
            'propertyId'     => (string) self::PROPERTY,
            'metrics'        => $query['metrics'],
            'dimensions'     => $query['dimensions'],
            'sort'           => $query['sort'],
            'period'         => 'date_range',
            'startDate'      => date('Ymd', strtotime($this->yesterday . ' -' . (BenchDataset::DAYS - 1) . ' days')),
            'endDate'        => $this->yesterday,
            'resultsPerPage' => self::ROWS_ASKED,
            'page'           => 1,
        ]);
        $runner->setFilters($query['dimensionFilters'], $query['metricFilters']);

        $rs = $runner->run();

        $errors = array_values(array_map('strval', array_merge((array) ($rs->errors ?? []), (array) ($rs->request_errors ?? []))));

        foreach (['notReady', 'unavailable'] as $state) {
            if (!empty($rs->$state)) {
                $errors[] = $state . ': ' . json_encode($rs->$state);
            }
        }

        $values = fn (array $row) => array_map(function ($cell) {
            $value = is_array($cell) ? ($cell['value'] ?? null) : $cell;

            return is_numeric($value) ? round((float) $value, 6) : $value;
        }, $row);

        return [
            'rows'       => array_map($values, array_values((array) $rs->resultsRows)),
            'aggregates' => $values((array) $rs->aggregates),
            'errors'     => $errors,
        ];
    }

    /**
     * Where two answers differ, or null. Rows are compared as a set, in a
     * fixed order: when two rows tie on what a query sorts by, either store
     * may give them in either order. An answer cut at ROWS_ASKED leaves out
     * the rows tied at the cut, from both, since either store may keep a
     * different one of them.
     *
     * @param array{rows: list<array<string, mixed>>, aggregates: array<string, mixed>} $mysql
     * @param array{rows: list<array<string, mixed>>, aggregates: array<string, mixed>} $redshift
     * @param array<string, mixed> $query
     */
    private static function difference(array $mysql, array $redshift, array $query): ?string
    {
        $a = $mysql['rows'];
        $b = $redshift['rows'];

        if (count($a) >= self::ROWS_ASKED || count($b) >= self::ROWS_ASKED) {
            $by = (string) ($query['sort'][0]['name'] ?? '');

            if ($by !== '' && $a) {
                $cut = end($a)[$by] ?? null;
                $a   = array_values(array_filter($a, fn ($row) => ($row[$by] ?? null) !== $cut));
                $b   = array_values(array_filter($b, fn ($row) => ($row[$by] ?? null) !== $cut));
            }
        }

        $order = fn ($x, $y) => strcmp((string) json_encode($x), (string) json_encode($y));

        usort($a, $order);
        usort($b, $order);

        return BenchAnswers::difference(['rows' => $a, 'aggregates' => $mysql['aggregates']],
            ['rows' => $b, 'aggregates' => $redshift['aggregates']]);
    }

    /** The Property, its Profile, and the same rows in its cube in MySQL and in Redshift. */
    private function makeFixture(): void
    {
        $db    = CoreAPI::dbSingleton();
        $table = Cubes::tableFor(self::PROPERTY);

        $this->dropFixture();

        $property = CoreAPI::entityFactory('base.property');
        $property->setProperties(['id' => self::PROPERTY, 'name' => 'Report parity', 'domain' => owa_test_property_domain(self::PROPERTY),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);

        $site = CoreAPI::entityFactory('base.site');
        $site->setProperties(['id' => self::PROPERTY * 10, 'site_id' => BenchDataset::SITE, 'property_id' => self::PROPERTY,
            'name' => 'Report parity', 'domain' => 'bench.example']);

        CoreAPI::setSetting('base', 'cube_default_store', 'mysql');
        Cubes::forgetExistence();

        $this->assertTrue((bool) $property->create(), 'creating the Property');
        $this->assertTrue((bool) $site->create(), 'creating its Profile');
        $this->assertTrue((bool) Cubes::create(self::PROPERTY), 'creating its MySQL cube: ' . $db->lastQueryError());
        $db->extendPartitionsBack($table, date('Ymd', strtotime($this->yesterday . ' -' . BenchDataset::DAYS . ' days')));

        foreach (BenchDataset::lookupStatements($this->yesterday, self::BLOCK, true) as $sql) {
            $this->assertNotFalse($db->query($sql), 'MySQL lookups: ' . $db->lastQueryError());
        }

        for ($offset = 0; $offset < self::ROWS; $offset += self::BLOCK) {
            $this->assertNotFalse($db->query(BenchDataset::insertStatement($table, $offset, 1, self::BLOCK, true)),
                'MySQL rows: ' . $db->lastQueryError());
        }

        $store = Redshift::reachableStore(self::PROPERTY);

        $this->assertNotNull($store, 'the Redshift store: ' . Redshift::problem());

        $load = Redshift::connection('load');

        $this->assertTrue((bool) $store->create(), 'creating the Redshift cube: ' . $load->lastQueryError());

        foreach (BenchDataset::lookupStatements($this->yesterday, self::BLOCK, false) as $sql) {
            $this->assertNotFalse($load->query($sql), 'Redshift lookups: ' . $load->lastQueryError());
        }

        $this->assertNotFalse($load->batch([BenchDataset::insertStatement($table, 0, self::ROWS / self::BLOCK, self::BLOCK, false)], 600),
            'Redshift rows: ' . $load->lastQueryError());

        foreach (array_keys(BenchDataset::lookupShapes()) as $lookup) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
            $load->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
        }

        Cubes::forgetExistence();
    }

    private function dropFixture(): void
    {
        $db    = CoreAPI::dbSingleton();
        $table = Cubes::tableFor(self::PROPERTY);

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'", CoreAPI::entityFactory('base.site')->getTableName(), BenchDataset::SITE));
        owa_test_remove_property(self::PROPERTY);
        $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));

        foreach (array_keys(BenchDataset::lookupShapes()) as $lookup) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
        }

        $load = Redshift::connection('load');
        $load->query(sprintf('DROP TABLE IF EXISTS %s', $table));

        foreach (array_keys(BenchDataset::lookupShapes()) as $lookup) {
            $load->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
        }
    }
}
