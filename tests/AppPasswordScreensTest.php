<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/AjaxRequestTrait.php';
require_once __DIR__ . '/fixtures/mail_to_nowhere.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * The application password screens: the signed-in user's own under My
 * Preferences, and the revoke-only list on an admin's user screen.
 *
 * Drives each controller's action() as the signed-in user. The nonce and
 * capability checks happen in doAction(), so those are asserted on the
 * controllers' declarations.
 */
final class AppPasswordScreensTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    /** @var string[] users whose passwords to delete */
    private $users = [];

    /** @var array<string, mixed> the mail settings, while making a password e-mails nowhere */
    private array $mail = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = owa_test_mail_to_nowhere();
    }

    protected function tearDown(): void
    {
        owa_test_mail_restore($this->mail);

        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
            \OWA\Core\CoreAPI::dbSingleton()->query(sprintf("DELETE FROM %s WHERE source = 'app_password' AND user_id = ?",
                \OWA\Core\CoreAPI::entityFactory('base.notification')->getTableName()), [$user_id]);
        }

        $this->signedInBy(null);

        parent::tearDown();
    }

    private function signIn(string $role = 'viewer'): array
    {
        $user = $this->authenticateAs($role);
        $this->users[] = $user['user_id'];

        return $user;
    }

    private function other(): array
    {
        $user = $this->makeUser('analyst', 'other');
        $this->users[] = $user['user_id'];

        return $user;
    }

    private function data($controller): array
    {
        $property = new \ReflectionProperty(\OWA\Core\Controller::class, 'data');

        return (array) $property->getValue($controller);
    }

    private function run_(string $class, array $params = []): array
    {
        $controller = new $class($params);
        $controller->action();

        return $this->data($controller);
    }

    private function render(string $template, array $vars): string
    {
        $t = new \OWA\Core\Template('base');

        foreach ($vars as $k => $v) {
            $t->set($k, $v);
        }

        $this->assertTrue($t->set_template($template));

        return $t->fetch();
    }

    public function testTheListShowsOnlyTheSignedInUsersPasswords(): void
    {
        $me    = $this->signIn();
        $other = $this->other();

        AppPasswords::create($me['user_id'], 'Mine');
        AppPasswords::create($other['user_id'], 'Theirs');

        $data = $this->run_(\OWA\Module\Base\Controller\MyAppPasswords::class);

        $this->assertSame(['Mine'], array_column($data['app_passwords'], 'name'));
        $this->assertSame('base.myAppPasswords', $data['subview']);
        $this->assertArrayNotHasKey('secret_hash', $data['app_passwords'][0]);
    }

    /** The Add dialog's request, from a signed-in browser session. */
    private function create(array $params, bool $nonce = true): array
    {
        $this->signedInBy('cookies');

        // The signed-in fixture's own password (RestControllerTestCase::makeUser()).
        $params += ['do' => 'base.myAppPasswordCreateAjax', 'password' => 'pw' . $this->tok];

        if ($nonce) {
            $params['nonce'] = self::nonceFor('base.myAppPasswordCreateAjax');
        }

        return $this->ajax(new \OWA\Module\Base\Controller\MyAppPasswordCreateAjax($params));
    }

    /** The answer carries the token; the hash never leaves the server. */
    public function testCreatingAnswersWithTheToken(): void
    {
        $me = $this->signIn();

        $r = $this->create(['name' => 'Export script']);
        $made = $r['json']['data'];

        $this->assertSame(201, $r['status']);
        $this->assertNull($r['json']['error']);
        $this->assertTrue(AppPasswords::looksLikeToken($made['token']));
        $this->assertSame('Export script', $made['name']);
        $this->assertSame(['token', 'lookup_id', 'name', 'created_at', 'created_display'], array_keys($made));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $made['created_display']);
        $this->assertSame(substr($made['token'], 0, 12), $made['lookup_id']);
        $this->assertArrayNotHasKey('secret_hash', $made);

        $row = AppPasswords::verify($made['token']);
        $this->assertSame($me['user_id'], $row['user_id']);
    }

    /**
     * A browser session only: a leaked application password or overlay token cannot
     * mint a successor that outlives revoking it. The rule is Ajax's; this
     * checks the endpoint inherits it.
     */
    public function testOnlyABrowserSessionCanCreate(): void
    {
        $me = $this->signIn();

        foreach (['app_password', 'overlay_token'] as $method) {

            $this->signedInBy($method);
            $c = new \OWA\Module\Base\Controller\MyAppPasswordCreateAjax([
                'do' => 'base.myAppPasswordCreateAjax', 'name' => 'Successor',
                'nonce' => self::nonceFor('base.myAppPasswordCreateAjax')]);

            $this->assertSame(401, $this->ajax($c)['status'], $method);
        }

        $this->assertSame([], AppPasswords::forUser($me['user_id']));
    }

    /** The password is asked again: a session alone, borrowed or left open, makes nothing. */
    public function testCreatingAsksForThePassword(): void
    {
        $me = $this->signIn();

        foreach (['' => 'none', 'not-the-password' => 'a wrong one'] as $typed => $what) {

            $r = $this->create(['name' => 'Export script', 'password' => $typed]);

            $this->assertSame(403, $r['status'], $what);
            $this->assertSame('That is not your password.', $r['json']['error'], $what);
        }

        $this->assertSame([], AppPasswords::forUser($me['user_id']));
    }

    public function testWithoutTheNonceNothingIsCreated(): void
    {
        $me = $this->signIn();

        $r = $this->create(['name' => 'Export script'], false);

        $this->assertSame(403, $r['status']);
        $this->assertSame([], AppPasswords::forUser($me['user_id']));
    }

    public function testANameIsRequired(): void
    {
        $me = $this->signIn();

        $r = $this->create(['name' => '   ']);

        $this->assertSame(422, $r['status']);
        $this->assertSame('Give the application password a name.', $r['json']['error']);
        $this->assertSame([], AppPasswords::forUser($me['user_id']));
    }

    /** A password acts with its user's role: scope is not a parameter, so one sent is refused. */
    public function testScopeIsNotAParameter(): void
    {
        $me = $this->signIn();

        $r = $this->create(['name' => 'Export script', 'scope' => 'read']);

        $this->assertSame(400, $r['status']);
        $this->assertStringContainsString('scope is not a parameter of this route', $r['json']['error']);
        $this->assertSame([], AppPasswords::forUser($me['user_id']));
    }

    /** Not a REST route: an application password cannot reach it at all. */
    public function testItIsNotARestRoute(): void
    {
        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->getAllRestApiRoutes() as $versions) {
            foreach ((array) $versions as $names) {
                foreach ((array) $names as $methods) {
                    foreach ((array) $methods as $meta) {
                        $this->assertStringNotContainsString('AppPasswordCreate', (string) ($meta['class_name'] ?? ''));
                    }
                }
            }
        }
    }

    public function testRevokingYourOwn(): void
    {
        $me   = $this->signIn();
        $made = AppPasswords::create($me['user_id'], 'Old');

        $data = $this->run_(\OWA\Module\Base\Controller\MyAppPasswordRevoke::class,
            ['lookup_id' => $made['lookup_id']]);

        $this->assertSame(3213, $data['status_code']);
        $this->assertSame('base.myAppPasswords', $data['do']);
        $this->assertNull(AppPasswords::verify($made['token']));
    }

    /** The user comes from the session; naming someone else's id does nothing. */
    public function testYouCannotRevokeSomeoneElsesFromYourScreen(): void
    {
        $this->signIn();
        $other  = $this->other();
        $theirs = AppPasswords::create($other['user_id'], 'Theirs');

        $data = $this->run_(\OWA\Module\Base\Controller\MyAppPasswordRevoke::class,
            ['lookup_id' => $theirs['lookup_id'], 'user_id' => $other['user_id']]);

        $this->assertSame(3214, $data['error_code']);
        $this->assertNotNull(AppPasswords::verify($theirs['token']));
    }

    public function testAnAdminRevokesAnotherUsersPassword(): void
    {
        $this->signIn('admin');
        $other  = $this->other();
        $theirs = AppPasswords::create($other['user_id'], 'Theirs');

        $data = $this->run_(\OWA\Module\Base\Controller\UserAppPasswordRevoke::class,
            ['lookup_id' => $theirs['lookup_id'], 'user_id' => $other['user_id']]);

        $this->assertSame(3213, $data['status_code']);
        $this->assertSame('base.usersProfile', $data['do']);
        $this->assertSame($other['user_id'], $data['user_id'], 'Back to that user\'s screen.');
        $this->assertNull(AppPasswords::verify($theirs['token']));
    }

    public function testAnAdminRevokeMustNameTheOwner(): void
    {
        $this->signIn('admin');
        $other  = $this->other();
        $theirs = AppPasswords::create($other['user_id'], 'Theirs');
        $third  = $this->makeUser('viewer', 'third');

        $data = $this->run_(\OWA\Module\Base\Controller\UserAppPasswordRevoke::class,
            ['lookup_id' => $theirs['lookup_id'], 'user_id' => $third['user_id']]);

        $this->assertSame(3214, $data['error_code']);
        $this->assertNotNull(AppPasswords::verify($theirs['token']));
    }

    /** @dataProvider controllers */
    public function testEachControllerIsGatedAndNonced(string $class, string $capability, bool $nonce): void
    {
        $controller = new $class([]);

        $this->assertSame($capability, $controller->getRequiredCapability());
        $this->assertSame($nonce, (bool) $controller->is_nonce_required);
    }

    public static function controllers(): array
    {
        return [
            'the list'     => [\OWA\Module\Base\Controller\MyAppPasswords::class, 'view_site_list', false],
            'create'       => [\OWA\Module\Base\Controller\MyAppPasswordCreateAjax::class, 'view_site_list', true],
            'revoke own'   => [\OWA\Module\Base\Controller\MyAppPasswordRevoke::class, 'view_site_list', true],
            'admin revoke' => [\OWA\Module\Base\Controller\UserAppPasswordRevoke::class, 'edit_users', true],
        ];
    }

    public function testEveryActionIsRegistered(): void
    {
        $actions = (array) \OWA\Core\CoreAPI::serviceSingleton()->getMap('actions');

        foreach (['base.myAppPasswords', 'base.myAppPasswordCreateAjax',
                       'base.myAppPasswordRevoke', 'base.userAppPasswordRevoke'] as $action) {

            $this->assertArrayHasKey($action, $actions);
            $this->assertTrue(class_exists($actions[$action]['class_name']), $action);
        }
    }

    public function testTheScreenIsInMyPreferences(): void
    {
        $controller = new \OWA\Module\Base\Controller\MyAppPasswords([]);

        $method = new \ReflectionMethod(\OWA\Core\Controller::class, 'getHierarchyNav');

        $nav = (array) $method->invoke($controller, '');

        $this->assertContains('base.myAppPasswords', array_column($nav['My Preferences'], 'do'));
    }

    /** @dataProvider templates */
    public function testEveryFormIsNonced(string $template): void
    {
        $markup = file_get_contents(__DIR__ . '/../modules/Base/templates/' . $template);

        $this->assertSame(
            substr_count($markup, '<form method="post"'),
            substr_count($markup, 'createNonceFormField('));
    }

    public static function templates(): array
    {
        return ['my screen' => ['my_app_passwords.php']];
    }

    /**
     * The screen posts nothing to itself. Add opens the dialog, whose form is
     * sent to base.myAppPasswordCreateAjax with its nonce; a new row is cloned
     * from the template, so it gets the same revoke form as a drawn one.
     */
    public function testTheScreenAddsThroughTheDialog(): void
    {
        $vars = [
            'app_passwords' => [['lookup_id' => 'abcdefghijkl', 'name' => 'Export script',
                'created_at' => time(), 'last_used_at' => null, 'last_used_ip' => null]],
            'enabled'       => true,
            'require_https' => true,
            'api_url'       => 'https://owa.example.com/api/index.php',
            'siteId'        => '',
        ];

        $html = $this->render('my_app_passwords.php', $vars);

        // The dialog's form is sent with fetch(); nothing is posted to the screen itself.
        $this->assertMatchesRegularExpression(
            '#<form method="post" class="owa_appPasswordForm" novalidate\s+action="[^"]*do=base\.myAppPasswordCreateAjax"#',
            html_entity_decode($html));
        $dialog = substr($html, strpos($html, 'id="owa_appPasswordDialog"'));
        $this->assertStringContainsString('name="nonce"', $dialog);
        $this->assertStringContainsString('<button type="button" class="owa-button owa_appPasswordAdd">', $html);
        $this->assertStringContainsString('id="owa_appPasswordDialog"', $html);
        $this->assertStringContainsString('class="owa_appPasswordToken"', $html);

        // No access to choose or show: a password has its user's role.
        $this->assertStringContainsString('It has your role&#039;s access. Revoke one', $html);
        $this->assertStringNotContainsString('name="scope"', $html);
        $this->assertStringNotContainsString('data-field="scope"', $html);
        $this->assertStringNotContainsString('Access', $html);

        // The example request is a 2.0 route.
        $this->assertStringContainsString('https://owa.example.com/api/index.php?rest_params=base/v2/profiles', $html);

        $this->assertStringContainsString('name="lookup_id" data-field="lookup_id" value="abcdefghijkl"', $html);
        $this->assertStringContainsString('Never', $html);

        $template = substr($html, strpos($html, '<template id="owa_appPasswordRowTemplate">'));
        $template = substr($template, 0, strpos($template, '</template>'));
        $this->assertStringContainsString('base.myAppPasswordRevoke', $template);
        $this->assertStringContainsString('name="nonce"', $template);
        $this->assertStringContainsString('data-field="name"', $template);

        $this->assertMatchesRegularExpression('/<p class="owa_appPasswordsNone" hidden>/', $html);

        $vars['app_passwords'] = [];
        $empty = $this->render('my_app_passwords.php', $vars);
        $this->assertMatchesRegularExpression('/<table class="management owa_appPasswords" hidden>/', $empty);
        $this->assertMatchesRegularExpression('/<p class="owa_appPasswordsNone">/', $empty);
    }

    public function testTheScreenSaysWhenTheyAreTurnedOff(): void
    {
        $html = $this->render('my_app_passwords.php', [
            'app_passwords' => [], 'enabled' => false,
            'require_https' => false, 'api_url' => '', 'siteId' => '',
        ]);

        $this->assertStringContainsString('turned off on this', $html);
    }

    /** The admin sees names and last use, with a revoke button, and no secret. */
    public function testTheUserScreenListsAnotherUsersPasswords(): void
    {
        $other = $this->other();
        AppPasswords::create($other['user_id'], 'Their script');

        $profile = \OWA\Core\CoreAPI::entityFactory('base.user');
        $profile->load($other['id'], 'id');

        $view = new \OWA\Module\Base\View\UsersProfile();
        $view->body = new \OWA\Core\Template('base');
        $view->t    = new \OWA\Core\Template('base');
        $view->data = ['profile' => $profile->_getProperties(), 'edit' => true];
        $view->render([]);

        $html = $view->body->fetch();

        $this->assertStringContainsString('Their script', $html);
        $this->assertStringContainsString('base.userAppPasswordRevoke', $html);
        $this->assertStringNotContainsString('Access', $html, 'a password has no access of its own to show');
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $html, 'A hash is on the page.');
    }

    /** user_id is the username: a password left behind would sign in its next holder. */
    public function testDeletingAUserDeletesTheirPasswords(): void
    {
        $other = $this->other();
        $made  = AppPasswords::create($other['user_id'], 'Theirs');

        \OWA\Core\CoreAPI::supportClassFactory('base', 'userManager')->deleteUser($other['user_id']);

        $this->assertSame([], AppPasswords::forUser($other['user_id']));
        $this->assertNull(AppPasswords::verify($made['token']));
    }

    public function testTheSettingsAreOnTheMainConfigurationPage(): void
    {
        $sets = array_column(
            \OWA\Module\Base\Classes\SettingsForm::pageFieldSets('base.optionsGeneral'), null, 'id');

        $this->assertSame(['app_passwords_enabled', 'app_passwords_require_https'],
            $sets['base.restApi']['settings'] ?? null);
    }
}
