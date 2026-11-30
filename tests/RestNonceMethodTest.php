<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

/**
 * A REST request the session signs in carries a nonce for its route AND its
 * HTTP method: the nonce of a read does not write. No route of OWA's takes
 * the session (v1/sites and v2 take an application password, the overlays'
 * routes their token); a module's route on a screen's controller does.
 */
final class RestNonceMethodTest extends RestControllerTestCase
{
    private $authMethod;

    private $requestType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authMethod  = \OWA\Core\Auth::get_instance()->auth_method;
        $this->requestType = \OWA\Core\CoreAPI::serviceSingleton()->request->request_type;

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');
        $this->authenticateAs('admin');
        \OWA\Core\Auth::get_instance()->auth_method = 'cookies';
    }

    protected function tearDown(): void
    {
        \OWA\Core\Auth::get_instance()->auth_method = $this->authMethod;
        \OWA\Core\CoreAPI::serviceSingleton()->request->request_type = $this->requestType;
        \OWA\Core\Response::begin();

        parent::tearDown();
    }

    /** Whether a request by $method with the nonce minted for $mintedFor is refused as unauthenticated. */
    private function refused(string $method, string $mintedFor): bool
    {
        \OWA\Core\CoreAPI::serviceSingleton()->request->request_type = $method;
        \OWA\Core\Response::begin();

        $resp = $this->callEndpoint(RestNonceMethodModuleRoute::class, 'RestNonceMethodModuleRoute.php', [
            'do'      => 'things',
            'module'  => 'example',
            'version' => 'v1',
            'nonce'   => \OWA\Core\CoreAPI::createRestApiNonce('v1', 'example', 'things', $mintedFor),
        ]);

        return $resp['status'] === 401;
    }

    public function testANonceMintedForAGetIsAcceptedOnTheGet(): void
    {
        $this->assertFalse($this->refused('GET', 'GET'));
    }

    public function testANonceMintedForAGetIsRefusedOnAPostOrDeleteOfTheSameRoute(): void
    {
        $this->assertTrue($this->refused('POST', 'GET'), 'a POST took the GET nonce');
        $this->assertTrue($this->refused('DELETE', 'GET'), 'a DELETE took the GET nonce');
    }

    public function testEachMethodAcceptsItsOwnNonce(): void
    {
        $this->assertFalse($this->refused('POST', 'POST'));
        $this->assertFalse($this->refused('DELETE', 'DELETE'));
        $this->assertTrue($this->refused('GET', 'DELETE'), 'a GET took the DELETE nonce');
    }
}

/** A module's REST route on a screen's controller: it takes the session, with a nonce. */
final class RestNonceMethodModuleRoute extends \OWA\Core\AdminController
{
    public function __construct($params)
    {
        parent::__construct($params);
        $this->setRequiredCapability('view_site_list');
    }

    public function success()
    {
        $this->set('rest_v1_data', ['ok' => true]);
        $this->restResponse(200, 'rest_v1_data');
    }
}
