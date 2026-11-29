<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';

use OWA\Core\Controller\Cli;
use OWA\Core\Strings;
use OWA\Module\Base\Controller\StringsExtractCli;
use PHPUnit\Framework\TestCase;

/**
 * cmd=strings-extract: --check passes on the committed catalogue and fails on
 * a stale one without writing; without --check a stale catalogue is
 * rewritten.
 *
 * The stale case writes the checkout's own conf/strings/en.php, so the file is
 * held and put back byte for byte whatever happens.
 */
final class StringsExtractCliTest extends TestCase
{

    use CapturesLog;

    /** @var array<string, string> path => what it held */
    private array $held = [];

    private $requestType;

    protected function setUp(): void
    {

        foreach ([Strings::path(Strings::SOURCE_LOCALE), Strings::scriptKeysPath()] as $file) {

            $this->held[$file] = (string) file_get_contents($file);
        }

        $this->requestType = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'cli');
        Cli::$exit_code = 0;
    }

    protected function tearDown(): void
    {

        foreach ($this->held as $file => $source) {

            if ((string) @file_get_contents($file) !== $source) {

                file_put_contents($file, $source);
            }
        }

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->requestType);
        Cli::$exit_code = 0;
    }

    /** @return array{0: StringsExtractCli, 1: string} the command, run, and what it logged */
    private function extract(array $params): array
    {

        $cli = new StringsExtractCli($params);
        $log = $this->logDuring(fn () => $cli->action());

        return [$cli, $log];
    }

    public function testACheckOfTheCommittedCataloguePassesAndWritesNothing(): void
    {

        $catalogue = Strings::path(Strings::SOURCE_LOCALE);
        $mtime     = filemtime($catalogue);

        [$cli, $log] = $this->extract(['check' => true]);

        $this->assertSame(0, Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertStringContainsString($catalogue . ' is current: ', $log);
        $this->assertStringContainsString(Strings::scriptKeysPath() . ' is current: ', $log);
        $this->assertSame($this->held[$catalogue], file_get_contents($catalogue));
        clearstatcache();
        $this->assertSame($mtime, filemtime($catalogue));
    }

    public function testACheckOfAStaleCatalogueFailsAndLeavesIt(): void
    {

        $catalogue = Strings::path(Strings::SOURCE_LOCALE);
        file_put_contents($catalogue, "<?php return [];\n");

        [$cli] = $this->extract(['check' => true]);

        $this->assertSame(Cli::EXIT_FAILED, Cli::$exit_code);
        $this->assertSame($catalogue . ' is out of date. Run cmd=strings-extract.', $cli->getCliOutcome()['message']);
        $this->assertSame("<?php return [];\n", file_get_contents($catalogue));
    }

    public function testAStaleCatalogueIsRewrittenFromTheCode(): void
    {

        $catalogue = Strings::path(Strings::SOURCE_LOCALE);
        file_put_contents($catalogue, "<?php return [];\n");

        [$cli, $log] = $this->extract([]);

        $this->assertSame(0, Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertStringContainsString('Wrote ' . $catalogue . ': ', $log);
        $this->assertSame(Strings::catalogueSource(Strings::extract(Strings::sourceRoots())), file_get_contents($catalogue));
        $this->assertSame($this->held[$catalogue], file_get_contents($catalogue), 'what is committed is what the code says');
    }
}
