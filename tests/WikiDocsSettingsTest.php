<?php

require_once __DIR__ . '/bootstrap_owa.php';

use PHPUnit\Framework\TestCase;
use OWA\Core\Module;

/**
 * The generated settings sections cover the whole registry: every declared
 * setting gets a row under its module, a setting that cannot be stored says so,
 * and a fieldset group lists the fieldsets of modules that are not active.
 *
 * Runs the generator as a separate process, the way the publish workflow does,
 * so a section that only works inside the test bootstrap fails here.
 */
final class WikiDocsSettingsTest extends TestCase
{
    private static function run_section( string $section, &$status = null ): string
    {
        $cmd = escapeshellarg( PHP_BINARY ) . ' -d display_startup_errors=0 '
             . escapeshellarg( \OWA\Core\Env::root() . '/tests/tools/wiki/generate.php' ) . ' '
             . escapeshellarg( $section ) . ' 2>&1';

        exec( $cmd, $lines, $status );

        return implode( "\n", $lines );
    }

    private static function generate( string $section ): string
    {
        $out = self::run_section( $section, $status );

        self::assertSame( 0, $status, "generate.php $section failed:\n$out" );

        return $out;
    }

    /** @return array<string,string> module => that module's part of the full output */
    private static function byModule( string $out ): array
    {
        $parts = [];

        foreach ( preg_split( '/^### /m', $out ) as $chunk ) {

            if ( preg_match( '/^`([A-Za-z_]+)`/', $chunk, $m ) ) {
                $parts[ $m[1] ] = $chunk;
            }
        }

        return $parts;
    }

    private static function rowFor( string $table, string $key ): ?string
    {
        foreach ( explode( "\n", $table ) as $line ) {

            if ( strpos( $line, '| `' . $key . '` |' ) === 0 ) {
                return $line;
            }
        }

        return null;
    }

    public function testEveryDeclaredSettingHasARowMarkedWithWhereItIsStored(): void
    {
        $parts      = self::byModule( self::generate( 'settings' ) );
        $mechanical = Module::mechanicalSettings();
        $checked    = 0;

        foreach ( Module::settingsRegistry()['fields'] as $id => $args ) {

            list( $module, $key ) = explode( '|', $id, 2 );

            if ( isset( $mechanical[ $key ] ) || ! empty( $args['internal'] ) ) {
                continue;
            }

            $this->assertArrayHasKey( $module, $parts, "no table for module $module" );

            $row = self::rowFor( $parts[ $module ], $key );

            $this->assertNotNull( $row, "$id has no row" );

            $stored = ! empty( $args['storable'] ) || ! empty( $args['autoload'] );

            $this->assertStringContainsString( $stored ? '| database |' : '| config only |', $row,
                "$id is " . ( $stored ? 'storable' : 'config-file-only' ) . ' but its row says otherwise' );

            $checked++;
        }

        // A registry that came back empty would pass the loop vacuously.
        $this->assertGreaterThan( 90, $checked );
    }

    /**
     * Every setting an operator can configure has a description. There is no
     * exemption: a declared setting that nothing reads has nothing true to say
     * about it, and is retired by an update rather than kept (Update092 retired
     * db_force_new_connections and modules, which an exemption list here had
     * carried for six weeks).
     */
    public function testEveryListedSettingHasADescription(): void
    {
        $mechanical = Module::mechanicalSettings();
        $fields     = Module::settingsRegistry()['fields'];
        $checked    = 0;

        foreach ( $fields as $id => $args ) {

            list( , $key ) = explode( '|', $id, 2 );

            if ( isset( $mechanical[ $key ] ) || ! empty( $args['internal'] ) ) {
                continue;
            }

            $this->assertNotSame( '', trim( (string) ( $args['description'] ?? '' ) ),
                "$id has no description. Describe it, or retire it with an update if nothing reads it" );
            $checked++;
        }

        $this->assertGreaterThan( 90, $checked );
    }

    /** A placeholder such as <version> is a description's text, not a tag to strip; escaped, so the wiki shows it. */
    public function testAPlaceholderInADescriptionIsKept(): void
    {
        $this->assertStringContainsString( '&lt;this>/&lt;version>/owa_&lt;version>_packaged.tar', self::generate( 'settings' ) );
    }

