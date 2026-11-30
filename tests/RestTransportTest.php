<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * Core\Controller\Rest and its two versions: an application password is the
 * only credential, the route's method is enforced, undeclared parameters are
 * refused; v2 reads JSON writes and answers in the Ajax envelope, v1 reads
 * forms and answers in its own.
 *
 * The controllers are the shipped sites and profiles routes, built and run
 * as the router runs them.
 */
final class RestTransportTest extends RestControllerTestCase
{
    /** @var array the request's server variables before the test */
    private $server;

    /** @var string */
    private $method;

    /** @var mixed */
    private $authMethod;

    /** @var list<string> users whose application passwords to delete */
    private $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $request          = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $this->server     = $request->server;
        $this->method     = $request->request_type;
        $this->authMethod = \OWA\Core\Auth::get_instance()->getAuthMethod();
        $_SERVER['HTTPS'] = 'on';
        \OWA\Core\Response::begin();
    }

    protected function tearDown(): void
    {
        $request               = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->server       = $this->server;
        $request->request_type = $this->method;
        $this->bodyProblem(null);
        $this->signedInBy($this->authMethod);
        unset($_SERVER['HTTPS']);

        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Driving a route
    // ------------------------------------------------------------------

    /** The request as it reaches the controller: its method, its headers. */
    private function as(string $method, array $server = []): void
    {
        $request               = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->request_type = $method;
        $request->server       = array_merge((array) $this->server, $server);
    }

    private function bodyProblem(?string $problem): void
    {
        $p = new \ReflectionProperty(\OWA\Core\RequestContainer::class, 'json_body_problem');
        $p->setValue(\OWA\Core\CoreAPI::serviceSingleton()->request, $problem);
    }

    private function signedInBy(?string $method): void
    {
        $auth = \OWA\Core\Auth::get_instance();

        foreach (['auth_method' => $method, '_is_user' => false] as $name => $value) {
            (new \ReflectionProperty($auth, $name))->setValue($auth, $value);
        }
    }

    /** The route's params as the router passes them. */
    private static function routed(string $version, string $route, array $params = []): array
    {
        return $params + ['module' => 'base', 'version' => $version, 'do' => $route];
    }

    /** Run a controller and render it: status, the decoded body, the controller's data. */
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

    private function v2List(array $params = []): array
    {
        return $this->run_(new \OWA\Module\Base\Controller\ProfilesRestV2(self::routed('v2', 'profiles', $params)));
    }

    private function v2Create(array $params = []): array
    {
        return $this->run_(new \OWA\Module\Base\Controller\AddProfileRestV2(self::routed('v2', 'profiles', $params)));
    }

    private function v1List(array $params = []): array
    {
        return $this->run_(new \OWA\Module\Base\Controller\SitesRest(self::routed('v1', 'sites', $params)));
    }

    private const JSON = ['CONTENT_TYPE' => 'application/json'];

    /** A signed-in admin by an application password in the Authorization header. */
    private function withAppPassword(string $role = 'admin'): array
    {
        $user = $this->makeUser($role, 'apppw');
        $this->users[] = $user['user_id'];

        $made = AppPasswords::create($user['user_id'], 'Transport test', AppPasswords::SCOPE_FULL);
        $this->assertIsArray($made);

        $this->resetCurrentUser();
        $this->signedInBy('');

        return [$user, $made];
    }

    // ------------------------------------------------------------------
    // Rest: the credential
    // ------------------------------------------------------------------

    public function testAnApplicationPasswordSignsARouteIn(): void
    {
        [$user, $made] = $this->withAppPassword();
        $this->as('GET', ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']]);

        $r = $this->v2List();

        $this->assertSame(200, $r['status']);
        $this->assertSame('app_password', \OWA\Core\Auth::get_instance()->getAuthMethod());
        $this->assertSame($user['user_id'], \OWA\Core\CoreAPI::getCurrentUser()->getUserData('user_id'));
    }

    public function testTheOnlyCredentialIsAnApplicationPassword(): void
    {
        foreach ([\OWA\Module\Base\Controller\SitesRest::class, \OWA\Module\Base\Controller\AddSiteRest::class,
                  \OWA\Module\Base\Controller\ProfilesRestV2::class, \OWA\Module\Base\Controller\AddProfileRestV2::class] as $class) {

            $this->assertSame(['app_password'], (new $class([]))->acceptedAuthMethods(), $class);
        }
    }

    /** A user signed in by the session cookies earlier in the request is refused, on either version. */
    public function testASessionCookieIsRefused(): void
    {
        foreach (['v1' => fn () => $this->v1List(), 'v2' => fn () => $this->v2List()] as $version => $call) {
            $this->authenticateAs('admin');
            $this->signedInBy('cookies');
            $this->as('GET');

            $r = $call();

            $this->assertSame(401, $r['status'], $version);
        }
    }

    public function testNoApplicationPasswordIs401(): void
    {
        $this->signedInBy('');
        $this->as('GET');

        $r = $this->v2List();

        $this->assertSame(401, $r['status']);
        $this->assertSame(['data' => null, 'error' => \OWA\Core\Controller::notAuthenticatedMessage()], $r['json']);
    }

    public function testARevokedApplicationPasswordIs401(): void
    {
        [$user, $made] = $this->withAppPassword();
        AppPasswords::revoke($made['lookup_id'], $user['user_id']);
        $this->as('GET', ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']]);

        foreach (['v1' => fn () => $this->v1List(), 'v2' => fn () => $this->v2List()] as $version => $call) {
            $this->resetCurrentUser();
            $this->signedInBy('');

            $r = $call();

            $this->assertSame(401, $r['status'], $version);
        }

        $this->assertSame(\OWA\Core\Controller::refusedAppPasswordMessage(), $r['json']['error']);
    }

    // ------------------------------------------------------------------
    // Rest: the method and the parameters
    // ------------------------------------------------------------------

    /** Signed in, a method the route does not register this controller under is a 405 on either version. */
    public function testAnotherMethodIs405(): void
    {
        $this->authenticateAs('admin');

        $this->as('PUT', self::JSON);
        $r = $this->v2List();

        $this->assertSame(405, $r['status']);
        $this->assertSame(['data', 'error'], array_keys($r['json']));
        $this->assertNotEmpty($r['json']['error']);

        $this->as('POST', self::JSON);
        $this->assertSame(405, $this->v2List()['status'], 'POST is the create controller\'s');

        $this->as('DELETE');
        $r = $this->v1List();

        $this->assertSame(405, $r['status']);
        $this->assertSame(405, $r['json']['httpResponse']['status_code']);

        $this->as('HEAD');
        $this->assertSame(200, $this->v2List()['status'], 'HEAD is answered by GET');
    }

    /** A method the route does not register reaches a Rest route's controller, which signs the caller in first. */
    public function testTheRouterHandsAnotherMethodToTheRoute(): void
    {
        $route = \OWA\Core\CoreAPI::restRouteOfAnotherMethod('base', 'v2', 'profiles');

        $this->assertTrue(is_subclass_of($route['class_name'], \OWA\Core\Controller\Rest::class));
        $this->assertNull(\OWA\Core\CoreAPI::restRouteOfAnotherMethod('base', 'v1', 'reports'), 'the heatmap\'s, not on Controller\Rest');
        $this->assertNull(\OWA\Core\CoreAPI::restRouteOfAnotherMethod('base', 'v2', 'nosuchroute'));

        $this->signedInBy('');
        $this->as('PUT', self::JSON);

        $this->assertSame(401, $this->v2List()['status'], 'an anonymous caller is not told the route exists');
    }

    /** @dataProvider undeclared */
    public function testAnUndeclaredParameterIs400(string $name): void
    {
        $this->authenticateAs('admin');
        $this->as('GET');

        $r = $this->v2List([$name => 'x']);

        $this->assertSame(400, $r['status']);
        $this->assertStringContainsString($name, $r['json']['error']);

        $r = $this->v1List([$name => 'x']);

        $this->assertSame(400, $r['status']);
        $this->assertSame([$name], array_keys($r['json']['error'][1]));
    }

    public static function undeclared(): array
    {
        return [
            'any other'  => ['period'],
            // There is no nonce path: an application password needs none.
            'a nonce'    => ['nonce'],
            'a property' => ['propertyId'],
        ];
    }

    public function testTheRouteParametersAreTaken(): void
    {
        $this->authenticateAs('admin');
        $this->as('GET');

        $this->assertSame(200, $this->v2List(['rest_params' => 'base/v2/profiles', 'rest_route' => ['class_name' => 'x']])['status']);
    }

    // ------------------------------------------------------------------
    // v2: JSON
    // ------------------------------------------------------------------

    /** @dataProvider notJson */
    public function testAWriteThatIsNotJsonIs415(string $type): void
    {
        $this->authenticateAs('admin');
        $this->as('POST', ['CONTENT_TYPE' => $type]);

        $r = $this->v2Create(['domain' => 'v2-transport.example.test']);

        $this->assertSame(415, $r['status']);
        $this->assertSame(['data', 'error'], array_keys($r['json']));
        $this->assertNull($r['json']['data']);
    }

    public static function notJson(): array
    {
        return [
            'form-encoded' => ['application/x-www-form-urlencoded'],
            'multipart'    => ['multipart/form-data; boundary=x'],
            'none'         => [''],
            'text'         => ['text/plain'],
        ];
    }

    public function testABodyThatWasNotReadIsRefused(): void
    {
        $this->authenticateAs('admin');
        $this->as('POST', self::JSON);

        foreach ([\OWA\Core\RequestContainer::BODY_MALFORMED  => 400,
                  \OWA\Core\RequestContainer::BODY_NOT_OBJECT => 400,
                  \OWA\Core\RequestContainer::BODY_TOO_LARGE  => 413] as $problem => $status) {

            $this->bodyProblem($problem);
            $r = $this->v2Create();

            $this->assertSame($status, $r['status'], $problem);
            $this->assertNotEmpty($r['json']['error'], $problem);
        }
    }

    /** The statuses and the envelope are Controller\Ajax's. */
    public function testTheRefusalsAreAjaxs(): void
    {
        $c = new \OWA\Module\Base\Controller\AddProfileRestV2([]);
        $this->signedInBy('');

        $refusals = [
            401 => fn () => $c->notAuthenticatedAction(),
            403 => fn () => $c->authenticatedButNotCapableAction(),
            422 => function () use ($c) {
                $c->set('validation_errors', ['domain' => 'Domain is required.']);

                return $c->errorAction();
            },
            503 => fn () => $c->updateAction(),
        ];

        foreach ($refusals as $status => $refuse) {
            $data = $refuse();

            $this->assertSame($status, \OWA\Core\Response::current()->status(), (string) $status);
            $this->assertSame('base.ajax', $data['view'], (string) $status);

            ob_start();
            $returned = \OWA\Core\CoreAPI::displayView($data);
            $printed  = ob_get_clean();
            $json     = json_decode((string) ($returned ?: $printed), true);

            $this->assertSame(['data', 'error'], array_keys($json), (string) $status);
            $this->assertNull($json['data'], (string) $status);
            $this->assertIsString($json['error'], (string) $status);

            if ($status === 422) {
                $this->assertSame('Domain is required.', $json['error']);
            }
        }
    }

    // ------------------------------------------------------------------
    // v1: forms
    // ------------------------------------------------------------------

    public function testAV1WriteInJsonIs415(): void
    {
        $this->authenticateAs('admin');
        $this->as('POST', self::JSON);

        $r = $this->run_(new \OWA\Module\Base\Controller\AddSiteRest(self::routed('v1', 'sites', ['domain' => 'v1-json.example.test'])));

        $this->assertSame(415, $r['status']);
        $this->assertSame(415, $r['json']['httpResponse']['status_code']);
    }

    public function testAV1WriteReadsAForm(): void
    {
        $this->authenticateAs('admin');
        $this->as('POST', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        // No domain: refused by validation, after the transport took the request.
        $r = $this->run_(new \OWA\Module\Base\Controller\AddSiteRest(self::routed('v1', 'sites', ['name' => 'Example'])));

        $this->assertSame(422, $r['status']);
    }
}
