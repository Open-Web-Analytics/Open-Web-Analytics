<?php
namespace OWA\Module\Base\Controller;

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Schema;
use OWA\Module\Base\Classes\JobLease;

/**
 * Bring a Property's cube in each store to the cube version this release
 * requires (Cube\Schema), or roll one step back.
 *
 *   cli.php cmd=storage-reporting-update-schema                       queue every store that is behind
 *   cli.php cmd=storage-reporting-update-schema property=<id> [store=<name>]
 *   cli.php cmd=storage-reporting-update-schema rollback=base.<n> [property=<id>] [store=<name>]
 *
 * Without property= or rollback= it changes no cube: it queues one job per
 * Property and store whose number is lower than the code's. The scheduler
 * runs it so (update-cube-schema).
 *
 * A store's steps run under the cube's build lock and that store's load lock,
 * so no build or load reaches the cube meanwhile. MySQL's run one cube at a
 * time across the installation: each is a table rebuild on the shared
 * database.
 */
class StorageReportingUpdateSchemaCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): the scheduler's check queues it per store. */
    const QUEUEABLE = true;

    /** A MySQL step rebuilds the table; the lease is refreshed between steps. */
    const JOB_LEASE = 7200;

    /** The lock MySQL steps share, one cube at a time. */
    const MYSQL_LOCK = 'cube-schema:mysql';

    /** A rollback= value. */
    const ROLLBACK = '/^base\.(\d+)$/';

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Brings each Property\'s reporting cube, in each of its reporting stores, to the cube version this release requires, or rolls one cube step back. With no property= or rollback=, it queues a job for each store that is behind; the scheduler runs it so as update-cube-schema.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'description' => 'Apply the pending steps to this Property\'s cube now.',
                ],
                'store' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'Only the cube in this store: mysql, or the name a module gives its store, such as redshift.',
                ],
                'rollback' => [
                    'type'            => 'string',
                    'value'           => 'base.<n>',
                    'pattern'         => self::ROLLBACK,
                    'pattern_problem' => 'Needs a cube step, such as base.2.',
                    'description'     => 'Roll back cube step n in every cube at n, or in property= and store= only.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Say what would be queued, applied or rolled back, and change nothing.',
                ],
            ],
        ];
    }

    public function __construct( $params ) {

        // Rebuilds a cube table, as cmd=storage-reporting-build does.
        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        $dry_run  = (bool) $this->param( 'dry-run' );
        $property = $this->param( 'property' );
        $rollback = $this->param( 'rollback' );

        if ( $rollback !== null ) {

            preg_match( self::ROLLBACK, (string) $rollback, $m );

            return $this->rollbackAll( (int) $m[1], $property !== null ? (string) $property : null, $dry_run );
        }

        if ( $property === null ) {

            return $this->queueDiffering( $dry_run );
        }

        foreach ( $this->storesOf( (string) $property ) as $name ) {

            $this->applyTo( (string) $property, $name, $dry_run );
            $this->heartbeat();
        }

        return null;
    }

    /**
     * Queue a job for each store behind the code's number; report each ahead of it.
     *
     * @param bool $dry_run
     * @return null
     */
    protected function queueDiffering( $dry_run ) {

        $required = Schema::required();
        $queued   = 0;

        foreach ( Schema::differing() as $pair ) {

            if ( $pair['recorded'] > $required ) {

                $this->write( Schema::differsMessage( $pair['property_id'], $pair['store'] ), 'warning' );

                continue;
            }

            if ( $dry_run ) {

                $this->write( sprintf( 'Would queue Property %s in %s: cube version %d to %d.',
                    $pair['property_id'], $pair['store'], $pair['recorded'], $required ) );

                continue;
            }

            if ( \OWA\Core\CoreAPI::enqueueJob( 'storage-reporting-update-schema',
                    [ 'property' => $pair['property_id'], 'store' => $pair['store'] ],
                    Schema::JOB_KEY . $pair['property_id'] . ':' . $pair['store'] ) !== false ) {

                $queued++;
            }
        }

        $this->write( sprintf( '%d %s queued to reach cube version %d.', $queued,
            \OWA\Core\Lib::plural( $queued, 'store', 'stores' ), $required ), $queued ? 'info' : 'debug' );

        return null;
    }

    /**
     * Apply the steps between a store's number and the code's.
     *
     * @param string $property_id
     * @param string $name
     * @param bool   $dry_run
     * @return void
     */
    protected function applyTo( $property_id, $name, $dry_run ) {

        $recorded = Schema::recorded( $property_id, $name );
        $required = Schema::required();
        $label    = sprintf( 'Property %s in %s', $property_id, $name );

        if ( $recorded === $required ) {

            $this->write( sprintf( '%s is at cube version %d.', $label, $required ), 'info' );

            return;
        }

        if ( $recorded > $required ) {

            $this->fail( Schema::differsMessage( $property_id, $name ), true );

            return;
        }

        $steps = Schema::pending( $recorded );

        if ( $dry_run ) {

            $this->write( sprintf( '%s is at cube version %d; would apply: %s.', $label, $recorded,
                $steps ? implode( '; ', array_map( static fn ( $step ) => $step->number . ' ' . $step->describe(), $steps ) ) : 'no step, and record ' . $required ) );

            return;
        }

        $store = Cubes::storeNamed( $name, $property_id );

        if ( ! $store ) {

            $this->fail( sprintf( '%s cannot be reached. Its cube stays at version %d, and is not loaded or read.', $label, $recorded ) );

            return;
        }

        $this->underLocks( $property_id, $name, function () use ( $property_id, $name, $store, $steps, $recorded, $required, $label ) {

            if ( ! $store->exists() ) {

                Schema::record( $property_id, $name, $required );

                $this->write( sprintf( '%s has no cube yet; it is created at cube version %d.', $label, $required ), 'info' );

                return;
            }

            $at = $recorded;

            foreach ( $steps as $number => $step ) {

                if ( ! $step->up( $store ) ) {

                    $this->fail( sprintf( '%s: cube step %d (%s) failed. It stays at cube version %d.',
                        $label, $number, $step->describe(), $at ) );

                    return;
                }

                $at = (int) $number;

                Schema::record( $property_id, $name, $at );

                $this->write( sprintf( '%s: cube step %d applied (%s).', $label, $number, $step->describe() ), 'notice' );
                $this->heartbeat();
            }

            Schema::record( $property_id, $name, $required );

            $this->write( sprintf( '%s is at cube version %d.', $label, $required ), 'notice' );
        } );
    }

    /**
     * Roll step $number back in every store at $number, or the named ones.
     *
     * @param int         $number
     * @param string|null $only_property
     * @param bool        $dry_run
     * @return null
     */
    protected function rollbackAll( $number, $only_property, $dry_run ) {

        $step = Schema::steps()[ $number ] ?? null;

        if ( ! $step ) {

            return $this->usageError( sprintf( 'There is no cube step base.%d in this release.', $number ) );
        }

        $done = 0;
        $ids  = $only_property !== null ? [ $only_property ] : array_map( 'strval', array_keys( Cubes::kept() ) );

        foreach ( $ids as $property_id ) {

            foreach ( $this->storesOf( (string) $property_id ) as $name ) {

                if ( Schema::recorded( $property_id, $name ) !== $number ) {

                    continue;
                }

                $label = sprintf( 'Property %s in %s', $property_id, $name );

                if ( $dry_run ) {

                    $this->write( sprintf( '%s: would roll back cube step %d (%s).', $label, $number, $step->describe() ) );

                    continue;
                }

                $store = Cubes::storeNamed( $name, (string) $property_id );

                if ( ! $store ) {

                    $this->fail( sprintf( '%s cannot be reached; cube step %d was not rolled back there.', $label, $number ) );

                    continue;
                }

                $this->underLocks( (string) $property_id, $name, function () use ( $property_id, $name, $store, $step, $number, $label, &$done ) {

                    if ( $store->exists() && ! $step->down( $store ) ) {

                        $this->fail( sprintf( '%s: rolling back cube step %d failed. It stays at cube version %d.', $label, $number, $number ) );

                        return;
                    }

                    Schema::record( (string) $property_id, $name, max( Schema::BASELINE, $number - 1 ) );

                    $this->write( sprintf( '%s: cube step %d rolled back.', $label, $number ), 'notice' );

                    $done++;
                } );

                $this->heartbeat();
            }
        }

        if ( ! $dry_run ) {

            $this->write( sprintf( 'Cube step %d rolled back in %d %s.', $number, $done, \OWA\Core\Lib::plural( $done, 'store', 'stores' ) ), 'info' );
        }

        return null;
    }

    /**
     * The stores to act on for a Property: its reporting stores, or store=.
     *
     * @param string $property_id
     * @return list<string>
     */
    protected function storesOf( $property_id ) {

        $only = $this->param( 'store' );

        if ( $only !== null ) {

            return isset( Cubes::storeTypes()[ (string) $only ] ) ? [ (string) $only ] : [];
        }

        return array_values( array_map( 'strval', Cubes::activeStores( $property_id ) ) );
    }

    /**
     * Run $work holding the cube's build lock, the store's load lock and, for
     * MySQL, the lock MySQL steps share. Busy, it does nothing: the next
     * check queues it again.
     *
     * @param string   $property_id
     * @param string   $name
     * @param callable $work
     * @return void
     */
    protected function underLocks( $property_id, $name, callable $work ) {

        $locks = [ new JobLease( 'cube-build:' . Cubes::tableFor( $property_id ) ), CubeLoadCli::lockFor( $property_id, $name ) ];

        if ( $name === Cubes::MYSQL ) {

            $locks[] = new JobLease( self::MYSQL_LOCK );
        }

        $held = [];

        try {

            foreach ( $locks as $lock ) {

                if ( ! $lock->acquire( self::JOB_LEASE ) ) {

                    $this->write( sprintf( 'Property %s in %s is busy (a build, a load or another cube\'s steps); the next check queues it again.',
                        $property_id, $name ), 'info' );

                    return;
                }

                $held[] = $lock;
            }

            $work();

        } finally {

            foreach ( array_reverse( $held ) as $lock ) {

                $lock->release();
            }
        }
    }
}
