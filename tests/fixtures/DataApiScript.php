<?php

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * A Redshift Data API that answers each statement from a script: an SDK
 * handler for DataApiDb in tests that need no database behind it.
 *
 * $answer is given each statement's SQL and returns its rows (a list of
 * column => value), true for a statement without rows, or a string, which
 * fails it with that error. A batch is answered statement by statement and
 * fails as a whole at the first string. Every statement run is kept in $sql,
 * and every batch in $batches.
 */
final class DataApiScript
{
    /** @var callable(string): (list<array<string, mixed>>|true|string) */
    private $answer;

    /** @var array<string, array{status: string, error: string, rows: list<array<string, mixed>>}> */
    private array $statements = [];

    /** @var list<string> each ExecuteStatement's SQL, in order */
    public array $sql = [];

    /** @var list<list<string>> each BatchExecuteStatement's statements, in order */
    public array $batches = [];

    /** @param callable(string): (list<array<string, mixed>>|true|string) $answer */
    public function __construct(callable $answer)
    {
        $this->answer = $answer;
    }

    public function __invoke(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $args = $command->toArray();

        switch ($command->getName()) {
            case 'ExecuteStatement':
                $this->sql[] = (string) $args['Sql'];

                return Create::promiseFor(new Result(['Id' => $this->run([(string) $args['Sql']])]));

            case 'BatchExecuteStatement':
                $this->batches[] = array_values($args['Sqls']);

                return Create::promiseFor(new Result(['Id' => $this->run(array_values($args['Sqls']))]));

            case 'DescribeStatement':
                $statement = $this->statements[$args['Id']];

                return Create::promiseFor(new Result(array_filter([
                    'Id'           => $args['Id'],
                    'Status'       => $statement['status'],
                    'Error'        => $statement['error'],
                    'HasResultSet' => (bool) $statement['rows'],
                    'ResultRows'   => count($statement['rows']),
                ], fn ($v) => $v !== '')));

            case 'GetStatementResult':
                $rows    = $this->statements[$args['Id']]['rows'];
                $columns = $rows ? array_keys($rows[0]) : [];

                return Create::promiseFor(new Result([
                    'ColumnMetadata' => array_map(fn ($c) => ['name' => strtolower($c), 'label' => strtolower($c)], $columns),
                    'Records'        => array_map(fn ($row) => array_map(
                        fn ($v) => $v === null ? ['isNull' => true] : ['stringValue' => (string) $v], array_values($row)), $rows),
                ]));

            case 'CancelStatement':
                return Create::promiseFor(new Result(['Status' => true]));
        }

        return Create::rejectionFor(new \RuntimeException('DataApiScript does not answer ' . $command->getName()));
    }

    /** @param list<string> $statements */
    private function run(array $statements): string
    {
        $id   = bin2hex(random_bytes(8));
        $rows = [];

        foreach ($statements as $sql) {
            $answer = ($this->answer)($sql);

            if (is_string($answer)) {
                $this->statements[$id] = ['status' => 'FAILED', 'error' => $answer, 'rows' => []];

                return $id;
            }

            $rows = $answer === true ? [] : $answer;
        }

        $this->statements[$id] = ['status' => 'FINISHED', 'error' => '', 'rows' => $rows];

        return $id;
    }
}

/**
 * An S3 bucket in memory: PutObject keeps the body, DeleteObject drops it.
 * $fail names an operation that is refused with AccessDenied.
 */
final class S3Memory
{
    /** @var array<string, string> "bucket/key" => body */
    public array $objects = [];

    /** @var list<string> each operation and its "bucket/key", in order */
    public array $log = [];

    public string $fail = '';

    public function __invoke(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $name = $command->getName();
        $path = $command['Bucket'] . '/' . $command['Key'];

        $this->log[] = "$name $path";

        if ($name === $this->fail) {
            return Create::rejectionFor(new \Aws\S3\Exception\S3Exception('Access Denied', $command, ['code' => 'AccessDenied']));
        }

        if ($name === 'PutObject') {
            $this->objects[$path] = (string) $request->getBody();
        } elseif ($name === 'DeleteObject') {
            unset($this->objects[$path]);
        }

        return Create::promiseFor(new Result([]));
    }
}

/**
 * An STS handler for CopyAccess: GetSessionToken answers with a token that
 * lasts $seconds, and each call is counted.
 */
final class StsMemory
{
    public int $calls = 0;

    public int $seconds = 3600;

    public function __invoke(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $this->calls++;

        return Create::promiseFor(new Result(['Credentials' => [
            'AccessKeyId'     => 'ASIASESSION' . $this->calls,
            'SecretAccessKey' => 'session/secret+' . $this->calls,
            'SessionToken'    => 'session-token-' . $this->calls,
            'Expiration'      => new \Aws\Api\DateTimeResult('@' . (time() + $this->seconds)),
        ]]));
    }
}
