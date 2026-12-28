<?php
namespace OWA\Module\Redshift;

/**
 * Amazon Redshift as a reporting store: a Property's cube kept in Redshift and
 * read from there, through the Data API.
 *
 * Shipped inactive. While active it has:
 *
 *   - its page, Redshift, with the connection, the two logins, the COPY role,
 *     the Properties kept in Redshift, the IAM policies and Check access
 *     (cmd=redshift-check);
 *   - a listener for Base's cube_stores filter (Classes\Redshift::cubeStores()),
 *     which adds Redshift to the stores a Property's cube can be kept in.
 *
 * The build stays in the installation's database: each day is built there
 * and shipped to Redshift (Classes\RedshiftStore::replace()).
 */
class Module extends \OWA\Core\Module {

    const NAME = 'redshift';

    /*
     * Declared, not set in the constructor, so cmd=version-info reads it
     * without constructing the module (Core\VersionInfo).
     */
    public $required_schema_version = 1;

    public function __construct() {

        $this->display_name = 'Amazon Redshift Reporting Store';
        $this->group = 'reporting';
        $this->author = 'Peter Adams';
        $this->version = '1.0';
        $this->description = 'Keeps a Property\'s reports in Amazon Redshift and reads them from there.';
        $this->config_required = false;

        parent::__construct();
    }

    public function registerActions() {

        $this->registerActionsFromConfig();
    }

    public function registerCliCommands() {

        $this->registerCliCommandsFromConfig();
    }

    /** In the Instance section, beside AWS SQS, while the module is active. */
    public function registerAdminPanels() {

        $this->registerSettingsPage( [
            'do'        => 'redshift.optionsRedshift',
            'title'     => \OWA\Core\CoreAPI::t( 'Amazon Redshift' ),
            'section'   => 'Instance',
            'order'     => 21,
            'fieldsets' => [ 'redshift.connection', 'redshift.logins', 'redshift.loading', 'redshift.properties' ],
        ] );

        $this->registerSettingsFieldSet( [
            'id'       => 'redshift.connection',
            'legend'   => \OWA\Core\CoreAPI::t( 'Connection' ),
            'settings' => [ 'workgroup', 'cluster', 'database', 'region' ],
        ] );

        $this->registerSettingsFieldSet( [
            'id'       => 'redshift.logins',
            'legend'   => \OWA\Core\CoreAPI::t( 'Logins' ),
            'settings' => [ 'read_secret_arn', 'read_db_user', 'load_secret_arn', 'load_db_user' ],
        ] );

        $this->registerSettingsFieldSet( [
            'id'       => 'redshift.loading',
            'legend'   => \OWA\Core\CoreAPI::t( 'Loading' ),
            'settings' => [ 'copy_role_arn' ],
        ] );

        $this->registerSettingsFieldSet( [
            'id'       => 'redshift.properties',
            'legend'   => \OWA\Core\CoreAPI::t( 'Properties' ),
            'settings' => [ 'cube_active' ],
        ] );
    }

    /** A static callback, so a second registration of it is ignored. */
    public function registerFilters() {

        $this->registerFilter( 'cube_stores', Classes\Redshift::class . '::cubeStores' );
    }

    /**
     * Refused while Redshift is a default store, the install's or a
     * Property's own: without the module nothing reads reports there, and a
     * Property kept only in Redshift would have none.
     *
     * @return string
     */
    public function deactivationRefusal() {

        $out = [];

        if ( (string) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' ) === self::NAME ) {

            $out[] = \OWA\Core\CoreAPI::t( 'Read every Property\'s reports from Redshift is On. Turn it Off on the Amazon Redshift page first.' );
        }

        $names = [];

        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::propertyIds() as $id ) {

            if ( (string) \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, 'base', 'cube_default_store' ) === self::NAME ) {

                $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
                $property->load( $id );
                $name     = (string) $property->get( 'name' );
                $names[]  = $name !== '' ? sprintf( '%s (%s)', $name, $id ) : $id;
            }
        }

        if ( $names ) {

            $out[] = sprintf( count( $names ) === 1
                ? \OWA\Core\CoreAPI::t( 'Amazon Redshift is the default store of Property %s. Make another store its default, on its Details screen, first.' )
                : \OWA\Core\CoreAPI::t( 'Amazon Redshift is the default store of these Properties: %s. Make another store the default of each, on its Details screen, first.' ),
                implode( ', ', $names ) );
        }

        return implode( ' ', $out );
    }
}
