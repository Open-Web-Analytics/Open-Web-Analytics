<?php
namespace OWA\Module\Base\Controller;
/**
 * Shared behaviour for the storage commands: the event data's partitioned
 * tables (storage-events-*), and the reporting cubes' retention in every
 * store (storage-reporting-prune).
 *
 * The partitioned tables come from the module's entity registry rather than a
 * list here, so the set stays correct as entities are added.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-type Budget array{limit: int, reason: string}
 */
abstract class PartitionsCli extends \OWA\Core\Controller\Cli {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    /**
     * The table upkeep these commands share (Classes\PartitionUpkeep), saying
     * what it does as this command, with its --force, its guard, and its
     * seams for today and the database.
     *
     * @return \OWA\Module\Base\Classes\PartitionUpkeep
     */
    protected function upkeep() {

        return new \OWA\Module\Base\Classes\PartitionUpkeep(
            fn ( $lines, $log = null ) => $this->write( $lines, $log ),
            fn ( $msg ) => $this->fail( $msg ),
            isset( static::usage()['arguments']['--force'] ) && $this->param( 'force' ),
            $this->guardsAllHistory(),
            fn () => $this->today(),
            fn () => $this->db(),
            fn ( $msg ) => $this->refuse( $msg ) );
    }

    /**
     * The ceiling every table is held to (PartitionUpkeep::factTableBudget()):
     * a seam a test overrides.
     *
     * @return array{limit: int, reason: string}
     */
    protected function factTableBudget() {

        return $this->upkeep()->factTableBudget();
    }

    /**
     * The partition ceiling and how it was arrived at (PartitionUpkeep::partitionLimit()).
     *
     * @param int $table_count unused
     * @return array{limit: int, reason: string}
     */
    protected function partitionLimit( $table_count = 0 ) {

        return $this->upkeep()->partitionLimit( $table_count );
    }

    /**
     * A job lease long enough for the partition upkeep of these tables
     * (PartitionRotateCli::getJobLease() says why): a statement per lead
     * extension and per merge, and the rows each rewrites, from
     * information_schema's estimates.
     *
     * @param string[] $tables
     * @return int seconds
     */
    protected function leaseForTables( array $tables ) {

        $statements = 0;
        $rows       = 0;

        try {

            $db      = \OWA\Core\CoreAPI::dbSingleton();
            $through = \OWA\Core\Db::partitionLeadBoundary();
            $budget  = $this->factTableBudget();

            foreach ( $tables as $table ) {

                if ( ! $db->isPartitioned( $table ) ) {

                    continue;
                }

                $granularity = $db->inferPartitionGranularity( $table ) ?: 'monthly';
                $sizes       = [];
                $catch_all   = 0;

                foreach ( $db->listPartitions( $table ) as $p ) {

                    $sizes[ $p['name'] ] = (int) $p['rows'];

                    if ( strtoupper( $p['less_than'] ) === OWA_DTD_PARTITION_MAXVALUE ) {

                        $catch_all = (int) $p['rows'];
                    }
                }

                // One statement, rewriting whatever has collected in the
                // catch-all -- which is nothing on a maintained installation and
                // everything on a neglected one.
                $extend = $db->extendPartitions( $table, $granularity, $through, true );

                if ( ! empty( $extend['planned'] ) ) {

                    $statements++;
                    $rows += $catch_all;
                }

                // One statement per merge, over the partitions it combines.
                $compact = $db->planPartitionCompaction( $table, $budget['limit'] );

                foreach ( (array) ( $compact['merges'] ?? [] ) as $merge ) {

                    $statements++;

                    foreach ( (array) ( $merge['names'] ?? [] ) as $name ) {

                        $rows += isset( $sizes[ $name ] ) ? $sizes[ $name ] : 0;
                    }
                }
            }

        } catch ( \Throwable $t ) {

            // An estimate that cannot be made must not stop the job running.
            // The base default errs long by design.
            return parent::getJobLease();
        }

        return PartitionRotateCli::leaseFor( $statements, $rows );
    }

    /**
     * How much of a table's lead has to be daily (PartitionUpkeep::dailyLeadMonths()):
     * a seam a test overrides.
     *
     * @param string $table
     * @return int months
     */
    protected function dailyLeadMonths( $table ) {

        return $this->upkeep()->dailyLeadMonths( $table );
    }

    /**
     * The partitioned tables, by name.
     *
     * Selected by whether the entity DECLARES a partition column: owa_event_raw
     * and any module's table partitioned by day.
     *
     * THE CUBES ARE NOT IN THE REGISTRY. There is one per Property, so they are
     * enumerated from the database and appended -- see Classes\Cube\Cubes.
     *
     * @param string|null $only  restrict to one table
     * @return string[]
     */
    protected function factTables( $only = null ) {

        $s      = \OWA\Core\CoreAPI::serviceSingleton();
        $tables = [];

        /*
         * EVERY ACTIVE MODULE'S partitioned entities, not only Base's: a module
         * that stores rows by day rotates and expires with everything else,
         * without Base naming it.
         */
        foreach ( $s->modules as $module ) {

            foreach ( (array) $module->getEntities() as $name ) {

                $entity = \OWA\Core\CoreAPI::entityFactory( $module->name . '.' . $name );

                if ( ! method_exists( $entity, 'getPartitionColumn' )
                     || ! $entity->getPartitionColumn() ) {

                    continue;
                }

                $table = $entity->getTableName();

                if ( $only && $table !== $only ) {

                    continue;
                }

                $tables[] = $table;
            }
        }

        if ( $only && ! $tables ) {

            $this->usageError( \OWA\Module\Base\Classes\Cube\Cubes::propertyIdFor( $only ) !== ''
                ? sprintf( '%s is a reporting cube: its partitions are kept by cmd=storage-reporting-optimize, and its retention by cmd=storage-reporting-prune.', $only )
                : sprintf( '"%s" is not a partitioned event table. These commands apply to: %s.', $only, implode( ', ', $this->factTables() ) ) );
        }

        return $tables;
    }

