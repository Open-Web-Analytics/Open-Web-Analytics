<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/SettingsSingletonSnapshot.php';
require_once __DIR__ . '/AjaxRequestTrait.php';

/**
 * The screens about the signed-in user's own account need a signed-in user,
 * even on an install that grants their capability (view_site_list) to the
 * anonymous everyone role, as the public demo does (Controller::setSignInRequired()).
 *
 * Users are built in memory, so no database is needed.
 */
final class SignInRequiredTest extends TestCase
{
    use SettingsSingletonSnapshot;
    use AjaxRequestTrait;

    /** Screens: a visitor not signed in is sent to the login form. */
    private const VIEWS = [
        \OWA\Module\Base\Controller\MyProfile::class,
        \OWA\Module\Base\Controller\MyAppPasswords::class,
    ];

    /** Writes: sent to the login form, and not resumed after it. */
    private const ACTIONS = [
        \OWA\Module\Base\Controller\MyProfileSave::class,
        \OWA\Module\Base\Controller\MyAppPasswordRevoke::class,
    ];

    /** Ajax endpoints: answered 401. class => action */
    private const AJAX = [
        \OWA\Module\Base\Controller\MyAppPasswordCreateAjax::class   => 'base.myAppPasswordCreateAjax',
        \OWA\Module\Base\Controller\NotificationsAjax::class         => 'base.notificationsAjax',
        \OWA\Module\Base\Controller\NotificationMarkReadAjax::class  => 'base.notificationMarkReadAjax',
        \OWA\Module\Base\Controller\NotificationDismissAjax::class   => 'base.notificationDismissAjax',
    ];

    /** @var array<string, mixed> what setUp() changed, to put back */
    private $saved = [];

    protected function setUp(): void
    {
        $this->snapshotSettings();
        $this->settings()->addCapabilityToRole('everyone', ['view_site_list', 'view_reports']);

        $this->saved = [
            'mode'        => \OWA\Core\CoreAPI::getSetting('base', 'request_type'),
            'server'      => $_SERVER,
            'user'        => \OWA\Core\CoreAPI::serviceSingleton()->getCurrentUser(),
            'auth_method' => \OWA\Core\Auth::get_instance()->getAuthMethod(),
        ];

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::UI);

        // A refusal on a screen builds its go= URL from the request.
        $_SERVER['HTTP_HOST']   = 'owa.example.com';
        $_SERVER['REQUEST_URI'] = '/index.php?do=base.myProfile';

