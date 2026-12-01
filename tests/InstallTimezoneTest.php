<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/InstallerHarness.php';
require_once __DIR__ . '/BootsWithConstants.php';
require_once __DIR__ . '/CapturesLog.php';
require_once __DIR__ . '/SettingsSingletonSnapshot.php';

/**
 * The reporting timezone is chosen at INSTALL, because changing it later is not
 * retroactive.
 *
 * yyyymmdd and the nine date-part columns (year, month, day, hour, dayofweek,
 * dayofyear, weekofyear...) are derived in the configured timezone and written
 * INTO each fact row at collection time. So a later change re-buckets new rows
 * while history keeps the old boundaries, and nothing on the row records which
 * zone it was derived under -- reports group by yyyymmdd and silently mix the
 * two. The shift can be up to 21 hours, nearly a whole day.
 *
 * Asking at install is the only moment the choice is free.
 *
 * Note this is NOT the same class of problem as a wrong clock: `timestamp` is a
 * unix epoch and timezone-free, and there is no date arithmetic in SQL at all
 * (no NOW(), CURDATE() or FROM_UNIXTIME in any query string), so PHP-derived
 * bounds and stored yyyymmdd always agree with each other. What varies is only
 * WHICH INSTANT counts as midnight.
 */
final class InstallTimezoneTest extends TestCase
{
    use InstallerHarness;
    use BootsWithConstants;
    use CapturesLog;
    use SettingsSingletonSnapshot;

    protected function setUp(): void
    {
        $this->snapshotSettings();
        $this->setUpInstaller();
    }

    protected function tearDown(): void
    {
        $this->restoreSettings();
    }

    /** The wizard's last step, run against the recording installer, with $timezone submitted. */
    private function installWith(string $timezone): void
    {
        $this->installController(\OWA\Module\Base\Controller\InstallBase::class, [
            'domain'        => 'https://example.test',
            'user_id'       => 'owatest-admin',
            'email_address' => 'owatest-admin@example.test',
            'password'      => 'owatest-admin-password',
            'timezone'      => $timezone,
        ])->action();
    }

    private function installForm(): string
    {
        return (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/install_defaults_entry.php'
        );
    }

    /**
     * The timezone field as the settings page RENDERS it.
     *
     * Rendered rather than read from the template: the field is built from the
     * declaration, and rendering goes through the same path the page does.
     */
    private function optionsForm(): string
    {
        return \OWA\Module\Base\Classes\SettingsForm::field( 'base', 'timezone', 'owa_' );
    }

    public function testTheInstallWizardAsksForATimezone(): void
    {
        $this->assertStringContainsString(
            'name="timezone"',
            $this->installForm(),
            'the install wizard must collect a timezone; it defaulted silently to US Pacific'
        );
    }

    /**
     * The field must preselect the CONFIGURED default, not an empty value.
     * 'defaults' is only populated when the form re-renders after a validation
     * error, so an empty fallback on first render would preselect whichever zone
     * sorts first -- silently choosing for the operator, which is the failure
     * this field exists to prevent.
     */
    public function testTheFieldPreselectsTheConfiguredDefaultNotAnEmptyValue(): void
    {
        $form = $this->installForm();

        $this->assertMatchesRegularExpression(
            "/defaults\['timezone'\]\s*\n?\s*\?\?\s*\\\\OWA\\\\Core\\\\CoreAPI::getSetting\(\s*'base',\s*'timezone'\s*\)/",
            $form,
            'the timezone select must fall back to the configured setting'
        );
    }

    /** With the rest of the last step, inside finishInstall(). */
    public function testTheInstallerPersistsTheChosenTimezone(): void
    {
        $this->installWith('Pacific/Chatham');

        $calls = InstallerRecording::$calls;
        $at    = array_search('persistSetting:base.timezone="Pacific\\/Chatham"', $calls, true);

        $this->assertIsInt($at, 'a timezone collected but not persisted is worse than not asking');
        $this->assertGreaterThan(array_search('finishInstall:begin', $calls, true), $at);
        $this->assertLessThan(array_search('finishInstall:end', $calls, true), $at);
    }

