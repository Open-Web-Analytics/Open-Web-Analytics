<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PropertyFixtures.php';

/**
 * Tests for the siteUsers REST controller (Base\Controller\SiteAddAllowedUserRest).
 *
 * These lock the behavior of the security hardening for the endpoint
 * POST /owa/api/base/v1/siteUsers:
 *
 *   1. An unauthenticated request is rejected (401) and never reaches
 *      action() -- the edit_sites capability gate fires.
 *   2. A legitimate authenticated admin request succeeds: the controller is
 *      an AdminController, not a CLI-only one that exits for web/REST.
 *   3. The password, temp_passkey and session_epoch are NOT disclosed in the
 *      response body.
 *   4. A bogus siteId is refused access, a bogus user_id is refused by its
 *      declared parameter (400), and neither EVER writes a site_user
 *      relation row (the DoS / bad-foreign-key vector).
 *   5. A repeated grant writes no second row, and an archived Profile takes
 *      none (422).
 *
 * The controller is driven at the controller layer (doAction) rather than
 * over HTTP so the authenticated success path can be exercised without a
 * credential. Authentication is simulated as a successful sign-in leaves it:
 * loadNewUserByObject() + setAuthStatus(true) on the service current user.
 *
 * Cleanup: every fixture row (user, site, site_user) is removed in tearDown
 * regardless of assertion outcome, so residue is bounded even on failure.
 */
final class SiteAddAllowedUserRestControllerTest extends TestCase
{
    /** @var string unique suffix so parallel/repeat runs never collide */
    private $tok;

    /** @var array{id:?int,user_id:string}|null created admin fixture */
    private $admin = null;

    /** @var array{id:?int,user_id:string}|null created target user fixture */
    private $targetUser = null;

    /** @var array{id:?int,site_id:string}|null created site fixture */
    private $site = null;

    public static function setUpBeforeClass(): void
    {
        if (!defined('OWA_TEST_REST_BOOTSTRAPPED')) {
            define('OWA_TEST_REST_BOOTSTRAPPED', true);

            $owa_root = dirname(__DIR__) . '/';

            // Non-robotic UA + a REMOTE_ADDR so the framework treats this as a
            // normal request context.
            $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT']
                ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
                 . '(KHTML, like Gecko) Chrome/120.0 Safari/537.36';
            $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '203.0.113.10';

            require_once($owa_root . 'owa.php');

            // Boot in the REST role, matching api/index.php's entry point.
            $GLOBALS['owa_test_rest_instance'] = new owa([
                'request_type' => 'rest',
            ]);
        }

        self::$priorType = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');
    }

    /** @var mixed the request type before this class set it to rest */
    private static $priorType = null;

    public static function tearDownAfterClass(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', self::$priorType ?? \OWA\Core\RequestType::UI);
    }

    protected function setUp(): void
    {
        if (!$this->dbAvailable()) {
            $this->markTestSkipped('OWA database not reachable; skipping REST controller test.');
        }

        // uniqid() is fine in PHP tests (the no-random rule applies to workflow scripts).
        $this->tok = substr(md5(uniqid('owatest', true)), 0, 12);
    }

    protected function tearDown(): void
    {
        // Remove the site_user relation first (keyed by the numeric site id).
        if ($this->site && !empty($this->site['id'])) {
            $this->safeDelete('base.site_user', $this->site['id'], 'site_id');
        }
        if ($this->site && !empty($this->site['id'])) {
            $this->safeDelete('base.site', $this->site['id'], 'id');
        }
        // The Property AFTER its Profile: a Property with a Profile still
        // pointing at it is a worse thing to leave than either alone.
        if ($this->site && !empty($this->site['property_id'])) {
            owa_test_remove_property($this->site['property_id']);
        }
        if ($this->targetUser && !empty($this->targetUser['id'])) {
            $this->safeDelete('base.user', $this->targetUser['id'], 'id');
        }
        if ($this->admin && !empty($this->admin['id'])) {
            $this->safeDelete('base.user', $this->admin['id'], 'id');
        }

        // Reset the authenticated current user so it can't leak across tests.
        $this->resetCurrentUser();

        $this->admin = $this->targetUser = $this->site = null;
    }

