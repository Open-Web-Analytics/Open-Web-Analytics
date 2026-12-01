<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\Exception\SqsException;
use OWA\Core\IntakeMessage;
use OWA\Module\Sqs\Classes\Sqs;
use OWA\Module\Sqs\Classes\SqsQueue;

/**
 * The SQS tracking intake against the contract, each SDK call
 * answered by Aws\MockHandler and recorded: what OWA asks SQS to do, without
 * AWS. tests/SqsLiveTest.php runs the same contract against real queues.
 *
 * No database: this runs in CI.
 */
final class SqsQueueTest extends TestCase
{
    private const MAIN = 'https://sqs.us-east-1.amazonaws.com/123456789012/owa-tracker-ingest-test';
    private const DLQ  = self::MAIN . '-dlq';

    private MockHandler $mock;

    /** @var array<int, array{0:string,1:array}> command name and its arguments, in order */
    private array $sent = [];

    /** @var array<string,mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach ([['sqs', 'region'], ['base', 'request_type']] as [$m, $k]) {
            $this->saved["$m.$k"] = \OWA\Core\CoreAPI::getSetting($m, $k);
        }
        \OWA\Core\CoreAPI::setSetting('sqs', 'region', 'us-east-1');

        $this->mock = new MockHandler();
        Sqs::$handler = $this->mock;
    }

    protected function tearDown(): void
    {
        Sqs::$handler = null;

        foreach ($this->saved as $id => $value) {
            [$m, $k] = explode('.', $id);
            \OWA\Core\CoreAPI::setSetting($m, $k, $value);
        }
    }

    /** Queue SDK answers; each records the command it answered. */
    private function answers(...$results): void
    {
        foreach ($results as $r) {
            $this->mock->append(function (CommandInterface $cmd) use ($r) {
                $this->sent[] = [$cmd->getName(), $cmd->toArray()];

                if ($r instanceof \Throwable) {
                    return $r;
                }

                return new Result($r);
            });
        }
    }

    private static function sqsError(string $code, CommandInterface $cmd = null): SqsException
    {
        return new SqsException($code, $cmd ?? new \Aws\Command('X'), ['code' => $code, 'message' => $code]);
    }

    /** A queue whose URL is already known, so a test's first answer is its own call. */
    private function queue(array $map = []): SqsQueue
    {
        $q = new SqsQueue($map + ['name' => 'owa-tracker-ingest-test']);

        $ref = new ReflectionProperty($q, 'url');
        $ref->setValue($q, self::MAIN);

        $dlq = $q->deadLetterQueue();
        $ref->setValue($dlq, self::DLQ);

        return $q;
    }

    private static function envelope(string $n): array
    {
        return ['v' => 1, 'type' => 'page_view', 'properties' => ['n' => $n], 'queued_at' => 1];
    }

    // ---------------------------------------------------------------------
    // Names
    // ---------------------------------------------------------------------

    /**
     * @covers-setting base.db_name
     */
    public function testTheNameIsDerivedFromWhereTheBeaconsLand(): void
    {
        $saved = \OWA\Core\CoreAPI::getSetting('base', 'db_name');

        try {
            $a = Sqs::queueName();
            $this->assertMatchesRegularExpression('/^owa-tracker-ingest-[0-9a-f]{12}$/', $a);
            $this->assertSame($a, Sqs::queueName(), 'the same every time');

            \OWA\Core\CoreAPI::setSetting('base', 'db_name', $saved . '_other');
            $this->assertNotSame($a, Sqs::queueName(), 'another database, another queue');
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'db_name', $saved);
        }

