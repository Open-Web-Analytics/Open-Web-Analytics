<?php
namespace OWA\Module\Base\Classes;

/**
 * A SQL dump of OWA's tables, written by OWA itself (cmd=backup).
 *
 * EVERY TABLE UNDER OWA'S PREFIX but the cubes and the 1.x tracking tables,
 * in three groups (TableInventory). The tables an entity of a module present
 * owns are in the group each entity declares (Entity::getBackupGroup()). Data
 * is what tracking writes on every visit: owa_event_raw,
 * owa_visitor_acquisition, and any module's own tracking table, such as page
 * recordings. Application is the rest: configuration, users, Properties and
 * Profiles, goals, settings, notices, the job queue. Other is every table no
 * entity owns: a table a pending update is about to rename (Update076's goal
 * tables, while updates are pending), a removed module's, a retired 1.x table
 * cmd=v1-drop does not drop. scope=all includes it.
 *
 * Not dumped, and listed by skipped(): the cubes and their build tables,
 * rebuilt from owa_event_raw (cmd=storage-reporting-build), whether or not their Property
 * still exists; the 1.x tracking tables (Migration\V1Tables), which
 * cmd=v1-drop removes.
 *
 * THE FILE is plain SQL, gzipped: a header saying what it holds and how to
 * restore it, then each table's SHOW CREATE TABLE and batched INSERTs, then a
 * last line saying it is complete. There is no DROP TABLE: it is for loading
 * into an empty database, and loaded into one that has these tables it stops
 * at the first CREATE TABLE. It is written as <name>.part, mode 0600 (it holds
 * users and their credentials), and renamed when complete, so a file with the
 * final name is a whole one.
 *
 * READS, on a connection of its own (CoreAPI::dbFactory()), a page of PAGE
 * rows at a time in primary key order, each page one unbuffered SELECT: the
 * rows stream from the server and are never held in PHP. Application tables
 * are read in one consistent snapshot, so they agree with each other. Data
 * tables are read outside a transaction: a snapshot open for the length of an
 * owa_event_raw dump would hold its metadata lock that long, and a partition
 * change queued behind it would stop ingest. So the data dump holds each row
 * once, as it was when its page was read, and rows tracked while it runs may
 * or may not be in it. Other tables are read outside a transaction too: no
 * code writes them, and they can be large. Integer keys and values are
 * written as integer literals: a quoted one is compared as a double, which
 * cannot hold a BIGINT key exactly.
 */
class Backup {

    const APPLICATION = \OWA\Core\Entity::BACKUP_APPLICATION;
    const DATA        = \OWA\Core\Entity::BACKUP_DATA;
    const OTHER       = 'other';
    const ALL         = 'all';

    /** The scope= values, and the groups each dumps. */
    const SCOPES = [
        self::APPLICATION => [ self::APPLICATION ],
        self::DATA        => [ self::DATA ],
        self::ALL         => [ self::APPLICATION, self::DATA, self::OTHER ],
    ];

    /** The groups never dumped, in skipped(). */
    const CUBE = TableInventory::CUBE;
    const V1   = TableInventory::V1;

    /** The file's format, in its header. */
    const FORMAT = 1;

    /**
     * Rows streamed per SELECT. Large enough that round trips do not dominate,
     * small enough that a page holds the table's metadata lock for a second
     * or two (1.7 s for owa_event_raw on a db.t4g.small): a partition change
     * waiting on a lock held for the whole dump would stop ingest queued
     * behind it.
     */
    const PAGE = 50000;

    /** An INSERT is ended once its text is this long. */
    const INSERT_BYTES = 1048576;

    /** The last line of a complete file. */
    const COMPLETE = '-- Backup complete.';

    /** @var TableInventory */
    private $inventory;

    /** @var \OWA\Core\Db|null the connection the rows are read on, opened by write() */
    private $reader = null;

    /** @var int rows per SELECT; a test sets fewer */
    public $page = self::PAGE;

    /** @var callable(string): void|null told each table as it is done */
    public $progress = null;

