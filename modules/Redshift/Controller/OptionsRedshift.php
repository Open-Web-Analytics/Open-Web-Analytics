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
                'posted',
            ] ] );

        return $this->data;
    }
}
