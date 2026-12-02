<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';

use OWA\Module\Base\Classes\CustomReports;
use OWA\Module\Base\Controller\CustomReportDelete;
use OWA\Module\Base\Controller\CustomReportEdit;
use OWA\Module\Base\Controller\CustomReportSave;
use OWA\Module\Base\Controller\VisualizationEdit;
use OWA\Module\Base\Controller\VisualizationSave;

/**
 * Every way out of the report and funnel editors lands on the period, the
 * comparison and the Property the editor was opened with.
 *
 * Driven the way a browser drives it: the editor is rendered, the URL its form
 * posts to (or its link points at) is read off the page, and the controller is
 * run with that URL's parameters and the posted fields. The redirect it answers
 * is read as Lib::redirectToView() would build it.
 */
final class EditorKeepsPeriodTest extends RestControllerTestCase
{
    /** @var array{id: mixed, user_id: string}|null null when setUp() skipped */
    private $author = null;

    /** @var string */
    private $property = '';

    /** @var mixed */
    private $requestType = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->author = $this->authenticateAs('admin');

        // The editors are screens: under REST, pre() draws none of their chrome.
        $this->requestType = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::UI);

        $site           = $this->makeSite('period');
        $this->property = (string) \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($site['site_id']);
    }

    protected function tearDown(): void
    {
        // Runs after a skip too (no database), when setUp() set nothing.
        if ($this->author !== null) {
            foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
                    'SELECT id FROM owa_custom_report WHERE user_id = ?', [$this->author['user_id']]) as $row) {
                CustomReports::delete((string) ((array) $row)['id']);
            }

            \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->requestType);
        }

        parent::tearDown();
    }

    /**
     * A preset period with a preset comparison, and a date range with a
     * date-range comparison: what the editor's links carry for each.
     *
     * @return array<string, array{0: array<string, string>}>
     */
    public static function periods(): array
    {
        return [
            'a preset, compared to the previous period' => [[
                'period'  => 'last_thirty_days',
                'compare' => 'previous_period',
            ]],
            'a date range, compared to another' => [[
                'startDate'        => '20261001',
                'endDate'          => '20261015',
                'compare'          => 'date_range',
                'compareStartDate' => '20260901',
                'compareEndDate'   => '20260915',
            ]],
        ];
    }

    /** The editor's page for these request params. */
    private function page(string $class, array $params): string
    {
        \OWA\Core\Response::begin();

        try {
            $data = (new $class($params))->doAction();

            return $this->render($data);
        } finally {
            \OWA\Core\Response::begin();
        }
    }

    /** @param mixed $data a controller's answer */
    private function render($data): string
    {
        $this->assertIsArray($data);
        $this->assertSame('base.report', $data['view'] ?? null, (string) ($data['error_msg'] ?? 'not the editor'));

        return (string) \OWA\Core\CoreAPI::displayView($data);
    }

    /**
     * The URL an element of the page points at, as its parameters.
     *
     * @return array<string, string>
     */
    private function urlParams(string $html, string $xpath, string $attribute): array
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML($html);
        libxml_clear_errors();

        $nodes = (new \DOMXPath($doc))->query($xpath);

        $this->assertSame(1, $nodes->length, "one $xpath on the page");

        parse_str((string) parse_url((string) $nodes->item(0)->getAttribute($attribute), PHP_URL_QUERY), $params);

        return $params;
    }

    /**
     * Where a controller's answer redirects, as the parameters of the URL.
     *
     * @return array<string, string>
     */
    private function redirect(\OWA\Core\Controller $controller): array
    {
        $data = (array) $controller->data;

        $this->assertSame('redirect', $data['view_method'] ?? null, 'a redirect');

        parse_str(\OWA\Core\Lib::buildRedirectQuery($data, '', ['view_method', 'auth_status']), $params);

        return $params;
    }

    private function assertKeeps(array $state, array $params, string $where): void
    {
        foreach ($state as $key => $value) {
            $this->assertSame($value, $params[$key] ?? null, "$where: $key");
        }

        $this->assertSame($this->property, $params['propertyId'] ?? null, "$where: propertyId");
    }

    private function definition(): string
    {
        return (string) json_encode([
            'widgets' => [[
                'type'  => 'grid',
                'id'    => 'pages',
                'title' => 'Pages',
                'query' => ['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ]],
            ]],
        ]);
    }

    private function stored(): string
    {
        $saved = CustomReports::save(['name' => 'Kept period', 'definition' => $this->definition()],
            $this->author['user_id'], $this->property);

        $this->assertTrue($saved['ok'], (string) $saved['error']);

        return (string) $saved['id'];
    }

    /** @dataProvider periods */
    public function testSavingANewReportLandsOnThePeriod(array $state): void
    {
        $editor = $this->page(CustomReportEdit::class, ['propertyId' => $this->property] + $state);

        $save = new CustomReportSave($this->urlParams($editor, '//form[@id="customReportForm"]', 'action') + [
            'customReportName'       => 'Kept period',
            'customReportDefinition' => $this->definition(),
            'propertyId'             => $this->property,
        ]);
        $save->action();

        $to = $this->redirect($save);

        $this->assertSame('base.report', $to['do'] ?? null);
        $this->assertKeeps($state, $to, 'create');
    }

    /** @dataProvider periods */
    public function testSavingAnEditLandsOnThePeriod(array $state): void
    {
        $id     = $this->stored();
        $editor = $this->page(CustomReportEdit::class, ['customReportId' => $id, 'propertyId' => $this->property] + $state);

        $save = new CustomReportSave($this->urlParams($editor, '//form[@id="customReportForm"]', 'action') + [
            'customReportId'         => $id,
            'customReportName'       => 'Kept period, renamed',
            'customReportDefinition' => $this->definition(),
            'propertyId'             => $this->property,
        ]);
        $save->action();

        $to = $this->redirect($save);

        $this->assertSame('custom-' . $id, $to['reportId'] ?? null);
        $this->assertKeeps($state, $to, 'edit');
    }

    /**
     * Your version of the Dashboard: Save, then Reset to default, each back
     * on the Dashboard over the same period.
     *
     * @dataProvider periods
     */
    public function testSavingAndResettingYourVersionOfTheDashboardLandOnThePeriod(array $state): void
    {
        $open   = ['replaces' => 'dashboard', 'propertyId' => $this->property] + $state;
        $editor = $this->page(CustomReportEdit::class, $open);

        $shipped = (array) \OWA\Module\Base\Classes\ReportOverrides::shipped('dashboard');
        array_pop($shipped['widgets']);

        $save = new CustomReportSave($this->urlParams($editor, '//form[@id="customReportForm"]', 'action') + [
            'replaces'               => 'dashboard',
            'customReportName'       => (string) ($shipped['title'] ?? 'Dashboard'),
            'customReportDefinition' => (string) json_encode($shipped),
            'propertyId'             => $this->property,
        ]);
        $save->action();

        $to = $this->redirect($save);

        $this->assertSame('dashboard', $to['reportId'] ?? null);
        $this->assertKeeps($state, $to, 'your version');

        // Reopened on your version, which now has Reset to default.
        $editor = $this->page(CustomReportEdit::class, $open);
        $reset  = new CustomReportDelete($this->urlParams($editor, '//a[@data-ui="custom-report-editor:reset"]', 'href'));
        $reset->action();

        $to = $this->redirect($reset);

        $this->assertSame(2517, (int) ($to['status_code'] ?? 0), 'reset');
        $this->assertSame('dashboard', $to['reportId'] ?? null);
        $this->assertKeeps($state, $to, 'reset');
    }

    /** @dataProvider periods */
    public function testDeletingAReportLandsOnTheRosterOnThePeriod(array $state): void
    {
        $id     = $this->stored();
        $editor = $this->page(CustomReportEdit::class, ['customReportId' => $id, 'propertyId' => $this->property] + $state);

        $delete = new CustomReportDelete($this->urlParams($editor, '//a[contains(@class, "owa_builderDelete")]', 'href'));
        $delete->action();

        $to = $this->redirect($delete);

        $this->assertSame('base.customReports', $to['do'] ?? null);
        $this->assertSame(2512, (int) ($to['status_code'] ?? 0));
        $this->assertKeeps($state, $to, 'delete');
    }

    /**
     * A refused save draws the editor again, and its form still posts the
     * period.
     *
     * @dataProvider periods
     */
    public function testARefusedSaveKeepsThePeriodInTheEditor(array $state): void
    {
        $editor = $this->page(CustomReportEdit::class, ['propertyId' => $this->property] + $state);

        $save = new CustomReportSave($this->urlParams($editor, '//form[@id="customReportForm"]', 'action') + [
            'customReportName'       => 'Refused',
            'customReportDefinition' => (string) json_encode(['widgets' => []]),
            'propertyId'             => $this->property,
        ]);

        \OWA\Core\Response::begin();

        try {
            $again = $this->render($save->action());
        } finally {
            \OWA\Core\Response::begin();
        }

        $this->assertStringContainsString('Not saved.', $again);
        $this->assertKeeps($state, $this->urlParams($again, '//form[@id="customReportForm"]', 'action'), 'refused');
    }

    /** @dataProvider periods */
    public function testCancelGoesBackOnThePeriod(array $state): void
    {
        $id = $this->stored();

        foreach ([
            'report editor' => [CustomReportEdit::class, ['customReportId' => $id], 'customReportCancel'],
            'your version'  => [CustomReportEdit::class, ['replaces' => 'dashboard'], 'customReportCancel'],
            'funnel editor' => [VisualizationEdit::class, [], 'owa_funnelCancel'],
        ] as $case => [$class, $params, $cancel]) {
            $editor = $this->page($class, $params + ['propertyId' => $this->property] + $state);

            $this->assertKeeps($state, $this->urlParams($editor, sprintf('//a[@id="%s"]', $cancel), 'href'), $case);
        }
    }

    /** @return array<string, mixed> a funnel as the builder posts one */
    private function funnelFields(): array
    {
        return [
            'name'                  => 'Kept period funnel',
            'visualizationType'     => 'funnel',
            'propertyId'            => $this->property,
            'stepName'              => [''],
            'stepEvent'             => ['page_view'],
            'stepCustomEvent'       => [''],
            'stepMatch'             => ['all'],
            'stepConditionProperty' => [['page_path']],
            'stepConditionOperator' => [['exact']],
            'stepConditionValue'    => [['/pricing']],
        ];
    }

    /**
     * Save, a refusal back to the funnel editor, and Delete.
     *
     * @dataProvider periods
     */
    public function testTheFunnelEditorsExitsLandOnThePeriod(array $state): void
    {
        $editor = $this->page(VisualizationEdit::class, ['propertyId' => $this->property] + $state);
        $action = $this->urlParams($editor, '//form[@id="owa_funnelForm"]', 'action');

        $save = new VisualizationSave($action + $this->funnelFields());
        $save->action();

        $to = $this->redirect($save);

        $this->assertSame('base.report', $to['do'] ?? null);
        $this->assertKeeps($state, $to, 'funnel save');

        $refused = new VisualizationSave(['name' => ''] + $action + $this->funnelFields());
        $refused->validate();
        (new \ReflectionProperty(\OWA\Core\Controller::class, 'v'))->getValue($refused)->doValidations();
        $refused->errorAction();

        $to = $this->redirect($refused);

        $this->assertSame('base.visualizationEdit', $to['do'] ?? null);
        $this->assertKeeps($state, $to, 'funnel refused');

        $id     = substr((string) $save->data['reportId'], strlen(\OWA\Module\Base\Controller\Report::CUSTOM_PREFIX));
        $editor = $this->page(VisualizationEdit::class, ['visualizationId' => $id, 'propertyId' => $this->property] + $state);

        $delete = new CustomReportDelete($this->urlParams($editor, '//div[@class="owa_editorFoot"]/form', 'action') + [
            'customReportId' => $id,
            'propertyId'     => $this->property,
        ]);
        $delete->action();

        $to = $this->redirect($delete);

        $this->assertSame(2512, (int) ($to['status_code'] ?? 0));
        $this->assertKeeps($state, $to, 'funnel delete');
    }
}
