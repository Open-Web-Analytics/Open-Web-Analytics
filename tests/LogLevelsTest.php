<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Each of the log's sinks has its own threshold: the file's is base.log_level
 * (OWA_LOG_LEVEL), the CLI's STDERR follows --quiet and --verbose.
 */
final class LogLevelsTest extends TestCase
{
    /** @var list<resource> */
    private $streams = [];

    private function stream()
    {
        return $this->streams[] = fopen('php://memory', 'w+');
    }

    private function read($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    private function errorWithSinks(array $sinks): \OWA\Module\Base\Classes\Error
    {
        $error = new \OWA\Module\Base\Classes\Error();

        $p = new ReflectionProperty($error, 'sinks');
        $p->setValue($error, $sinks);

        return $error;
    }

    /**
     * The file takes base.log_level when it is one of info, notice, warning
     * or error; anything else is notice, and OWA_DEBUG is debug whatever it says.
     *
     * @covers-setting base.log_level
     */
    public function testTheFileThresholdIsTheLogLevelSetting(): void
    {
        $E = \OWA\Module\Base\Classes\Error::class;

        foreach (['info', 'notice', 'warning', 'error'] as $level) {
            $this->assertSame($level, $E::fileLevel($level, false), $level);
            $this->assertSame('debug', $E::fileLevel($level, true), "$level under OWA_DEBUG");
        }

        foreach (['', null, 'debug', 'WARNING', 'loud', 3] as $unusable) {
            $this->assertSame('notice', $E::fileLevel($unusable, false), var_export($unusable, true));
        }
    }

    /**
     * The setting reaches the file's sink: with warning, a notice is not
     * written. Under OWA_DEBUG (the dev config) the file takes everything.
     *
     * @covers-setting base.log_level
     */
    public function testTheSettingDecidesWhatTheFileTakes(): void
    {
        $was = \OWA\Core\CoreAPI::getSetting('base', 'log_level');
        \OWA\Core\CoreAPI::setSetting('base', 'log_level', 'warning');

        try {
            $error = new \OWA\Module\Base\Classes\Error();
            $this->assertSame(\OWA\Core\Lib::inDebug() ? 'debug' : 'warning', $error->getLogLevel());

            $file  = $this->stream();
            $error = $this->errorWithSinks([['path' => null, 'stream' => $file]]);
            $error->logMsg('a notice line', 'notice');
            $error->logMsg('a warning line', 'warning');

            $this->assertSame(\OWA\Core\Lib::inDebug(), str_contains($this->read($file), 'a notice line'));
            $this->assertStringContainsString('a warning line', $this->read($file));
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'log_level', $was);
        }
    }

    /** --quiet is error, --verbose is info (debug under OWA_DEBUG), and neither is the command's default. */
    public function testTheConsoleThresholdFollowsQuietAndVerbose(): void
    {
        $E = \OWA\Module\Base\Classes\Error::class;

        $this->assertSame('warning', $E::consoleLevel('normal', false));
        $this->assertSame('warning', $E::consoleLevel('', false), 'cli.php not run: the default');
        $this->assertSame('notice', $E::consoleLevel('normal', false, 'notice'), 'the command\'s own default');
        $this->assertSame('error', $E::consoleLevel('quiet', false, 'notice'));
        $this->assertSame('error', $E::consoleLevel('quiet', true), '--quiet wins over OWA_DEBUG');
        $this->assertSame('info', $E::consoleLevel('verbose', false));
        $this->assertSame('debug', $E::consoleLevel('verbose', true));
        $this->assertSame('warning', $E::consoleLevel('normal', true), 'OWA_DEBUG alone leaves the console as it is');
    }

    /** A line goes to each sink whose threshold it meets, and only those. */
    public function testEachSinkHasItsOwnThreshold(): void
    {
        $file    = $this->stream();
        $console = $this->stream();
        $error   = $this->errorWithSinks([
            ['path' => null, 'stream' => $file, 'level' => 'notice'],
            ['path' => null, 'stream' => $console, 'level' => 'warning'],
        ]);

        $error->logMsg('an info line', 'info');
        $error->logMsg('a notice line', 'notice');
        $error->logMsg('a warning line', 'warning');

        $this->assertStringNotContainsString('an info line', $this->read($file));
        $this->assertStringContainsString('a notice line', $this->read($file));
        $this->assertStringContainsString('a warning line', $this->read($file));

        $this->assertStringNotContainsString('a notice line', $this->read($console));
        $this->assertStringContainsString('[WARNING] a warning line', $this->read($console));
    }

    /** cli.php sets the command's default after the console sink is open; it applies from then on. */
    public function testTheCommandsDefaultAppliesToAnOpenConsole(): void
    {
        if (defined('OWA_CLI_VERBOSITY')) {
            $this->markTestSkipped('OWA_CLI_VERBOSITY is set in this process.');
        }

        $console = $this->stream();
        $error   = $this->errorWithSinks([['path' => null, 'stream' => $console, 'level' => 'warning']]);

        $error->logMsg('before', 'notice');
        $error->setConsoleDefault('notice');
        $error->logMsg('after', 'notice');
        $error->setConsoleDefault('no-such-level');
        $error->logMsg('still', 'notice');

        $this->assertStringNotContainsString('before', $this->read($console));
        $this->assertStringContainsString('after', $this->read($console));
        $this->assertStringContainsString('still', $this->read($console), 'an unknown level changes nothing');
    }

    /** An uncaught exception is an error, not a notice. */
    public function testAnExceptionIsLoggedAsAnError(): void
    {
        $console = $this->stream();
        $error   = $this->errorWithSinks([['path' => null, 'stream' => $console, 'level' => 'warning']]);
        $error->init = true;

        $error->logException(new RuntimeException('it broke'));

        $this->assertStringContainsString('[ERROR] it broke', $this->read($console));
    }

    /** --quiet and --verbose, read from the command line before anything loads; both is refused. */
    public function testVerbosityIsReadFromTheCommandLine(): void
    {
        $V = [\OWA\Core\CliInvocation::class, 'verbosity'];

        $this->assertSame('normal', $V(['cli.php', 'cmd=jobs']));
        $this->assertSame('quiet', $V(['cli.php', 'cmd=jobs', '--quiet']));
        $this->assertSame('verbose', $V(['cli.php', '--verbose', 'cmd=jobs']));
        $this->assertNull($V(['cli.php', 'cmd=jobs', '--quiet', '--verbose']));
        $this->assertSame('normal', $V(['cli.php', 'cmd=jobs', 'quiet=1', '-v']), 'only the switches as documented');
    }
}
