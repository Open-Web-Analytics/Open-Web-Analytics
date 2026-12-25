<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use OWA\Module\Redshift\Classes\DataApiDb;
use OWA\Module\Redshift\Classes\RedshiftDialect;

/**
 * DataApiDb against a scripted Data API: what it sends, how it waits, and the
 * rows it makes of the answers. What its SQL answers on a server is
 * RedshiftDataApiReadTest's.
 */
final class DataApiDbTest extends TestCase
{
    private const WORKGROUP = ['workgroup' => 'reports', 'database' => 'owa', 'region' => 'us-east-1'];

    /** @var list<array{0: string, 1: array<string, mixed>}> each request: operation, arguments */
    private array $sent = [];

    /** @var list<CommandInterface> each request as the SDK sent it */
    private array $commands = [];

    public function testEachPlaceholderOutsideAStringIsNamedInOrder(): void
    {
        [$sql, $parameters] = DataApiDb::named(
            "SELECT ?, '?', \"a?b\", 'it''s ?', 'a\\'?' FROM t WHERE x = ? AND y IN (?, ?)",
            [5, 'x', 1.5, true]
        );

        $this->assertSame("SELECT :p1, '?', \"a?b\", 'it''s ?', 'a\\'?' FROM t WHERE x = :p2 AND y IN (:p3, :p4)", $sql);
        $this->assertSame([
            ['name' => 'p1', 'value' => '5'],
            ['name' => 'p2', 'value' => 'x'],
            ['name' => 'p3', 'value' => '1.5'],
            ['name' => 'p4', 'value' => '1'],
        ], $parameters);
    }

    public function testNullAndTheEmptyStringAreWrittenIntoTheSql(): void
    {
        [$sql, $parameters] = DataApiDb::named('INSERT INTO t VALUES (?, ?, ?, ?)', [null, '', 'b', 2.0]);

        $this->assertSame("INSERT INTO t VALUES (NULL, '', :p1, :p2)", $sql);
        $this->assertSame([['name' => 'p1', 'value' => 'b'], ['name' => 'p2', 'value' => '2']], $parameters);
    }

    public function testPlaceholdersAndValuesMustAgreeInNumber(): void
    {
        $this->assertStringContainsString('2 placeholders but 1 bound values', (string) DataApiDb::named('SELECT ?, ?', [1]));
        $this->assertStringContainsString('1 placeholders but 2 bound values', (string) DataApiDb::named('SELECT ?', [1, 2]));
    }

    public function testAStatementIsSentToTheWorkgroupWithItsParameters(): void
    {
        $db = $this->db(self::WORKGROUP, [$this->executed('s1'), $this->described('FINISHED', false, 3)]);

        $this->assertTrue($db->query('DELETE FROM t WHERE a = ? AND b = ?', ['x', null]));
        $this->assertSame(3, $db->getAffectedRows());

        $this->assertSame(['ExecuteStatement', [
            'WorkgroupName' => 'reports',
            'Database'      => 'owa',
            'Sql'           => 'DELETE FROM t WHERE a = :p1 AND b = NULL',
            'Parameters'    => [['name' => 'p1', 'value' => 'x']],
        ]], $this->sent[0]);
        $this->assertSame(['DescribeStatement', ['Id' => 's1']], $this->sent[1]);
        $this->assertNotEmpty($this->commands[0]['ClientToken'], 'a retried request runs the statement once');
    }

    public function testAClusterLogsInAsItsUserAndASecretWinsOverIt(): void
    {
        $cluster = ['cluster' => 'warehouse', 'database' => 'owa', 'db_user' => 'owa_reader', 'region' => 'us-east-1'];

        $this->db($cluster, [$this->executed('s1'), $this->described('FINISHED')])->query('SELECT 1');
        $this->assertSame(['ClusterIdentifier' => 'warehouse', 'DbUser' => 'owa_reader', 'Database' => 'owa', 'Sql' => 'SELECT 1'],
            $this->sent[0][1], 'no Parameters with nothing bound');

        $this->sent = [];
        $secret     = $cluster + ['secret_arn' => 'arn:aws:secretsmanager:us-east-1:123456789012:secret:owa'];

        $this->db($secret, [$this->executed('s2'), $this->described('FINISHED')])->query('SELECT 1');
        $this->assertSame('arn:aws:secretsmanager:us-east-1:123456789012:secret:owa', $this->sent[0][1]['SecretArn']);
        $this->assertArrayNotHasKey('DbUser', $this->sent[0][1]);
    }

    public function testATargetNeedsOneOfWorkgroupOrClusterADatabaseAndARegion(): void
    {
        foreach ([
            'neither'     => ['database' => 'owa', 'region' => 'us-east-1'],
            'both'        => ['workgroup' => 'w', 'cluster' => 'c', 'database' => 'owa', 'region' => 'us-east-1'],
            'no database' => ['workgroup' => 'w', 'region' => 'us-east-1'],
        ] as $case => $target) {
            $db = $this->db($target, []);

            $this->assertFalse($db->connect(), $case);
            $this->assertFalse($db->query('SELECT 1'), $case);
            $this->assertSame([], $this->sent, "$case: nothing was sent");
        }
    }

