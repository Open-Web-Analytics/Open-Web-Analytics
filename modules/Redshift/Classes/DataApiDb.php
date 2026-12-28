<?php

namespace OWA\Module\Redshift\Classes;

/**
 * A connection to Redshift through the Redshift Data API, in RedshiftDialect.
 *
 * The Data API is HTTPS: a statement is submitted (ExecuteStatement), polled
 * until it finishes (DescribeStatement), and its rows are read in pages
 * (GetStatementResult). No database driver is needed on the host and no port
 * is opened to the warehouse; the AWS credentials (Core\Aws) are the login.
 *
 * WHERE: a Serverless workgroup or a provisioned cluster, one of them, and a
 * database. With a SecretArn the login is that Secrets Manager secret; without
 * one, a cluster logs in as DbUser through temporary credentials, and a
 * workgroup as the IAM identity of the AWS credentials.
 *
 * PLACEHOLDERS. OWA's SQL carries positional `?`. The Data API binds names
 * only, so each `?` outside a quoted string becomes :p1, :p2, ... in order.
 * The Data API can bind neither NULL (it reads it as the text 'NULL') nor the
 * empty string (a zero-length value fails the statement), so those two are
 * written into the SQL as NULL and ''. Every other value travels bound, as
 * text, and Redshift converts it to the type its place in the statement needs.
 *
 * ROWS are what every OWA driver returns: column => string, or null. The
 * Data API answers each cell as a typed field and each column's name folded
 * to lower case; ResultColumns gives the names back their spelling in the SQL.
 *
 * TIME. A statement is polled until it finishes, for at most DEFAULT_SECONDS,
 * or the seconds withSelectTimeLimit() gives; past that it is cancelled and
 * the query fails.
 *
 * Each query() runs in its own transaction. batch() runs up to MAX_BATCH
 * statements as one (BatchExecuteStatement): all of them, or none. There is no
 * transaction across calls, so beginTransaction() throws.
 *
 * @phpstan-import-type Row from \OWA\Core\Db
 * @phpstan-import-type Bindings from \OWA\Core\Db
 */
class DataApiDb extends \OWA\Core\Db {

    /** The SDK's version string for the Data API. */
    const API_VERSION = '2019-12-20';

    /** How long a statement may run, in seconds, outside withSelectTimeLimit(). */
    const DEFAULT_SECONDS = 60;

    /** The Data API refuses a statement longer than 200 KB. */
    const MAX_SQL_BYTES = 204800;

    /** The first wait between polls, in seconds; it doubles up to MAX_POLL_SECONDS. */
    const FIRST_POLL_SECONDS = 0.05;

    const MAX_POLL_SECONDS = 1.0;

    /** BatchExecuteStatement takes at most 40 statements. */
    const MAX_BATCH = 40;

    /**
     * workgroup or cluster, database, and secret_arn, db_user, region when given.
     *
     * @var array{workgroup?: string, cluster?: string, database: string, secret_arn?: string, db_user?: string, region?: string}
     */
    private $target;

    /** @var callable|null a test's handler for the SDK client */
    private $handler;

    /** @var bool a connect attempt has failed and is not repeated */
    private $connect_failed = false;

    /** @var int|float seconds a statement may run */
    private $time_limit = self::DEFAULT_SECONDS;

    /**
     * The statement most recently finished: its id, whether it has rows, and
     * the rows it changed.
     *
     * @var array{id: string, has_rows: bool, affected: int}|null
     */
    private $statement;

    /** @var string the SQL of $statement, for its column names */
    private $statement_sql = '';

    /**
     * @param array{workgroup?: string, cluster?: string, database: string, secret_arn?: string, db_user?: string, region?: string} $target
     * @param callable|null $handler an SDK handler, for a test
     */
    public function __construct( array $target, $handler = null ) {

        parent::__construct( '', '', (string) ( $target['database'] ?? '' ), (string) ( $target['db_user'] ?? '' ), '' );

        $this->target  = $target;
        $this->handler = $handler;

        $this->useDialect( new RedshiftDialect() );
    }

