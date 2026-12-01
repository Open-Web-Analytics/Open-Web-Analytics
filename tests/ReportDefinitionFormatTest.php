<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * What a report definition may say, and what it means.
 *
 * The equivalence test proves the 53 shipped definitions reproduce their
 * controllers. These pin the rules those definitions are written in, which is
 * the part a new report -- or a user-built one later -- depends on.
 *
 * The format deliberately has no expression language. A placeholder substitutes
 * a value and nothing else; the one transformation a parameter can need is
 * declared on the parameter. That is what keeps a definition data rather than
 * something that has to be evaluated.
 */
final class ReportDefinitionFormatTest extends TestCase
{
    /**
     * These pin how a DEFINITION renders, drawn for the first Property the
     * reader may see, which need have no cube. A report that reads cube data
     * is not drawn at all for such a Property (ReportController::post() swaps in the
     * "not ready" notice), which is ReportingReadinessTest's business, not
     * this file's. So the readiness check is switched off for the controller
     * under test, and only here.
     */
    private static function drawnAsReady( \OWA\Core\ConfiguredReport $controller ): void
    {
        $flag = new \ReflectionProperty( \OWA\Core\ReportController::class, 'reads_reporting_data' );
        $flag->setValue( $controller, false );
    }

    /** Render a definition and return the declared bag. */
    private function declared( array $definition, array $params = [] ): array
    {
        $controller = new \OWA\Core\ConfiguredReport( $params );
        $controller->setDefinition( $definition );
        $controller->action();

        return (array) $controller->data;
    }

    private function base( array $extra = [] ): array
    {
        return array_merge( [
            'title'   => 'A Report',
        ], $extra );
    }

    public function testAPlaceholderTakesItsValueFromTheRequest(): void
    {
        $d = $this->declared(
            $this->base( [
                'title'       => 'Host Detail: ',
                'titleSuffix' => '{hostName}',
                'params'      => [ 'hostName' => [] ],
            ] ),
            [ 'hostName' => 'example.com' ]
        );

        $this->assertSame( 'Host Detail: ', $d['title'] );
        $this->assertSame( 'example.com', $d['titleSuffix'] );
    }

    /** Several placeholders, and one used twice. */
    public function testPlaceholdersComposeInOneString(): void
    {
        $d = $this->declared(
            $this->base( [
                'titleSuffix' => '{a}: {b} ({a})',
                'params'      => [ 'a' => [], 'b' => [] ],
            ] ),
            [ 'a' => 'group', 'b' => 'name' ]
        );

        $this->assertSame( 'group: name (group)', $d['titleSuffix'] );
    }

    /**
     * A placeholder works wherever a value is authored, not only in the title.
     * ReportBrowserDetail put its parameter inside dimension_properties.
     */
    public function testAPlaceholderReachesNestedSettings(): void
    {
        $d = $this->declared(
            $this->base( [
                'params'   => [ 'browserType' => [] ],
                'settings' => [
                    'dimension_properties' => [ 'browser_family' => '{browserType}' ],
                ],
            ] ),
            [ 'browserType' => 'Firefox' ]
        );

        $this->assertSame( [ 'browser_family' => 'Firefox' ], $d['dimension_properties'] );
    }

    /** Non-strings survive untouched, so resultsPerPage stays an integer. */
    public function testInterpolationDoesNotChangeTypes(): void
    {
        $d = $this->declared(
            $this->base( [ 'settings' => [ 'resultsPerPage' => 30 ] ] ) );

        $this->assertSame( 30, $d['resultsPerPage'] );
    }

    /**
     * A parameter for a dimension stored lowercased is lowercased before it is
     * constrained on, or "SpringSALE" would match no row stored as "springsale".
     */
    public function testADeclaredParameterCanBeLowercased(): void
    {
        $d = $this->declared(
            $this->base( [
                'titleSuffix' => '{campaign}',
                'params'      => [ 'campaign' => [ 'lowercase' => true ] ],
                'settings'    => [ 'dimensionFilters' => [
                    [ 'dimension' => 'campaign', 'fromParam' => 'campaign' ] ] ],
            ] ),
            [ 'campaign' => 'SpringSALE' ]
        );

        $this->assertSame( 'springsale', $d['titleSuffix'],
            'the normalisation applies to the value, so the title shows what was matched' );
        $this->assertSame( [ [ 'dimension' => 'campaign', 'value' => 'springsale' ] ], $d['filters']['dimensionFilters'] );
    }

    /** ...and a parameter without it keeps its case. */
    public function testAParameterIsNotLowercasedByDefault(): void
    {
        $d = $this->declared(
            $this->base( [
                'titleSuffix' => '{hostName}',
                'params'      => [ 'hostName' => [] ],
            ] ),
            [ 'hostName' => 'Example.COM' ]
        );

        $this->assertSame( 'Example.COM', $d['titleSuffix'] );
    }

    /** A value from the request is the part's value as given; the link that carries it encodes it, once. */
    public function testARequestValueIsTheFiltersValueAsGiven(): void
    {
        $d = $this->declared(
            $this->base( [
                'params'   => [ 'referralWebSite' => [] ],
                'settings' => [ 'dimensionFilters' => [
                    [ 'dimension' => 'medium', 'value' => 'organic-search' ],
                    [ 'dimension' => 'referralWebSite', 'fromParam' => 'referralWebSite' ],
                ] ],
            ] ),
            [ 'referralWebSite' => 'a b&c' ]
        );

        $this->assertSame( [ [ 'dimension' => 'medium', 'value' => 'organic-search' ],
            [ 'dimension' => 'referralWebSite', 'value' => 'a b&c' ] ], $d['filters']['dimensionFilters'] );
    }

    /** The query string of a link carrying $params, as makeLink() writes it. */
    private static function carried( array $params ): string
    {
        $link = html_entity_decode( ( new \OWA\Core\Template() )->makeLink( $params ) );

        return (string) parse_url( $link, PHP_URL_QUERY );
    }

    /**
     * A page path holding + & # and % reaches a per-page report through its
     * link, and its query through the widgets' API links, as the same value:
     * encoded once by each link, decoded once by each request.
     */
    public function testAPagePathSurvivesALinkIntoAPerPageReport(): void
    {
        $declared = \OWA\Module\Base\Classes\ResultSetManager::QUERY_PARAMS['dimensionFilters'];

        $document = json_decode( (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/reports/document.json' ), true );

        foreach ( [ '/a+b&c#d', '/50%off', '/50%25off', '/x,y', '/caf%C3%A9 menu' ] as $path ) {

            parse_str( self::carried( [ 'do' => 'base.report', 'reportId' => 'document', 'pagePath' => $path ] ), $request );

            $this->assertSame( $path, $request['pagePath'] ?? null, "$path: the report link" );

            $d = $this->declared( $document, [ 'pagePath' => $request['pagePath'] ] );

            $filters = (array) ( $d['widgets'][0]['query']['dimensionFilters'] ?? [] );

            $this->assertNotSame( [], $filters, 'Page Detail\'s trend is filtered on the page' );

            parse_str( self::carried( [ 'do' => 'base.reportQueryAjax', 'dimensionFilters' => $filters ] ), $api );

            $this->assertSame( [ [ 'dimension' => 'pagePath', 'value' => $path ] ],
                \OWA\Core\Params::listValue( $declared, $api['dimensionFilters'] ?? '' ), "$path: the query link" );
        }
    }

    /**
     * A request value survives the trip on a link: built here, carried as
     * the filters' JSON (PHP decodes the query string once), and decoded as
     * the query decodes it. A comma, a % or an escape it holds is its own.
     */
    public function testARequestValueReachesTheQueryAsItWasGiven(): void
    {
        $declared = \OWA\Module\Base\Classes\ResultSetManager::QUERY_PARAMS['dimensionFilters'];

        foreach ( [ 'spring%26summer', '/a,b', '/x%2Cy', 'p#frag', '50%', '/50%25off', 'a b&c=d' ] as $value ) {

            $d = $this->declared(
                $this->base( [
                    'params'   => [ 'pagePath' => [] ],
                    'settings' => [ 'dimensionFilters' => [
                        [ 'dimension' => 'pagePath', 'fromParam' => 'pagePath' ],
                        [ 'dimension' => 'eventName', 'value' => 'click' ],
                    ] ],
                ] ),
                [ 'pagePath' => $value ]
            );

            parse_str( self::carried( [ 'dimensionFilters' => $d['filters']['dimensionFilters'] ] ), $request );

            $this->assertSame(
                [
                    [ 'dimension' => 'pagePath', 'value' => $value ],
                    [ 'dimension' => 'eventName', 'value' => 'click' ],
                ],
                \OWA\Core\Params::listValue( $declared, $request['dimensionFilters'] ), $value );
        }
    }

    public function testAnOperatorOtherThanEqualsIsHonoured(): void
    {
        $d = $this->declared(
            $this->base( [ 'settings' => [ 'dimensionFilters' => [
                [ 'dimension' => 'ad', 'operator' => '!=', 'value' => 'null' ] ] ] ] ) );

        $this->assertSame( [ [ 'dimension' => 'ad', 'operator' => '!=', 'value' => 'null' ] ], $d['filters']['dimensionFilters'] );
    }

    /** The empty tests reach the query as written. */
    public function testTheEmptyTestsReachTheQuery(): void
    {
        $d = $this->declared(
            $this->base( [ 'settings' => [ 'dimensionFilters' => [
                [ 'dimension' => 'sessionCampaign', 'operator' => 'notEmpty' ],
                [ 'dimension' => 'sessionAd', 'operator' => 'empty' ] ] ] ] ) );

        $this->assertSame( [ [ 'dimension' => 'sessionCampaign', 'operator' => 'notEmpty' ],
            [ 'dimension' => 'sessionAd', 'operator' => 'empty' ] ], $d['filters']['dimensionFilters'] );
    }

    /** A literal value reaches the query as written, a comma and a % its own. */
    public function testALiteralValueIsKeptAsWritten(): void
    {
        $d = $this->declared(
            $this->base( [ 'settings' => [ 'dimensionFilters' => [
                [ 'dimension' => 'pageTitle', 'operator' => '=@', 'value' => 'a,b 5%' ] ] ] ] ) );

        $this->assertSame( 'a,b 5%', $d['filters']['dimensionFilters'][0]['value'] );
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testAnUnusableDefinitionIsRefused( array $definition, string $because ): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( $definition );

        $this->assertNotSame( '', $error, 'this definition should not be accepted' );
        $this->assertStringContainsString( $because, $error );
    }

    public static function refusedProvider(): array
    {
        $base = [ 'title' => 'A Report' ];

        return [
            'params not an object' => [
                $base + [ 'params' => 'hostName' ], '"params" must be an object' ],

            'compare other than false' => [
                $base + [ 'widgets' => [ [ 'type' => 'grid', 'compare' => true ] ] ],
                '"compare" can only be false' ],

            // The shape of a filter and of a list is the one check's
            // (QueryShapeTest has the cases); these show a definition runs it.
            'a filter the one check refuses' => [
                $base + [ 'settings' => [ 'dimensionFilters' => [ [ 'value' => 'x' ] ] ] ],
                'dimensionFilters: Filter 1 names no dimension.' ],

            'a widget\'s filters as text' => [
                $base + [ 'widgets' => [ [ 'type' => 'grid', 'dimensionFilters' => 'medium==referral' ] ] ],
                'widget 0: dimensionFilters: Not a list of filters.' ],

            'filters under the old key' => [
                $base + [ 'settings' => [ 'constraints' => [ [ 'dimension' => 'ad', 'value' => 'x' ] ] ] ],
                '"constraints" is not a key: filters are "dimensionFilters" and "metricFilters"' ],

            'a widget\'s sort as text' => [
                $base + [ 'widgets' => [ [ 'type' => 'grid', 'query' => [ 'sort' => 'sessions-' ] ] ] ],
                'widget 0: sort=sessions-: Not a list of sorts.' ],

            'the report\'s metrics as text' => [
                $base + [ 'metrics' => 'sessions,pageViews' ],
                'metrics=sessions,pageViews: Not a list of metric names.' ],

            /*
             * The one worth refusing loudest. An undeclared parameter reads as
             * empty, so the constraint becomes `hostName==` -- which matches
             * nothing and looks like the report has no data rather than like a
             * typo in its definition.
             */
            'a filter on an undeclared parameter' => [
                $base + [ 'settings' => [ 'dimensionFilters' => [
                    [ 'dimension' => 'hostName', 'fromParam' => 'hosName' ] ] ] ],
                'undeclared parameter' ],

            /*
             * A deprecation notice with nothing to say is the same failure at
             * report scale: the banner renders, takes the top of the report,
             * and tells the reader neither what changed nor what to read now.
             */
            'deprecated is not an object' => [
                $base + [ 'deprecated' => 'this report is going away' ],
                '"deprecated" must be an object' ],

            'deprecated with no message' => [
                $base + [ 'deprecated' => [] ],
                'needs a "message"' ],

            'deprecated with an empty message' => [
                $base + [ 'deprecated' => [ 'message' => '' ] ],
                'needs a "message"' ],

            'capability is not a name' => [
                $base + [ 'capability' => [ 'owatest_probe_capability' ] ],
                '"capability" must be a capability name' ],
        ];
    }

    /**
     * A definition's `capability` is the one the reader needs; without one, a
     * report needs view_reports.
     */
    public function testADeclaredCapabilityIsTheOneRequired(): void
    {
        $this->assertSame( '', \OWA\Core\ConfiguredReport::getDefinitionError(
            $this->base( [ 'capability' => 'owatest_probe_capability' ] ) ) );

        $declared = new \OWA\Core\ConfiguredReport( [] );
        $declared->setDefinition( $this->base( [ 'capability' => 'owatest_probe_capability' ] ) );

        $this->assertSame( 'owatest_probe_capability', $declared->getRequiredCapability() );

        $plain = new \OWA\Core\ConfiguredReport( [] );
        $plain->setDefinition( $this->base() );

        $this->assertSame( 'view_reports', $plain->getRequiredCapability() );
    }

    /** A well-formed parameterised definition is not caught by any of that. */
    public function testAWellFormedParameterisedDefinitionIsAccepted(): void
    {
        $this->assertSame( '', \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title'       => 'Host Detail: ',
            'titleSuffix' => '{hostName}',
            'params'      => [ 'hostName' => [ 'lowercase' => false ] ],
            'settings'    => [
                'metrics' => [ 'sessions' ],
                'dimensionFilters' => [
                    [ 'dimension' => 'hostName', 'fromParam' => 'hostName' ] ],
            ],
        ] ) );
    }

