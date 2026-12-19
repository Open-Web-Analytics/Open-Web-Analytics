<?php
namespace OWA\Core\Db;

// The MySQL DDL vocabulary and schema introspection now live in the
// MysqlDialect trait, shared with the PDO driver. `use` below is what defines
// the OWA_DTD_* / OWA_SQL_* constants -- they are dialect, not transport.

/**
 * A row: column => value, every value a string or NULL.
 *
 * @phpstan-type Row array<string, string|null>
 * @phpstan-import-type Bindings from \OWA\Core\Db
 */
class Mysql extends \OWA\Core\Db {

    use MysqlDialect;

    /**
     * A connect attempt has already failed and must not be repeated.
     *
     * Releasing the dead handle on failure is what stops it being mistaken for
     * a connection -- but it also makes `! $this->connection` true again, so
     * without this every query would re-dial a database that is down, and every
     * attempt raises its own warning. Cleared by close(), so an explicit
     * reconnect is still possible.
     *
     * @var bool
     */
    protected $connect_failed = false;

    /**
     * @return bool
     */
    public function connect() {

        if ( $this->connect_failed ) {

            return false;
        }

        if ( ! $this->connection ) {

            // make a persistent connection if need be.
            if ( $this->getConnectionParam('persistant') ) {

                $host = 'p:' . $this->getConnectionParam('host');

            } else {

                $host = $this->getConnectionParam('host');
            }

            if ($this->getConnectionParam('port')) {
                $port = $this->getConnectionParam('port');
            } else {
                $port = 3306;
            }
            
            $socket = null;
            $client_flags = defined( 'OWA_MYSQL_CLIENT_FLAGS' ) ? OWA_MYSQL_CLIENT_FLAGS : 0;
            
            /*
             * Set the MySQLi error reporting off.
             * This is needed due to the default value change from `MYSQLI_REPORT_OFF`
             * to `MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT` in PHP 8.1.
             */
            mysqli_report( MYSQLI_REPORT_OFF );
            
            $this->connection = mysqli_init();


            // A FAILED CONNECT IS NOT A CONNECTION.
            //
            // mysqli_init() always returns an object, so `$this->connection` is truthy
            // whether or not the connect below succeeds. mysqli_set_charset() on a handle
            // that never connected raises "mysqli object is not fully initialized" in
            // PHP 8 -- an Error, not an Exception, so query()'s catch does not see it, and
            // a refused connection would take out the whole request.
            //
            // So the return value decides, and the dead handle is released before anything
            // can touch it.
            $connected = mysqli_real_connect(
                $this->connection,
                $host,
                $this->getConnectionParam('user'),
                $this->getConnectionParam('password'),
                $this->getConnectionParam('name'),
                $port,
                $socket,
                $client_flags
            );

            if ( ! $connected ) {

                $this->connection = null;
                $this->connection_status = false;
                $this->connect_failed = true;

                $this->connectFailed();

                return false;
            }

            // Explicitly set the character set, from the same constant the
            // schema is built with. The connection encoding is the binding
            // constraint of the two -- a four-byte character is mangled in
            // transit by a three-byte connection however the column is
            // declared -- so these must not be allowed to drift apart.
            $encoding = $this->connectionCharacterEncoding();

            mysqli_set_charset($this->connection, $encoding );

            // Session sql_mode. Historically a hardcoded "" here, which disables
            // strict mode; now sourced from the dialect so it can be raised per
            // install or per test run. See MysqlDialect::sessionSqlMode().
            $mode = $this->sessionSqlMode();

            if ( $mode !== null ) {

                $this->query( 'SET SESSION sql_mode = ?', [ (string) $mode ] );
            }

        }

        if ( ! $this->connection ) {

            $this->connectFailed();
            $this->connection_status = false;
            return false;

        } else {

            $this->connection_status = true;
            return true;
        }
    }


