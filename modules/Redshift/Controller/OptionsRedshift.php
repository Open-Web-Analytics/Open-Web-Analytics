<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Redshift\Classes\Redshift;

/**
 * The Redshift page: the connection, the logins and the install's choice
 * of store; the policy they need, and the last access check
 * (Classes\RedshiftCheck). Nothing here reaches Redshift: a page load must
 * not wake a Serverless workgroup.
 */
class OptionsRedshift extends \OWA\Core\AdminController {

    public function __construct( $params ) {

        parent::__construct( $params );
        $this->setRequiredCapability( 'edit_settings' );
    }

    public function action() {

        $owa_site_id = $this->resolveCurrentSiteId( $this->getParam( 'siteId' ) );
        $this->settingsChrome( [ 'siteId' => $owa_site_id ], '', \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( $owa_site_id ) );
        $this->setSubview( 'redshift.optionsRedshift', [
            'template' => 'options_redshift.php',
            'vars'     => [
                'settings_fieldsets' => \OWA\Module\Base\Classes\SettingsForm::pageFieldSets( 'redshift.optionsRedshift' ),
                'redshift_type'      => $this->type(),
                'problem'            => Redshift::problem(),
                'credential_source'  => \OWA\Core\Aws::credentialSource(),
                'data_api_policy'    => Redshift::dataApiPolicy(),
                'check'              => \OWA\Core\CoreAPI::getSetting( Redshift::MODULE, 'check' ) ?: null,
                'check_labels'       => \OWA\Module\Redshift\Classes\RedshiftCheck::labels(),
                'properties'         => $this->withPosted( self::properties() ),
                'every_property'     => (bool) \OWA\Core\CoreAPI::getSetting( Redshift::MODULE, 'cube_active' ),
                'default_all'        => \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' ) === 'redshift',
                'posted',
            ] ] );

        return $this->data;
    }

    /**
     * Serverless or a provisioned cluster: as a refused post chose, else
     * a cluster when one is set.
     *
     * @return string serverless|cluster
     */
    protected function type() {

        $posted = (string) $this->getParam( 'redshiftType' );

        if ( in_array( $posted, OptionsRedshiftUpdate::TYPES, true ) ) {

            return $posted;
        }

        return Redshift::setting( 'cluster' ) !== '' ? 'cluster' : 'serverless';
    }

    /**
     * Every Property, with whether it has a Redshift reporting store.
     *
     * @return list<array{id: string, name: string, domain: string, active: bool}>
     */
    public static function properties() {

        $rows = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf( 'SELECT id, name, domain FROM %s ORDER BY name, id',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ) );
        $out  = [];

        foreach ( $rows as $row ) {

            $id = (string) $row['id'];

            $out[] = [
                'id'     => $id,
                'name'   => (string) ( $row['name'] ?? '' ),
                'domain' => (string) ( $row['domain'] ?? '' ),
                'active' => Redshift::activeFor( $id ),
            ];
        }

        return $out;
    }

    /**
     * Each row with what a refused save posted for it, so the page is drawn
     * again as it was sent (SettingsForm::scopedCell()); null otherwise.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    protected function withPosted( array $rows ) {

        $refused = is_array( $this->get( 'posted' ) );

        foreach ( $rows as $i => $row ) {

            $prefix = OptionsRedshiftUpdate::rowPrefix( (string) $row['id'] );

            $rows[ $i ]['posted'] = $refused ? [
                'config'   => (array) $this->getParam( $prefix . 'config' ),
                'override' => (array) $this->getParam( $prefix . 'override' ),
            ] : null;
        }

        return $rows;
    }
}
