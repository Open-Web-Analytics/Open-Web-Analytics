<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/** Settings whose save() records instead of writing; deletes nothing unless told to. */
class SettingsResetProbe extends \OWA\Module\Base\Classes\Settings
{
    /** @var int */
    public $saved = 0;

    /** @var array<string, array<string>> module => the keys its reset kept */
    public $kept = [];

    /** @var bool */
    public $deletes = false;

    public function save()
    {
        $this->saved++;

        return true;
    }

    protected function deleteInstallSettingsExcept( $module, array $keep )
    {
        $this->kept[ $module ] = $keep;

        return $this->deletes ? parent::deleteInstallSettingsExcept( $module, $keep ) : true;
    }
}

/**
 * Settings::reset($module) resets THAT module's stored settings.
 *
 * It replaces the module's own values and deletes its install-scope rows,
 * keeping its schema version and is_active, base's install flag, and the
 * settings the module declares internal (database state, not configuration);
 * a module that is not installed is refused.
 *
 * Runs on a copy of the live settings with save() stubbed, and a made-up module
 * injected, so it depends on no installed module. Only the made-up module's
 * rows are ever written or deleted.
 */
final class SettingsResetTest extends TestCase
{
    private function probe(): SettingsResetProbe
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'Settings need a booted install.' );
        }

        $real  = \OWA\Core\CoreAPI::configSingleton();
        $probe = ( new ReflectionClass( SettingsResetProbe::class ) )->newInstanceWithoutConstructor();

        foreach ( ( new ReflectionClass( \OWA\Module\Base\Classes\Settings::class ) )->getProperties() as $p ) {
            if ( $p->isStatic() ) {
                continue;
            }
            $value = $p->getValue( $real );
            $p->setValue( $probe, is_object( $value ) ? clone $value : $value );
        }

        $probe->saved = 0;

        /*
         * A config of its own. clone is shallow, and the entity holds its
         * values in column objects, so the probe's set() below wrote base's
         * schema_version 90 into the live settings, which the next test that
         * reads it then saw.
         */
        $probe->config = \OWA\Core\CoreAPI::entityFactory( 'base.configuration' );
        $probe->config->set( 'settings', $real->config->get( 'settings' ) );

        $module = [ 'schema_version' => 3, 'is_active' => true, 'custom_key' => 'customised' ];
        $settings = $probe->config->get( 'settings' );
        $settings['resetprobe'] = $module;
        $settings['base']['schema_version'] = 90;
        $probe->config->set( 'settings', $settings );

        $probe->db_settings['resetprobe'] = $module;
        $probe->db_settings['base'] = [ 'schema_version' => 90, 'install_complete' => true, 'some_base_key' => 'kept' ];

        return $probe;
    }

    public function testResettingAModuleReplacesOnlyItsOwnSettings(): void
    {
        $s = $this->probe();

        $this->assertTrue( $s->reset( 'resetprobe' ) );
        $this->assertSame( 1, $s->saved );

        $this->assertSame( [ 'schema_version' => 3, 'is_active' => true ], $s->db_settings['resetprobe'],
            'its configuration goes; its schema version and is_active stay' );

        $this->assertSame(
            [ 'schema_version' => 90, 'install_complete' => true, 'some_base_key' => 'kept' ],
            $s->db_settings['base'],
            'base is not touched' );
    }

    public function testAnInactiveModuleStaysInactive(): void
    {
        $s = $this->probe();
        $settings = $s->config->get( 'settings' );
        $settings['resetprobe']['is_active'] = false;
        $s->config->set( 'settings', $settings );

        $this->assertTrue( $s->reset( 'resetprobe' ) );
        $this->assertFalse( $s->db_settings['resetprobe']['is_active'] );
    }

    public function testResettingBaseKeepsItsSchemaVersionAndInstallFlag(): void
    {
        $s = $this->probe();

        $this->assertTrue( $s->reset( 'base' ) );
        $this->assertSame( [ 'schema_version' => 90, 'install_complete' => true ], $s->db_settings['base'] );
    }

    /** base.tracker_build records the tracker build; a reset of base keeps it, and its row. */
    public function testResettingBaseKeepsTheInternalStateItRecords(): void
    {
        $s = $this->probe();
        $s->db_settings['base']['tracker_build'] = [ 'hash' => 'abc123' ];
        $s->db_settings['base']['timezone'] = 'Europe/Paris';

        $this->assertTrue( $s->reset( 'base' ) );

        $this->assertSame( [ 'hash' => 'abc123' ], $s->db_settings['base']['tracker_build'] ?? null );
        $this->assertArrayNotHasKey( 'timezone', $s->db_settings['base'] );
        $this->assertContains( 'tracker_build', $s->kept['base'] );
        $this->assertNotContains( 'timezone', $s->kept['base'] );
    }

    /**
     * Against the database: a reset deletes the module's configuration rows,
     * the one boot reads and the one fetched on demand, and keeps its
     * internal-state row and schema version.
     */
    public function testResetDeletesConfigurationRowsAndKeepsInternalStateRows(): void
    {
        $s = $this->probe();
        $s->deletes = true;

        $registry = new ReflectionProperty( \OWA\Core\Module::class, 'settings_registry' );
        $real     = \OWA\Core\Module::settingsRegistry();
        $declared = $real;
        $declared['fields']['resetprobe|recorded_state'] = [ 'default' => [], 'storable' => true, 'internal' => true ];
        $declared['fields']['resetprobe|eager_colour']   = [ 'default' => 'red', 'storable' => true, 'autoload' => true ];
        $declared['fields']['resetprobe|lazy_colour']    = [ 'default' => 'red', 'storable' => true ];
        $declared['declared']['resetprobe'] = true;

        $write = new ReflectionMethod( \OWA\Module\Base\Classes\Settings::class, 'writeInstallSetting' );

        $registry->setValue( null, $declared );

        try {
            foreach ( [ 'schema_version' => 3, 'recorded_state' => [ 'built' => 'abc123' ],
                    'eager_colour' => 'blue', 'lazy_colour' => 'green' ] as $key => $value ) {
                $this->assertTrue( $write->invoke( $s, 'resetprobe', $key, $value ) );
            }

            $this->assertTrue( $s->reset( 'resetprobe' ) );

            $this->assertSame( [ 'recorded_state', 'schema_version' ], $this->storedKeys( 'resetprobe' ) );

        } finally {
            $registry->setValue( null, $real );
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( "DELETE FROM %s WHERE scope_type = 'install' AND module = 'resetprobe'",
                \OWA\Core\CoreAPI::entityFactory( 'base.setting' )->getTableName() ) );
        }
    }

    /** @return array<string> the install-scope keys stored for $module, sorted */
    private function storedKeys( string $module ): array
    {
        $rows = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf(
            "SELECT name FROM %s WHERE scope_type = 'install' AND module = ? ORDER BY name",
            \OWA\Core\CoreAPI::entityFactory( 'base.setting' )->getTableName() ), [ $module ] );

        return array_map( static function ( $row ) { return (string) $row['name']; }, $rows );
    }

    public function testAModuleThatIsNotInstalledIsRefused(): void
    {
        $s = $this->probe();

        $this->assertFalse( $s->reset( 'no_such_module_installed' ) );
        $this->assertSame( 0, $s->saved );
        $this->assertArrayNotHasKey( 'no_such_module_installed', $s->db_settings );
    }

    /**
     * Run base.optionsReset as the dispatcher does, signed in as an
     * administrator, with the probe standing in for the settings.
     *
     * @return array<string, mixed> the controller's data
     */
    private function postReset( SettingsResetProbe $probe, string $module ): array
    {

        $singleton = new ReflectionProperty( \OWA\Core\CoreAPI::class, 'config' );
        $real      = $singleton->getValue();
        $user      = \OWA\Core\CoreAPI::getCurrentUser();
        $role      = $user->getRole();
        $auth      = $user->isAuthenticated();

        $user->setRole( 'admin' );
        $user->setAuthStatus( true );
        $singleton->setValue( null, $probe );

        try {
            return (array) ( new \OWA\Module\Base\Controller\OptionsReset( [ 'do' => 'base.optionsReset',
                'nonce' => \OWA\Core\CoreAPI::createNonce( 'base.optionsReset' ), 'module' => $module ] ) )->doAction();
        } finally {
            $singleton->setValue( null, $real );
            $user->setRole( $role );
            $user->setAuthStatus( $auth );
        }
    }

    /** The screen's reset resets the module it names and says so; naming none changes nothing and says so. */
    public function testTheResetScreenResetsTheModuleItNames(): void
    {

        $s    = $this->probe();
        $data = $this->postReset( $s, 'resetprobe' );

        $this->assertSame( 2503, $data['status_code'] ?? null );
        $this->assertSame( 'base.optionsGeneral', $data['do'] ?? null );
        $this->assertSame( 1, $s->saved );
        $this->assertSame( [ 'schema_version' => 3, 'is_active' => true ], $s->db_settings['resetprobe'] );

        $s    = $this->probe();
        $data = $this->postReset( $s, '' );

        $this->assertSame( 3020, (int) ( $data['status_code'] ?? 0 ), 'not "reset"' );
        $this->assertSame( 'base.optionsGeneral', $data['do'] ?? null );
        $this->assertSame( 0, $s->saved );
        $this->assertSame( 'customised', $s->db_settings['resetprobe']['custom_key'] );
    }

    /** The Reset screen says when nothing was reset, rather than nothing at all. */
    public function testTheResetScreenReportsARefusal(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'Settings need a booted install.' );
        }

        $c = new \OWA\Module\Base\Controller\OptionsReset( [ 'module' => 'no_such_module_installed' ] );
        $c->action();

        $this->assertSame( 3020, (int) $c->data['status_code'] );
        $this->assertSame( 'base.optionsGeneral', $c->data['do'] ?? null );
        $this->assertSame( 'The settings were not reset: the module is not installed, or the save failed. The error log says which.',
            $c->getMsg( 3020 )['message'] );
    }
}