    /**
     * Resolve a retention cutoff.
     *
     * Accepts a date as yyyymmdd, or a period back from today -- '12months',
     * '18m', '2years', '90days'. Operators think in retention periods, and a
     * fixed date in a scheduled job silently stops pruning the moment it is
     * passed.
     *
     * @param string $value
     * @return string|null  yyyymmdd, or null if it cannot be read
     */
    public static function resolveCutoff( $value ) {

        return \OWA\Core\Validation\Date::resolve( $value, true );
    }






    /**
     * Whether dropOlderThan() refuses, without --force, a drop of every
     * historical partition. Only storage-events-prune's: storage-events-rotate drops
     * to the retention windows, which are set as settings.
     *
     * @return bool
     */
    protected function guardsAllHistory() {

        return false;
    }


    /**
     * Delete the days before a cutoff from a Property's cube in each store
     * that can be reached, whether or not the Property is still kept there
     * (pruneStoreBefore()).
     *
     * @param string      $property_id
     * @param int         $cutoff yyyymmdd
     * @param bool        $dry_run
     * @param string|null $only   just this store
     * @return int stores pruned, or that would be
     */
    protected function pruneStoresBefore( $property_id, $cutoff, $dry_run, $only = null ) {

        $pruned = 0;

        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::reachableStores( $property_id ) as $name => $store ) {

            if ( ( $only === null || $only === (string) $name )
                 && $this->pruneStoreBefore( $property_id, (string) $name, $store, $cutoff, $dry_run ) !== null ) {

                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * Delete the days before a cutoff from one store's cube
     * (Cube\Store::pruneBefore()), and the build outputs before it that it
     * has not loaded. Today is never deleted, so a cutoff in the future is
     * taken as today.
     *
     * Where guardsAllHistory(), a cutoff that would leave the cube nothing
     * from it on needs --force.
     *
     * @param string $property_id
     * @param string $name  the store's name in Cubes::storeTypes()
     * @param \OWA\Module\Base\Classes\Cube\Store $store
     * @param int    $cutoff yyyymmdd
     * @param bool   $dry_run
     * @return int|null rows deleted (0 for a dry run, or on a failure); null when the store was left alone
     */
    protected function pruneStoreBefore( $property_id, $name, $store, $cutoff, $dry_run ) {

        $types  = \OWA\Module\Base\Classes\Cube\Cubes::storeTypes();
        $today  = (int) $this->today();
        $cutoff = min( (int) $cutoff, $today );

        if ( ! $store->exists() ) {

            return null;
        }

        $label = $name === \OWA\Module\Base\Classes\Cube\Cubes::MYSQL
            ? $store->table() : sprintf( '%s in %s', $store->table(), $types[ $name ]['label'] ?? $name );

        if ( $this->guardsAllHistory() && ! $this->param( 'force' )
             && ! $store->countsByDay( $cutoff, $today )
             && $store->firstDay( \OWA\Module\Base\Classes\Cube\Cubes::siteIds( $property_id ) ) !== null ) {

            $this->write( sprintf(
                '%s: %d would delete every day it holds. If that is intended, re-run with --force.', $label, $cutoff ) );

            return null;
        }

        if ( $dry_run ) {

            $this->write( sprintf( '%s: would delete every day before %d.', $label, $cutoff ) );

            return 0;
        }

        // Batches built but not loaded yet would put the days back.
        \OWA\Module\Base\Classes\Cube\Outputs::dropBefore( (string) $property_id, $cutoff );

        $deleted = $store->pruneBefore( $cutoff );

        if ( $deleted === false ) {

            $this->fail( sprintf( '%s: deleting the days before %d failed.', $label, $cutoff ) );

            return 0;
        }

        if ( $deleted ) {

            $this->write( sprintf( '%s: deleted %d row%s before %d.', $label, $deleted,
                \OWA\Core\Lib::plural( (int) $deleted, '', 's' ), $cutoff ), 'notice' );

        } else {

            $this->write( sprintf( '%s: nothing before %d.', $label, $cutoff ), 'info' );
        }

        return (int) $deleted;
    }


    /**
     * Today, as yyyymmdd.
     *
     * A seam, so the carve-and-merge arithmetic can be exercised at a month
     * boundary, in a leap February, and after a run has been missed -- none of
     * which can be reached by waiting.
     *
     * @return string
     */
    protected function today() {

        return date( 'Ymd' );
    }

    /**
     * The database.
     *
     * The second seam the cube's lead maintenance needs. Its merge and carve read the live
     * partition list and then issue DDL against it, so without this a test can
     * only reach the arithmetic -- and the loop that turns a decision into an
     * ALTER goes uncovered.
     *
     * @return \OWA\Core\Db
     */
    protected function db() {

        return \OWA\Core\CoreAPI::dbSingleton();
    }















    /**
     * Is the driver able to partition at all? Report once, clearly.
     *
     * @return bool
     */
    protected function assertPartitioningSupported() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        if ( ! $db->supportsPartitioning() ) {

            $this->refuse( 'This database driver does not support partitioning; nothing to do.' );

            return false;
        }

        return true;
    }
}
