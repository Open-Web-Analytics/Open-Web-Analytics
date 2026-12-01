<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\CustomReportFavorites as Favorites;
use OWA\Module\Base\Classes\CustomReports;

/**
 * A custom report or funnel belongs to the Property it was made on: it is
 * stored there, listed there, and opened, edited, saved, deleted and starred
 * there alone. One of another Property is answered as one that does not exist.
 *
 * Two Properties, P (with a Profile, SITE_P) and Q, as ids only: nothing here
 * draws cube data.
 */
final class CustomReportPropertyTest extends TestCase
{
    const P      = '7781000000000001';
    const Q      = '7781000000000002';
    const SITE_P = 'owa-custom-report-property-site-p';
    const AUTHOR = 'custom-report-property-author@example.test';

    /** owa_site.id of SITE_P, which a probe viewer is granted. */
    const SITE_P_ROW = 77810000000000010;

    /** Probe users' user_ids begin with this. */
    const VIEWER_PREFIX = 'crp-viewer-';

    /** @var string[] custom report ids to delete */
    private $reports = [];

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        self::dropFixture();

        $site = CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id'          => self::SITE_P_ROW,
            'site_id'     => self::SITE_P,
            'property_id' => self::P,
            'name'        => 'Custom report Property fixture profile',
            'domain'      => 'example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (owa_test_db_available()) {
            self::dropFixture();
        }
    }

    private static function dropFixture(): void
    {
        $db = CoreAPI::dbSingleton();

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            CoreAPI::entityFactory('base.site')->getTableName(), $db->prepare(self::SITE_P)));

        foreach ((array) $db->get_results('SELECT id FROM owa_custom_report WHERE user_id = ? OR user_id LIKE ?',
                [self::AUTHOR, self::VIEWER_PREFIX . '%']) as $row) {
            CustomReports::delete(((array) $row)['id']);
        }

        $db->query(sprintf('DELETE FROM owa_site_user WHERE site_id = %d', self::SITE_P_ROW));
        $db->query('DELETE FROM owa_user WHERE user_id LIKE ?', [self::VIEWER_PREFIX . '%']);
    }

    /**
     * A viewer granted SITE_P, and so Property P: view_reports there, and
     * neither edit_reports nor edit_users. The saves are driven through
     * action(), which edit_reports gates before.
     */
    private function viewer(): \OWA\Module\Base\Entity\User
    {
        $user_id = self::VIEWER_PREFIX . substr(md5(uniqid('', true)), 0, 8);

        $um = CoreAPI::supportClassFactory('base', 'userManager');
        $this->assertNotFalse($um->createNewUser([
            'user_id' => $user_id, 'role' => 'viewer', 'password' => 'crp-' . uniqid('', true),
            'email_address' => $user_id . '@example.test', 'real_name' => 'Custom report Property probe',
        ]), 'could not create the probe user');

        $user = CoreAPI::entityFactory('base.user');
        $user->load($user_id, 'user_id');

        $grant = CoreAPI::entityFactory('base.site_user');
        $grant->set('user_id', $user->get('id'));
        $grant->set('site_id', self::SITE_P_ROW);
        $grant->create();

        return $user;
    }

    /** The probe as a ServiceUser, with its grants read. */
    private function serviceUser(\OWA\Module\Base\Entity\User $user): \OWA\Module\Base\Classes\ServiceUser
    {
        $su = new \OWA\Module\Base\Classes\ServiceUser();
        $su->loadNewUserByObject($user);

        return $su;
    }

    /**
     * Run $fn signed in as this user, then put the current user back as it
     * was: the controllers ask CoreAPI::getCurrentUser(), one object per process.
     */
    private function asUser(\OWA\Module\Base\Entity\User $user, callable $fn)
    {
        $current = CoreAPI::getCurrentUser();
        $fields  = array_filter((new \ReflectionObject($current))->getProperties(), fn ($p) => !$p->isStatic());
        $saved   = [];

        foreach ($fields as $field) {
            $saved[$field->getName()] = $field->getValue($current);
        }

        try {
            $current->loadNewUserByObject($user);
            $current->setAuthStatus(true);

            return $fn();
        } finally {
            foreach ($fields as $field) {
                $field->setValue($current, $saved[$field->getName()]);
            }
        }
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('stores custom reports');
        }

        $user = CoreAPI::getCurrentUser();
        $user->setRole('admin');
        $user->setAuthStatus(true);
    }

    protected function tearDown(): void
    {
        foreach ($this->reports as $id) {
            CustomReports::delete($id);
        }

        $this->reports = [];
    }

    private function definition(string $title = 'Property fixture'): array
    {
        return [
            'title'   => $title,
            'widgets' => [[
                'type'      => 'grid',
                'id'        => 'pages',
                'container' => 'pages',
                'title'     => 'Pages',
                'query'     => ['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ]],
            ]],
        ];
    }

    /** A report saved on one Property, remembered for cleanup. */
    private function store(string $property, string $name = 'Property fixture', array $fields = []): string
    {
        $saved = CustomReports::save(['name' => $name, 'definition' => $this->definition($name)] + $fields,
            self::AUTHOR, $property);

        $this->assertTrue($saved['ok'], (string) $saved['error']);
        $this->reports[] = $saved['id'];

        return $saved['id'];
    }

    /** A funnel written as VisualizationSave writes one, on one Property. */
    private function storeFunnel(string $property): string
    {
        $save = new \OWA\Module\Base\Controller\VisualizationSave([
            'name'              => 'Property fixture funnel',
            'propertyId'        => $property,
            'visualizationType' => 'funnel',
            'stepName'          => ['Pricing'],
            'stepEvent'         => ['page_view'],
            'stepMatch'         => ['all'],
            'stepConditionProperty' => [['page_path']],
            'stepConditionOperator' => [['exact']],
            'stepConditionValue'    => [['/pricing']],
        ]);
        $save->action();

        $id = substr((string) ($this->data($save)['reportId'] ?? ''), strlen(\OWA\Module\Base\Controller\Report::CUSTOM_PREFIX));

        $this->assertNotSame('', $id, 'the funnel was not stored');
        $this->reports[] = $id;

        return $id;
    }

    private function data($controller): array
    {
        $property = new \ReflectionProperty(\OWA\Core\Controller::class, 'data');

        return (array) $property->getValue($controller);
    }

    private function row(string $id): array
    {
        return (array) CoreAPI::dbSingleton()->get_row('SELECT * FROM owa_custom_report WHERE id = ?', [$id]);
    }

    // ---- create ------------------------------------------------------------

    public function testASavedReportIsStoredOnItsProperty(): void
    {
        $id = $this->store(self::P);

        $this->assertSame(self::P, (string) $this->row($id)['property_id']);
        $this->assertSame(self::P, CustomReports::propertyOf(CustomReports::load($id)));
    }

    public function testANewReportNeedsAProperty(): void
    {
        $saved = CustomReports::save(['name' => 'Nowhere', 'definition' => $this->definition('Nowhere')], self::AUTHOR, '');

        $this->assertFalse($saved['ok']);
        $this->assertSame('No Property was named to save this to.', $saved['error']);
    }

    public function testTheBuildersSaveStoresThePropertyItPosts(): void
    {
        $save = new \OWA\Module\Base\Controller\CustomReportSave([
            'customReportName'       => 'Saved by the builder',
            'customReportDefinition' => json_encode($this->definition('Saved by the builder')),
            'propertyId'             => self::P,
        ]);
        $save->action();

        $id = substr((string) ($this->data($save)['reportId'] ?? ''), strlen(\OWA\Module\Base\Controller\Report::CUSTOM_PREFIX));
        $this->reports[] = $id;

        $this->assertSame(self::P, (string) $this->row($id)['property_id']);
        $this->assertSame(self::P, (string) ($this->data($save)['propertyId'] ?? ''), 'the redirect lands on it');
    }

    public function testASavedFunnelIsStoredOnItsProperty(): void
    {
        $id = $this->storeFunnel(self::P);

        $this->assertSame(self::P, (string) $this->row($id)['property_id']);
        $this->assertSame('visualization', $this->row($id)['report_type']);
    }

    /**
     * A report or funnel is saved only to a Property its author may report
     * on, a create or an edit, and is refused as an unknown one is.
     */
    public function testSavingNeedsViewAccessToTheProperty(): void
    {
        $viewer = $this->viewer();
        $theirs = $this->store(self::Q, 'On Q, untouched');

        $saveReport = function (array $params): array {
            $save = new \OWA\Module\Base\Controller\CustomReportSave($params + [
                'customReportName'       => 'Saved by a viewer',
                'customReportDefinition' => json_encode($this->definition('Saved by a viewer')),
            ]);

            // A refusal goes back to the builder, which is drawn.
            ob_start();
            $save->action();
            ob_end_clean();

            return $this->data($save);
        };

        $saveFunnel = function (array $params): array {
            $save = new \OWA\Module\Base\Controller\VisualizationSave($params + [
                'name' => 'Funnel by a viewer', 'visualizationType' => 'funnel',
            ]);
            $save->action();

            return $this->data($save);
        };

        [$onP, $onQ, $editQ, $funnelP, $funnelQ] = $this->asUser($viewer, fn () => [
            $saveReport(['propertyId' => self::P]),
            $saveReport(['propertyId' => self::Q]),
            $saveReport(['propertyId' => self::Q, 'customReportId' => $theirs]),
            $saveFunnel(['propertyId' => self::P]),
            $saveFunnel(['propertyId' => self::Q]),
        ]);

        $created = static fn (array $data) => substr((string) ($data['reportId'] ?? ''),
            strlen(\OWA\Module\Base\Controller\Report::CUSTOM_PREFIX));

        $this->reports[] = $created($onP);
        $this->reports[] = $created($funnelP);

        $this->assertSame(self::P, (string) ($this->row($created($onP))['property_id'] ?? ''), 'a report on P, which it may see');
        $this->assertSame(self::P, (string) ($this->row($created($funnelP))['property_id'] ?? ''), 'a funnel on P');

        $this->assertArrayNotHasKey('reportId', $onQ, 'no report on Q, which it may not see');
        $this->assertSame('On Q, untouched', $this->row($theirs)['name'], 'nor an edit of one there');

        $this->assertArrayNotHasKey('reportId', $funnelQ, 'no funnel on Q');
        $this->assertSame(2514, $funnelQ['status_code'] ?? null, 'refused as a funnel that does not exist');
    }

    /** A funnel is saved over by its author, or by someone who administers users, as a report is. */
    public function testAFunnelIsSavedOverByItsAuthorOnly(): void
    {
        $viewer  = $this->viewer();
        $someone = $this->storeFunnel(self::P);

        CoreAPI::dbSingleton()->query('UPDATE owa_custom_report SET user_id = ? WHERE id = ?', [self::AUTHOR, $someone]);

        $rename = function (string $id, string $name): array {
            $save = new \OWA\Module\Base\Controller\VisualizationSave([
                'visualizationId' => $id, 'name' => $name, 'propertyId' => self::P, 'visualizationType' => 'funnel',
            ]);
            $save->action();

            return $this->data($save);
        };

        [$refused, $own, $ownSaved] = $this->asUser($viewer, function () use ($rename, $someone) {
            $own = $this->storeFunnel(self::P);

            return [$rename($someone, 'Overwritten'), $own, $rename($own, 'Renamed by its author')];
        });

        $this->assertSame(2515, $refused['status_code'] ?? null, 'That funnel belongs to another user.');
        $this->assertSame('Property fixture funnel', $this->row($someone)['name'], 'not overwritten');

        $this->assertArrayHasKey('reportId', $ownSaved);
        $this->assertSame('Renamed by its author', $this->row($own)['name']);

        $this->assertArrayHasKey('reportId', $rename($someone, 'Renamed by an admin'), 'an administrator may');
        $this->assertSame('Renamed by an admin', $this->row($someone)['name']);
    }

    /** The funnel editor opens for a funnel's author and an administrator, and refuses another user. */
    public function testAFunnelIsOpenedForEditingByItsAuthorOnly(): void
    {
        $viewer  = $this->viewer();
        $someone = $this->storeFunnel(self::P);

        CoreAPI::dbSingleton()->query('UPDATE owa_custom_report SET user_id = ? WHERE id = ?', [self::AUTHOR, $someone]);

        $open = function (string $id): array {
            $edit = new \OWA\Module\Base\Controller\VisualizationEdit(['visualizationId' => $id, 'propertyId' => self::P]);
            $edit->action();

            return $this->data($edit);
        };

        [$refused, $own, $ownOpened] = $this->asUser($viewer, function () use ($open, $someone) {
            $own = $this->storeFunnel(self::P);

            return [$open($someone), $own, $open($own)];
        });

        $this->assertSame(2515, $refused['status_code'] ?? null, 'That funnel belongs to another user.');
        $this->assertSame('base.customReports', $refused['do'] ?? null);
        $this->assertArrayNotHasKey('visualization', $refused, 'no editor is drawn');

        $this->assertArrayNotHasKey('status_code', $ownOpened);
        $this->assertSame($own, (string) ($ownOpened['visualization']['id'] ?? ''), 'its author gets the editor');

        $admin = $open($someone);

        $this->assertArrayNotHasKey('status_code', $admin, 'an administrator may');
        $this->assertSame($someone, (string) ($admin['visualization']['id'] ?? ''));
    }

    // ---- listing ----------------------------------------------------------

    public function testTheRosterListsItsPropertysReportsOnly(): void
    {
        $p = $this->store(self::P, 'On P');
        $q = $this->store(self::Q, 'On Q');

        $onP = array_column(CustomReports::roster(self::AUTHOR, true, '', null, null, null, false, false, self::P), 'id');

        $this->assertContains($p, $onP);
        $this->assertNotContains($q, $onP);
        $this->assertSame([], CustomReports::roster(self::AUTHOR, true, '', null, null, null, false, false, ''),
            'no Property lists none');
    }

    public function testTheRosterScreenListsThePropertyItIsOn(): void
    {
        $p = $this->store(self::P, 'Listed on P');
        $q = $this->store(self::Q, 'Listed on Q');

        $ids = function (array $params): array {
            $data = (array) (new \OWA\Module\Base\Controller\CustomReports(['do' => 'base.customReports'] + $params))->doAction();

            return array_column((array) ($data['custom_reports'] ?? []), 'id');
        };

        $this->assertContains($p, $ids(['siteId' => self::SITE_P]));
        $this->assertNotContains($q, $ids(['siteId' => self::SITE_P]));
        $this->assertContains($q, $ids(['propertyId' => self::Q]));
        $this->assertNotContains($p, $ids(['propertyId' => self::Q]));
    }

    public function testTheNavFavoritesAreThePropertysOnly(): void
    {
        $p = $this->store(self::P, 'Starred on P');
        $q = $this->store(self::Q, 'Starred on Q');

        Favorites::toggle($p, self::AUTHOR);
        Favorites::toggle($q, self::AUTHOR);

        $ids = array_column(CustomReports::favorites(self::AUTHOR, true, self::P), 'id');

        $this->assertContains($p, $ids);
        $this->assertNotContains($q, $ids);
        $this->assertSame([], CustomReports::favorites(self::AUTHOR, true, ''), 'a nav of no Property has none');
    }

    // ---- by id ------------------------------------------------------------

    public function testAReportOfAnotherPropertyIsNotFound(): void
    {
        $id = $this->store(self::P);

        $this->assertNotNull(CustomReports::loadOf($id, self::P));
        $this->assertNull(CustomReports::loadOf($id, self::Q));
        $this->assertNull(CustomReports::loadOf($id, ''));
    }

    /** A request naming no Property is on the report's own; one naming a Profile, on its Property. */
    public function testARequestIsOnThePropertyItNamesElseTheReportsOwn(): void
    {
        $id = $this->store(self::P);

        $this->assertSame(self::P, CustomReports::requestProperty($id, null, null));
        $this->assertSame(self::Q, CustomReports::requestProperty($id, self::Q, null));
        $this->assertSame(self::P, CustomReports::requestProperty($id, '', self::SITE_P));
        $this->assertSame('', CustomReports::requestProperty('', null, null));
    }

    public function testTheReportPageRefusesAnotherPropertysReport(): void
    {
        $id = $this->store(self::P);

        ob_start();
        $data = (array) (new \OWA\Module\Base\Controller\Report([
            'reportId'   => 'custom-' . $id,
            'propertyId' => self::Q,
            'period'     => 'last_thirty_days',
        ]))->doAction();
        ob_end_clean();

        $this->assertEmpty($data['subview'] ?? '', 'not found on Q');
        $this->assertArrayNotHasKey('custom_report_id', $data);
    }

    /**
     * Through the dispatcher, a refused report is OWA's not-found page with a
     * 404: one on another Property, and one the reader may not view.
     */
    public function testARefusedReportIsTheNotFoundPage(): void
    {
        $id     = $this->store(self::P, 'Refused fixture');
        $viewer = $this->viewer();

        $page = function (string $property) use ($id): array {
            \OWA\Core\Response::begin();
            ob_start();
            $out = CoreAPI::runController(new \OWA\Module\Base\Controller\Report([
                'reportId'   => 'custom-' . $id,
                'propertyId' => $property,
                'period'     => 'last_thirty_days',
            ]));
            $html = ob_get_clean() . (string) $out;

            return [$html, \OWA\Core\Response::current()->status()];
        };

        foreach ([
            'another Property'     => fn () => $page(self::Q),
            'not shared with them' => fn () => $this->asUser($viewer, fn () => $page(self::P)),
        ] as $case => $request) {
            [$html, $code] = $request();

            $this->assertSame(404, $code, $case);
            $this->assertStringContainsString(CoreAPI::t('The page could not be found.'), $html, $case);
            $this->assertStringNotContainsString('Refused fixture', $html, $case);
        }

        \OWA\Core\Response::begin();
    }

    /** A report's name is its page title, printed escaped. */
    public function testANameWithMarkupIsEscapedInTheTitle(): void
    {
        $name = 'Named </title><script>alert(1)</script>';
        $id   = $this->store(self::P, $name);

        ob_start();
        $out = CoreAPI::runController(new \OWA\Module\Base\Controller\Report([
            'reportId'   => 'custom-' . $id,
            'propertyId' => self::P,
            'period'     => 'last_thirty_days',
        ]));
        $html = ob_get_clean() . (string) $out;

        $this->assertSame(1, preg_match('~<title>(.*?)</title>~s', $html, $m), 'one <title>');
        $this->assertStringContainsString($name, html_entity_decode($m[1], ENT_QUOTES));
        $this->assertStringNotContainsString('<script>alert(1)', $html);
    }

    /**
     * A link to a report keeps working: its id is unchanged, and one naming no
     * Property, or a Profile of the report's, opens it on its own.
     */
    public function testALinkToAReportStillOpensIt(): void
    {
        $id = $this->store(self::P, 'Linked');

        foreach ([[], ['siteId' => self::SITE_P], ['propertyId' => self::P]] as $named) {

            $data = (array) (new \OWA\Module\Base\Controller\Report([
                'reportId' => 'custom-' . $id,
                'period'   => 'last_thirty_days',
            ] + $named))->doAction();

            $this->assertNotEmpty($data['subview'] ?? '', 'drawn for ' . json_encode($named));
            $this->assertSame($id, (string) ($data['custom_report_id'] ?? ''));
            $this->assertSame(self::P, (string) ($data['currentPropertyId'] ?? ''));
        }
    }

    /**
     * A report stored with a widget value a save now refuses (an unknown key,
     * a box width that is not a CSS length) still draws, without it.
     */
    public function testAReportStoredWithAValueASaveRefusesStillDraws(): void
    {
        $id = $this->store(self::P, 'Stored before the check');

        $definition = $this->definition('Stored before the check');
        $definition['widgets'][] = [
            'type' => 'metric-boxes', 'id' => 'boxes', 'container' => 'boxes', 'query' => ['metrics' => [ 'pageViews' ]],
            'boxWidth'   => '150px;background:url(https://example.com/owatest-box)',
            'owatestKey' => 'owatest-unknown-value',
        ];

        CoreAPI::dbSingleton()->query('UPDATE owa_custom_report SET definition = ? WHERE id = ?', [json_encode($definition), $id]);

        \OWA\Core\Response::begin();
        ob_start();
        $out = CoreAPI::runController(new \OWA\Module\Base\Controller\Report([
            'reportId'   => 'custom-' . $id,
            'propertyId' => self::P,
            'period'     => 'last_thirty_days',
        ]));
        $html = ob_get_clean() . (string) $out;

        $this->assertSame(200, \OWA\Core\Response::current()->status());
        $this->assertStringContainsString('Stored before the check', $html);

        // The widgets it is drawn with.
        ob_start();
        $data = (array) (new \OWA\Module\Base\Controller\Report([
            'reportId'   => 'custom-' . $id,
            'propertyId' => self::P,
            'period'     => 'last_thirty_days',
        ]))->doAction();
        ob_end_clean();

        $boxes = (array) ($data['widgets'][1] ?? []);
        $this->assertSame('metric-boxes', $boxes['type'] ?? null);
        $this->assertArrayNotHasKey('boxWidth', $boxes);
        $this->assertArrayNotHasKey('owatestKey', $boxes);

        $edit = (array) (new \OWA\Module\Base\Controller\CustomReportEdit([
            'do' => 'base.customReportEdit', 'customReportId' => $id, 'propertyId' => self::P,
        ]))->doAction();

        $this->assertArrayNotHasKey('boxWidth', $edit['custom_report_definition']['widgets'][1], 'the builder offers it without');
        $this->assertArrayNotHasKey('owatestKey', $edit['custom_report_definition']['widgets'][1]);
    }

    /** Share or un-share a stored report, as its editor's switch does. */
    private function share(string $id, bool $shared): void
    {
        CoreAPI::dbSingleton()->query('UPDATE owa_custom_report SET is_shared = ? WHERE id = ?', [$shared ? 1 : 0, $id]);
    }

    /** Whether the report page draws this report for the signed-in user. */
    private function opens(string $id): bool
    {
        ob_start();
        $data = (array) (new \OWA\Module\Base\Controller\Report([
            'reportId'   => 'custom-' . $id,
            'propertyId' => self::P,
            'period'     => 'last_thirty_days',
        ]))->doAction();
        ob_end_clean();

        return ! empty($data['subview']) && (string) ($data['custom_report_id'] ?? '') === $id;
    }

    /**
     * A report opens for its author, for an administrator, and for anyone else
     * with view_reports on its Property only while it is shared. Un-sharing it
     * closes it again, to a link already given out as well.
     */
    public function testAReportOpensForItsAuthorAdminsAndOthersOnlyWhileShared(): void
    {
        $viewer = $this->viewer();
        $id     = $this->store(self::P, 'Private');

        $this->assertTrue($this->opens($id), 'an administrator opens it');
        $this->assertNotNull(CustomReports::viewableOf($id, self::P));

        $this->assertFalse($this->asUser($viewer, fn () => $this->opens($id)), 'unshared: another reader is refused');
        $this->assertNull($this->asUser($viewer, fn () => CustomReports::viewableOf($id, self::P)));

        $this->share($id, true);
        $this->assertTrue($this->asUser($viewer, fn () => $this->opens($id)), 'shared: it opens for them');

        $this->share($id, false);
        $this->assertFalse($this->asUser($viewer, fn () => $this->opens($id)), 'unshared again: closed');

        // Their own, unshared, opens for them.
        $saved = CustomReports::save(['name' => 'Mine', 'definition' => $this->definition('Mine')],
            (string) $viewer->get('user_id'), self::P);
        $this->assertTrue($saved['ok'], (string) $saved['error']);
        $this->reports[] = $saved['id'];

        $this->assertTrue($this->asUser($viewer, fn () => $this->opens($saved['id'])), 'the author opens their own');
    }

    public function testMayViewIsTheAuthorASharedReportOrAnAdministrator(): void
    {
        $private = ['user_id' => 'a', 'is_shared' => 0];
        $legacy  = ['user_id' => 'a', 'is_shared' => null];
        $shared  = ['user_id' => 'a', 'is_shared' => 1];

        $this->assertTrue(CustomReports::mayView($private, 'a'));
        $this->assertFalse(CustomReports::mayView($private, 'b'));
        $this->assertFalse(CustomReports::mayView($legacy, 'b'), 'a row from before the column is private');
        $this->assertTrue(CustomReports::mayView($shared, 'b'));
        $this->assertTrue(CustomReports::mayView($private, 'b', true));
        $this->assertFalse(CustomReports::mayView($private, ''));
        $this->assertFalse(CustomReports::mayView(null, 'a', true));
        $this->assertFalse(CustomReports::mayEdit($shared, 'b'), 'shared is not editable by others');
    }

    /** A reader may not star a report they may not open. */
    public function testAnUnsharedReportOfSomeoneElseIsNotStarred(): void
    {
        $viewer = $this->viewer();
        $id     = $this->store(self::P);

        $this->asUser($viewer, function () use ($id) {
            (new \OWA\Module\Base\Controller\CustomReportMarkFavorite(['customReportId' => $id, 'propertyId' => self::P]))->action();
        });

        $this->assertFalse(Favorites::isFavorite($id, (string) $viewer->get('user_id')));
    }

    /** A funnel follows the same rule: drawn for another reader only while shared. */
    public function testAnUnsharedFunnelIsNotDrawnForAnotherReader(): void
    {
        $viewer = $this->viewer();
        $id     = $this->storeFunnel(self::P);
        CoreAPI::dbSingleton()->query("UPDATE owa_custom_report SET user_id = ? WHERE id = ?", [self::AUTHOR, $id]);

        $funnel = function () use ($id) {
            $c = new \OWA\Module\Base\Controller\VisualizationFunnel(['reportId' => 'custom-' . $id, 'propertyId' => self::P]);
            $m = new \ReflectionMethod($c, 'visualization');

            return $m->invoke($c);
        };

        $this->assertNull($this->asUser($viewer, $funnel), 'unshared');
        $this->share($id, true);
        $this->assertNotNull($this->asUser($viewer, $funnel), 'shared');
    }

    public function testTheEditorRefusesAnotherPropertysReport(): void
    {
        $id = $this->store(self::P);

        $data = (array) (new \OWA\Module\Base\Controller\CustomReportEdit([
            'do'             => 'base.customReportEdit',
            'customReportId' => $id,
            'propertyId'     => self::Q,
        ]))->doAction();

        $this->assertNull($data['custom_report'] ?? null);
        $this->assertSame('', (string) ($data['custom_report_id'] ?? ''));
        $this->assertSame('That report no longer exists.', $data['custom_report_error'] ?? '');

        $own = (array) (new \OWA\Module\Base\Controller\CustomReportEdit([
            'do'             => 'base.customReportEdit',
            'customReportId' => $id,
        ]))->doAction();

        $this->assertSame($id, (string) ($own['custom_report_id'] ?? ''), 'no Property named: its own');
        $this->assertSame(self::P, (string) ($own['propertyId'] ?? ''));
    }

    /**
     * The builder's reason for a refused save comes from base.customReportSave
     * in-process; a request carrying one shows nothing and draws the stored
     * report, not what the request typed.
     */
    public function testTheBuilderShowsNoReasonTheRequestCarries(): void
    {
        $id = $this->store(self::P, 'Stored name');

        $data = (array) (new \OWA\Module\Base\Controller\CustomReportEdit([
            'do'                => 'base.customReportEdit',
            'customReportId'    => $id,
            'customReportError' => 'Typed into the URL',
            'customReportName'  => 'Also from the URL',
        ]))->doAction();

        $this->assertSame('', (string) ($data['custom_report_error'] ?? ''));
        $this->assertSame('Stored name', (string) ($data['custom_report_name'] ?? ''));

        $refused = new \OWA\Module\Base\Controller\CustomReportEdit([
            'do'               => 'base.customReportEdit',
            'customReportId'   => $id,
            'customReportName' => 'As submitted',
        ]);
        $refused->refusedWith('Why it was refused.');
        $data = (array) $refused->doAction();

        $this->assertSame('Not saved. Why it was refused. Your changes are still in the form.',
            (string) ($data['custom_report_error'] ?? ''));
        $this->assertSame('As submitted', (string) ($data['custom_report_name'] ?? ''));
    }

    public function testAnEditFromAnotherPropertyIsRefusedAndChangesNothing(): void
    {
        $id = $this->store(self::P, 'Untouched');

        $refused = CustomReports::save(['id' => $id, 'name' => 'Moved', 'definition' => $this->definition('Moved')],
            self::AUTHOR, self::Q);

        $this->assertFalse($refused['ok']);
        $this->assertSame('That report does not exist.', $refused['error']);

        $save = new \OWA\Module\Base\Controller\CustomReportSave([
            'customReportId'         => $id,
            'customReportName'       => 'Moved',
            'customReportDefinition' => json_encode($this->definition('Moved')),
            'propertyId'             => self::Q,
        ]);

        // Refused back to the builder, which is drawn.
        ob_start();
        $save->action();
        ob_end_clean();

        $row = $this->row($id);

        $this->assertSame('Untouched', $row['name']);
        $this->assertSame(self::P, (string) $row['property_id']);

        $this->assertTrue(CustomReports::save(['id' => $id, 'name' => 'Renamed', 'definition' => $this->definition('Renamed')],
            self::AUTHOR, self::P)['ok'], 'on its own Property');
    }

    public function testADeleteFromAnotherPropertyIsRefused(): void
    {
        $id = $this->store(self::P);

        $delete = new \OWA\Module\Base\Controller\CustomReportDelete(['customReportId' => $id, 'propertyId' => self::Q]);
        $delete->action();

        $this->assertSame(2513, $this->data($delete)['status_code'] ?? null);
        $this->assertNotSame([], $this->row($id), 'still there');

        $delete = new \OWA\Module\Base\Controller\CustomReportDelete(['customReportId' => $id]);
        $delete->action();

        $this->assertSame(2512, $this->data($delete)['status_code'] ?? null, 'no Property named: its own');
        $this->assertSame(self::P, (string) ($this->data($delete)['propertyId'] ?? ''), 'back to its roster');
        $this->assertSame([], $this->row($id));
    }

    /**
     * edit_reports is the role's; deleting a report also needs its Property
     * on the author's access list. The author is a viewer given edit_reports.
     */
    public function testAnAuthorWhoseAccessWasRemovedCannotDeleteTheirReport(): void
    {
        $user  = $this->viewer();
        $saved = CustomReports::save(['name' => 'Revoked author', 'definition' => $this->definition('Revoked author')],
            (string) $user->get('user_id'), self::P);
        $this->assertTrue($saved['ok'], (string) $saved['error']);
        $this->reports[] = $saved['id'];

        // The grants are read again each time (loadNewUserByObject()).
        $mayDelete = function () use ($user, $saved): bool {
            $su = $this->serviceUser($user);
            $su->capabilities[] = 'edit_reports';

            $delete = new \OWA\Module\Base\Controller\CustomReportDelete(['customReportId' => $saved['id']]);

            return (bool) (new ReflectionMethod($delete, 'isCurrentUserCapable'))->invoke($delete, $su);
        };

        $this->assertTrue($mayDelete(), 'the author, with access to P');

        CoreAPI::dbSingleton()->query('DELETE FROM owa_site_user WHERE user_id = ?', [$user->get('id')]);

        $this->assertFalse($mayDelete(), 'the author, once P was taken away');
        $this->assertNotSame([], $this->row($saved['id']), 'still there');
    }

    public function testStarringFromAnotherPropertyIsRefused(): void
    {
        $id = $this->store(self::P);

        // The controller stars for the signed-in reader.
        $user = CoreAPI::getCurrentUser();
        $was  = $user->getUserData('user_id');
        $user->setUserData('user_id', self::AUTHOR);

        try {
            (new \OWA\Module\Base\Controller\CustomReportMarkFavorite(['customReportId' => $id, 'propertyId' => self::Q]))->action();

            $this->assertFalse(Favorites::isFavorite($id, self::AUTHOR));

            (new \OWA\Module\Base\Controller\CustomReportMarkFavorite(['customReportId' => $id, 'propertyId' => self::P]))->action();

            $this->assertTrue(Favorites::isFavorite($id, self::AUTHOR), 'starred on its own Property');
        } finally {
            $user->setUserData('user_id', $was);
        }
    }

    /** The funnel refusals say what happened, not that something could not be deleted. */
    public function testTheFunnelRefusalsHaveMessagesOfTheirOwn(): void
    {
        $_owa_messages = [];
        require __DIR__ . '/../conf/messages.php';

        $this->assertSame('That funnel does not exist.', $_owa_messages[2514]['message'] ?? null);
        $this->assertSame('That funnel belongs to another user.', $_owa_messages[2515]['message'] ?? null);
    }

    /**
     * A reader who is not an administrator stars a report with the propertyId
     * its links carry, or with none: view_reports is checked on the report's
     * Property, not on a siteId the request does not have.
     */
    public function testAReaderStarsAReportWithOnlyItsProperty(): void
    {
        $viewer = $this->viewer();
        $id     = $this->store(self::P, 'Property fixture', ['is_shared' => 1]);
        $su     = $this->serviceUser($viewer);

        $capable = function (array $params) use ($su): bool {
            $star = new \OWA\Module\Base\Controller\CustomReportMarkFavorite($params);
            $m    = new \ReflectionMethod($star, 'isCurrentUserCapable');

            return $m->invoke($star, $su);
        };

        $this->assertTrue($capable(['customReportId' => $id, 'propertyId' => self::P]), 'its propertyId alone');
        $this->assertTrue($capable(['customReportId' => $id]), 'no Property named: its own');
        $this->assertFalse($capable(['customReportId' => $id, 'propertyId' => self::Q]), 'a Property it may not see');

        $this->asUser($viewer, function () use ($id) {
            (new \OWA\Module\Base\Controller\CustomReportMarkFavorite(['customReportId' => $id, 'propertyId' => self::P]))->action();
        });

        $this->assertTrue(Favorites::isFavorite($id, (string) $viewer->get('user_id')));
    }

    public function testAFunnelOfAnotherPropertyIsNotEditedSavedOrDrawn(): void
    {
        $id = $this->storeFunnel(self::P);

        $edit = (array) (new \OWA\Module\Base\Controller\VisualizationEdit([
            'do'              => 'base.visualizationEdit',
            'visualizationId' => $id,
            'propertyId'      => self::Q,
        ]))->doAction();

        $this->assertSame(2514, $edit['status_code'] ?? null, 'That funnel does not exist.');
        $this->assertSame('base.customReports', $edit['do'] ?? '');

        $save = new \OWA\Module\Base\Controller\VisualizationSave([
            'visualizationId' => $id,
            'name'            => 'Moved funnel',
            'propertyId'      => self::Q,
        ]);
        $save->action();

        $this->assertSame(2514, $this->data($save)['status_code'] ?? null);
        $this->assertSame('Property fixture funnel', $this->row($id)['name']);
        $this->assertSame(self::P, (string) $this->row($id)['property_id']);

        $funnel = static function (array $params) {
            return new class($params) extends \OWA\Module\Base\Controller\VisualizationFunnel {
                public function stored()
                {
                    return $this->visualization();
                }
            };
        };

        $this->assertNull($funnel(['reportId' => 'custom-' . $id, 'propertyId' => self::Q])->stored());
        $this->assertSame($id, (string) ($funnel(['reportId' => 'custom-' . $id])->stored()['id'] ?? ''),
            'no Property named: its own');
    }

    /** Make a stored report name a dimension that does not exist. */
    private function makeUndrawable(string $id): void
    {
        $definition = $this->definition();
        $definition['widgets'][0]['query']['dimensions'] = [ 'aDimensionThatNoLongerExists' ];

        CoreAPI::dbSingleton()->query('UPDATE owa_custom_report SET definition = ? WHERE id = ?',
            [json_encode($definition), $id]);
    }

    /**
     * Run $fn with no one signed in, then put the current user back as it was.
     */
    private function signedOut(callable $fn)
    {
        $current = CoreAPI::getCurrentUser();
        $fresh   = new \OWA\Module\Base\Classes\ServiceUser();
        $fields  = array_filter((new \ReflectionObject($current))->getProperties(), fn ($p) => !$p->isStatic());
        $saved   = [];

        foreach ($fields as $field) {
            $saved[$field->getName()] = $field->getValue($current);
            $field->setValue($current, $field->getValue($fresh));
        }

        try {
            return $fn();
        } finally {
            foreach ($fields as $field) {
                $field->setValue($current, $saved[$field->getName()]);
            }
        }
    }

    /** The report page for a reportId: [data or [], what it printed, HTTP status]. */
    private function reportPage(string $reportId): array
    {
        \OWA\Core\Response::begin();
        ob_start();
        $out  = (new \OWA\Module\Base\Controller\Report([
            'reportId'   => $reportId,
            'propertyId' => self::P,
            'period'     => 'last_thirty_days',
        ]))->doAction();
        $html = ob_get_clean() . (is_string($out) ? $out : '');
        $code = \OWA\Core\Response::current()->status();
        \OWA\Core\Response::begin();

        return [is_array($out) ? $out : [], $html, $code];
    }

    /**
     * A user's own version of a shipped report is drawn through the report
     * page, for them, on its Property: the page reads the Property pre()
     * resolved. A version on another Property, or another user's, leaves the
     * shipped report drawn.
     */
    public function testYourVersionOfAShippedReportIsDrawnOnItsPropertyForYouAlone(): void
    {
        $shipped = \OWA\Module\Base\Classes\ReportOverrides::shipped('dashboard');
        $edited  = $shipped;
        $dropped = array_pop($edited['widgets'])['id'];

        $reader    = $this->viewer();
        $other     = $this->viewer();
        $elsewhere = $this->viewer();

        foreach ([[$reader, self::P], [$elsewhere, self::Q]] as [$user, $property]) {
            $saved = \OWA\Module\Base\Classes\ReportOverrides::save(
                'dashboard', '', $edited, (string) $user->get('user_id'), $property);

            $this->assertTrue($saved['ok'], (string) $saved['error']);
            $this->reports[] = $saved['id'];

            if ($user === $reader) {
                $mine = $saved['id'];
            }
        }

        $ids = fn (array $data): array => array_column((array) ($data['widgets'] ?? []), 'id');

        [$data] = $this->asUser($reader, fn () => $this->reportPage('dashboard'));

        $this->assertSame($mine, (string) ($data['report_override']['id'] ?? ''), 'the reader\'s version is the one drawn');
        $this->assertSame(self::P, (string) ($data['currentPropertyId'] ?? ''));
        $this->assertNotContains($dropped, $ids($data));
        $this->assertCount(count($edited['widgets']), $ids($data));
        $this->assertContains('Edited', (array) ($data['title_tags'] ?? []));

        foreach (['another user' => $other, 'a version on another Property' => $elsewhere] as $case => $user) {
            [$data] = $this->asUser($user, fn () => $this->reportPage('dashboard'));

            $this->assertArrayNotHasKey('report_override', $data, $case);
            $this->assertContains($dropped, $ids($data), $case);
            $this->assertNotContains('Edited', (array) ($data['title_tags'] ?? []), $case);
        }
    }

    /**
     * Signed out, a custom report id is answered with the login form whether
     * or not a report has it, and nothing about the report is shown.
     */
    public function testASignedOutReaderGetsTheLoginFormWhetherOrNotTheReportExists(): void
    {
        $id = $this->store(self::P, 'Undrawable fixture');
        $this->makeUndrawable($id);

        foreach (['custom-' . $id, 'custom-7781999999999999'] as $reportId) {
            [$data, $html] = $this->signedOut(fn () => $this->reportPage($reportId));

            $this->assertSame('redirect', $data['view_method'] ?? null, $reportId);
            $this->assertSame('base.loginForm', $data['do'] ?? null, $reportId);
            $this->assertStringNotContainsString('aDimensionThatNoLongerExists', $html . json_encode($data), $reportId);
        }
    }

    /**
     * Why a report cannot be drawn is told to a reader who may open it; to a
     * reader who may not, it is not found.
     */
    public function testWhyAReportCannotBeDrawnIsToldOnlyToAReaderWhoMayOpenIt(): void
    {
        $id     = $this->store(self::P, 'Undrawable fixture');
        $viewer = $this->viewer();
        $this->makeUndrawable($id);

        [, $html, $code] = $this->asUser($viewer, fn () => $this->reportPage('custom-' . $id));

        $this->assertSame(404, $code, 'not shared with the viewer');
        $this->assertStringNotContainsString('aDimensionThatNoLongerExists', $html);
        $this->assertStringNotContainsString('This saved report cannot be drawn', $html);

        $this->share($id, true);

        [, $html, $code] = $this->asUser($viewer, fn () => $this->reportPage('custom-' . $id));

        $this->assertSame(500, $code, 'shared with the viewer');
        $this->assertStringContainsString('aDimensionThatNoLongerExists', $html);

        // The administrator of setUp() may open every report.
        [, $html] = $this->reportPage('custom-' . $id);
        $this->assertStringContainsString('aDimensionThatNoLongerExists', $html);
    }
}
