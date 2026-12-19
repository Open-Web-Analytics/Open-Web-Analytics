<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\IntakeMessage;
use OWA\Core\IntakeQueue;
use OWA\Module\Base\Classes\Event;
use OWA\Module\Base\Classes\TrackerIngest;

/**
 * The tracker-ingest intake: the envelope, which
 * setting queues, which queue type is used, and what the drain does with each
 * message.
 *
 * The drain runs against an in-memory queue, and its ingest against a
 * processor this test registers, so no beacon is written anywhere.
 */
final class TrackerIngestTest extends TestCase
{
    private const TYPE = 'zz_intake_test';

    /** @var array<string,mixed> settings to restore */
    private array $saved = [];

    /** @var array<string,mixed> each module's stored schema version, to restore */
    private array $schemas = [];

    protected function setUp(): void
    {
        \OWA\Core\CoreAPI::rememberSiteRegistration(self::SITE, true);

        foreach (['queue_tracking_events', 'server_role', 'raw_retention_months', 'anonymize_ips', 'excluded_ips'] as $key) {
            $this->saved[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
        }

        // A schema behind queues every beacon: each module's is made current,
        // since without a database (CI's PHPUnit job) none is stored.
        $c = \OWA\Core\CoreAPI::configSingleton();

        foreach ((fn () => $this->modules)->call(\OWA\Core\CoreAPI::serviceSingleton()) as $name => $module) {
            $this->schemas[$name] = $c->get($name, 'schema_version');
            $c->set($name, 'schema_version', (int) $module->required_schema_version);
        }

        // A schema behind queues every beacon: each module's is made current,
        // since without a database (CI's PHPUnit job) none is stored.
        $c = \OWA\Core\CoreAPI::configSingleton();

        foreach ((fn () => $this->modules)->call(\OWA\Core\CoreAPI::serviceSingleton()) as $name => $module) {
            $this->schemas[$name] = $c->get($name, 'schema_version');
            $c->set($name, 'schema_version', (int) $module->required_schema_version);
        }

        IntakeTestProcessor::$outcome = 'ok';
        IntakeTestProcessor::$seen    = [];
        IntakeTestProcessor::$ips     = [];

        $s = \OWA\Core\CoreAPI::serviceSingleton();
        $s->setMapValue('actions', 'test.intakeProcessor',
            ['class_name' => IntakeTestProcessor::class, 'file' => __FILE__]);
        $s->setMapValue('event_processors', \OWA\Core\CoreAPI::trackingDispatchName(self::TYPE), 'test.intakeProcessor');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            \OWA\Core\CoreAPI::setSetting('base', $key, $value);
        }

        foreach ($this->schemas as $name => $version) {
            \OWA\Core\CoreAPI::configSingleton()->set($name, 'schema_version', $version);
        }

        foreach ($this->schemas as $name => $version) {
            \OWA\Core\CoreAPI::configSingleton()->set($name, 'schema_version', $version);
        }

        TrackerIngest::$queue   = null;
        TrackerIngest::$backend = null;
        \OWA\Core\CoreAPI::forgetRegisteredSites();

        $s = \OWA\Core\CoreAPI::serviceSingleton();
        $s->setMapValue('event_processors', \OWA\Core\CoreAPI::trackingDispatchName(self::TYPE), null);
        $s->setMapValue('actions', 'test.intakeProcessor', null);
    }

    /** A site the drain's site check answers for without a database (setUp()). */
    const SITE = 'tracker-ingest-test-site';

    private function event(array $properties = []): Event
    {
        $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
        $event->setEventType(self::TYPE);
        $event->setProperties($properties + ['page_url' => 'https://example.test/', 'site_id' => self::SITE]);

        return $event;
    }

    /** An event as the drain reads it back from the queue. */
    private function queued(array $properties): Event
    {
        return TrackerIngest::event(TrackerIngest::envelope($this->event($properties)));
    }

    private function message(array $envelope = null, int $count = 1): IntakeMessage
    {
        return new IntakeMessage('r1', $envelope ?? TrackerIngest::envelope($this->event()), $count, 'raw line');
    }

