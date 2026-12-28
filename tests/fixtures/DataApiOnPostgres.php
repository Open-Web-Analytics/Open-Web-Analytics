<?php

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * The Redshift Data API's calls DataApiDb makes, answered by a Postgres
 * server: an SDK handler for DataApiDb in tests/RedshiftDataApiReadTest.php
 * and tests/RedshiftStorePostgresTest.php.
 *
 * A batch runs in one Postgres transaction, rolled back at its first failure.
 * Two pieces of Redshift's SQL are made Postgres's: a CREATE TABLE's
 * DISTSTYLE and SORTKEY are dropped, and a COPY ... FORMAT AS JSON 'auto'
 * GZIP reads its file from the S3Memory given (fixtures/DataApiScript.php),
 * each line loaded with json_populate_record, so a key left out is NULL as
 * AWS documents for COPY, and a key with no column is passed over. With
 * TRUNCATECOLUMNS, text longer than its column is cut to fit first.
 *
 * It holds a request to what the Data API documents: named parameters only,
 * each a non-empty string, at most MAX_SQL_BYTES of SQL; and answers as it
 * does: each cell one member of the Field union, each column named folded to
 * lower case, rows in pages (PAGE_ROWS here, so a result of more is read in
 * several).
 *
 * The connection is OWA_TEST_PGSQL_DSN's, as PostgresReader's.
 */
final class DataApiOnPostgres
{
    const PAGE_ROWS = 7;

    const MAX_SQL_BYTES = 204800;

    private \PDO $pdo;

    /** @var array<string, array{status: string, error: string, columns: list<array{name: string, type: string}>, rows: list<list<mixed>>, affected: int}> */
    private array $statements = [];

    /** @var array<string, int> each operation's requests, for a test that wants the count */
    public array $calls = [];

    /** Where COPY reads its files. */
    public ?S3Memory $s3 = null;

