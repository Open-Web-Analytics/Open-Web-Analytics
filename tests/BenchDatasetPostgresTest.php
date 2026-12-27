<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/BenchDataset.php';
require_once __DIR__ . '/fixtures/PostgresReader.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Redshift\Classes\RedshiftDialect;

/**
 * BenchDataset makes the same rows in MySQL as in Redshift: here, Postgres,
 * whose spellings RedshiftDialect's are. The store comparison
 * (tests/tools/redshift_bench.php) times the two on these rows, so a row
 * that differs would compare different data.
 */
final class BenchDatasetPostgresTest extends TestCase
{
    const PROPERTY = 7798000000000001;

    const BLOCK = 1000;

    private static ?PostgresReader $postgres = null;

    private static string $skip = '';

    public static function setUpBeforeClass(): void
    {
        self::$postgres = PostgresReader::fromEnvironment();

        if (!owa_test_db_available()) {
            self::$skip = 'OWA database not reachable.';
        } elseif (self::$postgres === null || !self::$postgres->connect()) {
            self::$skip = 'No Postgres server: set OWA_TEST_PGSQL_DSN, with pdo_pgsql loaded.';
            self::$postgres = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$skip !== '') {
            if (getenv('OWA_TEST_PGSQL_REQUIRED')) {
                $this->fail(self::$skip);
            }

            $this->markTestSkipped(self::$skip);
        }

        $this->drop();
    }

    protected function tearDown(): void
    {
        if (self::$skip === '') {
            $this->drop();
        }
    }

    public function testBothDatabasesMakeTheSameRows(): void
    {
        $this->make();

        $mysql    = $this->rows(\OWA\Core\CoreAPI::dbSingleton());
        $postgres = $this->rows(self::$postgres);

        // A block from bench_n alone, then three more counted through bench_digits.
        $this->assertCount(4 * self::BLOCK, $mysql);
        $this->assertSame($mysql, $postgres);
    }

    public function testTheRowsHaveTheShapeTheComparisonNeeds(): void
    {
        $this->make();

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $row = $db->get_row(sprintf("SELECT COUNT(DISTINCT session_id) AS sessions, COUNT(DISTINCT visitor_id) AS visitors,
            COUNT(DISTINCT yyyymmdd) AS days, COUNT(DISTINCT page_path) AS pages, COUNT(DISTINCT source) AS sources,
            SUM(CASE WHEN event_type = 'purchase' THEN 1 ELSE 0 END) AS purchases, SUM(is_engaged_session) AS engaged
            FROM %s", $this->table()));

        $this->assertSame(self::BLOCK, (int) $row['sessions'], 'four events a session');
        $this->assertSame(self::BLOCK / 2, (int) $row['visitors'], 'two sessions a visitor');
        $this->assertGreaterThan(300, (int) $row['days'], 'spread over the year');
        $this->assertGreaterThan(500, (int) $row['pages']);
        $this->assertGreaterThan(20, (int) $row['sources']);
        $this->assertGreaterThan(5, (int) $row['purchases']);
        $this->assertGreaterThan(0.5 * 4 * self::BLOCK, (float) $row['engaged']);

        // Skewed: the commonest page is far commoner than the average one.
        $top = $db->get_row(sprintf('SELECT COUNT(*) AS n FROM %s GROUP BY page_path ORDER BY n DESC LIMIT 1', $this->table()));
        $this->assertGreaterThan(4 * (4 * self::BLOCK) / (int) $row['pages'], (int) $top['n']);
    }

    private function make(): void
    {
        $yesterday = date('Ymd', strtotime('-1 day'));
        $db        = \OWA\Core\CoreAPI::dbSingleton();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties(['id' => self::PROPERTY, 'name' => 'Bench dataset', 'domain' => owa_test_property_domain(self::PROPERTY),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);
        $this->assertTrue((bool) $property->create());
        $this->assertTrue(Cubes::create(self::PROPERTY), 'the MySQL cube');
        $db->extendPartitionsBack($this->table(), date('Ymd', strtotime('-' . (BenchDataset::DAYS + 1) . ' days')));

        $entity  = Cubes::entityFor(self::PROPERTY);
        $columns = [];

        foreach ($entity->getColumns() as $name) {
            $columns[] = sprintf('%s %s', $name, RedshiftDialect::columnType($entity->getColumn($name)->get('data_type')));
        }

        $this->assertNotFalse(self::$postgres->query(sprintf('CREATE TABLE %s (%s)', $this->table(), implode(', ', $columns))),
            self::$postgres->lastQueryError());

        foreach ([[$db, true], [self::$postgres, false]] as [$conn, $mysql]) {
            foreach (BenchDataset::lookupStatements($yesterday, self::BLOCK, $mysql) as $sql) {
                $this->assertNotFalse($conn->query($sql), $conn->lastQueryError() . ': ' . substr($sql, 0, 120));
            }

            foreach ([[0, 1], [self::BLOCK, 3]] as [$offset, $multiple]) {
                $sql = BenchDataset::insertStatement($this->table(), $offset, $multiple, self::BLOCK, $mysql);
                $this->assertNotFalse($conn->query($sql), ($mysql ? 'MySQL: ' : 'Postgres: ') . $conn->lastQueryError());
            }
        }
    }

    /** @return list<array<string, string|null>> every row, numbers as numbers whichever database gives them */
    private function rows(\OWA\Core\Db $db): array
    {
        $rows = (array) $db->get_results(sprintf('SELECT * FROM %s ORDER BY id', $this->table()));

        return array_map(fn ($row) => array_map(
            fn ($v) => $v === null ? null : (is_numeric($v) ? (string) (0 + $v) : (string) $v), (array) $row), $rows);
    }

    private function table(): string
    {
        return Cubes::tableFor(self::PROPERTY);
    }

    private function drop(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (array_keys(BenchDataset::lookupShapes()) as $table) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));
            self::$postgres?->query(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        $db->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
        self::$postgres?->query(sprintf('DROP TABLE IF EXISTS %s', $this->table()));
        owa_test_remove_property(self::PROPERTY);
    }
}