    /**
     * Ready the SDK client. Nothing travels until a statement does, so this
     * fails only for a target that names no workgroup or cluster, no
     * database, or no region.
     *
     * @return bool
     */
    public function connect() {

        if ( $this->connect_failed ) {

            return false;
        }

        if ( ! $this->connection ) {

            $region = (string) ( $this->target['region'] ?? '' ) ?: (string) \OWA\Core\Aws::defaultRegion();

            if ( $region === '' || $this->location() === null || (string) ( $this->target['database'] ?? '' ) === '' ) {

                $this->connection_status = false;
                $this->connect_failed    = true;

                $this->connectFailed();

                return false;
            }

            $args = \OWA\Core\Aws::clientArgs( [ 'region' => $region, 'version' => self::API_VERSION ] );

            if ( $this->handler ) {

                $args['handler'] = $this->handler;
            }

            $this->connection = \OWA\Core\Aws::client(
                \Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient::class, $args, $region );
        }

        $this->connection_status = true;

        return true;
    }

    /**
     * @return void
     */
    public function close() {

        $this->connection        = null;
        $this->connection_status = false;
        $this->connect_failed    = false;
        $this->statement         = null;
        $this->new_result        = false;
    }

    /**
     * Run a statement and wait for it.
     *
     * True when it finished, false when it was refused, failed or ran out of
     * time. Never throws, as no driver's query() does.
     *
     * @param string $sql
     * @param Bindings $params
     * @return bool
     */
    public function query( $sql, array $params = [] ) {

        $this->new_result = false;
        $this->statement  = null;
        $this->result     = [];

        if ( ! $this->connection_status && ! $this->connect() ) {

            return false;
        }

        $this->e->debug( sprintf( 'Query: %s', CopyAccess::redact( $sql ) ) );

        $this->num_queries++;

        $named = self::named( (string) $sql, $params );

        if ( is_string( $named ) ) {

            $this->logQueryError( $named, $sql );

            return false;
        }

        [ $text, $parameters ] = $named;

        if ( strlen( $text ) > self::MAX_SQL_BYTES ) {

            $this->logQueryError( sprintf( 'Refusing to execute: the statement is %d bytes and the Data API takes at most %d.',
                strlen( $text ), self::MAX_SQL_BYTES ), $sql );

            return false;
        }

        $request = $this->location() + [ 'Database' => (string) $this->target['database'], 'Sql' => $text ];

        if ( $parameters ) {

            $request['Parameters'] = $parameters;
        }

        /** @var \Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient $client */
        $client = $this->connection;

        try {

            $id = (string) $client->executeStatement( $request )['Id'];

            $statement = $this->wait( $client, $id );

        } catch ( \Throwable $t ) {

            $this->logQueryError( $t->getMessage(), $sql );

            return false;
        }

        if ( is_string( $statement ) ) {

            $this->logQueryError( $statement, $sql );

            return false;
        }

        $this->statement     = $statement;
        $this->statement_sql = (string) $sql;
        $this->new_result    = $statement['id'];

        return true;
    }

    /**
     * The rows, or null when there are none or the query failed.
     *
     * @param string $sql
     * @param Bindings $params
     * @return list<Row>|null
     */
    public function get_results( $sql, array $params = [] ) {

        if ( $sql ) {

            $this->query( $sql, $params );
        }

        $rows = iterator_to_array( $this->rows(), false );

        if ( ! $rows ) {

            return null;
        }

        $this->result = $rows;

        return $rows;
    }

    /**
     * The rows one at a time, a page of them fetched at a time.
     *
     * @param string $sql
     * @param Bindings $params
     * @return \Generator<int, Row, mixed, void>
     */
    public function get_result_iterator( $sql, array $params = [] ) {

        if ( $sql ) {

            $this->query( $sql, $params );
        }

        yield from $this->rows();
    }