    // ---------------------------------------------------------------------
    // The envelope
    // ---------------------------------------------------------------------

    public function testAnEventRoundTripsThroughItsEnvelope(): void
    {
        $sent     = $this->event(['site_id' => 'abc']);
        $envelope = TrackerIngest::envelope($sent);

        $this->assertSame(['v', 'type', 'properties', 'queued_at'], array_keys($envelope));
        $this->assertSame(1, $envelope['v']);
        $this->assertNotFalse(json_encode($envelope), 'it is JSON, not a PHP object');

        $back = TrackerIngest::event(json_decode(json_encode($envelope), true));

        $this->assertSame(self::TYPE, $back->getEventType());
        $this->assertSame((string) $sent->getGuid(), (string) $back->getGuid());
        $this->assertSame('abc', $back->get('site_id'));
        $this->assertSame(\OWA\Core\CoreAPI::trackingDispatchName(self::TYPE), $back->getDispatchName());
    }

    public function testAnEnvelopeThisVersionDoesNotReadIsRefused(): void
    {
        $good = TrackerIngest::envelope($this->event());

        foreach ([
            'a later version'       => ['v' => 2] + $good,
            'no type'               => array_diff_key($good, ['type' => 1]),
            'properties not a list' => ['properties' => 'x'] + $good,
        ] as $why => $envelope) {
            $this->assertNull(TrackerIngest::event($envelope), $why);
        }
    }

    /** guid and timestamp are numeric (Event::loadFromArray()); anything else is not taken from the properties. */
    public function testANonNumericGuidInTheEnvelopeIsNotTaken(): void
    {
        $envelope = TrackerIngest::envelope($this->event());
        $envelope['properties']['guid'] = '1 OR 1=1';

        $this->assertNotSame('1 OR 1=1', (string) TrackerIngest::event($envelope)->getGuid());
    }

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    /**
     * queue_tracking_events decides, except on a collector, which always queues.
     *
     * @covers-setting base.queue_tracking_events
     * @covers-setting base.server_role
     */
    public function testQueueTrackingEventsDecidesAndACollectorAlwaysQueues(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', 'full');

        \OWA\Core\CoreAPI::setSetting('base', 'queue_tracking_events', false);
        $this->assertFalse(TrackerIngest::isQueued());

        \OWA\Core\CoreAPI::setSetting('base', 'queue_tracking_events', true);
        $this->assertTrue(TrackerIngest::isQueued());

        \OWA\Core\CoreAPI::setSetting('base', 'queue_tracking_events', false);
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', 'collector');
        $this->assertTrue(TrackerIngest::isQueued(), 'a collector has no database to write a beacon to');
    }

    /**
     * New code must not write against an old schema: while it is behind, every beacon waits for the drain, which waits too.
     *
     * @covers-setting base.schema_version
     */
    public function testASchemaBehindQueues(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', 'full');
        \OWA\Core\CoreAPI::setSetting('base', 'queue_tracking_events', false);

        $c    = \OWA\Core\CoreAPI::configSingleton();
        $base = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $was  = $c->get('base', 'schema_version');

        try {
            $this->assertFalse(TrackerIngest::isQueued());
            $c->set('base', 'schema_version', (int) $base->required_schema_version - 1);
            $this->assertTrue(TrackerIngest::isQueued(), 'the schema is behind');
        } finally {
            $c->set('base', 'schema_version', $was);
        }

        $this->assertFalse(TrackerIngest::isQueued());
    }

    public function testTheDefaultIsNotQueued(): void
    {
        $settings = require dirname(__DIR__) . '/modules/Base/settings.php';

        $this->assertFalse($settings['settings']['queue_tracking_events']['default']);
    }

    public function testTheIntakeIsTheFileQueueByDefault(): void
    {
        $this->assertSame('file', TrackerIngest::backend(), 'no queue module constant is set in this process');
        $this->assertInstanceOf(\OWA\Module\Base\Classes\FileEventQueue::class, TrackerIngest::queue());
    }

