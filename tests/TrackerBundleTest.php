<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\TrackerBundle;
use OWA\Module\Base\Classes\TrackerDefaults;

/**
 * Profile tracking bundles: composed from the build's own files,
 * written atomically, and current exactly when the first line matches what
 * the Profile's settings and the build would write now.
 *
 * Built against a fixture build in a temporary directory, so no webpack run is
 * needed: CI's PHP job has none.
 */
final class TrackerBundleTest extends TestCase
{
    private const SITE = 'zz-bundle-profile';

    private string $root;
    private string $dist;
    private string $out;
    private ?string $suiteOut = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/owa-bundle-' . bin2hex(random_bytes(4));
        $this->dist = $this->root . '/dist/';
        $this->out  = $this->root . '/tracker/';
        mkdir($this->dist, 0700, true);

        $this->build('/*core*/', '/*chunk*/');

        $this->suiteOut = TrackerBundle::$outDir;

        TrackerBundle::$distDir  = $this->dist;
        TrackerBundle::$buildDir = $this->dist;   // the fixture writes its manifest beside the files
        TrackerBundle::$outDir   = $this->out;
    }

    protected function tearDown(): void
    {
        TrackerBundle::$distDir  = null;
        TrackerBundle::$buildDir = null;
        TrackerBundle::$outDir  = $this->suiteOut;

        // The whole tree, dotfiles and subdirectories too, even when clearing a setting throws.
        try {
            if (owa_test_db_available()) {
                foreach (['tracker_clicks', 'tracker_session_cookie_days', 'tracker_honor_privacy_signals',
                    'tracker_page_views', 'tracker_route_changes', 'tracker_download_extensions'] as $key) {
                    \OWA\Core\CoreAPI::clearScopedSetting('profile', self::SITE, 'base', $key);
                }
            }
        } finally {
            self::removeTree($this->root);
        }
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $item) {

            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    /** A fixture build: a core and a domstream chunk, with a manifest that describes them. */
    private function build(string $core, string $chunk, ?string $chunkSha = null): void
    {
        file_put_contents($this->dist . 'owa.tracker.js', $core);
        file_put_contents($this->dist . 'owa.domstream.js', $chunk);
        file_put_contents($this->dist . 'owa.tracker.manifest.json', json_encode([
            'core'    => ['file' => 'owa.tracker.js', 'sha256' => hash('sha256', $core)],
            'plugins' => ['domstream' => ['file' => 'owa.domstream.js', 'sha256' => $chunkSha ?? hash('sha256', $chunk)]],
        ]));
    }

    private function requireDb(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads and writes scoped settings');
        }
    }

    /** @return string[] the command names in a list */
    private static function names(array $commands): array
    {
        return array_map(fn ($c) => $c[0], $commands);
    }

    public function testTheDefaultsAreTheSnippetsCommands(): void
    {
        $config = TrackerBundle::config(self::SITE);

        $this->assertSame(['setSiteId', self::SITE], $config['options'][0]);
        $this->assertContains(['setOption', 'stateStoreExpirations', ['v' => 364, 's' => 364]], $config['options']);
        $this->assertContains(['setOption', 'scrollThresholds', [25, 50, 75, 90]], $config['options']);
        $this->assertContains(['setSearchQueryParams', ['q', 's', 'search', 'query', 'keyword']], $config['options']);

        $this->assertSame(['trackPageView'],
            array_values(array_diff(self::names($config['features']), ['trackDomStream'])),
            'the page view is the one command; the tracker starts the rest');
        $this->assertContains(['setOption', 'features', [
            'trackClicks', 'trackForms', 'trackScroll', 'trackSiteSearch', 'trackExceptions']],
            $config['options'], 'every feature but Domstream and route changes, on by default');
    }

    /** The Profile's defaults are the tracker's: both read tracker_defaults.json. */
    public function testTheProfilesDefaultsAreTheTrackers(): void
    {
        $settings = (require \OWA\Core\Env::root() . '/modules/Base/settings.php')['settings'];
        $json     = json_decode(file_get_contents(\OWA\Core\Env::root() . '/' . TrackerDefaults::FILE), true);

        foreach (TrackerBundle::FEATURE_SETTINGS as $setting => $command) {
            $this->assertSame(in_array($command, $json['features'], true), $settings[$setting]['default'], $setting);
        }

        $this->assertSame(implode(', ', $json['downloadExtensions']), $settings['tracker_download_extensions']['default']);
        $this->assertSame(implode(', ', $json['scrollThresholds']), $settings['tracker_scroll_thresholds']['default']);
        $this->assertSame(implode(', ', $json['siteSearchParams']), $settings['tracker_site_search_params']['default']);
        $this->assertContains('mobi', $json['downloadExtensions']);
        $this->assertContains('wma', $json['downloadExtensions'], 'the tracker\'s longer list, which the Profile\'s had drifted from');
    }

    /** No setting keeps URL fragments: ingest strips every one, so no bundle asks the tracker to send them. */
    public function testNoBundleKeepsUrlFragments(): void
    {
        $this->assertSame([], array_values(array_filter(TrackerBundle::config(self::SITE)['options'],
            fn ($c) => $c[0] === 'setTrackUrlFragments' || ($c[1] ?? null) === 'trackUrlFragments')));
        $this->assertArrayNotHasKey('tracker_url_fragments',
            (require \OWA\Core\Env::root() . '/modules/Base/settings.php')['settings']);
    }

    /**
     * The session window is the install's, so the tracker and the cube agree.
     *
     * @covers-setting base.session_length
     */
    public function testTheSessionLengthIsTheInstalls(): void
    {

        $this->withInstallSettings(['session_length' => 900], function () {

            $this->assertContains(['setOption', 'sessionLength', 900], TrackerBundle::config(self::SITE)['options']);
        });

        $this->withInstallSettings(['session_length' => 2400], function () {

            $this->assertContains(['setOption', 'sessionLength', 2400], TrackerBundle::config(self::SITE)['options']);
        });
    }

    /**
     * Set install-level settings in memory for the length of $fn. A Profile
     * that stores none of them reads these.
     *
     * @param array<string, mixed> $values base settings
     */
    private function withInstallSettings(array $values, callable $fn): void
    {

        $was = [];

        foreach ($values as $key => $value) {

            $was[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
            \OWA\Core\CoreAPI::setSetting('base', $key, $value);
        }

        try {
            $fn();
        } finally {
            foreach ($was as $key => $value) {

                \OWA\Core\CoreAPI::setSetting('base', $key, $value);
            }
        }
    }

    /** @return list<mixed> the value of the features option */
    private static function featuresOption(array $config): array
    {

        $features = array_values(array_filter($config['options'], fn ($c) => $c[0] === 'setOption' && $c[1] === 'features'));

        self::assertCount(1, $features);

        return $features[0][2];
    }

    /**
     * Written out rather than read from FEATURE_SETTINGS, so a feature that
     * drops out of the map fails here.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function featureSettings(): iterable
    {

        foreach ([
            'tracker_clicks'        => 'trackClicks',
            'tracker_forms'         => 'trackForms',
            'tracker_scroll'        => 'trackScroll',
            'tracker_site_search'   => 'trackSiteSearch',
            'tracker_exceptions'    => 'trackExceptions',
            'tracker_route_changes' => 'trackRouteChanges',
        ] as $setting => $command) {

            yield $setting => [$setting, $command];
        }
    }

    /**
     * Each feature setting starts its own feature and no other.
     *
     * @dataProvider featureSettings
     * @covers-setting base.tracker_forms
     * @covers-setting base.tracker_scroll
     * @covers-setting base.tracker_site_search
     * @covers-setting base.tracker_exceptions
     * @covers-setting base.tracker_route_changes
     */
    public function testEachFeatureSettingStartsItsFeature(string $setting, string $command): void
    {

        $off = array_fill_keys(array_keys(TrackerBundle::FEATURE_SETTINGS + [$setting => $command]), false);

        $this->withInstallSettings($off, function () {

            $this->assertSame([], self::featuresOption(TrackerBundle::config(self::SITE)));
        });

        $this->withInstallSettings([$setting => true] + $off, function () use ($command) {

            $this->assertSame([$command], self::featuresOption(TrackerBundle::config(self::SITE)));
        });
    }

    /**
     * Page views off: no trackPageView command, and the features the tracker
     * starts are unchanged.
     *
     * @covers-setting base.tracker_page_views
     */
    public function testPageViewsOffSendsNoPageView(): void
    {

        $on = TrackerBundle::config(self::SITE);

        $this->assertContains(['trackPageView'], $on['features']);

        $this->withInstallSettings(['tracker_page_views' => false], function () use ($on) {

            $off = TrackerBundle::config(self::SITE);

            $this->assertNotContains(['trackPageView'], $off['features']);
            $this->assertSame(self::featuresOption($on), self::featuresOption($off));
        });
    }

    /**
     * The list settings and the cookies' lifetimes become the tracker's
     * options: split on commas, extensions lower-cased, thresholds integers.
     *
     * @covers-setting base.tracker_download_extensions
     * @covers-setting base.tracker_scroll_thresholds
     * @covers-setting base.tracker_site_search_params
     * @covers-setting base.tracker_visitor_cookie_days
     */
    public function testTheListSettingsAndTheCookieDaysAreOptions(): void
    {

        $this->withInstallSettings([
            'tracker_download_extensions' => 'PDF, zip',
            'tracker_scroll_thresholds'   => '10, 60',
            'tracker_site_search_params'  => 'term, k',
            'tracker_visitor_cookie_days' => 30,
            'tracker_session_cookie_days' => 7,
        ], function () {

            $options = TrackerBundle::config(self::SITE)['options'];

            $this->assertContains(['setOption', 'downloadExtensions', ['pdf', 'zip']], $options);
            $this->assertContains(['setOption', 'scrollThresholds', [10, 60]], $options);
            $this->assertContains(['setSearchQueryParams', ['term', 'k']], $options);
            $this->assertContains(['setOption', 'stateStoreExpirations', ['v' => 30, 's' => 7]], $options);
        });
    }

    /**
     * A cookie domain is a setCookieDomain command; none is no command.
     *
     * @covers-setting base.tracker_cookie_domain
     */
    public function testACookieDomainIsACommand(): void
    {

        $this->withInstallSettings(['tracker_cookie_domain' => ' example.org '], function () {

            $this->assertContains(['setCookieDomain', 'example.org'], TrackerBundle::config(self::SITE)['options']);
        });

        $this->withInstallSettings(['tracker_cookie_domain' => ''], function () {

            $this->assertNotContains('setCookieDomain', self::names(TrackerBundle::config(self::SITE)['options']));
        });
    }

    /**
     * A Property's cookie domain reaches the bundles of its Profiles.
     *
     * @covers-setting base.tracker_cookie_domain
     */
    public function testAPropertysCookieDomainReachesItsProfiles(): void
    {

        $this->requireDb();

        [$site_id, $property_id] = $this->profileWithAProperty();

        $key  = 'tracker_cookie_domain';
        $held = [
            'property' => [$property_id, \OWA\Core\CoreAPI::getScopedSettingRow('property', $property_id, 'base', $key)],
            'profile'  => [$site_id, \OWA\Core\CoreAPI::getScopedSettingRow('profile', $site_id, 'base', $key)],
        ];

        try {
            \OWA\Core\CoreAPI::clearScopedSetting('profile', $site_id, 'base', $key);
            \OWA\Core\CoreAPI::clearScopedSetting('property', $property_id, 'base', $key);

            $this->withInstallSettings([$key => ''], function () use ($site_id, $property_id, $key) {

                $this->assertNotContains('setCookieDomain', self::names(TrackerBundle::config($site_id)['options']));

                $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('property', $property_id, 'base', $key, 'example.org'));

                $this->assertContains(['setCookieDomain', 'example.org'], TrackerBundle::config($site_id)['options']);
            });
        } finally {
            foreach ($held as $type => list($id, $row)) {

                \OWA\Core\CoreAPI::clearScopedSetting($type, $id, 'base', $key);

                if ($row !== null) {

                    \OWA\Core\CoreAPI::setScopedSetting($type, $id, 'base', $key, $row);
                }
            }
        }
    }

    /** @return array{0: string, 1: string} a Profile's site_id and its Property's id */
    private function profileWithAProperty(): array
    {

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom(\OWA\Core\CoreAPI::entityFactory('base.site')->getTableName());
        $db->selectColumn('site_id, property_id');

        foreach ((array) $db->getAllRows() as $row) {

            if (!empty($row['property_id'])) {

                return [(string) $row['site_id'], (string) $row['property_id']];
            }
        }

        $this->markTestSkipped('needs a Profile with a Property');
    }

    /**
     * @covers-setting base.tracker_clicks
     * @covers-setting base.tracker_session_cookie_days
     * @covers-setting base.tracker_page_views
     * @covers-setting base.tracker_route_changes
     * @covers-setting base.tracker_download_extensions
     */
    public function testAProfilesOverridesChangeItsCommands(): void
    {
        $this->requireDb();

        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_clicks', false);
        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_session_cookie_days', 0);
        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_page_views', false);
        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_route_changes', true);
        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_download_extensions', 'PDF, zip');

        $config   = TrackerBundle::config(self::SITE);
        $features = self::featuresOption($config);

        $this->assertNotContains('trackClicks', $features);
        $this->assertContains('trackScroll', $features);
        $this->assertContains('trackRouteChanges', $features);
        $this->assertSame([], array_values(array_diff(self::names($config['features']), ['trackDomStream'])),
            'no trackPageView');
        $this->assertContains(['setOption', 'stateStoreExpirations', ['v' => 364, 's' => 0]], $config['options']);
        $this->assertContains(['setOption', 'downloadExtensions', ['pdf', 'zip']], $config['options']);
        // The tracker has no setTrackUrlFragments: a fragment is never part of a page.
        $this->assertNotContains(['setTrackUrlFragments', true], $config['options']);
    }

    /**
     * Domstream adds its recorder when the Profile records, and nothing when it
     * does not.
     *
     * Both set on the Profile rather than read from the default: run on its own
     * in a fresh install the module is not active, so its declared defaults have
     * not been loaded, and a test leaning on them passed only after another
     * test had loaded them.
     *
     * @covers-setting domstream.record
     * @covers-setting domstream.sample_rate
     */
    public function testDomstreamContributesItsRecorder(): void
    {
        $this->requireDb();

        $module = new \OWA\Module\Domstream\Module();
        $empty  = ['options' => [], 'features' => [], 'plugins' => []];

        try {
            \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'domstream', 'record', true);
            \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'domstream', 'sample_rate', 40);

            $on = $module->addToBundle($empty, self::SITE);

            $this->assertSame(['domstream'], $on['plugins']);
            $this->assertSame([['trackDomStream']], $on['features']);
            $this->assertSame([['setDomstreamSampleRate', 40]], $on['options']);

            \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'domstream', 'record', false);

            $this->assertSame($empty, $module->addToBundle($empty, self::SITE));

        } finally {
            \OWA\Core\CoreAPI::clearScopedSetting('profile', self::SITE, 'domstream', 'record');
            \OWA\Core\CoreAPI::clearScopedSetting('profile', self::SITE, 'domstream', 'sample_rate');
        }
    }

    /** Set while a test wants the domstream plugin in the config, whatever is active. */
    private static bool $withPlugin = false;

    public static function addPluginForTest(array $config): array
    {
        if (self::$withPlugin && !in_array('domstream', $config['plugins'], true)) {
            $config['plugins'][] = 'domstream';
        }

        return $config;
    }

    /**
     * What the Tracking Tag screen's pills show: a label for each feature the
     * saved settings turn on, in the order config() turns them on, and a
     * feature's command where nothing labels it.
     *
     * @covers-setting base.tracker_clicks
     */
    public function testTrackedEventsAreTheFeaturesTheSettingsTurnOn(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('needs the settings store');
        }

        $events = TrackerBundle::trackedEvents(self::SITE);
        $this->assertContains('Clicks', $events, 'clicks are on by default');

        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_clicks', false);
        $this->assertNotContains('Clicks', TrackerBundle::trackedEvents(self::SITE), 'switched off, it goes');
        $this->assertCount(count($events) - 1, TrackerBundle::trackedEvents(self::SITE), 'and nothing else changes');

        $this->assertSame('Page interaction recording',
            (new \OWA\Module\Domstream\Module())->labelFeatures([])['trackDomStream'],
            'a module labels the feature it adds');

        static $registered = false;
        if (!$registered) {
            \OWA\Core\CoreAPI::registerFilter('tracker_bundle_config', [self::class, 'addUnlabelledFeatureForTest'], 999);
            $registered = true;
        }

        self::$withUnlabelled = true;
        try {
            $this->assertContains('trackSomethingNew', TrackerBundle::trackedEvents(self::SITE),
                'a feature nothing labels is named by its command');
        } finally {
            self::$withUnlabelled = false;
        }
    }

    private static bool $withUnlabelled = false;

    public static function addUnlabelledFeatureForTest($config)
    {
        if (self::$withUnlabelled) {
            $config['features'][] = ['trackSomethingNew'];
        }

        return $config;
    }

    /** The order the measurement requires: header, preamble, each chunk, then the core. */
    public function testABundleIsTheHeaderThePreambleTheChunksAndTheCore(): void
    {
        static $registered = false;
        if (!$registered) {
            \OWA\Core\CoreAPI::registerFilter('tracker_bundle_config', [self::class, 'addPluginForTest'], 999);
            $registered = true;
        }

        self::$withPlugin = true;

        try {
            $source = TrackerBundle::compose(self::SITE);
        } finally {
            self::$withPlugin = false;
        }

        $this->assertNotNull($source);

        $lines = explode("\n", $source);

        $this->assertMatchesRegularExpression('#^/\* owa-bundle 1 config=[0-9a-f]{64} build=[0-9a-f]{64} \*/$#', $lines[0]);
        $this->assertStringStartsWith('(function(w){var o=[["setSiteId","' . self::SITE . '"]', $lines[1]);

        $core  = strpos($source, '/*core*/');
        $chunk = strpos($source, '/*chunk*/');

        $this->assertNotFalse($core);
        $this->assertNotFalse($chunk, 'a Profile using a plugin gets its chunk');
        $this->assertLessThan($core, $chunk, 'a chunk goes before the core, or the core fetches it anyway');
    }

    /** A Profile that uses no plugin gets no chunk. */
    public function testABundleWithoutAPluginHasNoChunk(): void
    {
        $config = TrackerBundle::config(self::SITE);

        if (in_array('domstream', $config['plugins'], true)) {
            // Active here: turn recording off for this Profile.
            if (!owa_test_db_available()) {
                $this->markTestSkipped('needs a scoped setting to turn recording off');
            }
            \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'domstream', 'record', false);
        }

        try {
            $source = TrackerBundle::compose(self::SITE);
            $this->assertNotNull($source);
            $this->assertStringNotContainsString('/*chunk*/', $source);
        } finally {
            if (owa_test_db_available()) {
                \OWA\Core\CoreAPI::clearScopedSetting('profile', self::SITE, 'domstream', 'record');
            }
        }
    }

    /** On an https page the bundle's beacons go over https, as the classic loader's do. */
    public function testThePreambleFollowsAnHttpsPage(): void
    {
        $preamble = TrackerBundle::preamble(TrackerBundle::config(self::SITE));

        $this->assertStringContainsString('w.location.protocol==="https:"', $preamble);
        $this->assertStringContainsString('w.owa_baseSecUrl||w.owa_baseUrl.replace(/^http:/,"https:")', $preamble);
    }

    public function testAFileTheManifestDoesNotDescribeIsNotComposed(): void
    {
        file_put_contents($this->dist . 'owa.tracker.js', '/*a different core*/');

        $this->assertNull(TrackerBundle::compose(self::SITE));
    }

    public function testWithoutABuildNothingIsComposedAndTheStatusSaysSo(): void
    {
        unlink($this->dist . 'owa.tracker.manifest.json');

        $this->assertNull(TrackerBundle::compose(self::SITE));
        $this->assertSame('unbuilt', TrackerBundle::status(self::SITE)['state']);
    }

    /**
     * The web server and the CLI both write the bundles' directory: a publish
     * writes nothing through a link at the bundle's name, nor at the name the
     * temporary file used to have; and a FIFO at the bundle's name is not read.
     */
    public function testPublishingNeverWritesThroughALink(): void
    {
        $path   = TrackerBundle::path(self::SITE);
        $victim = sys_get_temp_dir() . '/owa-bundle-victim-' . bin2hex(random_bytes(4));

        @mkdir(dirname($path), 0755, true);
        @unlink($path);
        symlink($victim, $path);
        symlink($victim . '-tmp', $path . '.' . getmypid() . '.tmp');

        try {
            $this->assertTrue(TrackerBundle::publish(self::SITE));
            $this->assertFalse(is_link($path), 'the link was replaced, not followed');
            $this->assertFileDoesNotExist($victim);
            $this->assertFileDoesNotExist($victim . '-tmp');

            if (function_exists('posix_mkfifo')) {
                unlink($path);
                posix_mkfifo($path, 0644);
                $this->assertFalse(TrackerBundle::isCurrent(self::SITE), 'a FIFO is not read');
            }
        } finally {
            @unlink($path . '.' . getmypid() . '.tmp');
            @unlink($path);
        }
    }

    public function testPublishingWritesTheBundleAndItIsThenCurrent(): void
    {
        $this->assertSame('waiting', TrackerBundle::status(self::SITE)['state']);
        $this->assertFalse(TrackerBundle::isCurrent(self::SITE));

        $this->assertTrue(TrackerBundle::publish(self::SITE));

        $this->assertSame(TrackerBundle::compose(self::SITE), file_get_contents($this->out . self::SITE . '.js'));
        $this->assertTrue(TrackerBundle::isCurrent(self::SITE));
        $this->assertSame('published', TrackerBundle::status(self::SITE)['state']);
        $this->assertSame([], glob($this->out . '*.tmp'), 'no temporary file is left behind');
    }

    /** A new build is a new header, so every bundle is republished. */
    public function testANewBuildMakesABundleStale(): void
    {
        TrackerBundle::publish(self::SITE);

        $this->build('/*core v2*/', '/*chunk*/');

        $this->assertFalse(TrackerBundle::isCurrent(self::SITE));
        $this->assertSame([self::SITE => 'published'], TrackerBundle::publishStale(false, [self::SITE]));
        $this->assertSame([self::SITE => 'current'], TrackerBundle::publishStale(false, [self::SITE]));
    }

    /**
     * A saved setting is a new header too.
     *
     * @covers-setting base.tracker_clicks
     */
    public function testASavedSettingMakesABundleStale(): void
    {
        $this->requireDb();

        TrackerBundle::publish(self::SITE);
        $this->assertTrue(TrackerBundle::isCurrent(self::SITE));

        \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_clicks', false);

        $this->assertFalse(TrackerBundle::isCurrent(self::SITE));
    }

    /** @return array<string,mixed> the URL settings, to put back */
    private static function urls(): array
    {
        $out = [];

        foreach (['public_url', 'tracking_url', 'assets_url'] as $key) {
            $out[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
        }

        return $out;
    }

    private static function restoreUrls(array $saved): void
    {
        foreach ($saved as $key => $value) {
            \OWA\Core\CoreAPI::setSetting('base', $key, $value);
        }
    }

    /**
     * A changed tracking or assets URL is a new header: every bundle is republished.
     *
     * @covers-setting base.tracking_url
     */
    public function testAChangedTrackingOrAssetsUrlMakesABundleStale(): void
    {
        $saved = self::urls();

        try {
            TrackerBundle::publish(self::SITE);
            $this->assertTrue(TrackerBundle::isCurrent(self::SITE));

            \OWA\Core\CoreAPI::setSetting('base', 'tracking_url', 'https://t.example.test/');
            $this->assertFalse(TrackerBundle::isCurrent(self::SITE));

            TrackerBundle::publish(self::SITE);
            $this->assertTrue(TrackerBundle::isCurrent(self::SITE));

            \OWA\Core\CoreAPI::setSetting('base', 'assets_url', 'https://cdn.example.test/owa/');
            $this->assertFalse(TrackerBundle::isCurrent(self::SITE));
        } finally {
            self::restoreUrls($saved);
        }
    }

    /**
     * OWA_TRACKING_URL: the bundle and the classic tag send beacons there.
     *
     * @covers-setting base.tracking_url
     */
    public function testATrackingUrlIsTheBeaconEndpoint(): void
    {
        $saved = self::urls();

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'tracking_url', TrackerBundle::publicUrl());
            $this->assertNotContains('setLoggerEndpoint', self::names(TrackerBundle::config(self::SITE)['options']),
                'the public URL\'s log.php is the tracker\'s own default');

            \OWA\Core\CoreAPI::setSetting('base', 'tracking_url', 'https://t.example.test/');
            $options = TrackerBundle::config(self::SITE)['options'];

            $this->assertSame(['setLoggerEndpoint', 'https://t.example.test/'], $options[1], 'before any command that could send');
            $this->assertContains('owa_cmds.push(["setLoggerEndpoint","https://t.example.test/"]);',
                TrackerBundle::commandLines(self::SITE));
        } finally {
            self::restoreUrls($saved);
        }
    }

    /**
     * OWA_ASSETS_URL: the bundle is loaded from there, and its chunks load from there.
     *
     * @covers-setting base.assets_url
     */
    public function testAnAssetsUrlServesTheBundleAndItsChunks(): void
    {
        $saved = self::urls();

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'assets_url', 'https://cdn.example.test/owa/');

            $this->assertSame('https://cdn.example.test/owa/tracker/' . self::SITE . '.js', TrackerBundle::url(self::SITE));
            $this->assertStringContainsString('if(!w.owa_assetsUrl){w.owa_assetsUrl="https://cdn.example.test/owa/";',
                TrackerBundle::preamble(TrackerBundle::config(self::SITE)));
            $this->assertStringContainsString('if(!w.owa_baseUrl){w.owa_baseUrl=' . json_encode(TrackerBundle::publicUrl(), JSON_UNESCAPED_SLASHES),
                TrackerBundle::preamble(TrackerBundle::config(self::SITE)), 'owa_baseUrl stays the public URL');
        } finally {
            self::restoreUrls($saved);
        }
    }

    /** A full run takes down the bundle of a Profile that is no longer live, and nothing else. */
    public function testABundleWhoseProfileIsGoneIsRemoved(): void
    {
        mkdir($this->out, 0700, true);
        file_put_contents($this->out . 'gone-profile.js', '/* old */');
        file_put_contents($this->out . 'notes.txt', 'not ours');
        TrackerBundle::publish(self::SITE);

        $this->assertSame(['gone-profile'], TrackerBundle::removeOrphans([self::SITE]));

        $this->assertFileDoesNotExist($this->out . 'gone-profile.js');
        $this->assertFileExists($this->out . self::SITE . '.js');
        $this->assertFileExists($this->out . 'notes.txt');
    }

    public function testASiteIdThatCannotBeAFileNameIsRefused(): void
    {
        foreach (['../escape', 'a/b', '', str_repeat('x', 65)] as $id) {
            $this->assertNull(TrackerBundle::path($id), var_export($id, true));
            $this->assertFalse(TrackerBundle::publish($id));
        }
    }

    /** With no assets URL, the bundle is under the public URL's public/, whatever the environment sets. */
    public function testByDefaultTheUrlIsUnderThePublicUrl(): void
    {
        $saved = self::urls();

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'public_url', 'https://owa.example.test/analytics');
            \OWA\Core\CoreAPI::setSetting('base', 'assets_url', '');

            $this->assertSame('https://owa.example.test/analytics/public/tracker/' . self::SITE . '.js',
                TrackerBundle::url(self::SITE));
        } finally {
            self::restoreUrls($saved);
        }
    }

    private const NOT_HONORED = ['setOption', 'honorPrivacySignals', false];

    /**
     * Honoring privacy signals is the tracker's own default, so the bundle says
     * nothing about it until a level turns it off; then it is an option, ahead
     * of the page's commands, and the classic tag carries the same line.
     *
     * @covers-setting base.tracker_honor_privacy_signals
     */
    public function testPrivacySignalsAreAnOptionOnlyWhenNotHonored(): void
    {
        $this->requireDb();

        $honored = TrackerBundle::config(self::SITE);
        $this->assertNotContains(self::NOT_HONORED, $honored['options'], 'honored by default: nothing to send');
        $this->assertNotContains('honorPrivacySignals', array_column($honored['options'], 1));

        $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('profile', self::SITE, 'base', 'tracker_honor_privacy_signals', false));

        $off = TrackerBundle::config(self::SITE);
        $this->assertContains(self::NOT_HONORED, $off['options']);
        $this->assertNotContains(self::NOT_HONORED, $off['features'], 'an option, so it is queued before the page\'s commands');
        $this->assertContains('owa_cmds.push(["setOption","honorPrivacySignals",false]);', TrackerBundle::commandLines(self::SITE));

        $manifest = TrackerBundle::buildManifest();
        $this->assertNotSame(TrackerBundle::header($honored, $manifest), TrackerBundle::header($off, $manifest),
            'a new header, so publish-trackers republishes the bundle');

        $preamble = TrackerBundle::preamble($off);
        $this->assertStringContainsString('["setOption","honorPrivacySignals",false]', $preamble);
        $this->assertStringContainsString('w.owa_cmds=o.concat(p,f)', $preamble, 'the options lead the queue');
    }

    /**
     * The Profile's value wins over its Property's, and a Profile that sets none inherits it.
     *
     * @covers-setting base.tracker_honor_privacy_signals
     */
    public function testAProfileOverridesItsPropertyOnPrivacySignals(): void
    {
        $this->requireDb();

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom(\OWA\Core\CoreAPI::entityFactory('base.site')->getTableName());
        $db->selectColumn('site_id, property_id');

        $site_id = $property_id = '';
        foreach ((array) $db->getAllRows() as $row) {
            if (!empty($row['property_id'])) {
                $site_id     = (string) $row['site_id'];
                $property_id = (string) $row['property_id'];
                break;
            }
        }

        if ($site_id === '') {
            $this->markTestSkipped('needs a Profile with a Property');
        }

        $key  = 'tracker_honor_privacy_signals';
        $held = [
            'property' => [$property_id, \OWA\Core\CoreAPI::getScopedSettingRow('property', $property_id, 'base', $key)],
            'profile'  => [$site_id, \OWA\Core\CoreAPI::getScopedSettingRow('profile', $site_id, 'base', $key)],
        ];

        try {
            \OWA\Core\CoreAPI::clearScopedSetting('profile', $site_id, 'base', $key);
            $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('property', $property_id, 'base', $key, false));

            $this->assertContains(self::NOT_HONORED, TrackerBundle::config($site_id)['options'], 'inherited from the Property');

            $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('profile', $site_id, 'base', $key, true));

            $this->assertNotContains(self::NOT_HONORED, TrackerBundle::config($site_id)['options'], 'the Profile\'s own value wins');

        } finally {
            foreach ($held as $type => list($id, $row)) {
                \OWA\Core\CoreAPI::clearScopedSetting($type, $id, 'base', $key);

                if ($row !== null) {
                    \OWA\Core\CoreAPI::setScopedSetting($type, $id, 'base', $key, $row);
                }
            }
        }
    }

    public function testAListSettingIsSplitOnCommas(): void
    {
        $this->assertSame(['q', 's', 'term'], TrackerBundle::listOf(' q, s,, term ,'));
        $this->assertSame([], TrackerBundle::listOf(''));
    }

    // ---------------------------------------------------------------------
    // What starts a publish
    // ---------------------------------------------------------------------

    /**
     * The build is identified by what it built: the hash of the manifest the
     * build writes beside the tracker. Nothing committed; a new build is a new
     * hash, and no build is none.
     */
    public function testTheBuildIsIdentifiedByItsManifest(): void
    {
        $first = TrackerBundle::buildHash();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, \OWA\Module\Base\Module::requiredTrackerBuild());
        $this->assertSame($first, TrackerBundle::buildHash(), 'the same build, the same hash');

        $this->build('/*core of the next release*/', '/*chunk*/');
        $this->assertNotSame($first, TrackerBundle::buildHash(), 'a new build is a new hash');

        unlink($this->dist . 'owa.tracker.manifest.json');
        $this->assertSame('', TrackerBundle::buildHash(), 'no build, no hash');
    }

    /**
     * A new tracker is an update: a recorded tracker build
     * other than the one built here is an update pending, and the update publishes
     * every live Profile's bundle that is stale or missing -- which is how
     * Profiles from 1.x, which have none, get theirs on the upgrade.
     *
     * @covers-setting base.tracker_build
     */
    public function testANewTrackerIsAnUpdateThatRepublishesStaleBundles(): void
    {
        $this->requireDb();

        $base = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $c    = \OWA\Core\CoreAPI::configSingleton();
        $was  = $c->get('base', 'tracker_build');

        // The install's own live Profiles, published into this test's directory.
        $live = TrackerBundle::siteIds();

        if (!$live) {
            $this->markTestSkipped('needs a live web Profile');
        }

        try {
            TrackerBundle::publish($live[0]);
            // Every other live Profile has no bundle at all, as a Profile from 1.x has none.
            foreach (array_slice($live, 1) as $site_id) {
                $this->assertFileDoesNotExist($this->out . $site_id . '.js');
            }
            $this->build('/*core of the new release*/', '/*chunk*/');
            $this->assertFalse(TrackerBundle::isCurrent($live[0]), 'the new build makes it stale');

            $c->set('base', 'tracker_build', 'an-older-build');
            $this->assertFalse($base->isUpToDate(), 'an older tracker is an update pending');
            $this->assertTrue($base->isSchemaCurrent(), 'and only that: the schema is current');

            // cmd=core-update-schema: published in the run.
            \OWA\Module\Base\Module::$publish_inline = true;
            $this->assertTrue($base->update());

            $this->assertSame(\OWA\Module\Base\Module::requiredTrackerBuild(), (string) $c->get('base', 'tracker_build'));
            $this->assertTrue($base->isUpToDate());

            foreach ($live as $site_id) {
                $this->assertTrue(TrackerBundle::isCurrent($site_id), "$site_id's bundle was republished");
            }
        } finally {
            \OWA\Module\Base\Module::$publish_inline = null;
            $this->restoreTrackerBuild($was);
        }
    }

    /**
     * Put the recorded build back as it was, in the DATABASE as well: update()
     * persists the fixture's hash, and leaving it would make every later test
     * on this install see an update pending.
     */
    private function restoreTrackerBuild($was): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();
        $c->set('base', 'tracker_build', $was);

        if ($was === null || $was === false || $was === '') {
            \OWA\Core\CoreAPI::clearScopedSetting('install', '1', 'base', 'tracker_build');
        } else {
            $c->persistSetting('base', 'tracker_build', $was);
            $c->save();
        }
    }

    /** The same update from the update screen queues the publish: a bundle per Profile is not work for a web request. */
    public function testAnUpdateFromTheScreenQueuesThePublish(): void
    {
        $table = $this->scratchJobQueue();
        $base  = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $c     = \OWA\Core\CoreAPI::configSingleton();
        $was   = $c->get('base', 'tracker_build');
        $live  = TrackerBundle::siteIds();

        try {
            $c->set('base', 'tracker_build', 'an-older-build');
            \OWA\Module\Base\Module::$publish_inline = false;

            $this->assertTrue($base->update());

            $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueued('publish-trackers', 'publish-trackers:all'));
            foreach ($live as $site_id) {
                $this->assertFileDoesNotExist($this->out . $site_id . '.js', 'nothing written in the request');
            }
            $this->assertSame(\OWA\Module\Base\Module::requiredTrackerBuild(), (string) $c->get('base', 'tracker_build'), 'the update is still recorded');
        } finally {
            \OWA\Module\Base\Module::$publish_inline = null;
            $this->dropScratchJobQueue($table);
            $this->restoreTrackerBuild($was);
        }
    }

    /** Taking a bundle down is queued too: the full run removes a Profile that is not live. */
    public function testRemoveQueuesTheFullRunThatTakesTheBundleDown(): void
    {
        $table = $this->scratchJobQueue();

        try {
            TrackerBundle::publish(self::SITE);

            $this->assertNotFalse(TrackerBundle::remove(self::SITE));
            $this->assertFileExists($this->out . self::SITE . '.js', 'nothing removed in the request');
            $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueued('publish-trackers', 'publish-trackers:all'));

            $this->assertSame([self::SITE], TrackerBundle::removeOrphans([]));
            $this->assertFileDoesNotExist($this->out . self::SITE . '.js');
        } finally {
            $this->dropScratchJobQueue($table);
        }
    }

    /** @return string the scratch job table, set for this test */
    private function scratchJobQueue(): string
    {
        $this->requireDb();

        $table = 'owa_job_queue_phpunit_bundles';
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $db->query('DROP TABLE IF EXISTS ' . $table);
        $db->query('CREATE TABLE ' . $table . ' LIKE owa_job_queue');
        \OWA\Module\Base\Classes\JobQueue::$table = $table;

        return $table;
    }

    private function dropScratchJobQueue(string $table): void
    {
        \OWA\Module\Base\Classes\JobQueue::$table = null;
        \OWA\Core\CoreAPI::dbSingleton()->query('DROP TABLE IF EXISTS ' . $table);
    }

    /**
     * A Profile's save queues its bundle, on every server role, and writes
     * nothing: only the cron user writes the bundles (publish-trackers).
     */
    public function testPublishNowQueuesOnEveryRoleAndWritesNothing(): void
    {
        $table = $this->scratchJobQueue();
        $was   = \OWA\Core\CoreAPI::getSetting('base', 'server_role');

        try {
            foreach (\OWA\Core\ServerRole::ALL as $role) {
                \OWA\Core\CoreAPI::setSetting('base', 'server_role', $role);
                \OWA\Core\CoreAPI::dbSingleton()->query('DELETE FROM ' . $table);

                $id = TrackerBundle::publishNow(self::SITE);

                $this->assertNotFalse($id, $role);
                $this->assertFileDoesNotExist($this->out . self::SITE . '.js', $role . ': nothing written');
                $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueued('publish-trackers', 'publish-trackers:' . self::SITE), $role);

                $jobs = \OWA\Module\Base\Classes\JobQueue::listJobs('pending');
                $this->assertCount(1, $jobs, $role);
                $this->assertSame(['site' => self::SITE], json_decode($jobs[0]['params'], true), $role);

                $this->assertSame($id, TrackerBundle::publishNow(self::SITE), $role . ': a second save, the same job');
            }
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'server_role', $was);
            $this->dropScratchJobQueue($table);
        }
    }

    /** A change above one Profile is one queued run, however many saves. */
    public function testWiderChangesQueueOneFullPublish(): void
    {
        $table = $this->scratchJobQueue();

        try {
            $first = TrackerBundle::scheduleFullPublish();
            $this->assertNotFalse($first);
            $this->assertSame($first, TrackerBundle::scheduleFullPublish());
            $this->assertCount(1, \OWA\Module\Base\Classes\JobQueue::listJobs('pending'));
        } finally {
            $this->dropScratchJobQueue($table);
        }
    }

    /** An install-level save queues a publish when it touched a tag setting, and not otherwise. */
    public function testAnInstallLevelTagSettingSaveQueuesAFullPublish(): void
    {
        $table = $this->scratchJobQueue();
        $base  = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $d     = \OWA\Core\CoreAPI::getEventDispatch();
        $saved = function (string $module, array $keys) use ($d) {
            $e = $d->makeEvent('base.install_settings_saved');
            $e->set('module', $module);
            $e->set('keys', $keys);
            return $e;
        };

        try {
            $base->tagSettingsSavedHandler($saved('base', ['anonymize_ips']));
            $base->tagSettingsSavedHandler($saved('domstream', ['tracker_clicks']));
            $this->assertFalse(\OWA\Module\Base\Classes\JobQueue::isQueued('publish-trackers'),
                'not a tag setting, or not that module\'s');

            $base->tagSettingsSavedHandler($saved('base', ['anonymize_ips', 'tracker_clicks']));
            $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueued('publish-trackers', 'publish-trackers:all'));
        } finally {
            $this->dropScratchJobQueue($table);
        }
    }

    /** Only the cron user writes the bundles, so the directory publish-trackers creates is its own. */
    public function testTheBundleDirectoryIsWritableByItsOwnerOnly(): void
    {
        TrackerBundle::$outDir = $this->out . 'nested/tracker/';

        $umask = umask(0);

        try {
            $this->assertTrue(TrackerBundle::publish(self::SITE));
        } finally {
            umask($umask);
        }

        foreach ([$this->out, $this->out . 'nested/', $this->out . 'nested/tracker/'] as $dir) {
            clearstatcache();
            $this->assertSame('0755', sprintf('%04o', fileperms($dir) & 0777), $dir);
        }
    }

    /**
     * Bundles are written to tracker/ in the public directory the install
     * names (public_path, OWA_PUBLIC_PATH), the directory assetsUrl() serves,
     * so the file and its URL are the same tracker/<id>.js.
     *
     * @covers-setting base.public_path
     */
    public function testBundlesAreWrittenUnderThePublicPath(): void
    {
        $was = \OWA\Core\CoreAPI::getSetting('base', 'public_path');

        TrackerBundle::$outDir = null;

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'public_path', $this->root . '/served');

            $this->assertSame($this->root . '/served/tracker/' . self::SITE . '.js', TrackerBundle::path(self::SITE));
            $this->assertSame(TrackerBundle::assetsUrl() . 'tracker/' . self::SITE . '.js', TrackerBundle::url(self::SITE));

            $this->assertTrue(TrackerBundle::publish(self::SITE));
            $this->assertFileExists($this->root . '/served/tracker/' . self::SITE . '.js');

        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'public_path', $was);
        }
    }
}