    // ---------------------------------------------------------------------
    // Tests
    // ---------------------------------------------------------------------

    /**
     * Finding #1 / #2: an unauthenticated request is rejected and action()
     * never runs (no relation written, no data disclosed).
     */
    public function testUnauthenticatedRequestIsRejected(): void
    {
        $this->createSiteFixture();
        $this->createTargetUserFixture();
        $this->resetCurrentUser(); // ensure anonymous

        $ctrl = $this->makeController([
            'siteId'  => $this->site['site_id'],
            'user_id' => $this->targetUser['user_id'],
        ]);
        $data = $ctrl->doAction();

        // notAuthenticatedAction() routes to the restApi view with a 401 error.
        $this->assertArrayNotHasKey('response', $data,
            'Unauthenticated request must not produce a success response.');
        $this->assertSame('base.restApi', $data['view'] ?? null,
            'Unauthenticated REST request should route to the restApi error view.');

        $this->assertRelationRowCount(0,
            'No site_user relation may be written for an unauthenticated request.');
    }

    /**
     * A legitimate authenticated admin request succeeds -- a CLI-only parent
     * would exit before reaching here -- and password / temp_passkey /
     * session_epoch are absent from the response body.
     */
    public function testAuthenticatedAdminRequestSucceedsAndHidesSecrets(): void
    {
        $this->createSiteFixture();
        $this->createTargetUserFixture();
        $this->authenticateAsAdmin();

        $ctrl = $this->makeController([
            'siteId'  => $this->site['site_id'],
            'user_id' => $this->targetUser['user_id'],
        ]);
        $data = $ctrl->doAction();

        $this->assertArrayHasKey('response', $data,
            'Authenticated admin request should produce a response (proves the '
            . 'controller is reachable under owa_adminController).');

        $allowedUser = $data['response']['allowed_user'] ?? [];
        $this->assertNotEmpty($allowedUser, 'Response should include the allowed_user record.');

        foreach (['password', 'temp_passkey', 'session_epoch'] as $secret) {
            $this->assertArrayNotHasKey($secret, $allowedUser,
                "Response must not disclose the user's {$secret}.");
        }

        // The relation was actually created.
        $this->assertRelationRowCount(1,
            'A site_user relation should be written for a valid authenticated request.');
    }

    /**
     * Finding #4: a bogus siteId (site does not exist) names no Profile, so
     * the access check refuses it (PropertyScopedAccess), administrator or
     * not, before validation runs, and NO site_user relation row is written.
     */
    public function testBogusSiteIdIsRejectedAndWritesNoRelation(): void
    {
        $this->createSiteFixture();       // real site (for relation-count scoping)
        $this->createTargetUserFixture(); // real user
        $this->authenticateAsAdmin();

        $status = http_response_code() ?: 200;

        $ctrl = $this->makeController([
            'siteId'  => 'this-site-id-does-not-exist-' . $this->tok,
            'user_id' => $this->targetUser['user_id'],
        ]);

        try {
            $data = $ctrl->doAction();
            $code = http_response_code();
        } finally {
            http_response_code($status);
        }

        $this->assertSame(403, $code, 'A siteId that names no Profile is refused access.');
        $this->assertSame('base.restApi', $data['view'] ?? null);
        $this->assertArrayNotHasKey('validation_errors', $data,
            'The refusal comes before validation.');
        $this->assertArrayNotHasKey('response', $data,
            'A rejected request should not emit a success response payload.');

        // No relation for the (real) site, and none anywhere for the target user.
        $this->assertRelationRowCount(0,
            'A bogus siteId must not write any site_user relation.');
        $this->assertUserRelationRowCount(0,
            'A bogus siteId must not write a relation for the target user.');
    }

