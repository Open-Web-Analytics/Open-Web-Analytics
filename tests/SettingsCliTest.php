<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/DeclaresProbeSettings.php';

use OWA\Core\Controller\Cli;
use OWA\Module\Base\Classes\SettingChange;
use OWA\Module\Base\Controller\SettingsCli;
use OWA\Module\Base\Controller\SettingsSetCli;
use OWA\Module\Base\Controller\SettingsUnsetCli;

/**
 * cmd=settings, settings-set and settings-unset, and Classes\SettingChange,
 * which they and the settings screens change a setting through.
 *
 * Writes go to probe settings the test declares, at the install and at an
 * existing Profile and its Property, and are removed again.
 */
final class SettingsCliTest extends CliControllerTestCase
{
    use DeclaresProbeSettings;

    private string $key = '';
    private string $siteId = '';
    private string $propertyId = '';

    /** @var list<string> publish-trackers jobs queued before the test */
    private array $jobsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->key = 'cli_probe_' . substr(md5(uniqid('', true)), 0, 8);

        $this->declareProbe('base', $this->key,
            ['storable' => true, 'type' => 'boolean', 'default' => false, 'scopes' => ['install', 'property', 'profile']]);

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom(\OWA\Core\CoreAPI::entityFactory('base.site')->getTableName());
        $db->selectColumn('site_id, property_id');

        foreach ((array) $db->getAllRows() as $row) {
            if (!empty($row['property_id'])) {
                $this->siteId     = (string) $row['site_id'];
                $this->propertyId = (string) $row['property_id'];
                break;
            }
        }