    public function testAnUnknownQueueTypeIsAnError(): void
    {
        TrackerIngest::$backend = 'zz-no-such-type';

        $this->expectExceptionMessage('no module registers that queue type');
        TrackerIngest::queue();
    }

    /** A registered type that does not meet the contract is refused, not used. */
    public function testATypeThatIsNotAnIntakeIsAnError(): void
    {
        \OWA\Core\CoreAPI::serviceSingleton()->setMapValue('event_queue_types', 'zz-not-an-intake',
            [NotAnIntake::class, __FILE__, []]);
        TrackerIngest::$backend = 'zz-not-an-intake';

        try {
            $this->expectExceptionMessage('does not implement the tracking intake contract');
            TrackerIngest::queue();
        } finally {
            \OWA\Core\CoreAPI::serviceSingleton()->setMapValue('event_queue_types', 'zz-not-an-intake', null);
        }
    }

    // ---------------------------------------------------------------------
    // The drain, one message at a time
    // ---------------------------------------------------------------------

    public function testAnIngestedMessageIsAcked(): void
    {
        $q = new MemoryIntake();

        $this->assertSame('ingested', TrackerIngest::ingestMessage($q, $this->message()));
        $this->assertSame(['ack'], array_column($q->calls, 0));
        $this->assertSame([self::TYPE], IntakeTestProcessor::$seen);
    }

    /** A handler failure is a retry after the back-off step for its attempt; about 7.3 hours from first to last. */
    public function testAFailedIngestIsReleasedWithBackOff(): void
    {
        IntakeTestProcessor::$outcome = 'failed';
        $q = new MemoryIntake();

        foreach ([1 => 60, 2 => 300, 3 => 900, 4 => 3600, 5 => 21600] as $count => $delay) {
            $q->calls = [];
            $this->assertSame('released', TrackerIngest::ingestMessage($q, $this->message(null, $count)));
            $this->assertSame([['release', $delay]], $q->calls, "attempt $count");
        }

        $this->assertSame(26460, array_sum(TrackerIngest::BACKOFF));
        $this->assertLessThanOrEqual(43200, max(TrackerIngest::BACKOFF), 'no step past SQS\'s 12-hour visibility limit');
    }

    /** The last attempt's failure is dead-lettered at once: another wait would only delay it. */
    public function testAFailureOnTheLastAttemptIsDeadLettered(): void
    {
        IntakeTestProcessor::$outcome = 'failed';
        $q = new MemoryIntake();

        $this->assertSame('dead', TrackerIngest::ingestMessage($q, $this->message(null, TrackerIngest::MAX_RECEIVES)));
        $this->assertSame([['dead', 'Not ingested in 6 attempts.']], $q->calls);
    }

    public function testAnIngestThatThrowsIsReleased(): void
    {
        IntakeTestProcessor::$outcome = 'throw';
        $q = new MemoryIntake();

        $this->assertSame('released', TrackerIngest::ingestMessage($q, $this->message()));
    }

    /** The receive limit is the queue's (its redrive): the drain does not count, it ingests what it is handed. */
    public function testTheDrainDoesNotEnforceTheReceiveLimit(): void
    {
        $q = new MemoryIntake();

        $this->assertSame('ingested', TrackerIngest::ingestMessage($q, $this->message(null, 99)));
    }

    public function testAMessageThatIsNotAnEnvelopeIsDeadLettered(): void
    {
        $q = new MemoryIntake();

        $this->assertSame('dead', TrackerIngest::ingestMessage($q, new IntakeMessage('r', null, 1, 'O:9:"owa_event"')));
        $this->assertSame('dead', TrackerIngest::ingestMessage($q, $this->message(['v' => 9])));
        $this->assertSame([], IntakeTestProcessor::$seen);
    }

