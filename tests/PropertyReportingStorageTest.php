<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/AsAdministrator.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\StoreChoice;
use OWA\Module\Base\Controller\PropertyReportingStoresUpdate;

/**
 * A Property's Reporting Storage page: its reporting stores, each with its
 * switch, the store its reports are read from, and its data retention.
 *
 * Redshift's filters are registered so the Property has a second store to
 * have or not. The page is asserted on the render: a template that fails
 * renders as nothing.
 */
final class PropertyReportingStorageTest extends TestCase
{
    use AsAdministrator;

    private const ALPHA = '7799000000000001';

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

        owa_test_remove_property(self::ALPHA);

        $property = CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::ALPHA,
            'name'          => 'Alpha storage fixture',
            'domain'        => owa_test_property_domain(self::ALPHA),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ]);

        if (!$property->create()) {
            throw new \RuntimeException('seeding owa_property failed');
        }
    }

    public static function tearDownAfterClass(): void
    {
        CoreAPI::getEventDispatch()->listenersByFilterType = self::$listeners;

        if (owa_test_db_available()) {
            owa_test_remove_property(self::ALPHA);
        }
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads and writes scoped settings');
        }

        CoreAPI::setSetting('redshift', 'cube_active', false);
    }

    protected function tearDown(): void
    {
        CoreAPI::setSetting('redshift', 'cube_active', false);

        foreach ([['redshift', 'cube_active'], ['base', 'cube_default_store'], ['base', 'cube_mysql_active'],
                ['base', 'cube_retention_months']] as [$m, $k]) {
            CoreAPI::clearScopedSetting('property', self::ALPHA, $m, $k);
        }
    }

    /** MySQL is always listed; a store the Property does not have is not, and the page says where to create it. */
    public function testAStoreThePropertyDoesNotHaveIsNotListed(): void
    {
        $this->assertSame(['mysql'], array_column(StoreChoice::rows(self::ALPHA), 'name'));
        $this->assertSame(['mysql' => 'MySQL'], StoreChoice::defaultChoices(self::ALPHA));

        $html = self::asAdministrator(fn () => $this->render());

        $this->assertStringContainsString('data-ui="property:store-mysql"', $html);
        $this->assertStringNotContainsString('data-ui="property:store-redshift"', $html);
        $this->assertStringContainsString('This Property has no Amazon Redshift reporting store. To create one, use the', $html);
        $this->assertStringContainsString('do=redshift.optionsRedshift', $html);
        $this->assertStringNotContainsString('cube_default_store', $html, 'one store: nothing to choose');
        $this->assertStringNotContainsString('base.cube_mysql_active', $html, 'its only store: no switch to turn it off');
        $this->assertStringNotContainsString('name="stores[]"', $html, 'nor saved');
        $this->assertDoesNotMatchRegularExpression('/action="[^"]*base\.propertyReportingStoresUpdate"(?:(?!<\/form>).)*value="Save"/s', $html,
            'nothing to save');
        $this->assertMatchesRegularExpression('/data-owa-retention-form="property"(?:(?!<\/form>).)*value="Save"/s', $html, 'retention still saves');
        $this->assertSame([false], array_column(StoreChoice::rows(self::ALPHA), 'switchable'));

        CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_default_store', 'redshift');

        $html = self::asAdministrator(fn () => $this->render());

        $this->assertStringContainsString('name="stores_config[base.cube_default_store]"', $html, 'a default it does not have: shown, to fix');
    }

    /**
     * Each listed store's switch and the default are the Override pattern;
     * the default offers only the Property's stores, and there are no radio
     * buttons.
     *
     * @covers-setting base.cube_default_store
     * @covers-setting base.cube_mysql_active
     * @covers-setting redshift.cube_active
     */
    public function testEachStoreHasAnOverridableSwitchAndTheDefaultOffersOnlyItsStores(): void
    {
        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

        $this->assertSame(['mysql', 'redshift'], array_column(StoreChoice::rows(self::ALPHA), 'name'));
        $this->assertSame([true, true], array_column(StoreChoice::rows(self::ALPHA), 'switchable'));

        $html = self::asAdministrator(fn () => $this->render());

        $this->assertStringContainsString('data-ui="property:store-redshift"', $html);
        $this->assertStringContainsString('aria-label="MySQL reporting store"', $html);
        $this->assertStringContainsString('aria-label="Amazon Redshift reporting store"', $html);
        $this->assertStringContainsString('name="stores_override[base.cube_mysql_active]"', $html);
        $this->assertMatchesRegularExpression('/name="stores_override\[redshift\.cube_active\]"[^>]*checked/', $html, 'its own value');
        $this->assertStringNotContainsString('type="radio"', $html);
        $this->assertStringNotContainsString('This Property has no Amazon Redshift', $html);

        $this->assertMatchesRegularExpression(
            '/<select name="stores_config\[base\.cube_default_store\]"[^>]*>\s*<option value="mysql" selected="selected">MySQL<\/option>\s*<option value="redshift">Amazon Redshift<\/option>\s*<\/select>/',
            $html);
        $this->assertStringContainsString('name="config[base.cube_retention_months]"', $html, 'the retention form');
    }

    /** @covers-setting redshift.cube_active */
    public function testSwitchingAStoreOffForThePropertyIsSavedAsItsOwnValue(): void
    {
        CoreAPI::setSetting('redshift', 'cube_active', true);

        $errors = $this->post(['stores' => ['mysql', 'redshift'],
            'stores_override' => ['redshift.cube_active' => '1'], 'stores_config' => ['redshift.cube_active' => '0']]);

        $this->assertSame([], $errors);
        $this->assertFalse(\OWA\Module\Redshift\Classes\Redshift::activeFor(self::ALPHA));
        $this->assertTrue(Cubes::mysqlActive(self::ALPHA), 'MySQL not overridden: inherits On');
        $this->assertNull(CoreAPI::getScopedSettingRow('property', self::ALPHA, 'base', 'cube_mysql_active'));

        // Override off again: the install's value reaches it.
        $this->assertSame([], $this->post(['stores' => ['mysql', 'redshift']]));
        $this->assertTrue(\OWA\Module\Redshift\Classes\Redshift::activeFor(self::ALPHA));
    }

    /** With MySQL off, Redshift is the only store: it has no switch, and MySQL's switch turns MySQL back on. */
    public function testTheOnlyStoreHasNoSwitchWhicheverItIs(): void
    {
        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);
        CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_mysql_active', false);

        $rows = array_column(StoreChoice::rows(self::ALPHA), null, 'name');
        $this->assertTrue($rows['mysql']['switchable']);
        $this->assertFalse($rows['redshift']['switchable']);

        $html = self::asAdministrator(fn () => $this->render());

        $this->assertStringContainsString('name="stores_override[base.cube_mysql_active]"', $html);
        $this->assertStringNotContainsString('redshift.cube_active', $html);
    }

    /** A store whose row was not sent is left as it is. */
    public function testAStoreNotListedIsLeftAsItIs(): void
    {
        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

        $this->assertSame([], $this->post(['stores' => ['mysql']]));
        $this->assertTrue(\OWA\Module\Redshift\Classes\Redshift::activeFor(self::ALPHA));
    }

    /** @covers-setting base.cube_default_store */
    public function testRefusedWithNoReportingStoreOrADefaultThePropertyDoesNotHave(): void
    {
        $errors = $this->post(['stores' => ['mysql'],
            'stores_override' => ['base.cube_default_store' => '1'], 'stores_config' => ['base.cube_default_store' => 'redshift']], false);
        $this->assertSame('Reports can only be read from one of the Property\'s reporting stores.', $errors['stores'] ?? null);

        $errors = $this->post(['stores' => ['mysql'],
            'stores_override' => ['base.cube_mysql_active' => '1'], 'stores_config' => ['base.cube_mysql_active' => '0']], false);
        $this->assertSame('A Property needs at least one reporting store.', $errors['stores'] ?? null);

        CoreAPI::setScopedSetting('property', self::ALPHA, 'redshift', 'cube_active', true);

        $errors = $this->post(['stores' => ['mysql', 'redshift'],
            'stores_override' => ['base.cube_mysql_active' => '1', 'base.cube_default_store' => '1', 'redshift.cube_active' => '1'],
            'stores_config' => ['base.cube_mysql_active' => '0', 'base.cube_default_store' => 'redshift', 'redshift.cube_active' => '1']]);
        $this->assertSame([], $errors);
        $this->assertSame(['redshift'], Cubes::activeStores(self::ALPHA));
        $this->assertSame('redshift', Cubes::defaultStore(self::ALPHA));
    }

    /**
     * A refused stores post redraws the page with what was posted in the
     * stores form, and the retention form as stored.
     */
    public function testARefusedPostRedrawsTheStoresFormAsPosted(): void
    {
        CoreAPI::setScopedSetting('property', self::ALPHA, 'base', 'cube_retention_months', 6);

        $params = ['do' => 'base.propertyReportingStoresUpdate', 'propertyId' => self::ALPHA, 'stores' => ['mysql'],
            'stores_override' => ['base.cube_mysql_active' => '1'], 'stores_config' => ['base.cube_mysql_active' => '0']];

        $page = self::asAdministrator(function () use ($params) {
            $c = new \OWA\Module\Base\Controller\PropertyReportingStorage($params);
            $c->set('posted', ['config' => [], 'override' => [],
                'problems' => ['stores' => 'A Property needs at least one reporting store.']]);
            $c->action();

            return $c->data;
        });

        $this->assertSame(['base.cube_mysql_active' => '0'], $page['posted_stores']['config']);
        $this->assertSame(['base.cube_mysql_active' => '1'], $page['posted_stores']['override']);
        $this->assertNull($page['posted_retention']);

        $html = self::asAdministrator(fn () => $this->render($page['posted_stores']));

        $this->assertStringContainsString('role="alert" data-ui="setting-problem">A Property needs at least one reporting store.</div>', $html);
        $this->assertMatchesRegularExpression('/name="config\[base\.cube_retention_months\]" value="6"/', $html, 'retention as stored');
    }

    /** The Property tier of the settings nav links the page, for administrators only. */
    public function testThePropertyNavLinksThePage(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyReportingStorage([]);
        $nav = new \ReflectionMethod(\OWA\Core\Controller::class, 'getHierarchyNav');

        $entries = array_filter((array) (self::asAdministrator(fn () => $nav->invoke($controller, '', self::ALPHA))['Property'] ?? []),
            fn ($e) => $e['do'] === 'base.propertyReportingStorage');

        $this->assertCount(1, $entries);
        $entry = reset($entries);
        $this->assertSame('Reporting storage', $entry['label']);
        $this->assertSame('edit_settings', $entry['capability']);
        $this->assertSame(['propertyId' => self::ALPHA], $entry['params']);
    }

    /** The Details screen no longer shows the stores. */
    public function testTheDetailsScreenHasNoReportStorage(): void
    {
        $template = new \OWA\Core\Template('base');
        $template->setTemplateFile('base', 'property_profile.php');

        foreach (['headline' => 'Property Details', 'property' => ['id' => self::ALPHA, 'name' => 'Alpha storage fixture',
                'domain' => owa_test_property_domain(self::ALPHA), 'property_type' => 'web'], 'posted' => null] as $key => $value) {
            $template->set($key, $value);
        }

        $html = (string) self::asAdministrator(fn () => $template->fetch());

        $this->assertStringContainsString('owa_propertyDescription', $html, 'rendered');
        $this->assertStringNotContainsString('property:stores', $html);
        $this->assertStringNotContainsString('cubeDefaultStore', $html);
    }

    /**
     * The stores form's validation for ALPHA, then its save when $act and
     * nothing was refused.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function post(array $params, bool $act = true): array
    {
        return self::asAdministrator(function () use ($params, $act) {
            $c = new PropertyReportingStoresUpdate($params + ['propertyId' => self::ALPHA]);
            $c->validate();

            $v = (new ReflectionProperty(\OWA\Core\Controller::class, 'v'))->getValue($c);
            $errors = [];

            if ($v) {
                $v->doValidations();

                foreach ((array) $c->getValidationErrorMsgs() as $field => $message) {
                    $errors[(string) $field] = is_array($message) ? (string) ($message['message'] ?? '') : (string) $message;
                }
            }

            if ($act && !$errors) {
                $c->action();
            }

            return $errors;
        });
    }

    /** @param array<string, mixed>|null $postedStores */
    private function render(?array $postedStores = null): string
    {
        $template = new \OWA\Core\Template('base');
        $template->setTemplateFile('base', 'property_reporting_storage.php');

        foreach (['headline' => 'Reporting Storage', 'property' => ['id' => self::ALPHA, 'name' => 'Alpha storage fixture'],
                'propertyId' => self::ALPHA, 'stores' => StoreChoice::rows(self::ALPHA), 'store_status' => [],
                'default_choices' => StoreChoice::defaultChoices(self::ALPHA), 'other_stores' => StoreChoice::otherStores(self::ALPHA),
                'choose_default' => count(StoreChoice::defaultChoices(self::ALPHA)) > 1
                    || !isset(StoreChoice::defaultChoices(self::ALPHA)[Cubes::defaultStore(self::ALPHA)]),
                'posted_stores' => $postedStores, 'posted_retention' => null] as $key => $value) {
            $template->set($key, $value);
        }

        return (string) $template->fetch();
    }
}
