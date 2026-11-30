<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

use OWA\Core\Auth;
use OWA\Module\Base\Classes\AppPasswords;

/**
 * A REST request is never signed in by the session cookies
 * (Auth::requestTakes()): not on a Controller\Rest route, and not on a
 * module's route whose controller takes the session in the web app. A
 * request carrying only the session is a 401, and its cookies are left in
 * place.
 *
 * The request carries a signed-in admin's cookies, valid now, from no other
 * origin.
 */
final class RestSessionCookieRefusedTest extends RestControllerTestCase
{
    /** @var array<string, mixed> what a test changed, to put back */
    private $saved = [];

    /** @var list<string> users whose application passwords to delete */
    private $users = [];

    protected function setUp(): void
    {
        // Saved BEFORE parent::setUp(), which skips the test when there is no
        // database. tearDown() still runs then, and puts back what was saved.
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;

        $this->saved = [
            'server' => $request->server,
            'stores' => $request->state->stores,
            'method' => $request->request_type,
            'mode'   => \OWA\Core\CoreAPI::getSetting('base', 'request_type'),
            'auth'   => Auth::get_instance()->getAuthMethod(),
            'https'  => $_SERVER['HTTPS'] ?? null,
        ];

        parent::setUp();

        $_SERVER['HTTPS'] = 'on';
        $request->request_type = 'GET';
        \OWA\Core\Response::begin();
    }

    protected function tearDown(): void
    {
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->server       = $this->saved['server'];
        $request->state->stores = $this->saved['stores'];
        $request->request_type = $this->saved['method'];
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->saved['mode']);
        $this->signedInBy($this->saved['auth']);

        if ($this->saved['https'] === null) {
            unset($_SERVER['HTTPS']);
        } else {
            $_SERVER['HTTPS'] = $this->saved['https'];
        }

        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        \OWA\Core\Response::begin();

