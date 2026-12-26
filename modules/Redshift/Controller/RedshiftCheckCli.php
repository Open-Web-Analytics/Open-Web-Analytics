<?php
namespace OWA\Module\Redshift\Controller;

/**
 * Check the Redshift connection the way a build and a report use it
 * (Classes\RedshiftCheck), and save the outcome for the Redshift page.
 *
 *   cli.php cmd=redshift-check
 */
class RedshiftCheckCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): the Redshift page's Check access queues it. */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Checks the Redshift connection: the reports login reads, the build login creates and loads a scratch table (by COPY from S3 when a bucket and COPY role are set), and the reports login reads it back. Shows the outcome on the Redshift page.',
            'arguments'   => [],
        ];
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $result = \OWA\Module\Redshift\Classes\RedshiftCheck::run();

        if ( ! $result['ok'] ) {

            // Final: the same until someone changes the settings, the policies or the database.
            return $this->fail( 'Redshift access check: ' . $result['error'], true );
        }

        $this->write( sprintf( 'Redshift access check: reports and builds can reach the database; days are loaded by %s.',
            $result['load'] === 'copy' ? 'COPY from S3' : 'INSERT' ), 'notice' );
    }
}
