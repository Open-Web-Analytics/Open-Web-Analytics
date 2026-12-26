<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Store;

/**
 * A Property's cube held in Amazon Redshift, reached through the Data API.
 *
 * The table has the cube's name and columns, typed by RedshiftDialect, sorted
 * by yyyymmdd. The build still runs in the installation's database, into a
 * staging table createStaging() makes there; replace() ships its rows.
 *
 * SPANS ARE COMPUTED, because Redshift has no partitions. They follow the
 * layout partition-rotate gives a MySQL cube: a day each for every month the
 * rebuild window (cube_rebuild_window_days) reaches and the month after, and
 * a month each before that, back to the cube's first day. Each span is named
 * as a partition is, p<yyyymmdd> for its first day.
 *
 * BUILT_AT. Every row carries the time its build ran. builtAt() is the
 * earliest built_at over the span's days, read with every other day's in one
 * statement the first time a span is asked about, and kept for the life of
 * this object.
 *
 * REPLACING A SPAN is one transaction: DELETE the span's days, then load the
 * staging rows. A report reading meanwhile sees the old rows or the new ones,
 * never neither. The rows are loaded
 *
 *   - by COPY from S3, when the AWS page names a bucket and this store has the
 *     IAM role Redshift reads it with: gzipped JSON, one object per row, under
 *     <prefix>redshift/, deleted once loaded or refused;
 *   - else by INSERT, into a load table first, so the swap stays one short
 *     transaction however many statements the rows take.
 *
 * In the JSON a NULL is a key left out, which COPY loads as NULL; every other
 * value is a JSON string, as AWS advises for numbers that must keep their
 * precision.
 *
 * Text longer than its Redshift column is cut, at a character boundary, to
 * fit, and the count of cut values logged: only the 65535-byte columns that
 * MySQL's TEXT, JSON and MEDIUMTEXT become can be reached.
 *
 * Reads go through $reader and writes through $loader, so the two can log in
 * as different database users.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
class RedshiftStore implements Store {

    /** How long one span's load may run, in seconds. */
    const LOAD_SECONDS = 900;

    /** Under the AWS page's prefix: <prefix>redshift/<table>/. */
    const S3_MODULE = 'redshift';

    /** INSERT statements are cut below the Data API's 200 KB, leaving room for the last row. */
    const INSERT_BYTES = 150000;

    /** Appended to the cube's name for the INSERT path's load table. */
    const LOAD_SUFFIX = '_load';

    /** What Redshift says when two transactions wrote the same rows; the next run retries. */
    const CONFLICT = 'Serializable isolation violation';

    /** @var string */
    protected $property_id;

    /** @var string */
    protected $table;

    /** @var DataApiDb */
    protected $reader;

    /** @var DataApiDb */
    protected $loader;

    /** @var string the IAM role Redshift's COPY reads S3 with; '' loads by INSERT */
    protected $copy_role;

    /** @var callable|null a test's handler for the S3 client */
    protected $s3_handler;

    /** @var array<int, int>|null yyyymmdd => earliest built_at, once read */
    protected $days;

    /** @var int|null yyyymmdd that coverFrom() asked spans to reach back to */
    protected $floor;

    /** @var array<string, array{type: string, bytes: int|null}>|null column => its type, once read */
    protected $column_types;

    /** @var bool */
    protected $exists = false;

    /** @var int|null yyyymmdd that spans() treats as today; null for today */
    protected $today;

    /** @var array<string, true> lookup tables known to exist in Redshift, this process */
    protected $lookups_created = [];

    /**
     * @param int|string    $property_id
     * @param DataApiDb     $reader  reads the cube
     * @param DataApiDb     $loader  creates, loads and alters it
     * @param string        $copy_role the ARN of the IAM role COPY reads S3 with; '' loads by INSERT
     * @param callable|null $s3_handler an SDK handler for the S3 client, for a test
     */
    public function __construct( $property_id, DataApiDb $reader, DataApiDb $loader, $copy_role = '', $s3_handler = null ) {

        $this->property_id = (string) $property_id;
        $this->table       = Cubes::tableFor( $this->property_id );
        $this->reader      = $reader;
        $this->loader      = $loader;
        $this->copy_role   = (string) $copy_role;
        $this->s3_handler  = $s3_handler;
    }

    public function propertyId() {

        return $this->property_id;
    }

    public function table() {

        return $this->table;
    }

    public function reader() {

        return $this->reader;
    }

    /** Asked of Redshift until it says yes; a yes is kept. */
    public function exists() {

        if ( ! $this->exists && $this->table !== '' ) {

            $row = $this->reader->get_row( sprintf(
                'SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = CURRENT_SCHEMA() AND table_name = %s',
                $this->reader->dialect()->literal( $this->table ) ) );

            $this->exists = is_array( $row ) && (int) ( $row['n'] ?? 0 ) > 0;
        }

        return $this->exists;
    }

    /**
     * The entity's columns as Redshift types, NOT NULL where the entity says
     * so and for its key, sorted by yyyymmdd so a read of a few days scans only their blocks.
     * Custom dimensions are added by alterColumns(), as on MySQL.
     */
    public function create() {

        $entity = Cubes::entityFor( $this->property_id );

        if ( ! $entity ) {

            return false;
        }

        $columns = [];
        $key     = $entity->getPrimaryKeyColumn();

        foreach ( $entity->getColumns() as $name ) {

            $definition = (string) $entity->getColumnDefinition( $name, true );

            $columns[] = sprintf( '%s %s%s', $name,
                RedshiftDialect::columnType( $entity->getColumn( $name )->get( 'data_type' ) ),
                $name === $key || stripos( $definition, 'NOT NULL' ) !== false ? ' NOT NULL' : '' );
        }

        $ok = $this->loader->query( sprintf( 'CREATE TABLE IF NOT EXISTS %s (%s) DISTSTYLE AUTO SORTKEY (yyyymmdd)',
            $this->table, implode( ', ', $columns ) ) );

        if ( ! $ok ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Creating %s in Redshift failed: %s',
                $this->table, $this->loader->lastQueryError() ) );
        }

        $this->exists       = (bool) $ok;
        $this->column_types = null;

        return (bool) $ok;
    }

    /** A span can always be replaced: by COPY with a bucket and role, else by INSERT. */
    public function replaceRefusal() {

        return '';
    }

    public function spans() {

        $days   = $this->days();
        $today  = $this->today !== null ? $this->today : (int) date( 'Ymd' );
        $today  = self::date( $today );
        $window = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_rebuild_window_days' );
        $window = $window > 0 ? $window : 7;

        // Daily from the month the window reaches back into.
        $daily = self::monthStart( $today->modify( sprintf( '-%d day', $window ) ) );

        // Through the month after this one, and further if the cube holds later days.
        $end = self::monthStart( $today )->modify( '+2 month' );

        if ( $days ) {

            $last = self::date( (int) max( array_keys( $days ) ) );

            if ( $last >= $end ) {

                $end = self::monthStart( $last )->modify( '+1 month' );
            }
        }

        $first = $days ? (int) min( array_keys( $days ) ) : null;

        if ( $this->floor !== null ) {

            $first = $first === null ? $this->floor : min( $first, $this->floor );
        }

        $month = $first === null ? $daily : min( $daily, self::monthStart( self::date( $first ) ) );
        $spans = [];

        while ( $month < $end ) {

            $next = $month->modify( '+1 month' );

            if ( $month < $daily ) {

                $spans[] = self::span( $month, $next );

            } else {

                for ( $day = $month; $day < $next; $day = $day->modify( '+1 day' ) ) {

                    $spans[] = self::span( $day, $day->modify( '+1 day' ) );
                }
            }

            $month = $next;
        }

        return $spans;
    }

    /** Spans are computed, so nothing is added: later spans() reach back to $day. */
    public function coverFrom( $day ) {

        $day = (int) $day;

        if ( $day > 0 ) {

            $this->floor = $this->floor === null ? $day : min( $this->floor, $day );
        }

        $spans = $this->spans();

        return [ 'added' => [], 'start' => $spans ? $spans[0]['start'] : null, 'covered' => true ];
    }

    /** The earliest built_at of the span's days: a span built in parts looks unsettled until rebuilt whole. */
    public function builtAt( array $span ) {

        $earliest = null;

        foreach ( $this->days() as $day => $built_at ) {

            if ( $day >= (int) $span['start'] && $day < (int) $span['less_than'] ) {

                $earliest = $earliest === null ? $built_at : min( $earliest, $built_at );
            }
        }

        return $earliest;
    }

    public function holdsDaysBefore( array $span, $day ) {

        foreach ( array_keys( $this->days() ) as $held ) {

            if ( $held >= (int) $span['start'] && $held < (int) $span['less_than'] && $held < (int) $day ) {

                return true;
            }
        }

        return false;
    }

    public function firstDay( array $sites ) {

        if ( ! $sites || ! $this->exists() ) {

            return null;
        }

        $row = (array) $this->reader->get_row( sprintf( 'SELECT MIN(yyyymmdd) AS d FROM %s WHERE site_id IN (%s)',
            $this->table, \OWA\Core\Db::placeholders( count( $sites ) ) ), array_values( $sites ) );

        return ! empty( $row['d'] ) ? (int) $row['d'] : null;
    }

    public function countsByDay( $from, $to ) {

        $out = [];

        if ( ! $this->exists() ) {

            return $out;
        }

        foreach ( (array) $this->reader->get_results( sprintf(
                'SELECT yyyymmdd, COUNT(*) AS n FROM %s WHERE yyyymmdd >= %d AND yyyymmdd <= %d GROUP BY yyyymmdd',
                $this->table, (int) $from, (int) $to ) ) as $row ) {

            $out[ (int) $row['yyyymmdd'] ] = (int) $row['n'];
        }

        return $out;
    }

    /** spans() reaches every day the cube holds, so no row is outside them. */
    public function outsideSpans() {

        return [ 'name' => '', 'rows' => 0 ];
    }

    /**
     * In the installation's database: the entity's columns as MySQL declares
     * them and the custom dimensions the Redshift cube carries, unpartitioned,
     * keyed and indexed as the MySQL cube is.
     */
    public function createStaging( $name ) {

        $entity = Cubes::entityFor( $this->property_id );

        if ( ! $entity || ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $name ) ) {

            return false;
        }

        $columns = [];
        $indexes = [];

        foreach ( $entity->getColumns() as $column ) {

            $columns[] = $column . ' ' . $entity->getColumnDefinition( $column, true );

            if ( $entity->isColumnIndexed( $column ) ) {

                $indexes[] = sprintf( 'INDEX (%s)', $column );
            }
        }

        $dimensions = [];

        foreach ( \OWA\Module\Base\Classes\Cube\Dimensions::forProperty( $this->property_id ) as $row ) {

            $dimensions += \OWA\Module\Base\Classes\Cube\Dimensions::columnsOf( (array) $row );
        }

        foreach ( $this->columns( \OWA\Module\Base\Entity\CustomDimension::PREFIX ) as $column ) {

            if ( ! isset( $dimensions[ $column ] ) ) {

                \OWA\Core\CoreAPI::error( sprintf( '%s in Redshift has %s, which no custom dimension of Property %s declares.',
                    $this->table, $column, $this->property_id ) );

                return false;
            }

            $columns[] = $column . ' ' . $dimensions[ $column ];
        }

        $pk = $entity->getPrimaryKeyColumn();

        if ( $pk ) {

            $columns[] = sprintf( '%s (%s, yyyymmdd)', OWA_DTD_PRIMARY_KEY, $pk );
        }

        foreach ( $entity->getCompositeIndexes() as $index => $on ) {

            $indexes[] = sprintf( 'INDEX %s (%s)', $index, implode( ', ', $on ) );
        }

        foreach ( $entity->getUniqueIndexes() as $index => $on ) {

            $indexes[] = sprintf( 'UNIQUE INDEX %s (%s)', $index, implode( ', ', $on ) );
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        return $db->query( sprintf( OWA_SQL_CREATE_TABLE, $name, implode( ', ', array_merge( $columns, $indexes ) ),
            $db->tableOptions( $entity->getTableOptions() ) ) ) !== false;
    }

    public function replace( array $span, $staging ) {

        $columns = array_keys( $this->columnTypes() );

        if ( ! $columns ) {

            return $this->failed( $span, 'the Redshift cube has no columns' );
        }

        $bucket = Aws::s3Bucket();
        $loaded = $bucket !== '' && $this->copy_role !== ''
            ? $this->viaCopy( $span, $staging, $columns, $bucket )
            : $this->viaInsert( $span, $staging, $columns );

        if ( is_string( $loaded ) ) {

            return $loaded;
        }

        $this->shipLookups( $span );

        // What the cube now holds for these days, without asking Redshift again.
        if ( $this->days !== null ) {

            foreach ( array_keys( $this->days ) as $day ) {

                if ( $day >= (int) $span['start'] && $day < (int) $span['less_than'] ) {

                    unset( $this->days[ $day ] );
                }
            }

            $this->days = $loaded + $this->days;

            ksort( $this->days );
        }

        return self::REPLACED;
    }

    /** One DELETE; the days it removed leave what builtAt() knows. */
    public function pruneBefore( $day ) {

        if ( ! $this->exists() ) {

            return 0;
        }

        if ( ! $this->loader->query( sprintf( 'DELETE FROM %s WHERE yyyymmdd < %d', $this->table, (int) $day ) ) ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Deleting the days of %s before %d failed: %s',
                $this->table, (int) $day, $this->loader->lastQueryError() ) );

            return false;
        }

        if ( $this->days !== null ) {

            $this->days = array_filter( $this->days, fn ( $held ) => $held >= (int) $day, ARRAY_FILTER_USE_KEY );
        }

        return $this->loader->getAffectedRows();
    }

    public function columns( $prefix = '' ) {

        $out = [];

        foreach ( array_keys( $this->columnTypes() ) as $column ) {

            if ( $prefix === '' || strpos( $column, (string) $prefix ) === 0 ) {

                $out[] = $column;
            }
        }

        return $out;
    }

    /**
     * One column per ALTER TABLE, as Redshift requires, run together in
     * batches of DataApiDb::MAX_BATCH. Each batch is one transaction; a
     * failure leaves the batches before it applied, which the next reconcile
     * reads back from columns().
     */
    public function alterColumns( array $add, array $drop ) {

        $statements = [];

        foreach ( $add as $column => $definition ) {

            $type = preg_replace( '/\s+(NOT\s+)?NULL\b.*$/i', '', trim( (string) $definition ) );

            $statements[] = sprintf( 'ALTER TABLE %s ADD COLUMN %s %s', $this->table, $column,
                RedshiftDialect::columnType( (string) $type ) );
        }

        foreach ( $drop as $column ) {

            $statements[] = sprintf( 'ALTER TABLE %s DROP COLUMN %s', $this->table, $column );
        }

        $this->column_types = null;

        foreach ( array_chunk( $statements, DataApiDb::MAX_BATCH ) as $batch ) {

            if ( ! $this->loader->batch( $batch ) ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Altering %s in Redshift failed: %s',
                    $this->table, $this->loader->lastQueryError() ) );

                return false;
            }
        }

        return true;
    }

    /**
     * For a test: the day spans() counts as today.
     *
     * @param int|null $yyyymmdd
     * @return void
     */
    public function setToday( $yyyymmdd ) {

        $this->today = $yyyymmdd === null ? null : (int) $yyyymmdd;
    }

    /**
     * Upload the rows as gzipped JSON, then DELETE and COPY in one transaction.
     * The file is deleted whatever happened.
     *
     * @param Span         $span
     * @param string       $staging
     * @param list<string> $columns
     * @param string       $bucket
     * @return array<int, int>|string yyyymmdd => earliest built_at loaded, or what failed
     */
    protected function viaCopy( array $span, $staging, array $columns, $bucket ) {

        $file = fopen( 'php://temp', 'w+b' );

        if ( $file === false ) {

            return $this->failed( $span, 'no temporary file for the rows' );
        }

        try {

            $gzip = deflate_init( ZLIB_ENCODING_GZIP );
            $rows = $this->rowsOf( $span, $staging, $columns );

            foreach ( $rows as $row ) {

                fwrite( $file, (string) deflate_add( $gzip, self::json( $row ) . "\n", ZLIB_NO_FLUSH ) );
            }

            fwrite( $file, (string) deflate_add( $gzip, '', ZLIB_FINISH ) );

            $days = $rows->getReturn();

            if ( is_string( $days ) ) {

                return $days;
            }

            $delete = $this->deleteSpan( $span );

            if ( ! $days ) {

                return $this->swap( $span, [ $delete ] ) ? [] : $this->loadFailed( $span );
            }

            rewind( $file );

            $key    = Aws::s3Key( self::S3_MODULE, sprintf( '%s/%s-%s.json.gz', $this->table, $span['name'], bin2hex( random_bytes( 8 ) ) ) );
            $client = $this->s3();

            try {

                $client->putObject( [ 'Bucket' => $bucket, 'Key' => $key, 'Body' => $file,
                    'ContentType' => 'application/json' ] );

            } catch ( \Throwable $t ) {

                return $this->failed( $span, sprintf( 'uploading s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() ) );
            }

            try {

                $copy = sprintf( "COPY %s (%s) FROM %s IAM_ROLE %s FORMAT AS JSON 'auto' GZIP",
                    $this->table, implode( ', ', $columns ),
                    $this->loader->dialect()->literal( sprintf( 's3://%s/%s', $bucket, $key ) ),
                    $this->loader->dialect()->literal( $this->copy_role ) );

                return $this->swap( $span, [ $delete, $copy ] ) ? $days : $this->loadFailed( $span );

            } finally {

                try {

                    $client->deleteObject( [ 'Bucket' => $bucket, 'Key' => $key ] );

                } catch ( \Throwable $t ) {

                    \OWA\Core\CoreAPI::notice( sprintf( 'Deleting s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() ) );
                }
            }

        } finally {

            fclose( $file );
        }
    }

    /**
     * INSERT the rows into a load table, then DELETE the span, copy the load
     * table in and drop it, in one transaction.
     *
     * @param Span         $span
     * @param string       $staging
     * @param list<string> $columns
     * @return array<int, int>|string yyyymmdd => earliest built_at loaded, or what failed
     */
    protected function viaInsert( array $span, $staging, array $columns ) {

        $load   = $this->table . self::LOAD_SUFFIX;
        $loader = $this->loader;

        if ( ! $loader->query( sprintf( 'DROP TABLE IF EXISTS %s', $load ) )
          || ! $loader->query( sprintf( 'CREATE TABLE %s (LIKE %s)', $load, $this->table ) ) ) {

            return $this->loadFailed( $span );
        }

        $head    = sprintf( 'INSERT INTO %s (%s) VALUES ', $load, implode( ', ', $columns ) );
        $values  = [];
        $bytes   = 0;
        $refused = false;
        $rows    = $this->rowsOf( $span, $staging, $columns );

        foreach ( $rows as $row ) {

            $tuple = $this->tuple( $row, $columns );

            if ( $values && $bytes + strlen( $tuple ) > self::INSERT_BYTES ) {

                if ( ! $loader->query( $head . implode( ', ', $values ) ) ) {

                    $refused = true;

                    break;
                }

                $values = [];
                $bytes  = 0;
            }

            $values[] = $tuple;
            $bytes   += strlen( $tuple ) + 2;
        }

        $days = $refused ? [] : $rows->getReturn();

        if ( ! $refused && ! is_string( $days ) && $values && ! $loader->query( $head . implode( ', ', $values ) ) ) {

            $refused = true;
        }

        if ( is_string( $days ) || $refused ) {

            $error = is_string( $days ) ? $days : $this->loadFailed( $span );

            $loader->query( sprintf( 'DROP TABLE IF EXISTS %s', $load ) );

            return $error;
        }

        $swapped = $this->swap( $span, [
            $this->deleteSpan( $span ),
            sprintf( 'INSERT INTO %1$s (%2$s) SELECT %2$s FROM %3$s', $this->table, implode( ', ', $columns ), $load ),
            sprintf( 'DROP TABLE %s', $load ),
        ] );

        if ( ! $swapped ) {

            $error = $this->loadFailed( $span );

            $loader->query( sprintf( 'DROP TABLE IF EXISTS %s', $load ) );

            return $error;
        }

        return $days;
    }

    /**
     * Copy the rows of the tables a cube's queries also read, for a span's
     * days and the days before it a lookup may reach, from OWA's database to
     * Redshift: Base's `cube_lookup_tables` filter names them, such as the
     * exchange rates a revenue metric converts with. One transaction per
     * table: the range deleted, then inserted.
     *
     * A failure is logged and leaves the cube as loaded: a query reads the
     * table's earlier rows meanwhile, and the next load of the span copies
     * them again.
     *
     * @param Span $span
     * @return void
     */
    protected function shipLookups( array $span ) {

        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::lookupTables() as $lookup ) {

            $entity = \OWA\Core\CoreAPI::entityFactory( $lookup['entity'] );
            $table  = $entity->getTableName();
            $day    = $lookup['day_column'];
            $from   = (int) ( new \DateTimeImmutable( (string) $span['start'] ) )
                ->modify( sprintf( '-%d days', $lookup['lookback_days'] ) )->format( 'Ymd' );
            $to     = (int) $span['less_than'];

            if ( ! isset( $this->lookups_created[ $table ] ) ) {

                $columns = [];

                try {

                    foreach ( $entity->getColumns() as $name ) {

                        $columns[] = sprintf( '%s %s NOT NULL', $name,
                            RedshiftDialect::columnType( $entity->getColumn( $name )->get( 'data_type' ) ) );
                    }

                } catch ( \InvalidArgumentException $e ) {

                    \OWA\Core\CoreAPI::error( sprintf( 'Cube build: %s cannot be copied to Redshift: %s', $table, $e->getMessage() ) );

                    continue;
                }

                if ( ! $this->loader->query( sprintf( 'CREATE TABLE IF NOT EXISTS %s (%s) DISTSTYLE ALL SORTKEY (%s)',
                        $table, implode( ', ', $columns ), $day ) ) ) {

                    \OWA\Core\CoreAPI::error( sprintf( 'Cube build: creating %s in Redshift failed: %s',
                        $table, $this->loader->lastQueryError() ) );

                    continue;
                }

                $this->lookups_created[ $table ] = true;
            }

            $names = $entity->getColumns();
            $rows  = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf(
                'SELECT %s FROM %s WHERE %s >= %d AND %s < %d', implode( ', ', $names ), $table, $day, $from, $day, $to ) );

            $statements = [ sprintf( 'DELETE FROM %s WHERE %s >= %d AND %s < %d', $table, $day, $from, $day, $to ) ];
            $head       = sprintf( 'INSERT INTO %s (%s) VALUES ', $table, implode( ', ', $names ) );
            $values     = [];
            $bytes      = 0;

            foreach ( $rows as $row ) {

                $tuple = $this->lookupTuple( (array) $row, $names );

                if ( $values && $bytes + strlen( $tuple ) > self::INSERT_BYTES ) {

                    $statements[] = $head . implode( ', ', $values );
                    $values       = [];
                    $bytes        = 0;
                }

                $values[] = $tuple;
                $bytes   += strlen( $tuple ) + 2;
            }

            if ( $values ) {

                $statements[] = $head . implode( ', ', $values );
            }

            if ( count( $statements ) > DataApiDb::MAX_BATCH || ! $this->loader->batch( $statements, self::LOAD_SECONDS ) ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Cube build: copying %s to Redshift for %s failed: %s',
                    $table, $span['name'], count( $statements ) > DataApiDb::MAX_BATCH
                        ? 'too many rows for one transaction' : $this->loader->lastQueryError() ) );
            }
        }
    }

    /**
     * One row of a lookup table as a VALUES tuple: a number bare, other values
     * as literals.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $names
     * @return string
     */
    protected function lookupTuple( array $row, array $names ) {

        $dialect = $this->loader->dialect();
        $out     = [];

        foreach ( $names as $name ) {

            $value = $row[ $name ] ?? null;

            $out[] = $value === null ? 'NULL'
                : ( preg_match( '/^-?[0-9]+(\.[0-9]+)?$/', (string) $value ) ? (string) $value : $dialect->literal( (string) $value ) );
        }

        return '(' . implode( ', ', $out ) . ')';
    }

    /**
     * Each staging row, its text cut to fit. The generator returns, once
     * done, every day's earliest built_at, or what failed.
     *
     * @param Span         $span
     * @param string       $staging
     * @param list<string> $columns
     * @return \Generator<int, array<string, mixed>, mixed, array<int, int>|string>
     */
    protected function rowsOf( array $span, $staging, array $columns ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $types = $this->columnTypes();
        $days  = [];
        $cut   = 0;

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $staging ) ) {

            return $this->failed( $span, sprintf( '%s is not a table name', $staging ) );
        }

        $sql = sprintf( 'SELECT %s FROM %s', implode( ', ', $columns ), $staging );

        if ( $db->query( $sql ) === false ) {

            return $this->failed( $span, sprintf( 'reading %s failed: %s', $staging, $db->lastQueryError() ) );
        }

        foreach ( $db->get_result_iterator( '' ) as $row ) {

            $day = (int) $row['yyyymmdd'];

            if ( $day < (int) $span['start'] || $day >= (int) $span['less_than'] ) {

                return $this->failed( $span, sprintf( '%s holds %d, outside the span', $staging, $day ) );
            }

            foreach ( $row as $column => $value ) {

                $bytes = $types[ $column ]['bytes'] ?? null;

                if ( $value !== null && $bytes !== null && strlen( (string) $value ) > $bytes ) {

                    $row[ $column ] = mb_strcut( (string) $value, 0, $bytes, 'UTF-8' );

                    $cut++;
                }
            }

            $built_at     = (int) $row['built_at'];
            $days[ $day ] = isset( $days[ $day ] ) ? min( $days[ $day ], $built_at ) : $built_at;

            yield $row;
        }

        if ( $cut ) {

            \OWA\Core\CoreAPI::notice( sprintf( 'Cube build: values in %s longer than their Redshift column, cut to fit: %d.',
                $span['name'], $cut ) );
        }

        return $days;
    }

    /**
     * The swap's transaction.
     *
     * @param Span         $span
     * @param list<string> $statements
     * @return bool
     */
    protected function swap( array $span, array $statements ) {

        return $this->loader->batch( $statements, self::LOAD_SECONDS );
    }

    /**
     * @param Span $span
     * @return string
     */
    protected function deleteSpan( array $span ) {

        return sprintf( 'DELETE FROM %s WHERE yyyymmdd >= %d AND yyyymmdd < %d',
            $this->table, (int) $span['start'], (int) $span['less_than'] );
    }

    /**
     * The loader's error, logged, as replace() answers it: BUSY when another
     * write to the same rows got there first.
     *
     * @param Span $span
     * @return string
     */
    protected function loadFailed( array $span ) {

        $error = (string) $this->loader->lastQueryError();

        if ( stripos( $error, self::CONFLICT ) !== false ) {

            return self::BUSY;
        }

        return $this->failed( $span, 'loading Redshift failed: ' . $error );
    }

    /**
     * @param Span   $span
     * @param string $why
     * @return string
     */
    protected function failed( array $span, $why ) {

        \OWA\Core\CoreAPI::error( sprintf( 'Cube build: %s for %s; %s is unchanged.', $why, $span['name'], $this->table ) );

        return $why;
    }

    /**
     * One row of a VALUES list: a number bare in a numeric column, other
     * values as literals, NULL as NULL.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     * @return string
     */
    protected function tuple( array $row, array $columns ) {

        $types   = $this->columnTypes();
        $dialect = $this->loader->dialect();
        $out     = [];

        foreach ( $columns as $column ) {

            $value = $row[ $column ] ?? null;

            if ( $value === null ) {

                $out[] = 'NULL';

            } elseif ( self::isNumericType( $types[ $column ]['type'] ?? '' )
                       && preg_match( '/^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$/', (string) $value ) ) {

                $out[] = (string) $value;

            } else {

                $out[] = $dialect->literal( (string) $value );
            }
        }

        return '(' . implode( ', ', $out ) . ')';
    }

    /**
     * Every day the cube holds and its earliest built_at, read once.
     *
     * @return array<int, int>
     */
    protected function days() {

        if ( $this->days === null ) {

            $this->days = [];

            if ( $this->exists() ) {

                foreach ( (array) $this->reader->get_results( sprintf(
                        'SELECT yyyymmdd, MIN(built_at) AS built_at FROM %s GROUP BY yyyymmdd', $this->table ) ) as $row ) {

                    $this->days[ (int) $row['yyyymmdd'] ] = (int) $row['built_at'];
                }

                ksort( $this->days );
            }
        }

        return $this->days;
    }

    /**
     * The Redshift cube's columns in order, with their type and, for text,
     * their length in bytes.
     *
     * @return array<string, array{type: string, bytes: int|null}>
     */
    protected function columnTypes() {

        if ( $this->column_types === null ) {

            $types = [];

            foreach ( (array) $this->reader->get_results( sprintf(
                    'SELECT column_name, data_type, character_maximum_length FROM information_schema.columns '
                  . 'WHERE table_schema = CURRENT_SCHEMA() AND table_name = %s ORDER BY ordinal_position',
                    $this->reader->dialect()->literal( $this->table ) ) ) as $row ) {

                $types[ (string) $row['column_name'] ] = [
                    'type'  => strtolower( (string) $row['data_type'] ),
                    'bytes' => $row['character_maximum_length'] !== null ? (int) $row['character_maximum_length'] : null,
                ];
            }

            if ( ! $types ) {

                return [];
            }

            $this->column_types = $types;
        }

        return $this->column_types;
    }

    /** @return \Aws\S3\S3Client */
    protected function s3() {

        $region = (string) Aws::defaultRegion();
        $args   = Aws::clientArgs( [ 'region' => $region, 'version' => '2006-03-01' ] );

        if ( $this->s3_handler ) {

            $args['handler'] = $this->s3_handler;
        }

        /** @var \Aws\S3\S3Client */
        return Aws::client( \Aws\S3\S3Client::class, $args, $region );
    }

    /**
     * A row as one JSON object: each value a string, a NULL left out.
     *
     * @param array<string, mixed> $row
     * @return string
     */
    protected static function json( array $row ) {

        $object = [];

        foreach ( $row as $column => $value ) {

            if ( $value !== null ) {

                $object[ $column ] = (string) $value;
            }
        }

        return (string) json_encode( (object) $object,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
    }

    /**
     * @param string $type information_schema's data_type
     * @return bool
     */
    protected static function isNumericType( $type ) {

        return in_array( $type, [ 'smallint', 'integer', 'bigint', 'numeric', 'decimal', 'real', 'double precision' ], true );
    }

    /**
     * @param \DateTimeImmutable $from
     * @param \DateTimeImmutable $to
     * @return Span
     */
    protected static function span( \DateTimeImmutable $from, \DateTimeImmutable $to ) {

        return [ 'name' => 'p' . $from->format( 'Ymd' ), 'start' => $from->format( 'Ymd' ), 'less_than' => $to->format( 'Ymd' ) ];
    }

    /**
     * @param int $yyyymmdd
     * @return \DateTimeImmutable
     */
    protected static function date( $yyyymmdd ) {

        $date = \DateTimeImmutable::createFromFormat( '!Ymd', sprintf( '%08d', (int) $yyyymmdd ), new \DateTimeZone( 'UTC' ) );

        if ( ! $date ) {

            throw new \InvalidArgumentException( sprintf( '%s is not a yyyymmdd date.', $yyyymmdd ) );
        }

        return $date;
    }

    /**
     * @param \DateTimeImmutable $day
     * @return \DateTimeImmutable
     */
    protected static function monthStart( \DateTimeImmutable $day ) {

        return $day->setDate( (int) $day->format( 'Y' ), (int) $day->format( 'n' ), 1 );
    }
}
