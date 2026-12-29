<?php
namespace OWA\Module\Base\Controller;

use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;

/**
 * Set up OWA's S3 working area (Core\AwsWorkingArea): create the bucket if
 * the AWS page names none, set it there, and write the lifecycle rule that
 * deletes each module's working files after the days the module declares.
 *
 *   cli.php cmd=aws-setup-storage [region=<region>] [bucket=<name>] [--dry-run]
 */
class AwsSetupStorageCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): the AWS page's Set up queues it. */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Sets up the S3 working area: creates the bucket if the AWS page names none, sets it there, and adds a lifecycle rule for each module\'s folder that deletes its files after the days the module keeps them. Other lifecycle rules on the bucket are kept.',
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

        $bucket = $bucket !== '' ? $bucket : ( Aws::s3Bucket() ?: AwsWorkingArea::newBucketName() );

        if ( $this->param( 'dry-run' ) ) {

            $this->write( array_merge( $this->plan( $bucket, $region ), [
                '', 'Nothing was changed (--dry-run). While it runs, the AWS credentials need this policy, which grants nothing in IAM:',
                AwsWorkingArea::setupPolicy( $bucket ) ] ) );

            return null;
        }

        $result = AwsWorkingArea::setUp( $region, $bucket );

        if ( ! $result['ok'] ) {

            $this->write( [ 'While it runs, the AWS credentials need this policy, which grants nothing in IAM:', AwsWorkingArea::setupPolicy( $bucket ) ] );

            // Final: a refusal is the same on the next attempt until someone changes the bucket or the policy.
            return $this->fail( 'S3 working area: ' . $result['error'], true );
        }

        $this->write( [
            sprintf( '%s s3://%s/%s, set on the AWS page. Lifecycle rules: %s.', $result['created'] ? 'Created' : 'Using',
                $result['bucket'], Aws::s3Prefix(), $result['rules'] ? implode( ', ', $result['rules'] ) : 'none (no module keeps files in it)' ),
            '', 'OWA\'s AWS identity needs this policy to write and delete its files; the setup policy can be removed:',
            Aws::s3Policy( \OWA\Module\Base\Classes\AwsStorageCheck::ACTIONS ),
        ], 'notice' );

        return null;
    }

    /**
     * What would be done, line by line.
     *
     * @param string $bucket
     * @param string $region
     * @return list<string>
     */
    protected function plan( $bucket, $region ) {

        $lines = [ sprintf( 'Bucket %s%s, set on the AWS page. If it does not exist it is created, private, in %s.', $bucket,
            $bucket === Aws::s3Bucket() ? ' (the AWS page\'s)' : '', $region !== '' ? $region : ( Aws::defaultRegion() ?: '<the AWS page\'s region>' ) ) ];

        foreach ( Aws::s3Folders() as $module => $folder ) {

            // A module's own bucket, else the one being set up.
            $own = Aws::s3Bucket( (string) $module ) !== Aws::s3Bucket() ? Aws::s3Bucket( (string) $module ) : $bucket;

            if ( $own === $bucket ) {

                $lines[] = sprintf( '  Rule %s: files under %s are deleted after %d %s.', AwsWorkingArea::ruleId( (string) $module ),
                    Aws::s3Key( (string) $module, '' ), $folder['expire_days'], \OWA\Core\Lib::plural( (int) $folder['expire_days'], 'day', 'days' ) );
            }
        }

        $lines[] = 'Lifecycle rules not named owa: are kept as they are.';

        return $lines;
    }
}
