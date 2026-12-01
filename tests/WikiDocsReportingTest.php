<?php

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\ConfiguredReport;
use OWA\Core\MetricSets;
use OWA\Module\Base\Classes\CustomReports;
use OWA\Module\Base\Classes\ResultSetManager;
use OWA\Module\Base\Classes\TimePeriod;
use PHPUnit\Framework\TestCase;

/**
 * The generated sections of the Reports and Metrics and Dimensions pages list
 * every entry of the code they are read from: the predefined periods, the
 * metric sets, the row actions, the custom report widget types, the
 * capabilities and the filter operators.
 *
 * Each section runs in its own process, as the publish workflow runs it: the
 * generator loads every shipped module, which must not leak into the tests
 * that follow. The report table's sections are JavaScript and are held to
 * their source by tests/js/WikiDocsReportTable.test.js.
 */
final class WikiDocsReportingTest extends TestCase
{
    private static array $out = [];

    private static function section( string $name ): string
    {
        if ( ! isset( self::$out[ $name ] ) ) {

            $cmd = escapeshellarg( PHP_BINARY ) . ' -d display_startup_errors=0 '
                 . escapeshellarg( \OWA\Core\Env::root() . '/tests/tools/wiki/generate.php' )
                 . ' ' . escapeshellarg( $name ) . ' 2>/dev/null';

            exec( $cmd, $lines, $status );

            self::assertSame( 0, $status, "generate.php $name failed" );

            self::$out[ $name ] = implode( "\n", $lines );
        }

        return self::$out[ $name ];
    }

    public function testEveryPredefinedPeriodIsListedWithWhatItCovers(): void
    {
        $periods = ( new TimePeriod() )->getPeriodLabels();
        $md      = self::section( 'report-periods' );

        $this->assertGreaterThan( 10, count( $periods ) );

        foreach ( $periods as $period => $p ) {

            $this->assertNotSame( '', trim( (string) ( $p['covers'] ?? '' ) ), "$period says nothing about what it covers" );
            $this->assertStringContainsString( "| {$p['label']} | `$period` | {$p['covers']} |", $md );
        }
    }

    public function testTheUserVariantListsEveryPeriodWithoutItsValue(): void
    {
        $md = self::section( 'report-periods-user' );

        $this->assertStringStartsWith( "| Predefined period | Covers |\n", $md );

        foreach ( ( new TimePeriod() )->getPeriodLabels() as $period => $p ) {

            $this->assertStringContainsString( "| {$p['label']} | {$p['covers']} |", $md );
            $this->assertStringNotContainsString( "`$period`", $md );
        }
    }