        $this->signedInBy(null);
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->saved['mode']);
        $_SERVER = $this->saved['server'];
        \OWA\Core\CoreAPI::serviceSingleton()->current_user = $this->saved['user'];
        $this->signedInBy($this->saved['auth_method']);
        $this->restoreSettings();
    }

    /** The current user: signed in or not, with an account or none. */
    private function visitor(string $role, string $userId, bool $signedIn): \OWA\Module\Base\Classes\ServiceUser
    {
        $user = new \OWA\Module\Base\Classes\ServiceUser();
        $user->setRole($role);
        $user->setUserData('user_id', $userId);

        if ($signedIn) {
            $user->setAuthStatus(true);
        }

        \OWA\Core\CoreAPI::serviceSingleton()->current_user = $user;

        return $user;
    }

    private function anonymous(): void
    {
        $this->visitor('everyone', '', false);
    }

    /**
     * The capability and sign-in check doAction() makes first.
     *
     * @return array{0: bool, 1: array<string, mixed>} whether it passed, and the controller's data
     */
    private function gate(string $class, array $params = []): array
    {
        $controller = new $class($params);

        $passed = (bool) (new ReflectionMethod($controller, 'checkCapabilityAndAuthenticateUser'))
            ->invoke($controller, $controller->getRequiredCapability());

        return [$passed, (array) (new ReflectionProperty(\OWA\Core\Controller::class, 'data'))->getValue($controller)];
    }

    public function testTheEveryoneRoleHoldsTheCapabilityInTheseTests(): void
    {
        $this->assertTrue(\OWA\Core\CoreAPI::isEveryoneCapable('view_site_list'));
    }

    public function testAScreenSendsAVisitorNotSignedInToTheLoginForm(): void
    {
        foreach (self::VIEWS as $class) {
            $this->anonymous();

            [$passed, $data] = $this->gate($class);

            $this->assertFalse($passed, $class);
            $this->assertSame('base.loginForm', $data['do'] ?? null, $class);
            $this->assertSame('redirect', $data['view_method'] ?? null, $class);
            $this->assertNotSame('', (string) ($data['go'] ?? ''), $class . ': the screen is resumed after signing in');
        }
    }

    public function testAWriteSendsAVisitorNotSignedInToTheLoginFormWithoutResumingIt(): void
    {
        foreach (self::ACTIONS as $class) {
            $this->anonymous();

            [$passed, $data] = $this->gate($class);

            $this->assertFalse($passed, $class);
            $this->assertSame('base.loginForm', $data['do'] ?? null, $class);
            $this->assertSame('', (string) ($data['go'] ?? ''), $class);
        }
    }

    public function testAnAjaxEndpointAnswersAVisitorNotSignedIn401(): void
    {
        foreach (self::AJAX as $class => $action) {
            $this->anonymous();

            // With a nonce that verifies, so the refusal is the sign-in check's.
            $r = $this->ajax(new $class(['do' => $action, 'nonce' => self::nonceFor($action), 'notificationId' => '1']));

            $this->assertSame(401, $r['status'], $class);
            // Not a REST request: no WWW-Authenticate (Controller::setResponseStatus()).
            $this->assertSame([], \OWA\Core\Response::current()->headerValues('WWW-Authenticate'), $class);
            $this->assertNotNull($r['json']['error'] ?? null, $class);
            $this->assertNull($r['json']['data'] ?? null, $class);
        }
    }

    /** Signed in with no account behind it: still the everyone role. */
    public function testASignedInVisitorWithNoAccountIsRefused(): void
    {
        foreach (array_merge(self::VIEWS, self::ACTIONS) as $class) {
            $this->visitor('everyone', '', true);

            [$passed, $data] = $this->gate($class);

            $this->assertFalse($passed, $class);
            $this->assertSame('base.loginForm', $data['do'] ?? null, $class);
        }
    }

    public function testASignedInUserPasses(): void
    {
        foreach (array_merge(self::VIEWS, self::ACTIONS, array_keys(self::AJAX)) as $class) {
            $this->visitor('viewer', 'owatest-viewer', true);

            [$passed] = $this->gate($class);

            $this->assertTrue($passed, $class);
        }
    }

    /** A screen that does not require signing in still opens for the everyone role. */
    public function testOtherScreensTheEveryoneRoleMayOpenStayOpen(): void
    {
        $this->anonymous();

        [$passed] = $this->gate(\OWA\Module\Base\Controller\ReportingHome::class);

        $this->assertTrue($passed);
    }

    // ------------------------------------------------------------ navigation

    private function rail(): array
    {
        $nav = [
            'Dashboard' => [
                'ref' => ['do' => 'base.report', 'reportId' => 'dashboard'],
                'anchortext' => 'Dashboard', 'priviledge' => 'view_reports',
            ],
        ];

        return array_column(\OWA\Core\CoreAPI::supportClassFactory('base', 'template')
            ->navRail($nav, '', ['do' => 'base.report', 'reportId' => 'dashboard']), 'id');
    }

    public function testTheRailHasNoSettingsForAVisitorNotSignedIn(): void
    {
        $this->anonymous();

        $this->assertSame(['Dashboard'], $this->rail());
    }

    public function testTheRailHasSettingsForASignedInUser(): void
    {
        $this->visitor('viewer', 'owatest-viewer', true);

        $this->assertSame(['Dashboard', 'settings'], $this->rail());
    }

    private function header(): string
    {
        $t = new \OWA\Core\Template();
        $t->set_template('header.php');

        return (string) $t->fetch();
    }

    public function testTheHeaderHasNoProfileLinkForAVisitorNotSignedIn(): void
    {
        $this->anonymous();

        $html = $this->header();

        $this->assertStringContainsString('owa_userMenuSignIn', $html, 'precondition: the header is drawn');
        $this->assertStringNotContainsString('base.myProfile', $html);
    }

    public function testTheHeaderHasAProfileLinkForASignedInUser(): void
    {
        $this->visitor('viewer', 'owatest-viewer', true);

        $this->assertStringContainsString('base.myProfile', $this->header());
    }
}