        $this->assertSame($a . '-dlq', Sqs::deadLetterName($a));
    }

    /** The name a queue was created under while the ns setting had its default, owa_. */
    public function testTheNameIsTheOneTheDefaultPrefixGave(): void
    {
        $id = \OWA\Core\CoreAPI::getSetting('base', 'db_host') . '|' . \OWA\Core\CoreAPI::getSetting('base', 'db_name') . '|owa_';

        $this->assertSame('owa-tracker-ingest-' . substr(hash('sha256', $id), 0, 12), Sqs::queueName());
    }

    public function testThereIsNoQueueNameSetting(): void
    {
        $settings = require dirname(__DIR__) . '/modules/Sqs/settings.php';

        $this->assertSame(['region', 'provisioned'], array_keys($settings['settings']));
    }

    // ---------------------------------------------------------------------
    // Provisioning
    // ---------------------------------------------------------------------

    /** The dead-letter queue first, then the main one redriving to it: 6 receives, 14 days. */
    public function testProvisioningCreatesBothQueuesWithTheRedrive(): void
    {
        $this->answers(
            ['QueueUrl' => self::DLQ],
            ['Attributes' => ['QueueArn' => 'arn:aws:sqs:us-east-1:123456789012:owa-tracker-ingest-test-dlq']],
            ['QueueUrl' => self::MAIN]
        );

        $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);

        $this->assertTrue($q->provision());

        $this->assertSame(['CreateQueue', 'GetQueueAttributes', 'CreateQueue'], array_column($this->sent, 0));
        $this->assertSame('owa-tracker-ingest-test-dlq', $this->sent[0][1]['QueueName']);
        $this->assertSame('1209600', $this->sent[0][1]['Attributes']['MessageRetentionPeriod']);
        $this->assertArrayNotHasKey('RedrivePolicy', $this->sent[0][1]['Attributes'], 'a dead-letter queue has none');

        $main = $this->sent[2][1];
        $this->assertSame('owa-tracker-ingest-test', $main['QueueName']);
        $this->assertSame('1209600', $main['Attributes']['MessageRetentionPeriod']);
        $this->assertSame([
            'deadLetterTargetArn' => 'arn:aws:sqs:us-east-1:123456789012:owa-tracker-ingest-test-dlq',
            'maxReceiveCount'     => 6,
        ], json_decode($main['Attributes']['RedrivePolicy'], true));

        $this->assertSame(self::MAIN, $q->url(false));
    }

    /** A queue that exists with other attributes -- a limit changed -- is updated, not refused. */
    public function testProvisioningAQueueThatExistsDifferentlyUpdatesIt(): void
    {
        $this->answers(
            ['QueueUrl' => self::DLQ],
            ['Attributes' => ['QueueArn' => 'arn:dlq']],
            self::sqsError('QueueAlreadyExists'),
            ['QueueUrl' => self::MAIN],
            []
        );

        $this->assertTrue((new SqsQueue(['name' => 'owa-tracker-ingest-test']))->provision());
        $this->assertSame(['CreateQueue', 'GetQueueAttributes', 'CreateQueue', 'GetQueueUrl', 'SetQueueAttributes'],
            array_column($this->sent, 0));
        $this->assertSame(self::MAIN, $this->sent[4][1]['QueueUrl']);
    }

    public function testAProvisioningFailureIsReportedNotThrown(): void
    {
        $this->answers(self::sqsError('AccessDenied'));

        $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);

        $this->assertFalse($q->provision());
        $this->assertSame('AccessDenied', $q->lastError());
    }

    /** Without the constant or a provisioning record, GetQueueUrl once per queue object. */
    public function testTheUrlIsLookedUpOnceWhenNothingNamesIt(): void
    {
        $this->answers(['QueueUrl' => self::MAIN], [], []);

        $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);
        $q->send(self::envelope('a'));
        $q->send(self::envelope('b'));

        $this->assertSame(['GetQueueUrl', 'SendMessage', 'SendMessage'], array_column($this->sent, 0));
    }

    /**
     * What provisioning recorded names both queues: no lookup at all.
     *
     * @covers-setting sqs.provisioned
     */
    public function testTheProvisioningRecordNamesTheUrls(): void
    {
        $was = \OWA\Core\CoreAPI::getSetting('sqs', 'provisioned');
        \OWA\Core\CoreAPI::setSetting('sqs', 'provisioned', ['ok' => true, 'main' => self::MAIN, 'dlq' => self::DLQ]);

        try {
            $this->answers([], []);

            $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);
            $q->send(self::envelope('a'));
            $q->deadLetterQueue()->send(self::envelope('b'));

            $this->assertSame(['SendMessage', 'SendMessage'], array_column($this->sent, 0));
            $this->assertSame(self::DLQ, $this->sent[1][1]['QueueUrl']);

            // A record for another queue -- the database moved -- is not used for this one.
            $this->answers(['QueueUrl' => self::MAIN . '-other']);
            $this->assertSame(self::MAIN . '-other', (new SqsQueue(['name' => 'owa-tracker-ingest-other']))->url(false));
            $this->assertSame('GetQueueUrl', $this->sent[2][0]);
        } finally {
            \OWA\Core\CoreAPI::setSetting('sqs', 'provisioned', $was);
        }
    }

    /** A queue that does not exist yet is created on first use, as the file queue makes its directories: by the CLI. */
    public function testAMissingQueueIsProvisionedOnFirstUse(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'cli');

        $this->answers(
            self::sqsError('AWS.SimpleQueueService.NonExistentQueue'),
            ['QueueUrl' => self::DLQ],
            ['Attributes' => ['QueueArn' => 'arn:dlq']],
            ['QueueUrl' => self::MAIN],
            []
        );

        $this->assertTrue((new SqsQueue(['name' => 'owa-tracker-ingest-test']))->send(self::envelope('a')));
        $this->assertSame(['GetQueueUrl', 'CreateQueue', 'GetQueueAttributes', 'CreateQueue', 'SendMessage'],
            array_column($this->sent, 0));
    }

    /** log.php never creates queues: a missing one is a failed send, and says where queues are made. */
    public function testLogPhpDoesNotProvisionAMissingQueue(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'tracking');

        $this->answers(self::sqsError('AWS.SimpleQueueService.NonExistentQueue'));

        $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);

        $this->assertFalse($q->send(self::envelope('a')));
        $this->assertSame(['GetQueueUrl'], array_column($this->sent, 0), 'no CreateQueue');
        $this->assertStringContainsString('cmd=tracker-ingest-provision', (string) $q->lastError());
    }

    // ---------------------------------------------------------------------
    // The client
    // ---------------------------------------------------------------------

    /** On log.php's path SQS gets seconds, not minutes, and one retry; the CLI waits longer. */
    public function testTheHttpLimitsFollowTheRequestsRole(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'tracking');

        $args = Sqs::clientArgs('us-east-1');
        $this->assertSame(['connect_timeout' => 1, 'timeout' => 3], $args['http']);
        $this->assertSame(1, $args['retries']);

        $this->answers([]);
        $this->queue()->send(self::envelope('a'));
        $this->assertSame(3, $this->sent[0][1]['@http']['timeout'] ?? null, 'the limits reach the request');
        $this->assertSame(1, $this->sent[0][1]['@http']['connect_timeout'] ?? null);

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'cli');

        $args = Sqs::clientArgs('us-east-1');
        $this->assertSame(['connect_timeout' => 5, 'timeout' => 30], $args['http']);
        $this->assertSame(3, $args['retries']);
    }

    // ---------------------------------------------------------------------
    // The contract
    // ---------------------------------------------------------------------

    public function testSendPutsTheEnvelopeOnTheQueue(): void
    {
        $this->answers([], []);

        $q = $this->queue();
        $this->assertTrue($q->send(self::envelope('a')));
        $this->assertTrue($q->send(self::envelope('b'), 3600, true));

        $this->assertSame(self::envelope('a'), json_decode($this->sent[0][1]['MessageBody'], true));
        $this->assertSame(0, $this->sent[0][1]['DelaySeconds']);
        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0][1]);

        $this->assertSame(900, $this->sent[1][1]['DelaySeconds'], 'SQS\'s longest delay');
        $this->assertSame('1', $this->sent[1][1]['MessageAttributes']['owa_replayed']['StringValue']);
    }

    /** A lookup that fails any way at all -- not only an SQS error -- is a failed send, never a throw on log.php's path. */
    public function testAnyLookupFailureIsReportedNotThrown(): void
    {
        $this->answers(new \RuntimeException('connection refused'));

        $q = new SqsQueue(['name' => 'owa-tracker-ingest-test']);

        $this->assertFalse($q->send(self::envelope('a')));
        $this->assertSame('connection refused', $q->lastError());
    }

    public function testAFailedSendReturnsFalse(): void
    {
        $this->answers(self::sqsError('ServiceUnavailable'));

        $this->assertFalse($this->queue()->send(self::envelope('a')));
    }

    /** Ten at a time, until $max or an empty answer; the count is SQS's own. */
    public function testReceiveGathersPagesAndReadsTheMessages(): void
    {
        $page = fn (int $from, int $n) => ['Messages' => array_map(fn ($i) => [
            'ReceiptHandle' => "r$i",
            'Body'          => json_encode(self::envelope("m$i")),
            'Attributes'    => ['ApproximateReceiveCount' => '3'],
        ], range($from, $from + $n - 1))];

        $this->answers($page(1, 10), $page(11, 4), []);

        $got = $this->queue()->receive(100, 300);

        $this->assertCount(14, $got);
        $this->assertSame(['ReceiveMessage', 'ReceiveMessage', 'ReceiveMessage'], array_column($this->sent, 0));
        $this->assertSame(10, $this->sent[0][1]['MaxNumberOfMessages']);
        $this->assertSame(300, $this->sent[0][1]['VisibilityTimeout']);
        $this->assertSame('r1', $got[0]->receipt);
        $this->assertSame(self::envelope('m1'), $got[0]->envelope);
        $this->assertSame(3, $got[0]->receive_count);
        $this->assertFalse($got[0]->replayed);
    }

    /** A received message as SQS sends it: with the attribute digest the SDK checks. */
    private static function signed(array $m): array
    {
        if (!empty($m['MessageAttributes'])) {
            $md5 = new ReflectionMethod(\Aws\Sqs\SqsClient::class, 'calculateMessageAttributesMd5');
            $m['MD5OfMessageAttributes'] = $md5->invoke(null, $m);
        }

        return $m;
    }

    public function testADeadLettersAttributesAreRead(): void
    {
        $this->answers(['Messages' => [self::signed([
            'ReceiptHandle'     => 'r',
            'Body'              => 'O:9:"owa_event":0:{}',
            'Attributes'        => ['ApproximateReceiveCount' => '1'],
            'MessageAttributes' => [
                'owa_reason'   => ['DataType' => 'String', 'StringValue' => 'gave up'],
                'owa_dead_at'  => ['DataType' => 'String', 'StringValue' => '1700000000'],
                'owa_replayed' => ['DataType' => 'String', 'StringValue' => '1'],
            ],
        ])]], []);

        $m = $this->queue()->deadLetterQueue()->receive(10, 300)[0];

        $this->assertNull($m->envelope, 'a body that is not an envelope');
        $this->assertSame('O:9:"owa_event":0:{}', $m->raw);
        $this->assertSame('gave up', $m->reason);
        $this->assertSame(1700000000, $m->dead_at);
        $this->assertTrue($m->replayed);
    }

    public function testAckDeletesAndReleaseHidesForTheDelay(): void
    {
        $this->answers([], [], []);

        $q = $this->queue();
        $m = new IntakeMessage('rh', self::envelope('a'), 1);

        $this->assertTrue($q->ack($m));
        $this->assertTrue($q->release($m, 21600));
        $this->assertTrue($q->release($m, 999999));

        $this->assertSame(['DeleteMessage', 'rh'], [$this->sent[0][0], $this->sent[0][1]['ReceiptHandle']]);
        $this->assertSame('ChangeMessageVisibility', $this->sent[1][0]);
        $this->assertSame(21600, $this->sent[1][1]['VisibilityTimeout']);
        $this->assertSame(43200, $this->sent[2][1]['VisibilityTimeout'], 'SQS\'s longest visibility');
    }

    /** To the dead-letter queue with why and when, then off the main one; a body that never decoded goes as it was. */
    public function testADeadLetterIsSentOnThenDeleted(): void
    {
        $this->answers([], [], [], []);

        $q = $this->queue();

        $this->assertTrue($q->deadLetter(new IntakeMessage('rh', self::envelope('a'), 6, '', true), 'Not ingested in 6 attempts.'));
        $this->assertTrue($q->deadLetter(new IntakeMessage('rh2', null, 1, 'garbage'), 'Not an envelope.'));

        $this->assertSame(['SendMessage', 'DeleteMessage', 'SendMessage', 'DeleteMessage'], array_column($this->sent, 0));
        $this->assertSame(self::DLQ, $this->sent[0][1]['QueueUrl']);
        $this->assertSame('Not ingested in 6 attempts.', $this->sent[0][1]['MessageAttributes']['owa_reason']['StringValue']);
        $this->assertSame('1', $this->sent[0][1]['MessageAttributes']['owa_replayed']['StringValue']);
        $this->assertSame(self::MAIN, $this->sent[1][1]['QueueUrl']);
        $this->assertSame('garbage', $this->sent[2][1]['MessageBody']);
    }

    /** If the dead letter is not written, the message stays on the main queue. */
    public function testADeadLetterThatCannotBeSentIsNotDeleted(): void
    {
        $this->answers(self::sqsError('ServiceUnavailable'));

        $this->assertFalse($this->queue()->deadLetter(new IntakeMessage('rh', self::envelope('a'), 6), 'x'));
        $this->assertSame(['SendMessage'], array_column($this->sent, 0));
    }

    public function testADeadLetterQueueHasNoneOfItsOwn(): void
    {
        $this->assertNull($this->queue()->deadLetterQueue()->deadLetterQueue());
    }

    public function testEmptinessAndStatsComeFromTheQueueAttributes(): void
    {
        $this->answers(
            ['Attributes' => ['ApproximateNumberOfMessages' => '0']],
            ['Attributes' => ['ApproximateNumberOfMessages' => '4']],
            ['Attributes' => ['ApproximateNumberOfMessages' => '4',
                'ApproximateNumberOfMessagesNotVisible' => '2', 'ApproximateNumberOfMessagesDelayed' => '1']]
        );

        $q = $this->queue();

        $this->assertTrue($q->isProbablyEmpty());
        $this->assertFalse($q->isProbablyEmpty());
        $this->assertSame(['messages' => 7, 'oldest_age' => null, 'error' => null], $q->stats());
    }

    /** Attributes that cannot be read are not an empty queue: messages is null, and error says why. */
    public function testStatsSayWhyTheQueueCouldNotBeRead(): void
    {
        $this->answers(self::sqsError('AccessDenied'));

        $this->assertSame(['messages' => null, 'oldest_age' => null, 'error' => 'AccessDenied'], $this->queue()->stats());
    }

    public function testTheLastErrorCanBeCleared(): void
    {
        $this->answers(self::sqsError('AccessDenied'));

        $q = $this->queue();
        $q->send(self::envelope('a'));
        $this->assertSame('AccessDenied', $q->lastError());

        $q->clearLastError();
        $this->assertNull($q->lastError());
    }

    /** A body past SQS's limit is refused before any request. */
    public function testAnOversizeEnvelopeIsRefusedWithoutARequest(): void
    {
        $q   = $this->queue();
        $big = self::envelope(str_repeat('x', SqsQueue::MAX_BODY_BYTES));

        $this->assertSame(SqsQueue::MAX_BODY_BYTES, $q->maxMessageBytes());
        $this->assertLessThanOrEqual(262144 - 1024, SqsQueue::MAX_BODY_BYTES, 'room for the message attributes');
        $this->assertFalse($q->send($big));
        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('limit', (string) $q->lastError());
    }

    /** A queue nobody can reach is not empty: the drain must not skip a minute it cannot see. */
    public function testAnUnreachableQueueIsNotEmpty(): void
    {
        $this->answers(self::sqsError('ServiceUnavailable'));

        $this->assertFalse($this->queue()->isProbablyEmpty());
    }

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    public function testCredentialsAreNeverStored(): void
    {
        $this->assertStringContainsString('default chain', Sqs::credentialSource());

        $settings = require dirname(__DIR__) . '/modules/Sqs/settings.php';
        $this->assertSame([], array_filter(array_keys($settings['settings']),
            fn ($k) => preg_match('/key|secret|credential/i', $k)));
    }

    /** Saving the region provisions the queues; saving anything else, or another module's, does not. */
    public function testSavingTheRegionProvisions(): void
    {
        $module = new \OWA\Module\Sqs\Module();
        $d      = \OWA\Core\CoreAPI::getEventDispatch();
        $saved  = function (string $m, array $keys) use ($d) {
            $e = $d->makeEvent('base.install_settings_saved');
            $e->set('module', $m);
            $e->set('keys', $keys);
            return $e;
        };

        $module->onSettingsSaved($saved('base', ['region']));
        $module->onSettingsSaved($saved('sqs', ['provisioned']));
        $this->assertSame([], $this->sent);

        $this->answers(
            ['QueueUrl' => self::DLQ],
            ['Attributes' => ['QueueArn' => 'arn:dlq']],
            ['QueueUrl' => self::MAIN]
        );

        $c = \OWA\Core\CoreAPI::configSingleton();

        try {
            $this->assertSame(OWA_EHS_EVENT_HANDLED, $module->onSettingsSaved($saved('sqs', ['region'])));
            $this->assertSame(['CreateQueue', 'GetQueueAttributes', 'CreateQueue'], array_column($this->sent, 0));

            $outcome = (array) \OWA\Core\CoreAPI::getSetting('sqs', 'provisioned');
            $this->assertTrue($outcome['ok'], 'recorded for the settings screen');
            $this->assertSame(self::MAIN, $outcome['main']);
        } finally {
            // provision() records its outcome where the settings screen reads it.
            $c->set('sqs', 'provisioned', null);
            if (owa_test_db_available()) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DELETE FROM %s WHERE module = ? AND name = ?',
                    \OWA\Core\CoreAPI::entityFactory('base.setting')->getTableName()), ['sqs', 'provisioned']);
            }
        }
    }

    public function testTheTypeIsRegisteredForTheIntakeSetting(): void
    {
        $module = new \OWA\Module\Sqs\Module();

        $this->assertSame(SqsQueue::class,
            \OWA\Core\CoreAPI::serviceSingleton()->getMapValue('event_queue_types', 'sqs')[0]);
        $this->assertSame('sqs', $module->name);
    }
}