    /**
     * @param \OWA\Core\Db               $db
     * @param string                     $prefix the tables' prefix; a test names its own
     * @param array<string, string>|null $owned  in place of TableInventory::owned(), for a test
     */
    public function __construct( $db, $prefix = \OWA\Core\Entity::TABLE_PREFIX, $owned = null ) {

        $this->inventory = new TableInventory( $db, $prefix, $owned );
    }

    /**
     * The tables present that a backup dumps, by group, sorted.
     *
     * @return array{application: list<string>, data: list<string>, other: list<string>}
     */
    public function tables() {

        $all = $this->classify();

        return [ self::APPLICATION => $all[ self::APPLICATION ], self::DATA => $all[ self::DATA ], self::OTHER => $all[ self::OTHER ] ];
    }

    /**
     * The tables present that a backup never dumps, sorted: the cubes and
     * their build tables, whether or not their Property exists, and the 1.x
     * tracking tables.
     *
     * @return array{cube: list<string>, v1: list<string>}
     */
    public function skipped() {

        $all = $this->classify();

        return [ self::CUBE => $all[ self::CUBE ], self::V1 => $all[ self::V1 ] ];
    }

    /**
     * The inventory's groups, with every cube under CUBE: a cube with no
     * Property is OLD to cmd=tables-cleanup, and is still rebuilt from raw
     * rather than dumped.
     *
     * @return array{application: list<string>, data: list<string>, other: list<string>, cube: list<string>, v1: list<string>}
     */
    private function classify() {

        $all   = $this->inventory->classify();
        $cubes = array_values( array_filter( $all[ TableInventory::OLD ], [ $this->inventory, 'isCube' ] ) );
        $cube  = array_merge( $all[ TableInventory::CUBE ], $cubes );

        sort( $cube );

        return [
            self::APPLICATION => $all[ TableInventory::APPLICATION ],
            self::DATA        => $all[ TableInventory::DATA ],
            self::OTHER       => array_values( array_diff( $all[ TableInventory::OLD ], $cubes ) ),
            self::CUBE        => $cube,
            self::V1          => $all[ TableInventory::V1 ],
        ];
    }

    /**
     * Why a directory cannot hold backups, or null when it can.
     *
     * It must exist, be writable and lie outside OWA's own directories
     * (owaDirs()): the OWA directory, owa-data/ included, and public_path
     * when it is set elsewhere. The web root is not looked for.
     *
     * @param  string       $dir
     * @param  list<string> $owa      OWA's directories, owaDirs()
     * @param  bool         $writable whether to require it writable by this process; System
     *                                Health does not, since the web server is not who writes
     * @return string|null
     */
    public static function dirProblem( $dir, array $owa, $writable = true ) {

        $dir = (string) $dir;

        if ( $dir === '' ) {

            return \OWA\Core\CoreAPI::t( 'No backup directory: pass dir=<path> or define OWA_BACKUP_DIR in owa-config.php.' );
        }

        $real = realpath( $dir );

        if ( $real === false || ! is_dir( $real ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( 'The backup directory %s does not exist.' ), $dir );
        }

        foreach ( $owa as $root ) {

            $root = $root !== '' ? realpath( $root ) : false;

            if ( $root !== false && ( $real === $root || str_starts_with( $real . '/', rtrim( $root, '/' ) . '/' ) ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( 'The backup directory %s is inside OWA\'s directory %s. Use a directory outside it.' ), $dir, $root );
            }
        }

        if ( $writable && ! is_writable( $real ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( 'The backup directory %s is not writable.' ), $dir );
        }

        return null;
    }

    /**
     * OWA's own directories, for dirProblem(): the OWA directory, and
     * public_path when it is set.
     *
     * @return list<string>
     */
    public static function owaDirs() {

        $public = (string) \OWA\Core\CoreAPI::getSetting( 'base', 'public_path' );

        return array_values( array_filter( [ \OWA\Core\Env::root(), $public ] ) );
    }