    /** cmd=server-check's test message is deleted, not ingested or dead-lettered, and counted as discarded. */
    public function testAServerCheckMessageIsDeleted(): void
    {
        $check = ['v' => 0, 'type' => TrackerIngest::CHECK_TYPE, 'properties' => ['check' => 'abc'], 'queued_at' => 1];

        $q = new MemoryIntake();
        $this->assertSame('discarded', TrackerIngest::ingestMessage($q, new IntakeMessage('r', $check, 1)));
        $this->assertSame([['ack']], $q->calls);
        $this->assertSame([], IntakeTestProcessor::$seen);

        $q = new MemoryIntake();
        $q->pending = [$this->message(), new IntakeMessage('r', $check, 1)];
        TrackerIngest::$queue = $q;

        $this->assertSame(['ingested' => 1, 'released' => 0, 'dead' => 0, 'discarded' => 1], TrackerIngest::drain(time() + 30));
    }

    public function testTheDrainStopsWhenTheQueueIsEmpty(): void
    {
        $q = new MemoryIntake();
        $q->pending = [$this->message(), $this->message(), $this->message()];
        TrackerIngest::$queue = $q;

        $this->assertSame(['ingested' => 3, 'released' => 0, 'dead' => 0, 'discarded' => 0], TrackerIngest::drain(time() + 30));
    }

    public function testAQuietQueueIsNotReceivedFrom(): void
    {
        $q = new MemoryIntake();
        TrackerIngest::$queue = $q;

        TrackerIngest::drain(time() + 30);

        $this->assertSame(0, $q->receives);
    }

    // ---------------------------------------------------------------------
    // Replay
    // ---------------------------------------------------------------------

    /** @return array{0: MemoryIntake, 1: MemoryIntake} the main queue, its dead letters loaded */
    private function deadLetters(): array
    {
        $main = new MemoryIntake();
        $main->dlq->pending = [
            new IntakeMessage('fresh', TrackerIngest::envelope($this->event(['n' => 'fresh'])), 6, '', false, 'Not ingested in 6 attempts.', time()),
            new IntakeMessage('again', TrackerIngest::envelope($this->event(['n' => 'again'])), 6, '', true, 'Not ingested in 6 attempts.', time()),
            new IntakeMessage('bad', null, 1, 'O:9:"owa_event"', false, 'Not a tracker-ingest envelope this version reads.', time()),
        ];
        TrackerIngest::$queue = $main;

        return [$main, $main->dlq];
    }

    /** Daily: each dead letter goes back once, marked; one replayed before stays; one that never decoded stays. */
    public function testTheDailyReplaySendsEachDeadLetterBackOnce(): void
    {
        [$main, $dlq] = $this->deadLetters();

        $this->assertSame(['replayed' => 1, 'kept' => 1, 'unreadable' => 1, 'expired' => 0], TrackerIngest::replay(true, time() + 30));

        $this->assertCount(1, $main->calls);
        $this->assertSame('send', $main->calls[0][0]);
        $this->assertSame('fresh', $main->calls[0][1]['properties']['n']);
        $this->assertSame(0, $main->calls[0][2], 'due at once');
        $this->assertTrue($main->calls[0][3], 'marked as replayed');

        $this->assertSame([
            ['ack'],
            ['release', TrackerIngest::REPLAY_RECHECK],
            ['release', TrackerIngest::REPLAY_RECHECK],
        ], $dlq->calls, 'what stays is released past this run, not left to loop');
    }

    /** By hand, after the cause is fixed: everything that decodes, replayed before or not. */
    public function testAReplayByHandSendsEverythingThatDecodes(): void
    {
        [$main, $dlq] = $this->deadLetters();

        $this->assertSame(['replayed' => 2, 'kept' => 0, 'unreadable' => 1, 'expired' => 0], TrackerIngest::replay(false, time() + 30));
        $this->assertSame(['fresh', 'again'], array_map(fn ($c) => $c[1]['properties']['n'], $main->calls));
    }

