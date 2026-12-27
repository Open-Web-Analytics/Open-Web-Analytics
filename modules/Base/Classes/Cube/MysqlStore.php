<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * A cube held in the database OWA runs on: owa_event_<property id>,
 * partitioned by yyyymmdd, and published only by EXCHANGE PARTITION -- a
 * report reads the old partition or the new one, never part of each.
 *
 * A BATCH IS NOT A PARTITION. Recent days are one partition each, and a
 * batch of one of them is exchanged straight in. A batch inside a larger
 * partition -- a month, a year block -- is copied into that partition's held
 * table (heldTable()) until the batches reach past its end, or the run ends
 * (finish()); then the days no batch named are copied in from the cube as
 * they are, built_at included, and the held table is exchanged. A long
 * rebuild exchanges each partition once.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-type Held array{lo: int, less_than: int, table: string, covered: list<array{0: int, 1: int}>}
 */
class MysqlStore implements Store {

    /** Between the cube's name and a partition's, in a held table's name. */
    const HELD_INFIX = '_held_';

    /** @var string */
    protected $property_id;

    /** @var string */
    protected $table;

    /** @var array<string, Held> partition name => what load() has kept for it this run */
    protected $held = [];

    /** @var list<BuildOutput> outputs whose rows are kept, to drop once finish() publishes them */
    protected $copied = [];

    /** @var bool the last replaceWith() exchanged its staging table in, which then holds the old rows */
    protected $swapped_in = false;

    /**
     * @param int|string $property_id
     */
    public function __construct( $property_id ) {

        $this->property_id = (string) $property_id;
        $this->table       = Cubes::tableFor( $this->property_id );
    }

    /** @return \OWA\Core\Db */
    protected function db() {

        return \OWA\Core\CoreAPI::dbSingleton();
    }

    public function propertyId() {

        return $this->property_id;
    }

    public function table() {

        return $this->table;
    }

    /** The installation's own connection: the cube is a table beside raw. */
    public function reader() {

        return $this->db();
    }

    public function exists() {

        return $this->table !== '' && $this->db()->tableExists( $this->table );
    }

    /**
     * Partitioned in the shape cmd=storage-reporting-optimize maintains, because
     * Db::createTable() reads the entity: the front of the lead daily, the rest
     * at the default granularity. A cube created monthly would rewrite a whole
     * month on every build until the first rotate ran.
     */
    public function create() {

        $entity = Cubes::entityFor( $this->property_id );

        if ( ! $entity ) {

            return false;
        }

        return $entity->createTable() !== false;
    }

    public function replaceRefusal() {

        return $this->db()->isPartitioned( $this->table ) ? '' : sprintf(
            '%s is not partitioned, and a build publishes by swapping a partition.', $this->table );
    }

    public function spans() {

        return $this->db()->getPartitionSpans( $this->table );
    }

    public function coverFrom( $day ) {

        // As optimize() reads them, so the next run finds the table in shape.
        $detail_months = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_detail_months' )
            ?: \OWA\Core\Db::PARTITION_DETAIL_MONTHS;
        $limit         = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_max_partitions' )
            ?: \OWA\Core\Db::PARTITION_COUNT_LIMIT;

        return $this->db()->extendPartitionsBack(
            $this->table, (string) (int) $day, $detail_months, $limit );
    }

    /**
     * built_at is stamped on every row a build writes. A span's days can come
     * from several builds -- a partition merged by optimize(), or put
     * together from batches -- so the oldest answers for them: one older
     * build makes them look unsettled, never settled too soon.
     */
    public function builtAt( array $span ) {

        $row = $this->db()->get_row( sprintf( 'SELECT MIN(built_at) AS built_at FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d',
            $this->table, (int) $span['start'], (int) $span['less_than'] ) );

        return is_array( $row ) && isset( $row['built_at'] ) ? (int) $row['built_at'] : null;
    }

    public function holdsDaysBefore( array $span, $day ) {

        $row = $this->db()->get_row( sprintf(
            'SELECT 1 AS present FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d LIMIT 1',
            $this->table, (int) $span['start'], min( (int) $span['less_than'], (int) $day ) ) );

        return is_array( $row ) && ! empty( $row );
    }

    public function firstDay( array $sites ) {

        if ( ! $sites ) {

            return null;
        }

        $row = (array) $this->db()->get_row( sprintf( 'SELECT MIN(yyyymmdd) AS d FROM %s WHERE site_id IN (%s)',
            $this->table, \OWA\Core\Db::placeholders( count( $sites ) ) ), array_values( $sites ) );

        return ! empty( $row['d'] ) ? (int) $row['d'] : null;
    }