    /**
     * Database Query
     *
     * @param     string $sql
     * @param     Bindings $params
     * @return    \mysqli_result|bool  true for a statement with no result set
     * @access     public
     *
     */
    public function query( $sql, array $params = [] ) {
  
          if ( $this->connection_status == false) {

              $connected = $this->connect();

                // Without a connection there is nothing to run the query
                // against, and every mysqli_* call below would raise on the
                // released handle. Report it the way a failed query reports
                // itself, so callers that already handle a falsy result --
                // get_row() and get_results() both do -- degrade rather than
                // die.
                if ( ! $connected ) {

                    $this->new_result = false;

                    return false;
                }
          }
  
        $this->e->debug(sprintf('Query: %s', $sql));

        $this->num_queries++;

        $this->result = [];

        $this->new_result = '';

        if ( ! empty( $this->new_result ) ) {

            mysqli_free_result($this->new_result);
        }

        // A bound statement's count is only cleared when someone reads it, so
        // one nobody read would otherwise be reported for the NEXT statement --
        // an unbound DELETE after a bound INSERT answered the INSERT's 1.
        $this->rows_affected = null;

       try {
        $result = $params
              ? $this->executeBound( $sql, $params )
              : @mysqli_query( $this->connection, $sql );
    
            // Log Errors. A bound statement's error is on the statement, not
            // the connection, and executeBound() logs it before closing the
            // statement; only an unbound query is checked here.

            if ( ! $params && mysqli_errno( $this->connection ) ) {

                $errno = mysqli_errno( $this->connection );

                $this->logQueryError(
                    sprintf( '(%s) %s', $errno, mysqli_error( $this->connection ) ),
                    $sql,
                    self::isConstraintErrno( $errno )
                );
            }
    
        } catch(\Exception $e) {
            $result = false;
           $this->e->debug(
                    sprintf(
                        'An exception occurred while running the database query. Exception: %s. Query: %s',
                         htmlspecialchars($e->getMessage()),
                        $sql
                    )
                );
        }
        // A statement that fails affects no rows: getAffectedRows() must not
        // answer the connection's count from an earlier statement for it.
        if ( $result === false ) {

            $this->rows_affected = 0;
        }

        $this->new_result = $result;

        return $this->new_result;
    }

    /**
     * @return void
     */
    public function close() {

        // mysqli_close() on a handle that is already closed raises an Error in
        // PHP 8, and @ cannot suppress an Error. Db::__destruct() closes when
        // isConnectionEstablished() is still true, so without clearing both of
        // these here an explicit close() followed by shutdown closes twice and
        // the second one is an uncaught fatal -- which also makes the process
        // exit 255 after it has done its work correctly.
        if ( $this->connection instanceof \mysqli ) {

            @mysqli_close( $this->connection );
        }

        $this->connection        = null;
        $this->connection_status = false;

        // An explicit close is a deliberate reset, so a later connect() may try
        // again -- unlike the per-query retries connect() refuses.
        $this->connect_failed    = false;
    }

    /**
     * The result set ONE ROW AT A TIME, as a generator.
     *
     * See the PDO driver for why this exists. Rows go through stringifyRow()
     * exactly as get_results() sends them, so a caller that switches between
     * the two sees the same values -- mysqlnd hands back native types where
     * the rest of OWA expects strings.
     *
     * @param  string $sql
     * @param  Bindings $params
     * @return \Generator<int, Row, mixed, void>
     */
    public function get_result_iterator( $sql, array $params = [] ) {

        if ( $sql ) {

            $this->query( $sql, $params );
        }

        if ( ! $this->new_result ) {

            return;
        }

        while ( $row = mysqli_fetch_assoc( $this->new_result ) ) {

            yield $this->stringifyRow( $row );
        }
    }

    /**
     * The rows streamed from the server (MYSQLI_USE_RESULT): see
     * Db::get_unbuffered_iterator(). An error while reading is checked once
     * the rows stop, since mysqli_fetch_assoc() answers null for it as for
     * the end.
     *
     * @param  string $sql
     * @return \Generator<int, Row, mixed, void>
     */
    public function get_unbuffered_iterator( $sql ) {

        if ( ! $this->connection_status && ! $this->connect() ) {

            return;
        }

        $this->e->debug( sprintf( 'Query (unbuffered): %s', $sql ) );
        $this->num_queries++;

        $result = @mysqli_query( $this->connection, $sql, MYSQLI_USE_RESULT );

        if ( ! $result instanceof \mysqli_result ) {

            $this->logQueryError( sprintf( '(%s) %s', mysqli_errno( $this->connection ), mysqli_error( $this->connection ) ), $sql );

            return;
        }

        try {

            while ( $row = mysqli_fetch_assoc( $result ) ) {

                yield $this->stringifyRow( $row );
            }

            if ( mysqli_errno( $this->connection ) ) {

                $this->logQueryError( sprintf( '(%s) %s', mysqli_errno( $this->connection ), mysqli_error( $this->connection ) ), $sql );
            }

        } finally {

            mysqli_free_result( $result );
        }
    }

