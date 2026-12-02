<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';

use OWA\Core\Controller\Cli;
use OWA\Module\Base\Classes\TrackerBundle;
use OWA\Module\Base\Controller\TrackerPublishCli;

/**
 * cmd=publish-trackers site=<id>: writes that Profile's bundle and says so,
 * fails naming the Profile when the bundle cannot be written, and checks the
 * cache header after a publish, or on a quiet run once a day.
 *
 * Bundles go to a directory of the test's own from a fixture build. The
 * assets URL is a closed local port, so the cache check answers at once and
 * its answer is "unknown".
 */
final class TrackerPublishCliTest extends CliControllerTestCase
{

    use CapturesLog;

    private const ASSETS_URL = 'http://127.0.0.1:1/';

    private string $root = '';
    private string $out = '';
    private string $siteId = '';

    /** TrackerBundle's $outDir, $distDir and $buildDir before the test. */
    private array $bundleDirsWas = [];

    /** @var array<string, mixed> the settings the test changes in memory */
    private array $settingsWas = [];

    protected function setUp(): void
    {

        parent::setUp();

        $this->bundleDirsWas = [TrackerBundle::$outDir, TrackerBundle::$distDir, TrackerBundle::$buildDir];
        $this->root = sys_get_temp_dir() . '/owa-tpub-' . bin2hex(random_bytes(4)) . '/';
        $this->out  = $this->root . 'tracker/';
        $dist       = $this->root . 'dist/';
        mkdir($dist, 0700, true);

        file_put_contents($dist . 'owa.tracker.js', '/*core*/');
        file_put_contents($dist . 'owa.domstream.js', '/*chunk*/');
        file_put_contents($dist . 'owa.tracker.manifest.json', json_encode([
            'core'    => ['file' => 'owa.tracker.js', 'sha256' => hash('sha256', '/*core*/')],
            'plugins' => ['domstream' => ['file' => 'owa.domstream.js', 'sha256' => hash('sha256', '/*chunk*/')]],
        ]));

        TrackerBundle::$outDir   = $this->out;
        TrackerBundle::$distDir  = $dist;
        TrackerBundle::$buildDir = $dist;

        foreach (['assets_url', 'tracker_cache_headers'] as $key) {

            $this->settingsWas[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
        }

        \OWA\Core\CoreAPI::setSetting('base', 'assets_url', self::ASSETS_URL);

        $site = (new \OWA\Module\Base\Classes\SiteManager())->createSite(
            'https://owatest-tpub-' . $this->tok . '.example.com', 'Publish ' . $this->tok);

        $this->assertNotEmpty($site, 'creating the Profile failed');
        $this->trackForCleanup('base.site', $site->get('id'), 'id');
        $this->trackForCleanup('base.property', $site->get('property_id'), 'id');

        $this->siteId = (string) $site->get('site_id');

        // The save may have published it; the run under test starts with none.
        @unlink($this->out . $this->siteId . '.js');
    }

    protected function tearDown(): void
    {

        if ($this->root !== '') {

            foreach ($this->settingsWas as $key => $value) {

                \OWA\Core\CoreAPI::setSetting('base', $key, $value);
            }

            // The check persists what it found; put the stored value back too.
            $c   = \OWA\Core\CoreAPI::configSingleton();
            $was = $this->settingsWas['tracker_cache_headers'];

            if (empty($was)) {

                \OWA\Core\CoreAPI::clearScopedSetting('install', '1', 'base', 'tracker_cache_headers');
            } else {

                $c->persistSetting('base', 'tracker_cache_headers', $was);
                $c->save();
            }

            [TrackerBundle::$outDir, TrackerBundle::$distDir, TrackerBundle::$buildDir] = $this->bundleDirsWas;
            exec('rm -rf ' . escapeshellarg($this->root));
        }

        parent::tearDown();
    }

    /** @return array{0: TrackerPublishCli, 1: string} the command and what it logged */
    private function publish(array $params): array
    {

        Cli::$exit_code = 0;

        $cli = new TrackerPublishCli($params);
        $log = $this->logDuring(fn () => $cli->doAction());

        return [$cli, $log];
    }

    public function testItPublishesTheProfilesBundleAndSaysSo(): void
    {

        [$cli, $log] = $this->publish(['site' => $this->siteId]);

        $this->assertSame(0, Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertFileExists($this->out . $this->siteId . '.js');
        $this->assertTrue(TrackerBundle::isCurrent($this->siteId));
        $this->assertStringContainsString('Tracker bundles: 1 published, 0 current, 0 failed, 0 removed.', $log);
        $this->assertSame(['outcome' => 'ok', 'message' => '1 published, 0 current, 0 failed, 0 removed', 'final' => false],
            $cli->getCliOutcome());

        // After a publish the header is checked, whatever the last check's age.
        $this->assertStringContainsString('Tracker bundle cache check: ' . self::ASSETS_URL . 'tracker/' . $this->siteId
            . '.js answered nothing, so the header visitors get is unknown.', $log);
    }

    public function testABundleItCannotWriteFailsNamingTheProfile(): void
    {

        // A directory under a file cannot be made, whoever runs the test.
        file_put_contents($this->root . 'a-file', '');
        TrackerBundle::$outDir = $this->root . 'a-file/tracker/';

        [$cli, $log] = $this->publish(['site' => $this->siteId]);

        $this->assertSame(Cli::EXIT_FAILED, Cli::$exit_code);
        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('Tracker bundle for ' . $this->siteId . ' was not published; see the log.',
            $cli->getCliOutcome()['message']);
        $this->assertStringContainsString('Tracker bundles: 0 published, 0 current, 1 failed, 0 removed.', $log);
    }

    /**
     * A run that publishes nothing checks the header only when the last check
     * is a day old.
     *
     * @covers-setting base.tracker_cache_headers
     */
    public function testAQuietRunChecksTheCacheHeaderOnceADay(): void
    {

        $this->assertTrue(TrackerBundle::publish($this->siteId));

        \OWA\Core\CoreAPI::setSetting('base', 'tracker_cache_headers', ['checked_at' => time() - 60]);

        [, $log] = $this->publish(['site' => $this->siteId]);

        $this->assertStringContainsString('Tracker bundles: 0 published, 1 current, 0 failed, 0 removed.', $log);
        $this->assertStringNotContainsString('Tracker bundle cache check:', $log, 'checked a minute ago');

        \OWA\Core\CoreAPI::setSetting('base', 'tracker_cache_headers',
            ['checked_at' => time() - TrackerPublishCli::CHECK_EVERY - 60]);

        [, $log] = $this->publish(['site' => $this->siteId]);

        $this->assertStringContainsString('Tracker bundle cache check: ' . self::ASSETS_URL, $log, 'checked a day ago');
        $this->assertGreaterThan(time() - 60,
            (int) ((array) \OWA\Core\CoreAPI::getSetting('base', 'tracker_cache_headers'))['checked_at'],
            'the check records when it ran');
    }
}
