<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Core\OverlayToken;
use OWA\Module\Base\Classes\AppPasswords;

/**
 * Controller\Rest\Overlay, over the path api/index.php serves: the overlay's
 * token is the only credential, GET is the only method, the answer is
 * { data, error } with the CORS headers a tracked site's origin is given.
 *
 * Through GET base/overlay/clicks, as the heatmap's link calls it.
 */
final class RestOverlayTest extends RestControllerTestCase
{
    use RestHttpTrait;

    // The filters as the link carries them: their JSON.
    private const FILTERS = '[{"dimension":"pagePath","value":"/a"}]';

    /** @var list<string> users whose application passwords to delete */
    private $users = [];

    /** @var string[] Properties whose cubes this test created */
    private $cubes = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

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
     * A Profile, an admin, and the heatmap's link for them: the query and its
     * token. A query is answered once the Property has a cube ($cube).
     *
     * @return array{0: array<string, string>, 1: array{id:mixed, site_id:string, domain:string}, 2: array{id:mixed, user_id:string}}
     */
    private function link(string $action = 'clicks', bool $cube = false): array
    {
        $site = $this->makeSite('overlay');

        if ($cube) {
            $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($site['site_id']);

            $this->assertTrue(\OWA\Module\Base\Classes\Cube\Cubes::create($property));
            $this->cubes[] = $property;
            \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();
        }

        $user  = $this->makeUser('admin', 'overlay');
        $scope = ['siteId' => $site['site_id'], 'metrics' => '["eventCount"]', 'dimensions' => '["clickX"]', 'period' => 'today'];
        $query = ['do' => 'clicks', 'module' => 'base', 'version' => 'overlay', 'dimensionFilters' => self::FILTERS] + $scope;

        $query['overlayToken'] = OverlayToken::mint($user['user_id'], $action, 'dimensionFilters', self::FILTERS,
            OverlayToken::DEFAULT_TTL, $scope);

        return [$query, $site, $user];
    }

    /** The tracked site's origin. */
    private static function from(array $site): array
    {
        return ['HTTP_ORIGIN' => $site['domain']];
    }

    private function assertRefused(array $r, int $status, string $context): void
    {
        $this->assertSame($status, $r['status'], "$context: " . $r['raw']);
        $this->assertSame(['data', 'error'], array_keys((array) $r['json']), $context);
        $this->assertNull($r['json']['data'], $context);
        $this->assertIsString($r['json']['error'], $context);
    }

    public function testTheTokenAnswersInDataAndErrorWithTheCorsHeaders(): void
    {
        [$query, $site] = $this->link('clicks', true);

        $r = $this->http('GET', $query, self::from($site));

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame(['data', 'error'], array_keys($r['json']));
        $this->assertNull($r['json']['error']);
        $this->assertIsArray($r['json']['data']['resultsRows']);
        $this->assertSame('overlay_token', \OWA\Core\Auth::get_instance()->getAuthMethod());

        $response = \OWA\Core\Response::current();

        $this->assertSame([$site['domain']], $response->headerValues('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $response->headerValues('Vary'));
        $this->assertSame([], $response->headerValues('Access-Control-Allow-Credentials'));
    }

    /** HEAD takes the GET route. */
    public function testHeadIsAnswered(): void
    {
        [$query, $site] = $this->link('clicks', true);

        $this->assertSame(200, $this->http('HEAD', $query, self::from($site))['status']);
    }

    public function testNoTokenIs401WithTheCorsHeaders(): void
    {
        [$query, $site] = $this->link();
        unset($query['overlayToken']);

        $r = $this->http('GET', $query, self::from($site));

        $this->assertRefused($r, 401, 'no token');
        $this->assertSame(\OWA\Core\Controller::notAuthenticatedMessage(), $r['json']['error']);
        $this->assertSame([$site['domain']], \OWA\Core\Response::current()->headerValues('Access-Control-Allow-Origin'));
    }

    /** Another origin is answered without Access-Control-Allow-Origin, so its page cannot read the answer. */
    public function testAnotherOriginIsNotAllowed(): void
    {
        [$query] = $this->link('clicks', true);

        $r = $this->http('GET', $query, ['HTTP_ORIGIN' => 'https://elsewhere.example']);

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame([], \OWA\Core\Response::current()->headerValues('Access-Control-Allow-Origin'));
    }

    public function testATokenForAnotherRouteIs401(): void
    {
        [$query, $site] = $this->link('recording');

        $this->assertRefused($this->http('GET', $query, self::from($site)), 401, 'a recording token');
    }

    public function testAnApplicationPasswordIsRefused(): void
    {
        [$query, $site, $user] = $this->link();
        unset($query['overlayToken']);

        $this->users[] = $user['user_id'];
        $made = AppPasswords::create($user['user_id'], 'Overlay test');
        $this->assertIsArray($made);

        $r = $this->http('GET', $query, self::from($site) + ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']]);

        $this->assertRefused($r, 401, 'an application password');
        $this->assertNotSame('app_password', \OWA\Core\Auth::get_instance()->getAuthMethod());
    }

    public function testTheSessionCookiesAreRefused(): void
    {
        [$query, $site, $user] = $this->link();
        unset($query['overlayToken']);

        $row = new \OWA\Module\Base\Entity\User();
        $row->load($user['user_id'], 'user_id');
        $p = \OWA\Core\Auth::sessionCredential($user['user_id'], $row->get('session_epoch'),
            $row->get('password'), time() + \OWA\Core\Auth::SESSION_LIFETIME);

        $cookie = 'owa_u=' . rawurlencode($user['user_id']) . '; owa_p=' . rawurlencode($p);

        $this->assertRefused($this->http('GET', $query, self::from($site) + ['HTTP_COOKIE' => $cookie]), 401, 'the session cookies');
    }

    /** A method other than GET, with a token that signs in, is a 405 naming GET. */
    public function testAnotherMethodIs405(): void
    {
        [$query, $site] = $this->link();

        foreach (['POST', 'DELETE'] as $method) {
            $r = $this->http($method, $query, self::from($site));

            $this->assertRefused($r, 405, $method);
            $this->assertSame(['GET'], \OWA\Core\Response::current()->headerValues('Allow'), $method);
        }
    }

    /** No such overlay route answers as a route without a credential does, in the same envelope. */
    public function testAnUnknownOverlayRouteIs401InTheEnvelope(): void
    {
        [$query, $site] = $this->link();
        $query['do'] = 'nosuchroute';

        $r = $this->http('GET', $query, self::from($site));

        $this->assertRefused($r, 401, 'no such route');
        $this->assertSame(\OWA\Core\Controller::notAuthenticatedMessage(), $r['json']['error']);
        $this->assertSame([$site['domain']], \OWA\Core\Response::current()->headerValues('Access-Control-Allow-Origin'));
    }
}