    /**
     * It arrives from a form, so it is validated against the real zone list
     * rather than trusted. date_default_timezone_set() on an unknown identifier
     * leaves every later date derivation on the previous default -- which would
     * be the silent wrong-bucket bug this whole change exists to avoid.
     */
    public function testAnUnknownTimezoneIsRefusedRatherThanStored(): void
    {
        $this->assertNotContains('America/Nowhere', \DateTimeZone::listIdentifiers());

        $this->installWith('America/Nowhere');

        $this->assertSame([], $this->recorded('persistSetting:base.timezone'));
        $this->assertNotSame([], $this->recorded('announceInstallComplete'), 'the install itself completes');
    }

    /**
     * The settings page must say so. A user changing it there has no other way
     * to learn that their existing data keeps its old day boundaries.
     */
    public function testTheSettingsPageSaysTheChangeIsNotRetroactive(): void
    {
        $options = $this->optionsForm();

        $this->assertMatchesRegularExpression(
            '/not retroactive/i',
            $options,
            'the timezone setting must warn that a change does not rewrite history'
        );
    }

    /**
     * OWA_TIMEZONE lets a scripted or CLI install declare the zone up front.
     *
     * The CLI installer takes its configuration from owa-config.php and asks for
     * nothing, so a constant is the route there. It WINS over a stored value --
     * see testADeclaredConstantBeatsTheStoredValue below.
     */
    public function testAConfigConstantSuppliesTheTimezone(): void
    {
        $this->assertSame(['base.timezone' => ['value' => 'Pacific/Chatham', 'constant' => 'OWA_TIMEZONE']],
            $this->bootWith(['OWA_TIMEZONE' => 'Pacific/Chatham'], 'base.timezone'));
    }

    /**
     * The zone is the one PHP's date functions run in after the boot, so the
     * day an event is filed under: 23:00 UTC on 29 November is already the
     * 30th in Chatham (UTC+13:45).
     *
     * @covers-setting base.timezone
     */
    public function testTheBootsZoneDecidesAnEventsDay(): void
    {

        $this->assertSame(['zone' => 'Pacific/Chatham', 'yyyymmdd' => '20261130'],
            $this->bootClockWith(['OWA_TIMEZONE' => 'Pacific/Chatham']));
        $this->assertSame(['zone' => 'UTC', 'yyyymmdd' => '20261129'],
            $this->bootClockWith(['OWA_TIMEZONE' => 'UTC']));
    }

    /**
     * A stored zone, with no constant, is the one a boot runs in.
     *
     * @covers-setting base.timezone
     */
    public function testAStoredZoneIsTheOneABootRunsIn(): void
    {

        if (!owa_test_db_available()) {

            $this->markTestSkipped('stores the setting');
        }

        $c = \OWA\Core\CoreAPI::configSingleton();

        if ($c->configFileConstantFor('base', 'timezone')) {

            $this->markTestSkipped('the install\'s owa-config.php sets OWA_TIMEZONE');
        }

        $row = \OWA\Core\CoreAPI::entityFactory('base.setting');
        $row->load($row->makeId('install', '1', 'base', 'timezone'));
        $held = $row->wasPersisted() ? unserialize((string) $row->get('value')) : null;

        try {
            $this->assertTrue((bool) $c->persistSetting('base', 'timezone', 'Pacific/Chatham'));
            $this->assertNotFalse($c->save());

            $this->assertSame(['zone' => 'Pacific/Chatham', 'yyyymmdd' => '20261130'], $this->bootClockWith([]));
        } finally {
            if ($held === null) {

                \OWA\Core\CoreAPI::clearScopedSetting('install', '1', 'base', 'timezone');
            } else {

                $c->persistSetting('base', 'timezone', $held);
                $c->save();
            }
        }
    }