    /**
     * A deprecation notice says a report is still here but no longer filling.
     *
     * Generic on purpose: the renderer neither knows nor cares why. Pinned here
     * rather than against the two reports that carry one today, because the key
     * is part of the format -- those two are just its first users.
     */
    public function testADeprecatedReportIsAccepted(): void
    {
        $this->assertSame( '', \OWA\Core\ConfiguredReport::getDefinitionError(
            $this->base( [ 'deprecated' => [
                'message' => 'This report is for historical data only.' ] ] ) ) );
    }

    /** The notice reaches the view, which is what draws the banner. */
    public function testADeprecationNoticeReachesTheView(): void
    {
        $d = $this->declared( $this->base( [ 'deprecated' => [
            'message' => 'This report is for historical data only.' ] ] ) );

        $this->assertSame( 'This report is for historical data only.',
            $d['deprecated']['message'] );
    }

    /**
     * The template draws the banner on `! empty( $view->deprecated['message'] )`,
     * so an ordinary report has to leave the key off entirely. Setting it empty
     * would be the same bug in the other direction: an empty band above every
     * report in the install.
     */
    public function testAnOrdinaryReportCarriesNoDeprecationNotice(): void
    {
        $d = $this->declared( $this->base() );

        $this->assertArrayNotHasKey( 'deprecated', $d );
    }

    /**
     * A grid names a formatter; it never carries one.
     *
     * The value this replaces was a JavaScript function, set in a controller
     * and echoed raw into the page. A name cannot be script, which is what
     * lets a definition select a formatter without being able to become one --
     * the same reasoning that made excludeColumns a list of names.
     */
    private function gridWith( $formatters ): array
    {
        return [
            'title'   => 'A Report',
            'widgets' => [ [
                'type' => 'grid', 'id' => 'g', 'container' => 'g-grid',
                'query' => [ 'dimensions' => [ 'pagePath' ] ],
                'formatters' => $formatters,
            ] ],
        ];
    }

    public function testAFormatterIsNamedByAKnownName(): void
    {
        $this->assertSame( '', \OWA\Core\ConfiguredReport::getDefinitionError(
            $this->gridWith( [ 'latestAttributions' => 'attributionList' ] ) ) );
    }

    public function testAnUnknownFormatterNameIsRefused(): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError(
            $this->gridWith( [ 'latestAttributions' => 'attributionTable' ] ) );

