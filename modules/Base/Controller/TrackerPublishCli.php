<?php

namespace OWA\Module\Base\Controller;

/**
 * Publish Profiles' tracking bundles.
 *
 *   cli.php cmd=publish-trackers               every bundle that is not current
 *   cli.php cmd=publish-trackers force=1       every bundle
 *   cli.php cmd=publish-trackers site=<id>     one Profile's
 *
 * What starts it: a Profile's save publishes that Profile at
 * once; a change above one Profile queues one run of this on the job queue;
 * cmd=core-update-schema republishes what a new release changed. Run it by hand after
 * anything none of those see -- a config-file constant such as
 * OWA_PUBLIC_URL, a rebuilt tracker on a development checkout. A bundle is
 * current when its first line matches what it would be written with now, so
 * a run with nothing to do reads one line per Profile.
 *
 * After anything is published, and otherwise once a day, it fetches one bundle
 * and reads back the cache header it is served with.
 */
class TrackerPublishCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): A settings save queues a republish (TrackerBundle). */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Publishes the Profiles\' tracking bundles that are not current. Saves and cmd=core-update-schema publish on their own; run it after a change neither sees, such as a config-file constant.',
            'arguments'   => [
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'Publish every bundle, current or not.',
                ],
                'site' => [
                    'type'        => 'profile',
                    'live'        => true,
                    'stream'      => \OWA\Module\Base\Entity\Site::STREAM_WEB,
                    'description' => 'Publish only this Profile\'s bundle: a live web Profile.',
                ],
            ],
        ];
    }

    /** How old the cache header check may get before a quiet run repeats it. */
    const CHECK_EVERY = 86400;

    public function action() {

        $B = '\OWA\Module\Base\Classes\TrackerBundle';

        $site = $this->param( 'site' );

        $results = $B::publishStale( $this->param( 'force' ), $site !== null ? [ $site ] : null );

        $counts = array_count_values( $results );

        $summary = sprintf( '%d published, %d current, %d failed, %d removed',
            $counts['published'] ?? 0, $counts['current'] ?? 0, $counts['failed'] ?? 0, $counts['removed'] ?? 0 );

        // Publishing or removing a bundle is a change worth a record; finding them current is not.
        $this->write( 'Tracker bundles: ' . $summary . '.',
            ( $counts['published'] ?? 0 ) || ( $counts['removed'] ?? 0 ) ? 'notice' : 'info' );

        foreach ( $results as $id => $state ) {

            if ( $state === 'failed' ) {

                $this->fail( "Tracker bundle for $id was not published; see the log." );
            }
        }

        // A run that published what it had to says what it did, as its outcome's message (cmd=core-install prints it).
        if ( $this->cli_outcome === 'ok' ) {

            $this->cli_message = $summary;
        }

        $last = (array) \OWA\Core\CoreAPI::getSetting( 'base', 'tracker_cache_headers' );
        $sample = array_search( 'published', $results, true );

        if ( $sample === false && time() - (int) ( $last['checked_at'] ?? 0 ) >= self::CHECK_EVERY ) {

            $sample = array_key_first( array_filter( $results, fn ( $s ) => $s === 'current' ) );
        }

        if ( $sample !== false && $sample !== null ) {

            $check = $B::checkCacheHeaders( (string) $sample );

            $this->write( $check['ok'] === null
                ? sprintf( 'Tracker bundle cache check: %s answered %s, so the header visitors get is unknown.',
                    $check['url'], $check['status'] ? 'HTTP ' . $check['status'] : 'nothing' )
                : sprintf( 'Tracker bundle cache check: Cache-Control "%s" (%s).',
                    $check['cache_control'], $check['ok'] ? 'revalidated on every page view' : 'not set to revalidate' ),
                $check['ok'] === false ? 'warning' : 'info' );
        }
    }
}
