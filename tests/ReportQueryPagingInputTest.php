<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A REST request's page size and page are whole numbers, and the page size has
 * a ceiling.
 *
 * resultsPerPage was passed through as given: no ceiling, so any reader of
 * reports could have a query fetch ten pages of any size into PHP; and text,
 * which PHP 8 refuses in arithmetic, ended the request in a TypeError.
 */
final class ReportQueryPagingInputTest extends TestCase
{
    /** @return array<string, array{mixed, int, int}> value, max, expected */
    public static function values(): array
    {
        $max = \OWA\Module\Base\Classes\ReportQueryRunner::MAX_RESULTS_PER_PAGE;

        return [
            'a number'          => [ '25', $max, 25 ],
            'past the ceiling'  => [ '1000000', $max, $max ],
            'text'              => [ 'abc', $max, 1 ],
            'zero'              => [ '0', $max, 1 ],
            'negative'          => [ '-5', $max, 1 ],
            'a fraction'        => [ '2.9', $max, 2 ],
            'a page, uncapped'  => [ '1000000', PHP_INT_MAX, 1000000 ],
        ];
    }

    /**
     * @dataProvider values
     */
    public function testAPageValueIsAWholeNumberWithinItsRange( $value, int $max, int $expected ): void
    {
        $this->assertSame( $expected, \OWA\Module\Base\Classes\ReportQueryRunner::wholeNumber( $value, $max ) );
    }

    public function testTheCeilingCoversTheWidgetsThatAskForMost(): void
    {
        $this->assertGreaterThanOrEqual( 1000, \OWA\Module\Base\Classes\ReportQueryRunner::MAX_RESULTS_PER_PAGE );
    }

    /** A card's Show more stops at the ceiling, so every page tells the grid what it is. */
    public function testEveryPageGivesTheGridTheCeiling(): void
    {
        require_once __DIR__ . '/PageConfig.php';

        $this->assertSame( \OWA\Module\Base\Classes\ReportQueryRunner::MAX_RESULTS_PER_PAGE,
            owa_test_page_config()['config']['max_results_per_page'] ?? null );

        // And where the widgets ask, with the nonce they ask with.
        $config = owa_test_page_config()['config'];
        $this->assertStringContainsString( 'do=base.reportQueryAjax', (string) ( $config['report_query_url'] ?? '' ) );
        $this->assertSame( \OWA\Core\CoreAPI::createNonce( 'base.reportQueryAjax' ), $config['report_query_nonce'] ?? null );
        $this->assertContains( 'pageViews', (array) ( $config['metric_names'] ?? [] ) );

        $this->assertStringContainsString( "OWA.getSetting( 'max_results_per_page' )",
            (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/src/reporting/owa.resultSetExplorer.js' ) );
    }
}