    /** Dead letters of events two years old, beside the three of deadLetters(). */
    private function oldDeadLetters(MemoryIntake $dlq): void
    {
        $old = time() - 730 * 86400;

        // Its edge receipt, in microseconds, is the event's time.
        $by_ts = TrackerIngest::envelope($this->event(['n' => 'old-ts', 'ts' => $old * 1000000]));
        $by_ts['queued_at'] = time();

        // Without one, when it was queued.
        $by_queued = TrackerIngest::envelope($this->event(['n' => 'old-queued']));
        $by_queued['queued_at'] = $old;

        $dlq->pending[] = new IntakeMessage('old-ts', $by_ts, 6, '', false, 'Not ingested in 6 attempts.', time());
        $dlq->pending[] = new IntakeMessage('old-queued', $by_queued, 6, '', true, 'Not ingested in 6 attempts.', time());
        // One that never decoded, by when it was dead-lettered.
        $dlq->pending[] = new IntakeMessage('old-bad', null, 1, 'O:9:"owa_event"', false, 'Not a tracker-ingest envelope this version reads.', $old);
    }

    /** raw_retention_months unset: an old dead letter is replayed or kept like any other. */
    public function testWithoutARetentionWindowNoDeadLetterIsDeleted(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'raw_retention_months', null);
        [$main, $dlq] = $this->deadLetters();
        $this->oldDeadLetters($dlq);

