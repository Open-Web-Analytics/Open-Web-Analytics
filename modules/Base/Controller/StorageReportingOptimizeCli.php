<?php
namespace OWA\Module\Base\Controller;

/**
 * Keep each Property's reporting cube in shape, in each of its reporting stores
 * (Cube\Store::optimize()).
 *
 *   cmd=storage-reporting-optimize                    every cube, every store
 *   cmd=storage-reporting-optimize property=<id>      one Property's
 *   cmd=storage-reporting-optimize store=mysql        one store's
 *   cmd=storage-reporting-optimize --dry-run          what it would do
 *
 * What upkeep is depends on the store. A cube in MySQL keeps its partitions:
 * the lead ahead of the calendar, a day each through the rebuild window,
 * old periods merged under the partition ceiling, a block of years split at
 * the Property's retention cutoff so cmd=storage-reporting-prune can reach
 * it. A store that keeps itself in shape has nothing to do.
 *
 * Scheduled daily as optimize-reporting. Every store that can be reached,
 * whether or not it is still one of the Property's reporting stores, as the prune does.
 *
 * @phpstan-import-type Budget from \OWA\Module\Base\Classes\PartitionUpkeep
 */
class StorageReportingOptimizeCli extends PartitionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Keeps each Property\'s reporting cube in shape in each of its reporting stores: for a cube in MySQL, its partitions ahead of the calendar, a day each through the rebuild window, and old periods merged. Runs on the scheduler daily as optimize-reporting.',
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
                'months-ahead' => [
                    'type'        => 'integer',
                    'min'         => 1,
                    'default'     => \OWA\Core\Db::PARTITION_MONTHS_AHEAD,
                    'description' => 'How many months of future partitions a cube in MySQL keeps.',
                ],
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'Proceed when a cube would go over the partition ceiling, or carve a populated partition into days.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what a run would do now, and change nothing.',
                ],
            ],
        ];
    }

    /**
     * Long enough for the partition upkeep of the MySQL cubes in this run
     * (PartitionsCli::leaseForTables()).
     *
     * @return int seconds
     */
    public function getJobLease() {

        try {

            $tables = [];

            foreach ( $this->properties() as $property_id ) {

                $tables[] = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id );
            }

            return $this->leaseForTables( array_filter( $tables ) );

        } catch ( \Throwable $t ) {

            return parent::getJobLease();
        }
    }

    public function action() {

        $dry_run = (bool) $this->param( 'dry-run' );
        $only    = $this->param( 'store' );
        $failed  = 0;
        $kept    = 0;

        foreach ( $this->properties() as $property_id ) {

            foreach ( \OWA\Module\Base\Classes\Cube\Cubes::reachableStores( $property_id ) as $name => $store ) {

                if ( ( $only !== null && (string) $only !== (string) $name ) || ! $store->exists() ) {

                    continue;
                }

                $kept++;

                $ok = $store->optimize(
                    [ 'dry_run' => $dry_run, 'months_ahead' => (int) $this->param( 'months-ahead' ), 'force' => (bool) $this->param( 'force' ) ],
                    fn ( $lines, $log = null ) => $this->write( $lines, $log ) );

                if ( ! $ok ) {

                    $failed++;
                }

                $this->heartbeat();
            }
        }

        if ( $failed ) {

            return $this->fail( sprintf( 'The upkeep of %d %s failed; see the log.', $failed,
                \OWA\Core\Lib::plural( $failed, 'cube', 'cubes' ) ) );
        }

        $this->write( sprintf( '%d %s %s.', $kept, \OWA\Core\Lib::plural( $kept, 'cube', 'cubes' ),
            $dry_run ? 'checked; nothing was changed' : 'kept in shape' ), 'info' );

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
}
