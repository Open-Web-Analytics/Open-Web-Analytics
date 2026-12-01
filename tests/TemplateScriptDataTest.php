<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

/**
 * A screen's behaviour is in the reporting bundle (modules/Base/src/reporting),
 * and its template hands it data: a <script type="application/json"> blob or
 * data-* attributes, never PHP inside JavaScript.
 *
 * The data blobs are read back from the rendered screens, so what the
 * JavaScript is handed is the server's own lists.
 */
final class TemplateScriptDataTest extends TestCase
{
    /**
     * The templates that still carry inline JavaScript, and how many blocks.
     *
     * The tracker tags are R6's. nav_shell.php's runs before the first paint,
     * so a hidden column does not show and then go. sites_invocation.php's is
     * a tag shown as text, not run. None reads OWA: the reporting bundle loads
     * deferred (head.php).
     * A block of data
     * (type="application/json") or a script loaded by src is not code here.
     */
    private const INLINE_CODE_LEFT = [
        'Base/templates/js_bundle_tag.php'          => 1,
        'Base/templates/js_log_tag.php'             => 2,
        'Base/templates/nav_shell.php'              => 1,
        'Base/templates/sites_invocation.php'       => 1,
    ];

    private static $propertyId = '';
    private static $siteId     = '';
    private static $siteRowId  = '';

    public static function setUpBeforeClass(): void
    {
        if ( ! owa_test_db_available() ) {
            return;
        }

        $sm   = \OWA\Core\CoreAPI::supportClassFactory( 'base', 'siteManager' );
        $site = $sm->createSite( 'script-data-' . uniqid() . '.example.com', 'Script data fixture' );

        self::$propertyId = (string) $site->get( 'property_id' );
        self::$siteId     = (string) $site->get( 'site_id' );
        self::$siteRowId  = (string) $site->get( 'id' );
    }

    public static function tearDownAfterClass(): void
    {
        if ( self::$siteRowId !== '' ) {
            \OWA\Core\CoreAPI::entityFactory( 'base.site' )->delete( self::$siteRowId );
        }

        if ( self::$propertyId !== '' ) {
            owa_test_remove_property( self::$propertyId );
        }
    }

    protected function setUp(): void
    {
        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole( 'admin' );
        $user->setAuthStatus( true );
    }

