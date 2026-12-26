<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use PHPUnit\Framework\TestCase;

/**
 * A report read a page at a time returns every row once.
 *
 * Each page is its own query, and the cube can be rebuilt between two of them:
 * the scheduler swaps in a new partition every few minutes. The heatmap
 * overlay reads its clicks this way, 1000 groups a page, as can any REST
 * client. The rows are ordered by the query's dimensions after any sort it
 * names, so a page is the same rows whatever order the rebuilt table holds
 * them in.
 *
 * The rebuild is simulated by writing the same events again with their ids
 * reversed, which reverses the order the table is read in.
 */
final class ReportPagingTest extends TestCase
{
    const SITE     = 'owa-report-paging-site';
    const PROPERTY = 7776000000000088;

    /** More groups than PER pages hold, and not a multiple of it. */
    const GROUPS = 23;

    const PER = 5;

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Report paging fixture',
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
            'name'        => 'Report paging fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (owa_test_db_available()) {
            self::dropFixture();
        }
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('This reads a real cube.');
        }

        self::seed(false);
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

    /**
     * One click on each of GROUPS paths, every count 1: the cube as a build
     * leaves it. $reversed writes the same events with their ids in the
     * opposite order, as a rebuild between two pages can.
     */
    private static function seed(bool $reversed): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->query(sprintf('DELETE FROM %s', Cubes::tableFor(self::PROPERTY)));
        \OWA\Module\Base\Classes\Cube\Outputs::dropAll((string) self::PROPERTY);

        for ($i = 0; $i < self::GROUPS; $i++) {

            $event = Cubes::entityFor(self::PROPERTY);
            $event->setProperties([
                'id'         => 910000 + ($reversed ? self::GROUPS - $i : $i),
                'event_type' => 'click',
                'site_id'    => self::SITE,
                'visitor_id' => 7776100000000088 + $i,
                'session_id' => 8886100000000088 + $i,
                'ts'         => time() * 1000000 + $i,
                'yyyymmdd'   => (int) date('Ymd'),
                'page_path'  => sprintf('/p%02d', $i),
            ]);

            if (!$event->create()) {
                throw new \RuntimeException('seeding the fixture cube failed: '
                    . \OWA\Core\CoreAPI::dbSingleton()->lastQueryError());
            }
        }
    }

    /** Page $page of clicks by path, PER rows a page. */
    private function page(int $page, string $sort = ''): array
    {
        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->setMetrics( [ 'eventCount' ] );
        $rsm->setDimensions( [ 'pagePath' ] );
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(self::PER);
        $rsm->setPage($page);

        if ($sort !== '') {
            $rsm->setSort(array_map(static fn ($s) => substr($s, -1) === '-'
                ? ['name' => substr($s, 0, -1), 'descending' => true] : ['name' => $s], explode(',', $sort)));
        }

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);

        return array_map(static fn($row) => $row['pagePath']['value'], (array) $rs->resultsRows);
    }

    /** Every page, with the cube rebuilt in the opposite order before each. */
    private function everyPage(string $sort = ''): array
    {
        $paths = [];

        for ($page = 1; $page <= (int) ceil(self::GROUPS / self::PER); $page++) {

            self::seed($page % 2 === 0);
            $paths = array_merge($paths, $this->page($page, $sort));
        }

        return $paths;
    }

    private function allPaths(): array
    {
        return array_map(static fn($i) => sprintf('/p%02d', $i), range(0, self::GROUPS - 1));
    }

    public function testAnUnsortedQueryReadAPageAtATimeReturnsEveryRowOnce(): void
    {
        $paths = $this->everyPage();

        $this->assertSame(array_values(array_unique($paths)), $paths, 'a row is on two pages');
        $this->assertSame($this->allPaths(), $paths, 'rows are missing, or not in dimension order');
    }

    /** Every count ties: the sort alone does not place a row. */
    public function testASortThatTiesIsBrokenByTheDimensions(): void
    {
        $paths = $this->everyPage('eventCount-');

        $this->assertSame($this->allPaths(), $paths);
    }

    /** A sort on the dimension itself is kept, not overridden by the tie-break. */
    public function testASortOnADimensionKeepsItsDirection(): void
    {
        $this->assertSame(array_reverse($this->allPaths()), $this->everyPage('pagePath-'));
    }
}