    /**
     * Validated, not trusted. date_default_timezone_set() on an unknown
     * identifier leaves every later derivation on the previous default -- the
     * silent wrong-bucket failure this whole change exists to prevent.
     */
    public function testAnUnrecognisedConstantIsIgnoredRatherThanApplied(): void
    {
        $booted = $this->bootWith(['OWA_TIMEZONE' => 'America/Nowhere'], 'base.timezone')['base.timezone'];

        $this->assertNotSame('America/Nowhere', $booted['value']);
        $this->assertSame('', $booted['constant'], 'an ignored constant governs nothing');
    }

    /**
     * And it is discoverable: a constant nobody documents is a constant nobody
     * uses. The dist config must also say it is a seed, since the surprise
     * otherwise is a config file that plainly disagrees with the running install.
     */
    public function testTheDistConfigDocumentsItAndSaysItWins(): void
    {
        $dist = (string) file_get_contents( \OWA\Core\Env::root() . '/owa-config-dist.php' );

        $this->assertStringContainsString("OWA_TIMEZONE", $dist);
        $this->assertMatchesRegularExpression('/not retroactive/i', $dist);
        $this->assertMatchesRegularExpression('/A constant\s+\*?\s*defined here overrides the stored value/i', $dist);
    }

    /**
     * THE PRECEDENCE RULE. A constant declared in owa-config.php beats a value
     * stored in the database.
     *
     * applyConfigConstants() runs before load(), and load() array_merges the
     * database blob over the top. The options form writes EVERY field on its page
     * rather than only the edited one, so a timezone enters the database the
     * first time anyone saves General Settings for an unrelated reason.
     *
     * Expressed as ABSENCE, like the config-file-only settings: the losing value
     * is removed from the database array before the merge, because a merge is
     * the only thing precedence can be expressed through here.
     */
    public function testADeclaredConstantBeatsTheStoredValue(): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();

        $had = $c->configFileConstantFor( 'base', 'timezone' );
        $c->noteConfigConstant( 'base', 'timezone', 'OWA_TIMEZONE' );