    public function testItWaitsWithALongerPauseEachTimeAndReadsEveryPage(): void
    {
        $db = $this->db(self::WORKGROUP, [
            $this->executed('s1'),
            $this->described('SUBMITTED'),
            $this->described('STARTED'),
            $this->described('FINISHED', true, 3),
            $this->page(['pagepath' => ['stringValue' => '/a'], 'pageviews' => ['longValue' => 7],
                'avgx' => ['doubleValue' => 0.1]], 'next'),
            $this->page(['pagepath' => ['isNull' => true], 'pageviews' => ['longValue' => 0],
                'avgx' => ['doubleValue' => 4.0]]),
        ]);

        $rows = $db->get_results('SELECT page_path AS pagePath, COUNT(*) AS pageViews, AVG(x) AS avgX FROM t GROUP BY 1');

        $this->assertSame([
            ['pagePath' => '/a', 'pageViews' => '7', 'avgX' => '0.1'],
            ['pagePath' => null, 'pageViews' => '0', 'avgX' => '4'],
        ], $rows);
        $this->assertSame([0.05, 0.1], $db->slept);
        $this->assertSame(['GetStatementResult', ['Id' => 's1', 'NextToken' => 'next']], end($this->sent));
    }

    public function testTheIteratorFetchesAPageOnlyWhenItIsReached(): void
    {
        $db = $this->db(self::WORKGROUP, [
            $this->executed('s1'),
            $this->described('FINISHED', true),
            $this->page(['n' => ['longValue' => 1]], 'next'),
            $this->page(['n' => ['longValue' => 2]]),
        ]);

        $rows = $db->get_result_iterator('SELECT n FROM t');

        $this->assertSame(['n' => '1'], $rows->current());
        $this->assertCount(3, $this->sent);

        $rows->next();

        $this->assertSame(['n' => '2'], $rows->current());
        $this->assertCount(4, $this->sent);
    }

    public function testEveryKindOfCellIsTextOrNull(): void
    {
        $db = $this->db(self::WORKGROUP, [
            $this->executed('s1'),
            $this->described('FINISHED', true),
            $this->page(['a' => ['booleanValue' => true], 'b' => ['booleanValue' => false],
                'c' => ['stringValue' => '12.50'], 'd' => ['doubleValue' => 1.0E+25], 'e' => ['blobValue' => 'raw']]),
        ]);

        $this->assertSame(['a' => '1', 'b' => '0', 'c' => '12.50', 'd' => '1.0E+25', 'e' => 'raw'],
            $db->get_row('SELECT a, b, c, d, e FROM t'));
    }

    public function testAFailedStatementIsLoggedAndAnswersNothing(): void
    {
        $db = $this->db(self::WORKGROUP, [
            $this->executed('s1'),
            $this->described('FAILED', false, -1, 'ERROR: column "nope" does not exist'),
        ]);

        $before = $db->queryErrorCount();

        $this->assertNull($db->get_results('SELECT nope FROM t'));
        $this->assertSame($before + 1, $db->queryErrorCount());
        $this->assertSame('ERROR: column "nope" does not exist', $db->lastQueryError());
    }

    public function testARefusedRequestIsLoggedAndAnswersNothing(): void
    {
        $db = $this->db(self::WORKGROUP, [
            fn (CommandInterface $c) => new \Aws\Exception\AwsException('ValidationException: bad workgroup', $c),
        ]);

        $this->assertNull($db->get_row('SELECT 1'));
        $this->assertStringContainsString('bad workgroup', (string) $db->lastQueryError());
    }

    public function testAStatementPastItsTimeIsCancelledAndFails(): void
    {
        $statuses = array_fill(0, 20, $this->described('STARTED'));
        $db       = $this->db(self::WORKGROUP, array_merge([$this->executed('s1')], $statuses));

        $answer = $db->withSelectTimeLimit(2, fn () => $db->get_results('SELECT pg_sleep(9)'));

        $this->assertNull($answer);
        $this->assertSame('Cancelled after 2 seconds.', $db->lastQueryError());
        $this->assertSame(['CancelStatement', ['Id' => 's1']], end($this->sent));
        $this->assertLessThanOrEqual(2.0, array_sum($db->slept));
    }

    public function testATooLongStatementIsRefusedBeforeItIsSent(): void
    {
        $db = $this->db(self::WORKGROUP, []);

        $this->assertFalse($db->query('SELECT ' . str_repeat('1+', DataApiDb::MAX_SQL_BYTES) . '1'));
        $this->assertStringContainsString('the Data API takes at most', (string) $db->lastQueryError());
        $this->assertSame([], $this->sent);
    }

    public function testAValueIsEscapedForARedshiftString(): void
    {
        $db = $this->db(self::WORKGROUP, []);

        $this->assertSame("it''s a \\\\ path", $db->prepare("it's a \\ path"));
        $this->assertNull($db->prepare(null));
    }