    /**
     * Dump a scope's tables into a new file in $dir.
     *
     * @param  string               $scope  a SCOPES key
     * @param  string               $dir    checked with dirProblem() first
     * @param  array<string, mixed> $about  header lines: label => value
     * @return array{file: string, tables: array<string, int>}
     * @throws \RuntimeException when a table cannot be read or the file written; no file is left
     */
    public function write( $scope, $dir, array $about = [] ) {

        if ( ! isset( self::SCOPES[ $scope ] ) ) {

            throw new \InvalidArgumentException( sprintf( 'scope is one of %s', implode( ', ', array_keys( self::SCOPES ) ) ) );
        }

        $groups = $this->tables();
        $file   = rtrim( (string) realpath( $dir ), '/' ) . '/' . sprintf( 'owa-%s-%s-%s.sql.gz',
            preg_replace( '/[^A-Za-z0-9.]+/', '-', \OWA\Core\Env::version() ), gmdate( 'Ymd-His' ), $scope );
        $part   = $file . '.part';

        $umask = umask( 0077 );
        $gz    = @fopen( $part, 'xb' );
        umask( $umask );

        if ( $gz === false ) {

            throw new \RuntimeException( sprintf( 'Could not create %s.', $part ) );
        }

        chmod( $part, 0600 );

        // gzip: zlib's window 31 writes the gzip header and trailer.
        if ( ! stream_filter_append( $gz, 'zlib.deflate', STREAM_FILTER_WRITE, [ 'level' => 6, 'window' => 31 ] ) ) {

            fclose( $gz );
            @unlink( $part );

            throw new \RuntimeException( 'PHP\'s zlib extension is needed to write a backup.' );
        }

        $counts = [];

        try {

            // A connection of its own: an unbuffered SELECT leaves its
            // connection unusable until every row is read, and the snapshot
            // has to be on the connection that reads.
            $this->reader = \OWA\Core\CoreAPI::dbFactory( false ) ?: null;

            if ( ! $this->reader || ! $this->reader->connect() ) {

                throw new \RuntimeException( 'Could not open a second database connection to read the tables on.' );
            }

            $tables = [];

            foreach ( self::SCOPES[ $scope ] as $group ) {

                $tables = array_merge( $tables, $groups[ $group ] );
            }

            $preamble = $this->reader->dumpPreamble();

            $this->put( $gz, $this->header( $scope, $tables, $about ) . $preamble['before'] . "\n" );

            $this->reader->withDumpSession( function () use ( $gz, $groups, $scope, &$counts ) {

                foreach ( self::SCOPES[ $scope ] as $group ) {

                    $dump = function () use ( $gz, $groups, $group, &$counts ) {

                        foreach ( $groups[ $group ] as $table ) {

                            $counts[ $table ] = $this->dumpTable( $gz, $table );

                            if ( $this->progress ) {

                                ( $this->progress )( sprintf( '%-40s %12s rows', $table, number_format( $counts[ $table ] ) ) );
                            }
                        }
                    };

                    if ( $group === self::APPLICATION ) {

                        $this->reader->withConsistentSnapshot( $dump );

                    } else {

                        $dump();
                    }
                }
            } );

            $this->put( $gz, $preamble['after']
                . sprintf( "%s %d tables, %d rows.\n", self::COMPLETE, count( $counts ), array_sum( $counts ) ) );

            if ( ! fclose( $gz ) ) {

                $gz = false;

                throw new \RuntimeException( sprintf( 'Could not finish writing %s.', $part ) );
            }

            $gz = false;

            if ( ! self::isComplete( $part ) ) {

                throw new \RuntimeException( sprintf( '%s did not read back whole; the disk may be full.', $part ) );
            }

            if ( ! rename( $part, $file ) ) {

                throw new \RuntimeException( sprintf( 'Could not rename %s to %s.', $part, $file ) );
            }

        } catch ( \Throwable $e ) {

            if ( $gz !== false ) {

                fclose( $gz );
            }

            @unlink( $part );

            throw $e instanceof \RuntimeException ? $e : new \RuntimeException( $e->getMessage(), 0, $e );

        } finally {

            if ( $this->reader ) {

                $this->reader->close();
                $this->reader = null;
            }
        }

        return [ 'file' => $file, 'tables' => $counts ];
    }

