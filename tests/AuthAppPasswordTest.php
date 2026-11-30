<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * A REST request authenticates by the application password in its
 * Authorization header, and by nothing else when that password does not hold.
 *
 * Drives Auth::authenticateUser() with the request's own server variables, as
 * a real request would set them.
 */
final class AuthAppPasswordTest extends RestControllerTestCase
{
    /** @var array the request's server variables before the test */
    private $server;

    /** @var string */
    private $method;

    /** @var mixed the Auth singleton's method before the test: authenticate() sets it */
    private $authMethod;

    /** @var array settings a test changed, to put back */
    private $settings = [];

    /** @var array the users whose passwords to delete */
    private $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $request      = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $this->server = $request->server;
        $this->method = $request->request_type;
        $this->authMethod = \OWA\Core\Auth::get_instance()->getAuthMethod();
        $_SERVER['HTTPS'] = 'on';
    }

    protected function tearDown(): void
    {
        $request               = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->server       = $this->server;
        $request->request_type = $this->method;
        $request->setParam('apiKey', '');
        $request->setParam('signature', '');

        // A method left on the one Auth per process refuses a later screen
        // test's in-process user (Controller::checkCapabilityAndAuthenticateUser()).
        (new \ReflectionProperty(\OWA\Core\Auth::get_instance(), 'auth_method'))
            ->setValue(\OWA\Core\Auth::get_instance(), $this->authMethod);
        unset($_SERVER['HTTPS']);

        foreach ($this->settings as $name => $value) {
            \OWA\Core\CoreAPI::setSetting('base', $name, $value);
        }

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');

        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        parent::tearDown();
    }

    private function setting(string $name, $value): void
    {
        if (!array_key_exists($name, $this->settings)) {
            $this->settings[$name] = \OWA\Core\CoreAPI::getSetting('base', $name);
        }

        \OWA\Core\CoreAPI::setSetting('base', $name, $value);
    }

    /** A user and one of their passwords. */
    private function userWithPassword(string $scope = AppPasswords::SCOPE_FULL): array
    {
        $user = $this->makeUser('admin', 'apppw');
        $this->users[] = $user['user_id'];

        $made = AppPasswords::create($user['user_id'], 'Test client', $scope);
        $this->assertIsArray($made);

        return [$user, $made];
    }

    /**
     * Authenticate a request with these server variables.
     *
     * @return array auth_status, method, user_id
     */
    private function authenticate(array $server, string $method = 'GET'): array
    {
        $request               = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->server       = array_merge($this->server, $server);
        $request->request_type = $method;

        $this->resetCurrentUser();

        // One Auth per process; a request with no credential never sets the method.
        $auth = \OWA\Core\Auth::get_instance();
        $prop = new \ReflectionProperty($auth, 'auth_method');
        $prop->setValue($auth, '');

        $status = $auth->authenticateUser();
        $cu     = \OWA\Core\CoreAPI::getCurrentUser();

        return [
            'auth_status' => (bool) $status['auth_status'],
            'method'      => $auth->getAuthMethod(),
            'user_id'     => $cu->isAuthenticated() ? (string) $cu->getUserData('user_id') : '',
        ];
    }

    private static function bearer(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    private static function basic(string $user, string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':' . $token)];
    }

    public function testABearerTokenAuthenticatesAsItsUser(): void
    {
        list($user, $made) = $this->userWithPassword();

        $result = $this->authenticate(self::bearer($made['token']));

        $this->assertTrue($result['auth_status']);
        $this->assertSame('app_password', $result['method']);
        $this->assertSame($user['user_id'], $result['user_id']);
    }

    /**
     * Where .htaccess puts the header for PHP-FPM, after the api/ rewrite: the
     * internal redirect renames HTTP_AUTHORIZATION, and Basic arrives with no
     * PHP_AUTH_USER or PHP_AUTH_PW beside it.
     */
    public function testTheHeaderIsReadAfterARewriteRenamesIt(): void
    {
        list($user, $made) = $this->userWithPassword();

        $bearer = ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']];
        $basic  = ['REDIRECT_HTTP_AUTHORIZATION'
            => 'Basic ' . base64_encode($user['user_id'] . ':' . $made['token'])];

        foreach (['Bearer' => $bearer, 'Basic' => $basic] as $form => $server) {
            $result = $this->authenticate($server);

            $this->assertTrue($result['auth_status'], "$form in REDIRECT_HTTP_AUTHORIZATION did not authenticate.");
            $this->assertSame($user['user_id'], $result['user_id']);
        }
    }

    public function testBasicAuthNeedsThePasswordsOwnUser(): void
    {
        list($user, $made) = $this->userWithPassword();
        $other = $this->makeUser('admin', 'other');

        $this->assertTrue($this->authenticate(self::basic($user['user_id'], $made['token']))['auth_status']);
        $this->assertFalse($this->authenticate(self::basic($other['user_id'], $made['token']))['auth_status'],
            'A password authenticated a request that named another user.');
    }

    /** A credential that was named and did not hold is not retried as anything else. */
    public function testAFailedPasswordIsNotRetriedAsAnythingElse(): void
    {
        list(, $made) = $this->userWithPassword();
        $wrong = substr($made['token'], 0, 12) . str_repeat('x', 32);

        $result = $this->authenticate(self::bearer($wrong));

        $this->assertFalse($result['auth_status']);
        $this->assertSame('app_password', $result['method']);
        $this->assertSame('', $result['user_id']);
    }

    /**
     * A refused application password, a wrong one or one not shaped like one,
     * is answered with its own 401 message; a request without one with the
     * general message.
     */
    public function testARefusedPasswordIsAnsweredAsSuch(): void
    {
        list(, $made) = $this->userWithPassword();
        $wrong = substr($made['token'], 0, 12) . str_repeat('x', 32);

        foreach ([$wrong, 'x'] as $token) {
            $this->assertFalse($this->authenticate(self::bearer($token))['auth_status']);
            $this->assertSame(\OWA\Core\Controller::refusedAppPasswordMessage(), self::refusal()['msg'] ?? null, $token);
        }

        $this->assertFalse($this->authenticate([])['auth_status']);
        $this->assertSame(\OWA\Core\Controller::notAuthenticatedMessage(), self::refusal()['msg'] ?? null);
    }

    /** A site behind HTTP Basic auth sends its own password; that is not ours. */
    public function testABasicPasswordThatIsNotATokenIsLeftAlone(): void
    {
        $result = $this->authenticate(self::basic('staging', 'the site password'));

        $this->assertFalse($result['auth_status']);
        $this->assertNotSame('app_password', $result['method'], 'A site password was read as an application password.');
    }

    /** @return array<string, array{array<string, string>, array<string, string>}> params, server variables */
    public static function legacyCredentials(): array
    {
        return [
            'apiKey parameter'     => [['apiKey' => str_repeat('a', 32)], []],
            'signature parameter'  => [['signature' => 'c2ln'], []],
            'X-API-Key header'     => [[], ['HTTP_X_API_KEY' => str_repeat('a', 32)]],
            'X-Signature header'   => [[], ['HTTP_X_SIGNATURE' => 'c2ln']],
        ];
    }

    /**
     * The legacy API key and request signature are refused, and the refusal
     * is not a fall-through: a valid application password on the same request
     * does not sign it in either.
     *
     * @dataProvider legacyCredentials
     */
    public function testALegacyApiKeyOrSignatureIsRefused(array $params, array $server): void
    {
        list(, $made) = $this->userWithPassword();
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;

        foreach ($params as $name => $value) {
            $request->setParam($name, $value);
        }

        try {
            foreach ([[], self::bearer($made['token'])] as $also) {
                $result = $this->authenticate($server + $also);

                $this->assertFalse($result['auth_status']);
                $this->assertSame('', $result['user_id']);
                $this->assertTrue(\OWA\Core\Auth::get_instance()->refusedLegacyApiKey());
            }
        } finally {
            foreach ($params as $name => $value) {
                $request->setParam($name, '');
            }
        }

        // Without it, the same password signs the request in.
        $result = $this->authenticate(self::bearer($made['token']));
        $this->assertTrue($result['auth_status']);
        $this->assertFalse(\OWA\Core\Auth::get_instance()->refusedLegacyApiKey());
    }

    /** A REST request refused for a legacy credential is answered 401 with what to use instead. */
    public function testTheRestRefusalNamesApplicationPasswords(): void
    {
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->setParam('apiKey', str_repeat('a', 32));
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');

        try {
            $this->authenticate([]);

            $msg = self::refusal()['msg'] ?? null;

            $this->assertSame(401, \OWA\Core\Response::current()->status());
            $this->assertSame(\OWA\Core\Controller::legacyApiKeyMessage(), $msg);
            $this->assertStringContainsString('application password', $msg);
            $this->assertStringContainsString('Authorization header', $msg);
        } finally {
            $request->setParam('apiKey', '');
        }

        // Any other failure keeps the general message.
        $this->authenticate([]);
        $this->assertNotSame(\OWA\Core\Controller::legacyApiKeyMessage(), self::refusal()['msg'] ?? null);
    }

    /** The error a REST controller answers a request it could not authenticate with. */
    private static function refusal(): array
    {
        $c = new \OWA\Core\Controller([]);
        $c->notAuthenticatedAction();

        return (array) ((array) (new \ReflectionProperty(\OWA\Core\Controller::class, 'data'))->getValue($c))['error_msg'];
    }

    public function testAReadOnlyPasswordAuthenticatesOnlyAGet(): void
    {
        list(, $made) = $this->userWithPassword(AppPasswords::SCOPE_READ);

        $this->assertTrue($this->authenticate(self::bearer($made['token']), 'GET')['auth_status']);
        $this->assertTrue($this->authenticate(self::bearer($made['token']), 'HEAD')['auth_status']);

        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->assertFalse($this->authenticate(self::bearer($made['token']), $method)['auth_status'], $method);
        }

        // Exactly the methods AppPasswords::READ_METHODS names, which the wiki's scope table lists.
        foreach (['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertSame(in_array($method, AppPasswords::READ_METHODS, true),
                $this->authenticate(self::bearer($made['token']), $method)['auth_status'], $method);
        }
    }

    public function testARevokedPasswordFails(): void
    {
        list($user, $made) = $this->userWithPassword();
        AppPasswords::revoke($made['lookup_id'], $user['user_id']);

        $this->assertFalse($this->authenticate(self::bearer($made['token']))['auth_status']);
    }

    public function testADeletedUsersPasswordFails(): void
    {
        list($user, $made) = $this->userWithPassword();
        \OWA\Core\CoreAPI::entityFactory('base.user')->delete($user['id'], 'id');

        $this->assertFalse($this->authenticate(self::bearer($made['token']))['auth_status']);
    }

    /**
     * @covers-setting base.app_passwords_enabled
     */
    public function testTurningThemOffRefusesEveryOne(): void
    {
        list(, $made) = $this->userWithPassword();
        $this->setting('app_passwords_enabled', false);

        $this->assertFalse($this->authenticate(self::bearer($made['token']))['auth_status']);
    }

    /**
     * @covers-setting base.app_passwords_require_https
     */
    public function testPlainHttpIsRefusedUnlessAllowed(): void
    {
        list(, $made) = $this->userWithPassword();
        unset($_SERVER['HTTPS']);

        $this->assertFalse($this->authenticate(self::bearer($made['token']))['auth_status']);

        $this->setting('app_passwords_require_https', false);

        $this->assertTrue($this->authenticate(self::bearer($made['token']))['auth_status']);
    }

    /** The web screens are cookie sessions; a password is for the REST API. */
    public function testOutsideTheRestApiTheHeaderIsIgnored(): void
    {
        list(, $made) = $this->userWithPassword();
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');

        $result = $this->authenticate(self::bearer($made['token']));

        $this->assertFalse($result['auth_status']);
        $this->assertNotSame('app_password', $result['method']);
    }

    /** Each proxy appends, so the left end of the chain is the client's to choose. */
    public function testUseIsRecordedFromTheNearestPublicHop(): void
    {
        list($user, $made) = $this->userWithPassword();

        // Behind a proxy on this host, as the chain's last hop.
        $this->authenticate(self::bearer($made['token']) + [
            'REMOTE_ADDR'          => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 203.0.113.5, 10.0.0.2',
        ]);

        $row = AppPasswords::forUser($user['user_id'])[0];

        $this->assertSame('203.0.113.5', $row['last_used_ip']);
        $this->assertNotEmpty($row['last_used_at']);
    }
}