    private function requireDb(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'Rendering a screen loads the site list.' );
        }
    }

    /**
     * Inline <script> blocks that are code, per template, in source order.
     *
     * @return array<string, int>  template (relative to modules/) => blocks
     */
    private static function inlineCode(): array
    {
        $out = [];

        foreach ( glob( \OWA\Core\Env::modulesDir() . '*/templates/*.php' ) as $file ) {

            preg_match_all( '~<script\b([^>]*)>~i', (string) file_get_contents( $file ), $tags );

            $code = array_filter( $tags[1], static function ( $attrs ) {

                return ! preg_match( '~\bsrc\s*=|\btype\s*=\s*"application/json"~i', $attrs );
            } );

            if ( $code ) {
                $out[ str_replace( \OWA\Core\Env::modulesDir(), '', $file ) ] = count( $code );
            }
        }

        ksort( $out );

        return $out;
    }

    public function testOnlyTheListedTemplatesStillCarryInlineCode(): void
    {
        $expected = array_filter( self::INLINE_CODE_LEFT );
        ksort( $expected );

        $this->assertSame( $expected, self::inlineCode() );
    }

    /** The JSON a rendered screen hands its module, by the element's data-ui. */
    private function config( string $html, string $hook ): array
    {
        $pattern = '~<script type="application/json" data-ui="' . preg_quote( $hook, '~' ) . '">(.*?)</script>~s';

        $this->assertSame( 1, preg_match( $pattern, $html, $m ), "no $hook data" );

        $data = json_decode( $m[1], true );

        $this->assertIsArray( $data, "$hook is not JSON" );

        return $data;
    }

    /** A screen's body, rendered through its controller and view as index.php does. */
    private function screen( string $controller, array $params ): string
    {
        $data = (array) ( new $controller( $params ) )->doAction();
        $view = \OWA\Core\CoreAPI::viewFactory( $data['view'], $data );
        $view->setData( $data );

        return (string) $view->assembleView( $data );
    }

    public function testTheReportEditorIsHandedTheServersOwnLists(): void
    {
        $this->requireDb();

        $html   = $this->screen( '\\OWA\\Module\\Base\\Controller\\CustomReportEdit', [ 'siteId' => self::$siteId ] );
        $config = $this->config( $html, 'custom-report-editor:config' );

        $this->assertSame( \OWA\Module\Base\Classes\CustomReports::timeDimensions(), $config['timeDimensions'] );
        $this->assertSame( \OWA\Module\Base\Classes\CustomReports::CHART_TYPES, $config['chartTypes'] );
        $this->assertSame( \OWA\Module\Base\Classes\CustomReports::UNGROUPED_TYPES, $config['ungroupedTypes'] );
        $this->assertSame( \OWA\Module\Base\Classes\CustomReports::FULL_WIDTH_TYPES, $config['fullWidthTypes'] );
        $this->assertSame( \OWA\Module\Base\Classes\CustomReports::MORE_LABEL, $config['moreLabel'] );
        $this->assertSame( \OWA\Core\ReportGrid::COLUMNS, $config['columns'] );
        $this->assertSame( array_keys( \OWA\Module\Base\Classes\CustomReports::WIDTHS ), array_column( $config['widths'], 0 ) );
        $this->assertNotEmpty( $config['metrics'] );

        foreach ( $config['metrics'] as $choice ) {
            $this->assertTrue( \OWA\Module\Base\Classes\CustomReports::isMetric( $choice['name'] ), "{$choice['name']} is not a metric" );
        }
        $this->assertGreaterThan( 0, $config['maxWidgets'] );
        $this->assertSame( [], $config['definition'], 'a new report starts empty' );
    }

    public function testTheFunnelBuilderIsHandedItsPreviewLink(): void
    {
        $this->requireDb();

        $html   = $this->screen( '\\OWA\\Module\\Base\\Controller\\VisualizationEdit', [ 'propertyId' => self::$propertyId ] );
        $config = $this->config( $html, 'funnel-editor:config' );

        $this->assertStringContainsString( 'base.visualizationPreview', $config['previewUrl'] );
        $this->assertStringContainsString( 'last_thirty_days', $config['previewUrl'] );
        $this->assertGreaterThan( 0, $config['maxSteps'] );
        $this->assertIsArray( $config['dimensions'] );
    }

    /** The bell is handed each Ajax action and its nonce. */
    public function testTheBellIsHandedItsAjaxActions(): void
    {
        $this->requireDb();

        $html = $this->screen( '\\OWA\\Module\\Base\\Controller\\CustomReports', [ 'siteId' => self::$siteId ] );

        foreach ( [ 'read' => 'base.notificationsAjax', 'mark-read' => 'base.notificationMarkReadAjax',
                    'dismiss' => 'base.notificationDismissAjax' ] as $which => $action ) {

            $this->assertSame( 1, preg_match( '~data-owa-notifications-' . $which . '="([^"]+)"~', $html, $m ), "no $which URL" );
            parse_str( (string) parse_url( html_entity_decode( $m[1] ), PHP_URL_QUERY ), $query );
            $this->assertSame( [ 'do' => $action ], $query, "$which URL" );

            $this->assertSame( 1, preg_match( '~data-owa-notifications-' . $which . '-nonce="([^"]+)"~', $html, $m ), "no $which nonce" );
            $this->assertSame( \OWA\Core\CoreAPI::createNonce( $action ), $m[1] );
        }
    }

    /** Every page with the header loads the bundle its menus are in, an error page included. */
    public function testAnErrorPageLoadsTheHeadersCode(): void
    {
        $this->requireDb();

        $data = [ 'view' => 'base.error', 'error_msg' => 'Refused.' ];
        $view = \OWA\Core\CoreAPI::viewFactory( 'base.error', $data );
        $view->setData( $data );
        $html = (string) $view->assembleView( $data );

        $this->assertStringContainsString( 'id="owa_helpMenuToggle"', $html );
        $this->assertStringContainsString( 'base/dist/owa.reporting-combined-min.js', $html );
    }

    /** Every element of a hook's data on a rendered page, in document order. */
    private function configs( string $html, string $hook ): array
    {
        preg_match_all( '~<script type="application/json" data-ui="' . preg_quote( $hook, '~' ) . '">(.*?)</script>~s', $html, $m );

        return array_map( static function ( $json ) {

            return json_decode( $json, true );
        }, $m[1] );
    }

    /**
     * A shipped report's page, drawn as though its Property had reporting data
     * (a fixture Property has no cube, and the page would say so instead).
     *
     * @param array<string, array<string, string>>|null $metricSets the site's sets, when given
     */
    private function report( string $reportId, ?array $metricSets = null ): string
    {
        $controller = new \OWA\Core\ConfiguredReport(
            [ 'reportId' => $reportId, 'propertyId' => self::$propertyId, 'period' => 'last_thirty_days' ] );

        $controller->setDefinition( (array) json_decode( (string) file_get_contents(
            \OWA\Core\Env::modulesDir() . 'Base/reports/' . $reportId . '.json' ), true ) );

        ( new \ReflectionProperty( \OWA\Core\ReportController::class, 'reads_reporting_data' ) )->setValue( $controller, false );

        $data = (array) $controller->doAction();

        if ( $metricSets !== null ) {
            $data['metricSets'] = $metricSets;
        }

        return (string) \OWA\Core\CoreAPI::displayView( $data );
    }

    /**
     * Each widget is handed over as the global its explorer is published as,
     * the element it draws into, its query and what it is told to draw;
     * the set names the trend and grid that are linked.
     */
    public function testAReportHandsOverEachWidget(): void
    {
        $this->requireDb();

        $html    = $this->report( 'pages' );
        $widgets = array_column( $this->configs( $html, 'report-widget:config' ), null, 'name' );

        $this->assertSame( [ 'trend', 'dim' ], array_keys( $widgets ) );

        foreach ( $widgets as $name => $widget ) {

            $this->assertStringContainsString( 'id="' . $widget['container'] . '"', $html, "$name draws into an element the page does not have" );
            $this->assertTrue( $widget['load'], "$name is not loaded" );

            $this->assertArrayNotHasKey( 'url', $widget, "$name is handed a link, not its query" );
            $this->assertNotEmpty( $widget['query']['metrics'] ?? '', "$name's query names no metrics" );
            $this->assertSame( [], array_intersect( [ 'do', 'module', 'version', 'format', 'nonce' ], array_keys( $widget['query'] ) ),
                "$name's query names a route" );
        }

        $this->assertSame( 'trend-chart', $widgets['trend']['container'] );
        $this->assertSame( [ 'makeAreaChart', [ [ 'x' => 'date', 'y' => 'pageViews' ] ], 'trend-chart' ], $widgets['trend']['queue'][0] );
        $this->assertSame( [ 'makeMetricBoxes', 'trend-metrics' ], $widgets['trend']['queue'][1] );
        $this->assertSame( 'sessions', $widgets['trend']['options']['sparkline']['metric'] );
        $this->assertSame( [ [ 'refreshGrid' ] ], $widgets['dim']['queue'] );
        $this->assertNotEmpty( $widgets['dim']['options']['grid']['rowActions'] );

        $sets = $this->configs( $html, 'report-widgets:set' );

        $this->assertCount( 1, $sets );
        $this->assertSame( [ 'trend', 'dim' ], $sets[0]['link'] );
        $this->assertArrayNotHasKey( 'tab', $sets[0], 'a report with metrics of its own is not drawn per set' );
        $this->assertSame( [], $this->configs( $html, 'report-widgets:tabs' ) );
    }

    /**
     * A report drawn per metric set hands over each set's tab and the result
     * sets it loads; its widgets wait for the tab, and the tabs are built for
     * the report report.php creates.
     */
    public function testAReportDrawnPerMetricSetHandsOverItsTabs(): void
    {
        $this->requireDb();

        $html = $this->report( 'browsers', [
            'site_usage' => [ 'label' => 'Site Usage', 'metrics' => [ 'sessions' ], 'chartMetric' => 'sessions' ],
            'ecommerce'  => [ 'label' => 'Sales & returns', 'metrics' => [ 'transactions' ], 'chartMetric' => 'transactions' ],
        ] );

        $item = $this->configs( $html, 'report:item' );
        $this->assertCount( 1, $item, 'the report hands over its object' );
        $m = [ 1 => $item[0]['dom_id'] ?? null ];
        $domId = $m[1];

        $widgets = array_column( $this->configs( $html, 'report-widget:config' ), null, 'name' );
        $sets    = $this->configs( $html, 'report-widgets:set' );

        $this->assertSame( [ 'owaSet_site_usage', 'owaSet_ecommerce' ], array_map( static function ( $set ) {

            return $set['tab']['name'];
        }, $sets ) );

        // The label as written: the tab draws it as text.
        $this->assertSame( 'Sales & returns', $sets[1]['tab']['label'] );

        foreach ( $sets as $set ) {

            $this->assertSame( $domId, $set['report'] );
            $this->assertStringContainsString( 'id="' . $set['tab']['panel'] . '"', $html );
            $this->assertNotSame( '', $set['tab']['label'] );
            $this->assertNotEmpty( $set['tab']['rses'] );

            foreach ( $set['tab']['rses'] as [ $key, $name ] ) {

                $this->assertIsString( $key );
                $this->assertArrayHasKey( $name, $widgets, "the tab loads $name, which was not handed over" );
                $this->assertFalse( $widgets[ $name ]['load'], "$name loads before its tab is chosen" );
            }
        }

        $this->assertSame( [ [ 'report' => $domId ] ], $this->configs( $html, 'report-widgets:tabs' ) );
    }

    /** The picker, the as-of line and the site filter are started for the report report.php creates. */
    public function testAReportHandsOverItsControls(): void
    {
        $this->requireDb();

        $html = $this->report( 'pages' );

        $item = $this->configs( $html, 'report:item' );
        $this->assertCount( 1, $item, 'the report hands over its object' );
        $m = [ 1 => $item[0]['dom_id'] ?? null ];

        $controls = $this->configs( $html, 'report:controls' );

        $this->assertCount( 1, $controls );
        $this->assertSame( $m[1], $controls[0]['report'] );
        $this->assertTrue( $controls[0]['siteFilter'] );
        $this->assertSame( 'last_thirty_days', $controls[0]['periodPicker']['period'] ?? null );
    }

    /** The funnel template with one step, which draws the steps grid's element. */
    private function funnelWithSteps(): string
    {
        $t = new \OWA\Core\Template( 'base' );

        foreach ( [ 'funnel' => [ [ 'name' => 'Basket', 'visitors' => 3, 'step_number' => 1, 'visitor_percentage' => '100%' ] ], 'completion_rate' => '100%', 'visualization_id' => '7', 'funnel_scope' => 'visitor' ] as $k => $v ) {
            $t->set( $k, $v );
        }

        $t->set_template( 'visualization_funnel.php' );

        return (string) $t->fetch();
    }

    /** The funnel's steps table, segment filter and scope switch, as the view hands them over, round trip. */
    public function testTheFunnelIsHandedItsStepsAndFilter(): void
    {
        $table  = [ 'resultsRows' => [ [ 'step' => [ 'value' => 'Basket' ] ] ] ];
        $filter = [ 'dimensions' => [ [ 'name' => 'medium' ] ], 'metrics' => [],
            'filters' => [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => '</script>' ] ], 'metricFilters' => [] ] ];

        $t = new \OWA\Core\Template( 'base' );

        foreach ( [ 'funnel' => [], 'visualization_id' => '7', 'funnel_scope' => 'visitor', 'funnel_table' => $table, 'funnel_filter' => $filter ] as $k => $v ) {
            $t->set( $k, $v );
        }

        $this->assertTrue( $t->set_template( 'visualization_funnel.php' ) );

        $html   = (string) $t->fetch();
        $config = $this->config( $html, 'rows-report:config' );

        $this->assertSame( 'funnel-steps-grid', $config['grid'] );
        $this->assertStringContainsString( 'id="funnel-steps-grid"', $this->funnelWithSteps(), 'the grid draws into an element the funnel does not have' );
        $this->assertSame( 'funnelSteps', $config['item'] );
        $this->assertSame( $table, $config['table'] );
        $this->assertSame( [ 'ids' => 'funnel', 'item' => 'funnelConstraints' ] + $filter, $config['filter'] );
        // The rows action it asks again, with the funnel's own parameters; the filters go in the body.
        $this->assertStringContainsString( 'base.funnelRowsAjax', $config['rows']['url'] );
        $this->assertNotSame( '', $config['rows']['nonce'] );
        $this->assertSame( [ 'reportId' => 'custom-7', 'funnelScope' => 'visitor' ], $config['rows']['params'] );
        $this->assertStringContainsString( 'data-rows-part="body"', $html );
        $this->assertSame( [ 'funnel-scope-visitor', 'funnel-scope-session' ], array_column( $config['reloadOn'], 'input' ) );

        foreach ( $config['reloadOn'] as $on ) {
            $this->assertStringContainsString( 'id="' . $on['input'] . '"', $html );
        }
        $this->assertStringNotContainsString( '</script>"', $html );
    }

    public function testTheRecordingsAreHandedTheirSegmentChoices(): void
    {
        $this->requireDb();

        // The page reads no filters from its URL.
        $data = (array) ( new \OWA\Module\Domstream\Controller\ReportDomstreams(
            [ 'siteId' => self::$siteId, 'period' => 'last_thirty_days', 'dimensionFilters' => '[{"dimension":"medium","value":"email"}]' ] ) )->doAction();
        $view = \OWA\Core\CoreAPI::viewFactory( $data['view'], $data );
        $view->setData( $data );

        $config = $this->config( (string) $view->assembleView( $data ), 'rows-report:config' );

        $this->assertSame( 'domstreams', $config['item'] );
        $this->assertSame( 'domstreamConstraints', $config['filter']['item'] );
        $this->assertSame( [ 'play' => 'overlayLink' ], $config['gridOptions']['columnFormatters'] );

        $this->assertSame( (array) $data['domstreams_filter_dimensions'], $config['filter']['dimensions'] );
        $this->assertSame( (array) $data['domstreams_filter_metrics'], $config['filter']['metrics'] );
        $this->assertSame( [ 'dimensionFilters' => [], 'metricFilters' => [] ], $config['filter']['filters'] );
        $this->assertSame( (array) $data['domstreams'], $config['table'] );

        // The rows action it asks again, with the report's scope; the filters go in the body.
        $this->assertStringContainsString( 'domstream.recordingsRowsAjax', $config['rows']['url'] );
        $this->assertIsArray( $config['rows']['params'] );
        $this->assertSame( [], array_diff( array_keys( $config['rows']['params'] ), \OWA\Module\Base\Classes\ReportSegment::SCOPE ),
            'the scope from the link state, and no filter' );

        // Given the filters, as the rows action gives them, the recordings are of them.
        $rows = new \OWA\Module\Domstream\Controller\ReportDomstreams( [ 'siteId' => self::$siteId, 'period' => 'last_thirty_days' ] );
        $rows->setReaderFilters( [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => 'email' ] ], 'metricFilters' => [] ] );
        $rows = (array) $rows->doAction();

        $this->assertSame( [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => 'email' ] ], 'metricFilters' => [] ],
            $rows['domstreams_filters'] );
    }

    public function testTheRealtimeReportIsHandedItsApiAndMap(): void
    {
        $this->requireDb();

        $html   = $this->screen( '\\OWA\\Module\\Base\\Controller\\ReportRealtime', [ 'propertyId' => self::$propertyId ] );
        $config = $this->config( $html, 'realtime:config' );

        parse_str( (string) parse_url( $config['apiUrl'], PHP_URL_QUERY ), $query );
        $this->assertSame( [ 'do' => 'base.realtimeAjax' ], $query );
        $this->assertSame( (string) self::$propertyId, $config['propertyId'] );
        $this->assertSame( \OWA\Core\CoreAPI::createNonce( 'base.realtimeAjax' ), $config['nonce'] );
        $this->assertStringEndsWith( 'base/i/world-110m.svg', $config['mapUrl'] );
        $this->assertIsString( $config['timezone'] );
    }
}