        try {
            $stored = [ 'base' => [ 'timezone' => 'Europe/London', 'other' => 'kept' ] ];
            $result = $c->stripSettingsSuppliedByConstants( $stored );

            $this->assertArrayNotHasKey('timezone', $result['base'],
                'a stored value must not survive a declared constant');
            $this->assertSame('kept', $result['base']['other'],
                'only the declared key is removed');
        } finally {
            if ( $had ) {
                $c->noteConfigConstant( 'base', 'timezone', $had );
            } else {
                $c->forgetConfigConstant( 'base', 'timezone' );
            }
        }
    }

    /**
     * And the whole thing is OPT-IN, which is what makes it safe to change: an
     * installation that declares no constants strips nothing and behaves exactly
     * as it did before. Anything else would silently reset settings on upgrade
     * for every install that had configured them through the UI.
     */
    public function testAnInstallWithNoConstantsIsUnaffected(): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();

        // Simulate an installation that declares none: forget every recorded
        // constant, then put them all back. An install with a config file declares
        // several, so without the forget this would assert nothing.
        $ledger = $c->configConstants();

        foreach ( $ledger as $module => $keys ) {
            foreach ( array_keys( $keys ) as $key ) {
                $c->forgetConfigConstant( $module, $key );
            }
        }

        try {
            $stored = [ 'base' => [ 'timezone' => 'Europe/London' ] ];

            $this->assertSame( $stored, $c->stripSettingsSuppliedByConstants( $stored ) );
        } finally {
            foreach ( $ledger as $module => $keys ) {
                foreach ( $keys as $key => $constant ) {
                    $c->noteConfigConstant( $module, $key, $constant );
                }
            }
        }
    }

    /**
     * A constant-governed setting is NOT editable from the options page, so the
     * form refuses it rather than storing a value that the next boot ignores,
     * and the notice NAMES the constant, because "set in owa-config.php" leaves
     * the operator hunting for which line to change.
     *
     * The field renders disabled, so a browser will not submit it -- this is the
     * server-side guarantee behind that, for a crafted POST or a stale page.
     */
    public function testTheOptionsFormRefusesAConstantGovernedSettingAndNamesTheConstant(): void
    {
        $c = $this->settings();
        $c->noteConfigConstant('base', 'timezone', 'OWA_TIMEZONE');
        $c->set('base', 'timezone', 'Pacific/Chatham');

        $form = new \OWA\Module\Base\Controller\OptionsUpdate(['config' => ['base.timezone' => 'Europe/London']]);

        $log = $this->logDuring(static function () use ($form) {
            $form->action();
        });

        $this->assertSame('Pacific/Chatham', $c->get('base', 'timezone'));
        $this->assertStringContainsString('Refusing to change base.timezone: it is set by OWA_TIMEZONE in owa-config.php.', $log);
    }

    /**
     * The field itself renders read-only and says which constant governs it.
     */
    public function testTheFieldRendersDisabledAndNamesTheConstant(): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();

        $already = $c->configFileConstantFor('base', 'timezone');

        if (!$already) {
            $c->noteConfigConstant('base', 'timezone', 'OWA_TIMEZONE');
        }

        try {
            $form = $this->optionsForm();

            $this->assertStringContainsString('disabled="disabled"', $form,
                'a field a constant supplies must not invite an edit that cannot take effect');

            $this->assertStringContainsString('OWA_TIMEZONE', $form,
                'and it must name the constant, or there is nowhere to go and change it');

            $this->assertMatchesRegularExpression('/Set by/', $form);

        } finally {

            if (!$already) {
                $c->forgetConfigConstant('base', 'timezone');
            }
        }

        /*
         * Not hand-written for this one field: a check in the timezone block
         * alone would let every other setting on the page accept an edit the next
         * boot discards.
         */
        $this->assertStringNotContainsString(
            'configFileConstantFor',
            php_strip_whitespace(\OWA\Core\Env::root() . '/modules/Base/templates/options_general.php'),
            'the check belongs to the renderer, so it applies to every field');
    }

    /**
     * The lookup returns the NAME, not a boolean -- that is what makes the
     * message actionable. Verified against a constant this install really
     * defines.
     */
    public function testTheLookupReturnsTheConstantName(): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();

        /*
         * Driven by whatever this environment actually defines rather than by a
         * named constant. An earlier version asserted OWA_DB_NAME, which every
         * install on the author's box defines and CI does not -- so the test
         * encoded a fact about one machine.
         */
        $ledger = $c->configConstants()['base'] ?? [];

        if ( ! $ledger ) {
            $this->markTestSkipped( 'this environment defines no config constants' );
        }

        foreach ( $ledger as $key => $constant ) {

            $this->assertSame( $constant, $c->configFileConstantFor( 'base', $key ),
                "the lookup must return the NAME recorded for $key" );

            $this->assertTrue( defined( $constant ),
                "$constant is recorded as supplying $key but is not defined" );
        }

        // The negative case is environment-independent.
        $this->assertSame('', $c->configFileConstantFor('base', 'no_such_setting'));
    }

    /**
     * The ledger is populated by a REAL boot, not just by the tests that poke it.
     *
     * The two tests above record a constant through noteConfigConstant(), which exercises the
     * stripper but proves nothing about whether anything ever records into it.
     * This install defines OWA_DB_NAME among others, so after boot the ledger
     * must contain the settings those constants supplied.
     */
    public function testARealBootRecordsWhatTheConstantsSupplied(): void
    {
        $c = \OWA\Core\CoreAPI::configSingleton();

        $this->assertNotEmpty(
            $c->configConstants(),
            'applyConfigConstants() records nothing, so no constant can ever win'
        );

        /*
         * Which constants exist is a property of the environment, not of the
         * code, so assert the SHAPE of the ledger rather than a particular key.
         * Every install that boots has defined at least the database ones.
         */
        $this->assertArrayHasKey( 'base', $c->configConstants() );
        $this->assertNotEmpty( $c->configConstants()['base'] );

        foreach ( $c->configConstants()['base'] as $key => $constant ) {
            $this->assertIsString( $key );
            $this->assertNotSame( '', $constant,
                "$key is recorded with no constant name, which makes the ledger useless" );
        }
    }

    /**
     * ...and load() applies it: a stored timezone does not survive a declared
     * constant, while a stored value no constant governs is merged in.
     */
    public function testLoadKeepsTheConstantsValueOverAStoredOne(): void
    {
        $settings = new class extends \OWA\Module\Base\Classes\Settings {
            /** @var array<string, array<string, mixed>> */
            public $stored = [];

            public function __construct()
            {
            }

            protected function readStoreOfRecord()
            {
                return $this->stored;
            }
        };

        $settings->config = \OWA\Core\CoreAPI::entityFactory('base.configuration');
        $settings->config->set('settings', ['base' => ['timezone' => 'Pacific/Chatham', 'currencyISO3' => 'USD']]);
        $settings->noteConfigConstant('base', 'timezone', 'OWA_TIMEZONE');
        $settings->stored = ['base' => ['timezone' => 'Europe/London', 'currencyISO3' => 'EUR']];

        $settings->load(1);

        $this->assertSame('Pacific/Chatham', $settings->get('base', 'timezone'), 'a stored value must not survive a declared constant');
        $this->assertSame('EUR', $settings->get('base', 'currencyISO3'));
    }

    /**
     * A wizard whose timezone field is governed by a constant.
     *
     * Rendered rather than scanned. The other tests in this file read the
     * template as text, which cannot tell whether a branch is reachable -- and
     * this one has two branches that must not both fire.
     */
    private function renderWizard( string $constant ): string
    {
        $t = new class('base') extends \OWA\Core\Template {
            public $fake_constant = '';
            function configFileConstantFor( $module, $key ) { return $this->fake_constant; }
        };

        $t->fake_constant = $constant;
        $t->set('defaults', []);
        $t->set('db_name', '');
        $t->set_template('install_defaults_entry.php');

        return $t->fetch();
    }

    /**
     * The wizard is reachable with the constant already in force.
     *
     * The installer refuses to overwrite an existing owa-config.php, so an
     * operator who wrote one by hand -- the documented path for a CLI install,
     * and the usual one for a scripted deploy -- arrives at this step with
     * OWA_TIMEZONE already deciding the answer. An editable field there would
     * take a choice that never takes effect.
     */
    public function testTheWizardFieldIsDisabledWhenAConstantSuppliesIt(): void
    {
        $html = $this->renderWizard( 'OWA_TIMEZONE' );

        $this->assertMatchesRegularExpression(
            '/<select name="timezone" id="owa_install_timezone" disabled="disabled">/', $html,
            'the picker must not be editable when a constant decides the value' );

        $this->assertStringContainsString( 'OWA_TIMEZONE', $html,
            'the message has to name the constant, or it is not actionable' );
    }

    /**
     * A disabled control is not submitted, and unlike the options page the
     * installer validates timezone as REQUIRED -- so without a hidden carrier
     * the wizard would refuse to advance.
     */
    public function testTheDisabledFieldStillSubmitsAValue(): void
    {
        $html = $this->renderWizard( 'OWA_TIMEZONE' );

        $this->assertMatchesRegularExpression(
            '/<input type="hidden" name="timezone"\s+value="[^"]+"/', $html,
            'a disabled select posts nothing, and InstallBase requires the field' );
    }

    public function testWithoutAConstantTheFieldIsOrdinary(): void
    {
        $html = $this->renderWizard( '' );

        $this->assertStringContainsString( '<select name="timezone" id="owa_install_timezone">', $html );
        $this->assertStringNotContainsString( 'disabled="disabled"', $html );
        $this->assertStringNotContainsString( 'OWA_TIMEZONE', $html );
        $this->assertStringContainsString( 'not retroactive', $html,
            'the ordinary case keeps the warning that the choice is permanent' );
    }

    /**
     * Both renders must offer the full picker. The conf files assign their
     * arrays into the template scope, so including them with require_once made
     * a second render in the same process produce an EMPTY picker -- silently,
     * with no error and no output.
     */
    public function testThePickerSurvivesASecondRenderInTheSameProcess(): void
    {
        $first  = $this->renderWizard( 'OWA_TIMEZONE' );
        $second = $this->renderWizard( '' );

        $this->assertGreaterThan( 200, substr_count( $first, '<option' ) );
        $this->assertSame(
            substr_count( $first, '<option' ),
            substr_count( $second, '<option' ),
            'a second render must offer the same zones as the first' );
    }

    /**
     * The server-side half. The browser honouring `disabled` is a courtesy;
     * this is the guarantee.
     */
    public function testTheInstallerDoesNotStoreAConstantGovernedTimezone(): void
    {
        $this->settings->constant = 'OWA_TIMEZONE';

        $this->installWith('Pacific/Chatham');

        $this->assertSame([], $this->recorded('persistSetting:base.timezone'));
        $this->assertNotSame([], $this->recorded('announceInstallComplete'), 'the install itself completes');
    }

    /**
     * A first render has no defaults at all.
     *
     * InstallBase sets 'defaults' only in errorAction() -- the re-render after a
     * validation failure -- so every genuine first visit to this step reads keys
     * that are not there. Unguarded, that is a PHP warning per field on every
     * install, and CI turns warnings into failures.
     */
    public function testAFirstRenderWithNoDefaultsRaisesNoWarnings(): void
    {
        $seen = [];

        set_error_handler( static function ( $no, $msg ) use ( &$seen ) {
            $seen[] = $msg;
            return true;
        } );

        try {
            $html = $this->renderWizard( '' );
        } finally {
            restore_error_handler();
        }

        $this->assertSame( [], $seen,
            'the wizard must render cleanly before anything has been submitted' );
        $this->assertGreaterThan( 200, substr_count( $html, '<option' ) );
    }

    /**
     * UTC is selectable.
     *
     * conf/country2Timezones.php is keyed by COUNTRY, and UTC is not a country,
     * so it was absent from both pickers -- 285 zones and no way to choose the
     * one that does not move. For a self-hosted product whose operator may run
     * servers in several regions, that is the omission most likely to matter.
     */
    public function testUtcIsOfferedByThePicker(): void
    {
        // require, not require_once: a second require_once answers true.
        $timezones        = require \OWA\Core\Env::root() . '/conf/country2Timezones.php';
        $countryCode2Name = require \OWA\Core\Env::root() . '/conf/countryCodes2Names.php';

        $offered = [];

        foreach ($timezones as $zones) {
            $offered = array_merge($offered, $zones);
        }

        $this->assertContains('UTC', $offered, 'UTC must be selectable');

        // ...and its group is labelled, or the template renders "unknown - UTC"
        $this->assertArrayHasKey('UTC', $countryCode2Name);
        $this->assertStringContainsString('Coordinated Universal Time', $countryCode2Name['UTC']);

        // a real zone identifier, not just a string in a list
        $this->assertContains('UTC', \DateTimeZone::listIdentifiers());
    }

    /**
     * The guard against this suite passing vacuously: prove the strings it looks
     * for are absent from a form that does NOT have the feature, so a future
     * template rewrite that drops the field actually fails.
     */
    public function testTheAssertionsWouldFailOnAFormWithoutTheField(): void
    {
        $without = "<form method=\"POST\">\n<input name=\"domain\">\n</form>";

        $this->assertStringNotContainsString('name="timezone"', $without);
        $this->assertDoesNotMatchRegularExpression('/not retroactive/i', $without);
    }
}
