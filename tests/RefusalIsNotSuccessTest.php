<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

/**
 * A request the controller refused must not be reported as done.
 *
 * A missing or expired nonce answered through finishActionCall(), which calls
 * the controller's success() when the handler returns nothing. So opening
 * base.usersAdd as a plain link -- no nonce, no form data -- redirected to the
 * user list with "Success! User added", having added nobody. A cookie-signed
 * REST create without a nonce answered 201 in place of its 401.
 *
 * Driven through doAction(), where the nonce is checked. NonceFailureResponseTest
 * calls nonceFailedAction() directly, so it never saw what ran after it.
 */
final class RefusalIsNotSuccessTest extends RestControllerTestCase
{
    private $authMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authMethod = \OWA\Core\Auth::get_instance()->auth_method;
    }

    protected function tearDown(): void
    {
        \OWA\Core\Auth::get_instance()->auth_method = $this->authMethod;
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');
        \OWA\Core\Response::begin();

        parent::tearDown();
    }

    private function data($controller): array
    {
        $property = new \ReflectionProperty(\OWA\Core\Controller::class, 'data');

        return (array) $property->getValue($controller);
    }

    private function newUserParams(): array
    {
        return [
            'user_id'       => 'refused-' . $this->tok,
            'email_address' => 'refused-' . $this->tok . '@owatest.example.com',
            'real_name'     => 'Refused ' . $this->tok,
            'role'          => 'viewer',
        ];
    }

    /** @dataProvider webWrites */
    public function testAWebWriteWithoutANonceShowsTheRefusal(string $class, int $successCode): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');
        $this->authenticateAs('admin');

        $controller = new $class($this->newUserParams());
        $data = $controller->doAction();

        $this->assertSame('base.error', $data['view'] ?? null, 'the expired-form screen');
        $this->assertNotSame($successCode, $data['status_code'] ?? null, 'no success message');
        $this->assertArrayNotHasKey('redirect_action', $data);
        $this->assertSame($data, $this->data($controller));
    }

    public static function webWrites(): array
    {
        return [
            'add a user'    => [\OWA\Module\Base\Controller\UsersAdd::class, 3000],
            'delete a user' => [\OWA\Module\Base\Controller\UsersDelete::class, 3004],
        ];
    }

    public function testNoUserIsAddedWithoutANonce(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');
        $this->authenticateAs('admin');

        $params = $this->newUserParams();
        (new \OWA\Module\Base\Controller\UsersAdd($params))->doAction();

        $this->assertFalse($this->userExists($params['user_id']));
    }

    /** The control: with a valid nonce the same request adds the user and says so. */
    public function testWithANonceTheUserIsAdded(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');
        $this->authenticateAs('admin');

        $params = $this->newUserParams();
        $params['nonce'] = \OWA\Core\CoreAPI::createNonce('base.usersAdd');
        $params['do'] = 'base.usersAdd';

        // By the user_id this test chose, before the request: the row id is
        // empty if the add fails, and cleaning up by an empty id emptied
        // owa_user when this test failed once.
        $this->trackForCleanup('base.user', $params['user_id'], 'user_id');

        $data = (new \OWA\Module\Base\Controller\UsersAdd($params))->doAction();

        $u = \OWA\Core\CoreAPI::entityFactory('base.user');
        $u->load($params['user_id'], 'user_id');

        // Added: 3000 when the invitation went out, 3013 when it could not be
        // sent (a runner with no mail server).
        $this->assertContains($data['status_code'] ?? null, [3000, 3013]);
        $this->assertNotEmpty($u->get('id'));
    }

    /** A REST create signed in by the session cookies is a 401, not a 201: v2 takes an application password alone. */
    public function testACookieRestCreateIsUnauthorised(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');
        $this->authenticateAs('admin');
        \OWA\Core\Auth::get_instance()->auth_method = 'cookies';

        $params = $this->newUserParams();
        $data = (new \OWA\Module\Base\Controller\AddUserRestV2(['userId' => $params['user_id'],
            'emailAddress' => $params['email_address'], 'role' => $params['role']]))->doAction();

        $this->assertSame(401, \OWA\Core\Response::current()->status());
        $this->assertSame('base.ajax', $data['view'] ?? null);
        $this->assertFalse($this->userExists($params['user_id']));
    }
}
