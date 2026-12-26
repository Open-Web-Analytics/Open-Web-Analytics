<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Redshift\Classes\Redshift;

/**
 * The Redshift page: the connection, the logins, the COPY role and the
 * install's choice of store; the policies they need, and the last Check
 * access. Nothing here reaches Redshift: a page load must not wake a
 * Serverless workgroup.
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
                'problem'            => Redshift::problem(),
                'credential_source'  => \OWA\Core\Aws::credentialSource(),
                'data_api_policy'    => Redshift::dataApiPolicy(),
                'load'               => Redshift::loadMethod(),
                'bucket'             => \OWA\Core\Aws::s3Bucket(),
                'copy_role_policy'   => Redshift::copyRolePolicy(),
                'copy_role_trust'    => Redshift::copyRoleTrust(),
                'check'              => \OWA\Core\CoreAPI::getSetting( Redshift::MODULE, 'check' ) ?: null,
                'properties'         => self::properties(),
                'every_property'     => (bool) \OWA\Core\CoreAPI::getSetting( Redshift::MODULE, 'cube_active' ),
                'default_all'        => \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' ) === 'redshift',
                'posted',
            ] ] );

        return $this->data;
    }

    /**
     * Every Property, with whether it is kept in Redshift and where its
     * reports are read from.
     *
     * @return list<array{id: string, name: string, domain: string, active: bool, own: string, reads_from: string}>
     */
    public static function properties() {

        $types = \OWA\Module\Base\Classes\Cube\Cubes::storeTypes();
        $rows  = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf( 'SELECT id, name, domain FROM %s ORDER BY name, id',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ) );
        $out   = [];

        foreach ( $rows as $row ) {

            $id      = (string) $row['id'];
            $default = \OWA\Module\Base\Classes\Cube\Cubes::defaultStore( $id );

            $out[] = [
                'id'         => $id,
                'name'       => (string) ( $row['name'] ?? '' ),
                'domain'     => (string) ( $row['domain'] ?? '' ),
                'active'     => Redshift::activeFor( $id ),
                'own'        => self::own( $id ),
                'reads_from' => $types[ $default ]['label'] ?? $default,
            ];
        }

        return $out;
    }

    /**
     * A Property's own choice: '1', '0', or '' when it follows every Property.
     *
     * @param string $id
     * @return string
     */
    protected static function own( $id ) {

        $row = \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, Redshift::MODULE, 'cube_active' );

        return $row === null ? '' : ( $row ? '1' : '0' );
    }
}