        $this->assertSame(['replayed' => 2, 'kept' => 2, 'unreadable' => 2, 'expired' => 0], TrackerIngest::replay(true, time() + 30));
        $this->assertSame(['fresh', 'old-ts'], array_map(fn ($c) => $c[1]['properties']['n'], $main->calls));
    }

    /**
     * A 12-month window: dead letters of older events are deleted, replayed or not, by hand or daily; newer ones are not.
     *
     * @covers-setting base.raw_retention_months
     */
    public function testADeadLetterOlderThanTheRetentionWindowIsDeleted(): void
    {
        foreach ([true, false] as $once_only) {
            \OWA\Core\CoreAPI::setSetting('base', 'raw_retention_months', 12);
            [$main, $dlq] = $this->deadLetters();
            $this->oldDeadLetters($dlq);

            $counts = TrackerIngest::replay($once_only, time() + 30);

            $this->assertSame(3, $counts['expired']);
            $this->assertSame(1, $counts['unreadable'], 'the recent unreadable one is kept');
            $this->assertSame($once_only ? ['fresh'] : ['fresh', 'again'],
                array_map(fn ($c) => $c[1]['properties']['n'], $main->calls), 'no old event is sent back');
            $this->assertCount($counts['expired'] + $counts['replayed'],
                array_filter($dlq->calls, fn ($c) => $c[0] === 'ack'), 'deleted, not released');
        }
    }

    public function testAnEmptyDeadLetterQueueIsNotReceivedFrom(): void
    {
        $main = new MemoryIntake();
        TrackerIngest::$queue = $main;

        TrackerIngest::replay(true, time() + 30);

        $this->assertSame(0, $main->dlq->receives);
    }

    /** End to end on the file queue: a replayed beacon is due on the main queue at once, with a fresh count. */
    public function testAReplayedBeaconIsReceivedFromTheMainQueueAfresh(): void
    {
        $dir  = sys_get_temp_dir() . '/owa-replay-' . bin2hex(random_bytes(4)) . '/';
        $main = new \OWA\Module\Base\Classes\FileEventQueue(['path' => $dir]);
        TrackerIngest::$queue = $main;

        try {
            $main->send(TrackerIngest::envelope($this->event(['n' => 'a'])));
            $main->deadLetter($main->receive(10, 300)[0], 'gave up');

            $this->assertSame(1, TrackerIngest::replay(true, time() + 30)['replayed']);

            $got = $main->receive(10, 300);
            $this->assertCount(1, $got);
            $this->assertSame(1, $got[0]->receive_count);
            $this->assertTrue($got[0]->replayed);
            $this->assertTrue($main->deadLetterQueue()->isProbablyEmpty());
        } finally {
            TrackerIngest::$queue = null;
            unset($main, $got);
            gc_collect_cycles();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    // ---------------------------------------------------------------------
    // The commands: replay-tracker-ingest and provision-tracker-ingest
    // ---------------------------------------------------------------------

    /**
     * Run a command's action() as cli.php would, with what it logged.
     *
     * @return array{0: \OWA\Core\Controller\Cli, 1: string}
     */
    private function command(string $class, array $params = []): array
    {
        $was = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'cli');
        \OWA\Core\Controller\Cli::$exit_code = 0;

        $e     = \OWA\Core\CoreAPI::errorSingleton();
        $sinks = new ReflectionProperty($e, 'sinks');
        $held  = $sinks->getValue($e);
        $log   = fopen('php://memory', 'w+');
        $sinks->setValue($e, [['path' => null, 'stream' => $log]]);

        // The command's output too: what a person running it sees.
        $out = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $log;

        try {
            $cli = new $class($params);
            $cli->action();
        } finally {
            $sinks->setValue($e, $held);
            \OWA\Core\Controller\Cli::$output_stream = $out;
            \OWA\Core\CoreAPI::setSetting('base', 'request_type', $was);
        }

        rewind($log);

        return [$cli, (string) stream_get_contents($log)];
    }

    public function testTheReplayCommandReportsWhatItDid(): void
    {
        $this->deadLetters();

        [$cli, $log] = $this->command(\OWA\Module\Base\Controller\TrackerIngestReplayCli::class);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('ok', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('Tracker ingest dead letters: 2 replayed, 0 replayed before and kept, '
            . '1 unreadable and kept, 0 older than raw_retention_months and deleted.', $log);
    }

    public function testAScheduledReplayWithNothingToDoSaysNothing(): void
    {
        TrackerIngest::$queue = new MemoryIntake();

        [$cli, $log] = $this->command(\OWA\Module\Base\Controller\TrackerIngestReplayCli::class, ['scheduled' => true]);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertStringNotContainsString('Tracker ingest dead letters', $log);

        // By hand, the same empty queue is reported.
        [, $log] = $this->command(\OWA\Module\Base\Controller\TrackerIngestReplayCli::class);

        $this->assertStringContainsString('Tracker ingest dead letters: 0 replayed,', $log);
    }

    public function testAReplayOnAFailingQueueFails(): void
    {
        $main = new FailingMemoryIntake();
        $main->dlq->pending = [new IntakeMessage('fresh', TrackerIngest::envelope($this->event()), 6, '', false, 'gave up', time())];
        TrackerIngest::$queue = $main;

        [$cli] = $this->command(\OWA\Module\Base\Controller\TrackerIngestReplayCli::class);

        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_FAILED, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('Tracker ingest dead letters: the queue failed: the queue answered 503',
            $cli->getCliOutcome()['message']);
    }

    /** On the file queue: both queues' directories are made, and a second run is as good as the first. */
    public function testTheProvisionCommandMakesBothQueues(): void
    {
        $dir = sys_get_temp_dir() . '/owa-provision-' . bin2hex(random_bytes(4)) . '/';
        TrackerIngest::$queue = new \OWA\Module\Base\Classes\FileEventQueue(['path' => $dir]);

        try {
            foreach ([1, 2] as $run) {

                [$cli, $log] = $this->command(\OWA\Module\Base\Controller\TrackerIngestProvisionCli::class);

                $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, "run $run: " . $cli->getCliOutcome()['message']);
                $this->assertStringContainsString('Tracker ingest: ' . \OWA\Module\Base\Classes\FileEventQueue::class
                    . ' queue and its dead-letter queue are in place.', $log, "run $run");
                $this->assertDirectoryExists(TrackerIngest::$queue->queue_dir . 'unprocessed');
                $this->assertDirectoryExists(TrackerIngest::$queue->deadLetterQueue()->queue_dir . 'unprocessed');
            }
        } finally {
            TrackerIngest::$queue = null;
            gc_collect_cycles();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testAQueueThatCannotBeProvisionedFails(): void
    {
        TrackerIngest::$queue = new FailingMemoryIntake();

        [$cli, $log] = $this->command(\OWA\Module\Base\Controller\TrackerIngestProvisionCli::class);

        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_FAILED, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('Tracker ingest: the queues could not be provisioned; see the log.', $cli->getCliOutcome()['message']);
        $this->assertStringNotContainsString('are in place', $log);
    }

    // ---------------------------------------------------------------------
    // The producers
    // ---------------------------------------------------------------------

    public function testSendPutsTheEnvelopeOnTheIntake(): void
    {
        $q = new MemoryIntake();
        TrackerIngest::$queue = $q;

        $event = $this->event();
        $this->assertTrue(TrackerIngest::send($event));

        $this->assertSame('send', $q->calls[0][0]);
        $this->assertSame(TrackerIngest::envelope($event)['properties'], $q->calls[0][1]['properties']);
        $this->assertSame(0, $q->calls[0][2]);
    }

    /** The retry is the beacon as it arrived, after the first back-off step. */
    public function testARetryIsSentDelayed(): void
    {
        $q = new MemoryIntake();
        TrackerIngest::$queue = $q;

        $arrived = TrackerIngest::envelope($this->event(['n' => 'as-arrived']));
        TrackerIngest::retryLater($this->event(), $arrived);

        $this->assertSame(['send', $arrived, 60, false], $q->calls[0]);
    }

    /** notify() marks the event failed rather than queueing it anywhere. */
    // ---------------------------------------------------------------------
    // The Profile's IP rules, at the drain
    // ---------------------------------------------------------------------

    /**
     * A collector queues the address unchanged; the drain masks it when the
     * Profile anonymizes, IPv4 and IPv6. Without a database the Profile's
     * setting is the install's.
     */
    public function testTheDrainMasksTheAddressWhenTheProfileAnonymizes(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'anonymize_ips', true);

        foreach (['203.0.113.77' => '203.0.113.0', '2001:db8:1:2:3:4:5:6' => '2001:db8:1:2::'] as $sent => $stored) {
            $this->assertTrue(TrackerIngest::ingest($this->queued(['ip_address' => $sent])));
            $this->assertSame($stored, end(IntakeTestProcessor::$ips), $sent);
        }

        $this->assertTrue(TrackerIngest::ingest($this->queued(['ip_address' => 'not an address'])));
        $this->assertFalse(end(IntakeTestProcessor::$ips), 'an address that cannot be masked is not kept');

        \OWA\Core\CoreAPI::setSetting('base', 'anonymize_ips', false);

        $this->assertTrue(TrackerIngest::ingest($this->queued(['ip_address' => '203.0.113.77'])));
        $this->assertSame('203.0.113.77', end(IntakeTestProcessor::$ips));
    }

    /**
     * An excluded address is dropped at the drain, acked rather than retried.
     * The full address is tested before it is masked, and the masked one too.
     */
    public function testTheDrainDropsAnExcludedAddressBeforeMaskingIt(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'excluded_ips', '198.51.100.9, 192.0.2.0');
        \OWA\Core\CoreAPI::setSetting('base', 'anonymize_ips', true);

        $q = new MemoryIntake();

        foreach (['198.51.100.9', '192.0.2.44'] as $excluded) {
            $message = $this->message(TrackerIngest::envelope($this->event(['ip_address' => $excluded])));

            $this->assertSame('ingested', TrackerIngest::ingestMessage($q, $message), $excluded);
        }

        $this->assertSame(['ack', 'ack'], array_column($q->calls, 0));
        $this->assertSame([], IntakeTestProcessor::$seen, 'nothing was processed');

        $this->assertTrue(TrackerIngest::ingest($this->queued(['ip_address' => '198.51.100.10'])));
        $this->assertSame(['198.51.100.0'], IntakeTestProcessor::$ips);
    }

    /** A collector chooses the address and does not mask it, whatever the install says. */
    public function testACollectorQueuesTheAddressUnchanged(): void
    {
        // requestIp() reads the request the service holds, captured at boot, not $_SERVER.
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $had     = $request->server;
        $request->server = ['REMOTE_ADDR' => '203.0.113.7'] + array_diff_key((array) $had, ['HTTP_X_FORWARDED_FOR' => 1]);
        $proxies = \OWA\Core\CoreAPI::getSetting('base', 'trusted_proxies');
        \OWA\Core\CoreAPI::setSetting('base', 'trusted_proxies', []);

        try {
            $this->assertCollectorQueuesTheAddressUnchanged();
        } finally {
            $request->server = $had;
            \OWA\Core\CoreAPI::setSetting('base', 'trusted_proxies', $proxies);
        }
    }

    private function assertCollectorQueuesTheAddressUnchanged(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'anonymize_ips', true);
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', \OWA\Core\ServerRole::COLLECTOR);

        $request = \OWA\Module\Base\Classes\TrackingEventHelpers::requestIp();
        $this->assertSame('203.0.113.7', $request, 'the test request has an address');
        $this->assertSame($request, \OWA\Module\Base\Classes\TrackingEventHelpers::ipAddressDefault('', $this->event()));

        \OWA\Core\CoreAPI::setSetting('base', 'server_role', \OWA\Core\ServerRole::FULL);
        $this->assertSame(\OWA\Core\Lib::anonymizeIp($request),
            \OWA\Module\Base\Classes\TrackingEventHelpers::ipAddressDefault('', $this->event()));
    }

    public function testAHandlerFailureMarksTheEventFailed(): void
    {
        $name  = 'zz_intake_dispatch_test';
        $event = $this->event();
        $event->setEventType($name);

        $d = \OWA\Core\CoreAPI::getEventDispatch();
        $d->attach($name, static fn () => OWA_EHS_EVENT_FAILED);

        $this->assertSame(OWA_EHS_EVENT_FAILED, $d->notify($event));
        $this->assertSame(Event::failed, $event->getStatus());
    }
}

