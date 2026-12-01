<?php

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\ResultSetManager;
use PHPUnit\Framework\TestCase;

/**
 * The report grid and the filter pills word the server's operators, and read
 * a part's empty tests from the page.
 */
final class ConstraintOperatorsJsTest extends TestCase
{
    private const EXPLORER = 'modules/Base/src/reporting/owa.resultSetExplorer.js';
    private const PILLS    = 'modules/Base/src/reporting/owa.filterpills.js';

    /** The pills read a stored part's empty tests from the page too. */
    public function testEveryPageGivesThePillsTheServersEmptyTests(): void
    {
        require_once __DIR__ . '/PageConfig.php';

        $this->assertSame( \OWA\Module\Base\Classes\ConstraintParts::EMPTY_TESTS,
            owa_test_page_config()['config']['constraint_empty_tests'] ?? null );

        $src = (string) file_get_contents( \OWA\Core\Env::root() . '/' . self::PILLS );

        $this->assertStringContainsString( "OWA.getSetting( 'constraint_empty_tests' )", $src );
    }

    /** The Jest file stands in for config_dom.php, so its empty tests are the server's. */
    public function testThePillsTestUsesTheServersEmptyTests(): void
    {
        $src = (string) file_get_contents( \OWA\Core\Env::root() . '/tests/js/FilterPills.test.js' );

        $this->assertSame( 1, preg_match( '/const SERVER_EMPTY_TESTS = (\{.*?\});/', $src, $m ) );
        $this->assertSame( \OWA\Module\Base\Classes\ConstraintParts::EMPTY_TESTS,
            json_decode( (string) preg_replace( '/(\w+):/', '"$1":', str_replace( "'", '"', $m[1] ) ), true ) );
    }

    /** A chip has words for every operator the server parses, and for no other. */
    public function testEveryOperatorHasAChipPhrase(): void
    {
        $src = (string) file_get_contents( \OWA\Core\Env::root() . '/' . self::EXPLORER );

        $this->assertSame( 1, preg_match( '/OWA\.dataGrid\.OPERATOR_PHRASES = \{(.*?)\};/s', $src, $block ) );
        preg_match_all( "/^\s*'([^']+)':/m", $block[1], $keys );

        $this->assertSame( array_keys( ResultSetManager::CONSTRAINT_OPERATORS ), $keys[1] );
    }

    /** The reporting scripts word an operator from one table of operators and one of empty tests. */
    public function testTheReportingScriptsHaveOneTableOfEach(): void
    {
        $src = '';

        foreach ( glob( \OWA\Core\Env::root() . '/modules/Base/src/reporting/*.js' ) as $file ) {

            $src .= (string) file_get_contents( $file );
        }

        $this->assertSame( 1, preg_match_all( '/EMPTY_TESTS\s*=\s*\{/', $src ), 'one table of empty tests' );
        $this->assertSame( 1, preg_match_all( '/OPERATOR_PHRASES\s*=\s*\{/', $src ), 'one table of operator words' );
        $this->assertSame( 0, preg_match_all( '/\bOPERATORS\s*=\s*\{/', $src ), 'a second table of operator words' );
    }
}
