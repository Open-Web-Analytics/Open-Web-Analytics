<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PropertyFixtures.php';

/**
 * Shared base for the documented CLI command tests
 * (commands registered in modules/base/module.php:537-552, invoked via
 * `php cli.php cmd=<name> arg=val ...`).
 *
 * These drive the same controller lifecycle cli.php does -- boot owa in the
 * 'cli' request type, resolve the command
 * name to its controller class through the service registry, then run the
 * controller's doAction(). No shell process is spawned; we call the controller
 * directly, exactly as the REST tests (RestControllerTestCase) do.
 *
 * Auth model: the CLI is role-based, not api-key based. cli.php calls
 * $owa->setCurrentUser('admin'); we mirror that with
 * authenticateAs($role) so capability gates (owa_controller::doAction ->
 * checkCapabilityAndAuthenticateUser) can be exercised for under-privileged
 * roles.
 *
 * Cleanup: every fixture row (users, sites) is removed in tearDown regardless
 * of assertion outcome. Tests skip cleanly when the OWA database is unreachable.
 */
abstract class CliControllerTestCase extends TestCase
{
    /** @var string unique per-test suffix so repeat/parallel runs never collide */
    protected $tok;

    /** @var array<int, array{entity:string, value:mixed, col:string}> rows to delete */
    private $cleanup = [];

    /** @var mixed base.request_type before this class set it to cli */
    private static $request_type_before = null;

    public static function setUpBeforeClass(): void
    {
        // Before the boot below, which declares itself a CLI request.
        self::$request_type_before = class_exists(\OWA\Core\CoreAPI::class, false)
            ? \OWA\Core\CoreAPI::getSetting('base', 'request_type') : null;

        if (!defined('OWA_TEST_CLI_BOOTSTRAPPED')) {
            define('OWA_TEST_CLI_BOOTSTRAPPED', true);

            $owa_root = dirname(__DIR__) . '/';

            // cli.php sets these before booting; some code paths read them.
            $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT'] ?? 'Open Web Analytics CLI test';
            $_SERVER['REMOTE_ADDR']     = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            // OWA_CLI is normally derived from php_sapi_name(); under phpunit the
            // SAPI is 'cli' anyway, but a few controllers key off argc.
            $_SERVER['argc'] = $_SERVER['argc'] ?? 1;

            require_once($owa_root . 'owa.php');
            // cli.php requires the CLI controller base before any command loads;
            // the individual command files do not require it themselves.

            $GLOBALS['owa_test_cli_instance'] = new owa([
                'request_type' => 'cli',
            ]);
        }

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'cli');
    }

    /**
     * Put the request type back: left as cli, every later test in the process
     * runs its controllers as the CLI, which stop for a schema a probe config
     * does not record ("OWA Updates required").
     */
    public static function tearDownAfterClass(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', self::$request_type_before);
    }

    protected function setUp(): void
    {
        if (!$this->dbAvailable()) {
            $this->markTestSkipped('OWA database not reachable; skipping CLI command test.');
        }
        // The CLI command map is built by the dispatcher (cli.php's resolve
        // path, SchedulerCli::action()), NOT at boot -- so under the test runner
        // it stays empty until something asks for it. commandClass() below warms
        // it as a side effect, which means any case that reads the map without
        // calling that helper passes or fails depending on whether an EARLIER
        // case in the process happened to. Warm it once, for every subclass.
        \OWA\Core\CoreAPI::serviceSingleton()->loadCliCommands();

        $this->tok = substr(md5(uniqid('owacli', true)), 0, 12);
        // Start every test as an authenticated admin, matching cli.php's
        // setCurrentUser('admin'). Individual tests drop privileges when
        // exercising a capability gate.
        $this->authenticateAs('admin');

        // The exit code is static, set by the first failure in the process.
        \OWA\Core\Controller\Cli::$exit_code = 0;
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
    }

    // ---------------------------------------------------------------------
    // Auth (role-based, as the CLI uses)
    // ---------------------------------------------------------------------

    /**
     * Set the current user's role and mark it authenticated -- the CLI runs as
     * a synthetic user, so a role is all the capability checks need.
     */
    protected function authenticateAs(string $role): void
    {
        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->setRole($role);
        $cu->setAuthStatus(true);
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * Create a user with the given role. Returns [id, user_id].
     *
     * @return array{id:mixed, user_id:string}
     */
    protected function makeUser(string $role, string $label = 'u', string $password = null): array
    {
        $user_id  = $role . '-' . $label . '-' . $this->tok . '@owatest.example.com';
        $password = $password ?? ('pw' . $this->tok);
        $u = \OWA\Core\CoreAPI::entityFactory('base.user');
        $u->createNewUser($user_id, $role, $password, $user_id, 'OWA CLI Test ' . $role);
        $u->load($user_id, 'user_id');
        $this->assertNotEmpty($u->get('id'), "Failed to create {$role} user fixture.");

        $this->trackForCleanup('base.user', $u->get('id'), 'id');

        return [
            'id'      => $u->get('id'),
            'user_id' => $user_id,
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
    // Driving a command
    // ---------------------------------------------------------------------

    /**
     * Resolve a registered command name to its controller class through the
     * service registry -- proves the command is actually wired up, the way
     * cli.php resolves it.
     */
    protected function commandClass(string $cmd): ?string
    {
        $s = \OWA\Core\CoreAPI::serviceSingleton();
        $s->loadCliCommands();
        $module_class = $s->getCliCommandClass($cmd); // e.g. 'base.flushCacheCli'
        return $module_class ?: null;
    }

    /**
     * Run a CLI command by its controller file + class and return a normalized
     * result:
     *   ['view' => ?string, 'data' => array]
     *
     * $controllerFile is resolved relative to modules/base/ for the common case
     * (that is where the CLI controllers live, NOT in controllers/); a path with
     * a leading slash is used verbatim, and a value containing '/' is treated as
     * relative to modules/base/ (e.g. 'controllers/resetSecretsCli.php').
     *
     * @return array{view:?string, data:array}
     */
    protected function runCommand(string $class, string $controllerFile, array $params): array
    {
        // Controllers autoload by name (compat bridge + Composer PSR-4); the require
        // is only a fallback for a class not yet defined, so it stays guarded.
        if (!class_exists($class)) {
            $path = ($controllerFile[0] === '/')
                ? $controllerFile
                : \OWA\Core\Env::modulesDir() . 'Base/' . $controllerFile;
            require_once($path);
        }

        $ctrl = new $class($params);
        $data = $ctrl->doAction();
        $data = is_array($data) ? $data : [];

        return [
            'view' => $data['view'] ?? null,
            'data' => $data,
        ];
    }

    // ---------------------------------------------------------------------
    // Assertions
    // ---------------------------------------------------------------------

    /**
     * Assert a command rejected an under-privileged (but authenticated) user.
     * The admin controller stack routes a failed capability check to the
     * 'base.error' view (authenticatedButNotCapableAction).
     */
    protected function assertNotCapable(array $result, string $context = ''): void
    {
        $this->assertSame('base.error', $result['view'],
            "An under-privileged user should be routed to the error view. {$context}");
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
