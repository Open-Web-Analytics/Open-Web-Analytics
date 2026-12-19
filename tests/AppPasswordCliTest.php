<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/fixtures/mail_to_nowhere.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * cmd=app-password-create, cmd=app-password-list and cmd=app-password-revoke.
 *
 * What a command writes to standard output is captured by overriding write();
 * what it reports through notice() lands in OWA's log, which is where a token
 * must never go.
 */
final class AppPasswordCliTest extends CliControllerTestCase
{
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

        parent::tearDown();
    }

    private function user(string $label = 'apppw'): string
    {
        $user = $this->makeUser('viewer', $label);
        $this->users[] = $user['user_id'];

        return $user['user_id'];
    }

    /**
     * Run a command, keeping what it wrote to standard output.
     *
     * @return array{0: \OWA\Core\Controller\Cli, 1: string[]}
     */
    private function run_(string $class, array $params): array
    {
        $map = [
            \OWA\Module\Base\Controller\AppPasswordCreateCli::class => AppPasswordCreateCliCapture::class,
            \OWA\Module\Base\Controller\AppPasswordListCli::class   => AppPasswordListCliCapture::class,
            \OWA\Module\Base\Controller\AppPasswordRevokeCli::class => AppPasswordRevokeCliCapture::class,
        ];

        \OWA\Core\Controller\Cli::$exit_code = 0;

        $cli = new $map[$class]($params);
        $cli->doAction();

        return [$cli, $cli->written];
    }

    private function create(array $params): array
    {
        return $this->run_(\OWA\Module\Base\Controller\AppPasswordCreateCli::class, $params);
    }

    public function testTheCommandsAreRegistered(): void
    {
        $this->assertSame('base.appPasswordCreateCli', $this->commandClass('app-password-create'));
        $this->assertSame('base.appPasswordListCli', $this->commandClass('app-password-list'));
        $this->assertSame('base.appPasswordRevokeCli', $this->commandClass('app-password-revoke'));
    }

    public function testCreatePrintsTheToken(): void
    {
        $user_id = $this->user();

        list($cli, $out) = $this->create(['user' => $user_id, 'name' => 'Nightly export']);

        $this->assertSame('ok', $cli->getCliOutcome()['outcome']);

        $token = end($out);
        $this->assertTrue(AppPasswords::looksLikeToken($token), 'The last line is the token.');

        $row = AppPasswords::verify($token);
        $this->assertSame($user_id, $row['user_id']);
        $this->assertSame('Nightly export', $row['name']);
    }

    /** A password acts with its user's role: there is no scope to choose. */
    public function testScopeIsNotAnArgument(): void
    {
        $class = \OWA\Module\Base\Controller\AppPasswordCreateCli::class;

        $this->assertSame(['scope'], \OWA\Core\Controller\Cli::undeclaredArguments($class,
            ['cmd' => 'app-password-create', 'user' => 'alice@example.com', 'name' => 'Deploy hook', 'scope' => 'full']));
    }

    /** The creation is logged at notice; the token goes to standard output only. */
    public function testTheTokenIsNotWrittenToTheLog(): void
    {
        $log = (string) \OWA\Core\CoreAPI::getSetting('base', 'error_log_file');
        $this->assertNotSame('', $log);

        $before = is_file($log) ? filesize($log) : 0;

        list(, $out) = $this->create(['user' => $this->user(), 'name' => 'Deploy hook']);

        clearstatcache();
        $logged = (string) file_get_contents($log, false, null, $before);
        $token  = end($out);

        $this->assertStringContainsString('Application password ' . substr($token, 0, 12), $logged,
            'The creation is recorded in the log.');
        $this->assertStringNotContainsString(substr($token, 12), $logged);
    }

    /** @dataProvider refusedCreates */
    public function testCreateRefuses(array $params, int $exit_code): void
    {
        $user_id = $this->user();
        $params  = array_map(fn($v) => $v === '{user}' ? $user_id : $v, $params);

        list($cli, $out) = $this->create($params);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertSame($exit_code, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame([], $out, 'Nothing printed as if a token.');
        $this->assertSame([], AppPasswords::forUser($user_id));
    }

    public static function refusedCreates(): array
    {
        return [
            'no user'      => [['name' => 'x'], 2],
            'unknown user' => [['user' => 'nobody-' . uniqid() . '@owatest.example.com', 'name' => 'x'], 2],
            'no name'      => [['user' => '{user}'], 2],
        ];
    }

    public function testListShowsTheIdAndNoSecret(): void
    {
        $user_id = $this->user();
        $made    = AppPasswords::create($user_id, 'Export script');

        list(, $out) = $this->run_(\OWA\Module\Base\Controller\AppPasswordListCli::class, ['user' => $user_id]);

        $text = implode("\n", $out);

        $this->assertStringContainsString($made['lookup_id'], $text);
        $this->assertMatchesRegularExpression('/^id +created +last used +from +name$/', $out[0]);
        $this->assertStringContainsString('Export script', $text);
        $this->assertStringContainsString('never', $text);
        $this->assertStringNotContainsString(substr($made['token'], 12), $text);
    }

    public function testRevokeOne(): void
    {
        $user_id = $this->user();
        $gone    = AppPasswords::create($user_id, 'Old');
        $kept    = AppPasswords::create($user_id, 'New');

        list($cli) = $this->run_(\OWA\Module\Base\Controller\AppPasswordRevokeCli::class,
            ['user' => $user_id, 'id' => $gone['lookup_id']]);

        $this->assertSame('ok', $cli->getCliOutcome()['outcome']);
        $this->assertNull(AppPasswords::verify($gone['token']));
        $this->assertNotNull(AppPasswords::verify($kept['token']));
    }

    public function testRevokeNeedsTheOwner(): void
    {
        $owner = $this->user('owner');
        $other = $this->user('other');
        $made  = AppPasswords::create($owner, 'Theirs');

        list($cli) = $this->run_(\OWA\Module\Base\Controller\AppPasswordRevokeCli::class,
            ['user' => $other, 'id' => $made['lookup_id']]);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertSame(1, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertNotNull(AppPasswords::verify($made['token']));
    }

    public function testRevokeAll(): void
    {
        $user_id = $this->user();
        AppPasswords::create($user_id, 'One');
        AppPasswords::create($user_id, 'Two');

        list($cli) = $this->run_(\OWA\Module\Base\Controller\AppPasswordRevokeCli::class,
            ['user' => $user_id, 'all' => true]);

        $this->assertSame('ok', $cli->getCliOutcome()['outcome']);
        $this->assertSame([], AppPasswords::forUser($user_id));
    }

    public function testRevokeWithNeitherIdNorAllIsRefused(): void
    {
        $user_id = $this->user();
        $made    = AppPasswords::create($user_id, 'Kept');

        list($cli) = $this->run_(\OWA\Module\Base\Controller\AppPasswordRevokeCli::class, ['user' => $user_id]);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertSame(2, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertNotNull(AppPasswords::verify($made['token']));
    }

    /** --all=false is off: with no id, nothing is revoked. */
    public function testRevokeWithAllSetToFalseRevokesNothing(): void
    {
        $user_id = $this->user();
        $made    = AppPasswords::create($user_id, 'Kept');

        list($cli) = $this->run_(\OWA\Module\Base\Controller\AppPasswordRevokeCli::class, ['user' => $user_id, 'all' => 'false']);

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertSame(2, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertNotNull(AppPasswords::verify($made['token']));
    }

    public function testTheCommandsNeedEditUsers(): void
    {
        foreach (['AppPasswordCreateCli', 'AppPasswordListCli', 'AppPasswordRevokeCli'] as $name) {
            $class = '\\OWA\\Module\\Base\\Controller\\' . $name;
            $this->assertSame('edit_users', (new $class([]))->getRequiredCapability(), $name);
        }
    }
}

/** What a command wrote to standard output, kept instead of printed; logged as the command asks. */
trait CapturesCliOutput
{
    public $written = [];

    protected function write($lines, $log = null)
    {
        if ($log !== null) {
            \OWA\Core\CoreAPI::errorSingleton()->log(implode("\n", (array) $lines), $log);
        }

        foreach ((array) $lines as $line) {
            $this->written[] = $line;
        }
    }
}

class AppPasswordCreateCliCapture extends \OWA\Module\Base\Controller\AppPasswordCreateCli { use CapturesCliOutput; }
class AppPasswordListCliCapture extends \OWA\Module\Base\Controller\AppPasswordListCli { use CapturesCliOutput; }
class AppPasswordRevokeCliCapture extends \OWA\Module\Base\Controller\AppPasswordRevokeCli { use CapturesCliOutput; }
