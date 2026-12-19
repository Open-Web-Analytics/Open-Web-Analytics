<?php
namespace OWA\Module\Base\Controller;

/**
 * Ingest what the tracker-ingest intake holds.
 *
 *   cli.php cmd=drain-tracker-ingest                 until empty, or 45 seconds
 *   cli.php cmd=drain-tracker-ingest seconds=600     a longer budget, by hand
 *   cli.php cmd=drain-tracker-ingest --forward-only  a collector: forward the file fallback only
 *
 * Each run first forwards what the file fallback holds to the intake
 * (TrackerIngest::forwardFallback()). The scheduler runs it every minute, on
 * the servers whose role runs the scheduler. A collector has no database to
 * ingest into, so there it only forwards.
 *
 * A run fails when the intake could not be read or written -- a missing
 * permission, an unreachable queue -- rather than finishing with nothing done.
 */
class DrainTrackerIngestCli extends \OWA\Core\Controller\Cli {

    /** See \OWA\Core\Controller\Cli::serverRoles(). A collector runs it with --forward-only, from cron. */
    public static function serverRoles() {

        return [ \OWA\Core\ServerRole::FULL, \OWA\Core\ServerRole::COLLECTOR ];
    }

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Ingests the beacons waiting in the tracker-ingest queue, until it is empty or the time budget runs out. First forwards any beacons the queue refused and the file queue kept. Runs on the scheduler every minute.',
            'arguments'   => [
                'seconds' => [
                    'type'        => 'duration',
                    'min'         => 1,
                    'default'     => self::BUDGET,
                    'description' => 'Time budget in seconds.',
                ],
                '--forward-only' => [
                    'type'        => 'flag',
                    'was'         => [ 'forward_only' ],
                    'description' => 'Only forward the beacons the file queue kept to the tracker-ingest queue, without ingesting. For a collector, from cron.',
                ],
                '--scheduled' => [
                    'type'        => 'flag',
                    'description' => 'Set by the scheduler. A scheduled run reports only when it did something.',
                ],
            ],
        ];
    }

    /** A scheduled run's budget: inside the minute, so runs do not queue up behind each other. */
    const BUDGET = 45;

    /** See \OWA\Core\Controller\Cli::getJobLease(): twice the time budget. */
    public function getJobLease() {

        return 2 * $this->budget();
    }

    /** @return int the time budget, in seconds */
    protected function budget() {

        return (int) $this->param( 'seconds' );
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        if ( ! $this->param( 'forward-only' ) && ! \OWA\Core\ServerRole::current()->hasDatabase() ) {

            return $this->refuse( 'This server has no database to ingest into (role '
                . \OWA\Core\ServerRole::current()->name() . '). Run with --forward-only.' );
        }

        $I       = '\OWA\Module\Base\Classes\TrackerIngest';
        try {

            $deadline  = time() + $this->budget();
            $forwarded = $I::forwardFallback( $deadline );

        } catch ( \Throwable $t ) {

            return $this->fail( 'Tracker ingest: ' . $t->getMessage() );
        }

        if ( array_sum( $forwarded ) ) {

            $this->write( sprintf( 'Tracker ingest: %d forwarded from the file queue, %d still waiting there, '
                . '%d dead-lettered there.', $forwarded['forwarded'], $forwarded['waiting'], $forwarded['dead'] ), 'info' );
        }

        if ( $this->param( 'forward-only' ) ) {

            return $forwarded['waiting']
                ? $this->fail( 'Tracker ingest: the intake did not answer; beacons wait in the file queue.' )
                : null;
        }

        try {

            $counts = $I::drain( $deadline );
            $error  = $I::queueError( $I::queue() );

        } catch ( \Throwable $t ) {

            return $this->fail( 'Tracker ingest: ' . $t->getMessage() );
        }

        if ( array_sum( $counts ) || ! $this->param( 'scheduled' ) ) {

            $this->write( sprintf( 'Tracker ingest: %d ingested, %d to retry, %d dead-lettered.',
                $counts['ingested'], $counts['released'], $counts['dead'] ), 'info' );
        }

        if ( $counts['discarded'] ) {

            $this->write( sprintf( \OWA\Core\CoreAPI::tn(
                'Tracker ingest: %d server-check test message deleted.',
                'Tracker ingest: %d server-check test messages deleted.', $counts['discarded'] ), $counts['discarded'] ), 'info' );
        }

        if ( $error ) {

            return $this->fail( 'Tracker ingest: the intake failed: ' . $error );
        }
    }
}
