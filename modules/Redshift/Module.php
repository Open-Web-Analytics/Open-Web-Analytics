<?php
namespace OWA\Module\Redshift;

/**
 * Amazon Redshift as a reporting store: a Property's cube kept in Redshift and
 * read from there, through the Data API.
 *
 * Shipped inactive. While active it has:
 *
 *   - its page, Redshift, with the connection, the two logins, the COPY role,
 *     the install's choice of store, the IAM policies and Check access
 *     (cmd=redshift-check);
 *   - "Keep reports in Redshift" on each Property's screen, which overrides
 *     the install's choice;
 *   - a listener for Base's cube_store filter (Classes\Redshift::cubeStore()),
 *     which gives a Property that chose Redshift a Classes\RedshiftStore.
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

    /**
     * The actions, and the Property screen's fieldset: registered here, as
     * Base's scoped fieldsets are, so the Property's save controller finds it
     * without building the admin nav.
     */
    public function registerActions() {

        $this->registerActionsFromConfig();

        $this->registerSettingsFieldSet( [
            'id'       => 'redshift.propertyStore',
            'group'    => 'property',
            'legend'   => \OWA\Core\CoreAPI::t( 'Report storage' ),
            'settings' => [ 'cube_store' ],
        ] );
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
            'fieldsets' => [ 'redshift.connection', 'redshift.logins', 'redshift.loading', 'redshift.reports' ],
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
            'id'       => 'redshift.reports',
            'legend'   => \OWA\Core\CoreAPI::t( 'Reports' ),
            'settings' => [ 'cube_store' ],
        ] );
    }

    /** A static callback, so a second registration of it is ignored. */
    public function registerFilters() {

        $this->registerFilter( 'cube_store', Classes\Redshift::class . '::cubeStore' );
    }
}
