<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/AjaxRequestTrait.php';

/**
 * Core\Controller\Ajax: an internal JSON endpoint for a signed-in browser.
 *
 * Every rule is the base class's rather than written per endpoint: POST only,
 * a JSON body, cookies the only accepted credential, a nonce, only the
 * declared parameters, and a JSON answer for every refusal.
 */
final class AjaxControllerTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    const ACTION = 'base.testAjax';

    protected function tearDown(): void
    {
        $this->signedInBy(null);
        \OWA\Core\CoreAPI::setRequestParam('apiKey', '');

        parent::tearDown();
    }

    /** A minimal endpoint: requires $capability and a name, answers 201. */
    private function endpoint(array $params = [], string $capability = 'view_site_list')
    {
        $params += ['do' => self::ACTION, 'name' => 'Example'];

        return new class($params, $capability) extends \OWA\Core\Controller\Ajax {

            public $ran = false;

            function __construct($params, $capability)
            {
                $this->setRequiredCapability($capability);
                parent::__construct($params);
            }

            static function params()
            {
                return ['name' => ['type' => 'string', 'blank' => true, 'description' => 'A name.']];
            }

            function validate()
            {
                $this->addValidation('name', $this->param('name'), 'required',
                    ['errorMsg' => 'Give it a name.']);
            }

            function action()
            {
                $this->ran = true;

                return $this->answer(201, null, ['name' => $this->param('name')]);
            }
        };
    }

    private function signedInSession(string $role = 'viewer'): array
    {
        $user = $this->authenticateAs($role);
        $this->signedInBy('cookies');

        return $user;
    }

    public function testAnswersInJson(): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

        $r = $this->ajax($c);

        $this->assertTrue($c->ran);
        $this->assertSame(201, $r['status']);
        $this->assertSame(['data' => ['name' => 'Example'], 'error' => null], $r['json']);
    }

    public function testOnlyAPost(): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

        $r = $this->ajax($c, 'GET');

        $this->assertFalse($c->ran);
        $this->assertSame(405, $r['status']);
        $this->assertNull($r['json']['data']);
        $this->assertNotEmpty($r['json']['error']);
    }

    /** @dataProvider notJson */
    public function testABodyThatIsNotJsonIs415(string $type): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

        $r = $this->ajax($c, 'POST', $type);

        $this->assertFalse($c->ran);
        $this->assertSame(415, $r['status']);
        $this->assertNull($r['json']['data']);
        $this->assertNotEmpty($r['json']['error']);
    }

    public static function notJson(): array
    {
        return [
            'form-encoded' => ['application/x-www-form-urlencoded'],
            'multipart'    => ['multipart/form-data; boundary=x'],
            'none'         => [''],
        ];
    }

    public function testABodyThatWasNotReadIs400(): void
    {
        $this->signedInSession();
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $problem = new \ReflectionProperty(\OWA\Core\RequestContainer::class, 'json_body_problem');

        try {
            $problem->setValue($request, \OWA\Core\RequestContainer::BODY_NOT_OBJECT);
            $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

            $r = $this->ajax($c);

            $this->assertFalse($c->ran);
            $this->assertSame(400, $r['status']);
            $this->assertSame('The request body is not a JSON object.', $r['json']['error']);
        } finally {
            $problem->setValue($request, null);
        }
    }

    /** @dataProvider undeclared */
    public function testAnUndeclaredParameterIs400(array $params, string $named): void
    {
        $this->signedInSession();
        $c = $this->endpoint($params + ['nonce' => self::nonceFor(self::ACTION)]);

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(400, $r['status']);
        $this->assertStringContainsString($named, $r['json']['error']);
    }

    public static function undeclared(): array
    {
        return [
            'any other'    => [['colour' => 'blue'], 'colour'],
            'a REST route' => [['rest_route' => 'x'], 'rest_route'],
            'a siteId'     => [['siteId' => 'x'], 'siteId'],
        ];
    }

    public function testDoAndTheNonceAreTaken(): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

        $this->assertSame(201, $this->ajax($c)['status']);
        $this->assertSame(['do', 'nonce'], \OWA\Core\Controller\Ajax::REQUEST_PARAMS);
    }

    public function testAMissingNonceIs403(): void
    {
        $this->signedInSession();
        $c = $this->endpoint();

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(403, $r['status']);
    }

    public function testSignedOutIs401NotARedirect(): void
    {
        $c = $this->endpoint(['nonce' => 'whatever']);

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(401, $r['status']);
        $this->assertNotSame('redirect', $r['data']['view_method'] ?? null);
        $this->assertNotEmpty($r['json']['error']);
    }

    /** @dataProvider otherMethods */
    public function testAUserSignedInByAnotherMethodIsRefused(string $method): void
    {
        $this->authenticateAs('admin');
        $this->signedInBy($method);
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)]);

        $r = $this->ajax($c);

        $this->assertFalse($c->ran, $method);
        $this->assertSame(401, $r['status'], $method);
    }

    public static function otherMethods(): array
    {
        return [
            'application password' => ['app_password'],
            'login form'           => ['login_form'],
            'overlay token'        => ['overlay_token'],
        ];
    }

    /**
     * A legacy API key is refused on an endpoint that reads only the session,
     * as everywhere: 401, with what to use instead, and the endpoint does not
     * run.
     */
    public function testALegacyApiKeyIsRefusedWithItsReplacementNamed(): void
    {
        \OWA\Core\CoreAPI::setRequestParam('apiKey', str_repeat('a', 32));

        $this->resetCurrentUser();
        $this->signedInBy(null);
        $c = $this->endpoint(['nonce' => 'x']);
        $r = $this->ajax($c);

        $this->assertSame(401, $r['status']);
        $this->assertFalse($c->ran);
        $this->assertSame(\OWA\Core\Controller::legacyApiKeyMessage(), $r['json']['error'] ?? null);
    }

    /** A login form's fields on a cookies-only endpoint are parameters, not a sign-in. */
    public function testLoginFormFieldsDoNotSignAnyoneIn(): void
    {
        $user = $this->makeUser('admin', 'form');
        \OWA\Core\CoreAPI::setRequestParam('user_id', $user['user_id']);
        \OWA\Core\CoreAPI::setRequestParam('password', 'irrelevant');

        try {
            $this->resetCurrentUser();
            $this->signedInBy(null);

            $status = \OWA\Core\Auth::get_instance()->authenticateUser(['cookies']);

            $this->assertFalse($status['auth_status']);
            $this->assertNotSame('login_form', \OWA\Core\Auth::get_instance()->getAuthMethod());
        } finally {
            \OWA\Core\CoreAPI::setRequestParam('user_id', '');
            \OWA\Core\CoreAPI::setRequestParam('password', '');
        }
    }

    public function testABadNonceIs403(): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => 'stale0000']);

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(403, $r['status']);
        $this->assertStringContainsString('expired', $r['json']['error']);
    }

    public function testNotCapableIs403(): void
    {
        $this->signedInSession('viewer');
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION)], 'edit_users');

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(403, $r['status']);
        $this->assertNotEmpty($r['json']['error']);
    }

    /** The refusal the pipeline gives is the message alone. */
    public function testNotCapableIsTheMessageAlone(): void
    {
        $data = $this->endpoint()->authenticatedButNotCapableAction();

        $this->assertSame('Your account does not have access to this page.', $data['ajax_error']);
    }

    /** A caller's additional message follows it. */
    public function testNotCapableCarriesTheAdditionalMessage(): void
    {
        $data = $this->endpoint()->authenticatedButNotCapableAction('Profile: zz-probe');

        $this->assertSame('Your account does not have access to this page. Profile: zz-probe', $data['ajax_error']);
    }

    public function testInvalidInputIs422WithTheMessage(): void
    {
        $this->signedInSession();
        $c = $this->endpoint(['nonce' => self::nonceFor(self::ACTION), 'name' => '']);

        $r = $this->ajax($c);

        $this->assertFalse($c->ran);
        $this->assertSame(422, $r['status']);
        $this->assertSame('Give it a name.', $r['json']['error']);
    }

    public function testPendingUpdatesAre503NotARedirect(): void
    {
        $c = $this->endpoint();

        $data = (array) $c->updateAction();

        $this->assertSame(503, \OWA\Core\Response::current()->status());
        $this->assertSame('base.ajax', $data['view']);
        $this->assertNotSame('redirect', $data['view_method'] ?? null);
    }

    /** The rules are the base class's, in every request mode. */
    public function testTheRulesAreTheBaseClasss(): void
    {
        $c    = $this->endpoint();
        $mode = \OWA\Core\CoreAPI::getSetting('base', 'request_type');

        try {
            foreach (['ui', 'rest'] as $type) {
                \OWA\Core\CoreAPI::setSetting('base', 'request_type', $type);

                $this->assertInstanceOf(\OWA\Core\AdminController::class, $c);
                $this->assertSame(['cookies'], $c->acceptedAuthMethods(), $type);
                $this->assertTrue((bool) $c->is_nonce_required);
            }
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'request_type', $mode);
        }
    }
}