    public function __construct(string $dsn, string $user, string $password)
    {
        $this->pdo = new \PDO($dsn, $user, $password, [
            \PDO::ATTR_ERRMODE          => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /** One on the server the environment names; null when it names none. */
    public static function fromEnvironment(): ?self
    {
        $dsn = (string) getenv('OWA_TEST_PGSQL_DSN');

        if ($dsn === '' || !extension_loaded('pdo_pgsql')) {
            return null;
        }

        return new self($dsn, (string) getenv('OWA_TEST_PGSQL_USER'), (string) getenv('OWA_TEST_PGSQL_PASSWORD'));
    }

    public function __invoke(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $name = $command->getName();
        $args = $command->toArray();

        $this->calls[$name] = ($this->calls[$name] ?? 0) + 1;

        try {
            return $this->answer($name, $args);
        } catch (\Throwable $t) {
            return Create::rejectionFor($t);
        }
    }

    /** @param array<string, mixed> $args */
    private function answer(string $name, array $args): PromiseInterface
    {
        switch ($name) {
            case 'ExecuteStatement':
                return Create::promiseFor(new Result(['Id' => $this->execute($args)]));

            case 'BatchExecuteStatement':
                return Create::promiseFor(new Result(['Id' => $this->batch($args)]));

            case 'DescribeStatement':
                $statement = $this->statement($args['Id']);

                return Create::promiseFor(new Result(array_filter([
                    'Id'           => $args['Id'],
                    'Status'       => $statement['status'],
                    'Error'        => $statement['error'],
                    'HasResultSet' => (bool) $statement['columns'],
                    'ResultRows'   => $statement['affected'],
                ], fn ($v) => $v !== '')));

            case 'GetStatementResult':
                return Create::promiseFor(new Result($this->page($args['Id'], (int) ($args['NextToken'] ?? 0))));

            case 'CancelStatement':
                return Create::promiseFor(new Result(['Status' => true]));
        }

        return Create::rejectionFor(new \RuntimeException("The Postgres Data API does not answer $name."));
    }

    /** @param array<string, mixed> $args */
    private function execute(array $args): string
    {
        $id  = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
        $sql = (string) $args['Sql'];

        $this->statements[$id] = ['status' => 'FAILED', 'error' => '', 'columns' => [], 'rows' => [], 'affected' => -1];

        if (strlen($sql) > self::MAX_SQL_BYTES) {
            throw new \InvalidArgumentException('ValidationException: the statement is longer than 200 KB.');
        }

        if (array_key_exists('Parameters', $args) && !$args['Parameters']) {
            throw new \InvalidArgumentException('ValidationException: Parameters needs at least one item.');
        }

        try {
            $statement = $this->pdo->prepare((string) preg_replace('/\) DISTSTYLE AUTO SORTKEY \(\w+\)$/', ')', $sql));

            foreach ((array) ($args['Parameters'] ?? []) as $parameter) {
                if (!is_string($parameter['value']) || $parameter['value'] === '') {
                    throw new \RuntimeException(sprintf('ERROR: parameter %s has no value.', $parameter['name']));
                }

                if (!preg_match('/^[0-9a-zA-Z_]+$/', (string) $parameter['name'])) {
                    throw new \RuntimeException(sprintf('ERROR: %s is not a parameter name.', $parameter['name']));
                }

                $statement->bindValue(':' . $parameter['name'], $parameter['value'], \PDO::PARAM_STR);
            }

            $statement->execute();

            $columns = [];

            for ($n = 0; $n < $statement->columnCount(); $n++) {
                $meta      = $statement->getColumnMeta($n);
                $columns[] = ['name' => (string) $meta['name'], 'type' => (string) ($meta['native_type'] ?? '')];
            }

            $rows = $columns ? $statement->fetchAll(\PDO::FETCH_NUM) : [];

            $this->statements[$id] = ['status' => 'FINISHED', 'error' => '', 'columns' => $columns, 'rows' => $rows,
                'affected' => $columns ? count($rows) : $statement->rowCount()];
        } catch (\Throwable $t) {
            $this->statements[$id]['error'] = $t->getMessage();
        }

        return $id;
    }

    /** @param array<string, mixed> $args */
    private function batch(array $args): string
    {
        $id = bin2hex(random_bytes(16));

        $this->statements[$id] = ['status' => 'FINISHED', 'error' => '', 'columns' => [], 'rows' => [], 'affected' => 0];

        $this->pdo->beginTransaction();

        try {
            foreach ((array) $args['Sqls'] as $sql) {
                if (strlen((string) $sql) > self::MAX_SQL_BYTES) {
                    throw new \RuntimeException('ValidationException: a statement is longer than 200 KB.');
                }

                $this->run((string) $sql);
            }

            $this->pdo->commit();
        } catch (\Throwable $t) {
            $this->pdo->rollBack();

            $this->statements[$id] = ['status' => 'FAILED', 'error' => $t->getMessage(), 'columns' => [], 'rows' => [], 'affected' => -1];
        }

        return $id;
    }

    /** One statement of a batch, Redshift's spellings made Postgres's. */
    private function run(string $sql): void
    {
        $copy = '~^COPY (\w+) \(([\w, ]+)\) FROM \'s3://([^/\']+)/([^\']+)\' ACCESS_KEY_ID \'ASIA\w+\' SECRET_ACCESS_KEY \'[^\']+\' SESSION_TOKEN \'[^\']+\' FORMAT AS JSON \'auto\' GZIP( TRUNCATECOLUMNS)?$~';

        if (preg_match($copy, $sql, $m)) {
            $path = $m[3] . '/' . $m[4];

            if (!$this->s3 || !isset($this->s3->objects[$path])) {
                throw new \RuntimeException("ERROR: S3ServiceException: The specified key does not exist. ($path)");
            }

            $insert = $this->pdo->prepare(sprintf('INSERT INTO %1$s (%2$s) SELECT %2$s FROM json_populate_record(NULL::%1$s, ?)', $m[1], $m[2]));
            $widths = !empty($m[5]) ? $this->widths($m[1]) : [];

            foreach (explode("\n", rtrim((string) gzdecode($this->s3->objects[$path]), "\n")) as $line) {
                if ($widths && is_array($row = json_decode($line, true))) {
                    foreach ($row as $column => $value) {
                        if (isset($widths[$column]) && is_string($value) && mb_strlen($value) > $widths[$column]) {
                            $row[$column] = mb_substr($value, 0, $widths[$column]);
                        }
                    }

                    $line = (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }

                $insert->execute([$line]);
            }

            return;
        }

        $this->pdo->exec((string) preg_replace('/\) DISTSTYLE (AUTO|ALL) SORTKEY \(\w+\)$/', ')', $sql));
    }

    /**
     * A table's text columns and their widths.
     *
     * @return array<string, int>
     */
    private function widths(string $table): array
    {
        $query = $this->pdo->prepare('SELECT column_name, character_maximum_length FROM information_schema.columns '
            . 'WHERE table_name = ? AND character_maximum_length IS NOT NULL');
        $query->execute([strtolower($table)]);

        $out = [];

        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['column_name']] = (int) $row['character_maximum_length'];
        }

        return $out;
    }

    /** @return array{status: string, error: string, columns: list<array{name: string, type: string}>, rows: list<list<mixed>>, affected: int} */
    private function statement(string $id): array
    {
        if (!isset($this->statements[$id])) {
            throw new \InvalidArgumentException("ResourceNotFoundException: no statement $id.");
        }

        return $this->statements[$id];
    }

    /** @return array<string, mixed> */
    private function page(string $id, int $from): array
    {
        $statement = $this->statement($id);
        $records   = [];

        foreach (array_slice($statement['rows'], $from, self::PAGE_ROWS) as $row) {
            $record = [];

            foreach ($row as $n => $value) {
                $record[] = self::field($value, $statement['columns'][$n]['type']);
            }

            $records[] = $record;
        }

        $page = [
            'ColumnMetadata' => array_map(fn ($c) => ['name' => $c['name'], 'label' => $c['name'], 'typeName' => $c['type']],
                $statement['columns']),
            'Records'        => $records,
            'TotalNumRows'   => count($statement['rows']),
        ];

        if ($from + self::PAGE_ROWS < count($statement['rows'])) {
            $page['NextToken'] = (string) ($from + self::PAGE_ROWS);
        }

        return $page;
    }

    /** @return array<string, mixed> one member of the Field union */
    private static function field(mixed $value, string $type): array
    {
        if ($value === null) {
            return ['isNull' => true];
        }

        return match ($type) {
            'int2', 'int4', 'int8'   => ['longValue' => (int) $value],
            'float4', 'float8'       => ['doubleValue' => (float) $value],
            'bool'                   => ['booleanValue' => (bool) $value],
            default                  => ['stringValue' => (string) $value],
        };
    }
}
