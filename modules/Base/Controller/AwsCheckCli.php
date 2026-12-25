<?php
namespace OWA\Module\Base\Controller;

/**
 * Check OWA's S3 working area: write a small file under the prefix and
 * delete it (Classes\AwsStorageCheck), and save the outcome for the AWS page.
 *
 *   cli.php cmd=aws-check
 */
class AwsCheckCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): the AWS page's Check access queues it. */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Checks that OWA can write and delete files in its S3 working area (the bucket and prefix on the AWS page), and shows the outcome there.',
            'arguments'   => [],
        ];
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $result = \OWA\Module\Base\Classes\AwsStorageCheck::run();

        if ( ! $result['ok'] ) {

            // Final: a refusal is the same on the next attempt until someone changes the bucket or the policy.
            return $this->fail( 'S3 access check: ' . $result['error'], true );
        }

        $this->write( sprintf( 'S3 access check: files can be written and deleted in s3://%s/%s.',
            $result['bucket'], $result['prefix'] ), 'notice' );
    }
}
