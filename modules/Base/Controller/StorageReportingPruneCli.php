<?php
namespace OWA\Module\Base\Controller;

/**
 * Apply each Property's reporting window to its cube, in each of its
 * reporting stores (Cube\Store::pruneBefore()), then queue the rebuild each cube is
 * owed by a window longer than it holds (Retention::backfills()).
 *
 *   cmd=storage-reporting-prune                         the settings, every cube
 *   cmd=storage-reporting-prune --dry-run               what the settings would do now
 *   cmd=storage-reporting-prune --dry-run cube-months=6 property=<id>
 *                                                       what that window would do
 *   cmd=storage-reporting-prune older-than=12months property=<id>
 *                                                       a one-off prune
 *
 * HOW MUCH IS KEPT IS A SETTING (Classes\Retention): each Property's
 * cube_retention_months, else the install's, else the event data's window.
 * 0 by default, which keeps everything.
 *
 * Each store deletes at its own grain: a cube in MySQL drops whole
 * partitions, so one holding days on both sides of the cutoff is kept until
 * it lies wholly before; Redshift deletes exactly the days.
 *
 * Scheduled daily as prune-reporting. Every store that can be reached, whether
 * or not it is still one of the Property's reporting stores, so a store switched off is pruned
 * too.
 */
class StorageReportingPruneCli extends PartitionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Deletes from each Property\'s reporting cube, in each of its reporting stores, the days its window does not keep (cube_retention_months), and queues the rebuild of any cube whose window reaches further back than it holds. Runs on the scheduler daily as prune-reporting.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'description' => 'Only this Property\'s cube.',
                ],
                'store' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'Only the cube in this store: mysql, or the name a module gives its store, such as redshift.',
                ],
                'older-than' => [
                    'type'        => 'date',
                    'ago'         => true,
                    'description' => 'A one-off prune to this date (yyyymmdd) or a period back from today, such as 12months, in place of the settings.',
                ],
                'cube-months' => [
                    'type'        => 'integer',
                    'min'         => 0,
                    'description' => 'With --dry-run: what keeping n months would do. 0 keeps everything.',
                ],
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'With older-than=: proceed when a cube would be left nothing from the cutoff on.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what would be deleted, and change nothing.',
                ],
            ],
        ];
    }

    /** A one-off cutoff that would leave a cube nothing needs --force. */
    protected function guardsAllHistory() {

        return $this->param( 'older-than' ) !== null;
    }

    public function action() {

        $dry_run = (bool) $this->param( 'dry-run' );
        $months  = $this->param( 'cube-months' );
        $given   = $this->param( 'older-than' );
        $store   = $this->param( 'store' );

        if ( $months !== null && ! $dry_run ) {

            return $this->usageError( 'cube-months= is a what-if and needs --dry-run. Retention is applied from the settings: cube_retention_months per Property.' );
        }

        if ( $months !== null && $given !== null ) {

            return $this->usageError( 'older-than= and cube-months= are two ways to say one cutoff; give one.' );
        }

        if ( $months !== null ) {

            $this->write( 'What-if: nothing is changed, and the stored settings are not.' );
        }

        $pruned = 0;
        $owed   = [];

        foreach ( $this->properties() as $property_id ) {

            $cutoff = $given !== null ? (int) $given : \OWA\Module\Base\Classes\Retention::cutoff(
                \OWA\Module\Base\Classes\Retention::cubeMonths( $property_id, null, $months !== null ? (int) $months : null ) );

            if ( $months !== null ) {

                $owed[ $property_id ] = (int) $months;
            }

            if ( ! $cutoff ) {

                continue;
            }

            $pruned += $this->pruneStoresBefore( $property_id, (int) $cutoff, $dry_run, $store !== null ? (string) $store : null );

            $this->heartbeat();
        }

        // A one-off prune shortens a cube on purpose: nothing is owed back.
        if ( $given === null ) {

            $this->queueBackfills( $owed, $dry_run );
        }

        $this->write( sprintf( '%d %s %s.', $pruned, \OWA\Core\Lib::plural( $pruned, 'cube', 'cubes' ),
            $dry_run ? 'would be pruned' : 'pruned' ), 'info' );

        return null;
    }

    /**
     * The Properties this run covers: property=, or every Property and every cube.
     *
     * @return list<string>
     */
    protected function properties() {

        $only = $this->param( 'property' );

        if ( $only !== null ) {

            return [ (string) $only ];
        }

        // And every cube that is there, a deleted Property's too: it still needs its lead until it is dropped.
        $ids = array_map( 'strval', array_merge( \OWA\Module\Base\Classes\Cube\Cubes::propertyIds(),
            array_keys( \OWA\Module\Base\Classes\Cube\Cubes::existing() ) ) );

        return array_values( array_unique( $ids ) );
    }

    /**
     * Queue the rebuild each cube is owed by a window longer than it holds.
     *
     * @param array<string, int> $cube_months a what-if's window by Property
     * @param bool               $dry_run
     * @return void
     */
    protected function queueBackfills( array $cube_months, $dry_run ) {

        $only = $this->param( 'property' );
        $owed = [];

        foreach ( \OWA\Module\Base\Classes\Retention::backfills( $cube_months ) as $b ) {

            if ( $only === null || (string) $b['property_id'] === (string) $only ) {

                $owed[] = $b;
            }
        }

        foreach ( $owed as $b ) {

            $this->write( sprintf(
                '%s: %s rebuilt from %d to %d (about %d event%s, roughly %d-%d minutes), so it covers its window.',
                $b['table'], $dry_run ? 'would be' : 'queued to be', $b['from'], $b['to'], $b['events'],
                \OWA\Core\Lib::plural( (int) $b['events'], '', 's' ),
                $b['minutes'][0], $b['minutes'][1] ), $dry_run ? null : 'notice' );
        }

        if ( $owed && ! $dry_run ) {

            \OWA\Module\Base\Classes\Retention::enqueueBackfills( $owed );
        }
    }
}
