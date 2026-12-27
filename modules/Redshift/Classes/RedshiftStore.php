<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Module\Base\Classes\Cube\BuildOutput;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Export;
use OWA\Module\Base\Classes\Cube\Store;

/**
 * A Property's cube held in Amazon Redshift, reached through the Data API.
 *
 * The table has the cube's name and columns, typed by RedshiftDialect, sorted
 * by yyyymmdd. The build still runs in the installation's database; load()
 * reads a build output's files (Export): the cube's rows, and the tables its
 * queries read beside it (Cubes::lookupTables()), which are kept here under
 * their own names.
 *
 * SPANS ARE COMPUTED, because Redshift has no partitions. They follow the
 * layout storage-reporting-optimize gives a MySQL cube: a day each for every month the
 * rebuild window (cube_rebuild_window_days) reaches and the month after, and
 * a month each before that, back to the cube's first day. Each span is named
 * as a partition is, p<yyyymmdd> for its first day.
 *
 * BUILT_AT. Every row carries the time its build ran. builtAt() is the
 * earliest built_at over the span's days, read with every other day's in one
 * statement the first time a span is asked about, and kept for the life of
 * this object.
 *
 * LOADING AN OUTPUT is one transaction: DELETE its days, then load its rows,
 * and the same for each lookup table's days. A report reading meanwhile sees
 * the old rows or the new ones, never neither. The rows are loaded
 *
 *   - by COPY from S3, when the AWS page names a bucket and this store has the
 *     IAM role Redshift reads it with: the output's files, uploaded under
 *     <prefix>redshift/ and deleted once loaded or refused;
 *   - else by INSERT, into a load table first, so the swap stays one short
 *     transaction however many statements the rows take.
 *
 * In the files a NULL is a key left out, which COPY loads as NULL; every
 * other value is a JSON string, as AWS advises for numbers that must keep
 * their precision.
 *
 * Text longer than its Redshift column is cut to fit (COPY's TRUNCATECOLUMNS;
 * at a character boundary on the INSERT path, which logs how many): only the
 * 65535-byte columns that MySQL's TEXT, JSON and MEDIUMTEXT become can be
 * reached.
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

    /** @var array<string, true> lookup tables known to exist here */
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

    /**
     * The build's batches (Cube\Batches) over the days the cube holds, back to
     * any coverFrom() day and on through the month after this one. Redshift
     * replaces any range of days, so it has no layout of its own.
     */
    public function spans() {

        $days  = $this->days();
        $today = $this->today !== null ? $this->today : (int) date( 'Ymd' );
        $first = \OWA\Module\Base\Classes\Cube\Batches::dailyFrom( $today );

        if ( $days ) {

            $first = min( $first, (int) min( array_keys( $days ) ) );
        }

        if ( $this->floor !== null ) {

            $first = min( $first, $this->floor );
        }

        // Through the month after this one, and further if the cube holds later days.
        $end = \OWA\Module\Base\Classes\Cube\Batches::monthStartAfter( $today, 2 );

        if ( $days && (int) max( array_keys( $days ) ) >= $end ) {

            $end = \OWA\Module\Base\Classes\Cube\Batches::monthStartAfter( (int) max( array_keys( $days ) ), 1 );
        }

        return \OWA\Module\Base\Classes\Cube\Batches::layout( $first, $end, $today );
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

    /** The output's files: the table is in another database. */
    public function takesTable() {

        return false;
    }

    public function wantsFile() {

        return true;
    }

    public function load( BuildOutput $output ) {

        $span    = $output->span;
        $columns = array_keys( $this->columnTypes() );

        if ( ! $columns ) {

            return $this->failed( $span, 'the Redshift cube has no columns' );
        }

        $datasets = Export::datasets( $output );

        if ( ! $datasets ) {

            return $this->failed( $span, sprintf( 'the files of %s are missing', $output->table() ) );
        }

        $lookups = $this->lookupsReady( (array) ( $datasets['lookups'] ?? [] ) );
        $bucket  = Aws::s3Bucket();
        $loaded  = $bucket !== '' && $this->copy_role !== ''
            ? $this->viaCopy( $output, $datasets, $lookups, $columns, $bucket )
            : $this->viaInsert( $output, $datasets, $lookups, $columns );

        if ( $loaded === self::REPLACED ) {

            // Read again when next asked.
            $this->days = null;
        }

        return $loaded;
    }

    /** Every span is loaded as it comes: nothing is kept for later. */
    public function finish() {

        return self::REPLACED;
    }

    /** Redshift sorts and vacuums on its own: nothing to do yet. */
    public function optimize( array $options, callable $report ) {

        return true;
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
     * Upload the output's files, then DELETE and COPY each dataset's days in
     * one transaction.
     *
     * @param BuildOutput          $output
     * @param array<string, mixed> $datasets from Export::datasets()
     * @param list<array{entity: string, table: string, columns: list<string>, day_column: string, file: string, from: int, less_than: int}> $lookups from lookupsReady()
     * @param list<string>         $columns
     * @param string               $bucket
     * @return string REPLACED, BUSY, or what failed
     */
    protected function viaCopy( BuildOutput $output, array $datasets, array $lookups, array $columns, $bucket ) {

        $span    = $output->span;
        $dialect = $this->loader->dialect();
        $client  = $this->s3();
        $keys    = [];

        $sets = [ [ 'table' => $this->table, 'columns' => $columns, 'day_column' => 'yyyymmdd',
                    'file' => $datasets['cube']['file'], 'from' => (int) $span['start'], 'less_than' => (int) $span['less_than'],
                    'options' => ' TRUNCATECOLUMNS' ] ];

        foreach ( $lookups as $lookup ) {

            $sets[] = $lookup + [ 'options' => '' ];
        }

        try {

            $statements = [];

            foreach ( $sets as $set ) {

                $statements[] = sprintf( 'DELETE FROM %s WHERE %s >= %d AND %s < %d',
                    $set['table'], $set['day_column'], $set['from'], $set['day_column'], $set['less_than'] );

                $path = $output->dir() . $set['file'];

                if ( ! self::hasRows( $path ) ) {

                    continue;
                }

                $key    = Aws::s3Key( self::S3_MODULE, sprintf( '%s/%s-%s', $this->table, $output->key(), $set['file'] ) );
                $keys[] = $key;
                $body   = @fopen( $path, 'rb' );

                if ( $body === false ) {

                    return $this->failed( $span, sprintf( 'reading %s failed', $path ) );
                }

                try {

                    $client->putObject( [ 'Bucket' => $bucket, 'Key' => $key, 'Body' => $body, 'ContentType' => 'application/json' ] );

                } catch ( \Throwable $t ) {

                    return $this->failed( $span, sprintf( 'uploading s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() ) );

                } finally {

                    if ( is_resource( $body ) ) {

                        fclose( $body );
                    }
                }

                $statements[] = sprintf( "COPY %s (%s) FROM %s IAM_ROLE %s FORMAT AS JSON 'auto' GZIP%s",
                    $set['table'], implode( ', ', $set['columns'] ),
                    $dialect->literal( sprintf( 's3://%s/%s', $bucket, $key ) ),
                    $dialect->literal( $this->copy_role ), $set['options'] );
            }

            return $this->swap( $span, $statements ) ? self::REPLACED : $this->loadFailed( $span );

        } finally {

            foreach ( $keys as $key ) {

                try {

                    $client->deleteObject( [ 'Bucket' => $bucket, 'Key' => $key ] );

                } catch ( \Throwable $t ) {

                    \OWA\Core\CoreAPI::notice( sprintf( 'Deleting s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() ) );
                }
            }
        }
    }

    /**
     * INSERT the cube's rows into a load table, then DELETE the days, copy the
     * load table in and drop it, in one transaction; then the lookup tables'
     * days, in another.
     *
     * @param BuildOutput          $output
     * @param array<string, mixed> $datasets from Export::datasets()
     * @param list<array{entity: string, table: string, columns: list<string>, day_column: string, file: string, from: int, less_than: int}> $lookups from lookupsReady()
     * @param list<string>         $columns
     * @return string REPLACED, BUSY, or what failed
     */
    protected function viaInsert( BuildOutput $output, array $datasets, array $lookups, array $columns ) {

        $span   = $output->span;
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
        $rows    = $this->rowsOf( $span, $output->dir() . $datasets['cube']['file'], $columns );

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

        $failed = $refused ? null : $rows->getReturn();

        if ( ! $refused && $failed === null && $values && ! $loader->query( $head . implode( ', ', $values ) ) ) {

            $refused = true;
        }

        if ( $failed !== null || $refused ) {

            $error = $failed ?? $this->loadFailed( $span );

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

        foreach ( $lookups as $lookup ) {

            $this->insertLookup( $output, $lookup );
        }

        return self::REPLACED;
    }

    /**
     * One lookup table's days, by INSERT, in one transaction. A failure is
     * logged and the cube's days stay loaded.
     *
     * @param BuildOutput $output
     * @param array{entity: string, table: string, columns: list<string>, day_column: string, file: string, from: int, less_than: int} $lookup
     * @return void
     */
    protected function insertLookup( BuildOutput $output, array $lookup ) {

        $statements = [ sprintf( 'DELETE FROM %s WHERE %s >= %d AND %s < %d',
            $lookup['table'], $lookup['day_column'], $lookup['from'], $lookup['day_column'], $lookup['less_than'] ) ];
        $head       = sprintf( 'INSERT INTO %s (%s) VALUES ', $lookup['table'], implode( ', ', $lookup['columns'] ) );
        $values     = [];
        $bytes      = 0;

        foreach ( Export::rows( $output->dir() . $lookup['file'] ) as $row ) {

            $tuple = $this->lookupTuple( $row, $lookup['columns'] );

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

            \OWA\Core\CoreAPI::error( sprintf( 'Cube load: copying %s to Redshift for %s failed: %s',
                $lookup['table'], $output->span['name'], count( $statements ) > DataApiDb::MAX_BATCH
                    ? 'too many rows for one transaction' : $this->loader->lastQueryError() ) );
        }
    }

    /**
     * The lookup tables an output brings, each created here if it is not:
     * its entity's columns, every one NOT NULL, distributed to every node and
     * sorted by its day. One that cannot be made is logged and left out.
     *
     * @param list<array<string, mixed>> $lookups datasets.json's lookups
     * @return list<array{entity: string, table: string, columns: list<string>, day_column: string, file: string, from: int, less_than: int}>
     */
    protected function lookupsReady( array $lookups ) {

        $out = [];

        foreach ( $lookups as $lookup ) {

            if ( ! isset( $lookup['entity'], $lookup['day_column'], $lookup['file'], $lookup['from'], $lookup['less_than'] )
                 || ! preg_match( '/^[a-z_]+\.[a-z_]+$/', (string) $lookup['entity'] )
                 || ! preg_match( '/^[a-z_][a-z0-9_]*$/', (string) $lookup['day_column'] ) ) {

                continue;
            }

            $entity = \OWA\Core\CoreAPI::entityFactory( (string) $lookup['entity'] );
            $table  = $entity->getTableName();
            $day    = (string) $lookup['day_column'];

            if ( ! isset( $this->lookups_created[ $table ] ) ) {

                $columns = [];

                try {

                    foreach ( $entity->getColumns() as $name ) {

                        $columns[] = sprintf( '%s %s NOT NULL', $name,
                            RedshiftDialect::columnType( $entity->getColumn( $name )->get( 'data_type' ) ) );
                    }

                } catch ( \InvalidArgumentException $e ) {

                    \OWA\Core\CoreAPI::error( sprintf( 'Cube load: %s cannot be copied to Redshift: %s', $table, $e->getMessage() ) );

                    continue;
                }

                if ( ! $this->loader->query( sprintf( 'CREATE TABLE IF NOT EXISTS %s (%s) DISTSTYLE ALL SORTKEY (%s)',
                        $table, implode( ', ', $columns ), $day ) ) ) {

                    \OWA\Core\CoreAPI::error( sprintf( 'Cube load: creating %s in Redshift failed: %s',
                        $table, $this->loader->lastQueryError() ) );

                    continue;
                }

                $this->lookups_created[ $table ] = true;
            }

            $out[] = [ 'entity' => (string) $lookup['entity'], 'table' => $table, 'columns' => $entity->getColumns(),
                'day_column' => $day, 'file' => (string) $lookup['file'], 'from' => (int) $lookup['from'],
                'less_than' => (int) $lookup['less_than'] ];
        }

        return $out;
    }

    /**
     * One row of a lookup table's VALUES list: a number bare, other values as
     * literals, NULL as NULL.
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
     * Each row of a dataset's file, in the cube's columns, its text cut to
     * fit. The generator returns null once done, or what failed.
     *
     * @param Span         $span
     * @param string       $path
     * @param list<string> $columns
     * @return \Generator<int, array<string, mixed>, mixed, string|null>
     */
    protected function rowsOf( array $span, $path, array $columns ) {

        $types = $this->columnTypes();
        $cut   = 0;

        if ( ! is_file( $path ) ) {

            return $this->failed( $span, sprintf( '%s is missing', $path ) );
        }

        foreach ( Export::rows( $path ) as $line ) {

            $day = (int) ( $line['yyyymmdd'] ?? 0 );

            if ( $day < (int) $span['start'] || $day >= (int) $span['less_than'] ) {

                return $this->failed( $span, sprintf( '%s holds %d, outside its days', $path, $day ) );
            }

            $row = [];

            foreach ( $columns as $column ) {

                $value = $line[ $column ] ?? null;
                $bytes = $types[ $column ]['bytes'] ?? null;

                if ( $value !== null && $bytes !== null && strlen( (string) $value ) > $bytes ) {

                    $value = mb_strcut( (string) $value, 0, $bytes, 'UTF-8' );

                    $cut++;
                }

                $row[ $column ] = $value;
            }

            yield $row;
        }

        if ( $cut ) {

            \OWA\Core\CoreAPI::notice( sprintf( 'Cube load: values in %s longer than their Redshift column, cut to fit: %d.',
                $span['name'], $cut ) );
        }

        return null;
    }

    /**
     * Whether a dataset's file holds a row.
     *
     * @param string $path
     * @return bool
     */
    protected static function hasRows( $path ) {

        foreach ( Export::rows( $path ) as $row ) {

            return true;
        }

        return false;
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

        \OWA\Core\CoreAPI::error( sprintf( 'Cube load: %s for %s; %s is unchanged.', $why, $span['name'], $this->table ) );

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
     * @param string $type information_schema's data_type
     * @return bool
     */
    protected static function isNumericType( $type ) {

        return in_array( $type, [ 'smallint', 'integer', 'bigint', 'numeric', 'decimal', 'real', 'double precision' ], true );
    }
}