    /**
     * Validation checks only that the user exists: whether the siteId names a
     * Profile is PropertyScopedAccess's question, answered 403 before
     * validation runs (above).
     */
    public function testValidationChecksTheUserAndNotTheSite(): void
    {
        $ctrl = $this->makeController(['siteId' => 'any-site', 'user_id' => 'any-user']);
        $ctrl->validate();

        $v = (new \ReflectionProperty(\OWA\Core\Controller::class, 'v'))->getValue($ctrl);
        $rules = [];

        foreach ((array) $v->validations as $validation) {
            $rules[] = $validation['name'] . ':' . (new \ReflectionClass($validation['obj']))->getShortName();
        }

        $this->assertNotContains('siteId:EntityExists', $rules);
        $this->assertContains('user_id:EntityExists', $rules);
        $this->assertContains('siteId:Required', $rules);
    }

    /**
     * Finding #4: a bogus user_id is likewise rejected and writes nothing.
     */
    public function testBogusUserIdIsRejectedAndWritesNoRelation(): void
    {
        $this->createSiteFixture();
        $this->authenticateAsAdmin();

        $ctrl = $this->makeController([
            'siteId'  => $this->site['site_id'],
            'user_id' => 'no-such-user-' . $this->tok,
        ]);
        $status = http_response_code() ?: 200;

        try {
            $data = $ctrl->doAction();
            $code = http_response_code();
        } finally {
            http_response_code($status);
        }

        $this->assertSame(400, $code, 'user_id is declared as an existing user.');
        $this->assertArrayHasKey('user_id', $data['validation_errors'] ?? [],
            'A non-existent user_id is refused, naming user_id.');
        $this->assertArrayNotHasKey('response', $data);
        $this->assertRelationRowCount(0,
            'A bogus user_id must not write any site_user relation.');
    }

    /** A repeated grant writes no second row: 201 the first time, 200 after. */
    public function testARepeatedGrantLeavesOneRow(): void
    {
        $this->createSiteFixture();
        $this->createTargetUserFixture();
        $this->authenticateAsAdmin();

        $status = http_response_code() ?: 200;
        $codes  = [];

        try {
            foreach ([1, 2] as $attempt) {
                $data    = $this->makeController([
                    'siteId'  => $this->site['site_id'],
                    'user_id' => $this->targetUser['user_id'],
                ])->doAction();
                $codes[] = http_response_code();

                $this->assertArrayHasKey('response', $data, "attempt $attempt");
            }
        } finally {
            http_response_code($status);
        }

        $this->assertSame([201, 200], $codes);
        $this->assertRelationRowCount(1, 'A repeated grant must not write a second row.');
    }

    /** An archived Profile gives no access, so it takes no grant: 422. */
    public function testAnArchivedProfileIsRefused(): void
    {
        $this->createSiteFixture();
        $this->createTargetUserFixture();
        $this->authenticateAsAdmin();

        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('UPDATE %s SET archived_date = ? WHERE id = ?',
            \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName()), [time(), $this->site['id']]);
        \OWA\Core\CoreAPI::cacheSingleton()->flush();

        $status = http_response_code() ?: 200;

        try {
            $data = $this->makeController([
                'siteId'  => $this->site['site_id'],
                'user_id' => $this->targetUser['user_id'],
            ])->doAction();
            $code = http_response_code();
        } finally {
            http_response_code($status);
        }

