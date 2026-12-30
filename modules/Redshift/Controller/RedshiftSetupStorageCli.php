<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Module\Redshift\Classes\RedshiftStore;

/**
 * Set up Redshift's folder in the S3 working area, so days are loaded by
 * COPY: create the bucket if the AWS page names none, set it there, and add
 * the lifecycle rule that deletes files left in owa/redshift/ after a day.
 * cmd=redshift-provision does the same when it creates the warehouse; this
 * adds the folder to one that has none, or after the bucket changes.
 *
 *   cli.php cmd=redshift-setup-storage [region=<region>] [bucket=<name>] [--dry-run]
 */
class RedshiftSetupStorageCli extends \OWA\Core\Controller\Cli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Sets up Redshift\'s folder in the S3 working area, so days are loaded by COPY: creates the bucket if the AWS page names none, sets it there, and adds a lifecycle rule that deletes files left in owa/redshift/ after a day. Other lifecycle rules on the bucket are kept.',
            'arguments'   => [
                'region' => [
                    'type'        => 'string',
                    'value'       => '<region>',
                    'description' => 'The region for a new bucket. Defaults to the AWS page\'s.',
                ],
                'bucket' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'The bucket to use, created if it does not exist. Defaults to the AWS page\'s, or to a new name owa-<random> when it names none.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Say what would be created and changed, and the policy it needs; change nothing.',
                ],
            ],
        ];
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $region = (string) ( $this->param( 'region' ) ?? '' );
        $bucket = (string) ( $this->param( 'bucket' ) ?? '' );

        if ( $bucket !== '' && ( $problem = AwsWorkingArea::nameProblem( $bucket ) ) !== '' ) {

            return $this->usageError( 'bucket=' . $bucket . ': ' . $problem );
        }

        $bucket = $bucket !== '' ? $bucket : ( Aws::s3Bucket( RedshiftStore::S3_MODULE ) ?: AwsWorkingArea::newBucketName() );

        if ( $this->param( 'dry-run' ) ) {

            $this->write( [
                sprintf( 'Bucket %s%s, set on the AWS page. If it does not exist it is created, private, in %s.', $bucket,
                    $bucket === Aws::s3Bucket( RedshiftStore::S3_MODULE ) ? ' (the AWS page\'s)' : '',
                    $region !== '' ? $region : ( Aws::defaultRegion() ?: '<the AWS page\'s region>' ) ),
                sprintf( '  Rule %s: files left in %s are deleted after a day.', AwsWorkingArea::ruleId( RedshiftStore::S3_MODULE ),
                    Aws::s3Key( RedshiftStore::S3_MODULE, '' ) ),
                'Lifecycle rules not named owa: are kept as they are.',
                '', 'Nothing was changed (--dry-run). While it runs, the AWS credentials need this policy, which grants nothing in IAM:',
                AwsWorkingArea::setupPolicy( $bucket ),
            ] );

            return null;
        }

        $result = AwsWorkingArea::setUp( RedshiftStore::S3_MODULE, $region, $bucket );

        if ( ! $result['ok'] ) {

            $this->write( [ 'While it runs, the AWS credentials need this policy, which grants nothing in IAM:', AwsWorkingArea::setupPolicy( $bucket ) ] );

            // Final: a refusal is the same on the next attempt until someone changes the bucket or the policy.
            return $this->fail( 'Redshift\'s S3 folder: ' . $result['error'], true );
        }

        $this->write( [
            sprintf( '%s s3://%s/%s, set on the AWS page, with lifecycle rule %s. The next load uses COPY.', $result['created'] ? 'Created' : 'Using',
                $result['bucket'], Aws::s3Key( RedshiftStore::S3_MODULE, '' ), $result['rule'] ),
            'The policy on the Redshift page now includes the S3 permissions COPY needs: update it on OWA\'s AWS identity. The setup policy can be removed.',
        ], 'notice' );

        return null;
    }
}
