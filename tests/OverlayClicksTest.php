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

    // The filters as the link carries them: their JSON.
    private const FILTERS = '[{"dimension":"pagePath","value":"/a"}]';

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
     * A request to the route with a token for its own query: the query's
     * SCOPE parameters are bound, and $extra is sent besides.
     *
     * @param  array<string, string> $scope OverlayToken::SCOPE values
     * @param  array<string, string> $extra
     * @return array{status: int, json: mixed, raw: string}
     */
    private function ask(array $scope, array $extra = []): array
    {
        $user  = $this->makeUser('admin', 'overlay');
        $token = OverlayToken::mint($user['user_id'], 'clicks', 'dimensionFilters', self::FILTERS,
            OverlayToken::DEFAULT_TTL, $scope);

        return $this->http('GET', ['do' => 'clicks', 'module' => 'base', 'version' => 'overlay',
            'dimensionFilters' => self::FILTERS, 'overlayToken' => $token] + $scope + $extra);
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

    /** The heatmap's token answers the query on its link, and every page of it: the token does not bind the page. */
    public function testTheTokenAnswersItsQueryAndEachPage(): void
    {
        $scope = ['metrics' => '["eventCount"]', 'dimensions' => '["clickX"]', 'siteId' => $this->profile(), 'period' => 'today'];

        foreach ([[], ['page' => '2']] as $page) {
            $r = $this->ask($scope, $page);

            $this->assertSame(200, $r['status'], $r['raw']);
            $this->assertNull($r['json']['error']);
            $this->assertIsArray($r['json']['data']['aggregates']);
        }
    }

    /** A segment or rowValues, which the token does not bind, is not a parameter (400). */
    public function testNoSegmentOrRowValues(): void
    {
        $scope = ['metrics' => '["eventCount"]', 'dimensions' => '["clickX"]', 'siteId' => $this->profile(), 'period' => 'today'];

        foreach ([
            'segment'   => ['segment' => '[{"dimension":"pagePath","value":"/b"}]'],
            'rowValues' => ['rowValues' => json_encode(['clickX' => ['10']])],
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
        $r = $this->ask(['metrics' => '["eventCount"]', 'period' => 'today']);

        $this->assertSame(422, $r['status'], $r['raw']);
        $this->assertSame('Name the Property with propertyId, or a Profile with siteId.', $r['json']['error']);
    }
}
