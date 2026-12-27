<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The update follow-up storage-reporting-build (Update::$follow_ups), for an update
 * after which cube rows built before it are stale: one storage-reporting-build job per
 * cube, from the first day raw holds for its Property's Profiles.
 *
 * One dedupe key per Property, so a cube is queued once even when a run
 * before this one queued it and the job has not been claimed yet (JobQueue).
 */
class RebuildAfterUpdate {

    /** The follow-up's name, for Update::$follow_ups. */
    const FOLLOW_UP = 'storage-reporting-build';

    /** The queued rebuild's dedupe key, per Property. */
    const JOB_KEY = 'cube-update:';

    /**
     * Queue a rebuild of every cube whose Property has raw rows, from its first day.
     *
     * @param  list<string> $stale what reports show until the cubes are rebuilt, each as a sentence's subject and verb
     * @return int jobs queued
     */
    public static function queue( array $stale ) {

        $stale  = implode( '; ', $stale );
        $queued = 0;

        foreach ( Cubes::existing() as $property => $table ) {

            $from = Cubes::earliestDay( $property );

            if ( $from === null ) {

                continue;
            }

            $job = \OWA\Core\CoreAPI::enqueueJob( 'storage-reporting-build',
                [ 'property' => (string) $property, 'from' => (string) $from, 'queue-loads' => true ], self::JOB_KEY . $property );

            if ( $job === false ) {

                \OWA\Core\CoreAPI::warning( sprintf( 'Queueing a rebuild of %s failed. Until it is rebuilt: %s.'
                  . ' To rebuild it: php cli.php cmd=storage-reporting-build property=%s from=%d', $table, $stale, $property, $from ) );

                continue;
            }

            $queued++;
        }

        if ( $queued ) {

            \OWA\Core\CoreAPI::notice( sprintf( 'Cube rebuilds queued: %d. Until they finish, on earlier days: %s.',
                $queued, $stale ) );
        }

        return $queued;
    }
}
