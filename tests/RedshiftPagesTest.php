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
            'load'                => 'copy',
            'bucket'              => 'owa-example-bucket',
            'copy_role_policy'    => '{"Resource": "arn:aws:s3:::owa-example-bucket/owa/redshift/*"}',
            'copy_role_trust'     => '{"Service": ["redshift.amazonaws.com"]}',
            'check'               => null,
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

    public function testThePageHasEveryFieldAndSavesToTheModule(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('class="panel_headline">Amazon Redshift<', $html);

        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'read_db_user', 'load_secret_arn',
                'load_db_user', 'copy_role_arn', 'cube_active'] as $name) {
            $this->assertStringContainsString("config[redshift.$name]", $html);
        }

        $this->assertStringContainsString('value="redshift.optionsRedshiftUpdate"', $html);
        $this->assertStringContainsString('name="module" value="redshift"', $html);
    }

    public function testItShowsThePoliciesForTheWayDaysAreLoaded(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('never stored', $html);
        $this->assertStringContainsString('redshift-data:ExecuteStatement', $html);
        $this->assertStringContainsString('arn:aws:s3:::owa-example-bucket/owa/redshift/*', $html);
        $this->assertStringContainsString('redshift.amazonaws.com', $html);

        $insert = $this->render(['load' => 'insert', 'bucket' => '']);
        $this->assertStringContainsString('By INSERT, because the AWS page names no bucket.', $insert);
        $this->assertStringNotContainsString('redshift:copy-role-policy', $insert);

        $this->assertStringContainsString('By INSERT, because no COPY role is set.', $this->render(['load' => 'insert']));
    }

    public function testAnIncompleteConnectionIsNamedAndNotChecked(): void
    {
        $html = $this->render(['problem' => 'no database is set on the Redshift page.']);

        $this->assertStringContainsString('Nothing is written to or read from Redshift: no database is set on the Redshift page.', $html);
        $this->assertStringNotContainsString('redshift.checkQueue', $html);
        $this->assertStringContainsString('value="redshift.checkQueue"', $this->render());
    }

    public function testItShowsTheLastCheck(): void
    {
        $this->assertStringContainsString('Not checked yet.', $this->render());

        $this->assertStringContainsString('Reports and builds could reach the database at 14 Nov 2023 22:13 UTC, loading by COPY.',
            $this->render(['check' => ['ok' => true, 'error' => null, 'load' => 'copy', 'at' => 1700000000]]));

        $failed = $this->render(['check' => ['ok' => false, 'error' => 'The database owa tells <text> apart by case.',
            'load' => 'insert', 'at' => 1700000000]]);
        $this->assertStringContainsString('Failed', $failed);
        $this->assertStringContainsString('tells &lt;text&gt; apart', $failed, 'escaped');
    }

    public function testThePageListsEachPropertyWithItsChoice(): void
    {
        $html = $this->render(['every_property' => true, 'properties' => [
            ['id' => self::ALPHA, 'name' => 'Alpha <site>', 'domain' => 'alpha.example', 'active' => true, 'own' => '', 'reads_from' => 'MySQL'],
            ['id' => self::BETA, 'name' => 'Beta', 'domain' => '', 'active' => false, 'own' => '0', 'reads_from' => 'Amazon Redshift'],
        ]]);

        $this->assertStringContainsString('name="redshiftProperty[' . self::ALPHA . ']"', $html);
        $this->assertStringContainsString('Alpha &lt;site&gt;', $html, 'escaped');
        $this->assertMatchesRegularExpression('/<option value="" selected>As every Property \(On\)<\/option>/', $html);
        $this->assertMatchesRegularExpression('/<option value="0" selected>Off<\/option>/', $html, 'Beta\'s own choice');
        $this->assertStringContainsString('propertyId=' . self::BETA, $html, 'a link to its Details screen');
        $this->assertStringContainsString('>Amazon Redshift</a>', $html);
    }

    public function testThePropertiesAreListedWithWhereTheirReportsAreRead(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads owa_property');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_default_store', 'redshift');

        $rows = array_column(\OWA\Module\Redshift\Controller\OptionsRedshift::properties(), null, 'id');

        $this->assertSame(['name' => 'Alpha store fixture', 'active' => false, 'own' => '', 'reads_from' => 'MySQL'],
            array_intersect_key($rows[self::ALPHA], array_flip(['name', 'active', 'own', 'reads_from'])));
        $this->assertSame(['active' => true, 'own' => '1', 'reads_from' => 'Amazon Redshift'],
            array_intersect_key($rows[self::BETA], array_flip(['active', 'own', 'reads_from'])));
    }

    /**
     * @covers-setting redshift.cube_active
     */
    public function testEachPropertysChoiceIsSavedAndAsEveryPropertyStoresNothing(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', false);

        $save = $this->save(['redshiftProperty' => [self::ALPHA => '1', self::BETA => '']]);

        $this->assertSame([], $save['errors']);
        $this->assertTrue(Redshift::activeFor(self::ALPHA));
        $this->assertNull(CoreAPI::getScopedSettingRow('property', self::BETA, 'redshift', 'cube_active'), 'follows every Property');

        CoreAPI::setSetting('redshift', 'cube_active', true);

        $this->assertTrue(Redshift::activeFor(self::BETA));
    }

    public function testAPropertyReadingFromRedshiftCannotBeSwitchedOff(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_default_store', 'redshift');

        $errors = $this->save(['redshiftProperty' => [self::ALPHA => '0']], false)['errors'];

        $this->assertSame('These Properties would read their reports from Redshift without being kept there: Alpha store fixture. '
            . 'Set them to On, or choose another default store on their Details screens.', $errors['redshiftProperty'] ?? null);

        // Nor by turning every Property off while it follows them.
        CoreAPI::clearScopedSetting('property', self::ALPHA, 'redshift', 'cube_active');
        CoreAPI::setSetting('redshift', 'cube_active', true);

        $this->assertNotSame([], $this->save(['config' => ['redshift.cube_active' => '0']], false)['errors']);
    }

    public function testThePageCanMakeRedshiftEveryPropertysDefault(): void
    {
        $this->assertMatchesRegularExpression('/<select name="redshiftDefault"[^>]*>\s*<option value="0" selected>Off/', $this->render());
        $this->assertMatchesRegularExpression('/<option value="1" selected>On<\/option>/', $this->render(['default_all' => true]));
    }

    /**
     * Every Property that does not choose its own default follows it, so each
     * of those must be kept in Redshift; one that chose its own does not.
     *
     * @covers-setting base.cube_default_store
     */
    public function testRedshiftAsEveryPropertysDefaultNeedsEachOfThemKeptThere(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped setting rows');
        }

        $was = CoreAPI::getSetting('base', 'cube_default_store');

        try {
            CoreAPI::setSetting('base', 'cube_default_store', 'mysql');
            CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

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

    public function testAPropertyKeptOnlyInRedshiftCannotBeSwitchedOff(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_mysql_active', false);

        $errors = $this->save(['redshiftProperty' => [self::BETA => '0']], false)['errors'];

        $this->assertSame(['redshiftKeptNowhere' => 'These Properties would be kept in no store: Beta store fixture. '
            . 'Turn MySQL on for them on their Details screens first.'], $errors);
    }

    /**
     * The Property's Details screen: the stores, MySQL's switch and the
     * default, refused when the default is a store it is not kept in.
     *
     * @covers-setting base.cube_default_store
     * @covers-setting base.cube_mysql_active
     */
    public function testThePropertyScreenSavesItsStoresAndRefusesADefaultItIsNotKeptIn(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        $rows = \OWA\Module\Base\Classes\Cube\StoreChoice::rows(self::ALPHA);

        $this->assertSame(['mysql', 'redshift'], array_column($rows, 'name'));
        $this->assertSame([true, false], array_column($rows, 'active'));
        $this->assertTrue(\OWA\Module\Base\Classes\Cube\StoreChoice::shown(self::ALPHA));

        $errors = self::asAdministrator(fn () => $this->propertyErrors(['cubeMysqlActive' => '1', 'cubeDefaultStore' => 'redshift']));
        $this->assertSame('Reports can only be read from a store the Property is kept in.', $errors['cubeDefaultStore'] ?? null);

        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

        $errors = self::asAdministrator(fn () => $this->propertyErrors(['cubeMysqlActive' => '0', 'cubeDefaultStore' => 'redshift']));
        $this->assertArrayNotHasKey('cubeDefaultStore', $errors);

        $errors = self::asAdministrator(fn () => $this->propertyErrors(['cubeMysqlActive' => '0', 'cubeDefaultStore' => 'mysql']));
        $this->assertSame('Reports can only be read from a store the Property is kept in.', $errors['cubeDefaultStore'] ?? null);

        CoreAPI::clearScopedSetting('property', self::ALPHA, 'redshift', 'cube_active');

        $errors = self::asAdministrator(fn () => $this->propertyErrors(['cubeMysqlActive' => '0', 'cubeDefaultStore' => 'mysql']));
        $this->assertSame('A Property must be kept in at least one store.', $errors['cubeDefaultStore'] ?? null);
    }

    public function testThePropertyScreenListsTheStoresWithMysqlsSwitchAndTheDefault(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads scoped settings');
        }

        $html = self::asAdministrator(fn () => $this->renderProperty());

        $this->assertStringContainsString('data-ui="property:stores"', $html);
        $this->assertMatchesRegularExpression('/<select name="cubeMysqlActive"[^>]*>\s*<option value="1" selected>On/', $html);
        $this->assertMatchesRegularExpression('/name="cubeDefaultStore" value="mysql"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="cubeDefaultStore" value="redshift"(?:(?!checked)[^>])*>/', $html);
        $this->assertStringContainsString('Change on the Amazon Redshift page', $html);
        $this->assertStringContainsString('do=redshift.optionsRedshift', $html);
        $this->assertStringNotContainsString(' disabled>', $html);
        $this->assertMatchesRegularExpression('/data-ui="property:state">Not created yet\. /', $html, 'MySQL: no cube yet');
        $this->assertMatchesRegularExpression('/data-ui="property:state">Not kept here\.</', $html, 'Redshift');

        $user = CoreAPI::getCurrentUser();
        $role = $user->getRole();

        try {
            $user->setRole('viewer');
            $viewer = $this->renderProperty();
        } finally {
            $user->setRole($role);
        }

        $this->assertMatchesRegularExpression('/<select name="cubeMysqlActive"[^>]* disabled>/', $viewer, 'shown, not changeable');
        $this->assertStringNotContainsString('Change on the Amazon Redshift page', $viewer);
    }

    private function renderProperty(): string
    {
        $template = new \OWA\Core\Template('base');
        $template->setTemplateFile('base', 'property_profile.php');

        foreach (['headline' => 'Property Details', 'property' => ['id' => self::ALPHA, 'name' => 'Alpha store fixture',
                'domain' => owa_test_property_domain(self::ALPHA), 'property_type' => 'web'], 'posted' => null] as $key => $value) {
            $template->set($key, $value);
        }

        return (string) $template->fetch();
    }

    public function testTheCubeScreenListsEachStoreThePropertyIsKeptIn(): void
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

    public function testThePropertyScreenStoresOnlyWhatDiffersFromTheInstall(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        $choice = \OWA\Module\Base\Classes\Cube\StoreChoice::class;

        $this->assertTrue($choice::save(self::ALPHA, 'base', 'cube_default_store', 'redshift', 'mysql'));
        $this->assertSame('redshift', \OWA\Module\Base\Classes\Cube\Cubes::defaultStore(self::ALPHA));

        $this->assertTrue($choice::save(self::ALPHA, 'base', 'cube_default_store', 'mysql', 'mysql'));
        $this->assertNull(CoreAPI::getScopedSettingRow('property', self::ALPHA, 'base', 'cube_default_store'));

        $this->assertTrue($choice::save(self::ALPHA, 'base', 'cube_mysql_active', false, true));
        $this->assertFalse(\OWA\Module\Base\Classes\Cube\Cubes::mysqlActive(self::ALPHA));

        $this->assertTrue($choice::save(self::ALPHA, 'base', 'cube_mysql_active', true, 1));
        $this->assertNull(CoreAPI::getScopedSettingRow('property', self::ALPHA, 'base', 'cube_mysql_active'));
    }

    public function testOnlySomeoneWhoEditsSettingsChangesWhereAPropertyIsKept(): void
    {
        $user = CoreAPI::getCurrentUser();
        $role = $user->getRole();

        try {
            $user->setRole('viewer');
            $this->assertFalse(\OWA\Module\Base\Classes\Cube\StoreChoice::mayChange());

            $user->setRole('admin');
            $this->assertTrue(\OWA\Module\Base\Classes\Cube\StoreChoice::mayChange());
        } finally {
            $user->setRole($role);
        }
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
                . 'Make another store its default, on its Details screen, first.', $module->deactivationRefusal());

            CoreAPI::setScopedSetting('property', self::BETA, 'redshift', 'cube_active', true);
            CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_mysql_active', false);
            CoreAPI::setScopedSetting('property', self::BETA, 'base', 'cube_default_store', 'redshift');

            $this->assertSame('Amazon Redshift is the default store of these Properties: Alpha store fixture (' . self::ALPHA . '), '
                . 'Beta store fixture (' . self::BETA . '). Make another store the default of each, on its Details screen, first.',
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
     * The Property screen's validation for ALPHA with these store fields.
     *
     * @return array<string, string>
     */
    private function propertyErrors(array $params): array
    {
        $c = new \OWA\Module\Base\Controller\PropertyEdit($params + ['propertyId' => self::ALPHA, 'name' => 'Alpha store fixture',
            'domain' => owa_test_property_domain(self::ALPHA)]);

        $errors = $this->errors($c);

        return $errors;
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
