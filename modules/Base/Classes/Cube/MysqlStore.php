<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * A cube held in the database OWA runs on: owa_event_<property id>,
 * partitioned by yyyymmdd. A span is a partition, and replace() is
 * EXCHANGE PARTITION.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
class MysqlStore implements Store {

    /** @var string */
    protected $property_id;

    /** @var string */
    protected $table;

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
     * Partitioned in the shape cmd=partition-rotate maintains, because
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

        // As partition-rotate reads them, so the next rotation finds the table in shape.
        $detail_months = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_detail_months' )
            ?: \OWA\Core\Db::PARTITION_DETAIL_MONTHS;
        $limit         = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_max_partitions' )
            ?: \OWA\Core\Db::PARTITION_COUNT_LIMIT;

        return $this->db()->extendPartitionsBack(
            $this->table, (string) (int) $day, $detail_months, $limit );
    }

    /**
     * built_at is stamped on every row a build writes, so one row answers for
     * the partition. A partition merged by partition-rotate holds rows from
     * several builds; whichever one comes back, an older value only makes the
     * partition look unsettled, which costs one rebuild and leaves it
     * single-valued again. So LIMIT 1, not a scan for the MAX.
     */
    public function builtAt( array $span ) {

        $row = $this->db()->get_row( sprintf( 'SELECT built_at FROM %s PARTITION (%s) LIMIT 1',
            $this->table, $span['name'] ) );

        return is_array( $row ) && isset( $row['built_at'] ) ? (int) $row['built_at'] : null;
    }

    public function holdsDaysBefore( array $span, $day ) {

        $row = $this->db()->get_row( sprintf(
            'SELECT 1 AS present FROM %s PARTITION (%s) WHERE yyyymmdd < %d LIMIT 1',
            $this->table, $span['name'], (int) $day ) );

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

    public function replace( array $span, $staging ) {

        $db = $this->db();

        if ( $db->exchangePartition( $this->table, $span['name'], $staging ) ) {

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
            $span['name'], $this->table, $this->table ) );

        return 'EXCHANGE PARTITION failed';
    }

    /** partition-rotate drops the partitions before the cutoff itself. */
    public function pruneBefore( $day ) {

        return null;
    }

    public function columns( $prefix = '' ) {

        return $this->db()->listColumns( $this->table, $prefix );
    }

    public function alterColumns( array $add, array $drop ) {

        return $this->db()->alterColumnsRebuilding( $this->table, $add, $drop );
    }
}
