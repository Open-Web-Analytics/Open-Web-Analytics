<?php
namespace OWA\Module\Base\Controller;

/**
 * Put the registered columns on the cubes that are missing them.
 *
 *   cmd=custom-dimension-apply                 every cube with something pending
 *   cmd=custom-dimension-apply property=<id>   just that one
 *
 * WHY THIS IS A COMMAND AND NOT PART OF REGISTERING. Adding the column is a
 * full table rebuild, seconds on an empty cube and longer on a real one, which
 * can outlast a web request's time limit -- and a request killed at that limit does
 * NOT stop the ALTER: the client dies, MySQL finishes anyway. A
 * screen that did this inline would show a timeout, add the column regardless,
 * and invite a retry that pays a second rebuild before failing on a duplicate
 * column. So registering writes a row and this puts the column on.
 *
 * REGISTERED AS `apply-custom-dimensions`, every fifteen minutes and spread.
 * It costs one indexed read per cube when there is nothing to do, which is
 * almost always -- and what it buys is that a dimension registered from a
 * screen appears in minutes rather than at the next daily build. The build
 * reconciles too, so nothing depends on this job existing; it only makes the
 * wait short.
 *
 * It takes the CUBE'S OWN LOCK, the one a build takes, because that is the
 * thing an ALTER contends for: a build derives its staging table from the live
 * cube's DDL and then swaps, and an ALTER landing between the two makes
 * EXCHANGE PARTITION refuse the pair.
 */
class CustomDimensionApplyCli extends CustomDimensionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Adds the columns of newly registered custom dimensions to the reporting cubes. Runs on the scheduler as apply-custom-dimensions.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'description' => 'Bring only this Property\'s cube into line with its registrations, dropping the columns of removed dimensions as well as adding new ones. Without it, only cubes with a registration pending or failed are changed, so a cube whose only change is a removal waits for its next reporting update.',
                ],
            ],
        ];
    }

    /**
     * How long the lock outlives proof of life.
     *
     * One ALTER, not a run of them: the loop takes and releases per cube. Sized
     * well past the slowest rebuild rather than tightly, because the
     * cost of a lease that is too short is two ALTERs on one table at once.
     */
    const APPLY_LEASE = 900;

    /**
     * The scheduler's lease on the job, renewed after each cube
     * (heartbeat()): one cube's ALTER, as APPLY_LEASE. The job runs every
     * fifteen minutes, so a run that died is taken over by the next tick
     * after that, not after the six-hour default.
     */
    const JOB_LEASE = self::APPLY_LEASE;

    public function action() {

        $only  = (string) $this->param( 'property' );
        $cubes = $this->cubesToApply( $only );

        if ( $only !== '' && ! $cubes ) {

            return $this->refuse( sprintf(
                'Property %s has no cube, so it has no columns to change.', $only ) );
        }

        $changed = 0;
        $failed  = 0;
        $busy    = 0;

        foreach ( $cubes as $property_id => $table ) {

            $outcome = $this->applyTo( $property_id, $table );

            $changed += $outcome['changed'];
            $failed  += $outcome['failed'];
            $busy    += $outcome['busy'];

            $this->heartbeat();
        }

        if ( $busy ) {

            // A busy cube's build reconciles before it builds, so it is not a failure.
            $this->write( sprintf( \OWA\Core\CoreAPI::tn(
                '%1$d cube busy: its next reporting update will apply the columns. %2$d changed.',
                '%1$d cubes busy: their next reporting updates will apply the columns. %2$d changed.', $busy ), $busy, $changed ), 'info' );

        } elseif ( ! $changed && ! $failed ) {

            $this->write( $cubes
                ? sprintf( 'Every cube already matches its registry (%d checked).', count( $cubes ) )
                : 'Nothing is waiting for a column.', 'info' );

            return null;

        } else {

            $this->write( sprintf( '%d cube%s altered.', $changed, $changed === 1 ? '' : 's' ), 'notice' );
        }

        if ( $failed ) {

            return $this->fail( sprintf(
                '%d cube%s could not be brought up to date. Those dimensions stay '
              . 'unfilled; nothing else is affected.', $failed, $failed === 1 ? '' : 's' ) );
        }
    }

    /**
     * The cubes to reconcile, property id => table: the named Property's, or
     * every cube with a registration pending or failed.
     *
     * @param string $only a Property id, or ''
     * @return array<string, string>
     */
    protected function cubesToApply( $only ) {

        $existing = \OWA\Module\Base\Classes\Cube\Cubes::kept();

        if ( $only !== '' ) {

            return isset( $existing[ $only ] ) ? [ $only => $existing[ $only ] ] : [];
        }

        /*
         * Only the Properties with something pending, found in one indexed
         * read whatever the installation's size. Reconciling every cube on
         * every run would be a hundred and fifty pairs of queries every
         * fifteen minutes to discover there is nothing to do.
         *
         * A named Property is reconciled fully instead -- including drops,
         * which leave no pending row to find -- because naming one is
         * someone asking for it to be brought into line now.
         */
        $cubes = [];

        foreach ( \OWA\Module\Base\Classes\Cube\Dimensions::propertiesWithPendingWork()
                  as $property_id ) {

            if ( isset( $existing[ $property_id ] ) ) {

                $cubes[ $property_id ] = $existing[ $property_id ];
            }
        }

        return $cubes;
    }

    /**
     * @param string $property_id
     * @param string $table
     * @return array{changed: int, failed: int, busy: int} busy: the cube's lock is held, by its build
     */
    protected function applyTo( $property_id, $table ) {

        $lock = new \OWA\Module\Base\Classes\JobLease( 'cube-build:' . $table );

        if ( ! $lock->acquire( self::APPLY_LEASE ) ) {

            /*
             * A build has it. That build reconciles before it builds, so the
             * work happens anyway -- skipping is not deferring it, it is
             * noticing somebody else is already doing it.
             */
            $this->write( sprintf(
                '%s is busy; its next reporting update will apply these.', $table ), 'info' );

            return [ 'changed' => 0, 'failed' => 0, 'busy' => 1 ];
        }

        try {

            $result = \OWA\Module\Base\Classes\Cube\Dimensions::reconcile( $property_id );

        } finally {

            $lock->release();
        }

        foreach ( $result['skipped'] as $column => $why ) {

            \OWA\Core\CoreAPI::error( sprintf(
                '%s: %s could not be added. %s', $table, $column, $why ) );
        }

        if ( $result['added'] || $result['dropped'] ) {

            $this->write( sprintf( '%s: %s%s%s.',
                $table,
                $result['added'] ? 'added ' . implode( ', ', $result['added'] ) : '',
                $result['added'] && $result['dropped'] ? '; ' : '',
                $result['dropped'] ? 'dropped ' . implode( ', ', $result['dropped'] ) : '' ), 'notice' );
        }

        return [
            'changed' => $result['changed'] ? 1 : 0,
            'failed'  => ( ! $result['ok'] || $result['skipped'] ) ? 1 : 0,
            'busy'    => 0,
        ];
    }
}