    /**
     * The date picker has no list of periods of its own: it is handed the
     * server's (ReportController::periodPickerConfig), so it cannot offer one
     * the server does not accept or the wiki does not print.
     */
    public function testThePickerOffersThePeriodsTheServerAccepts(): void
    {
        $src = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/src/reporting/owa.periodpicker.js' )
             . (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/src/reporting/owa.report.js' );

        // Words for the reader (a calendar day's spoken name says "today")
        // are text, not period keys.
        $src = preg_replace( "/OWA\\.l\\(\\s*'(?:[^'\\\\]|\\\\.)*'/", 'OWA.l(', $src );

        foreach ( array_keys( ( new TimePeriod() )->getPeriodLabels() ) as $period ) {

            $this->assertStringNotContainsString( "'$period'", $src, "the picker names $period itself instead of reading the server's list" );
        }

        $period = new TimePeriod();
        $period->set( 'today' );

        $config = \OWA\Core\ReportController::periodPickerConfig( $period, [] );

        $this->assertSame( array_keys( ( new TimePeriod() )->getPeriodLabels() ), array_column( $config['presets'], 'key' ) );
    }

    public function testEveryMetricSetIsListedWithWhenItIsShown(): void
    {
        $md = self::section( 'report-metric-sets' );

        $this->assertSame( array_keys( MetricSets::SETS ), array_keys( MetricSets::SHOWN_WHEN ),
            'every metric set says when a Property has it' );

        foreach ( MetricSets::SETS as $key => $set ) {

            $this->assertMatchesRegularExpression(
                '/^\| \*\*' . preg_quote( $set['label'], '/' ) . '\*\* \| ' . preg_quote( MetricSets::SHOWN_WHEN[ $key ], '/' ) . ' \| /m',
                $md, "metric set $key is not on the page" );

            $this->assertStringNotContainsString( '`', MetricSets::SHOWN_WHEN[ $key ], "metric set $key names a key, not what the screens show" );
        }

        $label = \OWA\Core\Module::settingsRegistry()['fields']['base|enableEcommerceReporting']['label'] ?? '';

        $this->assertNotSame( '', $label );
        $this->assertStringContainsString( '**' . $label . '**', MetricSets::SHOWN_WHEN['ecommerce'],
            'the Ecommerce tab is named by the setting\'s label' );

        $this->assertStringContainsString( 'Goal Events', $md, 'metrics are shown by label' );
    }

    public function testEveryRowActionIsListedAndDescribed(): void
    {
        $md = self::section( 'report-row-actions' );

        foreach ( ConfiguredReport::ROW_ACTIONS as $name => $action ) {

            $this->assertNotSame( '', trim( (string) ( $action['description'] ?? '' ) ), "row action $name has no description" );
            $this->assertStringContainsString( "| **{$action['label']}** (`$name`) | {$action['description']} |", $md );
        }

        // Domstream's, though Domstream is not active on a configless boot.
        $this->assertMatchesRegularExpression( '/^\| \*\*Recordings\*\* \(`recordings`\) \|.*Needs the Domstream module \|$/m', $md );
    }

    public function testEveryRowActionAShippedWidgetNamesIsListedWithThatReport(): void
    {
        $md    = self::section( 'report-row-actions' );
        $named = 0;

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $path ) {

            $d = json_decode( (string) file_get_contents( $path ), true );

            foreach ( (array) ( $d['widgets'] ?? [] ) as $widget ) {

                $first = (string) ( ( (array) ( $widget['query']['dimensions'] ?? [] ) )[0] ?? '' );

                foreach ( (array) ( $widget['rowActions'] ?? [] ) as $name ) {

                    // A card is never regrouped, so an action needing another first dimension is not offered on it.
                    $needs = ConfiguredReport::rowActions()[ $name ]['first'] ?? '';

                    if ( ( $widget['type'] ?? '' ) === 'grid-card' && $needs !== '' && $needs !== $first ) {
                        continue;
                    }

                    $named++;
                    $this->assertMatchesRegularExpression(
                        '/^\| \*\*[^*]+\*\* \(`' . preg_quote( $name, '/' ) . '`\) \|.*\*\*' . preg_quote( rtrim( $d['title'], ': ' ), '/' ) . '\*\*/m',
                        $md, basename( $path ) . " names $name, and the page does not say so" );
                }
            }
        }

        $this->assertGreaterThan( 0, $named, 'no shipped widget names a row action: the check is vacuous' );
    }

    /** The Pages card on Content Overview groups by pagePath, so it never offers the pagePathPlusQuery heatmap. */
    public function testACardIsNotListedForAnActionItsDimensionNeverOffers(): void
    {
        $md = self::section( 'report-row-actions' );

        $this->assertSame( 1, preg_match( '/^\| \*\*Heatmap\*\* \(`heatmap`\) \|.*$/m', $md, $heatmap ) );
        $this->assertStringNotContainsString( '**Content Overview**', $heatmap[0] );
        $this->assertStringContainsString( '**Pages**', $heatmap[0] );

        $this->assertSame( 1, preg_match( '/^\| \*\*Heatmap\*\* \(`pathHeatmap`\) \|.*$/m', $md, $path ) );
        $this->assertStringContainsString( '**Content Overview**: the **Pages** card', $path[0] );
    }

