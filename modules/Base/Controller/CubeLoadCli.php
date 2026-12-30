<?php
namespace OWA\Module\Base\Controller;

/**
 * Load one of a Property's cube stores with what it has still to load of the
 * batches cmd=storage-reporting-build built (Cube\Loads).
 *
 *   cli.php cmd=storage-reporting-load property=<id> store=mysql
 *
 * Queued by cmd=storage-reporting-build once per store after a run that left a store
 * something to load, so each store loads on its own: a slow or unreachable
 * store holds up neither the build nor the other stores, and its failure is
 * retried as its own job's.
 *
 * ONE LOAD PER STORE AT A TIME, by a lock keyed on the cube and the store
 * (lockFor()), which cmd=storage-reporting-build also takes while it changes the
 * store's columns.
 */
class CubeLoadCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): cmd=storage-reporting-build queues it. */
    const QUEUEABLE = true;

    /** How long the load lock outlives proof of life, in seconds: one output's load, generously. */
    const LOAD_LEASE = 1800;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Loads one of a Property\'s cube stores with the batches cmd=storage-reporting-build built that it has not loaded yet. cmd=storage-reporting-build queues it for each store.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'required'    => true,
                    'description' => 'The Property whose cube is loaded.',
                ],
                'store' => [
                    'type'        => 'string',
                    'required'    => true,
                    'value'       => '<name>',
                    'description' => 'The store to load: mysql, or the name a module gives its store, such as redshift.',
                ],
            ],
        ];
    }

    /**
     * The lock a load of a store holds.
     *
     * @param string $property_id
     * @param string $store
     * @return \OWA\Module\Base\Classes\JobLease
     */
    public static function lockFor( $property_id, $store ) {

        return new \OWA\Module\Base\Classes\JobLease( sprintf( 'storage-reporting-load:%s:%s',
            \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id ), $store ) );
    }

    public function __construct( $params ) {

        // Rewrites a partition of a fact table, as cmd=storage-reporting-build does.
        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        $property_id = (string) $this->param( 'property' );
        $name        = (string) $this->param( 'store' );
        $stores      = \OWA\Module\Base\Classes\Cube\Cubes::writeStores( $property_id );

        if ( ! isset( $stores[ $name ] ) ) {

            // Final: the store was switched off or cannot be reached; a later build queues it again.
            return $this->fail( sprintf( 'Property %s has no %s reporting store, or it cannot be reached. Nothing was loaded.',
                $property_id, $name ), true );
        }

        $lock = self::lockFor( $property_id, $name );

        if ( ! $lock->acquire( self::LOAD_LEASE ) ) {

            $this->write( sprintf( 'Another load of Property %s into %s is running; it loads what this one would.', $property_id, $name ), 'info' );

            return null;
        }

        try {

            $result = \OWA\Module\Base\Classes\Cube\Loads::run( $property_id, $stores[ $name ], $name );

        } finally {

            $lock->release();
        }

        $this->write( sprintf( 'Property %s, %s: %d %s loaded.', $property_id, $name, $result['loaded'],
            \OWA\Core\Lib::plural( $result['loaded'], 'batch', 'batches' ) ), 'info' );

        if ( $result['error'] !== '' ) {

            return $this->fail( $result['error'] . '. The next load starts there.' );
        }

        return null;
    }
}
