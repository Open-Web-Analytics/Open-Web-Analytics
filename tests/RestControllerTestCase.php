<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PropertyFixtures.php';

/**
 * Shared base for the documented REST API endpoint tests
 * (routes registered in modules/base/module.php:563-569).
 *
 * Unlike the tracker ingestion tests (IngestionTestCase), these drive the
 * REST request path: a controller's doAction() followed by rendering its
 * REST view to the final JSON body. Rendering through the view matters --
 * several endpoints sanitize secrets in the *view*, not the controller
 * (e.g. owa_usersRestView drops password/temp_passkey), so a controller-only
 * assertion would miss a view-level disclosure.
 *
 * Authentication is simulated as a successful sign-in leaves it
 * (loadNewUserByObject + setAuthStatus(true)). No HTTP is involved.
 *
 * Cleanup: every fixture row (users, sites, site_user relations) is removed
 * in tearDown regardless of assertion outcome. Tests skip cleanly when the
 * OWA database is unreachable.
 */
abstract class RestControllerTestCase extends TestCase
{
    /** @var string unique per-test suffix so repeat/parallel runs never collide */
    protected $tok;

    /** @var mixed the request_type before this class set it to rest */
    private static $priorRequestType = null;

    /** @var array<int, array{entity:string, value:mixed, col:string}> rows to delete */
    private $cleanup = [];

    public static function setUpBeforeClass(): void
    {
        // Read before the bootstrap below, which itself boots OWA as a REST request.
        self::$priorRequestType = class_exists(\OWA\Core\CoreAPI::class, false)
            ? \OWA\Core\CoreAPI::getSetting('base', 'request_type')
            : null;

        if (!defined('OWA_TEST_REST_BOOTSTRAPPED')) {
            define('OWA_TEST_REST_BOOTSTRAPPED', true);

            $owa_root = dirname(__DIR__) . '/';

            $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT']
                ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
                 . '(KHTML, like Gecko) Chrome/120.0 Safari/537.36';
            $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '203.0.113.10';

            require_once($owa_root . 'owa.php');

            $GLOBALS['owa_test_rest_instance'] = new owa([
                'request_type' => 'rest',
            ]);
        }

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');

        // The new-account email observer fires when POST /users creates a
        // user. Its mail goes to a closed local SMTP port, never an MTA, and
        // fails there; the From is a valid, non-deliverable address.
        require_once __DIR__ . '/fixtures/mail_to_nowhere.php';
        owa_test_mail_to_nowhere();
    }

    /** Put back for the test classes that run after this one: the request type, and no sign-in method. */
    public static function tearDownAfterClass(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', self::$priorRequestType ?? \OWA\Core\RequestType::UI);

        // Its tests sign in with application passwords. The method stays on
        // the Auth singleton, and a screen that does not accept it answers
        // with the login form (Controller::checkCapabilityAndAuthenticateUser()).
        \OWA\Core\Auth::forgetInstance();
    }

    protected function setUp(): void
    {
        if (!$this->dbAvailable()) {
            $this->markTestSkipped('OWA database not reachable; skipping REST endpoint test.');
        }
        $this->tok = substr(md5(uniqid('owarest', true)), 0, 12);
        // Start every test anonymous.
        $this->resetCurrentUser();
    }