    /**
     * Whether a backup file decompresses to its end and ends with the
     * COMPLETE line. A write into a full disk can be reported as whole by the
     * compressing stream, so the file is read back rather than trusted.
     *
     * @param  string $file
     * @return bool
     */
    public static function isComplete( $file ) {

        $gz = @gzopen( (string) $file, 'rb' );

        if ( $gz === false ) {

            return false;
        }

        $tail = '';

        while ( ! gzeof( $gz ) ) {

            $chunk = gzread( $gz, 1048576 );

            if ( $chunk === false ) {

                gzclose( $gz );

                return false;
            }

            $tail = substr( $tail . $chunk, -512 );
        }

        gzclose( $gz );

        return (bool) preg_match( '/(^|\n)' . preg_quote( self::COMPLETE, '/' ) . ' [^\n]*\n\z/', $tail );
    }

    /**
     * What the file holds and how it is restored, as SQL comments.
     *
     * @param  string               $scope
     * @param  list<string>         $tables
     * @param  array<string, mixed> $about
     * @return string
     */
    private function header( $scope, array $tables, array $about ) {

        $lines = [
            sprintf( 'Open Web Analytics backup, format %d: the %s tables.', self::FORMAT,
                $scope === self::ALL ? 'application, data and other' : $scope ),
            sprintf( 'OWA %s, written %s UTC.', \OWA\Core\Env::version(), gmdate( 'Y-m-d H:i:s' ) ),
        ];

        foreach ( $about as $label => $value ) {

            $lines[] = sprintf( '%s: %s', $label, is_scalar( $value ) ? (string) $value : (string) json_encode( $value ) );
        }

        $lines[] = 'Tables: ' . implode( ', ', $tables );
        $lines[] = '';
        $lines[] = 'OWA never applies this file. To restore:';
        $lines[] = '  1. Load it into an EMPTY database: gunzip -c <file> | mysql <database>';
        $lines[] = '     It has no DROP TABLE, so loaded where these tables exist it stops at the first.';
        $lines[] = '     All tables: point OWA_DB_NAME in owa-config.php at that database.';
        $lines[] = '     Application or data only: move its tables into OWA\'s database in one statement,';
        $lines[] = '     RENAME TABLE scratch.owa_x TO owa.owa_x, ... (rename OWA\'s own away first).';
        $lines[] = '  2. Run the OWA release this backup came from (above): the schema in it is that release\'s.';
        $lines[] = '  3. php cli.php cmd=storage-reporting-build from=<first day of data>';
        $lines[] = '  4. php cli.php cmd=publish-trackers';

        return '-- ' . implode( "\n-- ", $lines ) . "\n\n";
    }