        $this->jobsBefore = $this->publishJobs();
    }

    protected function tearDown(): void
    {
        if ($this->siteId) {
            \OWA\Core\CoreAPI::clearScopedSetting('profile', $this->siteId, 'base', $this->key);
            \OWA\Core\CoreAPI::clearScopedSetting('property', $this->propertyId, 'base', $this->key);
        }

        $c = \OWA\Core\CoreAPI::configSingleton();
        $c->removeSetting('base', $this->key);
        $c->save();

        foreach (array_diff($this->publishJobs(), $this->jobsBefore) as $id) {
            \OWA\Module\Base\Classes\JobQueue::forget($id);
        }

        $this->forgetProbes();

        parent::tearDown();
    }

    /** @return list<string> ids of the pending publish-trackers jobs */
    private function publishJobs(): array
    {
        $ids = [];

        foreach (\OWA\Module\Base\Classes\JobQueue::listJobs('pending', 500) as $row) {
            if ($row['command'] === 'publish-trackers') {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Params of each pending publish-trackers job. A publish already pending
     * for the same bundles takes a new one in (enqueueJob()'s dedupe key), so
     * an earlier test's job counts.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingPublishes(): array
    {
        $out = [];

        foreach (\OWA\Module\Base\Classes\JobQueue::listJobs('pending', 500) as $row) {
            if ($row['command'] === 'publish-trackers') {
                $out[] = (array) json_decode((string) $row['params'], true);
            }
        }

        return $out;
    }

    private function skipUnlessParented(): void
    {
        if (!$this->siteId) {
            $this->markTestSkipped('Needs a Profile with a Property.');
        }
    }

    /** @return array{out: string, outcome: array{outcome: string, message: string, final: bool}} */
    private function runSettings(string $class, array $params): array
    {
        $stream = fopen('php://memory', 'w+');
        $was    = Cli::$output_stream;
        Cli::$output_stream = $stream;

        try {
            $cli = new $class($params);
            $cli->doAction();
        } finally {
            Cli::$output_stream = $was;
        }

        rewind($stream);

        return ['out' => (string) stream_get_contents($stream), 'outcome' => $cli->getCliOutcome()];
    }

    private function scoped(string $type, string $id)
    {
        \OWA\Core\CoreAPI::settingCacheFlush();

        return \OWA\Core\CoreAPI::getScopedSettingRow($type, $id, 'base', $this->key);
    }

    public function testTheThreeCommandsAreRegistered(): void
    {
        $s = \OWA\Core\CoreAPI::serviceSingleton();

        foreach (['settings' => SettingsCli::class, 'settings-set' => SettingsSetCli::class,
                  'settings-unset' => SettingsUnsetCli::class] as $command => $class) {
            $action = (string) $this->commandClass($command);
            $this->assertSame($class, $s->getMapValue('actions', $action)['class_name'] ?? null, $command);
        }
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'a constant'            => ['base', 'db_host', 'install', 'it is set by OWA_DB_HOST in owa-config.php'];
        yield 'database state'        => ['base', 'schema_version', 'install', 'OWA keeps it itself'];
        yield 'internal'              => ['base', 'install_complete', 'install', 'OWA keeps it itself'];
        yield 'an internal record'    => ['base', 'auto_update_problem', 'install', 'OWA keeps it itself'];
        yield 'undeclared'            => ['base', 'owa_no_such_setting', 'install', 'no module declares it'];
        yield 'static'                => ['base', 'login_throttle_window', 'install', 'it is set only in owa-config.php'];
        yield 'a level it lacks'      => ['base', 'timezone', 'profile', 'it can be set only for the install'];
        yield 'one of its two levels' => ['base', 'tracker_cookie_domain', 'profile', 'it can be set only for the install or a Property'];
    }

    /** @dataProvider refusals */
    public function testWhatCannotBeSetIsRefusedWithTheReason(string $module, string $key, string $scope, string $why): void
    {
        $this->assertSame($why, SettingChange::refusal($module, $key, $scope));
    }

    public function testWhatTheScreensSetIsNotRefused(): void
    {
        $this->assertNull(SettingChange::refusal('base', 'anonymize_ips'));
        $this->assertNull(SettingChange::refusal('base', 'anonymize_ips', 'profile'));
        $this->assertNull(SettingChange::refusal('base', 'tracker_clicks', 'property'));
    }

    public function testSetAndUnsetAtTheInstall(): void
    {
        $name = 'base.' . $this->key;

        $r = $this->runSettings(SettingsSetCli::class, ['setting' => $name, 'value' => 'yes']);

        $this->assertSame('ok', $r['outcome']['outcome'], $r['outcome']['message']);
        $this->assertSame("$name for the install: true (the install), was false (the default).\n", $r['out']);
        $this->assertTrue(\OWA\Core\CoreAPI::getSetting('base', $this->key));
        $this->assertSame(true, $this->scoped('install', '1'), 'stored as a boolean');

        $r = $this->runSettings(SettingsUnsetCli::class, ['setting' => $name]);

        $this->assertSame("$name for the install: false (the default), was true (the install).\n", $r['out']);
        $this->assertNull($this->scoped('install', '1'));

        $r = $this->runSettings(SettingsUnsetCli::class, ['setting' => $name]);

        $this->assertSame('ok', $r['outcome']['outcome']);
        $this->assertSame("$name for the install: nothing was stored there. It is false (the default).\n", $r['out']);
    }

    /** A Profile's own value, then its Property's reaching it once the Profile's is removed. */
    public function testSetAndUnsetAtAProfileAndItsProperty(): void
    {
        $this->skipUnlessParented();

        $name = 'base.' . $this->key;

        $r = $this->runSettings(SettingsSetCli::class, ['setting' => $name, 'value' => 'true', 'profile' => $this->siteId]);

        $this->assertSame("$name for Profile {$this->siteId}: true (this Profile), was false (the default).\n", $r['out']);
        $this->assertSame(true, $this->scoped('profile', $this->siteId));

        $this->runSettings(SettingsSetCli::class, ['setting' => $name, 'value' => '0', 'property' => $this->propertyId]);

        $this->assertSame(false, $this->scoped('property', $this->propertyId), 'false is stored at a level, not pruned as the default');

        $r = $this->runSettings(SettingsUnsetCli::class, ['setting' => $name, 'profile' => $this->siteId]);

        $this->assertSame("$name for Profile {$this->siteId}: false (its Property), was true (this Profile).\n", $r['out']);
        $this->assertNull($this->scoped('profile', $this->siteId));

        $r = $this->runSettings(SettingsCli::class, ['profile' => $this->siteId]);

        $this->assertMatchesRegularExpression('/^Settings for Profile ' . preg_quote($this->siteId, '/') . ': \d+\.$/m', $r['out']);
        $this->assertMatchesRegularExpression('/^  base\.anonymize_ips +(true|false) +/m', $r['out']);
        $this->assertStringNotContainsString('base.timezone', $r['out'], 'a Profile lists only what a Profile can hold');
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusedCommandLines(): iterable
    {
        yield 'not a boolean'   => [['setting' => 'base.anonymize_ips', 'value' => 'maybe'], 'base.anonymize_ips was not set: it takes 1, true, yes, or 0, false, no.'];
        yield 'not an option'   => [['setting' => 'base.spam_detection', 'value' => 'loose'], 'base.spam_detection was not set: Spam Detection is one of normal, strict.'];
        yield 'not a timezone'  => [['setting' => 'base.timezone', 'value' => 'Mars/Olympus'], 'base.timezone was not set: Reporting Timezone is a timezone, such as America/New_York.'];
        yield 'out of range'    => [['setting' => 'base.attribution_lookback_days', 'value' => '9999'], 'base.attribution_lookback_days was not set: Attribution lookback (days) is a whole number from 0 to 365.'];
        yield 'a constant'      => [['setting' => 'base.db_host', 'value' => 'x'], 'base.db_host was not set: it is set by OWA_DB_HOST in owa-config.php.'];
        yield 'both levels'     => [['setting' => 'base.anonymize_ips', 'value' => '1', 'profile' => 'p', 'property' => '1'], 'Give profile= or property=, not both.'];
    }

    /** @dataProvider refusedCommandLines */
    public function testARefusedChangeExits2AndSaysWhy(array $params, string $message): void
    {
        if (isset($params['profile'])) {
            $this->skipUnlessParented();
            $params['profile']  = $this->siteId;
            $params['property'] = $this->propertyId;
        }

        $was = \OWA\Core\CoreAPI::getSetting('base', substr($params['setting'], 5));

        $r = $this->runSettings(SettingsSetCli::class, $params);

        $this->assertSame('failed', $r['outcome']['outcome']);
        $this->assertSame($message, $r['outcome']['message']);
        $this->assertSame(Cli::EXIT_USAGE, Cli::$exit_code);
        $this->assertSame($was, \OWA\Core\CoreAPI::getSetting('base', substr($params['setting'], 5)), 'nothing changed');
    }

    public function testAnUnsetOfASettingThatCannotBeStoredIsRefused(): void
    {
        $r = $this->runSettings(SettingsUnsetCli::class, ['setting' => 'base.schema_version']);

        $this->assertSame('base.schema_version was not removed: OWA keeps it itself.', $r['outcome']['message']);
        $this->assertSame(Cli::EXIT_USAGE, Cli::$exit_code);
    }

    public function testTheListingNamesWhereEachValueComesFromAndHidesCredentials(): void
    {
        $r = $this->runSettings(SettingsCli::class, ['module' => 'base']);

        $this->assertMatchesRegularExpression('/^Settings for the install: \d+\.$/m', $r['out']);
        $this->assertMatchesRegularExpression('/^  base\.timezone +\S+ +(the default|the install|OWA_TIMEZONE in owa-config\.php)$/m', $r['out']);
        $this->assertStringNotContainsString('base.schema_version', $r['out'], 'OWA\'s own records are not listed');
        $this->assertStringNotContainsString('maxmind_geoip.', $r['out'], 'module= lists one module');

        $shown = new ReflectionMethod(SettingsCli::class, 'shown');
        $cli   = new SettingsCli([]);

        $this->assertSame('(set, not shown)', $shown->invoke($cli, ['credential' => true, 'type' => 'text'], 'a-licence-key'));
        $this->assertSame('(empty)', $shown->invoke($cli, ['credential' => true, 'type' => 'text'], ''));
        $this->assertSame('(set, not shown)', $shown->invoke($cli, ['secret' => true], 'hunter2'));
        $this->assertSame('false', $shown->invoke($cli, ['type' => 'boolean'], '0'));
        $this->assertSame('(empty)', $shown->invoke($cli, ['type' => 'text'], false));
        $this->assertSame('a, b', $shown->invoke($cli, ['default' => []], ['a', 'b']));
    }

    public function testAListSettingIsTypedAsAList(): void
    {
        $typed = new ReflectionMethod(SettingsCli::class, 'typedValue');
        $cli   = new SettingsCli([]);

        $this->assertSame(['index.html', 'index.php'], $typed->invoke($cli, ['default' => ['x']], ' index.html, , index.php '));
        $this->assertSame(false, $typed->invoke($cli, ['default' => true], 'no'));
        $this->assertSame('5', $typed->invoke($cli, ['type' => 'integer'], '5'));
    }

    /** A row instance-info reports as ignored is removed by settings-unset, and named in its advice. */
    public function testAnIgnoredRowIsRemoved(): void
    {
        $orphan = 'owa_orphan_' . substr(md5(uniqid('', true)), 0, 8);
        $entity = \OWA\Core\CoreAPI::entityFactory('base.setting');
        $id     = $entity->makeId('install', \OWA\Module\Base\Classes\Settings::INSTALL_SCOPE_ID, 'base', $orphan);

        foreach (['id' => $id, 'scope_type' => 'install', 'scope_id' => \OWA\Module\Base\Classes\Settings::INSTALL_SCOPE_ID,
                  'module' => 'base', 'name' => $orphan, 'value' => serialize('x'), 'autoload' => 1, 'creation_date' => time()] as $k => $v) {
            $entity->set($k, $v);
        }

        $this->assertTrue((bool) $entity->create());

        try {
            \OWA\Core\CoreAPI::settingCacheFlush();
            $this->assertTrue(SettingChange::ignoredRow('base', $orphan));
            $this->assertNull(SettingChange::clearRefusal('base', $orphan));
            $this->assertSame('no module declares it', SettingChange::refusal('base', $orphan), 'still not settable');

            $info = new \OWA\Module\Base\Controller\InstanceInfoCli([]);
            $rows = implode("\n", (array) (new ReflectionMethod($info, 'settings'))->invoke($info));
            $this->assertStringContainsString("cmd=settings-unset\n", preg_replace('/\s+/', "\n", $rows) . "\n");
            $this->assertStringContainsString("setting=base.$orphan,", preg_replace('/\s+/', ' ', $rows));

            $r = $this->runSettings(SettingsUnsetCli::class, ['setting' => "base.$orphan"]);

            $this->assertSame("base.$orphan: removed the value stored for the install, which OWA ignored (no module declares it).\n", $r['out']);
            \OWA\Core\CoreAPI::settingCacheFlush();
            $this->assertNull(\OWA\Core\CoreAPI::getScopedSettingRow('install', \OWA\Module\Base\Classes\Settings::INSTALL_SCOPE_ID, 'base', $orphan));
            $this->assertFalse(SettingChange::ignoredRow('base', $orphan));
        } finally {
            $entity->delete($id);
        }
    }

    /** A tag setting republishes what it reaches, as the screens do; another setting does not. */
    public function testATagSettingRepublishesTheBundlesItReaches(): void
    {
        $this->skipUnlessParented();

        $this->assertTrue(SettingChange::touchesTrackingTag('base', ['tracker_clicks']));
        $this->assertFalse(SettingChange::touchesTrackingTag('base', ['anonymize_ips']));
        $this->assertFalse(SettingChange::touchesTrackingTag('domstream', ['tracker_clicks']));

        $before = $this->pendingPublishes();

        SettingChange::followUp('profile', $this->siteId, 'base', ['anonymize_ips']);
        $this->assertSame($before, $this->pendingPublishes());

        SettingChange::followUp('profile', $this->siteId, 'base', ['tracker_clicks']);
        $this->assertContains(['site' => $this->siteId], $this->pendingPublishes(), 'the Profile\'s bundle');

        SettingChange::followUp('property', $this->propertyId, 'base', ['tracker_clicks']);
        $this->assertContains([], $this->pendingPublishes(), 'every bundle');
    }

    /** Install-wide, each module hears which of its settings were saved. */
    public function testAnInstallChangeTellsTheModule(): void
    {
        // The dispatcher has no detach: the observer stops listening instead.
        $heard = new class {
            public bool $on = true;
            public array $events = [];
            public function handle($event) {
                if ($this->on) {
                    $this->events[] = [$event->get('module'), $event->get('keys')];
                }
                return OWA_EHS_EVENT_HANDLED;
            }
        };

        \OWA\Core\CoreAPI::getEventDispatch()->attach('base.install_settings_saved', [$heard, 'handle']);

        try {
            $this->assertNull(SettingChange::set('base', $this->key, true));
        } finally {
            $heard->on = false;
        }

        $this->assertSame([['base', [$this->key]]], $heard->events);
    }
}
