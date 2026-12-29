<?php
namespace OWA\Module\Base\Controller;

/**
 * The install's AWS page: the default region and the S3 working area every
 * module that uses AWS shares, where the credentials come from, and the last
 * Check access.
 */
class OptionsAws extends \OWA\Core\AdminController {

    public function __construct( $params ) {

        parent::__construct( $params );
        $this->setRequiredCapability( 'edit_settings' );
    }

    public function action() {

        $owa_site_id = $this->resolveCurrentSiteId( $this->getParam( 'siteId' ) );
        $this->settingsChrome( [ 'siteId' => $owa_site_id ], '', \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( $owa_site_id ) );
        $this->setSubview( 'base.optionsAws', [
            'template' => 'options_aws.php',
            'vars'     => [
                'settings_fieldsets' => \OWA\Module\Base\Classes\SettingsForm::pageFieldSets( 'base.optionsAws' ),
                'credential_source'  => \OWA\Core\Aws::credentialSource(),
                'bucket'             => \OWA\Core\Aws::s3Bucket(),
                'prefix'             => \OWA\Core\Aws::s3Prefix(),
                'policy'             => \OWA\Core\Aws::s3Policy( \OWA\Module\Base\Classes\AwsStorageCheck::ACTIONS ),
                'check'              => \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_check' ) ?: null,
                'folders'            => self::folders(),
                'setup'              => \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_setup' ) ?: null,
                'posted',
            ] ] );

        return $this->data;
    }

    /**
     * Each module's folder: where it is, how long its files are kept, and
     * whether the last setup wrote its rule.
     *
     * @return list<array{module: string, path: string, days: int, description: string, rule: bool}>
     */
    public static function folders() {

        $setup = \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_setup' );
        $rules = is_array( $setup ) && ! empty( $setup['ok'] ) ? (array) ( $setup['rules'] ?? [] ) : [];
        $out   = [];

        foreach ( \OWA\Core\Aws::s3Folders() as $module => $folder ) {

            $bucket = \OWA\Core\Aws::s3Bucket( (string) $module );

            $out[] = [
                'module'      => (string) $module,
                'path'        => ( $bucket !== '' ? 's3://' . $bucket . '/' : '' ) . \OWA\Core\Aws::s3Key( (string) $module, '' ),
                'days'        => (int) $folder['expire_days'],
                'description' => (string) $folder['description'],
                'rule'        => in_array( \OWA\Core\AwsWorkingArea::ruleId( (string) $module ), $rules, true )
                    && $bucket === (string) ( $setup['bucket'] ?? '' ),
            ];
        }

        return $out;
    }
}