        $this->assertSame(422, $code);
        $this->assertStringContainsString('is archived', (string) ($data['validation_errors']['siteId'] ?? ''));
        $this->assertRelationRowCount(0, 'An archived Profile must not be granted.');
    }

    // ---------------------------------------------------------------------
    // Fixtures & helpers
    // ---------------------------------------------------------------------

    private function makeController($params)
    {
        return new \OWA\Module\Base\Controller\SiteAddAllowedUserRest($params);
    }

    private function createSiteFixture(): void
    {
        $domain = 'https://owatest-' . $this->tok . '.example.com';
        $sm = \OWA\Core\CoreAPI::supportClassFactory('base', 'siteManager');
        $site = $sm->createNewSite($domain, 'OWA Test Site ' . $this->tok);
        $this->assertNotEmpty($site, 'Failed to create site fixture.');

        $this->site = [
            'id'          => $site->get('id'),
            'site_id'     => $site->get('site_id'),
            // The Property this site was given. Creating a site MINTS one -- a
            // site is an Observation Profile now, and a Profile has to hang off
            // something -- so a teardown that removes only the site leaves it
            // behind, once per test.
            'property_id' => $site->get('property_id'),
        ];
    }

    private function createTargetUserFixture(): void
    {
        $this->targetUser = $this->createUser('viewer');
    }

    private function authenticateAsAdmin(): void
    {
        $this->admin = $this->createUser('admin');

        $adminEntity = \OWA\Core\CoreAPI::entityFactory('base.user');
        $adminEntity->load($this->admin['id'], 'id');

        // As a successful sign-in leaves the current user.
        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->loadNewUserByObject($adminEntity);
        $cu->setAuthStatus(true);
    }

    /** @return array{id:?int,user_id:string} */
    private function createUser(string $role): array
    {
        $user_id = $role . '-' . $this->tok . '@owatest.example.com';
        $u = \OWA\Core\CoreAPI::entityFactory('base.user');
        $u->createNewUser($user_id, $role, 'x' . $this->tok, $user_id, 'OWA Test ' . $role);
        // Reload to get the assigned primary key.
        $u->load($user_id, 'user_id');
        $this->assertNotEmpty($u->get('id'), "Failed to create {$role} user fixture.");

        return ['id' => $u->get('id'), 'user_id' => $user_id];
    }

    private function resetCurrentUser(): void
    {
        $anon = \OWA\Core\CoreAPI::entityFactory('base.user');
        $anon->set('user_id', '');
        $anon->set('role', 'everyone');
        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->loadNewUserByObject($anon);
        // Leave auth status false (anonymous).
        if (method_exists($cu, 'setAuthStatus')) {
            // no explicit "false" setter; a fresh anon object is unauthenticated,
            // but force the flag off via reflection if the singleton retained it.
            $ref = new \ReflectionObject($cu);
            if ($ref->hasProperty('is_authenticated')) {
                $p = $ref->getProperty('is_authenticated');
                $p->setValue($cu, false);
            }
        }
    }

    private function assertRelationRowCount(int $expected, string $msg): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom('owa_site_user');
        $db->selectColumn('*');
        $db->where('site_id', $this->site['id']);
        $rows = $db->getAllRows();
        $count = is_array($rows) ? count($rows) : 0;
        $this->assertSame($expected, $count, $msg);
    }

    private function assertUserRelationRowCount(int $expected, string $msg): void
    {
        if (empty($this->targetUser['id'])) {
            return;
        }
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom('owa_site_user');
        $db->selectColumn('*');
        $db->where('user_id', $this->targetUser['id']);
        $rows = $db->getAllRows();
        $count = is_array($rows) ? count($rows) : 0;
        $this->assertSame($expected, $count, $msg);
    }

    private function safeDelete(string $entity, $value, string $col): void
    {
        try {
            $e = \OWA\Core\CoreAPI::entityFactory($entity);
            $e->delete($value, $col);
        } catch (\Throwable $ex) {
            // best-effort cleanup
        }
    }

    private function dbAvailable(): bool
    {
        try {
            $db = \OWA\Core\CoreAPI::dbSingleton();
            $row = $db->get_row('SELECT 1 AS ok');
            return is_array($row) && isset($row['ok']) && $row['ok'] == 1;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
