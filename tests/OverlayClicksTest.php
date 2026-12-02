<?php

require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Core\OverlayToken;

/**
 * GET base/overlay/clicks: the heatmap overlay's query (Controller\OverlayClicks),
 * over the path api/index.php serves, with the token the overlay's link
 * carries. The query itself is ReportQueryTest's; the refusals every
 * overlay's route gives are RestOverlayTest's.
 */
final class OverlayClicksTest extends RestControllerTestCase
{
    use RestHttpTrait;

    /** @var string[] Properties whose cubes this test created */
    private array $cubes = [];

    protected function tearDown(): void
    {
        foreach ($this->cubes as $property) {
            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s%s',
                    \OWA\Module\Base\Classes\Cube\Cubes::tableFor($property), $suffix));
            }
        }

        $this->cubes = [];
        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();

        // The method of the last sign-in tried, which the next test's screens check.
        \OWA\Core\Auth::get_instance()->auth_method = null;

        parent::tearDown();
    }

    /**
     * A request to the route with a token for one page, named by $key: the
     * page and the other SCOPE parameters are bound, and $extra is sent
     * besides.
     *
     * @param  array<string, string> $scope OverlayToken::SCOPE values
     * @param  array<string, string> $extra
     * @return array{status: int, json: mixed, raw: string}
     */
    private function ask(array $scope, array $extra = [], string $key = 'pagePath', string $page = '/a'): array
    {
        $user  = $this->makeUser('admin', 'overlay');
        $token = OverlayToken::mint($user['user_id'], 'clicks', $key, $page,
            OverlayToken::DEFAULT_TTL, $scope + [$key => $page]);

        return $this->http('GET', ['do' => 'clicks', 'module' => 'base', 'version' => 'overlay',
            $key => $page, 'overlayToken' => $token] + $scope + $extra);
    }

    /** A Profile whose Property has a cube. */
    private function profile(): string
    {
        $site     = $this->makeSite('cubed');
        $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($site['site_id']);

        $this->assertTrue(\OWA\Module\Base\Classes\Cube\Cubes::create($property));
        $this->cubes[] = $property;
        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();

        return $site['site_id'];
    }

    /**
     * The heatmap's token answers its page's clicks, by path or by path and
     * query string, and every page of rows: the token does not bind the
     * row page. The query is the heatmap's own.
     */
    public function testTheTokenAnswersItsPagesClicksAndEachPageOfRows(): void
    {
        $scope = ['siteId' => $this->profile(), 'period' => 'today'];

        foreach (['pagePath' => '/a', 'pagePathPlusQuery' => '/a?b=1'] as $key => $value) {
            foreach ([[], ['page' => '2']] as $page) {
                $r = $this->ask($scope, $page, $key, $value);

                $this->assertSame(200, $r['status'], $r['raw']);
                $this->assertNull($r['json']['error']);
                $this->assertArrayHasKey('eventCount', $r['json']['data']['aggregates']);
                $this->assertSame(['eventCount'], $r['json']['data']['query']['metrics'] ?? null);
                $this->assertSame(\OWA\Module\Base\Controller\OverlayLauncher::HEATMAP_DIMENSIONS,
                    $r['json']['data']['query']['dimensions'] ?? null);
            }
        }
    }

    /** A token for a page by its path and query string does not answer for a path added beside it. */
    public function testATokenForOneWayOfNamingThePageRefusesTheOther(): void
    {
        $r = $this->ask(['siteId' => $this->profile(), 'period' => 'today'], ['pagePath' => '/other'],
            'pagePathPlusQuery', '/a?b=1');

        $this->assertSame(401, $r['status'], $r['raw']);
    }

    /** A query part, a segment or rowValues is not a parameter (400): the route asks one query. */
    public function testNoQueryPartsSegmentOrRowValues(): void
    {
        $scope = ['siteId' => $this->profile(), 'period' => 'today'];

        foreach ([
            'metrics'          => ['metrics' => '["revenue"]'],
            'dimensionFilters' => ['dimensionFilters' => '[{"dimension":"pagePath","value":"/b"}]'],
            'segment'          => ['segment' => '[{"dimension":"pagePath","value":"/b"}]'],
            'rowValues'        => ['rowValues' => json_encode(['clickX' => ['10']])],
        ] as $what => $extra) {
            $r = $this->ask($scope, $extra);

            $this->assertSame(400, $r['status'], "$what was answered");
            $this->assertNull($r['json']['data']);
            $this->assertStringContainsString($what, $r['json']['error']);
        }
    }

    /** A query of no Property is refused, whatever the token was minted for. */
    public function testAQueryNamingNoPropertyIs422(): void
    {
        $r = $this->ask(['period' => 'today']);

        $this->assertSame(422, $r['status'], $r['raw']);
        $this->assertSame('Name the Property with propertyId, or a Profile with siteId.', $r['json']['error']);
    }
}