    public function testItBuildsInRedshiftDialectAndHasNoTransactionAcrossCalls(): void
    {
        $db = $this->db(self::WORKGROUP, []);

        $this->assertInstanceOf(RedshiftDialect::class, $db->dialect());

        $this->expectException(\LogicException::class);
        $db->beginTransaction();
    }

    public function testABatchIsSentAsOneTransactionAndWaitedFor(): void
    {
        $db = $this->db(self::WORKGROUP, [$this->executed('b1'), $this->described('STARTED'), $this->described('FINISHED')]);

        $this->assertTrue($db->batch(['DELETE FROM t WHERE d = 1', 'INSERT INTO t SELECT * FROM l']));

        $this->assertSame(['BatchExecuteStatement', [
            'WorkgroupName' => 'reports',
            'Database'      => 'owa',
            'Sqls'          => ['DELETE FROM t WHERE d = 1', 'INSERT INTO t SELECT * FROM l'],
        ]], $this->sent[0]);
        $this->assertSame(['DescribeStatement', ['Id' => 'b1']], $this->sent[2]);
        $this->assertArrayNotHasKey('ExecutionMode', $this->commands[0]->toArray(), 'TRANSACTION is the default');
    }

    public function testAFailedBatchSaysWhy(): void
    {
        $db = $this->db(self::WORKGROUP, [$this->executed('b1'),
            $this->described('FAILED', false, -1, 'ERROR: Serializable isolation violation on table - 123')]);

        $this->assertFalse($db->batch(['DELETE FROM t', 'INSERT INTO t SELECT * FROM l']));
        $this->assertSame('ERROR: Serializable isolation violation on table - 123', $db->lastQueryError());
    }

    public function testABatchWaitsAsLongAsItIsGiven(): void
    {
        $db = $this->db(self::WORKGROUP, array_merge([$this->executed('b1')], array_fill(0, 200, $this->described('STARTED'))));

        $this->assertFalse($db->batch(['COPY t FROM x'], 90));
        $this->assertSame('Cancelled after 90 seconds.', $db->lastQueryError());
        $this->assertGreaterThan(DataApiDb::DEFAULT_SECONDS, array_sum($db->slept), 'past the connection\'s own limit');
    }

    public function testABatchOutsideTheDataApisLimitsIsRefusedBeforeItIsSent(): void
    {
        $db = $this->db(self::WORKGROUP, []);

        $this->assertFalse($db->batch([]));
        $this->assertFalse($db->batch(array_fill(0, DataApiDb::MAX_BATCH + 1, 'SELECT 1')));
        $this->assertStringContainsString('a batch is 1 to 40 statements, not 41', (string) $db->lastQueryError());
        $this->assertFalse($db->batch(['SELECT 1', 'SELECT ' . str_repeat('1+', DataApiDb::MAX_SQL_BYTES) . '1']));
        $this->assertStringContainsString('the Data API takes at most', (string) $db->lastQueryError());
        $this->assertSame([], $this->sent);
    }

    // ---- the scripted Data API ----------------------------------------------

    /**
     * @param array<string, string> $target
     * @param list<Result|callable> $answers in the order the requests come
     */
    private function db(array $target, array $answers): DataApiDbTestClock
    {
        $mock = new MockHandler();

        foreach ($answers as $answer) {
            $mock->append(function (CommandInterface $command) use ($answer) {
                $this->sent[]     = [$command->getName(), self::arguments($command)];
                $this->commands[] = $command;

                return is_callable($answer) ? $answer($command) : $answer;
            });
        }

        return new DataApiDbTestClock($target, $mock);
    }

    /** @return array<string, mixed> the request's own arguments, without the SDK's: its @ keys and idempotency token */
    private static function arguments(CommandInterface $command): array
    {
        return array_filter($command->toArray(), fn ($key) => $key[0] !== '@' && $key !== 'ClientToken',
            ARRAY_FILTER_USE_KEY);
    }

    private function executed(string $id): Result
    {
        return new Result(['Id' => $id]);
    }

    private function described(string $status, bool $rows = false, int $count = -1, string $error = ''): Result
    {
        return new Result(array_filter(['Status' => $status, 'HasResultSet' => $rows, 'ResultRows' => $count,
            'Error' => $error], fn ($v) => $v !== ''));
    }

    /**
     * A page of one row, named as the Data API names columns: folded to lower case.
     *
     * @param array<string, array<string, mixed>> $row column => its field
     */
    private function page(array $row, string $next = ''): Result
    {
        $columns = array_map(fn ($name) => ['label' => $name, 'name' => $name], array_keys($row));

        return new Result(array_filter(['ColumnMetadata' => $columns, 'Records' => [array_values($row)],
            'NextToken' => $next], fn ($v) => $v !== ''));
    }
}

/** DataApiDb on a clock the test runs: each pause passes at once. */
final class DataApiDbTestClock extends DataApiDb
{
    /** @var list<float> */
    public array $slept = [];

    private float $clock = 1000.0;

    protected function now()
    {
        return $this->clock;
    }

    protected function sleep($seconds)
    {
        $this->slept[] = $seconds;
        $this->clock  += $seconds;
    }
}