    protected function tearDown(): void
    {
        // Delete in LIFO order so relations go before the rows they reference.
        foreach (array_reverse($this->cleanup) as $row) {
            try {
                // A Property goes with its Profiles and its cube.
                if ($row['entity'] === 'base.property' && $row['col'] === 'id') {
                    owa_test_remove_property($row['value']);
                    continue;
                }

                \OWA\Core\CoreAPI::entityFactory($row['entity'])->delete($row['value'], $row['col']);
            } catch (\Throwable $ex) {
                // best-effort
            }
        }
        $this->cleanup = [];
        $this->resetCurrentUser();
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * Create a user with the given role. Returns [id, user_id].
     *
     * @return array{id:mixed, user_id:string}
     */
    protected function makeUser(string $role, string $label = 'u'): array
    {
        $user_id = $role . '-' . $label . '-' . $this->tok . '@owatest.example.com';
        $u = \OWA\Core\CoreAPI::entityFactory('base.user');
        $u->createNewUser($user_id, $role, 'pw' . $this->tok, $user_id, 'OWA Test ' . $role);
        $u->load($user_id, 'user_id');
        $this->assertNotEmpty($u->get('id'), "Failed to create {$role} user fixture.");

        $this->trackForCleanup('base.user', $u->get('id'), 'id');

        return [
            'id'      => $u->get('id'),
            'user_id' => $user_id,
        ];
    }

    /**
     * Create a site. Returns [id, site_id, domain].
     *
     * @return array{id:mixed, site_id:string, domain:string}
     */
    protected function makeSite(string $label = 's'): array
    {
        $domain = 'https://owatest-' . $label . '-' . $this->tok . '.example.com';
        $sm = \OWA\Core\CoreAPI::supportClassFactory('base', 'siteManager');
        $site = $sm->createNewSite($domain, 'OWA Test Site ' . $label . ' ' . $this->tok);
        $this->assertNotEmpty($site, 'Failed to create site fixture.');

        $this->trackForCleanup('base.site', $site->get('id'), 'id');

        /*
         * AND THE PROPERTY IT MINTED.
         *
         * Creating a site creates the Property above it -- a site is an
         * Observation Profile now, and a Profile has to hang off something.
         * This helper is the one every REST test builds its fixture site
         * through, so a Property left here is one per test across the whole
         * suite: they had accumulated in the hundreds, each one a row in the
         * site picker's Properties column.
         */
        $property = $site->get('property_id');

        if ($property) {
            $this->trackForCleanup('base.property', $property, 'id');
        }

        return [
            'id'      => $site->get('id'),
            'site_id' => $site->get('site_id'),
            'domain'  => $domain,
        ];
    }

    protected function trackForCleanup(string $entity, $value, string $col = 'id'): void
    {
        // An empty value names no row. Passed on, Entity::delete() once
        // turned it into DELETE with no WHERE and emptied the table.
        if ($value === null || $value === '' || $value === false) {
            return;
        }

        $this->cleanup[] = ['entity' => $entity, 'value' => $value, 'col' => $col];
    }

    // ---------------------------------------------------------------------
    // Auth
    // ---------------------------------------------------------------------

    /**
     * Authenticate the current request as a freshly created user of $role.
     * Returns the fixture array from makeUser().
     *
     * @return array{id:mixed, user_id:string}
     */
    protected function authenticateAs(string $role): array
    {
        $fixture = $this->makeUser($role, 'auth');

        $entity = \OWA\Core\CoreAPI::entityFactory('base.user');
        $entity->load($fixture['id'], 'id');

        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->loadNewUserByObject($entity);
        $cu->setAuthStatus(true);

        return $fixture;
    }

    protected function resetCurrentUser(): void
    {
        $anon = \OWA\Core\CoreAPI::entityFactory('base.user');
        $anon->set('user_id', '');
        $anon->set('role', 'everyone');

        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->loadNewUserByObject($anon);

        // Force the authenticated flag off (setAuthStatus has no "false" path,
        // and the current-user object is a process singleton).
        $ref = new \ReflectionObject($cu);
        if ($ref->hasProperty('is_authenticated')) {
            $p = $ref->getProperty('is_authenticated');
            $p->setValue($cu, false);
        }
    }

    // ---------------------------------------------------------------------
    // Driving the endpoint
    // ---------------------------------------------------------------------

    /**
     * Instantiate a controller, run doAction(), and return the raw $data array.
     *
     * $controllerFile is resolved relative to modules/base/controllers/ for the
     * common case; an absolute path (e.g. a controller in another module such as
     * domstream) is required verbatim.
     */
    protected function runControllerData(string $class, string $controllerFile, array $params): array
    {
        // Controllers autoload by name (compat bridge + Composer PSR-4); the require
        // is only a fallback for a class not yet defined, so it stays guarded.
        if (!class_exists($class)) {
            $path = ($controllerFile[0] === '/')
                ? $controllerFile
                : \OWA\Core\Env::modulesDir() . 'Base/controllers/' . $controllerFile;
            require_once($path);
        }
        $ctrl = new $class($params);

        // A Controller\Rest takes the method its route registers it under, and a
        // v2 write a JSON body: the request is given them, as the router's would be.
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $was     = [$request->request_type, $request->server];

        if ($ctrl instanceof \OWA\Core\Controller\Rest) {
            $request->request_type = self::registeredMethod($class);
            $request->server       = array_merge((array) $request->server, ['CONTENT_TYPE' => $ctrl instanceof \OWA\Core\Controller\Rest\V2
                ? 'application/json' : 'application/x-www-form-urlencoded']);
        }

        try {
            $data = $ctrl->doAction();
        } finally {
            [$request->request_type, $request->server] = $was;
        }

        return is_array($data) ? $data : [];
    }

    /** The method a REST route registers the class under. */
    protected static function registeredMethod(string $class): string
    {
        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->getAllRestApiRoutes() as $versions) {
            foreach ((array) $versions as $routes) {
                foreach ((array) $routes as $methods) {
                    foreach ((array) $methods as $method => $route) {
                        if (is_a($class, (string) ($route['class_name'] ?? ''), true)) {
                            return (string) $method;
                        }
                    }
                }
            }
        }

        return 'GET';
    }

