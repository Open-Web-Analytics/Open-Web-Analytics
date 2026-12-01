<?php

use OWA\Core\Auth;
use OWA\Core\OverlayToken;

require_once __DIR__ . '/RestControllerTestCase.php';

/**
 * An overlay token signs in only on the route it was made for, and only on the
 * routes an overlay reads.
 *
 * The REST router runs the route in `rest_params` (module/version/route) in
 * preference to `do`, so the token is checked against that route
 * (Auth::routedAction()). And Auth tries a token only where a controller names
 * `overlay_token` (Controller\Rest\Overlay): the clicks and recording routes.
 */
final class OverlayTokenRouteTest extends RestControllerTestCase
{
    private const PARAMS = ['overlayToken', 'rest_params', 'do', 'dimensionFilters', 'siteId', 'propertyId', 'metrics', 'dimensions'];

    protected function tearDown(): void
    {
        foreach (self::PARAMS as $p) {
            \OWA\Core\CoreAPI::setRequestParam($p, '');
        }

        $this->resetCurrentUser();

        // The method of the last sign-in tried, which the next test's screens check.
        Auth::get_instance()->auth_method = null;

        parent::tearDown();
    }

    private function request(array $params): void
    {
        foreach (self::PARAMS as $p) {
            \OWA\Core\CoreAPI::setRequestParam($p, $params[$p] ?? '');
        }

        $this->resetCurrentUser();
    }

    public function testTheRoutedActionIsTheOneThatRuns(): void
    {
        $this->request(['rest_params' => 'base/v2/users', 'do' => 'clicks']);
        $this->assertSame('users', Auth::routedAction());

        $this->request(['do' => 'clicks']);
        $this->assertSame('clicks', Auth::routedAction());
    }

    public function testATokenSignsInOnlyOnItsRouteAndOnlyWhereARouteNamesIt(): void
    {
        $user  = $this->makeUser('admin', 'overlay');
        $token = OverlayToken::mint($user['user_id'], 'clicks', 'dimensionFilters', '[{"dimension":"pagePath","value":"/a"}]');
        $auth  = Auth::get_instance();
        $base  = ['overlayToken' => $token, 'dimensionFilters' => '[{"dimension":"pagePath","value":"/a"}]'];

        // Its own route, on a controller that names the token.
        $this->request($base + ['rest_params' => 'base/overlay/clicks']);
        $this->assertTrue($auth->authenticateUser(['overlay_token'])['auth_status']);

        // `do` names its route while rest_params routes elsewhere.
        $this->request($base + ['rest_params' => 'base/v2/users', 'do' => 'clicks']);
        $this->assertNotTrue($auth->authenticateUser(['overlay_token'])['auth_status']);

        // A controller that accepts any credential does not take a token.
        $this->request($base + ['rest_params' => 'base/overlay/clicks']);
        $this->assertNotTrue($auth->authenticateUser(null)['auth_status']);
    }

    public function testOnlyTheOverlayRoutesNameTheToken(): void
    {
        foreach ([\OWA\Module\Base\Controller\OverlayClicks::class, \OWA\Module\Domstream\Controller\OverlayRecording::class] as $class) {
            $this->assertSame(['overlay_token'], (new $class([]))->acceptedAuthMethods(), $class);
        }

        foreach ([\OWA\Module\Base\Controller\UsersRestV2::class, \OWA\Module\Base\Controller\ReportQueryAjax::class] as $class) {
            $this->assertNotContains('overlay_token', (array) (new $class([]))->acceptedAuthMethods(), $class);
        }
    }
}
