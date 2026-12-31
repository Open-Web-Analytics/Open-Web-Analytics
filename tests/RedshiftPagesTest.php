<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/AsAdministrator.php';

use OWA\Core\CoreAPI;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * The Redshift page: its settings, and the list of Properties with a switch
 * each, which OptionsRedshiftUpdate saves.
 *
 * The page is asserted on the render, as MaxmindOptionsPageTest explains: a
 * template that fails renders as nothing.
 */
final class RedshiftPagesTest extends TestCase
{
    use AsAdministrator;

    private const ALPHA = '7798000000000001';
    private const BETA  = '7798000000000002';

    /** @var array<string, mixed> */
    private static $listeners;

    public static function setUpBeforeClass(): void
    {
        self::$listeners = CoreAPI::getEventDispatch()->listenersByFilterType;

        // As boot does for an active module.
        CoreAPI::moduleClassFactory('redshift', 'Module')->registerFilters();

        if (!owa_test_db_available()) {
            return;
        }

        foreach ([self::ALPHA => 'Alpha store fixture', self::BETA => 'Beta store fixture'] as $id => $name) {
            owa_test_remove_property($id);

            $property = CoreAPI::entityFactory('base.property');
            $property->setProperties([
                'id'            => $id,
                'name'          => $name,
                'domain'        => owa_test_property_domain($id),
                'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
                'creation_date' => time(),
            ]);

            if (!$property->create()) {
                throw new \RuntimeException('seeding owa_property failed');
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        CoreAPI::getEventDispatch()->listenersByFilterType = self::$listeners;

        if (owa_test_db_available()) {
            owa_test_remove_property(self::ALPHA);
            owa_test_remove_property(self::BETA);
        }
    }

    protected function setUp(): void
    {
        CoreAPI::setSetting('redshift', 'cube_active', false);
    }

    protected function tearDown(): void
    {
        CoreAPI::setSetting('redshift', 'cube_active', false);

        if (owa_test_db_available()) {
            foreach ([self::ALPHA, self::BETA] as $id) {
                foreach ([['redshift', 'cube_active'], ['base', 'cube_default_store'], ['base', 'cube_mysql_active']] as [$m, $k]) {
                    CoreAPI::clearScopedSetting('property', $id, $m, $k);
                }
            }
        }
    }

    private function render(array $overrides = []): string
    {
        $template = new \OWA\Core\Template('redshift');
        $template->setTemplateFile('redshift', 'options_redshift.php');

        $data = array_merge([
            'settings_fieldsets'  => owa_test_page_fieldsets('redshift.optionsRedshift', \OWA\Module\Redshift\Module::class),
            'problem'             => '',
            'credential_source'   => \OWA\Core\Aws::credentialSource(),
            'data_api_policy'     => '{"Action": ["redshift-data:ExecuteStatement"]}',
            'check'               => null,
            'check_labels'        => \OWA\Module\Redshift\Classes\RedshiftCheck::labels(),
            'redshift_type'       => 'serverless',
            'properties'          => [],
            'every_property'      => false,
            'default_all'         => false,
            'settings_page_title' => 'Amazon Redshift',
        ], $overrides);

        foreach ($data as $key => $value) {
            $template->set($key, $value);
        }

        return (string) $template->fetch();
    }

    /**
     * Serverless or a provisioned cluster: each type's own fields are shown
     * only while it is chosen, and the page points to the provision command.
     */
    public function testTheTypeChoiceShowsOnlyThatTypesFields(): void
    {
        $html = $this->render();

        $this->assertMatchesRegularExpression('/<select name="redshiftType" id="owa_redshift_type">\s*<option value="serverless" selected>Redshift Serverless<\/option>\s*<option value="cluster">Provisioned cluster<\/option>/', $html);
        $this->assertMatchesRegularExpression('/<div data-owa-shown-when="owa_redshift_type=serverless">\s*<div class="setting" id="workgroup"/', $html);
        $this->assertMatchesRegularExpression('/<div data-owa-shown-when="owa_redshift_type=cluster" hidden>\s*<div class="setting" id="cluster"/', $html);
        $this->assertMatchesRegularExpression('/<div data-owa-shown-when="owa_redshift_type=cluster" hidden>\s*<div class="setting" id="db_user"/', $html);
        $this->assertStringContainsString('config[redshift.secret_arn]', $html, 'one login, for both types');
        $this->assertStringContainsString('<code>php cli.php cmd=redshift-provision</code>', $html);
        $this->assertStringContainsString('or takes a workgroup or cluster you have; sets up the S3 bucket Redshift loads reporting data from', $html);

        $cluster = $this->render(['redshift_type' => 'cluster']);
        $this->assertMatchesRegularExpression('/<div data-owa-shown-when="owa_redshift_type=serverless" hidden>\s*<div class="setting" id="workgroup"/', $cluster);
        $this->assertMatchesRegularExpression('/<div data-owa-shown-when="owa_redshift_type=cluster">\s*<div class="setting" id="cluster"/', $cluster);
    }

    /** The page's type comes from a refused post, else from whether a cluster is set. */
    public function testThePageTypeFollowsTheSettings(): void
    {
        $type = new ReflectionMethod(\OWA\Module\Redshift\Controller\OptionsRedshift::class, 'type');
        $was  = CoreAPI::getSetting('redshift', 'cluster');

        try {
            CoreAPI::setSetting('redshift', 'cluster', '');
            $this->assertSame('serverless', $type->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshift([])));

            CoreAPI::setSetting('redshift', 'cluster', 'owa-example-cluster');
            $this->assertSame('cluster', $type->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshift([])));
            $this->assertSame('serverless', $type->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshift(['redshiftType' => 'serverless'])));
        } finally {
            CoreAPI::setSetting('redshift', 'cluster', $was);
        }
    }

    /** Saving as one type empties the settings only the other uses, which its hidden fields still post. */
    public function testSavingAsOneTypeClearsTheOthersSettings(): void
    {
        $clear = new ReflectionMethod(\OWA\Module\Redshift\Controller\OptionsRedshiftUpdate::class, 'clearOtherType');
        $posted = ['redshift.workgroup' => 'owa-reports', 'redshift.cluster' => 'old-cluster', 'redshift.db_user' => 'owa_user',
            'redshift.database' => 'owa'];

        $c = new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['redshiftType' => 'serverless', 'config' => $posted]);
        $clear->invoke($c);
        $this->assertSame(['redshift.workgroup' => 'owa-reports', 'redshift.cluster' => '', 'redshift.db_user' => '',
            'redshift.database' => 'owa'], $c->getParam('config'));

        $c = new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['redshiftType' => 'cluster', 'config' => $posted]);
        $clear->invoke($c);
        $this->assertSame(['redshift.workgroup' => '', 'redshift.cluster' => 'old-cluster', 'redshift.db_user' => 'owa_user',
            'redshift.database' => 'owa'], $c->getParam('config'));

        $c = new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['config' => $posted]);
        $clear->invoke($c);
        $this->assertSame($posted, $c->getParam('config'), 'no type posted: nothing cleared');
    }

    public function testThePageHasEveryFieldAndSavesToTheModule(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('class="panel_headline">Amazon Redshift<', $html);

        foreach (['workgroup', 'cluster', 'database', 'region', 'secret_arn', 'db_user', 'cube_active'] as $name) {
            $this->assertStringContainsString("config[redshift.$name]", $html);
        }

        $this->assertStringContainsString('value="redshift.optionsRedshiftUpdate"', $html);
        $this->assertStringContainsString('name="module" value="redshift"', $html);
    }

    public function testItShowsThePolicyAndNotHowDaysAreLoaded(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('never stored', $html);
        $this->assertStringContainsString('the Data API, the logins and the reporting data files in S3', $html);
        $this->assertStringContainsString('redshift-data:ExecuteStatement', $html);
        $this->assertStringNotContainsString('How days are loaded', $html);
        $this->assertStringNotContainsString('By INSERT', $html);
        $this->assertStringNotContainsString('COPY role', $html);
    }

    public function testAnIncompleteConnectionIsNamedAndNotChecked(): void
    {
        $html = $this->render(['problem' => 'no database is set on the Redshift page.']);

        $this->assertStringContainsString('Nothing is written to or read from Redshift: no database is set on the Redshift page.', $html);
        $this->assertMatchesRegularExpression('/data-ui="redshift:problem"><span class="owa-pill owa-pill--problem">Not configured</', $html);
        $this->assertStringNotContainsString('redshift.checkQueue', $html);
        $this->assertStringContainsString('value="redshift.checkQueue"', $this->render());
    }

    /** Ready, or Not ready with what each failed step needs and which steps wait on them. */
    public function testItShowsTheLastCheck(): void
    {
        $this->assertStringContainsString('Not checked yet.', $this->render());
        $this->assertStringContainsString('>Check access</button>', $this->render());

        $steps = array_fill_keys(\OWA\Module\Redshift\Classes\RedshiftCheck::STEPS, ['ok' => true, 'detail' => '']);

        $ready = $this->render(['check' => ['ok' => true, 'error' => null, 'load' => 'copy', 'at' => 1700000000, 'steps' => $steps]]);
        $this->assertMatchesRegularExpression('/data-ui="redshift:can-access"><span class="owa-pill">Can access<\/span>\s*Checked 14 Nov 2023 22:13 UTC: OWA logs in to the database/', $ready);
        $this->assertStringNotContainsString('redshift:needs', $ready);

        $steps['collation'] = ['ok' => false, 'detail' => 'The database owa tells <text> apart by case.'];
        $steps['s3_files']  = ['ok' => false, 'detail' => 'OWA could not write s3://b/owa/redshift/check/x.'];
        $steps['create']    = ['ok' => null, 'detail' => ''];
        $steps['load']      = ['ok' => null, 'detail' => ''];

        $failed = $this->render(['check' => ['ok' => false, 'error' => 'x', 'load' => 'copy', 'at' => 1700000000, 'steps' => $steps]]);
        $this->assertStringContainsString('>Cannot access</span>', $failed);
        $this->assertStringContainsString('Checked 14 Nov 2023 22:13 UTC. What is needed:', $failed);
        $this->assertStringContainsString('<strong>The database compares text without regard to case:</strong> The database owa tells &lt;text&gt; apart by case.', $failed, 'escaped');
        $this->assertStringContainsString('data-ui="redshift:need-s3_files"', $failed);
        $this->assertStringNotContainsString('data-ui="redshift:need-login"', $failed, 'passed');
        $this->assertStringContainsString('Checked once those are fixed: OWA creates tables; OWA loads a day and reads it back.', $failed);
    }

    /**
     * Each row is the Override pattern: the value it inherits from Redshift
     * reporting store for every Property, with an Override switch; its names and ids
     * are its own, and its cell follows the install's control on the page.
     */
    public function testEachPropertyRowInheritsTheInstallSwitchWithAnOverrideSwitch(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped setting rows');
        }

        CoreAPI::setSetting('redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', false);

        $html = $this->render(['every_property' => true, 'properties' => [
            ['id' => self::ALPHA, 'name' => 'Alpha <site>', 'domain' => 'alpha.example', 'active' => true, 'posted' => null],
            ['id' => self::BETA, 'name' => 'Beta', 'domain' => '', 'active' => false, 'posted' => null],
        ]]);

        $alpha = 'owa-setting-redshift-cube_active-p' . self::ALPHA . '_';
        $beta  = 'owa-setting-redshift-cube_active-p' . self::BETA . '_';

        $this->assertStringContainsString('Alpha &lt;site&gt;', $html, 'escaped');
        $this->assertSame(2, substr_count($html, 'data-owa-inherits-from="owa-setting-redshift-cube_active"'));
        $this->assertMatchesRegularExpression('#<output[^>]*id="' . $alpha . '-inherited"[^>]*>On</output>#', $html, 'Alpha inherits On');
        $this->assertMatchesRegularExpression('#name="p' . self::ALPHA . '_override\[redshift\.cube_active\]"(?![^>]*checked)#', $html);
        $this->assertMatchesRegularExpression('#name="p' . self::BETA . '_override\[redshift\.cube_active\]"[^>]*checked#', $html, 'Beta overrides');
        $this->assertMatchesRegularExpression('#<select name="p' . self::BETA . '_config\[redshift\.cube_active\]"[^>]*id="' . $beta . '"#', $html);
        $this->assertStringContainsString('aria-label="Redshift reporting store: Beta"', $html);
        $this->assertStringContainsString('name="redshiftRows[]" value="' . self::ALPHA . '"', $html);
        $properties = substr($html, (int) strpos($html, 'id="redshift.properties"'));
        $properties = substr($properties, 0, (int) strpos($properties, '</fieldset>'));

        $this->assertStringNotContainsString('Reports read from', $properties);
        $this->assertStringNotContainsString('MySQL', $properties);
    }

    public function testThePropertiesAreListedWithWhetherTheyHaveARedshiftStore(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads owa_property');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);

        $rows = array_column(\OWA\Module\Redshift\Controller\OptionsRedshift::properties(), null, 'id');

        $this->assertSame(['name' => 'Alpha store fixture', 'active' => false], array_intersect_key($rows[self::ALPHA], array_flip(['name', 'active'])));
        $this->assertTrue($rows[self::BETA]['active']);
    }

    /**
     * @covers-setting redshift.cube_active
     */
    public function testARowWithItsSwitchOnStoresItsValueAndOffStoresNothing(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', false);

        $save = $this->save(['redshiftRows' => [self::ALPHA, self::BETA]]
            + self::row(self::ALPHA, true, '1') + self::row(self::BETA, false));

        $this->assertSame([], $save['errors']);
        $this->assertTrue(Redshift::activeFor(self::ALPHA));
        $this->assertNull(CoreAPI::getScopedSettingRow('property', self::BETA, 'redshift', 'cube_active'), 'inherits again');

        CoreAPI::setSetting('redshift', 'cube_active', true);

        $this->assertTrue(Redshift::activeFor(self::BETA), 'follows Redshift reporting store for every Property');
    }

    public function testARowTheSaveDidNotSendIsLeftAsItWas(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);

        $this->assertSame([], $this->save(['redshiftRows' => [self::ALPHA]] + self::row(self::ALPHA, false))['errors']);
        $this->assertTrue((bool) CoreAPI::getScopedSettingRow('property', self::BETA, 'redshift', 'cube_active'));
    }

    public function testAPropertyReadingFromRedshiftCannotBeSwitchedOff(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_default_store', 'redshift');

        $errors = $this->save(['redshiftRows' => [self::ALPHA]] + self::row(self::ALPHA, true, '0'), false)['errors'];

        $this->assertSame('These Properties would read their reports from Redshift with no Redshift reporting store: Alpha store fixture. '
            . 'Turn their Redshift reporting store on, or turn off Read every Property\'s reports from Redshift.', $errors['redshiftProperty'] ?? null);

        // Nor by turning every Property off while it inherits it.
        CoreAPI::clearScopedSetting('property', self::ALPHA, 'redshift', 'cube_active');
        CoreAPI::setSetting('redshift', 'cube_active', true);

        $this->assertNotSame([], $this->save(['config' => ['redshift.cube_active' => '0']], false)['errors']);
    }

    public function testReadEveryPropertysReportsFromRedshiftNeedsKeepEveryPropertyOn(): void
    {
        $off = $this->render(['default_all' => true]);

        $this->assertMatchesRegularExpression('/<select name="redshiftDefault"[^>]*data-owa-enabled-when="owa-setting-redshift-cube_active=1"[^>]*disabled>\s*<option value="0" selected>Off/', $off);

        $on = $this->render(['every_property' => true, 'default_all' => true]);

        $this->assertMatchesRegularExpression('/<select name="redshiftDefault"[^>]*=1">/', $on, 'enabled');
        $this->assertMatchesRegularExpression('/<option value="1" selected>On<\/option>/', $on);

        $errors = $this->save(['redshiftDefault' => '1', 'config' => ['redshift.cube_active' => '0']], false)['errors'];

        $this->assertSame('Reading every Property\'s reports from Redshift needs Redshift reporting store for every Property on.', $errors['redshiftDefault'] ?? null);
    }

    /**
     * Every Property that does not choose its own default follows it, so each
     * of those must have a Redshift reporting store; one that chose its own does not.
     *
     * @covers-setting base.cube_default_store
     */
    public function testRedshiftAsEveryPropertysDefaultNeedsEachOfThemToHaveARedshiftStore(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped setting rows');
        }

        $was = CoreAPI::getSetting('base', 'cube_default_store');

        try {
            CoreAPI::setSetting('base', 'cube_default_store', 'mysql');
            CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

            CoreAPI::setSetting('redshift', 'cube_active', true);
            CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', false);

            $errors = $this->save(['redshiftDefault' => '1'], false)['errors'];

            $this->assertStringContainsString('Beta store fixture', $errors['redshiftProperty'] ?? '');
            $this->assertStringNotContainsString('Alpha store fixture', $errors['redshiftProperty'] ?? '');

            CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_default_store', 'mysql');

            $errors = $this->save(['redshiftDefault' => '1'], false)['errors'];
            $this->assertStringNotContainsString('store fixture', $errors['redshiftProperty'] ?? '', 'Beta chose its own');

            $after = new ReflectionMethod(\OWA\Module\Redshift\Controller\OptionsRedshiftUpdate::class, 'installDefaultAfter');

            $this->assertSame('redshift', $after->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['redshiftDefault' => '1'])));
            $this->assertSame('mysql', $after->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['redshiftDefault' => '0'])));
            $this->assertSame('mysql', $after->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate([])), 'not posted: as it was');

            CoreAPI::setSetting('base', 'cube_default_store', 'redshift');
            $this->assertSame('mysql', $after->invoke(new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate(['redshiftDefault' => '0'])));
        } finally {
            CoreAPI::setSetting('base', 'cube_default_store', $was);
        }
    }

    public function testAPropertyWhoseOnlyStoreIsRedshiftCannotBeSwitchedOff(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_mysql_active', false);

        $errors = $this->save(['redshiftRows' => [self::BETA]] + self::row(self::BETA, true, '0'), false)['errors'];

        $this->assertSame(['redshiftNoStore' => 'These Properties would have no reporting store: Beta store fixture. '
            . 'Turn their MySQL reporting store on first.'], $errors);
    }

    public function testTheCubeScreenListsEachOfThePropertysReportingStores(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped settings');
        }

        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

        $template = new \OWA\Core\Template('base');
        $template->setTemplateFile('base', 'cube_status_detail.php');
        $template->set('cube', \OWA\Module\Base\Classes\Cube\Status::detail(self::ALPHA));

        $html = (string) $template->fetch();

        $this->assertStringContainsString('data-ui="cube:stores"', $html);
        $this->assertMatchesRegularExpression('/data-ui="cube:store-mysql">.*?MySQL \(default\)/s', $html);
        $this->assertMatchesRegularExpression('/data-ui="cube:store-redshift">.*?Cannot be reached, so nothing is built here\./s', $html);
    }

    /**
     * Deactivating the module is refused while Redshift is a Property's own
     * default store, naming each, and while it is every Property's.
     *
     * @covers-setting base.cube_default_store
     */
    public function testDeactivationIsRefusedWhileRedshiftIsADefaultStore(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped setting rows');
        }

        $module = CoreAPI::moduleClassFactory('redshift', 'Module');
        $was    = CoreAPI::getSetting('base', 'cube_default_store');
        $active = CoreAPI::getSetting('redshift', 'is_active');

        try {
            CoreAPI::setSetting('base', 'cube_default_store', 'mysql');
            $this->assertSame('', $module->deactivationRefusal());

            CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);
            CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_default_store', 'redshift');

            $this->assertSame('Amazon Redshift is the default store of Property Alpha store fixture (' . self::ALPHA . '). '
                . 'Make another store its default, on its Reporting Storage screen, first.', $module->deactivationRefusal());

            CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);
            CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_mysql_active', false);
            CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_default_store', 'redshift');

            $this->assertSame('Amazon Redshift is the default store of these Properties: Alpha store fixture (' . self::ALPHA . '), '
                . 'Beta store fixture (' . self::BETA . '). Make another store the default of each, on its Reporting Storage screen, first.',
                $module->deactivationRefusal());

            CoreAPI::clearScopedSetting('property', self::ALPHA, 'base', 'cube_default_store');
            CoreAPI::clearScopedSetting('property', self::BETA, 'base', 'cube_default_store');
            CoreAPI::setSetting('base', 'cube_default_store', 'redshift');

            $this->assertSame('Read every Property\'s reports from Redshift is On. Turn it Off on the Amazon Redshift page first.',
                $module->deactivationRefusal());

            $this->assertFalse($module->deactivate());
            $this->assertSame($active, CoreAPI::getSetting('redshift', 'is_active'), 'nothing persisted');
        } finally {
            CoreAPI::setSetting('base', 'cube_default_store', $was);
        }
    }

    /** The Modules screen shows the refusal, and deactivates nothing. */
    public function testTheModulesScreenShowsTheRefusal(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads every Property');
        }

        $was    = CoreAPI::getSetting('base', 'cube_default_store');
        $active = CoreAPI::getSetting('redshift', 'is_active');

        try {
            CoreAPI::setSetting('redshift', 'is_active', true);
            CoreAPI::setSetting('base', 'cube_default_store', 'redshift');

            $step = new class(['module' => 'redshift']) extends \OWA\Module\Base\Controller\ModuleDeactivate {
                public array $deactivated = [];

                protected function deactivate($module)
                {
                    $this->deactivated[] = $module;

                    return true;
                }
            };

            $user   = CoreAPI::getCurrentUser();
            $authed = $user->isAuthenticated();
            $user->setAuthStatus(true);

            try {
                $data = (array) self::asAdministrator(fn () => $step->action());
            } finally {
                $user->setAuthStatus($authed);
            }

            $this->assertSame('Module redshift was not deactivated. Read every Property\'s reports from Redshift is On. '
                . 'Turn it Off on the Amazon Redshift page first.', (string) ($data['error_msg']['message'] ?? ''));
            $this->assertArrayNotHasKey('status_code', $data);
            $this->assertSame([], $step->deactivated);
        } finally {
            CoreAPI::setSetting('base', 'cube_default_store', $was);
            CoreAPI::setSetting('redshift', 'is_active', $active);
        }
    }

    /**
     * The Redshift page's save, validated and, when it passes and $act, run.
     *
     * @return array{errors: array<string, string>}
     */
    /**
     * A Property row as the page posts it: its Override switch, and its value when on.
     *
     * @return array<string, array<string, string>>
     */
    private static function row(string $id, bool $override, string $value = ''): array
    {
        $prefix = \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate::rowPrefix($id);

        return $override
            ? [$prefix . 'override' => ['redshift.cube_active' => '1'], $prefix . 'config' => ['redshift.cube_active' => $value]]
            : [$prefix . 'override' => [], $prefix . 'config' => []];
    }

    private function save(array $params, bool $act = true): array
    {
        $c = new \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate($params);

        $errors = $this->errors($c);

        if ($act && !$errors) {
            $c->action();
        }

        return ['errors' => $errors];
    }

    /**
     * A controller's validation messages, by field.
     *
     * @return array<string, string>
     */
    private function errors(\OWA\Core\Controller $c): array
    {
        $c->validate();

        $v = (new ReflectionProperty(\OWA\Core\Controller::class, 'v'))->getValue($c);

        if (!$v) {
            return [];
        }

        $v->doValidations();

        $errors = [];

        foreach ((array) $c->getValidationErrorMsgs() as $field => $message) {
            $errors[(string) $field] = is_array($message) ? (string) ($message['message'] ?? '') : (string) $message;
        }

        return $errors;
    }
}