    public function testEveryWidgetTypeIsListedWithItsLimits(): void
    {
        $md = self::section( 'report-widgets' );

        $this->assertSame( array_keys( CustomReports::WIDGET_TYPES ), array_keys( CustomReports::WIDGET_TYPE_HINTS ),
            'every widget type has a hint' );

        foreach ( CustomReports::WIDGET_TYPES as $type => $label ) {

            $this->assertStringContainsString(
                "| **$label** | " . CustomReports::WIDGET_TYPE_HINTS[ $type ] . ' | ', $md );
            $this->assertStringNotContainsString( "`$type`", $md, "the end-user table names the $type type id" );
        }

        $this->assertStringContainsString( 'up to ' . CustomReports::MAX_WIDGETS . ' widgets', $md );

        foreach ( array_merge( CustomReports::WIDTHS, CustomReports::HEIGHTS ) as $word ) {
            $this->assertStringContainsString( "**$word**", $md );
        }
    }

    public function testEveryCapabilityIsListedWithItsRoles(): void
    {
        $md    = self::section( 'capabilities' );
        $decl  = include \OWA\Core\Env::root() . '/modules/Base/settings.php';
        $roles = $decl['settings']['capabilities']['default'];

        $this->assertNotEmpty( $roles );

        foreach ( $roles as $role => $capabilities ) {

            foreach ( $capabilities as $capability ) {

                $this->assertMatchesRegularExpression(
                    '/^\| `' . preg_quote( $capability, '/' ) . '` \| [^|]*`' . preg_quote( $role, '/' ) . '`[^|]* \|/m',
                    $md, "$role's $capability is not on the page" );
            }
        }
    }

    /** The limits the page states are the ones regexProblem() and the query time cap apply. */
    public function testTheRegexLimitsAreTheOnesTheCodeApplies(): void
    {
        $md = self::section( 'regex-limits' );

        $this->assertStringContainsString( 'Longer than ' . ResultSetManager::MAX_REGEX_LENGTH . ' characters', $md );
        $this->assertStringContainsString( 'more than ' . ResultSetManager::MAX_REGEX_BOUND, $md );
        $this->assertStringContainsString( 'more than ' . ResultSetManager::QUERY_SECONDS . ' seconds', $md );

        foreach ( [ '`[[:<:]]`', '`(?\\|`', '`\\K`', '`(?R)`', '`(?1)`', '`(?&name)`', '`(?(`', '`(*FAIL)`',
                         '`(?P`', "`(?'name'`", '`\\g`', '`\\k`', '`\\C`', '`\\N`', '`\\o`', '`&&`' ] as $named ) {
            $this->assertStringContainsString( $named, $md, "the page names $named" );
        }

        foreach ( [ '(a+)+', '(a)\\1', 'a{' . ( ResultSetManager::MAX_REGEX_BOUND + 1 ) . '}',
                         '[[:<:]]a', '(?|a)', 'a\\Kb', '(a(?R)?b)', '(a)(?1)', '(?<n>a)(?&n)', '(a)(?(1)b)',
                         '(*FAIL)', '(?P<n>a)', "(?'n'a)", '(a)\\g1', '(?<n>a)\\k<n>', '\\C', '\\N', '\\o{101}',
                         '(?U)a', '[a[b]', '[a&&b]' ] as $refused ) {
            $this->assertNotNull( ResultSetManager::regexProblem( $refused ),
                "the page names $refused as refused, and the code refuses it" );
        }
    }

    public function testEveryFilterOperatorIsListedWithItsMeaning(): void
    {
        $md = self::section( 'filter-operators' );

        $this->assertSame( array_keys( ResultSetManager::FILTER_OPERATORS ),
            ( new ResultSetManager() )->filter_operators,
            'the operators a filter part may name are the ones the page lists' );

        foreach ( ResultSetManager::FILTER_OPERATORS as $operator => $meaning ) {
            $this->assertStringContainsString( "| `$operator` | $meaning |", $md );
        }

        foreach ( \OWA\Module\Base\Classes\FilterParts::EMPTY_TESTS as $name => $form ) {
            $op = substr( $form, 0, - strlen( ResultSetManager::NOT_SET_LABEL ) );
            $this->assertMatchesRegularExpression( '/^\| `' . $name . '` \|.*`' . preg_quote( $op, '/' ) . '` with the value `\(not set\)`/m', $md );
        }
    }
}