    /**
     * Fetch result set array
     *
     * Null, not an empty array, when there is nothing to return -- no rows, or
     * a query that failed. Callers test `=== null`.
     *
     * @param     string $sql
     * @param     Bindings $params
     * @return     list<Row>|null
     * @access  public
     */
    public function get_results( $sql, array $params = [] ) {

        if ( $sql ) {

            $this->query($sql, $params);
        }

        if (!$this->new_result) {
            return null;
        }

        while ( $row = mysqli_fetch_assoc( $this->new_result ) ) {

            array_push( $this->result, $this->stringifyRow( $row ) );

        }

        if ( $this->result ) {

            return $this->result;

        } else {

            return null;
        }
    }

    /**
     * Fetch Single Row
     *
     * Null when the query returns no row -- and also when it fails, since a
     * failed query has no row either. query() returns false in that case, which
     * mysqli_fetch_assoc() refuses, so a failure raised a TypeError rather than
     * reporting itself as no result. Every caller already tests the return
     * value, because "no row" has always been a normal answer.
     *
     * @param string $sql
     * @param Bindings $params
     * @return Row|null
     */
    public function get_row($sql, array $params = []) {

        $result = $this->query($sql, $params);

        if ( ! $result || ! ( $this->new_result instanceof \mysqli_result ) ) {

            return null;
        }

        return $this->stringifyRow( mysqli_fetch_assoc($this->new_result) );
    }

    /**
     * Return a fetched row with its values as strings.
     *
     * mysqli is inconsistent with itself: mysqli_query() yields strings, while a
     * PREPARED statement fetched via mysqli_stmt_get_result() yields native PHP
     * types under mysqlnd -- '0' becomes 0 -- which would break === comparisons
     * across the codebase and change the REST API's JSON.
     *
     * MYSQLI_OPT_INT_AND_FLOAT_NATIVE is the documented switch for this and has
     * NO EFFECT here (mysqlnd 8.2, set before real_connect), so the coercion is
     * explicit. PDO's ATTR_STRINGIFY_FETCHES does the same job on the other
     * driver, and DbDriverSqlParityTest compares the two drivers' rows.
     *
     * NULL IS PRESERVED. A blanket (string) cast turns NULL into '', which is a
     * different value -- OWA stores real NULLs and distinguishes them from empty
     * strings.
     *
     * @param  array<string, int|float|string|null>|false|null $row  as mysqli fetched it
     * @return Row|false|null  a non-array as it came
     */
    protected function stringifyRow( $row ) {

        if ( ! is_array( $row ) ) {

            return $row;
        }

        foreach ( $row as $k => $v ) {

            if ( $v !== null && ! is_string( $v ) && ! is_array( $v ) ) {

                $row[ $k ] = (string) $v;
            }
        }

        return $row;
    }


    /**
     * Prepares and escapes string
     *
     * SQL-injection safety here is provided by mysqli_real_escape_string on
     * the live connection. Do NOT layer value-content filters (comma/paren
     * stripping, keyword removal) on top: this method is invoked for every
     * bound value, including serialized configuration blobs, and mutating
     * the byte content would silently corrupt length-prefixed data
     * (serialize(), JSON, etc.).
     *
     * Value-content sanitization for untrusted request fields belongs at
     * the request-container / controller layer, not here.
     *
     * @param string|null $string
     * @return string|null  null for null
     */
    public function prepare( $string ) {
        if(is_null($string)){
            return $string;
        }
        if ($this->connection_status == false) {
              $this->connect();
          }

        return mysqli_real_escape_string( $this->connection, $string );

    }

