<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/tools/wiki/generate.php';

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Classes\AppPasswords;
use OWA\Module\Base\Classes\Cube\Dimensions;
use OWA\Module\Base\Classes\DatabaseRequirement;
use OWA\Module\Base\Classes\EnvironmentCheck;
use OWA\Module\Base\Entity\CustomDimension;

/**
 * The generated sections for the requirements, application-password and
 * custom-dimension pages list every entry of the constant or registry they are
 * read from, so a new entry cannot be left off the page.
 *
 * Needs no database: everything here reads constants and checks of the
 * server's environment.
 */
final class WikiDocsDataAdminTest extends TestCase
{
    private static function section( string $name ): string
    {
        return owa_wiki_generate( $name );
    }

    public function testEveryEnvironmentCheckIsInTheTableWithWhatPasses(): void
    {
        $md     = self::section( 'environment-checks' );
        $checks = EnvironmentCheck::all( \OWA\Core\Env::root() . '/owa-config.php' );

        $this->assertNotEmpty( $checks );

        foreach ( $checks as $check ) {

            $this->assertNotSame( '', trim( $check['requires'] ), "{$check['name']} does not say what passes" );
            $this->assertStringContainsString( '| **' . $check['name'] . '** | ' . owa_wiki_cell( $check['requires'] ) . ' |', $md,
                "{$check['name']} is not in the table" );
        }

        $this->assertStringContainsString( \OWA\Core\Requirements::PHP_MIN, $md );
    }

    /** A check's 'requires' is the same whether it passes or fails. */
    public function testWhatPassesDoesNotDependOnTheOutcome(): void
    {
        $this->assertSame( 'x', EnvironmentCheck::check( 'n', 'v', true, 'fix it', 'x' )['requires'] );
        $this->assertSame( 'x', EnvironmentCheck::check( 'n', 'v', false, 'fix it', 'x' )['requires'] );
    }

    public function testEveryRequiredExtensionIsInTheTable(): void
    {
        $md = self::section( 'php-extensions' );

        $this->assertNotEmpty( \OWA\Core\Requirements::PHP_EXTENSIONS );

        foreach ( \OWA\Core\Requirements::PHP_EXTENSIONS as $extension => $what_for ) {
            $this->assertStringContainsString( "| `$extension` | " . owa_wiki_cell( $what_for ) . ' |', $md, "$extension is not in the table" );
        }
    }

    public function testTheDatabaseFloorsAreTheEnforcedOnes(): void
    {
        $md = self::section( 'database-servers' );

        $this->assertMatchesRegularExpression( '/^\| MySQL\b.* \| ' . preg_quote( \OWA\Core\Requirements::MYSQL_MIN, '/' ) . ' \|$/m', $md );
        $this->assertMatchesRegularExpression( '/^\| MariaDB \| ' . preg_quote( preg_replace( '/\.0$/', '', \OWA\Core\Requirements::MARIADB_MIN ), '/' ) . ' \|$/m', $md );

        // The trimmed MariaDB floor is the one problemFor() holds a server to.
        $this->assertNull( DatabaseRequirement::problemFor( \OWA\Core\Requirements::MARIADB_MIN . '-MariaDB' ) );
        $this->assertNull( DatabaseRequirement::problemFor( \OWA\Core\Requirements::MYSQL_MIN ) );
    }

    public function testEveryAppPasswordAccessLevelIsInTheTable(): void
    {
        $md = self::section( 'app-password-access' );

        $this->assertCount( 2, AppPasswords::scopes(), 'a new scope needs its own Allows text in the section' );

        foreach ( AppPasswords::scopes() as $scope => $label ) {
            $this->assertMatchesRegularExpression( '/^\| \*\*' . preg_quote( $label, '/' ) . '\*\* \| .+ \|$/m', $md,
                "$scope is not in the table" );
            $this->assertStringNotContainsString( "`$scope`", $md, "the end-user table names the $scope scope value" );
        }

        $read = AppPasswords::scopes()[ AppPasswords::SCOPE_READ ];

        preg_match( '/^\| \*\*' . preg_quote( $read, '/' ) . '\*\* \| (.+) \|$/m', $md, $m );

        foreach ( AppPasswords::READ_METHODS as $method ) {
            $this->assertStringContainsString( "`$method`", $m[1] ?? '', "read only allows $method, and the table does not say so" );
        }
    }

    public function testTheCustomDimensionLimitsAreTheEnforcedOnes(): void
    {
        $md = self::section( 'custom-dimension-limits' );

        $max = \OWA\Module\Base\Handler\EventRawHandlers::MAX_CUSTOM_PROPERTIES;

        $this->assertMatchesRegularExpression( '/^\| Dimensions per Property \| ' . Dimensions::MAX_PER_PROPERTY . '\b/m', $md );
        $this->assertMatchesRegularExpression( '/^\| A `' . CustomDimension::TYPE_STRING . '` value \| Reports show up to ' . Dimensions::DIMENSION_LENGTH . ' characters/m', $md );
        $this->assertMatchesRegularExpression( '/^\| Custom values on one event \| ' . $max . ' `' . CustomDimension::SCOPE_EVENT
            . '` and ' . $max . ' `' . CustomDimension::SCOPE_USER . '` values\b/m', $md );

        // No column names or pattern on the end-user page.
        $this->assertStringNotContainsString( CustomDimension::PREFIX, $md );
        $this->assertStringNotContainsString( CustomDimension::SET_TS_SUFFIX, $md );
        $this->assertStringNotContainsString( substr( Dimensions::KEY_PATTERN, 1, -1 ), $md );

        // The length the table states is the longest name the pattern takes.
        preg_match( '/^\| \*\*Name\*\* \| A letter, then letters, digits and underscores, up to (\d+) characters \|$/m', $md, $m );
        $longest = (int) ( $m[1] ?? 0 );

        $this->assertGreaterThan( 0, $longest );
        $this->assertMatchesRegularExpression( Dimensions::KEY_PATTERN, 'a' . str_repeat( 'b', $longest - 1 ) );
        $this->assertDoesNotMatchRegularExpression( Dimensions::KEY_PATTERN, 'a' . str_repeat( 'b', $longest ) );

        // What the Name row says in words.
        $this->assertMatchesRegularExpression( Dimensions::KEY_PATTERN, 'Plan_2' );
        $this->assertDoesNotMatchRegularExpression( Dimensions::KEY_PATTERN, '2plan' );
        $this->assertDoesNotMatchRegularExpression( Dimensions::KEY_PATTERN, '_plan' );
        $this->assertDoesNotMatchRegularExpression( Dimensions::KEY_PATTERN, 'plan-2' );
    }
}