    public function testInternalSettingsAreLeftOut(): void
    {
        $out = self::generate( 'settings' );

        foreach ( [ 'install_complete', 'tracker_build', 'v1_tables_dropped', 'main_url', 'provisioned' ] as $key ) {
            $this->assertStringNotContainsString( '| `' . $key . '` |', $out, "$key is internal and should not be listed" );
        }

        $this->assertStringContainsString( 'are not listed', $out );
    }

    public function testConfigFileConstantsAreNamedOnTheirSetting(): void
    {
        $base = self::byModule( self::generate( 'settings' ) )['base'];

        // One from each of the two forms applyConfigConstants() pairs them in.
        foreach ( [
            'timezone'                => 'OWA_TIMEZONE',
            'db_host'                 => 'OWA_DB_HOST',
            'partition_detail_months' => 'OWA_PARTITION_DETAIL_MONTHS',
            'server_role'             => 'OWA_SERVER_ROLE',
            // The constant, not OWA_QUEUE_EVENTS, the 1.x alias read after it.
            'queue_tracking_events'   => 'OWA_QUEUE_TRACKING_EVENTS',
            // Applied by hand (Settings::HAND_APPLIED_CONSTANTS), not by a pattern in the source.
            'capabilities'            => 'OWA_ROLE_CAPABILITIES',
        ] as $key => $constant ) {

            $this->assertStringContainsString( '`' . $constant . '`', (string) self::rowFor( $base, $key ),
                "$key should name $constant" );
        }

        // An optional constant: the row names it although this boot does not define it.
        foreach ( [ 'data_dir' => 'OWA_DATA_DIR' ] as $key => $constant ) {
            $this->assertStringContainsString( '`' . $constant . '`', (string) self::rowFor( $base, $key ),
                "$key should name $constant" );
        }
    }

    public function testAGroupListsEveryModulesFieldsetsIncludingInactiveOnes(): void
    {
        $out = self::generate( 'settings-tracking_tag' );

        // Base's, and Domstream's, which a configless boot does not load.
        foreach ( [ 'tracker_page_views', 'tracker_cookie_domain', 'record', 'sample_rate' ] as $key ) {
            $this->assertNotNull( self::rowFor( $out, $key ), "$key is missing from the tracking_tag group" );
        }

        $this->assertStringContainsString( '**Page interaction recording**', $out );
        $this->assertLessThan( strpos( $out, '**Page interaction recording**' ), strpos( $out, '**Page views**' ),
            "Base's fieldsets come before a module's" );

        // Nothing outside the group.
        $this->assertNull( self::rowFor( $out, 'timezone' ) );
    }

    /** The wiki's Application Passwords page carries this group's table. */
    public function testTheRestApiGroupListsTheApplicationPasswordSettings(): void
    {
        $out = self::generate( 'settings-rest_api' );

        foreach ( [ 'app_passwords_enabled', 'app_passwords_require_https' ] as $key ) {
            $this->assertNotNull( self::rowFor( $out, $key ), "$key is missing from the rest_api group" );
        }

        $this->assertStringContainsString( '**REST API**', $out );
        $this->assertNull( self::rowFor( $out, 'timezone' ) );
    }

    public function testAModuleArgumentGivesThatModulesTable(): void
    {
        $out = self::generate( 'settings-maxmind_geoip' );

        $this->assertNotNull( self::rowFor( $out, 'db_edition' ) );
        $this->assertNull( self::rowFor( $out, 'timezone' ) );
    }

    /** A keyed options list stores the key: the row names each key, with its label after it. */
    public function testAKeyedSelectListsItsKeysWithTheirLabels(): void
    {
        $row = self::rowFor( self::generate( 'settings' ), 'auto_update_level' );

        $this->assertNotNull( $row );
        $this->assertStringContainsString( 'one of `minor` (Patch and minor releases), `major` (Patch, minor and major releases)', $row );
    }

    /** A plain options list is its values. */
    public function testAListedSelectListsItsValues(): void
    {
        $row = self::rowFor( self::generate( 'settings-maxmind_geoip' ), 'db_edition' );

        $this->assertNotNull( $row );
        $this->assertStringContainsString( 'one of `GeoLite2-City`, `GeoLite2-Country`', $row );
    }

    public function testAnUnknownArgumentIsRefused(): void
    {
        $out = self::run_section( 'settings-no_such_thing', $status );

        $this->assertNotSame( 0, $status );
        $this->assertStringContainsString( 'no module or fieldset group', $out );
    }
}