    /**
     * The first row, or null.
     *
     * @param string $sql
     * @param Bindings $params
     * @return Row|null
     */
    public function get_row( $sql, array $params = [] ) {

        if ( ! $this->query( $sql, $params ) ) {

            return null;
        }

        foreach ( $this->rows() as $row ) {

            return $row;
        }

        return null;
    }

    /**
     * Rows the last statement changed.
     *
     * @return int
     */
    public function getAffectedRows() {

        return $this->statement ? $this->statement['affected'] : 0;
    }

    /**
     * Escape a value for a quoted string, without the quotes.
     *
     * Redshift reads a backslash in a string as an escape, so it is doubled
     * along with the quote.
     *
     * @param string|null $string
     * @return string|null
     */
    public function prepare( $string ) {

        if ( $string === null ) {

            return null;
        }

        return str_replace( [ '\\', "'" ], [ '\\\\', "''" ], (string) $string );
    }

    /**
     * Run statements as one transaction and wait for it: every statement takes
     * effect, or none does.
     *
     * Values are written into the SQL; nothing is bound. False when the batch
     * was refused, failed, or ran past $seconds, and then nothing changed.
     *
     * @param list<string> $statements 1 to MAX_BATCH, each at most MAX_SQL_BYTES
     * @param int|null $seconds how long it may run; the connection's limit when null
     * @return bool
     */
    public function batch( array $statements, $seconds = null ) {

        $this->new_result = false;
        $this->statement  = null;
        $this->result     = [];

        $statements = array_values( array_map( 'strval', $statements ) );
        $sql        = implode( ";\n", $statements );

        if ( ! $statements || count( $statements ) > self::MAX_BATCH ) {

            $this->logQueryError( sprintf( 'Refusing to execute: a batch is 1 to %d statements, not %d.',
                self::MAX_BATCH, count( $statements ) ), $sql );

            return false;
        }

        foreach ( $statements as $statement ) {

            if ( strlen( $statement ) > self::MAX_SQL_BYTES ) {

                $this->logQueryError( sprintf( 'Refusing to execute: a statement is %d bytes and the Data API takes at most %d.',
                    strlen( $statement ), self::MAX_SQL_BYTES ), $sql );

                return false;
            }
        }

        if ( ! $this->connection_status && ! $this->connect() ) {

            return false;
        }

        $this->e->debug( sprintf( 'Batch: %s', CopyAccess::redact( $sql ) ) );

        $this->num_queries += count( $statements );

        /** @var \Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient $client */
        $client  = $this->connection;
        $request = $this->location() + [ 'Database' => (string) $this->target['database'], 'Sqls' => $statements ];

        try {

            $id = (string) $client->batchExecuteStatement( $request )['Id'];

            $statement = $this->wait( $client, $id, $seconds === null ? $this->time_limit : max( 1, (int) $seconds ) );

        } catch ( \Throwable $t ) {

            $this->logQueryError( $t->getMessage(), $sql );

            return false;
        }

        if ( is_string( $statement ) ) {

            $this->logQueryError( $statement, $sql );

            return false;
        }

        $this->statement     = $statement;
        $this->statement_sql = '';

        return true;
    }

    /**
     * Run $fn with each statement given at most $seconds.
     *
     * @param int      $seconds
     * @param callable $fn
     * @return mixed $fn's result
     */
    public function withSelectTimeLimit( $seconds, callable $fn ) {

        $previous = $this->time_limit;

        $this->time_limit = min( $previous, max( 1, (int) $seconds ) );

        try {

            return $fn();

        } finally {

            $this->time_limit = $previous;
        }
    }

    /**
     * There is no transaction across calls on this connection: batch() is
     * the one way to run statements together.
     *
     * @return bool
     */
    public function beginTransaction() {

        throw new \LogicException( 'The Data API runs each call in its own transaction: use batch().' );
    }

    /**
     * @return bool
     */
    public function endTransaction() {

        throw new \LogicException( 'The Data API runs each call in its own transaction: use batch().' );
    }

    /**
     * @return bool
     */
    public function rollbackTransaction() {

        throw new \LogicException( 'The Data API runs each call in its own transaction: use batch().' );
    }