    public function countsByDay( $from, $to ) {

        $out = [];

        foreach ( (array) $this->db()->get_results( sprintf(
                'SELECT yyyymmdd, COUNT(*) AS n FROM %s WHERE yyyymmdd >= %d AND yyyymmdd <= %d GROUP BY yyyymmdd',
                $this->table, (int) $from, (int) $to ) ) as $row ) {

            $out[ (int) $row['yyyymmdd'] ] = (int) $row['n'];
        }

        return $out;
    }

    /** The catch-all partition, pmax, and its row count. */
    public function outsideSpans() {

        $db  = $this->db();
        $out = [ 'name' => '', 'rows' => 0 ];

        foreach ( $db->listPartitions( $this->table ) as $p ) {

            if ( strtoupper( (string) $p['less_than'] ) === OWA_DTD_PARTITION_MAXVALUE ) {

                $out['name'] = $p['name'];

                $row = $db->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s PARTITION (%s)',
                    $this->table, $p['name'] ) );

                $out['rows'] = (int) ( $row['n'] ?? 0 );
            }
        }

        return $out;
    }

    /**
     * FLAT FROM THE START. EXCHANGE PARTITION refuses a partitioned table,
     * and CREATE TABLE LIKE then REMOVE PARTITIONING created the cube's 72
     * partitions only to delete them again -- 4,181ms of a 4,317ms build,
     * against 136ms for everything that did actual work. Creating it
     * unpartitioned costs 55ms.
     *
     * Derived from the live cube's own DDL, so it cannot be stale after a
     * release adds a column or a custom dimension is registered, and there is
     * no shape to check.
     */
    public function createStaging( $name ) {

        return $this->db()->createUnpartitionedCopy( $name, $this->table );
    }

    /** The output's table, in this database: EXCHANGE PARTITION takes it in. */
    public function takesTable() {

        return true;
    }

    public function wantsFile() {

        return false;
    }

    /**
     * The output's table: exchanged straight in when it is one partition,
     * then dropped, since it holds the partition's previous rows; otherwise
     * copied into that partition's held table, and dropped once finish()
     * has published it, so a failed publish can be loaded again.
     */
    public function load( BuildOutput $output ) {

        $answer = $this->replaceWith( $output->span, $output->table() );

        if ( $this->swapped_in ) {

            Outputs::dropTable( $output );

        } elseif ( $answer === self::REPLACED || $answer === self::HELD ) {

            $this->copied[] = $output;
        }

        return $answer;
    }

    /**
     * Make a table's rows the contents of a span's days.
     *
     * @param Span   $span
     * @param string $staging
     * @return string REPLACED, HELD, BUSY, or what failed
     */
    protected function replaceWith( array $span, $staging ) {

        $this->swapped_in = false;

        $start = (int) $span['start'];
        $end   = (int) $span['less_than'];

        // What is kept for a partition this output has moved past can gain nothing more.
        foreach ( array_keys( $this->held ) as $name ) {

            if ( $this->held[ $name ]['less_than'] <= $start ) {

                $published = $this->publish( $name );

                if ( $published !== self::REPLACED ) {

                    return $published;
                }
            }
        }

        $parts = $this->partitionsOverlapping( $start, $end );

        if ( ! $parts ) {

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: no dated partition of %s holds %d to %d. Run cmd=storage-reporting-optimize to extend the lead.',
                $this->table, $start, $this->lastDay( $end ) ) );

            return 'no dated partition holds those days';
        }

        $last = end( $parts );

        if ( (int) $last['less_than'] < $end ) {

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: no dated partition of %s holds %d to %d. Run cmd=storage-reporting-optimize to extend the lead.',
                $this->table, (int) $last['less_than'], $this->lastDay( $end ) ) );

            return 'no dated partition holds those days';
        }

        // One partition, exactly these days: the staging table is its new contents.
        if ( count( $parts ) === 1 && ! isset( $this->held[ $parts[0]['name'] ] )
             && $start <= (int) $parts[0]['start'] && $end >= (int) $parts[0]['less_than'] ) {

            $answer = $this->exchange( $parts[0]['name'], $staging );

            $this->swapped_in = $answer === self::REPLACED;

            return $answer;
        }

        $kept = false;

        foreach ( $parts as $part ) {

            if ( ! $this->keep( $part, $staging, max( $start, $part['lo'] ), min( $end, (int) $part['less_than'] ) ) ) {

                return sprintf( 'keeping the rows for %s failed', $part['name'] );
            }

            if ( $this->uncovered( $part['name'] ) ) {

                $kept = true;

                continue;
            }

            $published = $this->publish( $part['name'] );

            if ( $published !== self::REPLACED ) {

                return $published;
            }
        }

        return $kept ? self::HELD : self::REPLACED;
    }

    /**
     * Publish every partition load() kept rows for, then drop any held
     * table an earlier run left behind, and the outputs it published.
     *
     * Each is still published after one fails: what was built is kept
     * wherever it can be.
     */
    public function finish() {

        $result = self::REPLACED;

        foreach ( array_keys( $this->held ) as $name ) {

            $published = $this->publish( $name );

            if ( $published !== self::REPLACED && $result === self::REPLACED ) {

                $result = $published;
            }
        }

        if ( $this->table !== '' ) {

            foreach ( $this->db()->listTables( $this->table . self::HELD_INFIX ) as $left ) {

                $this->db()->query( sprintf( OWA_SQL_DROP_TABLE, $left ) );
            }
        }

        if ( $result === self::REPLACED ) {

            foreach ( $this->copied as $output ) {

                Outputs::dropTable( $output );
            }
        }

        $this->copied = [];

        return $result;
    }

    /**
     * The table a partition is put together in before its exchange.
     *
     * @param string $partition
     * @return string
     */
    public function heldTable( $partition ) {

        return $this->table . self::HELD_INFIX . $partition;
    }

    /**
     * The dated partitions holding any of $start to $end, oldest first, each
     * with lo: where it begins to hold rows. The first partition has no lower
     * bound -- it holds everything below its end -- so its lo is 0.
     *
     * @param int $start yyyymmdd
     * @param int $end   yyyymmdd, exclusive
     * @return list<array{name: string, start: string, less_than: string, lo: int}>
     */
    protected function partitionsOverlapping( $start, $end ) {

        $out = [];

        foreach ( $this->spans() as $i => $part ) {

            $lo = $i === 0 ? 0 : (int) $part['start'];

            if ( $lo < $end && (int) $part['less_than'] > $start ) {

                $out[] = $part + [ 'lo' => $lo ];
            }
        }

        return $out;
    }

    /**
     * Copy a batch's rows for one partition into that partition's held table,
     * creating it for the partition's first batch.
     *
     * @param array{name: string, start: string, less_than: string, lo: int} $part
     * @param string $staging
     * @param int    $from yyyymmdd
     * @param int    $to   yyyymmdd, exclusive
     * @return bool
     */
    protected function keep( array $part, $staging, $from, $to ) {

        $db   = $this->db();
        $name = $part['name'];

        if ( ! isset( $this->held[ $name ] ) ) {

            $held = $this->heldTable( $name );

            $db->query( sprintf( OWA_SQL_DROP_TABLE, $held ) );

            if ( ! $db->createUnpartitionedCopy( $held, $this->table ) ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Cube build: could not create %s.', $held ) );

                return false;
            }

            $this->held[ $name ] = [ 'lo' => $part['lo'], 'less_than' => (int) $part['less_than'], 'table' => $held, 'covered' => [] ];
        }

        if ( $db->query( sprintf( 'INSERT INTO %s SELECT * FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d',
                $this->held[ $name ]['table'], $staging, (int) $from, (int) $to ) ) === false ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: copying %d to %d into %s failed; %s is unchanged.',
                $from, $this->lastDay( $to ), $this->held[ $name ]['table'], $this->table ) );

            $this->discard( $name );

            return false;
        }

        $this->held[ $name ]['covered'][] = [ (int) $from, (int) $to ];

        return true;
    }

    /**
     * The ranges of a held partition no batch has given rows for.
     *
     * @param string $name
     * @return list<array{0: int, 1: int}> [start, end) pairs
     */
    protected function uncovered( $name ) {

        $held    = $this->held[ $name ];
        $covered = $held['covered'];

        usort( $covered, static fn ( $a, $b ) => $a[0] <=> $b[0] );

        $gaps = [];
        $at   = $held['lo'];

        foreach ( $covered as [ $from, $to ] ) {

            if ( $from > $at ) {

                $gaps[] = [ $at, $from ];
            }

            $at = max( $at, $to );
        }

        if ( $at < $held['less_than'] ) {

            $gaps[] = [ $at, $held['less_than'] ];
        }

        return $gaps;
    }

    /**
     * Fill a held partition's other days from the cube, as they are, and
     * exchange it in.
     *
     * @param string $name
     * @return string REPLACED, BUSY, or what failed
     */
    protected function publish( $name ) {

        $held = $this->held[ $name ];

        foreach ( $this->uncovered( $name ) as [ $from, $to ] ) {

            if ( $this->db()->query( sprintf( 'INSERT INTO %s SELECT * FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d',
                    $held['table'], $this->table, $from, $to ) ) === false ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Cube build: copying the unchanged days of %s into %s failed; %s is unchanged.',
                    $name, $held['table'], $this->table ) );

                $this->discard( $name );

                return sprintf( 'copying the unchanged days of %s failed', $name );
            }
        }

        $exchanged = $this->exchange( $name, $held['table'] );

        // It now holds the partition's previous contents, or the rows that were not published.
        $this->discard( $name );

        return $exchanged;
    }

    /**
     * @param string $name
     * @return void
     */
    protected function discard( $name ) {

        if ( isset( $this->held[ $name ] ) ) {

            $this->db()->query( sprintf( OWA_SQL_DROP_TABLE, $this->held[ $name ]['table'] ) );

            unset( $this->held[ $name ] );
        }
    }

    /**
     * EXCHANGE PARTITION, and what its failure means.
     *
     * @param string $partition
     * @param string $with
     * @return string REPLACED, BUSY, or what failed
     */
    protected function exchange( $partition, $with ) {

        $db = $this->db();

        if ( $db->exchangePartition( $this->table, $partition, $with ) ) {

            return self::REPLACED;
        }

        // A report was reading the cube for longer than the swap may wait.
        if ( $db->lastPartitionChangeWasBusy() ) {

            return self::BUSY;
        }

        /*
         * The likely cause is worth naming, because the message is all
         * anyone gets: a column added to this table instantly -- MySQL 8's
         * default -- leaves row-format metadata that the staging table,
         * built by CREATE TABLE LIKE, cannot have.
         */
        \OWA\Core\CoreAPI::error( sprintf(
            'Cube build: exchanging %s failed; %s is unchanged. If the server '
          . 'reported 1731, run ALTER TABLE %s FORCE -- a column was added to it '
          . 'instantly and staging cannot match that.',
            $partition, $this->table, $this->table ) );

        return 'EXCHANGE PARTITION failed';
    }

    /**
     * @param int $end yyyymmdd, exclusive
     * @return int yyyymmdd, the last day before it
     */
    protected function lastDay( $end ) {

        return Batches::dayBefore( (int) $end );
    }

    /**
     * The cube's partition upkeep (Classes\PartitionUpkeep):
     *
     *   1. merge back the months whose days have left the rebuild window;
     *   2. extend the lead, months_ahead ahead of the calendar;
     *   3. compact old periods under the partition ceiling, with no merge
     *      across the Property's retention cutoff, which splits a block of
     *      years holding it;
     *   4. carve the coming months into days.
     *
     * Ahead before anything that rewrites, so a run that fails part way has
     * still gained coverage.
     */
    public function optimize( array $options, callable $report ) {

        $failed = false;
        $dry    = ! empty( $options['dry_run'] );
        $upkeep = new \OWA\Module\Base\Classes\PartitionUpkeep( $report,
            function ( $msg ) use ( $report, &$failed ) {

                $failed = true;
                $report( $msg, 'error' );
            },
            ! empty( $options['force'] ) );

        $db = $this->db();

        if ( ! $this->exists() || ! $db->isPartitioned( $this->table ) ) {

            return true;
        }

        $budget  = $upkeep->factTableBudget();
        $through = \OWA\Core\Db::partitionLeadBoundary( (int) ( $options['months_ahead'] ?? \OWA\Core\Db::PARTITION_MONTHS_AHEAD ) );
        $cutoff  = \OWA\Module\Base\Classes\Retention::cutoff(
            \OWA\Module\Base\Classes\Retention::cubeMonths( $this->property_id ) );

        $upkeep->mergeExpiredCubeDays( $this->table, $dry );
        $upkeep->extendTableLead( $this->table, $db->inferPartitionGranularity( $this->table ) ?: 'monthly', $through, $budget, $dry );
        $upkeep->compactTable( $this->table, $budget, $dry, $cutoff ? (string) $cutoff : null );
        $upkeep->carveCubeMonths( $this->table, $budget, $dry );

        return ! $failed;
    }

    /**
     * Drop the partitions that hold only days before $day: never the current
     * period, the lead or the catch-all (Db::getDroppablePartitions()). A
     * partition holding days on both sides of $day is kept until it lies
     * wholly before; in the old tier, optimize() splits one at the cutoff
     * (Db::planPartitionCompaction()).
     */
    public function pruneBefore( $day ) {

        $db   = $this->db();
        $plan = $db->getDroppablePartitions( $this->table, (string) (int) $day );
        $rows = 0;

        foreach ( $plan['drop'] as $partition ) {

            $row = $db->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s PARTITION (%s)', $this->table, $partition ) );

            if ( ! $db->dropPartition( $this->table, $partition ) ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Dropping %s of %s failed.', $partition, $this->table ) );

                return false;
            }

            $rows += is_array( $row ) ? (int) $row['n'] : 0;
        }

        return $rows;
    }

    public function columns( $prefix = '' ) {

        return $this->db()->listColumns( $this->table, $prefix );
    }

    public function alterColumns( array $add, array $drop ) {

        return $this->db()->alterColumnsRebuilding( $this->table, $add, $drop );
    }
}
