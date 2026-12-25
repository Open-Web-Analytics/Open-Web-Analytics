<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\SettingsForm;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * The Redshift page, and "Keep reports in Redshift" on each Property's
 * screen, which an active Redshift module adds through the screen's
 * `property` group.
 *
 * The page is asserted on the render, as MaxmindOptionsPageTest explains: a
 * template that fails renders as nothing.
 */
final class RedshiftPagesTest extends TestCase
{
    private const PROPERTY = 'zz-redshift-property-screen';

    public static function setUpBeforeClass(): void
    {
        // Constructing the module registers its Property fieldset, as boot does for an active one.
        CoreAPI::moduleClassFactory('redshift', 'Module');
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            CoreAPI::clearScopedSetting('property', self::PROPERTY, 'redshift', 'cube_store');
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
                'load_db_user', 'copy_role_arn', 'cube_store'] as $name) {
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

        $this->assertStringContainsString('Reports stay in MySQL: no database is set on the Redshift page.', $html);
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

    public function testThePropertyScreenOffersTheChoiceBesideBasesOwn(): void
    {
        $sets = (array) (new ReflectionMethod(\OWA\Module\Base\Controller\PropertyEdit::class, 'scopedFieldSets'))->invoke(null);
        $ids  = array_column($sets, 'id');

        $this->assertContains('redshift.propertyStore', $ids);
        $this->assertGreaterThan(array_search('base.propertyReporting', $ids, true), array_search('redshift.propertyStore', $ids, true));

        $html = SettingsForm::scopedFieldSet(SettingsForm::registeredFieldSet('redshift.propertyStore'), 'property', '', 'owa_');
        $this->assertStringContainsString('name="owa_config[redshift.cube_store]"', $html);
        $this->assertStringContainsString('Keep reports in Redshift', $html);
    }

    /**
     * @covers-setting redshift.cube_store
     */
    public function testAPropertysChoiceOverridesTheInstalls(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes scoped setting rows');
        }

        $this->assertFalse(Redshift::chosenFor(self::PROPERTY), 'the install\'s default');

        $this->assertTrue(SettingsForm::saveScoped(SettingsForm::registeredFieldSet('redshift.propertyStore'), 'property',
            self::PROPERTY, ['redshift.cube_store' => '1'], ['redshift.cube_store' => '1']));

        $this->assertTrue(Redshift::chosenFor(self::PROPERTY));
    }
}