    /**
     * $sql with each `?` outside a quoted string named :p1, :p2, ..., and the
     * Data API's parameters for them; NULL and '' written into the SQL. A
     * message instead when the placeholders and the values differ in number.
     *
     * @param string $sql
     * @param Bindings $params
     * @return array{0: string, 1: list<array{name: string, value: string}>}|string
     */
    public static function named( $sql, array $params ) {

        $params = array_values( $params );
        $out    = '';
        $named  = [];
        $quote  = '';
        $used   = 0;
        $length = strlen( $sql );

        for ( $i = 0; $i < $length; $i++ ) {

            $char = $sql[ $i ];

            if ( $quote !== '' ) {

                if ( $char === '\\' && $quote === "'" && $i + 1 < $length ) {

                    $out .= $char . $sql[ ++$i ];

                    continue;
                }

                if ( $char === $quote ) {

                    $quote = '';
                }

                $out .= $char;

                continue;
            }

            if ( $char === "'" || $char === '"' ) {

                $quote = $char;
                $out  .= $char;

                continue;
            }

            if ( $char !== '?' ) {

                $out .= $char;

                continue;
            }

            if ( ! array_key_exists( $used, $params ) ) {

                $used++;

                continue;
            }

            $value = $params[ $used++ ];

            if ( $value === null ) {

                $out .= 'NULL';

            } elseif ( $value === '' ) {

                $out .= "''";

            } else {

                $name    = 'p' . ( count( $named ) + 1 );
                $named[] = [ 'name' => $name, 'value' => self::text( $value ) ];
                $out    .= ':' . $name;
            }
        }

        if ( $used !== count( $params ) ) {

            return sprintf( 'Refusing to execute: %d placeholders but %d bound values. '
                . 'Binding these would put values in the wrong columns.', $used, count( $params ) );
        }

        return [ $out, $named ];
    }

    /**
     * Poll a statement until it finishes, fails or runs out of time.
     *
     * @param \Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient $client
     * @param string $id
     * @param int|float|null $seconds how long to wait; the connection's limit when null
     * @return array{id: string, has_rows: bool, affected: int}|string a message when it did not finish
     */
    private function wait( $client, $id, $seconds = null ) {

        $seconds  = $seconds === null ? $this->time_limit : $seconds;
        $deadline = $this->now() + $seconds;
        $pause    = self::FIRST_POLL_SECONDS;

        while ( true ) {

            $described = $client->describeStatement( [ 'Id' => $id ] );
            $status    = (string) $described['Status'];

            if ( $status === 'FINISHED' ) {

                $affected = (int) ( $described['ResultRows'] ?? 0 );

                return [
                    'id'       => $id,
                    'has_rows' => (bool) ( $described['HasResultSet'] ?? false ),
                    'affected' => max( 0, $affected ),
                ];
            }

            if ( $status === 'FAILED' || $status === 'ABORTED' ) {

                return (string) ( $described['Error'] ?? '' ) ?: sprintf( 'The statement was %s.', strtolower( $status ) );
            }

            if ( $this->now() + $pause > $deadline ) {

                try {

                    $client->cancelStatement( [ 'Id' => $id ] );

                } catch ( \Throwable $t ) {

                    // It may have finished meanwhile; it is no longer waited for either way.
                }

                return sprintf( 'Cancelled after %d seconds.', $seconds );
            }

            $this->sleep( $pause );

            $pause = min( $pause * 2, self::MAX_POLL_SECONDS );
        }
    }

