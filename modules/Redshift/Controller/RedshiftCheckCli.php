<?php
namespace OWA\Module\Redshift\Controller;

/**
 * Check that the Redshift configuration and the AWS credentials reach Redshift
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
            'description' => 'Checks that the Redshift page\'s configuration and the AWS credentials reach Redshift as builds and reports do: the login, the database, and with an S3 bucket, writing a file there and loading it by COPY. Prints what is needed for each step that fails, and shows the outcome on the Redshift page. Creating Redshift is cmd=redshift-provision.',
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
            return $this->fail( "Redshift cannot be reached as builds and reports need. What is needed:\n" . implode( "\n", $needs ), true );
        }

        $this->write( 'Redshift access check passed: OWA logs in to the database and loads days into it.', 'notice' );
    }
}
