<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';

/**
 * A command's output and its log are separate: write() prints the output, and
 * logs it only at the level it is given; a failure is a warning, which the
 * CLI prints on STDERR. The scheduler discards a job's output, so a run that
 * goes as planned prints nothing for cron to mail.
 */
final class CliOutputLevelsTest extends CliControllerTestCase
{
    use CapturesLog;

    /** @var list<string> scheduled job names to remove */
    private $jobs = [];

    protected function tearDown(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ($this->jobs as $name) {
            $db->query(sprintf("DELETE FROM owa_scheduled_job WHERE job_name = '%s'", $db->prepare($name)));
            $db->query(sprintf("DELETE FROM owa_job_lock WHERE job_name = '%s'", $db->prepare($name)));
        }

        $this->jobs = [];

        parent::tearDown();
    }

    /** A command whose protected reporting methods a test can call. */
    private function command(): object
    {
        return new class([]) extends \OWA\Core\Controller\Cli {
            public function action() {}
            public function say($lines, $log = null) { $this->write($lines, $log); }
            public function failWith($msg) { return $this->fail($msg); }
            public function refuseWith($msg) { return $this->refuse($msg); }
            public function usageErrorWith($msg) { return $this->usageError($msg); }
        };
    }

    public function testOutputIsPrintedAndLoggedOnlyAtTheLevelItIsGiven(): void
    {
        $cli = $this->command();

        $out = $this->outputDuring(function () use ($cli) {
            $cli->say('just output');
            $cli->say(['a change', 'on two lines'], 'notice');
            $cli->say('routine', 'info');
        }, $log);

        $this->assertSame("just output\na change\non two lines\nroutine\n", $out);

        $log = $this->logDuring(function () use ($cli) {
            $cli->say('just output');
            $cli->say('a change', 'notice');
            $cli->say('routine', 'info');
        }, 'debug');

        $this->assertStringNotContainsString('just output', $log);
        $this->assertStringContainsString('[NOTICE] a change', $log);
        $this->assertStringContainsString('[INFO] routine', $log);
    }

    /** Discarded output is not printed; what it logs is logged all the same. */
    public function testDiscardedOutputIsStillLogged(): void
    {
        $cli = $this->command();
        $cli->discardOutput();

        $out = $this->outputDuring(fn () => $cli->say('a change', 'notice'), $log);

        $this->assertSame('', $out);
        $this->assertStringContainsString('[NOTICE] a change', $log);
    }

    /** A failure is a warning; a refusal is the command's output, logged at info. */
    public function testFailuresAreWarningsAndRefusalsAreOutput(): void
    {
        $failed  = $this->command();
        $usage   = $this->command();
        $refused = $this->command();

        $out = $this->outputDuring(function () use ($failed, $usage, $refused) {
            $failed->failWith('it failed');
            $usage->usageErrorWith('wrong argument');
            $refused->refuseWith('nothing to do');
        });
        $log = $this->logDuring(function () use ($failed, $usage, $refused) {
            $failed->failWith('it failed');
            $usage->usageErrorWith('wrong argument');
            $refused->refuseWith('nothing to do');
        }, 'debug');

        $this->assertSame("nothing to do\n", $out);
        $this->assertStringContainsString('[WARNING] it failed', $log);
        $this->assertStringContainsString('[WARNING] wrong argument', $log);
        $this->assertStringContainsString('[INFO] nothing to do', $log);

        \OWA\Core\Controller\Cli::$exit_code = 0;
    }

    /** Warning unless a command says otherwise: the schema updates and the installer report at notice. */
    public function testTheCommandsThatPrintNoticesByDefault(): void
    {
        $this->assertSame('warning', \OWA\Core\Controller\Cli::defaultConsoleLevel());
        $this->assertSame('warning', \OWA\Module\Base\Controller\CubeRebuildCli::defaultConsoleLevel());
        $this->assertSame('notice', \OWA\Module\Base\Controller\CoreUpdateSchemaCli::defaultConsoleLevel());
        $this->assertSame('notice', \OWA\Module\Base\Controller\CoreInstallCli::defaultConsoleLevel());
    }

    /**
     * A scheduled run prints nothing: the job's output is discarded, and the
     * scheduler's own lines are info. A failed run is a warning.
     */
    public function testAScheduledJobPrintsNothingAndFailsAsAWarning(): void
    {
        $runner = new \OWA\Module\Base\Controller\ScheduleRunCli([]);
        $run    = function (string $name, string $command, array $params) use ($runner) {
            $this->jobs[] = $name;
            $ensure = new ReflectionMethod($runner, 'ensureState');
            $state  = $ensure->invoke($runner, $name);
            $job    = ['name' => $name, 'command' => $command, 'params' => $params, 'schedule' => '@daily', 'module' => 'base'];

            $out = $this->outputDuring(fn () => (new ReflectionMethod($runner, 'runJob'))->invoke($runner, $name, $job, $state, null), $log, 'debug');

            return [$out, $log];
        };

        $ok = 'owa_test_quiet_' . bin2hex(random_bytes(3));
        [$out, $log] = $run($ok, 'storage-events-status', []);

        $this->assertSame('', $out, 'storage-events-status prints a table by hand, nothing as a job');
        $this->assertStringContainsString(sprintf('[INFO] Running "%s".', $ok), $log);
        $this->assertStringContainsString(sprintf('[INFO] Job "%s" finished: ok', $ok), $log);

        $failed = 'owa_test_failing_' . bin2hex(random_bytes(3));
        [$out, $log] = $run($failed, 'jobs-forget', []);

        $this->assertSame('', $out);
        $this->assertStringContainsString(sprintf('[WARNING] Job "%s" finished: failed', $failed), $log);

        \OWA\Core\Controller\Cli::$exit_code = 0;
    }

    /** @return array{code:int, out:string, err:string} */
    private function cli(string ...$args): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/cli.php');

        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        $out  = (string) stream_get_contents($pipes[1]);
        $err  = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
    }

    /**
     * As a person runs it: the output on STDOUT; the log on STDERR from
     * warning, from info with --verbose, and nothing at all with --quiet.
     */
    public function testQuietAndVerboseOnTheCommandLine(): void
    {
        // The scheduler's daily prune, by hand: it says what it pruned, and logs that at info.
        $args = ['cmd=jobs-prune'];
        $said = '/^\d+ finished jobs? pruned\.$/';

        $plain = $this->cli(...$args);
        $this->assertSame(0, $plain['code'], $plain['out'] . $plain['err']);
        $this->assertMatchesRegularExpression($said, rtrim($plain['out'], "\n"));
        $this->assertStringNotContainsString('[INFO]', $plain['err']);

        $verbose = $this->cli(...array_merge($args, ['--verbose']));
        $this->assertMatchesRegularExpression($said, rtrim($verbose['out'], "\n"));
        $this->assertMatchesRegularExpression('/\[INFO\] \d+ finished jobs? pruned\./', $verbose['err']);

        $quiet = $this->cli(...array_merge($args, ['--quiet']));
        $this->assertSame(0, $quiet['code']);
        $this->assertSame('', $quiet['out']);
        $this->assertStringNotContainsString('pruned', $quiet['err']);

        $both = $this->cli(...array_merge($args, ['--quiet', '--verbose']));
        $this->assertSame(2, $both['code']);
        $this->assertSame("--quiet and --verbose cannot be given together. Nothing was done.\n", $both['err']);
    }
}
