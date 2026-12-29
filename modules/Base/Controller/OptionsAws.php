<?php
namespace OWA\Module\Base\Controller;

/**
 * The install's AWS page: the credentials OWA uses and whose they are, the
 * default region, the active modules that use AWS, and the S3 working area
 * (the bucket, the folders modules have set up, and Check access).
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
                'credentials'        => \OWA\Core\Aws::credentialsInUse(),
                'region'             => \OWA\Core\Aws::defaultRegionSource(),
                'modules'            => \OWA\Core\Aws::modules(),
                'bucket'             => \OWA\Core\Aws::s3Bucket(),
                'folder'             => \OWA\Core\Aws::S3_FOLDER,
                'policy'             => \OWA\Core\Aws::s3Policy( \OWA\Module\Base\Classes\AwsStorageCheck::ACTIONS ),
                'check'              => \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_check' ) ?: null,
                'folders'            => self::folders(),
                'posted',
            ] ] );

        return $this->data;
    }

    /**
     * The folders their module has set up (AwsWorkingArea::setUpFolders()):
     * where each is, how long its files are kept, and when it was set up. A
     * folder a module declares but has not set up is not listed.
     *
     * @return list<array{module: string, path: string, days: int, description: string, at: int}>
     */
    public static function folders() {

        $declared = \OWA\Core\Aws::s3Folders();
        $out      = [];

        foreach ( \OWA\Core\AwsWorkingArea::setUpFolders() as $module => $setup ) {

            $out[] = [
                'module'      => (string) $module,
                'path'        => 's3://' . $setup['bucket'] . '/' . \OWA\Core\Aws::s3Key( (string) $module, '' ),
                'days'        => (int) $declared[ $module ]['expire_days'],
                'description' => (string) $declared[ $module ]['description'],
                'at'          => (int) $setup['at'],
            ];
        }

        return $out;
    }
}
