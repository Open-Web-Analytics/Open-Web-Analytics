<?php
namespace OWA\Module\Redshift\Controller;

/**
 * Check whether Redshift is ready for builds and reports
 * (Classes\RedshiftCheck), and save the outcome for the Redshift page.
 *
 *   cli.php cmd=redshift-check
 */
class RedshiftCheckCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): the Redshift page's Check readiness queues it. */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Checks that Redshift is ready for builds and reports: the connection settings, both logins, the database, the S3 working folder, writing a file there and loading it by COPY. Prints what is needed for each step that fails, and shows the outcome on the Redshift page.',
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

            $needs = [];

            foreach ( $result['steps'] as $step ) {

                if ( $step['ok'] === false ) {

                    $needs[] = '  - ' . $step['detail'];
                }
            }

            // Final: the same until someone changes the settings, the policies or the database.
            return $this->fail( "Redshift is not ready. What is needed:\n" . implode( "\n", $needs ), true );
        }

        $this->write( 'Redshift is ready: the logins, the database and the S3 working folder are as builds and reports need them.', 'notice' );
    }
}
