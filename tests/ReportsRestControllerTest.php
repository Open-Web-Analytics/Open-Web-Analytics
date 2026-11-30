<?php

require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/AjaxRequestTrait.php';

/**
 * GET base/v1/reports: the heatmap overlay's query (Controller\ReportsRest),
 * signed in by the overlay's token and nothing else. The query itself is
 * ReportQueryTest's.
 */
final class ReportsRestControllerTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    /** A session or an application password does not sign in here: v1/reports is the overlay's alone. */
    public function testOnlyAnOverlayTokenSignsIn(): void
    {
        $this->assertSame(['overlay_token'], (new \OWA\Module\Base\Controller\ReportsRest([]))->acceptedAuthMethods());

        $site  = $this->profile(true);
        $query = ['metrics' => 'pageViews', 'period' => 'today', 'siteId' => $site];

        // An application password, signed in earlier in the request.
        $this->authenticateAs('admin');
        $this->signedInBy('app_password');

        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\ReportsRest::class, 'reportsRestController.php', $query);

        $this->assertSame(401, $resp['status'], 'app_password');
        $this->assertNull($resp['data'], 'app_password');

        // The session cookies an admin's browser carries.
        $user = $this->makeUser('admin', 'session');
        $row  = new \OWA\Module\Base\Entity\User();
        $row->load($user['user_id'], 'user_id');
        $stores = &\OWA\Core\CoreAPI::serviceSingleton()->request->state->stores;
        $saved  = $stores;
        $stores['u'] = $user['user_id'];
        $stores['p'] = \OWA\Core\Auth::sessionCredential($user['user_id'], $row->get('session_epoch'),
            $row->get('password'), time() + \OWA\Core\Auth::SESSION_LIFETIME);
        $this->resetCurrentUser();
        $this->signedInBy('');

        try {
            $resp = $this->callEndpoint(\OWA\Module\Base\Controller\ReportsRest::class, 'reportsRestController.php', $query);

            $this->assertSame(401, $resp['status'], 'cookies');
            $this->assertNull($resp['data'], 'cookies');
        } finally {
            $stores = $saved;
            $this->signedInBy(null);
        }
    }

    /** A report name, also the path segment after reports/, is refused. */
    public function testANamedReportIsRefused(): void
    {
        $this->assertSame(['report_name' => 'report_name is not supported. Ask for metrics and dimensions instead.'],
            \OWA\Module\Base\Controller\ReportsRest::restParamProblems(['report_name' => 'visit', 'metrics' => 'pageViews']));
    }

    /** The request parameters Auth reads an overlay token's request from. */
    private const OVERLAY_REQUEST = ['overlayToken', 'rest_params', 'constraints', 'siteId', 'metrics',
        'dimensions', 'period', 'segment', 'rowValues'];

    /**
     * The heatmap's token answers the query on its link. A segment or
     * rowValues, which the token does not bind, is not a parameter (400).
     */
    public function testAnOverlayTokenAnswersItsQueryAndNoSegmentOrRowValues(): void
    {
        $user  = $this->makeUser('admin', 'overlay');
        $base  = ['metrics' => 'eventCount', 'dimensions' => 'clickX', 'constraints' => 'pagePath==/a',
                  'siteId' => $this->profile(true), 'period' => 'today'];
        $token = \OWA\Core\OverlayToken::mint($user['user_id'], 'reports', 'constraints', 'pagePath==/a',
            \OWA\Core\OverlayToken::DEFAULT_TTL, $base);

        $ask = function (array $extra) use ($base, $token): array {
            $params = $base + $extra + ['overlayToken' => $token, 'rest_params' => 'base/v1/reports'];

            foreach (self::OVERLAY_REQUEST as $name) {
                \OWA\Core\CoreAPI::setRequestParam($name, $params[$name] ?? '');
            }

            $this->resetCurrentUser();

            return $this->callEndpoint(\OWA\Module\Base\Controller\ReportsRest::class, 'reportsRestController.php', $params);
        };

        try {
            $link = $ask([]);

            $this->assertSame(200, $link['status'], 'the link itself');
            $this->assertEnvelope($link, 200);
            $this->assertIsArray($link['data']['aggregates']);

            foreach ([
                'segment'   => ['segment' => 'pagePath==/b'],
                'rowValues' => ['rowValues' => json_encode(['clickX' => ['10']])],
            ] as $what => $extra) {
                $resp = $ask($extra);

                $this->assertSame(400, $resp['status'], "$what was answered");
                $this->assertStringContainsString($what, $resp['raw']);
            }
        } finally {
            foreach (self::OVERLAY_REQUEST as $name) {
                \OWA\Core\CoreAPI::setRequestParam($name, '');
            }

            (new \ReflectionProperty(\OWA\Core\Auth::class, 'auth_method'))->setValue(\OWA\Core\Auth::get_instance(), null);
        }
    }

    /**
     * A Profile of its own, and optionally a cube for its Property.
     *
     * A query names its Profile -- one naming neither propertyId nor siteId
     * is refused -- and whether it can be answered depends on that Profile's
     * Property having a cube. So each test names the Profile it means and says
     * whether its cube exists, rather than relying on whatever an earlier test
     * left behind.
     */
    private function profile(bool $with_cube): string
    {
        $site     = $this->makeSite($with_cube ? 'cubed' : 'uncubed');
        $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($site['site_id']);

        if ($with_cube) {
            $this->assertTrue(\OWA\Module\Base\Classes\Cube\Cubes::create($property));
            $this->cubes[] = $property;
        }

        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();

        return $site['site_id'];
    }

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

        parent::tearDown();
    }
}