/** A processor whose outcome the test sets. */
class IntakeTestProcessor extends \OWA\Core\Controller
{
    public static string $outcome = 'ok';

    /** @var string[] event types it was handed */
    public static array $seen = [];

    /** @var array<int, mixed> the ip_address of each event it was handed */
    public static array $ips = [];

    public function action()
    {
        $event = $this->getParam('event');
        self::$seen[] = $event->getEventType();
        self::$ips[]  = $event->get('ip_address');

        if (self::$outcome === 'throw') {
            throw new \RuntimeException('ingest broke');
        }

        if (self::$outcome === 'failed') {
            $event->setStatusAsFailed();
        }
    }
}

/** The contract, in memory, recording what the drain asked of it. */
class MemoryIntake implements IntakeQueue
{
    /** @var IntakeMessage[] */
    public array $pending = [];

    public array $calls = [];

    public int $receives = 0;

    public ?MemoryIntake $dlq = null;

    public function __construct(bool $withDeadLetterQueue = true)
    {
        if ($withDeadLetterQueue) {
            $this->dlq = new MemoryIntake(false);
        }
    }

    public function provision()
    {
        return true;
    }

    public function send(array $envelope, $delay = 0, $replayed = false)
    {
        $this->calls[] = ['send', $envelope, $delay, $replayed];

        return true;
    }

    public function receive($max, $visibility)
    {
        $this->receives++;

        return array_splice($this->pending, 0, $max);
    }

    public function ack(IntakeMessage $message)
    {
        $this->calls[] = ['ack'];

        return true;
    }

    public function release(IntakeMessage $message, $delay)
    {
        $this->calls[] = ['release', $delay];

        return true;
    }

    public function deadLetter(IntakeMessage $message, $reason)
    {
        $this->calls[] = ['dead', $reason];

        return true;
    }

    public function deadLetterQueue()
    {
        return $this->dlq;
    }

    public function isProbablyEmpty()
    {
        return !$this->pending;
    }

    public function stats()
    {
        return ['messages' => count($this->pending), 'oldest_age' => null];
    }
}

/** A queue whose service answers with an error: it cannot be provisioned, and says what failed. */
class FailingMemoryIntake extends MemoryIntake
{
    public function provision()
    {
        return false;
    }

    public function lastError()
    {
        return 'the queue answered 503';
    }
}

/** A registered queue type that does not meet the intake contract. */
class NotAnIntake
{
    public function __construct($map = [])
    {
    }
}