        $this->assertStringContainsString( 'not a formatter this grid implements', $error,
            'a typo must read as an error, not as an unformatted column' );
        $this->assertStringContainsString( 'attributionList', $error,
            'the error should say which names exist' );
    }

    public function testAFormatterThatIsNotAStringIsRefused(): void
    {
        $this->assertStringContainsString(
            'not a formatter this grid implements',
            \OWA\Core\ConfiguredReport::getDefinitionError(
                $this->gridWith( [ 'latestAttributions' => [ 'function' => '...' ] ] ) ),
            'the shape a function would arrive in must be refused' );
    }

    public function testFormattersMustBeAMapOfColumnToName(): void
    {
        $this->assertStringContainsString(
            '"formatters" must map a column name to a formatter name',
            \OWA\Core\ConfiguredReport::getDefinitionError(
                $this->gridWith( 'attributionList' ) ) );
    }

    /** A notice is interpolated like any other authored string. */
    public function testADeprecationNoticeInterpolates(): void
    {
        $d = $this->declared(
            $this->base( [
                'params'     => [ 'hostName' => [] ],
                'deprecated' => [
                    'message' => 'Link text for {hostName} is no longer collected.' ],
            ] ),
            [ 'hostName' => 'example.com' ]
        );

        $this->assertSame( 'Link text for example.com is no longer collected.',
            $d['deprecated']['message'] );
    }

    /**
     * A missing request parameter must not produce a constraint that silently
     * matches everything.
     */
    public function testAnAbsentParameterStillConstrains(): void
    {
        $d = $this->declared(
            $this->base( [
                'params'   => [ 'hostName' => [] ],
                'settings' => [ 'dimensionFilters' => [
                    [ 'dimension' => 'hostName', 'fromParam' => 'hostName' ] ] ],
            ] ),
            []
        );

        $this->assertSame( [ [ 'dimension' => 'hostName', 'value' => '' ] ], $d['filters']['dimensionFilters'],
            'an absent parameter is a filter with no value -- which the query refuses, rather '
            . 'than dropping the filter and returning every row' );
    }

    /**
     * Metrics are report-wide, and reach every widget's query.
     *
     * Every widget in every multi-widget report asks for the same metrics.
     * Holding the value once is
     * also what will let a metric set replace it in ONE place instead of
     * rewriting each widget's query, which is the loop-with-override this
     * format is trying not to grow.
     */
    public function testReportMetricsReachEveryWidget(): void
    {
        $d = $this->declared( $this->base( [
            'metrics' => [ 'sessions', 'pageViews' ],
            'widgets' => [
                [ 'type' => 'trend', 'id' => 't', 'query' => [ 'dimensions' => [ 'date' ] ] ],
                [ 'type' => 'grid',  'id' => 'g', 'query' => [ 'dimensions' => [ 'pagePath' ] ] ],
            ],
        ] ) );

        $this->assertSame( [ 'sessions', 'pageViews' ], $d['metrics'] );

        foreach ( $d['widgets'] as $widget ) {
            $this->assertArrayNotHasKey( 'metrics', $widget['query'],
                'a widget should not carry a copy of a report-wide value' );
        }
    }

    /** A placeholder works in the report-wide metrics too. */
    public function testReportMetricsAreInterpolated(): void
    {
        $d = $this->declared(
            $this->base( [
                'metrics' => [ 'sessions', '{extra}' ],
                'params'  => [ 'extra' => [] ],
            ] ),
            [ 'extra' => 'bounces' ] );

        $this->assertSame( [ 'sessions', 'bounces' ], $d['metrics'] );
    }

    /**
     * A widget may override the report's metrics with its own.
     *
     * Deliberate and supported, not a side effect of how the two arrays happen
     * to be merged. An author who wants one widget to always show revenue
     * regardless of which metric set is being viewed says so on that widget,
     * and it must keep saying it: when metric sets arrive, the ambient set
     * replaces the REPORT's metrics, and a widget that named its own is
     * expressing that it does not want to be switched.
     *
     * That is also why no widget needs to name a metric set. Not naming one
     * means "whatever is being viewed"; naming metrics means "these, always".
     */
    public function testAnOverridingWidgetKeepsItsOwnMetricsInTheDefinition(): void
    {
        $d = $this->declared( $this->base( [
            'metrics' => [ 'sessions', 'pageViews' ],
            'widgets' => [
                [ 'type' => 'trend', 'id' => 't', 'query' => [ 'dimensions' => [ 'date' ] ] ],
                [ 'type' => 'grid',  'id' => 'g', 'query' => [
                    'metrics' => [ 'transactionRevenue' ], 'dimensions' => [ 'pagePath' ] ] ],
            ],
        ] ) );

        $this->assertSame( [ 'sessions', 'pageViews' ], $d['metrics'],
            'the report-wide value is untouched by a widget overriding it' );

        $widgets = $d['widgets'];

        $this->assertArrayNotHasKey( 'metrics', $widgets[0]['query'],
            'a widget that does not override carries no copy, so it follows the report' );

        $this->assertSame( [ 'transactionRevenue' ], $widgets[1]['query']['metrics'],
            'a widget that overrides keeps exactly what it asked for' );
    }

    /** An overriding widget's metrics are interpolated like anything else. */
    public function testAnOverridingWidgetIsStillInterpolated(): void
    {
        $d = $this->declared(
            $this->base( [
                'metrics' => [ 'sessions' ],
                'params'  => [ 'm' => [] ],
                'widgets' => [ [ 'type' => 'grid', 'id' => 'g',
                    'query' => [ 'metrics' => '{m}', 'dimensions' => [ 'pagePath' ] ] ] ],
            ] ),
            [ 'm' => 'bounces' ] );

        $this->assertSame( 'bounces', $d['widgets'][0]['query']['metrics'] );
    }

    /**
     * ...and the override actually wins in the query that gets issued.
     *
     * The test above reads the DECLARED bag, so it passes whichever way the
     * template merges the two -- confirmed by reversing the merge, which failed
     * nothing. Precedence is a rendering fact and has to be read from the
     * rendered query.
     */
    public function testAnOverridingWidgetWinsInTheEmittedQuery(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'rendering a report loads the site list and the period' );
        }

        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole( 'admin' );
        $user->setAuthStatus( true );

        require_once __DIR__ . '/ReportCharacterizationHarness.php';
        require_once __DIR__ . '/ReportRenderHarness.php';

        $controller = new \OWA\Core\ConfiguredReport(
            [ 'period' => 'last_thirty_days' ] );

        $controller->setDefinition( [
            'title'   => 'Override',
            'metrics' => [ 'sessions', 'pageViews' ],
            'widgets' => [
                [ 'type' => 'trend', 'id' => 'trend', 'container' => 'trend-chart',
                       'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ],
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'metrics' => [ 'transactionRevenue' ],
                                         'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'transactionRevenue', 'descending' => true ] ] ] ],
            ],
        ] );

        self::drawnAsReady( $controller );

        $data = (array) $controller->doAction();
        $html = (string) \OWA\Core\CoreAPI::displayView( $data );

        $byVar = [];

        foreach ( \OWA\Tests\ReportRenderHarness::queriesIn( $html ) as $entry ) {
            $byVar[ $entry['var'] ] = $entry['query']['metrics'] ?? '';
        }

        $this->assertSame( 'sessions,pageViews', $byVar['trendurl'] ?? null,
            'a widget that overrides nothing must query the report metrics' );

        $this->assertSame( 'transactionRevenue', $byVar['dimurl'] ?? null,
            "a widget's own metrics must win over the report's, or an author cannot "
            . 'pin one widget while the rest follow the metric set' );
    }

    /**
     * A report-links widget renders its links, and nothing else.
     *
     * Several reports are bespoke largely because they hand-write a block of
     * these in HTML. As markup they cannot be checked -- two links on the
     * Content report have pointed at the wrong report for years ("Feeds" goes
     * to Referral Link Text, "Entry & Exits" goes to Referrals). As data, the
     * targets are checkable, which is the point of the widget.
     */
    public function testAReportLinksWidgetRendersItsLinks(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'rendering a report loads the site list and the period' );
        }

        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole( 'admin' );
        $user->setAuthStatus( true );

        $controller = new \OWA\Core\ConfiguredReport(
            [ 'period' => 'last_thirty_days' ] );

        $controller->setDefinition( [
            'title'   => 'Content',
            'widgets' => [ [
                'type'  => 'report-links',
                'title' => 'Content Reports',
                'links' => [
                    [ 'reportId' => 'feeds', 'label' => 'Feeds',
                           'description' => 'Feed subscribers and usage.' ],
                    [ 'reportId' => 'entry-pages', 'label' => 'Entry Pages' ],
                ],
            ] ],
        ] );

        self::drawnAsReady( $controller );

        $html = (string) \OWA\Core\CoreAPI::displayView( (array) $controller->doAction() );

        $this->assertStringContainsString( 'Content Reports', $html );

        foreach ( [ 'feeds', 'entry-pages' ] as $id ) {

            $this->assertMatchesRegularExpression(
                '/reportId=' . preg_quote( $id, '/' ) . '\b/', $html,
                "the widget did not link to '$id'" );
        }

        $this->assertStringContainsString( 'Feed subscribers and usage.', $html,
            'a description should render beside its link' );

        // It renders from its own declaration: no query, nothing to load.
        require_once __DIR__ . '/ReportRenderHarness.php';

        $this->assertSame( [], \OWA\Tests\ReportRenderHarness::widgetsIn( $html ) );
    }

    /**
     * @dataProvider badLinkProvider
     */
    public function testABadReportLinkIsRefused( array $widget, string $because ): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title' => 'X', 'widgets' => [ $widget ] ] );

        $this->assertNotSame( '', $error );
        $this->assertStringContainsString( $because, $error );
    }

    /** Each type a definition may name is one the template draws, and the builder offers no other. */
    public function testTheWidgetTypesAreTheOnesTheTemplateDraws(): void
    {
        $template = (string) file_get_contents(\OWA\Core\Env::root() . '/modules/Base/templates/report_widgets.php');

        foreach (\OWA\Core\ConfiguredReport::WIDGET_TYPES as $type) {
            $this->assertStringContainsString("'$type'", $template, "$type is not drawn");
        }

        $this->assertSame([], array_diff(array_keys(\OWA\Module\Base\Classes\CustomReports::WIDGET_TYPES),
            \OWA\Core\ConfiguredReport::WIDGET_TYPES));
    }

    public static function badLinkProvider(): array
    {
        return [
            // A link with no target renders an anchor to the dispatcher with no
            // id, which answers 400 where the author expected a report.
            'no target' => [
                [ 'type' => 'report-links', 'links' => [ [ 'label' => 'Feeds' ] ] ],
                'needs a "reportId"' ],

            'no label' => [
                [ 'type' => 'report-links', 'links' => [ [ 'reportId' => 'feeds' ] ] ],
                'needs a "label"' ],

            'no links at all' => [
                [ 'type' => 'report-links', 'links' => [] ],
                'renders an empty list' ],

            'widget with no type' => [
                [ 'links' => [] ], 'needs a "type"' ],

            // An unknown type draws an empty frame.
            'widget of an unknown type' => [
                [ 'type' => 'sparkline' ], '"sparkline" is not a widget type' ],
        ];
    }

    /**
     * A link must carry the parameters its TARGET is constrained on.
     *
     * The link-resolution test above proves the target exists. This proves the
     * link is usable once you follow it: a report that enumerates a constraint
     * is refused outright when the value is missing, so a link that names the
     * right report and hands it the wrong parameter lands on a 400. The render
     * golden records each report's queries and commands but not its link
     * URLs, so it cannot catch this.
     *
     * And every parameter a link carries is one its target declares: the
     * dispatcher ignores the rest, so the target would show every row while the
     * link reads as a filter. `do` and `reportId` route the request and are
     * not parameters.
     */
    public function testEveryLinkCarriesTheParametersItsTargetRequires(): void
    {
        $declared = [];
        $accepted = [];

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $def = json_decode( (string) file_get_contents( $file ), true );

            $declared[ basename( $file, '.json' ) ] =
                \OWA\Core\ConfiguredReport::constraintParams( (array) $def );

            $accepted[ basename( $file, '.json' ) ] = array_keys( (array) ( $def['params'] ?? [] ) );
        }

        $this->assertNotEmpty( $declared, 'no definitions read, so this proves nothing' );

        $broken  = [];
        $checked = 0;

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $name = basename( $file );
            $def  = json_decode( (string) file_get_contents( $file ), true );

            foreach ( (array) ( $def['widgets'] ?? [] ) as $widget ) {

                $widget = (array) $widget;
                $links  = [];

                // A grid's per-row link.
                if ( isset( $widget['link']['template']['reportId'] ) ) {

                    $links[] = [ $widget['link']['template']['reportId'],
                                      array_keys( (array) $widget['link']['template'] ) ];
                }

                // A report-links entry, whose params are a separate map.
                foreach ( (array) ( $widget['links'] ?? [] ) as $link ) {

                    $link = (array) $link;

                    if ( isset( $link['reportId'] ) ) {

                        $links[] = [ $link['reportId'],
                                          array_keys( (array) ( $link['params'] ?? [] ) ) ];
                    }
                }

                foreach ( $links as $pair ) {

                    list( $target, $supplied ) = $pair;

                    // Only reports that ARE definitions can be checked.
                    if ( ! array_key_exists( $target, $declared ) ) {

                        continue;
                    }

                    $checked++;

                    $missing = array_diff( $declared[ $target ], $supplied );

                    foreach ( $missing as $param ) {

                        $broken[] = sprintf( '%s -> %s (missing "%s")', $name, $target, $param );
                    }

                    $undeclared = array_diff( $supplied, [ 'do', 'reportId' ], $accepted[ $target ] );

                    foreach ( $undeclared as $param ) {

                        $broken[] = sprintf( '%s -> %s ("%s" is not a parameter of the target)', $name, $target, $param );
                    }
                }
            }
        }

        $this->assertGreaterThan( 0, $checked, 'no links to configured reports were examined' );

        $this->assertSame( [], $broken,
            'these links do not carry the parameters their target declares: '
            . implode( ', ', $broken ) );
    }

    /**
     * Every report a definition links to must exist.
     *
     * The check hand-written HTML never had. No definition declares
     * report-links yet -- this is what makes the bespoke conversions safe to
     * do, and it fails the moment one names a report that is not registered.
     */
    public function testEveryDeclaredReportLinkResolves(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the registry loads modules' );
        }

        $registry = (array) \OWA\Core\CoreAPI::getReportRegistry();

        $this->assertNotEmpty( $registry, 'no reports registered, so this proves nothing' );

        $dangling = [];
        $checked  = 0;

        /*
         * EVERY report a definition points at, not just the report-links ones: a
         * grid's "View Full Report" link (`more`) and the per-row link a grid puts
         * on a column (`link.template.reportId`) fail the same way -- an anchor to
         * the report dispatcher naming a report that does not exist, which answers
         * 400 where the reader expected a report.
         */
        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                $targets = [];

                foreach ( (array) ( $widget['links'] ?? [] ) as $link ) {

                    $targets['report-links'][] = $link['reportId'] ?? '';
                }

                if ( ! empty( $widget['more']['reportId'] ) ) {

                    $targets['more'][] = $widget['more']['reportId'];
                }

                if ( ! empty( $widget['link']['template']['reportId'] ) ) {

                    $targets['column link'][] = $widget['link']['template']['reportId'];
                }

                foreach ( $targets as $kind => $ids ) {

                    foreach ( $ids as $id ) {

                        $checked++;

                        if ( ! isset( $registry[ $id ] ) ) {

                            $dangling[] = sprintf( '%s %s -> %s', basename( $file ), $kind, $id );
                        }
                    }
                }
            }
        }

        /*
         * Derived from the definitions rather than remembered, so deleting a
         * report lowers it and a parser that stopped matching does not.
         */
        $declared = 0;

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $declared += substr_count( (string) file_get_contents( $file ), '"reportId"' );
        }

        $this->assertSame( $declared, $checked,
            'some declared reportId was not checked -- the walk has stopped seeing a kind of link' );

        $this->assertSame( [], $dangling,
            'these links point at reports that are not registered: ' . implode( ', ', $dangling ) );

        // Positive control: the lookup must be capable of failing.
        $this->assertArrayNotHasKey( 'definitely-not-a-report', $registry );
    }

    /**
     * A card's "View Full Report" opens a report whose table groups by what
     * the card groups by, so a row on the card is a row in the report with
     * the same count. The Traffic card grouped entry pages by title and the
     * report by path and title: "California Photos 40" on the card was a
     * dozen paginated pages in the report, and "/" was split by title.
     */
    public function testACardsFullReportGroupsByWhatTheCardDoes(): void
    {
        /*
         * Cards whose report is deliberately finer or is not counts at all.
         * Each says why; a new card does not belong here without one.
         */
        $finer = [
            // The report breaks an element's clicks down by the page it is on.
            'content.clickedelements'   => 'clicks',
            // A list of visits, not a count by anything.
            'dashboard.latestVisits'    => 'latest-visits',
        ];

        $reports = [];

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/Base/reports/*.json' ) as $file ) {

            $reports[ basename( $file, '.json' ) ] = json_decode( (string) file_get_contents( $file ), true );
        }

        $differ  = [];
        $checked = 0;

        foreach ( $reports as $name => $definition ) {

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                $target = $widget['more']['reportId'] ?? '';

                if ( $target === '' || ! isset( $reports[ $target ] ) ) {
                    continue;
                }

                $card = $name . '.' . ( $widget['id'] ?? '' );

                if ( ( $finer[ $card ] ?? '' ) === $target ) {
                    continue;
                }

                $checked++;

                $grids = array_filter( (array) ( $reports[ $target ]['widgets'] ?? [] ),
                    static function ( $w ) { return ( $w['type'] ?? '' ) === 'grid'; } );

                $groups = array_map( static function ( $w ) {
                    return (array) ( $w['query']['dimensions'] ?? [] );
                }, $grids );

                if ( ! in_array( (array) ( $widget['query']['dimensions'] ?? [] ), $groups, true ) ) {

                    $differ[] = sprintf( '%s by %s -> %s by %s', $card,
                        $widget['query']['dimensions'] ?? '(none)', $target, implode( ' / ', $groups ) );
                }
            }
        }

        $this->assertGreaterThan( 5, $checked, 'too few cards checked for this to prove anything' );

        $this->assertSame( [], $differ,
            'these cards count different rows from the report they open: ' . implode( '; ', $differ ) );
    }

    // ------------------------------------------------------------------
    // The trend card
    // ------------------------------------------------------------------

    /** A trend card, with two metrics of its own. */
    private static function trendCard(): array
    {
        return [
            'title'   => 'Cards',
            'widgets' => [ [
                'type'        => 'trend-card',
                'id'          => 'card',
                'container'   => 'card-chart',
                'title'       => 'Visits',
                'chartMetric' => 'sessions',
                'query'       => [
                    'metrics' => [ 'sessions', 'totalUsers' ],
                    'dimensions' => [ 'date' ],
                    'sort' => [ [ 'name' => 'date' ] ],
                ],
            ] ],
        ];
    }

    /**
     * A card's boxes are ABOVE its chart, which is the type's whole shape.
     *
     * A full-width trend leads with the chart, because there the chart IS the
     * thing and the totals under it are detail. Half a row is not enough chart
     * for that to be true: what a reader takes from a card is the figure, and
     * the plot is the shape behind it.
     *
     * Asserted on the ORDER the two containers appear in the markup, because
     * that is the whole of what "above" means here -- both are block elements
     * in one column.
     */
    public function testATrendCardDrawsItsBoxesAboveItsChart(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( self::trendCard(), [] );

        $boxes = strpos( $html, 'id="card-metrics"' );
        $chart = strpos( $html, 'id="card-chart"' );

        $this->assertNotFalse( $boxes, 'the card drew no metric boxes' );
        $this->assertNotFalse( $chart, 'the card drew no chart container' );

        $this->assertLessThan( $chart, $boxes,
            'a trend card reads top down from the number: boxes, then the shape behind them' );

        // ...and a full-width trend is still the other way round.
        $definition = self::trendCard();
        $definition['widgets'][0]['type'] = 'trend';

        $plain = $this->renderedWith( $definition, [] );

        $this->assertGreaterThan( strpos( $plain, 'id="card-chart"' ),
            strpos( $plain, 'id="card-metrics"' ),
            'a full-width trend leads with its chart' );
    }

    /**
     * The boxes carry the class the borders are removed by.
     *
     * The zero borders ARE the type's visual difference -- two bordered boxes
     * stacked above a plot read as three separate panels -- and CSS cannot
     * reach them without something to select on.
     */
    public function testATrendCardsBoxesAreMarkedAsACards(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( self::trendCard(), [] );

        $this->assertStringContainsString( 'class="owa_trendCardMetrics"', $html );

        $plain = self::trendCard();
        $plain['widgets'][0]['type'] = 'trend';

        $this->assertStringNotContainsString( 'owa_trendCardMetrics',
            $this->renderedWith( $plain, [] ) );
    }

    /**
     * A card never inherits a metric set, even where every other widget does.
     *
     * Rendered against three sets, which is the case that would otherwise
     * replace its metrics three times over -- and a card measuring "however the
     * report is being measured" is a card measuring something its author did
     * not choose.
     */
    public function testATrendCardKeepsItsOwnMetricsAcrossEverySet(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( self::trendCard(), self::threeSets() );

        $metrics = [];

        foreach ( \OWA\Tests\ReportRenderHarness::queriesIn( $html ) as $q ) {
            $metrics[] = $q['query']['metrics'];
        }

        $this->assertNotEmpty( $metrics );

        foreach ( $metrics as $m ) {
            $this->assertSame( 'sessions,totalUsers', $m,
                'a metric set replaced a trend card\'s own metrics' );
        }
    }

    /**
     * ...and a card with none of its own asks for none, rather than silently
     * borrowing the set.
     *
     * This is the state CustomReports::OWN_METRIC_TYPES refuses on save. A
     * hand-written definition can still reach the renderer, and what it must
     * NOT do there is quietly become a different widget.
     */
    public function testATrendCardWithNoMetricsBorrowsNone(): void
    {
        $this->requireDbAsAdmin();

        $definition = self::trendCard();

        unset( $definition['widgets'][0]['query']['metrics'] );
        unset( $definition['widgets'][0]['chartMetric'] );

        $html = $this->renderedWith( $definition, self::threeSets() );

        foreach ( \OWA\Tests\ReportRenderHarness::queriesIn( $html ) as $q ) {
            /* Absent and empty are the same answer here: it asked for no metrics. */
            $this->assertSame( '', (string) ( $q['query']['metrics'] ?? '' ) );
        }
    }

    /**
     * A card charts its first metric when it names no chartMetric.
     *
     * The blanket rule is the opposite -- a trend that names none draws no
     * chart, because half the shipped trends rely on that and a fallback would
     * start drawing charts on thirty-two reports. No trend card predates the
     * type, so there is nothing a fallback could change, and a widget whose
     * whole shape is a chart should not render as an empty box because its
     * author left one field alone.
     */
    public function testATrendCardChartsItsFirstMetricByDefault(): void
    {
        $this->requireDbAsAdmin();

        $definition = self::trendCard();

        unset( $definition['widgets'][0]['chartMetric'] );

        $html = $this->renderedWith( $definition, [] );

        $charted = [];

        foreach ( \OWA\Tests\ReportRenderHarness::commandsIn( $html ) as $c ) {
            $charted[] = $c;
        }

        $this->assertNotEmpty(
            array_filter( $charted, function ( $c ) { return strpos( $c, 'makeAreaChart' ) !== false; } ),
            'a trend card with no chartMetric drew no chart' );

        // ...and a full-width trend still does not.
        $plain = $definition;
        $plain['widgets'][0]['type'] = 'trend';

        $plainCommands = \OWA\Tests\ReportRenderHarness::commandsIn( $this->renderedWith( $plain, [] ) );

        $this->assertSame( [],
            array_values( array_filter( $plainCommands,
                function ( $c ) { return strpos( $c, 'makeAreaChart' ) !== false; } ) ),
            'a trend that names no chartMetric must still draw no chart' );
    }

    /**
     * A trend of one day is charted by hour.
     *
     * By `date` it is a single point. `date` becomes `dateHour` as the x
     * dimension and in a sort naming it; a breakdown stays, and a period of
     * more than a day keeps days.
     */
    public function testATrendOfOneDayIsByHour(): void
    {
        $day  = self::period( '20261030', '20261030' );
        $week = self::period( '20261024', '20261030' );

        $trend = [ 'metrics' => [ 'sessions' ], 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ];

        $this->assertSame(
            [ 'metrics' => [ 'sessions' ], 'dimensions' => [ 'dateHour' ], 'sort' => [ [ 'name' => 'dateHour' ] ] ],
            \OWA\Core\ConfiguredReport::trendQuery( $trend, $day ) );

        $this->assertSame( $trend, \OWA\Core\ConfiguredReport::trendQuery( $trend, $week ) );
        $this->assertSame( $trend, \OWA\Core\ConfiguredReport::trendQuery( $trend, null ) );

        // This week on its first day, This month on the 1st: one day queried,
        // an axis of a week or a month, so by day.
        foreach ( [ '20261121', '20261130' ] as $axisEnd ) {

            $this->assertSame( $trend, \OWA\Core\ConfiguredReport::trendQuery( $trend,
                self::period( '20261115', '20261115', $axisEnd ) ), "axis to $axisEnd" );
        }

        $broken = \OWA\Core\ConfiguredReport::trendQuery(
            [ 'dimensions' => [ 'date', 'medium' ], 'sort' => [ [ 'name' => 'date', 'descending' => true ] ] ], $day );

        $this->assertSame( [ 'dateHour', 'medium' ], $broken['dimensions'] );
        $this->assertSame( [ [ 'name' => 'dateHour', 'descending' => true ] ], $broken['sort'] );

        // A trend over something other than days is the author's choice.
        $months = [ 'dimensions' => [ 'yearMonth' ], 'sort' => [ [ 'name' => 'yearMonth' ] ] ];

        $this->assertSame( $months, \OWA\Core\ConfiguredReport::trendQuery( $months, $day ) );
    }

    /**
     * By the axis, not the dates queried. On its first day "this week" and
     * "this month" query one day, and their axis is the week or the month:
     * by hour, the day's hours sat in the first 24 of 168. Today is by hour.
     */
    public function testAOneDayStartOfAWeekOrMonthIsByDay(): void
    {
        $trend = [ 'metrics' => [ 'sessions' ], 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ];

        $cases = [
            [ 'this_week',  '2026-11-15', 'date' ],     // a Sunday
            [ 'this_month', '2026-11-01', 'date' ],
            [ 'this_year',  '2026-01-01', 'date' ],
            [ 'today',      '2026-11-15', 'dateHour' ],
            [ 'yesterday',  '2026-11-16', 'dateHour' ],
        ];

        foreach ( $cases as list( $name, $today, $x ) ) {

            $tp      = new \OWA\Module\Base\Classes\TimePeriod();
            $tp->now = ( new DateTimeImmutable( $today . ' 08:15' ) )->getTimestamp();
            $tp->set( $name );

            $this->assertSame( [ $x ], \OWA\Core\ConfiguredReport::trendQuery( $trend, $tp )['dimensions'], "$name on $today" );
        }
    }

    /**
     * ...and that is the query a rendered trend issues, and the axis its chart
     * is drawn over.
     */
    public function testARenderedTrendOfOneDayQueriesByHour(): void
    {
        $this->requireDbAsAdmin();

        foreach ( [ 'yesterday' => 'dateHour', 'last_seven_days' => 'date' ] as $period => $x ) {

            $html = $this->renderedWith( self::trendCard(), [], [ 'period' => $period ] );

            $query = $this->queryFor( $html, 'cardurl' );

            $this->assertSame( $x, $query['dimensions'], $period );
            $this->assertSame( $x, $query['sort'], $period );

            $this->assertSame( [ 'makeAreaChart', [ [ 'x' => $x, 'y' => 'sessions' ] ], 'card-chart' ],
                $this->widgetNamed( $html, 'card' )['queue'][0] ?? null,
                "the $period chart is not drawn over $x" );
        }
    }

    /**
     * A compared report's widgets ask for the comparison, as they ask for the
     * period: the report view builds its link state by hand, and it once left
     * the comparison out, so the page said "Compare" and no widget did.
     */
    public function testAComparedReportsWidgetsQueryTheComparison(): void
    {
        $this->requireDbAsAdmin();

        $query = $this->queryFor( $this->renderedWith( self::trendCard(), [],
            [ 'period' => 'last_28_days', 'compare' => 'previous_year' ] ), 'cardurl' );

        $this->assertSame( 'previous_year', $query['compare'] ?? null );
        $this->assertArrayNotHasKey( 'compareStartDate', $query );

        $query = $this->queryFor( $this->renderedWith( self::trendCard(), [],
            [ 'period' => 'last_28_days', 'compare' => 'date_range',
                   'compareStartDate' => '20250101', 'compareEndDate' => '20250131' ] ), 'cardurl' );

        $this->assertSame( [ 'date_range', '20250101', '20250131' ],
            [ $query['compare'] ?? null, $query['compareStartDate'] ?? null, $query['compareEndDate'] ?? null ] );

        $query = $this->queryFor( $this->renderedWith( self::trendCard(), [], [ 'period' => 'last_28_days' ] ), 'cardurl' );

        $this->assertArrayNotHasKey( 'compare', $query, 'no comparison asked for, none passed on' );
    }

    /**
     * A share chart shows the period only, so its query does not ask for the
     * comparison -- which would cost two more queries for nothing drawn --
     * while the rest of the report's state, the period, still reaches it.
     */
    public function testAShareChartDoesNotQueryTheComparison(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Pie',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'pie', 'id' => 'medium', 'container' => 'traffic-sources', 'chartMetric' => 'sessions',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ],
            ],
        ], [], [ 'period' => 'last_28_days', 'compare' => 'previous_year' ] );

        $query = $this->queryFor( $html, 'mediumurl' );

        $this->assertArrayNotHasKey( 'compare', $query );
        $this->assertSame( 'last_28_days', $query['period'] ?? null );
    }

    /**
     * A grid declared `compare: false` queries the period without the
     * comparison; one that does not declare it still queries both.
     */
    public function testAGridDeclaredCompareFalseDoesNotQueryTheComparison(): void
    {
        $this->requireDbAsAdmin();

        $grid = fn ( string $id, array $extra ) => $extra + [ 'type' => 'grid', 'id' => $id, 'container' => $id,
            'query' => [ 'metrics' => [ 'sessions' ], 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ];

        $html = $this->renderedWith( [
            'title'   => 'Grids',
            'metrics' => [ 'sessions' ],
            'widgets' => [ $grid( 'visits', [ 'compare' => false ] ), $grid( 'media', [] ) ],
        ], [], [ 'period' => 'last_28_days', 'compare' => 'date_range',
            'compareStartDate' => '20250101', 'compareEndDate' => '20250131' ] );

        $query = $this->queryFor( $html, 'visitsurl' );
        $this->assertArrayNotHasKey( 'compare', $query );
        $this->assertArrayNotHasKey( 'compareStartDate', $query );
        $this->assertSame( 'last_28_days', $query['period'] ?? null );

        $this->assertSame( 'date_range', $this->queryFor( $html, 'mediaurl' )['compare'] ?? null );
    }

    /** Most Recent Visits lists single visits, which a comparison cannot match. */
    public function testTheVisitListsAreNotCompared(): void
    {
        foreach ( [ 'dashboard' => 'latestVisits', 'latest-visits' => 'dim' ] as $report => $id ) {

            $definition = json_decode( (string) file_get_contents( dirname( __DIR__ ) . "/modules/Base/reports/$report.json" ), true );
            $widget     = array_values( array_filter( $definition['widgets'], fn ( $w ) => ( $w['id'] ?? '' ) === $id ) )[0] ?? [];

            $this->assertFalse( $widget['compare'] ?? null, "$report $id" );
        }
    }

    /** Every shipped definition, by report id. */
    private static function shippedById(): array
    {
        $out = [];

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $out[ basename( $file, '.json' ) ] = json_decode( (string) file_get_contents( $file ), true );
        }

        return $out;
    }

    /** One widget of a shipped definition, by id. */
    private static function shippedWidget( string $report, string $id ): array
    {
        $definition = self::shippedById()[ $report ] ?? [];

        return array_values( array_filter( (array) ( $definition['widgets'] ?? [] ),
            fn ( $w ) => ( $w['id'] ?? '' ) === $id ) )[0] ?? [];
    }

    /**
     * Grids, cards and pies that sort on a METRIC sort descending, so the
     * largest rows come first. A sort on a dimension (date, scroll depth,
     * prior sessions) may ascend. A metric sort that ascends on purpose is
     * listed here.
     */
    const ASCENDING_METRIC_SORTS = [];

    public function testEveryMetricSortIsDescending(): void
    {
        $ascending = [];
        $checked   = 0;

        foreach ( self::shippedById() as $report => $definition ) {

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                $query = (array) ( $widget['query'] ?? [] );

                if ( ! isset( $query['sort'] ) ) {

                    continue;
                }

                $dimensions = (array) ( $query['dimensions'] ?? [] );

                foreach ( (array) $query['sort'] as $item ) {

                    $column = (string) $item['name'];
                    $sort   = $column . ( empty( $item['descending'] ) ? '' : '-' );

                    if ( in_array( $column, $dimensions, true ) ) {

                        continue;
                    }

                    $checked++;

                    $key = $report . ':' . ( $widget['id'] ?? '' );

                    if ( substr( $sort, -1 ) !== '-' && ! in_array( $key, self::ASCENDING_METRIC_SORTS, true ) ) {

                        $ascending[] = $key . ' sorts ' . $sort;
                    }
                }
            }
        }

        $this->assertGreaterThan( 40, $checked, 'too few metric sorts read, so this proves nothing' );
        $this->assertSame( [], $ascending, 'these widgets rank their smallest rows first' );
        $this->assertSame( [ [ 'name' => 'sessions', 'descending' => true ] ], self::shippedWidget( 'sources', 'dim' )['query']['sort'] ?? null );
    }

    /** An order list holds single orders, which a comparison period cannot match. */
    public function testTheOrderListsAreNotCompared(): void
    {
        foreach ( [ 'transactions' => 'orders', 'ecommerce' => 'topOrders' ] as $report => $id ) {

            $widget = self::shippedWidget( $report, $id );

            $this->assertSame( [ 'transactionId' ], $widget['query']['dimensions'] ?? null, "$report $id" );
            $this->assertFalse( $widget['compare'] ?? null, "$report $id" );
        }
    }

    /**
     * A report drawn once per metric set (no `metrics`, no `metricSets`) has
     * no grid with metrics of its own: the grid's own metrics win over the
     * set's (report_widgets.php), so every tab would draw the same grid.
     */
    public function testATabbedReportsGridsFollowTheSet(): void
    {
        $own     = [];
        $tabbed  = 0;

        foreach ( self::shippedById() as $report => $definition ) {

            if ( isset( $definition['metrics'] ) || isset( $definition['metricSets'] ) ) {

                continue;
            }

            $tabbed++;

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                if ( in_array( $widget['type'] ?? '', [ 'grid', 'grid-card', 'pie' ], true )
                     && ! empty( $widget['query']['metrics'] ) ) {

                    $own[] = $report . ':' . ( $widget['id'] ?? '' );
                }
            }
        }

        $this->assertGreaterThan( 10, $tabbed, 'too few tabbed reports read, so this proves nothing' );
        $this->assertSame( [], $own, 'these grids draw the same metrics on every tab' );

    }

    /**
     * Entry Pages and Exit Pages measure fixed metrics: declared on the
     * report, so no metric-set tabs are drawn, and their grids sort on the
     * metric the report is about, largest first.
     */
    public function testEntryAndExitPagesHaveFixedMetrics(): void
    {
        foreach ( [ 'entry-pages' => [ [ 'sessions', 'bounceRate', 'engagementRate' ], [ [ 'name' => 'sessions', 'descending' => true ] ] ],
                    'exit-pages'  => [ [ 'pageViews', 'exits', 'exitRate' ], [ [ 'name' => 'exits', 'descending' => true ] ] ] ] as $report => [ $metrics, $sort ] ) {

            $definition = self::shippedById()[ $report ];

            $this->assertSame( $metrics, $definition['metrics'] ?? null, $report );
            $this->assertArrayNotHasKey( 'metricSets', $definition, $report );
            $this->assertSame( $metrics, self::shippedWidget( $report, 'dim' )['query']['metrics'] ?? null, $report );
            $this->assertSame( $sort, self::shippedWidget( $report, 'dim' )['query']['sort'] ?? null, $report );
        }
    }

    /** A report with fixed metrics draws its widgets once, with no metric-set tabs. */
    public function testAFixedMetricReportDrawsNoTabs(): void
    {
        $this->requireDbAsAdmin();

        foreach ( [ 'exit-pages' => 'pageViews,exits,exitRate', 'entry-pages' => 'sessions,bounceRate,engagementRate' ] as $report => $metrics ) {

            $html    = $this->renderedWith( self::shippedById()[ $report ], self::threeSets() );
            $queries = \OWA\Tests\ReportRenderHarness::queriesIn( $html );

            $this->assertCount( 2, $queries, "$report: the trend and the grid, once each" );

            foreach ( $queries as $query ) {

                $this->assertSame( $metrics, $query['query']['metrics'] ?? null, $report );
            }

            foreach ( \OWA\Tests\ReportRenderHarness::explorersIn( $html ) as $e ) {

                foreach ( array_keys( self::threeSets() ) as $set ) {

                    $this->assertStringStartsNotWith( $set . '_', (string) $e['container'], "$report drew a $set tab" );
                }
            }
        }
    }

    /** Creative Performance counts the sessions credited to an ad, as Ad Performance does. */
    public function testCreativePerformanceCountsOnlyAdSessions(): void
    {
        $definitions = self::shippedById();

        $this->assertSame( [ [ 'dimension' => 'attributedAd', 'operator' => 'notEmpty' ] ],
            $definitions['creative-performance']['settings']['dimensionFilters'] ?? null );
        $this->assertSame( $definitions['ads']['settings']['dimensionFilters'] ?? null,
            $definitions['creative-performance']['settings']['dimensionFilters'] ?? null );
    }

    /** A stand-in for a TimePeriod: only its two dates are read. */
    private static function period( string $start, string $end, ?string $axisEnd = null ): object
    {
        $date = function ( string $yyyymmdd ) {
            return new class( $yyyymmdd ) {
                public function __construct( private string $d ) {}
                public function getYyyymmdd() { return $this->d; }
            };
        };

        return new class( $date( $start ), $date( $end ), $axisEnd ?? $end ) {
            public function __construct( private object $s, private object $e, private string $a ) {}
            public function getStartDate() { return $this->s; }
            public function getEndDate() { return $this->e; }
            public function getAxisEndDate() { return $this->a; }
        };
    }

    /**
     * Row actions are named, never spelled out: a definition lists names, and
     * a name nothing registers -- a module's, with the module off -- is left
     * out rather than drawn.
     */
    public function testRowActionsAreAListOfNames(): void
    {
        $grid = ['type' => 'grid', 'query' => ['dimensions' => [ 'pagePathPlusQuery' ]]];

        $this->assertSame('', \OWA\Core\ConfiguredReport::getDefinitionError(
            ['title' => 'T', 'widgets' => [$grid + ['rowActions' => ['heatmap', 'clicks']]]]));

        foreach (['heatmap', ['do' => 'base.optionsGeneral'], ['javascript:alert(1)']] as $bad) {
            $this->assertStringContainsString('rowActions', \OWA\Core\ConfiguredReport::getDefinitionError(
                ['title' => 'T', 'widgets' => [$grid + ['rowActions' => $bad]]]));
        }

        $ids = array_column(\OWA\Core\ConfiguredReport::resolveRowActions(
            ['rowActions' => ['heatmap', 'noSuchAction', 'paths']]), 'id');

        $this->assertSame(['heatmap', 'paths'], $ids);
    }

    /**
     * The Pages grid hands each action to the page as a link carrying the
     * report's Property and period, with a placeholder per row value; the
     * path heatmap only for a grid grouped by pagePath first.
     */
    public function testThePagesGridEmitsItsRowActions(): void
    {
        $this->requireDbAsAdmin();

        $definition = json_decode((string) file_get_contents(__DIR__ . '/../modules/Base/reports/pages.json'), true);

        $html = $this->renderedWith($definition, []);

        $actions = array_column((array) ($this->widgetNamed($html, 'dim')['options']['grid']['rowActions'] ?? []), null, 'id');

        $this->assertSame('pagePath', $actions['pathHeatmap']['first']);
        $this->assertSame('Heatmap', $actions['pathHeatmap']['label']);
        $this->assertStringContainsString('do=base.overlayLauncher', $actions['pathHeatmap']['href']);
        $this->assertStringContainsString('pagePath=__OWA_ROW_pagePath__', $actions['pathHeatmap']['href']);
        $this->assertStringContainsString('period=last_thirty_days', $actions['pathHeatmap']['href']);
        $this->assertTrue($actions['pathHeatmap']['newWindow']);
        $this->assertSame('pagePathPlusQuery', $actions['heatmap']['first'],
            'the exact-page heatmap is for the grid regrouped by the path and its query string');

        $this->assertSame('', $actions['clicks']['first']);
        $this->assertStringContainsString('reportId=dom-clicks', $actions['clicks']['href']);
        $this->assertStringContainsString('pagePath=__OWA_ROW_pagePath__', $actions['clicks']['href']);
    }

    /** Render a definition against a given set of metric sets. */
    private function renderedWith( array $definition, array $metricSets, array $params = [] ): string
    {
        require_once __DIR__ . '/ReportCharacterizationHarness.php';
        require_once __DIR__ . '/ReportRenderHarness.php';

        $controller = new \OWA\Core\ConfiguredReport(
            $params + [ 'period' => 'last_thirty_days' ] );

        $controller->setDefinition( $definition );

        self::drawnAsReady( $controller );

        $data = (array) $controller->doAction();

        $data['metricSets'] = $metricSets;

        return (string) \OWA\Core\CoreAPI::displayView( $data );
    }

    private function requireDbAsAdmin(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'rendering a report loads the site list and the period' );
        }

        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole( 'admin' );
        $user->setAuthStatus( true );
    }

    private static function threeSets(): array
    {
        return [
            'site_usage' => [ 'label' => 'Site Usage', 'metrics' => 'sessions', 'chartMetric' => 'sessions' ],
            'ecommerce'  => [ 'label' => 'e-commerce', 'metrics' => 'transactions', 'chartMetric' => 'transactions' ],
            'goals'      => [ 'label' => 'Goals', 'metrics' => 'goalValueAll', 'chartMetric' => 'sessions' ],
        ];
    }

    /**
     * A report that declares no metrics is measured every way the site offers.
     */
    public function testAReportWithoutMetricsRendersOncePerSet(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Browsers',
            'widgets' => [ [ 'type' => 'grid', 'id' => 'dim',
                'container' => 'dimension-grid', 'query' => [ 'dimensions' => [ 'browserType' ] ] ] ],
        ], self::threeSets() );

        $containers = [];

        foreach ( \OWA\Tests\ReportRenderHarness::explorersIn( $html ) as $e ) {
            $containers[] = $e['container'];
        }

        $this->assertSame(
            [ 'site_usage_dimension-grid', 'ecommerce_dimension-grid', 'goals_dimension-grid' ],
            $containers,
            'one widget per set, each rendering into its own container' );

        // ...each asking for its own set's metrics.
        $metrics = [];

        foreach ( \OWA\Tests\ReportRenderHarness::queriesIn( $html ) as $q ) {
            $metrics[] = $q['query']['metrics'];
        }

        $this->assertSame( [ [ 'sessions' ], [ 'transactions' ], [ 'goalValueAll' ] ], $metrics );
    }

    /**
     * A report that DOES declare metrics has said how it measures, and renders
     * once regardless of what the site offers.
     *
     * Web Pages is page views and visits; it is not "page views, measured by
     * e-commerce". The declaration makes the distinction, not which subview a
     * report uses, and 21 of the multi-set reports declare metrics
     * that never reach a query -- they are the other kind, carrying a
     * declaration that belongs to this one.
     */
    public function testAReportWithMetricsRendersOnce(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Web Pages',
            'metrics' => [ 'pageViews', 'sessions' ],
            'widgets' => [ [ 'type' => 'grid', 'id' => 'dim',
                'container' => 'dimension-grid', 'query' => [ 'dimensions' => [ 'pagePath' ] ] ] ],
        ], self::threeSets() );

        $queries = \OWA\Tests\ReportRenderHarness::queriesIn( $html );

        $this->assertCount( 1, $queries, 'a report that measures one way renders one widget' );
        $this->assertSame( 'pageViews,sessions', $queries[0]['query']['metrics'],
            "the site's sets must not override what the report declared" );
    }

    /**
     * A widget renders only for the sets it names.
     */
    public function testAWidgetCanBeLimitedToCertainSets(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Browsers',
            'widgets' => [
                [ 'type' => 'grid', 'id' => 'all', 'container' => 'all-grid',
                       'query' => [ 'dimensions' => [ 'browserType' ] ] ],
                [ 'type' => 'grid', 'id' => 'rev', 'container' => 'rev-grid',
                       'metricSets' => [ 'ecommerce' ],
                       'query' => [ 'dimensions' => [ 'browserType' ] ] ],
            ],
        ], self::threeSets() );

        $containers = [];

        foreach ( \OWA\Tests\ReportRenderHarness::explorersIn( $html ) as $e ) {
            $containers[] = $e['container'];
        }

        $this->assertSame( [
            'site_usage_all-grid',
            'ecommerce_all-grid', 'ecommerce_rev-grid',
            'goals_all-grid',
        ], $containers,
            'the unnamed widget renders for every set; the named one only for its own' );
    }

    /**
     * Two sets must never render into one element.
     *
     * They would overwrite each other, and only one would ever be visible --
     * with an identical command list and identical queries, so nothing in the
     * recording would show it.
     */
    public function testNoTwoSetsShareAContainer(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Browsers',
            'widgets' => [
                [ 'type' => 'trend', 'id' => 'trend', 'container' => 'trend-chart',
                       'query' => [ 'dimensions' => [ 'date' ] ] ],
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'browserType' ] ] ],
            ],
        ], self::threeSets() );

        $containers = [];

        foreach ( \OWA\Tests\ReportRenderHarness::explorersIn( $html ) as $e ) {
            $containers[] = $e['container'];
        }

        $this->assertSame( $containers, array_unique( $containers ),
            'a container is used twice, so one set is rendering over another: '
            . implode( ', ', $containers ) );

        $this->assertCount( 6, $containers, 'two widgets across three sets' );
    }

    /**
     * A widget's title is its name; showing it is a separate choice.
     *
     * A widget can be named without the name being drawn -- what a report
     * builder listing widgets needs, and what a report wants when the
     * surrounding layout already says what the thing is.
     */
    public function testAWidgetTitleIsShownByDefault(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'R',
            'metrics' => [ 'sessions' ],
            'widgets' => [ [ 'type' => 'grid', 'id' => 'g', 'container' => 'g-grid',
                'title' => 'Transaction Roster', 'query' => [ 'dimensions' => [ 'pagePath' ] ] ] ],
        ], [] );

        $this->assertStringContainsString( 'Transaction Roster', $html );
    }

    public function testAWidgetTitleCanBeHiddenWithoutLosingIt(): void
    {
        $this->requireDbAsAdmin();

        $definition = [
            'title'   => 'R',
            'metrics' => [ 'sessions' ],
            'widgets' => [ [ 'type' => 'grid', 'id' => 'g', 'container' => 'g-grid',
                'title' => 'Transaction Roster', 'showTitle' => false,
                'query' => [ 'dimensions' => [ 'pagePath' ] ] ] ],
        ];

        $html = $this->renderedWith( $definition, [] );

        $this->assertStringNotContainsString( 'Transaction Roster', $html,
            'showTitle false must stop it being drawn' );

        // ...and the widget is still NAMED -- the definition keeps it, so
        // anything listing widgets still has something to call this one.
        $this->assertSame( 'Transaction Roster',
            $definition['widgets'][0]['title'],
            'hiding a title must not mean discarding it' );
    }

    /** A widget with no title draws no header at all. */
    public function testAWidgetWithoutATitleDrawsNoHeader(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'R',
            'metrics' => [ 'sessions' ],
            'widgets' => [ [ 'type' => 'grid', 'id' => 'g', 'container' => 'g-grid',
                'query' => [ 'dimensions' => [ 'pagePath' ] ] ] ],
        ], [] );

        $this->assertStringNotContainsString( 'owa_reportSectionHeader', $html );
    }

    /**
     * Read one widget's emitted query back out of the rendered page.
     *
     * The merge that matters happens in the template, not in the declaration,
     * so an assertion against the declared bag would pass with the precedence
     * reversed. Reading the query the browser will actually request is the
     * only check that cannot go vacuous.
     */
    private function queryFor( string $html, string $var ): array
    {
        require_once __DIR__ . '/ReportRenderHarness.php';

        foreach ( \OWA\Tests\ReportRenderHarness::queriesIn( $html ) as $entry ) {

            if ( $entry['var'] === $var ) {

                return (array) $entry['query'];
            }
        }

        $this->fail( "no query named '$var' was emitted" );
    }

    /**
     * The description a rendered report hands owa.reportWidgets.js for the
     * widget published as $name.
     *
     * @return array<string, mixed>
     */
    private function widgetNamed( string $html, string $name ): array
    {
        require_once __DIR__ . '/ReportRenderHarness.php';

        foreach ( \OWA\Tests\ReportRenderHarness::widgetsIn( $html ) as $widget ) {

            if ( ( $widget['name'] ?? null ) === $name ) {

                return $widget;
            }
        }

        $this->fail( "no widget named '$name' was handed over" );
    }

    private function constraintReport( array $widgetExtra, $reportConstraints = null ): array
    {
        $definition = [
            'title'   => 'Constrained',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ] + $widgetExtra,
            ],
        ];

        if ( $reportConstraints !== null ) {

            $definition['settings'] = [ 'dimensionFilters' => $reportConstraints ];
        }

        return $this->queryFor(
            $this->renderedWith( $definition, [], [] ), 'dimurl' );
    }

    /**
     * A widget narrows the report further; it does not start again.
     *
     * `traffic` is the case: three metric boxes, each measuring a different
     * medium. If a widget's constraint REPLACED the report's, a widget on a
     * detail report would quietly widen from "this one host" to every host --
     * a data bug that reads as a reporting error, not a definition one.
     */
    public function testAWidgetConstraintIsAddedToTheReports(): void
    {
        $this->requireDbAsAdmin();

        $query = $this->constraintReport(
            [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => 'organic-search' ] ] ],
            [ [ 'dimension' => 'host', 'value' => 'example.com' ] ] );

        $this->assertSame( [ [ 'dimension' => 'host', 'value' => 'example.com' ], [ 'dimension' => 'medium', 'value' => 'organic-search' ] ],
            $query['dimensionFilters'] ?? null, "a widget's filter must narrow the report's, not replace it" );
    }

    /**
     * The report's constraint still applies to a widget that adds none.
     */
    public function testAWidgetWithoutAConstraintKeepsTheReports(): void
    {
        $this->requireDbAsAdmin();

        $query = $this->constraintReport( [],
            [ [ 'dimension' => 'host', 'value' => 'example.com' ] ] );

        $this->assertSame( [ [ 'dimension' => 'host', 'value' => 'example.com' ] ], $query['dimensionFilters'] ?? null );
    }

    /**
     * An empty side is dropped rather than joined: an empty report-wide part
     * joined on would emit `,medium==organic-search` -- an empty first clause,
     * one malformed string among others that look alike.
     */
    public function testAWidgetConstraintDoesNotLeadWithACommaWhenTheReportHasNone(): void
    {
        $this->requireDbAsAdmin();

        $query = $this->constraintReport(
            [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => 'organic-search' ] ] ] );

        $this->assertSame( [ [ 'dimension' => 'medium', 'value' => 'organic-search' ] ], $query['dimensionFilters'] ?? null,
            'an absent report filter must not contribute an empty one' );
    }

    /** A widget's constraint encodes a request value, like the report's does. */
    public function testAWidgetConstraintEncodesARequestValue(): void
    {
        $this->requireDbAsAdmin();

        $definition = [
            'title'   => 'Constrained',
            'metrics' => [ 'sessions' ],
            'params'  => [ 'host' => [] ],
            'widgets' => [
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ],
                       'dimensionFilters' => [ [ 'dimension' => 'host', 'fromParam' => 'host' ] ] ],
            ],
        ];

        $viaWidget = $this->queryFor(
            $this->renderedWith( $definition, [], [ 'host' => 'a b&c' ] ), 'dimurl' );

        // The same constraint, declared report-wide instead. Asserting the two
        // agree checks the encoding without restating it: a literal written
        // here has to account for the encode on the way out and the decode on
        // the way back in, and getting that wrong looks like a passing test.
        $reportWide = $definition;
        $reportWide['settings'] = [ 'dimensionFilters' => $reportWide['widgets'][0]['dimensionFilters'] ];
        unset( $reportWide['widgets'][0]['dimensionFilters'] );

        $viaReport = $this->queryFor(
            $this->renderedWith( $reportWide, [], [ 'host' => 'a b&c' ] ), 'dimurl' );

        $this->assertSame( $viaReport['dimensionFilters'], $viaWidget['dimensionFilters'] ?? null,
            'a widget filter must carry a request value exactly as a report one does' );

        $this->assertSame( 'a b&c', $viaReport['dimensionFilters'][0]['value'] ?? null,
            'the value must survive the round trip intact, ampersand and all' );
    }

    /**
     * A widget's constraint is checked exactly as the report's is.
     *
     * @dataProvider badWidgetConstraintProvider
     */
    public function testABadWidgetConstraintIsRefused( array $constraints, string $because ): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title'   => 'Constrained',
            'widgets' => [
                [ 'type' => 'grid', 'dimensionFilters' => $constraints ],
            ],
        ] );

        $this->assertNotSame( '', $error, $because );
        $this->assertStringContainsString( 'widget 0', $error,
            'the error must name the widget, or an author cannot find it' );
    }

    public static function badWidgetConstraintProvider(): array
    {
        return [
            'no dimension' => [
                [ [ 'value' => 'organic-search' ] ],
                'refused by the one check of a filter',
            ],
            'undeclared parameter' => [
                [ [ 'dimension' => 'host', 'fromParam' => 'host' ] ],
                'a parameter the report does not declare is never read',
            ],
        ];
    }

    /**
     * A metric box draws its own label, and is not also given a header.
     *
     * The label belongs inside the box, above the number. Rendering the
     * widget's title as a section header as well would print the same words
     * twice, one above the other.
     */
    public function testAMetricBoxesWidgetLabelsItselfWithoutADuplicateHeader(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Boxes',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'metric-boxes', 'id' => 'fromsearch',
                       'container' => 'trend-metrics-search',
                       'title' => 'Visits From Search Engines',
                       'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ],
            ],
        ], [] );

        // Three arguments, not four: makeMetricBoxes takes no template id.
        $this->assertSame( [ [ 'makeMetricBoxes', '', 'Visits From Search Engines' ] ],
            $this->widgetNamed( $html, 'fromsearch' )['queue'],
            'the title must reach the box as its label' );

        $this->assertStringNotContainsString(
            '<h2 class="owa_reportSectionTitle">Visits From Search Engines</h2>', $html,
            'a widget that draws its own label must not also get the generic header' );
    }

    /**
     * With several metrics each box keeps its metric's name, and the title is
     * the heading over them. Lent to every box, it labelled four different
     * totals "Totals".
     */
    public function testSeveralMetricBoxesKeepTheirNamesUnderTheTitle(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Boxes',
            'widgets' => [
                [ 'type' => 'metric-boxes', 'id' => 'totals', 'container' => 'totals',
                       'title' => 'Totals',
                       'query' => [ 'metrics' => [ 'sessions', 'pageViews' ] ] ],
            ],
        ], [] );

        $this->assertSame( [ [ 'makeMetricBoxes', '', '' ] ],
            $this->widgetNamed( $html, 'totals' )['queue'],
            'no box may be labelled with the title' );

        $this->assertStringContainsString(
            '<h2 class="owa_reportSectionTitle">Totals</h2>', $html,
            'the title is the heading over the boxes' );
    }

    /**
     * A pie widget is a share chart of the dimension it queries.
     *
     * Naming the dimension a second time in the widget would be a way for the
     * chart and the query it charts to disagree.
     */
    public function testAPieIsAShareChartOfTheDimensionItQueries(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Pie',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'pie', 'id' => 'medium', 'container' => 'traffic-sources',
                       'chartMetric' => 'sessions',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ],
            ],
        ], [] );

        $pie = $this->widgetNamed( $html, 'medium' );

        $this->assertSame( [ 'metric' => 'sessions', 'dimension' => 'medium' ], $pie['options']['shareChart'] );
        $this->assertSame( [ [ 'makeShareChart' ] ], $pie['queue'] );
        $this->assertStringContainsString( 'owa_shareBody', $html );
        $this->assertStringNotContainsString( 'makePieChart', $html );

        $this->assertSame( 'medium', $this->queryFor( $html, 'mediumurl' )['dimensions'] ?? null,
            'the charted dimension must be the queried one' );
    }

    /**
     * A report may choose its metric sets: the site's, some of the site's, or
     * its own.
     *
     * Absent is the default and means the site's -- Site Usage, e-commerce when
     * the site setting is on. Both are global constants despite living behind
     * MetricSets::forSite(); only
     * e-commerce's PRESENCE varies by site, and nothing varied by report until
     * this key. That is the gap user-authored reports need closed.
     */
    private function sets(): array
    {
        return [
            'site_usage' => [ 'label' => 'Site Usage', 'metrics' => [ 'sessions' ],
                                   'chartMetric' => 'sessions' ],
            'ecommerce'  => [ 'label' => 'e-commerce',
                                   'metrics' => [ 'sessions', 'transactions' ],
                                   'chartMetric' => 'transactions' ],
        ];
    }

    private function grid(): array
    {
        return [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                      'query' => [ 'dimensions' => [ 'campaign' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ];
    }

    /**
     * The resolver, reached directly.
     *
     * Rendering cannot test this: renderedWith() assigns metricSets onto the
     * data bag AFTER doAction(), so it overwrites whatever the definition
     * resolved and every assertion passes whatever the resolver does. Three
     * mutations -- ignoring the key, dropping the written order, and making a
     * declared set ADD to the site's rather than replace them -- all survived
     * an earlier version of these tests that went through the renderer.
     */
    private function resolveSets( array $declared, array $site ): array
    {
        $m = new \ReflectionMethod( \OWA\Core\ConfiguredReport::class, 'resolveMetricSets' );

        return $m->invoke( null, $declared, $site );
    }

    public function testAListNamesTheSitesSetsAndKeepsItsOrder(): void
    {
        $out = $this->resolveSets( [ 'ecommerce', 'site_usage' ], $this->sets() );

        $this->assertSame( [ 'ecommerce', 'site_usage' ], array_keys( $out ),
            'the order written is the order offered, so a report can lead with its own' );
        $this->assertSame( $this->sets()['ecommerce'], $out['ecommerce'],
            'and a named set is the site\'s, unchanged' );
    }

    public function testANamedSetTheSiteDoesNotHaveIsSkippedNotRefused(): void
    {
        // e-commerce is absent wherever the site setting is off. That is the
        // setting working, not a broken definition.
        $out = $this->resolveSets(
            [ 'site_usage', 'ecommerce' ],
            [ 'site_usage' => $this->sets()['site_usage'] ] );

        $this->assertSame( [ 'site_usage' ], array_keys( $out ) );
    }

    /**
     * A declared set need not name a chart metric, and does not get given one.
     *
     * An absent `chartMetric` already means "draw no chart": report_widgets.php
     * guards on `!== ''` before issuing makeAreaChart, the same way `traffic`
     * suppresses its metric boxes. Defaulting it to the set's first metric --
     * which this briefly did -- hands a chart to a set that asked for none.
     */
    public function testADeclaredSetKeepsItsChartMetricAbsent(): void
    {
        $out = $this->resolveSets(
            [ 'roi' => [ 'label' => 'Return',
                                   'metrics' => [ 'transactionRevenue', 'sessions' ] ] ],
            $this->sets() );

        $this->assertArrayNotHasKey( 'chartMetric', $out['roi'],
            'an absent chart metric means no chart, and must stay absent' );
    }

    public function testADeclaredChartMetricIsLeftAlone(): void
    {
        $out = $this->resolveSets(
            [ 'roi' => [ 'label' => 'Return', 'metrics' => [ 'sessions', 'transactions' ],
                                   'chartMetric' => 'transactions' ] ],
            $this->sets() );

        $this->assertSame( 'transactions', $out['roi']['chartMetric'] );
    }

    public function testADeclaredSetReplacesTheSitesRatherThanAddingToThem(): void
    {
        $roi = [ 'label' => 'Return', 'metrics' => [ 'sessions', 'transactionRevenue' ],
                      'chartMetric' => 'transactionRevenue' ];

        $out = $this->resolveSets( [ 'roi' => $roi ], $this->sets() );

        $this->assertSame( [ 'roi' => $roi ], $out,
            "a declared set is this report's own, and the site's do not tag along" );
    }

    /**
     * End to end: the definition's key reaches the data bag the view reads.
     *
     * Uses the site's real sets, so it asserts only what this install has --
     * site_usage. The shape cases above cover what it cannot.
     */
    public function testTheDefinitionsMetricSetsReachTheView(): void
    {
        $this->requireDbAsAdmin();

        $controller = new \OWA\Core\ConfiguredReport( [] );
        $controller->setDefinition( [
            'title'      => 'R',
            'metricSets' => [ 'roi' => [ 'label' => 'Return', 'metrics' => [ 'sessions' ] ] ],
            'widgets'    => [ $this->grid() ],
        ] );

        self::drawnAsReady( $controller );

        $data = (array) $controller->doAction();

        $this->assertSame( [ 'roi' ], array_keys( (array) $data['metricSets'] ) );
        $this->assertSame( 'Return', $data['metricSets']['roi']['label'] );
    }

    /** A declared label may carry a placeholder like any other authored string. */
    public function testADeclaredSetLabelInterpolates(): void
    {
        $this->requireDbAsAdmin();

        $controller = new \OWA\Core\ConfiguredReport(
            [ 'campaign' => 'spring' ] );
        $controller->setDefinition( [
            'title'      => 'R',
            'params'     => [ 'campaign' => [] ],
            'metricSets' => [ 'c' => [
                'label' => 'Campaign {campaign}', 'metrics' => [ 'sessions' ] ] ],
            'widgets'    => [ $this->grid() ],
        ] );

        self::drawnAsReady( $controller );

        $data = (array) $controller->doAction();

        $this->assertSame( 'Campaign spring', $data['metricSets']['c']['label'] );
    }

    /**
     * @dataProvider badMetricSetsProvider
     */
    public function testAnUnusableMetricSetsIsRefused( $metricSets, string $because, array $extra = [] ): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError(
            [ 'title' => 'R', 'metricSets' => $metricSets ] + $extra );

        $this->assertStringContainsString( $because, $error );
    }

    public static function badMetricSetsProvider(): array
    {
        return [
            'not an array'   => [ 'site_usage', 'must be a non-empty list' ],
            'empty'          => [ [], 'must be a non-empty list' ],
            'list of objects' => [
                [ [ 'label' => 'x', 'metrics' => [ 'sessions' ] ] ],
                'a set is declared by writing it as an object instead' ],
            'declared with no label' => [
                [ 'roi' => [ 'metrics' => [ 'sessions' ] ] ],
                'needs a "label" and "metrics"' ],
            'declared with no metrics' => [
                [ 'roi' => [ 'label' => 'Return' ] ],
                'needs a "label" and "metrics"' ],
            'declared as a scalar' => [
                [ 'roi' => 'sessions' ],
                'must be an object with a "label" and "metrics"' ],

            /*
             * Naming metrics suppresses sets entirely, so saying both means one
             * of them does nothing and the file does not say which.
             */
            'alongside metrics' => [
                [ 'site_usage' ], 'cannot both be declared',
                [ 'metrics' => [ 'sessions' ] ] ],
        ];
    }

    /**
     * Declaring `metrics` is how a report opts OUT of metric sets.
     *
     * The switch is `! $view->metrics` in report_widgets.php: a definition that
     * names its own metrics renders one grid of them, and one that does not
     * takes whatever sets the site has -- Site Usage, e-commerce when the site
     * setting is on.
     *
     * This is what `campaigns` was converted onto. Its controller appended
     * `transactions,transactionRevenue` to a single grid when
     * enableEcommerceReporting was set, which is the same conditional
     * MetricSets::forSite() already computes centrally, on the same setting,
     * with six metrics instead of two. The format has no conditional and does
     * not need one.
     */
    public function testADefinitionWithoutMetricsTakesTheSiteMetricSets(): void
    {
        $this->requireDbAsAdmin();

        $sets = [
            'site_usage' => [ 'label' => 'Site Usage', 'metrics' => [ 'sessions' ],
                                   'chartMetric' => 'sessions' ],
            'ecommerce'  => [ 'label' => 'e-commerce',
                                   'metrics' => [ 'sessions', 'transactions', 'transactionRevenue' ],
                                   'chartMetric' => 'transactions' ],
        ];

        $grid = [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'campaign' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ];

        $tabbed = $this->renderedWith(
            [ 'title' => 'Campaigns', 'widgets' => [ $grid ] ], $sets );

        $this->assertStringContainsString( 'id="report-tabs"', $tabbed,
            'no declared metrics, so the site sets become tabs' );
        $this->assertStringContainsString( 'e-commerce', $tabbed,
            'including the e-commerce set, which is where its metrics now live' );

        $single = $this->renderedWith(
            [ 'title' => 'Campaigns', 'metrics' => [ 'sessions', 'pageViews', 'bounces' ],
                   'widgets' => [ $grid ] ], $sets );

        $this->assertStringNotContainsString( 'id="report-tabs"', $single,
            'declaring metrics opts out of the sets entirely' );
    }

    /**
     * A trend can be drawn without the boxes underneath it.
     *
     * On by default -- that is how a metric set makes itself visible. `traffic`
     * turns them off: it measures one metric and draws three boxes of its own
     * beside the chart, so a fourth repeating the total is noise.
     */
    public function testATrendCanSuppressItsMetricBoxes(): void
    {
        $this->requireDbAsAdmin();

        $trend = [ 'type' => 'trend', 'id' => 'trend', 'container' => 'trend-chart',
                        'chartMetric' => 'sessions',
                        'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ];

        $definition = [
            'title'   => 'Trend',
            'metrics' => [ 'sessions' ],
        ];

        $with = $this->renderedWith( $definition + [ 'widgets' => [ $trend ] ], [] );

        $this->assertContains( [ 'makeMetricBoxes', 'trend-metrics' ], $this->widgetNamed( $with, 'trend' )['queue'],
            'the boxes are drawn by default' );
        $this->assertStringContainsString( 'id="trend-metrics"', $with );

        $without = $this->renderedWith(
            $definition + [ 'widgets' => [ $trend + [ 'showMetricBoxes' => false ] ] ],
            [] );

        $this->assertNotContains( 'makeMetricBoxes', array_column( $this->widgetNamed( $without, 'trend' )['queue'], 0 ),
            'showMetricBoxes false must suppress the command' );

        $this->assertStringNotContainsString( 'id="trend-metrics"', $without,
            'and the element it would have drawn into, which is otherwise left empty' );

        // The chart itself is untouched by the switch.
        $this->assertContains( 'makeAreaChart', array_column( $this->widgetNamed( $without, 'trend' )['queue'], 0 ) );
    }

    private function reportLinksHtml( array $extra = [] ): string
    {
        return $this->renderedWith( [
            'title'   => 'Links',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'report-links', 'title' => 'Related Reports',
                       'links' => [
                           [ 'reportId' => 'keywords', 'label' => 'Keywords' ],
                       ] ] + $extra,
            ],
        ], [] );
    }

    /**
     * A title is drawn once, by whichever part of the renderer owns it.
     *
     * report-links drew its own header AND was given the shared one, so every
     * such block printed its name twice -- "Content Reports" above "Content
     * Reports". Two identical lines read as a styling accident rather than a
     * duplicated element, which is why it survived.
     */
    public function testAReportLinksTitleIsDrawnExactlyOnce(): void
    {
        $this->requireDbAsAdmin();

        $this->assertSame( 1,
            substr_count( $this->reportLinksHtml(),
                '<h2 class="owa_reportSectionTitle">Related Reports</h2>' ),
            'the title must be rendered once, not once per renderer that knows about it' );
    }

    /**
     * ...and the switch reaches it, which drawing its own header prevented.
     */
    public function testAReportLinksTitleCanBeHidden(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->reportLinksHtml( [ 'showTitle' => false ] );

        $this->assertStringNotContainsString( 'owa_reportSectionTitle">Related Reports', $html,
            'showTitle must hide a report-links title like any other' );

        // Hidden, not lost: the links it names are still rendered.
        $this->assertStringContainsString( 'Keywords</a>', $html );
    }

    /**
     * No widget draws a title the shared header has already drawn.
     *
     * Written against every type rather than the two found by hand, so a new
     * widget that renders its own header is caught when it is added rather
     * than when someone notices the doubling on a rendered page.
     */
    public function testNoWidgetTypeDrawsADuplicateTitle(): void
    {
        $this->requireDbAsAdmin();

        $widgets = [
            'trend'        => [ 'type' => 'trend', 'id' => 'trend', 'container' => 'trend-chart',
                                     'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ],
            'grid'         => [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                                     'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ],
            'pie'          => [ 'type' => 'pie', 'id' => 'pie', 'container' => 'pie-chart',
                                     'chartMetric' => 'sessions',
                                     'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ],
            'metric-boxes' => [ 'type' => 'metric-boxes', 'id' => 'boxes',
                                     'container' => 'boxes-metrics',
                                     'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ],
            'report-links' => [ 'type' => 'report-links',
                                     'links' => [ [ 'reportId' => 'keywords', 'label' => 'Keywords' ] ] ],
        ];

        foreach ( $widgets as $type => $widget ) {

            $html = $this->renderedWith( [
                'title'   => 'One Title',
                'metrics' => [ 'sessions' ],
                'widgets' => [ $widget + [ 'title' => 'A Widget Title' ] ],
            ], [] );

            $this->assertSame( 1, substr_count( $html, 'A Widget Title' ),
                "the $type widget renders its title more than once" );
        }
    }

    /**
     * The renderer is fixed, not configured: there is no `subview` key.
     *
     * A definition is meant to become something a user can author, and a key
     * naming a view could name any view in the tree. Widgets own their own
     * rendering, which is what makes fixing it safe.
     */
    public function testAReportRendersThroughTheWidgetRendererWithoutSayingSo(): void
    {
        $this->requireDbAsAdmin();

        $controller = new \OWA\Core\ConfiguredReport(
            [ 'period' => 'last_thirty_days' ] );

        $controller->setDefinition( [
            'title'   => 'No Renderer Named',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ],
            ],
        ] );

        self::drawnAsReady( $controller );

        $data = (array) $controller->doAction();

        $this->assertSame( \OWA\Core\ConfiguredReport::SUBVIEW, $data['subview'] ?? null,
            'a definition that names no renderer must still reach the widget renderer' );
    }

    /**
     * ...and a definition that tries to name either view is refused.
     *
     * `view` is the outer one -- the page chrome. ReportController::pre()
     * already sets it to base.report, and four converted reports restated it,
     * kept during the conversion so a definition could produce a
     * byte-identical result to the controller it replaced. Restating a default
     * is only a way for the two to disagree later.
     *
     * @dataProvider rendererKeyProvider
     */
    public function testADefinitionMayNotNameItsRenderer( string $key, string $value ): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title' => 'Names A Renderer',
            $key    => $value,
        ] );

        $this->assertStringContainsString( $key, $error );
    }

    public static function rendererKeyProvider(): array
    {
        return [
            'the widget renderer' => [ 'subview', 'base.reportWidgets' ],
            'the outer view'      => [ 'view', 'base.report' ],
        ];
    }

    /**
     * No definition on disk names one either.
     *
     * The refusal above covers a definition handed in at runtime; this covers
     * the 53 in the tree, so a copied-and-pasted report cannot reintroduce the
     * key and sit there refused until someone opens that report.
     */
    public function testNoShippedDefinitionNamesARenderer(): void
    {
        $named = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );

            foreach ( [ 'subview', 'view' ] as $key ) {

                if ( isset( $definition[ $key ] ) ) {

                    $named[] = basename( $file ) . " ($key)";
                }
            }
        }

        $this->assertSame( [], $named,
            'these definitions name a renderer, which the format no longer allows' );
    }

    /** Every shipped definition is one the format accepts. */
    public function testEveryShippedDefinitionIsWellFormed(): void
    {
        $bad = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $error = \OWA\Core\ConfiguredReport::getDefinitionError(
                (array) json_decode( (string) file_get_contents( $file ), true ) );

            if ( $error !== '' ) {

                $bad[ basename( $file ) ] = $error;
            }
        }

        $this->assertSame( [], $bad );
    }

    /**
     * A widget narrows; it never widens.
     *
     * Stated as a table because the question "does a widget constraint add to
     * the report's or replace it?" has to have exactly one answer, and the
     * answer is visible only in the emitted query.
     */
    public function testAWidgetConstraintAlwaysNarrows(): void
    {
        $this->requireDbAsAdmin();

        $report = [ [ 'dimension' => 'host', 'value' => 'example.com' ] ];
        $own    = [ [ 'dimension' => 'medium', 'value' => 'organic-search' ] ];

        $this->assertSame( $report,
            $this->constraintReport( [], $report )['dimensionFilters'] ?? null,
            'a widget that adds nothing keeps the report constraint' );

        $this->assertSame( $own,
            $this->constraintReport( [ 'dimensionFilters' => $own ], null )['dimensionFilters'] ?? null,
            'a widget constraint stands alone when the report has none' );

        $this->assertSame( array_merge( $report, $own ),
            $this->constraintReport( [ 'dimensionFilters' => $own ], $report )['dimensionFilters'] ?? null,
            'and is ADDED to the report constraint, never substituted for it' );
    }

    /**
     * The page tells a grid which of its constraints are its own.
     *
     * An empty widget says "No data matches these filters" only when the
     * READER filtered (OWA.dataGrid.emptyText). Top Referrers is sessions
     * whose medium is referral, and with no referrals it blamed a filter
     * nobody set.
     */
    public function testAGridIsToldWhichConstraintsAreItsOwn(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'    => 'Constrained',
            'metrics'  => [ 'sessions' ],
            'settings' => [ 'dimensionFilters' => [ [ 'dimension' => 'host', 'value' => 'example.com' ] ] ],
            'widgets'  => [
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ],
                       'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => '</script>' ] ] ],
            ],
        ], [] );

        $this->assertSame( [ 'dimensionFilters' => [ [ 'dimension' => 'medium', 'value' => '</script>' ] ] ],
            $this->widgetNamed( $html, 'dim' )['options']['grid']['ownFilters'] ?? null,
            'the widget\'s own, not the report\'s' );

        $this->assertStringContainsString( '"value":"\u003C\/script\u003E"', $html,
            'encoded, so it cannot close the element it is handed over in' );
    }

    /**
     * The other spelling is refused rather than given the opposite meaning.
     *
     * A widget's `query` is merged over the report-wide defaults with a union,
     * so `constraints` written inside it wins outright and drops the report's.
     * That is the same word, in almost the same place, doing the opposite
     * thing -- and the failure is silent and widening.
     */
    public function testConstraintsInsideAWidgetQueryAreRefused(): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title'   => 'Overrides',
            'widgets' => [
                [ 'type' => 'grid',
                       'query' => [ 'dimensions' => [ 'medium' ],
                                         'constraints' => 'medium==organic-search' ] ],
            ],
        ] );

        $this->assertStringContainsString( 'widget 0', $error );
        $this->assertStringContainsString( 'constraints', $error );
    }

    /** No shipped definition uses the refused spelling. */
    public function testNoShippedWidgetPutsConstraintsInItsQuery(): void
    {
        $found = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {

                if ( isset( $widget['query']['constraints'] ) ) {

                    $found[] = basename( $file ) . " widget $i";
                }
            }
        }

        $this->assertSame( [], $found );
    }

    /**
     * excludeColumns is data, not a fragment of script.
     *
     * It was the one value in the widget template echoed raw into the page,
     * and the seven definitions using it carried their own JavaScript quoting
     * to suit -- "'pageUrl'". That let a report definition emit arbitrary
     * script, in the file format that is meant to become user-authorable.
     */
    public function testExcludedColumnsAreEncodedNotInterpolated(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'Excluding',
            'metrics' => [ 'sessions' ],
            'widgets' => [
                [ 'type' => 'grid', 'id' => 'dim', 'container' => 'dimension-grid',
                       'query' => [ 'dimensions' => [ 'pageUrl' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ],
                       'excludeColumns' => [ "pageUrl'];alert(1);//" ] ],
            ],
        ], [] );

        $this->assertStringNotContainsString( 'alert(1);//];', $html,
            'a column name must not be able to close the array and run' );

        $this->assertStringContainsString( '"excludeColumns":["pageUrl\\u0027];alert(1);\\/\\/"]', $html,
            'it must arrive as an encoded string inside the list' );

        $this->assertSame( [ "pageUrl'];alert(1);//" ], $this->widgetNamed( $html, 'dim' )['options']['grid']['excludeColumns'] ?? null );
    }

    /** A string of excluded columns is refused: only a list is accepted. */
    public function testAStringOfExcludedColumnsIsRefused(): void
    {
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( [
            'title'   => 'Excluding',
            'widgets' => [
                [ 'type' => 'grid', 'excludeColumns' => "'pageUrl'" ],
            ],
        ] );

        $this->assertStringContainsString( 'excludeColumns', $error );
    }

    /** No shipped definition uses the interpolated form. */
    public function testNoShippedDefinitionInterpolatesExcludedColumns(): void
    {
        $bad = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                if ( isset( $widget['excludeColumns'] ) && ! is_array( $widget['excludeColumns'] ) ) {

                    $bad[] = basename( $file );
                }
            }
        }

        $this->assertSame( [], $bad );
    }

    /**
     * "View Full Report" belongs to any widget, not just a grid.
     *
     * All seven that declare one today are grids, so the block sitting inside
     * the grid branch would look correct and pass every existing test -- while
     * quietly making a `more` on a trend or a pie validate and then render
     * nothing. That is the same "configuration that reads as nothing" that got
     * gridTitle and settings.dimension deleted.
     *
     * @dataProvider widgetTypeProvider
     */
    public function testAnyWidgetCanCarryAMoreLink( array $widget ): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'More',
            'metrics' => [ 'sessions' ],
            'widgets' => [ $widget + [
                'more' => [ 'reportId' => 'pages', 'label' => 'View Full Report' ] ] ],
        ], [] );

        $this->assertStringContainsString( 'owa_moreLinks', $html,
            'this widget type dropped its "more" link' );
    }

    /**
     * A card's full-report link is at its foot, after the body its rows and
     * Show more bar are drawn into, and not on its heading's line. With no
     * label of its own it says "Full report".
     */
    public function testACardsFullReportLinkIsAtItsFoot(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'More',
            'metrics' => [ 'sessions' ],
            'widgets' => [ [ 'type' => 'grid-card', 'id' => 'c', 'container' => 'card',
                'title' => 'Top pages',
                'query' => [ 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ] ],
                'more'  => [ 'reportId' => 'pages' ] ] ],
        ], [] );

        $this->assertSame( 1, preg_match(
            '~<h2 class="owa_reportSectionTitle">Top pages</h2></div>~', $html ),
            'the card\'s heading carries the link' );

        $this->assertSame( 1, preg_match(
            '~id="card" class="owa_widgetBody".*?</script>\s*<div class="owa_moreLinks owa_cardFoot">'
            . '<a data-ui="card-full-report" href="[^"]*reportId=pages[^"]*">Full report</a></div>~s', $html ),
            'the card\'s link is not after its body' );
    }

    /** A grid that is not a card keeps its link on its heading's line. */
    public function testAGridsFullReportLinkStaysOnItsHeading(): void
    {
        $this->requireDbAsAdmin();

        $html = $this->renderedWith( [
            'title'   => 'More',
            'metrics' => [ 'sessions' ],
            'widgets' => [ [ 'type' => 'grid', 'id' => 'g', 'container' => 'dimension-grid',
                'title' => 'Mediums',
                'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ],
                'more'  => [ 'reportId' => 'pages', 'label' => 'View Full Report' ] ] ],
        ], [] );

        $this->assertStringContainsString( '<h2 class="owa_reportSectionTitle">Mediums</h2><span class="owa_moreLinks">', $html );
        $this->assertStringNotContainsString( 'card-full-report', $html );
    }

    // ------------------------------------------------------------------
    // The two table types, across the shipped definitions
    // ------------------------------------------------------------------

    /** Every shipped definition, as file => decoded. */
    private function shippedDefinitions(): array
    {
        $definitions = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $decoded = json_decode( (string) file_get_contents( $file ), true );

            if ( is_array( $decoded ) ) {

                $definitions[ basename( $file ) ] = $decoded;
            }
        }

        $this->assertNotEmpty( $definitions, 'no shipped report definitions were found to check' );

        return $definitions;
    }

    /** [file, widget] for every widget of these types. */
    private function shippedWidgets( array $types ): array
    {
        $found = [];

        foreach ( $this->shippedDefinitions() as $file => $definition ) {

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

                if ( is_array( $widget ) && in_array( $widget['type'] ?? '', $types, true ) ) {

                    $found[] = [ $file, $widget ];
                }
            }
        }

        return $found;
    }

    /** A list of names as trimmed, non-empty names. */
    private function fieldNames( $value ): array
    {
        return array_values( array_filter( array_map( 'trim', (array) $value ) ) );
    }

    /**
     * A shipped card obeys the rule a user-built one does.
     *
     * The builder enforces it through CustomReports, which shipped definitions
     * never pass through -- so without this, a hand-written card could carry
     * three metrics and render as a cramped table with no controls, which is
     * the shape the type exists to prevent.
     */
    public function testEveryShippedCardShowsOneMetricAgainstOneDimension(): void
    {
        $wrong = [];

        foreach ( $this->shippedWidgets( [ 'grid-card' ] ) as $entry ) {

            list( $file, $widget ) = $entry;

            $query = (array) ( $widget['query'] ?? [] );

            $metrics    = $this->fieldNames( $query['metrics'] ?? '' );
            $dimensions = $this->fieldNames( $query['dimensions'] ?? '' );

            if ( count( $metrics ) !== 1 || count( $dimensions ) !== 1 ) {

                $wrong[] = sprintf( '%s:%s has %d metric(s) and %d dimension(s)',
                    $file, $widget['id'] ?? '?', count( $metrics ), count( $dimensions ) );
            }
        }

        $this->assertSame( [], $wrong,
            "A grid-card shows one metric against one dimension and draws no controls.
"
          . "These ship as cards but ask for something else:
  "
          . implode( "
  ", $wrong ) );
    }

    /**
     * A narrow grid that COULD be a card is one.
     *
     * The ratchet, not just a tidy-up. A grid draws a dimension picker and a
     * filter above it, and every control there costs width -- at half the row
     * the bar stopped fitting and the widget grew a horizontal scrollbar. So a
     * grid narrower than full width is only defensible when it needs the
     * columns a card cannot give it.
     *
     * Widgets with NO metrics of their own are excluded on purpose: they
     * inherit the report's metric set, which is several metrics, so they are
     * not single-field widgets. traffic.json's three are the case.
     */
    public function testNoNarrowGridIsLeftThatCouldBeACard(): void
    {
        $convertible = [];

        foreach ( $this->shippedWidgets( [ 'grid' ] ) as $entry ) {

            list( $file, $widget ) = $entry;

            $span = \OWA\Core\ReportGrid::colspan( $widget );

            if ( $span >= \OWA\Core\ReportGrid::COLUMNS ) {

                continue;   // full width: it has room for its controls
            }

            $query = (array) ( $widget['query'] ?? [] );

            if ( count( $this->fieldNames( $query['metrics'] ?? '' ) ) === 1
              && count( $this->fieldNames( $query['dimensions'] ?? '' ) ) === 1 ) {

                $convertible[] = sprintf( '%s:%s (colspan %d)',
                    $file, $widget['id'] ?? '?', $span );
            }
        }

        $this->assertSame( [], $convertible,
            "These ship as narrow grids but ask for one metric against one dimension,
"
          . "so they should be grid-cards -- a narrow grid draws a control bar it has
"
          . "no room for:
  " . implode( "
  ", $convertible ) );
    }

    /**
     * ...and the four that were converted really are cards now, named.
     *
     * Named rather than counted, because a count would stay green if one were
     * converted and another quietly turned back.
     */
    public function testTheConvertedWidgetsAreCards(): void
    {
        /*
         * One: action-tracking's dimensions are params paths, which only a
         * registered custom dimension can reach, v2 carries no line items for
         * ecommerce's productName, and Content's overview has no Page Types widget.
         */
        $expected = [
            'visitors.json' => 'browserTypes',
        ];

        $cards = [];

        foreach ( $this->shippedWidgets( [ 'grid-card' ] ) as $entry ) {

            list( $file, $widget ) = $entry;

            $cards[ $file ][] = $widget['id'] ?? '?';
        }

        foreach ( $expected as $file => $id ) {

            $this->assertContains( $id, $cards[ $file ] ?? [],
                "$file:$id should be a grid-card" );
        }
    }

    /**
     * A card is a NARROW table, wherever it ships.
     *
     * What holds regardless is the type's own meaning. A card shows one metric
     * against one dimension and draws no controls; at full width it would be a
     * table with its controls missing, which is the thing `grid` is for.
     */
    public function testEveryShippedCardIsNarrowerThanTheRow(): void
    {
        $wide = [];

        foreach ( $this->shippedWidgets( [ 'grid-card' ] ) as $entry ) {

            list( $file, $widget ) = $entry;

            $span = \OWA\Core\ReportGrid::colspan( $widget );

            if ( $span > \OWA\Core\ReportGrid::COLUMNS / 2 ) {

                $wide[] = sprintf( '%s:%s (colspan %d)', $file, $widget['id'] ?? '?', $span );
            }
        }

        $this->assertSame( [], $wide,
            "A grid-card draws no controls, so at more than half a row it is a table with\n"
          . "its controls missing -- which is what `grid` is for:\n  " . implode( "\n  ", $wide ) );
    }

    public static function widgetTypeProvider(): array
    {
        return [
            'trend' => [ [ 'type' => 'trend', 'id' => 't', 'container' => 'trend-chart',
                'chartMetric' => 'sessions',
                'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ] ],
            'grid' => [ [ 'type' => 'grid', 'id' => 'g', 'container' => 'dimension-grid',
                'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ] ],
            'pie' => [ [ 'type' => 'pie', 'id' => 'p', 'container' => 'pie',
                'chartMetric' => 'sessions',
                'query' => [ 'dimensions' => [ 'medium' ], 'sort' => [ [ 'name' => 'sessions', 'descending' => true ] ] ] ] ],
            'metric-boxes' => [ [ 'type' => 'metric-boxes', 'id' => 'm', 'container' => 'mb',
                'title' => 'Boxes',
                'query' => [ 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ] ] ] ],
            'report-links' => [ [ 'type' => 'report-links', 'title' => 'R',
                'links' => [ [ 'reportId' => 'pages', 'label' => 'Pages' ] ] ] ],
        ];
    }
}