    /**
     * Full pipeline: run the controller, render its view to the final JSON,
     * and return the decoded response array:
     *   ['status' => int, 'json' => array, 'raw' => string, 'data' => mixed]
     *
     * 'json' is the decoded top-level envelope (requestId/httpResponse/error/data,
     * or data/error), 'data' is the payload (json['data']). 'status' is the
     * v1 envelope's, else the response's.
     */
    protected function callEndpoint(string $class, string $controllerFile, array $params): array
    {
        $data = $this->runControllerData($class, $controllerFile, $params);

        $raw = '';
        if (!empty($data['view'])) {
            ob_start();
            $returned = \OWA\Core\CoreAPI::displayView($data);
            $captured = ob_get_clean();
            $raw = ($returned !== null && $returned !== '') ? $returned : $captured;
        }

        $json = json_decode($raw, true);

        return [
            'status'    => is_array($json) ? ($json['httpResponse']['status_code'] ?? \OWA\Core\Response::current()->status()) : null,
            'json'      => is_array($json) ? $json : [],
            'raw'       => $raw,
            'data'      => is_array($json) ? ($json['data'] ?? null) : null,
            'view'      => $data['view'] ?? null,
            'data_raw'  => $data, // controller-level data, pre-render
        ];
    }

    // ---------------------------------------------------------------------
    // Assertions / helpers
    // ---------------------------------------------------------------------

    /**
     * Assert a response is the "not authenticated" REST rejection.
     */
    protected function assertNotAuthenticated(array $resp, string $context = ''): void
    {
        $this->assertSame('base.restApi', $resp['view'],
            "Unauthenticated request should route to the restApi error view. {$context}");
        $this->assertSame(401, $resp['status'],
            "Unauthenticated request should return HTTP 401. {$context}");
        $this->assertNull($resp['data'],
            "Unauthenticated request must not return a data payload. {$context}");
    }

    /**
     * Assert the REST envelope: its four members in order, this status code,
     * no errors, and the payload under data.
     */
    protected function assertEnvelope(array $resp, int $status): void
    {
        $this->assertSame(['requestId', 'httpResponse', 'error', 'data'], array_keys($resp['json']));
        $this->assertSame(['status_code' => $status], $resp['json']['httpResponse']);
        $this->assertSame([], $resp['json']['error']);
        $this->assertSame($status, $resp['status']);
    }

    /**
     * Assert a substring (case-insensitive) does NOT appear anywhere in the raw
     * JSON body -- used to prove a secret column value is not disclosed.
     */
    protected function assertNotInBody(string $needle, string $raw, string $msg): void
    {
        $this->assertStringNotContainsStringIgnoringCase($needle, $raw, $msg);
    }

    protected function countSiteUserRows($siteNumericId): int
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom('owa_site_user');
        $db->selectColumn('*');
        $db->where('site_id', $siteNumericId);
        $rows = $db->getAllRows();
        return is_array($rows) ? count($rows) : 0;
    }

    protected function userExists(string $user_id): bool
    {
        $u = \OWA\Core\CoreAPI::entityFactory('base.user');
        $u->load($user_id, 'user_id');
        return !empty($u->get('id'));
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