    /**
     * Whether a mysqli error number means a key or foreign key stopped the
     * statement. mysqli reports the vendor code only: 1062 duplicate entry,
     * 1451/1452 foreign key -- the class SQLSTATE 23000 covers for PDO.
     *
     * @param  int|string $errno
     * @return bool
     */
    protected static function isConstraintErrno( $errno ) {

        return in_array( (int) $errno, [ 1062, 1451, 1452 ], true );
    }

    /**
     * Log a bound statement mysqli refused, from the error it reported.
     *
     * @param  int    $errno
     * @param  string $error
     * @param  string $sql
     * @return void
     */
    protected function logBoundRefusal( $errno, $error, $sql ) {

        $this->logQueryError(
            $errno ? sprintf( '(%s) %s', $errno, $error ) : 'mysqli refused the statement without an error number',
            $sql,
            self::isConstraintErrno( $errno )
        );
    }

    /**
     * Run a statement with bound parameters.
     *
     * mysqli's binding is more awkward than PDO's: one type STRING covering all
     * parameters, and bind_param() takes its arguments BY REFERENCE, so values
     * must be held in a real array and spread -- passing expressions is a fatal.
     *
     * Returns what mysqli_query() would: a mysqli_result for a SELECT, true for
     * a statement with no result set, false on failure. get_results() and
     * get_row() then behave identically whether or not parameters were used.
     *
     * LOGS ITS OWN FAILURES. A prepared statement's error is on the statement,
     * not the connection, and is gone once the statement is closed, so query()
     * cannot see it afterwards -- and every entity create() and update() is a
     * bound statement.
     *
     * @param  string $sql
     * @param  Bindings $params
     * @return \mysqli_result|bool
     */
    protected function executeBound( $sql, array $params ) {

        $statement = @mysqli_prepare( $this->connection, $sql );

        if ( ! $statement ) {

            $this->logBoundRefusal( mysqli_errno( $this->connection ), mysqli_error( $this->connection ), $sql );

            return false;
        }

        $types  = '';
        $values = [];

        foreach ( $params as $value ) {

            if ( is_int( $value ) || is_bool( $value ) ) {

                $types .= 'i';
                $values[] = (int) $value;

            } elseif ( is_float( $value ) ) {

                $types .= 'd';
                $values[] = $value;

            } else {

                // Null included: mysqli sends a typed NULL for a null bound as
                // 's', which keeps it a NULL rather than an empty string.
                $types .= 's';
                $values[] = $value;
            }
        }

        // Spread from a variable: bind_param takes references.
        if ( ! @mysqli_stmt_bind_param( $statement, $types, ...$values ) ) {

            $this->logBoundRefusal( mysqli_stmt_errno( $statement ), mysqli_stmt_error( $statement ), $sql );

            @mysqli_stmt_close( $statement );

            return false;
        }

        if ( ! @mysqli_stmt_execute( $statement ) ) {

            $this->logBoundRefusal( mysqli_stmt_errno( $statement ), mysqli_stmt_error( $statement ), $sql );

            @mysqli_stmt_close( $statement );

            return false;
        }

        $result = @mysqli_stmt_get_result( $statement );

        if ( $result === false ) {

            // No result set (INSERT/UPDATE/DELETE). Affected rows must be read
            // BEFORE the statement is closed, or getAffectedRows() reports on a
            // dead handle.
            $this->rows_affected = mysqli_stmt_affected_rows( $statement );

            @mysqli_stmt_close( $statement );

            return true;
        }

        @mysqli_stmt_close( $statement );

        return $result;
    }

    /**
     * @return int|string  a string past PHP_INT_MAX
     */
    public function getAffectedRows() {

        // A bound statement's affected-row count is captured at execute time
        // (see executeBound) because the statement handle is closed immediately;
        // mysqli_affected_rows() on the CONNECTION does not report it.
        if ( $this->rows_affected !== null ) {

            $affected = $this->rows_affected;
            $this->rows_affected = null;

            return $affected;
        }

        // mysqli_affected_rows() has required the connection arg since PHP 8.0.
        return mysqli_affected_rows( $this->connection );
    }
}