    /**
     * One table's CREATE TABLE and rows, read on $this->reader.
     *
     * Rows are streamed, a page at a time in primary key order: each page is
     * one unbuffered SELECT, so the rows are never held in memory and the
     * table's metadata lock is held only while that page is read, not for
     * the whole dump.
     *
     * @param  resource $gz
     * @param  string   $table
     * @return int rows written
     */
    private function dumpTable( $gz, $table ) {

        $db     = $this->reader;
        $create = $db->createTableStatement( $table );

        if ( $create === null ) {

            throw new \RuntimeException( sprintf( 'Could not read the definition of %s.', $table ) );
        }

        $this->put( $gz, sprintf( "-- %s\n%s;\n", $table, $create ) );

        $columns = $db->copyableColumns( $table );
        $key     = $db->primaryKeyColumns( $table );

        if ( ! $columns ) {

            throw new \RuntimeException( sprintf( 'Could not read the columns of %s.', $table ) );
        }

        $names  = implode( ', ', array_map( static fn ( $c ) => '`' . $c . '`', array_keys( $columns ) ) );
        $order  = implode( ', ', array_map( static fn ( $c ) => '`' . $c . '`', $key ?: array_keys( $columns ) ) );
        $insert = sprintf( 'INSERT INTO `%s` (%s) VALUES ', $table, $names );
        $rows   = 0;
        $after  = null;
        $offset = 0;
        $tuples = '';

        do {

            $sql = sprintf( 'SELECT %s FROM `%s`%s ORDER BY %s LIMIT %d%s', $names, $table,
                $key && $after !== null ? $this->after( $key, $after, $columns ) : '', $order,
                $this->page, $key ? '' : ' OFFSET ' . $offset );

            $errors = $db->queryErrorCount();
            $read   = 0;

            foreach ( $db->get_unbuffered_iterator( $sql ) as $row ) {

                $tuples .= ( $tuples === '' ? '' : ',' ) . $this->tuple( $row, $columns );
                $read++;

                if ( strlen( $tuples ) >= self::INSERT_BYTES ) {

                    $this->put( $gz, $insert . $tuples . ";\n" );
                    $tuples = '';
                }

                if ( $key ) {

                    $after = array_map( static fn ( $c ) => $row[ $c ], $key );
                }
            }

            if ( $db->queryErrorCount() !== $errors ) {

                throw new \RuntimeException( sprintf( 'Reading %s failed: %s', $table, $db->lastQueryError() ) );
            }

            $rows   += $read;
            $offset += $this->page;

        } while ( $read === $this->page );

        if ( $tuples !== '' ) {

            $this->put( $gz, $insert . $tuples . ";\n" );
        }

        $this->put( $gz, "\n" );

        return $rows;
    }

    /**
     * The rows after $last in key order, spelled out rather than as a row
     * comparison, which not every server reads as a range on the key.
     *
     * @param  list<string>          $key
     * @param  list<string|null>     $last
     * @param  array<string, string> $columns as copyableColumns() describes them
     * @return string the WHERE clause
     */
    private function after( array $key, array $last, array $columns ) {

        $or = [];

        foreach ( $key as $i => $column ) {

            $and = [];

            for ( $j = 0; $j < $i; $j++ ) {

                $and[] = sprintf( '`%s` = %s', $key[ $j ], $this->literal( $last[ $j ], $columns[ $key[ $j ] ] ?? 'text' ) );
            }

            $and[] = sprintf( '`%s` > %s', $column, $this->literal( $last[ $i ], $columns[ $column ] ?? 'text' ) );
            $or[]  = '(' . implode( ' AND ', $and ) . ')';
        }

        return ' WHERE ' . implode( ' OR ', $or );
    }

    /**
     * One row as a VALUES tuple.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string> $columns
     * @return string
     */
    private function tuple( array $row, array $columns ) {

        $values = [];

        foreach ( $columns as $column => $kind ) {

            $values[] = $this->literal( $row[ $column ] ?? null, $kind );
        }

        return '(' . implode( ',', $values ) . ')';
    }

    /**
     * A value as SQL: NULL, a hex literal for bytes, a bare integer for an
     * integer column, otherwise a quoted string escaped by the connection.
     *
     * @param  mixed  $v
     * @param  string $kind binary, integer or text
     * @return string
     */
    private function literal( $v, $kind ) {

        if ( $v === null ) {

            return 'NULL';
        }

        $v = (string) $v;

        if ( $kind === 'binary' ) {

            return $v === '' ? "''" : '0x' . bin2hex( $v );
        }

        if ( $kind === 'integer' && preg_match( '/^-?[0-9]+$/', $v ) ) {

            return $v;
        }

        return "'" . $this->reader->prepare( $v ) . "'";
    }

    /**
     * @param  resource $gz
     * @param  string   $text
     * @return void
     */
    private function put( $gz, $text ) {

        if ( fwrite( $gz, $text ) !== strlen( $text ) ) {

            throw new \RuntimeException( 'Writing the backup failed; the disk may be full.' );
        }
    }
}