        parent::tearDown();
    }

    private function signedInBy(?string $method): void
    {
        $auth = Auth::get_instance();

        foreach (['auth_method' => $method, '_is_user' => false] as $name => $value) {
            (new \ReflectionProperty($auth, $name))->setValue($auth, $value);
        }
    }

    /**
     * The request carries an admin's session cookies, valid now, and no
     * other credential. Nobody is signed in yet.
     *
     * @return array{0: array{id: mixed, user_id: string}, 1: string} the user, the `p` cookie
     */
    private function carrySession(): array
    {
        $user = $this->makeUser('admin', 'session');
        $row  = new \OWA\Module\Base\Entity\User();
        $row->load($user['user_id'], 'user_id');

        $credential = Auth::sessionCredential($user['user_id'], $row->get('session_epoch'),
            $row->get('password'), time() + Auth::SESSION_LIFETIME);

        $stores = &\OWA\Core\CoreAPI::serviceSingleton()->request->state->stores;
        $stores['u'] = $user['user_id'];
        $stores['p'] = $credential;

        $this->resetCurrentUser();
        $this->signedInBy('');

        return [$user, $credential];
    }

    /** The session cookies the request still carries. */
    private function carriedCredential(): ?string
    {
        return \OWA\Core\CoreAPI::serviceSingleton()->request->state->stores['p'] ?? null;
    }

    /** Run a controller as the router would and render it: status, decoded body, its data. */
    private function run_(\OWA\Core\Controller $c): array
    {
        $data = (array) $c->doAction();

        ob_start();
        $returned = !empty($data['view']) ? \OWA\Core\CoreAPI::displayView($data) : '';
        $printed  = ob_get_clean();

        return [
            'status' => \OWA\Core\Response::current()->status(),
            'json'   => json_decode((string) ($returned ?: $printed), true),
            'data'   => $data,
        ];
    }

    private function assertSignedOut(string $context): void
    {
        $this->assertFalse(\OWA\Core\CoreAPI::getCurrentUser()->isAuthenticated(), $context);
        $this->assertNotSame('cookies', Auth::get_instance()->getAuthMethod(), $context);
    }

    public function testAuthNeverTakesTheSessionOnARestRequest(): void
    {
        [, $credential] = $this->carrySession();

        foreach (['any method' => null, 'cookies named' => ['cookies'],
                  'with the others' => ['overlay_token', 'app_password', 'cookies']] as $context => $methods) {
            $this->resetCurrentUser();
            $this->signedInBy('');

            $this->assertFalse((bool) Auth::get_instance()->authenticateUser($methods)['auth_status'], $context);
            $this->assertSignedOut($context);
        }

        $this->assertSame($credential, $this->carriedCredential());
    }

    /** The control: the same cookies sign in a web app request. */
    public function testTheSameSessionSignsInAWebAppRequest(): void
    {
        [$user] = $this->carrySession();
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::UI);

        $this->assertTrue((bool) Auth::get_instance()->authenticateUser(['cookies'])['auth_status']);
        $this->assertSame('cookies', Auth::get_instance()->getAuthMethod());
        $this->assertSame($user['user_id'], \OWA\Core\CoreAPI::getCurrentUser()->getUserData('user_id'));
    }

    public function testARestV2RouteRefusesTheSession(): void
    {
        [, $credential] = $this->carrySession();

        $r = $this->run_(new \OWA\Module\Base\Controller\ProfilesRestV2(
            ['module' => 'base', 'version' => 'v2', 'do' => 'profiles']));

        $this->assertSame(401, $r['status']);
        $this->assertSame(['data' => null, 'error' => \OWA\Core\Controller::notAuthenticatedMessage()], $r['json']);
        $this->assertSignedOut('v2 profiles');
        $this->assertSame($credential, $this->carriedCredential(), 'the cookies were cleared');
    }

    /** A module's route on a screen's controller, with or without the nonce the web app once sent. */
    public function testAModuleRouteOnAScreenControllerRefusesTheSession(): void
    {
        [, $credential] = $this->carrySession();
        $route = ['module' => 'example', 'version' => 'v1', 'do' => 'things'];

        foreach (['no nonce' => [], 'a nonce' => ['nonce' => \OWA\Core\CoreAPI::createNonce('GET v1examplethings')]] as $context => $extra) {
            $this->resetCurrentUser();
            $this->signedInBy('');
            \OWA\Core\Response::begin();

            $c = new RestSessionCookieModuleRoute($route + $extra);
            // On REST, a screen's controller names no methods: any but the named-only ones.
            $this->assertNull($c->acceptedAuthMethods(), $context);

            $r = $this->run_($c);

            $this->assertSame(401, $r['status'], $context);
            $this->assertSame('base.restApi', $r['data']['view'] ?? null, $context);
            $this->assertFalse($c->acted, $context);
            $this->assertSignedOut($context);
        }

        $this->assertSame($credential, $this->carriedCredential(), 'the cookies were cleared');
    }

    /** The control: an application password signs the same route in. */
    public function testAModuleRouteOnAScreenControllerTakesAnApplicationPassword(): void
    {
        $user = $this->makeUser('admin', 'apppw');
        $this->users[] = $user['user_id'];
        $made = AppPasswords::create($user['user_id'], 'Module route', AppPasswords::SCOPE_FULL);
        $this->assertIsArray($made);

        $this->resetCurrentUser();
        $this->signedInBy('');
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->server = array_merge((array) $request->server, ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']]);

        $c = new RestSessionCookieModuleRoute(['module' => 'example', 'version' => 'v1', 'do' => 'things']);
        $r = $this->run_($c);

        $this->assertSame(200, $r['status']);
        $this->assertTrue($c->acted);
        $this->assertSame('app_password', Auth::get_instance()->getAuthMethod());
    }

    /** A route anyone may call runs signed out, and the cookies stay. */
    public function testARouteAnyoneMayCallRunsSignedOutAndKeepsTheSession(): void
    {
        [, $credential] = $this->carrySession();

        $c = new RestSessionCookieModuleRoute(['module' => 'example', 'version' => 'v1', 'do' => 'things'], '');
        $r = $this->run_($c);

        $this->assertSame(200, $r['status']);
        $this->assertTrue($c->acted);
        $this->assertSignedOut('a route anyone may call');
        $this->assertSame($credential, $this->carriedCredential(), 'the cookies were cleared');
    }
}

/** A module's REST route on a screen's controller, which takes the session in the web app. */
final class RestSessionCookieModuleRoute extends \OWA\Core\AdminController
{
    /** @var bool whether action() ran */
    public $acted = false;

    public function __construct($params, string $capability = 'view_site_list')
    {
        parent::__construct($params);

        if ($capability !== '') {
            $this->setRequiredCapability($capability);
        }
    }

    public function action()
    {
        $this->acted = true;
        $this->set('rest_v1_data', ['ok' => true]);
        $this->restResponse(200, 'rest_v1_data');
    }
}
