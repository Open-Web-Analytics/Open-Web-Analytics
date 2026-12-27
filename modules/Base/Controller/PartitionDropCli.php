<?php
namespace OWA\Module\Base\Controller;
/**
 * Drop fact-table partitions holding only data older than a cutoff.
 *
 * Dropping a partition is a metadata operation, so this removes old data in
 * milliseconds where a DELETE would rewrite millions of rows and return no
 * space to the tablespace.
 *
 * ONLY WHOLE PARTITIONS ARE DROPPED. A partition straddling the cutoff is kept,
 * because dropping it would remove data on or after that date -- more than was
 * asked for. Since a partition is a period rather than a day, the boundary reached
 * is therefore usually earlier than the one requested, and the command reports
 * it: the date before which data no longer exists.
 *
 *   cmd=storage-events-prune older-than=20260101    a date
 *   cmd=storage-events-prune older-than=12months    a period back from today
 *   cmd=storage-events-prune older-than=18m --dry-run
 *   cmd=storage-events-prune older-than=2years only=raw         event data only
 *   cmd=storage-events-prune older-than=12months only=cubes     every reporting cube only
 *   cmd=storage-events-prune older-than=12months property=<id>  one Property's cube
 *
 * A cube kept outside this database, such as in Redshift, has the days before
 * the cutoff deleted (PartitionsCli::pruneOtherStoresBefore()), unless table=
 * or only=raw narrows the run.
 *
 * THE MANUAL PRUNE, not bound by the retention settings (Classes\Retention),
 * which govern the scheduled storage-events-rotate. Raw and cubes are independent:
 * a cube keeps months dropped from raw, and a rebuild leaves those months as
 * built rather than emptying them (CubeRebuildCli). Months dropped from a cube
 * are rebuilt from raw when its window is lengthened, as far back as raw holds.
 */
class PartitionDropCli extends PartitionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Drops partitions holding only data older than a cutoff. A partition that straddles the cutoff is kept: for the event tables the command reports the date before which data no longer exists, and for a reporting cube how many rows it deleted. Not bound by the retention settings.',
            'arguments'   => [
                'older-than' => [
                    'type'        => 'date',
                    'ago'         => true,
                    'required'    => true,
                    'description' => 'A date (yyyymmdd) or a period back from today, such as 12months, 18m or 2years.',
                ],
                'only' => [
                    'type'        => 'select',
                    'options'     => [ 'raw', 'cubes' ],
                    'description' => 'Drop from the raw event tables only, or from every reporting cube only, wherever it is kept.',
                ],
                'property' => [
                    'type'        => 'property',
                    'description' => 'Drop only from this Property\'s cube, in every store it is kept in.',
                ],
                'table' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'Drop only from this table in OWA\'s database.',
                ],
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'Proceed when every historical partition of a table, or every day of a cube kept elsewhere, would be dropped.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what would be dropped, and change nothing.',
                ],
            ],
        ];
    }

    /** See PartitionsCli::guardsAllHistory(). */
    protected function guardsAllHistory() {

        return true;
    }

    public function action() {

        if ( ! $this->assertPartitioningSupported() ) {

            return;
        }

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $dry_run = $this->param( 'dry-run' );
        $cutoff  = (string) $this->param( 'older-than' );

        $this->write( sprintf( 'Retention cutoff: %s.', $cutoff ) );

        $touched = 0;

        $tables = $this->selectTables();

        if ( $tables === false ) {

            return;
        }

        $unread = 0;

        foreach ( $tables as $table ) {

            $refused     = $db->queryErrorCount();
            $partitioned = $db->isPartitioned( $table );

            // Unread, not unpartitioned: a skip here kept data past the retention policy unsaid.
            if ( $db->queryErrorCount() !== $refused ) {

                $this->fail( sprintf( 'Could not read the partitions of %s; nothing was dropped from it.', $table ) );
                $unread++;

                continue;
            }

            if ( ! $partitioned ) {

                $this->write( sprintf( '%s is not partitioned; skipping.', $table ) );

                continue;
            }

            $touched++;

            // A cube is pruned as every store is (Store::pruneBefore()); raw by its partitions.
            if ( \OWA\Module\Base\Classes\Cube\Cubes::propertyIdFor( $table ) !== '' ) {

                $this->pruneMysqlCube( $table, $cutoff, $dry_run );

            } else {

                $this->upkeep()->dropOlderThan( $table, $cutoff, $dry_run );
            }
        }

        foreach ( $this->otherStoreProperties() as $property_id ) {

            $touched += $this->pruneOtherStoresBefore( $property_id, (int) $cutoff, $dry_run );
        }

        // Skipping everything is not success -- see storage-events-rotate.
        if ( ! $touched && ! $unread ) {

            $this->refuse( 'Nothing to drop: no fact table is partitioned.' );
        }
    }

    /**
     * The tables this prune covers: table=, only=raw or only=cubes, or property=.
     *
     * @return string[]|false false when the arguments were refused
     */
    protected function selectTables() {

        $only     = (string) $this->param( 'only' );
        $property = (string) $this->param( 'property' );
        $tables   = $this->factTables( $this->param( 'table' ) );

        if ( $property !== '' ) {

            $cube  = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property );
            $here  = $cube && in_array( $cube, $tables, true );
            $other = false;

            foreach ( \OWA\Module\Base\Classes\Cube\Cubes::reachableStores( $property ) as $name => $store ) {

                $other = $other || ( $name !== \OWA\Module\Base\Classes\Cube\Cubes::MYSQL && $store->exists() );
            }

            if ( ! $here && ! $other ) {

                $this->refuse( sprintf( 'Property %s has no reporting cube.', $property ) );

                return false;
            }

            return $here ? [ $cube ] : [];
        }

        if ( $only === '' ) {

            return $tables;
        }

        $keep = [];

        foreach ( $tables as $table ) {

            $is_cube = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdFor( $table ) !== '';

            if ( ( $only === 'cubes' ) === $is_cube ) {

                $keep[] = $table;
            }
        }

        return $keep;
    }

    /**
     * The Properties whose cubes outside this database this run reaches:
     * property=, or every Property unless table= or only=raw narrows it.
     *
     * @return list<string>
     */
    protected function otherStoreProperties() {

        if ( (string) $this->param( 'table' ) !== '' || (string) $this->param( 'only' ) === 'raw' ) {

            return [];
        }

        $property = (string) $this->param( 'property' );

        return $property !== '' ? [ $property ] : \OWA\Module\Base\Classes\Cube\Cubes::propertyIds();
    }
}