    /**
     * The last statement's rows, a page fetched at a time.
     *
     * @return \Generator<int, Row, mixed, void>
     */
    private function rows() {

        if ( ! $this->statement || ! $this->statement['has_rows'] ) {

            return;
        }

        /** @var \Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient $client */
        $client = $this->connection;
        $names  = ResultColumns::names( $this->statement_sql );
        $token  = null;

        do {

            $request = [ 'Id' => $this->statement['id'] ];

            if ( $token !== null ) {

                $request['NextToken'] = $token;
            }

            try {

                $page = $client->getStatementResult( $request );

            } catch ( \Throwable $t ) {

                $this->logQueryError( $t->getMessage(), $this->statement_sql );

                return;
            }

            $columns = [];

            foreach ( (array) ( $page['ColumnMetadata'] ?? [] ) as $column ) {

                $columns[] = (string) ( ( $column['label'] ?? '' ) ?: ( $column['name'] ?? '' ) );
            }

            foreach ( (array) ( $page['Records'] ?? [] ) as $record ) {

                $row = [];

                foreach ( array_values( (array) $record ) as $n => $field ) {

                    $row[ $columns[ $n ] ?? (string) $n ] = self::cell( (array) $field );
                }

                yield ResultColumns::restoreRow( $row, $names );
            }

            $token = (string) ( $page['NextToken'] ?? '' ) ?: null;

        } while ( $token !== null );
    }

    /**
     * WorkgroupName or ClusterIdentifier, and the login: SecretArn, or a
     * cluster's DbUser. Null when the target names neither a workgroup nor
     * a cluster, or both.
     *
     * @return array<string, string>|null
     */
    private function location() {

        $workgroup = (string) ( $this->target['workgroup'] ?? '' );
        $cluster   = (string) ( $this->target['cluster'] ?? '' );

        if ( ( $workgroup === '' ) === ( $cluster === '' ) ) {

            return null;
        }

        $where = $workgroup !== '' ? [ 'WorkgroupName' => $workgroup ] : [ 'ClusterIdentifier' => $cluster ];

        if ( (string) ( $this->target['secret_arn'] ?? '' ) !== '' ) {

            $where['SecretArn'] = (string) $this->target['secret_arn'];

        } elseif ( $cluster !== '' && (string) ( $this->target['db_user'] ?? '' ) !== '' ) {

            $where['DbUser'] = (string) $this->target['db_user'];
        }

        return $where;
    }

    /**
     * A cell as every OWA driver returns it: text, or null.
     *
     * @param array<string, mixed> $field one member of the Data API's Field union
     * @return string|null
     */
    private static function cell( array $field ) {

        if ( ! empty( $field['isNull'] ) ) {

            return null;
        }

        if ( array_key_exists( 'stringValue', $field ) ) {

            return (string) $field['stringValue'];
        }

        if ( array_key_exists( 'longValue', $field ) ) {

            return (string) $field['longValue'];
        }

        if ( array_key_exists( 'doubleValue', $field ) ) {

            return self::text( (float) $field['doubleValue'] );
        }

        if ( array_key_exists( 'booleanValue', $field ) ) {

            return $field['booleanValue'] ? '1' : '0';
        }

        if ( array_key_exists( 'blobValue', $field ) ) {

            return (string) $field['blobValue'];
        }

        return null;
    }

    /**
     * A bound value or a number as text: a float to its shortest exact
     * spelling, a whole one without ".0"; a boolean as 1 or 0.
     *
     * @param scalar $value
     * @return string
     */
    private static function text( $value ) {

        if ( is_bool( $value ) ) {

            return $value ? '1' : '0';
        }

        if ( is_float( $value ) ) {

            $text = var_export( $value, true );

            return substr( $text, -2 ) === '.0' ? substr( $text, 0, -2 ) : $text;
        }

        return (string) $value;
    }

    /**
     * @return float seconds
     */
    protected function now() {

        return microtime( true );
    }

    /**
     * @param float $seconds
     * @return void
     */
    protected function sleep( $seconds ) {

        usleep( (int) round( $seconds * 1000000 ) );
    }

    /**
     * Logged with the values of any credentials clause hidden (CopyAccess::redact()).
     *
     * @param string $message
     * @param string $sql
     * @param bool   $is_constraint_violation
     * @return void
     */
    protected function logQueryError( $message, $sql, $is_constraint_violation = false ) {

        parent::logQueryError( CopyAccess::redact( (string) $message ), CopyAccess::redact( (string) $sql ), $is_constraint_violation );
    }
}
