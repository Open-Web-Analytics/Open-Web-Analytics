<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/PartitionFixtures.php';

/**
 * The scheduler's own decisions: what it runs, what it refuses, what it records,
 * and what it says when a job is not running.
 *
 * CronTest covers the schedule arithmetic and runs everywhere. This covers the
 * layer above -- the registry, the config merge, the lock, outcome recording and
 * the diagnosis -- and needs a database, so it skips in CI alongside its 232
 * siblings.
 */
final class ScheduleCliTest extends CliControllerTestCase
{
    /** @var string[] job names to clean up */
    private $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['scheduled_job', 'job_lock'] as $e) {
            \OWA\Core\CoreAPI::entityFactory('base.' . $e)->createTable();
        }
    }

    protected function tearDown(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ($this->jobs as $name) {
            $db->query(sprintf("DELETE FROM owa_scheduled_job WHERE job_name = '%s'", $db->prepare($name)));
            $db->query(sprintf("DELETE FROM owa_job_lock WHERE job_name = '%s'", $db->prepare($name)));
        }

        $this->jobs = [];

        // The stub command is registered on the module, which is a singleton
        // shared with every later test.
        $s = \OWA\Core\CoreAPI::serviceSingleton();
        unset($s->modules['base']->cli_commands['owa-test-lease-stub']);
        unset($s->modules['base']->cli_commands['owa-test-state-stub']);

        // Settings are global; restore anything a case changed.
        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', []);
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', 'full');

        parent::tearDown();
    }

    /** @return mixed */
    private function callProtected(object $ctrl, string $method, array $args = [])
    {
        $m = new ReflectionMethod($ctrl, $method);

        return $m->invokeArgs($ctrl, $args);
    }

    /**
     * Midday today in the install's timezone. A diagnosis of a @daily job
     * given the real time reads as "due, within the grace" in the first
     * JobStatus::MIN_GRACE seconds after midnight.
     */
    private function middayToday(): int
    {
        $tz = new \DateTimeZone(\OWA\Module\Base\Classes\JobStatus::timezone());

        return (new \DateTimeImmutable('today 12:00', $tz))->getTimestamp();
    }

    private function runner(array $params = []): object
    {
        return new \OWA\Module\Base\Controller\ScheduleRunCli($params);
    }

    private function statusCli(array $params = []): object
    {
        return new \OWA\Module\Base\Controller\ScheduleStatusCli($params);
    }

    /** Load the registry with a given OWA_SCHEDULED_JOBS-shaped override. */
    private function jobsWith(array $configured): array
    {
        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', $configured);

        return $this->callProtected($this->runner(), 'jobs');
    }

    private function track(string $name): string
    {
        $this->jobs[] = $name;

        return $name;
    }

    // -----------------------------------------------------------------------
    // What ships
    // -----------------------------------------------------------------------

    /**
     * The rotate job is registered with EMPTY params.
     *
     * The most valuable assertion in this file. It reddens if anyone later adds
     * an argument to the REGISTRATION. Retention is the Data Retention settings
     * (Classes\Retention), 0 by default, and rotate refuses keep= altogether.
     */
    public function testRotateShipsWithNoArgumentsSoNothingIsEverDeleted()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        $this->assertArrayHasKey('rotate-partitions', $jobs);
        $this->assertSame([], $jobs['rotate-partitions']['params'], 'no argument may be registered in code');
        $this->assertSame('code', $jobs['rotate-partitions']['source']);

        // Daily, and spread: every piece of work it does is triggered by a
        // period ageing, so a monthly run finds each one up to a month late.
        // Not '@daily' -- midnight exactly would start a run, and possibly a
        // REORGANIZE, on every install sharing a database server at once.
        $this->assertMatchesRegularExpression(
            '/^\d+ \d+ \* \* \*$/', $jobs['rotate-partitions']['schedule'],
            'a spread daily schedule, not a literal @daily' );
    }

    /**
     * No two shipped daily jobs land on the same minute.
     *
     * The spread exists so installs sharing a host do not fire together; a
     * shared seed would fix that between installs and break it within one.
     */
    public function testTheShippedDailyJobsDoNotCollide()
    {
        $jobs      = $this->callProtected($this->runner(), 'jobs');
        // The daily ones: an every-minute job shares its minute with every job.
        $schedules = array_values(array_filter(array_column($jobs, 'schedule'),
            fn ($c) => (bool) preg_match('/^\d+ \d+ \* \* \*$/', $c)));

        $this->assertGreaterThanOrEqual(3, count($schedules));
        $this->assertSame(
            count($schedules),
            count(array_unique($schedules)),
            'the job name has to be part of the seed, not just the install' );
    }

    /** A tracker-ingest batch held past any drain's budget is reported, with its holder. */
    public function testStatusReportsAHungIntakeDrain()
    {
        $dir = sys_get_temp_dir() . '/owa-status-intake-' . bin2hex(random_bytes(4)) . '/';
        $holder = new \OWA\Module\Base\Classes\FileEventQueue(['path' => $dir]);
        \OWA\Module\Base\Classes\TrackerIngest::$queue = new \OWA\Module\Base\Classes\FileEventQueue(['path' => $dir]);

        try {
            $holder->send(['v' => 1, 'type' => 'page_view', 'properties' => [], 'queued_at' => 1]);
            $holder->receive(10, 300);

            $this->assertSame([], $this->callProtected($this->statusCli(), 'describeIntake'),
                'a drain inside its budget is not reported');

            // An hour ago, as a hung drain would have written it.
            $state = glob($dir . 'processing/*.state')[0];
            $row = json_decode(file_get_contents($state), true);
            $row['held_since'] = time() - 3600;
            file_put_contents($state, json_encode($row));

            $lines = implode("\n", $this->callProtected($this->statusCli(), 'describeIntake'));

            $this->assertStringContainsString('held for 60 minutes by process ' . getmypid(), $lines);
            $this->assertStringContainsString('end it and the next drain takes the batch over', $lines);
        } finally {
            \OWA\Module\Base\Classes\TrackerIngest::$queue = null;
            unset($holder);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** Dead letters and a backlog are each reported; a quiet intake says nothing. */
    public function testStatusReportsDeadLettersAndABacklog()
    {
        $dir = sys_get_temp_dir() . '/owa-status-dlq-' . bin2hex(random_bytes(4)) . '/';
        $q   = new \OWA\Module\Base\Classes\FileEventQueue(['path' => $dir]);
        \OWA\Module\Base\Classes\TrackerIngest::$queue = $q;
        $envelope = ['v' => 1, 'type' => 'page_view', 'properties' => [], 'queued_at' => 1];

        try {
            $this->assertSame([], $this->callProtected($this->statusCli(), 'describeIntake'));

            $q->send($envelope);
            $q->deadLetter($q->receive(10, 300)[0], 'gave up');

            $lines = implode("\n", $this->callProtected($this->statusCli(), 'describeIntake'));
            $this->assertStringContainsString('1 beacon in the dead-letter queue, the oldest', $lines);
            $this->assertStringContainsString('Fix the cause, then replay it;', $lines);
            $this->assertStringContainsString('cmd=tracker-ingest-replay', $lines);

            $q->send($envelope);
            touch($dir . 'events.txt', time() - 1800);

            $lines = implode("\n", $this->callProtected($this->statusCli(), 'describeIntake'));
            $this->assertStringContainsString('the oldest for 30 minutes: the drain is not keeping up', $lines);
        } finally {
            \OWA\Module\Base\Classes\TrackerIngest::$queue = null;
            unset($q);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * A new tracker not yet applied leaves the schema as the jobs expect, so
     * they run; a schema behind stops them. Without the split, a
     * release with a new tracker would pause the drain, the cube and the job
     * queue until someone applied the update.
     *
     * @covers-setting base.tracker_build
     */
    public function testOnlyASchemaBehindStopsTheJobs()
    {
        $s    = \OWA\Core\CoreAPI::serviceSingleton();
        $c    = \OWA\Core\CoreAPI::configSingleton();
        $base = $s->getModule('base');
        $was  = ['version' => $c->get('base', 'tracker_build'), 'schema' => $c->get('base', 'schema_version')];

        try {
            $c->set('base', 'tracker_build', 'an-older-build');
            $this->assertFalse($base->isUpToDate());
            $this->assertFalse($s->isSchemaUpdateRequired(), 'a new tracker alone is not a schema behind');

            $c->set('base', 'schema_version', (int) $base->required_schema_version - 1);
            $this->assertTrue($s->isSchemaUpdateRequired());
        } finally {
            $c->set('base', 'tracker_build', $was['version']);
            $c->set('base', 'schema_version', $was['schema']);
        }

        $this->assertFalse($s->isSchemaUpdateRequired());
    }

    /** What was printed and logged while $fn runs. */
    private function noticesDuring(callable $fn): string
    {
        $e = \OWA\Core\CoreAPI::errorSingleton();
        $p = new ReflectionProperty($e, 'sinks');
        $was = $p->getValue($e);
        $stream = fopen('php://memory', 'w+');
        $p->setValue($e, [['path' => null, 'stream' => $stream]]);
        $out = \OWA\Core\Controller\Cli::$output_stream;
        \OWA\Core\Controller\Cli::$output_stream = $stream;
        try {
            $fn();
        } finally {
            $p->setValue($e, $was);
            \OWA\Core\Controller\Cli::$output_stream = $out;
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** A runner that records the jobs it considers and whether it drained the queue. */
    private function recordingRunner(array $params): object
    {
        return new class($params) extends \OWA\Module\Base\Controller\ScheduleRunCli {
            public array $considered = [];
            public bool $drained = false;
            protected function considerJob($name, $job, $force, $dry_run) { $this->considered[] = $name; }
            protected function drainQueue($deadline) { $this->drained = true; }
        };
    }

    /**
     * With the schema behind, schedule-run, run as cli.php runs it
     * (doAction()), runs only the jobs registered to run then (core-update),
     * leaves the rest due, unrecorded, and drains no queue; a named job that
     * may not run then, and pruning, are refused.
     *
     * @covers-setting base.schema_version
     */
    public function testASchemaBehindRunsOnlyTheJobsThatMayRunThen()
    {
        $c    = \OWA\Core\CoreAPI::configSingleton();
        $base = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $was  = $c->get('base', 'schema_version');

        try {
            $c->set('base', 'schema_version', (int) $base->required_schema_version - 1);
            $this->assertTrue(\OWA\Core\CoreAPI::isSchemaUpdateRequired());

            $run = $this->recordingRunner([]);
            $run->doAction();
            $this->assertSame('ok', $run->getCliOutcome()['outcome']);
            $this->assertSame(['core-update'], $run->considered);
            $this->assertFalse($run->drained);

            $prune = $this->recordingRunner(['prune-orphans' => true]);
            $prune->doAction();
            $this->assertSame('refused', $prune->getCliOutcome()['outcome']);
            $this->assertStringContainsString('so only core-update can run', $prune->getCliOutcome()['message']);

            $named = $this->recordingRunner(['job' => 'rebuild-cube']);
            $named->doAction();
            $this->assertSame('refused', $named->getCliOutcome()['outcome']);
            $this->assertStringContainsString('so rebuild-cube cannot run', $named->getCliOutcome()['message']);
            $this->assertSame([], $named->considered);

            /*
             * A command that needs the schema is still refused by doAction().
             * Except in a process that has run the installer or the updater
             * (OWA_INSTALLING, OWA_UPDATING, which an earlier test's controller
             * may have defined): the gate stands aside there by design.
             * Recorded rather than run, so no cube is built either way.
             */
            $rebuild = new class([]) extends \OWA\Module\Base\Controller\CubeRebuildCli {
                public bool $ran = false;
                public function action() { $this->ran = true; }
            };
            $rebuild->doAction();

            if (defined('OWA_INSTALLING') || defined('OWA_UPDATING')) {
                $this->assertTrue($rebuild->ran);
            } else {
                $this->assertSame('schema updates are pending', $rebuild->getCliOutcome()['message']);
                $this->assertFalse($rebuild->ran);
            }

            \OWA\Core\Controller\Cli::$exit_code = 0;
        } finally {
            $c->set('base', 'schema_version', $was);
        }

        $all = $this->recordingRunner([]);
        $all->doAction();
        $this->assertContains('rebuild-cube', $all->considered, 'and every job once the schema is current');
        $this->assertTrue($all->drained);
    }

    /** schedule-status, run through doAction(), reports pending schema updates and what still runs. */
    public function testStatusReportsPendingSchemaUpdates()
    {
        $c    = \OWA\Core\CoreAPI::configSingleton();
        $base = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');
        $was  = $c->get('base', 'schema_version');

        $status = new class([]) extends \OWA\Module\Base\Controller\ScheduleStatusCli {
            public array $lines = [];
            protected function write($lines, $log = null) { $this->lines = array_merge($this->lines, (array) $lines); }
        };

        try {
            $c->set('base', 'schema_version', (int) $base->required_schema_version - 1);
            $status->doAction();
        } finally {
            $c->set('base', 'schema_version', $was);
        }

        $this->assertSame('ok', $status->getCliOutcome()['outcome']);
        $this->assertContains(
            'ACTION: schema updates are pending, so the dispatcher runs only core-update. Apply them with cmd=core-update-schema. No other job below runs until you do.',
            $status->lines);
    }

    /** --force applies to one named job: without job= it is a usage error, and nothing runs. */
    public function testForceWithoutAJobIsAUsageError()
    {
        $run = $this->recordingRunner(['force' => true]);
        $run->doAction();

        $this->assertSame('failed', $run->getCliOutcome()['outcome']);
        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_USAGE, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('--force runs one job: name it with job=. Nothing was run.', $run->getCliOutcome()['message']);
        $this->assertSame([], $run->considered);
        \OWA\Core\Controller\Cli::$exit_code = 0;
    }

    /** --dry-run with --prune-orphans names what would be pruned and deletes nothing. */
    public function testADryRunPruneDeletesNothing()
    {
        $name = $this->track('owa_test_orphan_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $db->query(sprintf(
            "INSERT INTO owa_scheduled_job (id, job_name, last_status, last_message, last_params, last_run_at, run_count)
             VALUES (%d, '%s', 'ok', '-', '-', %d, 4)",
            crc32($name), $db->prepare($name), time() - 100
        ));

        $lease = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($lease->acquire(3600));

        $log = $this->noticesDuring(fn () => $this->runner(['prune-orphans' => true, 'dry-run' => true])->doAction());

        $this->assertStringContainsString(sprintf('Would prune orphaned job "%s".', $name), $log);
        $this->assertStringContainsString('would be pruned. Nothing was changed.', $log);
        $this->assertNotNull($this->callProtected($this->statusCli(), 'state', [$name]), 'the state row stays');
        $this->assertNotNull($db->getJobLock($name), 'and so does the lock');

        $this->runner(['prune-orphans' => true])->doAction();

        $this->assertNull($this->callProtected($this->statusCli(), 'state', [$name]), 'a real run prunes it');
        $this->assertNull($db->getJobLock($name));
    }

    /** --dry-run with --force-release names the lock and its holder and releases nothing. */
    public function testADryRunForceReleaseReleasesNothing()
    {
        $name = $this->track('owa_test_release_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $lease = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($lease->acquire(3600));
        $owner = $db->getJobLock($name)['owner'];

        $log = $this->noticesDuring(fn () => $this->runner(['force-release' => true, 'job' => $name, 'dry-run' => true])->doAction());

        $this->assertStringContainsString(sprintf('Would release the lock on "%s"', $name), $log);
        $this->assertStringContainsString('by ' . $owner . '. Nothing was changed.', $log);
        $this->assertSame($owner, $db->getJobLock($name)['owner'], 'the lock is still held');

        $this->runner(['force-release' => true, 'job' => $name])->doAction();

        $this->assertNull($db->getJobLock($name));
    }

    /**
     * Every shipped job says what it does, in its registration: the System
     * Health screen shows it on hover and cmd=schedule-status format=markdown
     * writes it out for the wiki, so a job without one would be a gap in both.
     */
    public function testEveryShippedJobDescribesItself()
    {
        foreach ($this->callProtected($this->runner(), 'jobs') as $name => $job) {
            $this->assertGreaterThan(20, strlen((string) ($job['description'] ?? '')), "$name has no description");
        }
    }

    /** OWA_SCHEDULED_JOBS can describe a job it adds, or redescribe a shipped one. */
    public function testAConfiguredJobCarriesItsDescription()
    {
        $jobs = $this->jobsWith([
            'rotate-partitions' => ['description' => 'Our own words for it.'],
            'owa-test-described' => ['command' => 'storage-events-status', 'schedule' => '@daily', 'description' => 'A job of ours.'],
        ]);

        $this->assertSame('Our own words for it.', $jobs['rotate-partitions']['description']);
        $this->assertSame('A job of ours.', $jobs['owa-test-described']['description']);
    }

    /** The markdown table: every job, the command line it runs, its schedule in words, its description and its retries. */
    public function testTheMarkdownTableListsEveryJob()
    {
        $lines = $this->callProtected($this->statusCli(['format' => 'markdown']), 'markdown');
        $jobs  = $this->callProtected($this->runner(), 'jobs');

        $this->assertSame('| Job | Runs | Schedule | What it does | Retries |', $lines[0]);
        $this->assertCount(count($jobs) + 2, $lines);
        $this->assertStringContainsString('| `drain-tracker-ingest` | `drain-tracker-ingest scheduled=1` | every minute | Ingests', implode("\n", $lines));
        $this->assertMatchesRegularExpression('/^\| `rotate-partitions` \|.* \| until the next run, waiting 1 minute and doubling to 1 hour, then every 1 hour \|$/m',
            implode("\n", $lines));
    }

    /**
     * Only these jobs ship in Base; everything else is opt-in. Another
     * module's jobs register while it is active (MaxmindUpdateCliTest).
     */
    public function testTheDefaultJobsAreRegistered()
    {
        $jobs = array_filter($this->callProtected($this->runner(), 'jobs'), fn ($job) => $job['module'] === 'base');

        // Named exactly, not counted: a job appearing here means every install
        // starts running something on a timer, which is a decision rather than
        // a detail. fetch-notifications joined rotate-partitions when the OWA
        // News panel stopped calling api.github.com during page renders, and
        // core-update replaced it, making the same call for the bell and
        // for automatic updates,
        // rebuild-cube joined them once it could refuse cheaply on an install
        // with no site collecting into v2, apply-custom-dimensions joined
        // them because registering a dimension cannot do its own ALTER -- that
        // is a full table rebuild, past every request timeout there is -- and
        // (No bundle job: saves publish their own and cmd=core-update-schema republishes
        // what a release changed.) prune-job-queue deletes
        // finished one-off jobs, which nothing else would, and
        // drain-tracker-ingest is the only thing that ingests a queued beacon
        // and replay-tracker-ingest the only thing that brings a dead letter
        // back without someone running it by hand.
        // prune-tracker-ingest-archive holds the intake's archived batches to
        // raw_retention_months, and deletes nothing while that is unset.
        // update-cube-schema is the only thing that brings a cube a release
        // changed to its new version; until it has, the cube is not read.
        $this->assertSame(
            ['rotate-partitions', 'optimize-reporting', 'prune-reporting', 'drain-tracker-ingest', 'replay-tracker-ingest', 'prune-tracker-ingest-archive', 'prune-job-queue', 'rebuild-cube', 'update-cube-schema', 'apply-custom-dimensions', 'core-update'],
            array_keys($jobs)
        );
    }

    /**
     * The archive prune ships as the scheduled run, which reads the retention
     * window, never with an interval: an interval would delete archives on an
     * install that asked to keep everything.
     */
    public function testTheArchivePruneShipsBoundToTheRetentionWindow()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        $this->assertSame('prune-event-queue-archives', $jobs['prune-tracker-ingest-archive']['command']);
        $this->assertSame(['scheduled' => 1], $jobs['prune-tracker-ingest-archive']['params']);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $jobs['prune-tracker-ingest-archive']['schedule']);
    }

    /**
     * No bundle job ships: a save publishes its own, and a
     * release republishes them once installed (Finish, Base\Module::update()).
     * publish-trackers stays a command, and the job queue runs it for a
     * change above one Profile.
     */
    public function testNoTrackerBundleJobShips()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        $this->assertSame([], array_values(array_filter(array_column($jobs, 'command'),
            fn ($c) => in_array($c, ['publish-trackers', 'tracker-build-check'], true))));
        $s = \OWA\Core\CoreAPI::serviceSingleton();
        $s->loadCliCommands();
        $this->assertSame('base.trackerPublishCli', $s->getCliCommandClass('publish-trackers'));
    }

    /**
     * apply-custom-dimensions is the one FREQUENT default job, and may be.
     *
     * Everything else here runs daily on a spread minute. This one runs every
     * fifteen, which is only acceptable because a run with nothing pending is
     * one indexed read for the whole installation and does no DDL at all. What
     * it buys is the wait: a dimension registered from a screen appears in
     * minutes rather than at the next daily build.
     *
     * Spread within the quarter for the same reason the daily ones are spread
     * on the minute -- several OWA installs commonly share one database server.
     */
    public function testTheCustomDimensionApplyJobIsFrequentAndSpread()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        $this->assertArrayHasKey('apply-custom-dimensions', $jobs);
        $this->assertSame([], $jobs['apply-custom-dimensions']['params']);

        $schedule = $jobs['apply-custom-dimensions']['schedule'];

        $this->assertMatchesRegularExpression(
            '/^\d+,\d+,\d+,\d+ \* \* \* \*$/', $schedule,
            'four times an hour');

        $minutes = array_map('intval', explode(',', explode(' ', $schedule)[0]));

        $this->assertSame([15, 15, 15], [
            $minutes[1] - $minutes[0],
            $minutes[2] - $minutes[1],
            $minutes[3] - $minutes[2],
        ], 'evenly spaced, so no gap of the hour is longer than another');

        $this->assertLessThan(15, $minutes[0], 'and offset within the first quarter');
    }

    /**
     * The cube build ships with no arguments, every five minutes, spread.
     *
     * Its default range is yesterday and today, and a run skips what has not
     * changed since it was built, which is what makes the cadence affordable.
     * A registered days= would make the window a property of the upgrade
     * rather than of the installation. Spread within the five minutes because
     * a rebuild ends in an EXCHANGE PARTITION on a server installs may share.
     */
    public function testTheCubeBuildShipsWithNoDatesEveryFiveMinutesAndSpread()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        $this->assertArrayHasKey('rebuild-cube', $jobs);
        $this->assertSame(['queue-loads' => true], $jobs['rebuild-cube']['params'], 'no dates; each store\'s load a job of its own');
        $this->assertSame('code', $jobs['rebuild-cube']['source']);

        $schedule = $jobs['rebuild-cube']['schedule'];

        $this->assertMatchesRegularExpression(
            '/^(\d+,){11}\d+ \* \* \* \*$/', $schedule, 'twelve times an hour');

        $minutes = array_map('intval', explode(',', explode(' ', $schedule)[0]));
        $gaps    = [];

        for ($i = 1; $i < count($minutes); $i++) {
            $gaps[] = $minutes[$i] - $minutes[$i - 1];
        }

        $this->assertSame(array_fill(0, 11, 5), $gaps, 'evenly spaced');
        $this->assertLessThan(5, $minutes[0], 'and offset within the first five minutes');
    }

    /**
     * No default job may fire at midnight.
     *
     * core-update calls a THIRD PARTY. A fixed hourly expression
     * would have every install call it at the same instants, and most servers keep UTC so
     * timezones would not spread it either. Each install derives its own
     * minute and hours from something stable about itself.
     */
    public function testNoJobThatCallsOutIsScheduledAtMidnight()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');

        // Every hour at a minute the install keeps; it lists the releases in
        // four of those hours, also its own (ReleaseCheck::listingHour()).
        $this->assertNotSame('0 * * * *', $jobs['core-update']['schedule']);
        $this->assertMatchesRegularExpression('/^\d{1,2} \* \* \* \*$/', $jobs['core-update']['schedule'], 'hourly, spread by the minute');
        $this->assertMatchesRegularExpression('/^\d{1,2} \* \* \* \*$/', \OWA\Core\Cron::hourlySpreadFor('a', 1), 'an interval of one hour is every hour');
    }

    /** Every N hours, at a minute and hour offset the install keeps (Cron::hourlySpreadFor()). */
    public function testTheHourlySpread()
    {
        $this->assertSame(\OWA\Core\Cron::hourlySpreadFor('a'), \OWA\Core\Cron::hourlySpreadFor('a'), 'stable');
        $this->assertNotSame(\OWA\Core\Cron::hourlySpreadFor('a'), \OWA\Core\Cron::hourlySpreadFor('b'));

        [$minute, $hours] = explode(' ', \OWA\Core\Cron::hourlySpreadFor('a', 6));
        $hours = array_map('intval', explode(',', $hours));
        $this->assertCount(4, $hours);
        $this->assertSame([6, 6, 6], [$hours[1] - $hours[0], $hours[2] - $hours[1], $hours[3] - $hours[2]]);
        $this->assertLessThan(6, $hours[0]);
        $this->assertLessThan(60, (int) $minute);
        $this->assertCount(4, explode(',', explode(' ', \OWA\Core\Cron::hourlySpreadFor('a', 7))[1]), 'a step that does not divide the day falls back to six');
    }

    /**
     * A job that runs while updates are pending runs a command that needs no
     * current schema: otherwise its controller would refuse, and the refusal
     * be recorded as the occurrence satisfied.
     */
    public function testOnlyACommandThatNeedsNoCurrentSchemaRunsWhileUpdatesArePending()
    {
        $jobs = $this->callProtected($this->runner(), 'jobs');
        $s    = \OWA\Core\CoreAPI::serviceSingleton();
        $while = [];

        foreach ($jobs as $name => $job) {
            if (empty($job['while_updates_pending'])) {
                continue;
            }
            $while[] = $name;
            $map   = $s->getMapValue('actions', $s->getCliCommandClass($job['command']));
            $class = (string) (is_array($map) ? ($map['class_name'] ?? '') : $map);
            $this->assertFalse((new $class([]))->needsCurrentSchema(), "$name runs while updates are pending, so $class must not need them applied");
        }

        $this->assertSame(['core-update'], $while);
    }

    /** Every registered job must name a real command and parse. */
    public function testEveryRegisteredJobIsUsable()
    {
        $s = \OWA\Core\CoreAPI::serviceSingleton();

        foreach ($this->callProtected($this->runner(), 'jobs') as $name => $job) {
            $this->assertNotEmpty($s->getCliCommandClass($job['command']), "$name names an unregistered command");
            $this->assertIsArray(\OWA\Core\Cron::parse($job['schedule']), "$name has an unparseable schedule");
        }
    }

    /** Building the registry twice does not duplicate or drop anything. */
    public function testLoadingJobsIsIdempotent()
    {
        $once  = $this->callProtected($this->runner(), 'jobs');
        $twice = $this->callProtected($this->runner(), 'jobs');

        $this->assertSame($once, $twice);
    }

    // -----------------------------------------------------------------------
    // OWA_SCHEDULED_JOBS -- every row of the merge table
    // -----------------------------------------------------------------------

    /**
     * Giving only params keeps the shipped schedule, and vice versa.
     *
     * @covers-setting base.scheduled_jobs
     */
    public function testConfigOverridesPerKey()
    {
        $jobs = $this->jobsWith(['rotate-partitions' => ['params' => ['months-ahead' => 6]]]);

        $this->assertSame(['months-ahead' => 6], $jobs['rotate-partitions']['params']);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/',
            $jobs['rotate-partitions']['schedule'], 'the shipped schedule survives');
        $this->assertSame('config-override', $jobs['rotate-partitions']['source']);

        $jobs = $this->jobsWith(['rotate-partitions' => ['schedule' => '@daily']]);

        $this->assertSame('@daily', $jobs['rotate-partitions']['schedule']);
        $this->assertSame([], $jobs['rotate-partitions']['params'], 'the shipped params survive');
    }

    /**
     * ...and both keys together: a shorter lead AND the job at 4am on the 1st
     * rather than at its spread time.
     *
     * There is one configuration form, not a short one and a long one. Every key
     * is independently optional on a job that is already registered, and
     * 'command' is what a NEW job additionally has to supply because it has
     * nothing to inherit.
     */
    public function testScheduleAndParamsCanBeOverriddenTogether()
    {
        $jobs = $this->jobsWith(['rotate-partitions' => [
            'schedule' => '0 4 1 * *',
            'params'   => ['months-ahead' => 6],
        ]]);

        $this->assertSame('0 4 1 * *', $jobs['rotate-partitions']['schedule']);
        $this->assertSame(['months-ahead' => 6], $jobs['rotate-partitions']['params']);
        $this->assertSame('storage-events-rotate', $jobs['rotate-partitions']['command'],
            'the registered command survives: config never has to restate it');
        $this->assertSame('config-override', $jobs['rotate-partitions']['source']);
        $this->assertNotNull(\OWA\Core\Cron::parse('0 4 1 * *'), 'the documented expression must parse');
    }

    /**
     * A job the release never registered can be added outright.
     *
     * @covers-setting base.scheduled_jobs
     */
    public function testConfigCanAddAJob()
    {
        $jobs = $this->jobsWith([
            'nightly-prune' => ['command' => 'jobs-prune', 'schedule' => '@daily'],
        ]);

        $this->assertArrayHasKey('nightly-prune', $jobs);
        $this->assertSame('jobs-prune', $jobs['nightly-prune']['command']);
        $this->assertSame('config', $jobs['nightly-prune']['source']);
    }

    /**
     * The configuration key is the JOB NAME, never the command name.
     *
     * The shipped job now demonstrates this itself -- rotate-partitions runs
     * storage-events-rotate -- but this keeps its own fixture so the rule is pinned
     * independently of how the shipped job happens to be registered: the name
     * reaches a job, and the command does not.
     */
    public function testTheConfigKeyIsTheJobNameNotTheCommand()
    {
        $jobs = $this->jobsWith([
            'nightly-job-prune' => ['command' => 'jobs-prune', 'schedule' => '@daily'],

            // Keyed by the COMMAND. There is no job of this name, so this is
            // read as a NEW job -- which needs a schedule, has none, and is
            // refused. What it must not do is reach nightly-job-prune.
            'jobs-prune'         => ['params' => ['reached' => 'the wrong job']],
        ]);

        $this->assertArrayHasKey('nightly-job-prune', $jobs);
        $this->assertSame([], $jobs['nightly-job-prune']['params'],
            'an entry keyed by the command name must not modify the job that runs it');

        $this->assertArrayNotHasKey('jobs-prune', $jobs,
            'a key that is neither a registered job nor a complete new entry is refused');

        // ...and the name does reach it.
        $jobs = $this->jobsWith([
            'nightly-job-prune' => [
                'command'  => 'jobs-prune',
                'schedule' => '@daily',
                'params'   => ['reached' => 'the right job'],
            ],
        ]);

        $this->assertSame(['reached' => 'the right job'], $jobs['nightly-job-prune']['params']);
    }

    /**
     * The same command twice under different names: two jobs, two state rows,
     * two locks — so one instance running never blocks the other.
     */
    public function testTheSameCommandCanBeScheduledTwice()
    {
        $jobs = $this->jobsWith([
            'rotate-one-table' => [
                'command'  => 'storage-events-rotate',
                'params'   => ['table' => 'owa_click'],
                'schedule' => '@weekly',
            ],
        ]);

        $this->assertSame('storage-events-rotate', $jobs['rotate-partitions']['command']);
        $this->assertSame('storage-events-rotate', $jobs['rotate-one-table']['command']);
        $this->assertSame([], $jobs['rotate-partitions']['params']);
        $this->assertSame(['table' => 'owa_click'], $jobs['rotate-one-table']['params']);
        $this->assertNotSame($jobs['rotate-partitions']['schedule'], $jobs['rotate-one-table']['schedule']);
    }

    /**
     * A bad entry disables itself and nothing else. A typo in one line of
     * config must never stop the other jobs running.
     */
    public function testABadEntryDisablesOnlyItself()
    {
        $cases = [
            'no command'        => ['schedule' => '@daily'],
            'no schedule'       => ['command' => 'jobs-prune'],
            'unknown command'   => ['command' => 'no-such-command', 'schedule' => '@daily'],
            'not an array'      => 'nonsense',
            'unusable retry'    => ['command' => 'jobs-prune', 'schedule' => '@daily', 'retry' => ['max_attempts' => 0]],
            'retry misspelt'    => ['command' => 'jobs-prune', 'schedule' => '@daily', 'retry' => ['attempts' => 3]],
        ];

        foreach ($cases as $label => $spec) {
            $jobs = $this->jobsWith(['broken' => $spec, 'ok-one' => ['command' => 'jobs-prune', 'schedule' => '@daily']]);

            $this->assertArrayNotHasKey('broken', $jobs, "$label should be refused");
            $this->assertArrayHasKey('ok-one', $jobs, "$label must not take the other jobs down");
            $this->assertArrayHasKey('rotate-partitions', $jobs, "$label must not take the shipped job down");
        }
    }

    /**
     * The denylist is checked against the COMMAND, not the job name, so a
     * friendly label cannot smuggle one past.
     */
    public function testDangerousCommandsAreRefusedEvenFromConfig()
    {
        foreach (['core-install', 'core-update-schema', 'reset-secrets'] as $command) {
            $jobs = $this->jobsWith(['harmless-sounding' => ['command' => $command, 'schedule' => '@daily']]);

            $this->assertArrayNotHasKey('harmless-sounding', $jobs, "$command must never be schedulable");
        }
    }

    /** 'off' leaves a job registered and listed, just never due. */
    public function testOffLeavesAJobListedButNeverDue()
    {
        $jobs = $this->jobsWith(['rotate-partitions' => ['schedule' => 'off']]);

        $this->assertArrayHasKey('rotate-partitions', $jobs, 'off is a state, not an absence');
        $this->assertTrue($this->callProtected($this->runner(), 'isDisabled', [$jobs['rotate-partitions']]));
        $this->assertNull($this->callProtected($this->runner(), 'parsedSchedule', [$jobs['rotate-partitions']]));
    }

    // -----------------------------------------------------------------------
    // Locking
    // -----------------------------------------------------------------------

    public function testALockIsExclusiveAndReleasableOnlyByItsOwner()
    {
        $name = $this->track('owa_test_lock_' . bin2hex(random_bytes(3)));

        $mine   = new \OWA\Module\Base\Classes\JobLease($name);
        $theirs = new \OWA\Module\Base\Classes\JobLease($name);

        $this->assertTrue($mine->acquire(3600));
        $this->assertFalse($theirs->acquire(3600), 'a second holder must be refused');

        $this->assertTrue($mine->refresh(3600), 'the owner may extend');
        $this->assertFalse($theirs->refresh(3600), 'a stranger may not');

        $theirs->release();
        $this->assertNotNull(\OWA\Core\CoreAPI::dbSingleton()->getJobLock($name), 'a stranger cannot release it');

        $mine->release();
        $this->assertNull(\OWA\Core\CoreAPI::dbSingleton()->getJobLock($name));
    }

    /**
     * An expired lock is taken over, and the original holder finishing late
     * cannot then release the lock belonging to the run that replaced it.
     */
    public function testAnExpiredLockIsTakenOverSafely()
    {
        $name = $this->track('owa_test_lock_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $dead = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($dead->acquire(3600));

        $db->query(sprintf(
            "UPDATE owa_job_lock SET expires_at = %d WHERE job_name = '%s'",
            time() - 10, $db->prepare($name)
        ));

        $next = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($next->acquire(3600), 'an abandoned lock must be reclaimable');

        $dead->release();
        $this->assertNotNull($db->getJobLock($name), 'the late finisher must not release the new holder');

        $next->release();
    }

    // -----------------------------------------------------------------------
    // Outcome recording
    // -----------------------------------------------------------------------

    /** The default: a command that says nothing ran to completion. */
    public function testACommandThatSaysNothingReportsOk()
    {
        $ctrl = new \OWA\Module\Base\Controller\PartitionStatusCli([]);

        $this->assertSame('ok', $ctrl->getCliOutcome()['outcome']);
    }

    /** refuse() and fail() are distinct, and the FIRST message wins. */
    public function testRefuseAndFailAreDistinctAndKeepTheFirstMessage()
    {
        $ctrl = $this->runner();

        $this->callProtected($ctrl, 'refuse', ['first reason']);
        $this->callProtected($ctrl, 'refuse', ['second reason']);

        $out = $ctrl->getCliOutcome();
        $this->assertSame('refused', $out['outcome']);
        $this->assertSame('first reason', $out['message'], 'the first thing that went wrong is what is recorded');

        $ctrl2 = $this->runner();
        $this->callProtected($ctrl2, 'fail', ['it broke']);
        $this->assertSame('failed', $ctrl2->getCliOutcome()['outcome']);
    }

    /**
     * storage-events-rotate reports arguments it will not act on rather than
     * looking like a success: a usage error, exit code 2.
     */
    public function testRotateReportsItsRefusals()
    {
        foreach ([['keep' => '24'], ['raw-months' => 'abc'], ['raw-months' => '12'], ['cube-months' => '6'],
                  ['granularity' => 'fortnightly']] as $bad) {
            \OWA\Core\Controller\Cli::$exit_code = 0;

            $ctrl = new \OWA\Module\Base\Controller\PartitionRotateCli($bad);
            $ctrl->doAction();

            $this->assertSame('failed', $ctrl->getCliOutcome()['outcome'], json_encode($bad) . ' should be refused');
            $this->assertSame(\OWA\Core\Controller\Cli::EXIT_USAGE, \OWA\Core\Controller\Cli::$exit_code, json_encode($bad));
        }

        \OWA\Core\Controller\Cli::$exit_code = 0;
    }

    /** refuse() after a failure leaves the run failed; the first failure sets the exit code. */
    public function testARefusalDoesNotHideAFailure()
    {
        \OWA\Core\Controller\Cli::$exit_code = 0;

        $ctrl = $this->runner();
        $this->callProtected($ctrl, 'fail', ['it broke']);
        $this->callProtected($ctrl, 'usageError', ['and the arguments were wrong']);
        $this->callProtected($ctrl, 'refuse', ['and then it declined']);

        $this->assertSame('failed', $ctrl->getCliOutcome()['outcome']);
        $this->assertSame('it broke', $ctrl->getCliOutcome()['message']);
        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_FAILED, \OWA\Core\Controller\Cli::$exit_code);

        \OWA\Core\Controller\Cli::$exit_code = 0;
    }

    /**
     * Rotate's lease reflects the DATA a run will rewrite, not the partitions
     * that happen to exist and not the number of periods it will create.
     *
     * Counting existing partitions would lease hours for a rotate with nothing
     * to do, and counting created ones hours for an extension that takes
     * seconds: extending the lead is ONE statement however many periods it
     * produces, and its cost follows what is in the catch-all.
     *
     * A test asserting only "at least the floor" would pass both.
     */
    public function testRotateLeaseFollowsDataRewrittenNotPartitionCount()
    {
        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $ctrl = new \OWA\Module\Base\Controller\PartitionRotateCli([]);

        $through = \OWA\Core\Db::partitionLeadBoundary();
        $budget  = $this->callProtected($ctrl, 'factTableBudget');

        $statements = 0;
        $rows       = 0;
        $existing   = 0;
        $creating   = 0;

        foreach ($this->callProtected($ctrl, 'factTables') as $table) {

            if (! $db->isPartitioned($table)) {
                continue;
            }

            $granularity = $db->inferPartitionGranularity($table) ?: 'monthly';
            $sizes       = [];
            $catch_all   = 0;

            foreach ($db->listPartitions($table) as $p) {
                $sizes[$p['name']] = (int) $p['rows'];

                if (strtoupper($p['less_than']) === OWA_DTD_PARTITION_MAXVALUE) {
                    $catch_all = (int) $p['rows'];
                }
            }

            $extend = $db->extendPartitions($table, $granularity, $through, true);

            if (! empty($extend['planned'])) {
                $statements++;
                $rows     += $catch_all;
                $creating += (int) $extend['planned'];
            }

            foreach ((array) ($db->planPartitionCompaction($table, $budget['limit'])['merges'] ?? []) as $merge) {
                $statements++;

                foreach ((array) ($merge['names'] ?? []) as $n) {
                    $rows += $sizes[$n] ?? 0;
                }
            }

            $existing += count($db->getPartitionSpans($table));
        }

        $expected = max(1800, ($statements * 120) + (int) ceil($rows / 1000000) * 300);

        $this->assertSame($expected, $ctrl->getJobLease(), 'the lease must follow statements and rows');

        // The two guards that would each have caught a past defect.
        if ($existing > 50 && $statements === 0) {
            $this->assertSame(1800, $ctrl->getJobLease(),
                sprintf('%d existing partitions with nothing planned must give the floor', $existing));
        }

        if ($creating > 10 && $rows < 100000) {
            $this->assertLessThan(3600, $ctrl->getJobLease(),
                sprintf('creating %d periods over %d rows is one cheap statement', $creating, $rows));
        }
    }

    // -----------------------------------------------------------------------
    // The dispatcher
    // -----------------------------------------------------------------------

    /** A server whose role does not run the scheduler runs nothing and says so. */
    public function testARoleWithoutTheSchedulerRefusesToRun()
    {
        \OWA\Core\CoreAPI::setSetting('base', 'server_role', 'api');

        $ctrl = $this->runner();
        $ctrl->action();

        $this->assertSame('refused', $ctrl->getCliOutcome()['outcome']);
        $this->assertStringContainsString('does not run the scheduler', $ctrl->getCliOutcome()['message']);
    }

    /** An unknown job name is a usage error, with the valid names offered. */
    public function testAnUnknownJobNameIsRefused()
    {
        \OWA\Core\Controller\Cli::$exit_code = 0;

        $ctrl = $this->runner(['job' => 'no-such-job']);
        $ctrl->action();

        $out = $ctrl->getCliOutcome();
        $this->assertSame('failed', $out['outcome']);
        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_USAGE, \OWA\Core\Controller\Cli::$exit_code);
        \OWA\Core\Controller\Cli::$exit_code = 0;
        $this->assertStringContainsString('rotate-partitions', $out['message'], 'say what the valid names are');
    }

    /** --dry-run changes no state at all. */
    public function testDryRunWritesNothing()
    {
        $db     = \OWA\Core\CoreAPI::dbSingleton();
        $before = $db->get_results('SELECT * FROM owa_scheduled_job ORDER BY job_name');

        $this->runner(['dry-run' => true])->action();

        $this->assertEquals(
            $before,
            $db->get_results('SELECT * FROM owa_scheduled_job ORDER BY job_name'),
            'a dry run must leave the state table untouched'
        );
    }

    /**
     * The state row is materialised for EVERY registered job, not only due
     * ones -- which is what lets "a row exists" prove the dispatcher has run.
     */
    public function testStateIsMaterialisedForEveryJob()
    {
        $name = $this->track('owa_test_never_due_' . bin2hex(random_bytes(3)));

        // Registered but never due: a schedule in the past cannot recur.
        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', [
            $name => ['command' => 'jobs-prune', 'schedule' => '0 0 1 1 *'],
        ]);

        $ctrl = $this->runner(['dry-run' => false, 'job' => $name]);
        $this->callProtected($ctrl, 'ensureState', [$name, false]);

        $this->assertNotNull(
            $this->callProtected($ctrl, 'state', [$name]),
            'a row must exist even before the job is ever due'
        );
    }

    // -----------------------------------------------------------------------
    // Diagnosis
    // -----------------------------------------------------------------------

    /**
     * A job registered in code whose command has been removed can never run,
     * and must say so rather than reporting a next-due time.
     */
    public function testDiagnosisNamesAnUnregisteredCommand()
    {
        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'ghost',
            ['command' => 'no-such-command', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            null, null, \OWA\Core\Cron::parse('@daily'), time(), false, true, time(),
        ]);

        $this->assertStringContainsString('not registered', (string) $reason);
    }

    /** A held lock reads as "running now", not as a fault. */
    public function testDiagnosisReportsARunningJob()
    {
        $now = time();

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'busy',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            null,
            ['job_name' => 'busy', 'owner' => 'x', 'acquired_at' => $now - 60, 'expires_at' => $now + 3600],
            \OWA\Core\Cron::parse('@daily'), $now, false, true, $now,
        ]);

        $this->assertStringContainsString('Running now', (string) $reason);
    }

    /** An expired lock names the fix. */
    public function testDiagnosisReportsAStuckLock()
    {
        $now = time();

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'stuck',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            null,
            ['job_name' => 'stuck', 'owner' => 'x', 'acquired_at' => $now - 99999, 'expires_at' => $now - 60],
            \OWA\Core\Cron::parse('@daily'), $now, false, true, $now,
        ]);

        $this->assertStringContainsString('died', (string) $reason);
        $this->assertStringContainsString('--force-release', (string) $reason);
    }

    /**
     * By elimination: overdue, with nothing else true, means the dispatcher is
     * not running -- and it must say so and print the crontab line.
     */
    public function testDiagnosisBlamesTheDispatcherOnlyByElimination()
    {
        $now  = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'lonely', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago, 'last_status' => 'ok', 'last_message' => '-',
            'last_success_at' => $long_ago, 'last_failure_at' => 0, 'run_count' => 1, 'failure_count' => 0,
        ];

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'lonely',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $long_ago,
        ]);

        $this->assertStringContainsString('does not appear to be running', (string) $reason);
        $this->assertStringContainsString('cmd=schedule-run', (string) $reason, 'print the fix');
    }

    /**
     * ...and its inverse: with a sibling having run moments ago, the dispatcher
     * is demonstrably alive and must NOT be blamed.
     */
    public function testDiagnosisDoesNotBlameTheDispatcherWhenAnotherJobJustRan()
    {
        $now      = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'lonely', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago, 'last_status' => 'ok', 'last_message' => '-',
            'last_success_at' => $long_ago, 'last_failure_at' => 0, 'run_count' => 1, 'failure_count' => 0,
        ];

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'lonely',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $now - 30,
        ]);

        $this->assertStringNotContainsString('does not appear to be running', (string) $reason);
        $this->assertStringContainsString('specific to this job', (string) $reason);
    }

    /** A failing job is reported as failing, with when and why. */
    public function testDiagnosisReportsAFailingJob()
    {
        $now      = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'sad', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago, 'last_status' => 'failed', 'last_message' => 'the disk is full',
            'last_success_at' => $long_ago - 100, 'last_failure_at' => $long_ago,
            'run_count' => 9, 'failure_count' => 3,
        ];

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'sad',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $long_ago,
        ]);

        $this->assertStringContainsString('Failing since', (string) $reason);
        $this->assertStringContainsString('the disk is full', (string) $reason);
    }

    /** A failing job's diagnosis says its retries back off, not that it runs at every tick. */
    public function testDiagnosisOfAFailingJobDescribesTheBackOff()
    {
        $now      = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'sad', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago, 'last_status' => 'failed', 'last_message' => 'the disk is full',
            'last_success_at' => $long_ago - 100, 'last_failure_at' => $long_ago,
            'run_count' => 9, 'failure_count' => 3,
        ];

        $reason = (string) $this->callProtected($this->statusCli(), 'diagnose', [
            'sad',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $long_ago,
        ]);

        $this->assertStringNotContainsString('every tick', $reason);
        $this->assertStringContainsString('Its retry policy: until the next run, waiting 1 minute and doubling to 1 hour', $reason);
    }

    /** A first run that never finished has no last_finished_at at all, and is reported. */
    public function testDiagnosisReportsAFirstRunThatNeverFinished()
    {
        $now      = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'gone', 'last_run_slot' => 0, 'last_run_at' => $long_ago,
            'last_finished_at' => 0, 'last_status' => 'never run', 'last_message' => '-',
            'last_success_at' => 0, 'last_failure_at' => 0, 'run_count' => 0, 'failure_count' => 0,
        ];

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'gone',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $long_ago,
        ]);

        $this->assertStringContainsString('never finished', (string) $reason);
    }

    /** Register OwaTestStateStubCli as a job and return its name. */
    private function stateStubJob(array $params, array $spec = []): array
    {
        $name = $this->track('owa_test_state_' . bin2hex(random_bytes(3)));
        $s    = \OWA\Core\CoreAPI::serviceSingleton();

        $s->modules['base']->cli_commands['owa-test-state-stub'] = 'base.owaTestStateStub';
        $s->setMapValue('actions', 'base.owaTestStateStub', [
            'class_name' => 'OwaTestStateStubCli',
            'file'       => '',
        ]);

        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', [
            $name => $spec + ['command' => 'owa-test-state-stub', 'schedule' => '* * * * *', 'params' => $params + ['job' => $name]],
        ]);

        $ctrl = $this->runner();
        $jobs = $this->callProtected($ctrl, 'jobs');

        $this->assertArrayHasKey($name, $jobs);

        OwaTestStateStubCli::$seen = null;

        return [$ctrl, $name, $jobs[$name]];
    }

    /** A run is recorded as started before it finishes, so one that dies leaves the trace. */
    public function testARunIsRecordedAsStartedWhileItRuns()
    {
        list($ctrl, $name, $job) = $this->stateStubJob([]);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $this->assertNotNull(OwaTestStateStubCli::$seen, 'the job should have run');
        $this->assertEqualsWithDelta(time(), (int) OwaTestStateStubCli::$seen['last_run_at'], 10,
            'last_run_at is written when the run starts');
        $this->assertLessThan((int) OwaTestStateStubCli::$seen['last_run_at'],
            (int) OwaTestStateStubCli::$seen['last_finished_at']);
    }

    /** A job that fails records it; schedule-run's own exit code is not the job's. */
    public function testAFailingJobLeavesTheDispatchersExitCode()
    {
        list($ctrl, $name, $job) = $this->stateStubJob(['fail' => 1]);

        \OWA\Core\Controller\Cli::$exit_code = 0;

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('failed', (string) $this->callProtected($ctrl, 'state', [$name])->get('last_status'));
    }

    /** A plain failure leaves the occurrence unanswered, so the job stays due for the back-off. */
    public function testAFailedRunLeavesTheJobDue()
    {
        list($ctrl, $name, $job) = $this->stateStubJob(['fail' => 1]);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertSame(0, (int) $state->get('last_run_slot'), 'a failure does not answer the occurrence');
    }

    /**
     * fail( $msg, true ): recorded as a failure, but the run gave up, so the
     * occurrence is answered and the next tick does not run it again.
     */
    public function testARunThatGivesUpWaitsForTheNextRun()
    {
        // Yearly, so the second tick below cannot land in a new occurrence.
        list($ctrl, $name, $job) = $this->stateStubJob(['final' => 1], ['schedule' => '0 0 1 1 *']);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertSame(1, (int) $state->get('failure_count'));
        $this->assertSame('Gave up, not retried before the next run: told to give up', (string) $state->get('last_message'));
        $this->assertGreaterThan(0, (int) $state->get('last_run_slot'), 'the occurrence is answered');

        OwaTestStateStubCli::$seen = null;
        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $this->assertNull(OwaTestStateStubCli::$seen, 'not run again before its next occurrence');
    }

    /** A usage error gives up too: a job's arguments are the same on every attempt. */
    public function testAUsageErrorGivesUp()
    {
        list($ctrl, $name, $job) = $this->stateStubJob(['usage' => 1], ['schedule' => '0 0 1 1 *']);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertGreaterThan(0, (int) $state->get('last_run_slot'));
        $this->assertStringStartsWith('Gave up', (string) $state->get('last_message'));
    }

    /**
     * A failed attempt waits for the next window of its retry policy: the
     * run's scheduled time plus the waits so far.
     */
    public function testARetryWaitsForItsWindow()
    {
        // Retried hourly; a yearly job's attempt now is in the window for this hour.
        list($ctrl, $name, $job) = $this->stateStubJob(['fail' => 1],
            ['schedule' => '0 0 1 1 *', 'retry' => ['backoff' => [3600]]]);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertSame(0, (int) $state->get('last_run_slot'), 'no limit: the occurrence stays due');

        OwaTestStateStubCli::$seen = null;
        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $this->assertNull(OwaTestStateStubCli::$seen, 'the next attempt waits for the next window');
    }

    /** The policy's last attempt answers the occurrence, as a give-up does, and says so. */
    public function testTheLastAttemptAnswersTheOccurrence()
    {
        list($ctrl, $name, $job) = $this->stateStubJob(['fail' => 1],
            ['schedule' => '0 0 1 1 *', 'retry' => ['max_attempts' => 2, 'backoff' => [60]]]);

        $policy = \OWA\Module\Base\Controller\ScheduleRunCli::retryPolicyFor($job);
        $slot   = \OWA\Core\Cron::previousMatch(\OWA\Core\Cron::parse('0 0 1 1 *'), time(), $this->callProtected($ctrl, 'timezone'));

        if (\OWA\Module\Base\Classes\RetryPolicy::attemptOf($policy, $slot, time()) < 2) {
            $this->markTestSkipped('within a minute of the yearly run; every attempt still has a window');
        }

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertGreaterThan(0, (int) $state->get('last_run_slot'), 'no attempts left: answered');
        $this->assertSame('No attempts left, not retried before the next run: told to fail', (string) $state->get('last_message'));
    }

    /** A policy given where the job is registered is the one it runs under; an unusable one leaves it unregistered. */
    public function testARegisteredJobCarriesItsRetryPolicy()
    {
        $m = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');

        $m->registerJob('owa-test-retry-good', 'jobs-prune', '@daily', [], '', false, ['max_attempts' => 4]);
        $m->registerJob('owa-test-retry-bad', 'jobs-prune', '@daily', [], '', false, ['max_attempts' => -1]);

        try {
            $this->assertSame(['max_attempts' => 4, 'backoff' => \OWA\Module\Base\Classes\RetryPolicy::RECURRING['backoff']],
                \OWA\Module\Base\Controller\ScheduleRunCli::retryPolicyFor($m->scheduled_jobs['owa-test-retry-good']));
            $this->assertArrayNotHasKey('owa-test-retry-bad', $m->scheduled_jobs);
        } finally {
            unset($m->scheduled_jobs['owa-test-retry-good'], $m->scheduled_jobs['owa-test-retry-bad']);
        }
    }

    /** A job given an argument its command does not declare fails, and does not run. */
    public function testAJobGivenAnUndeclaredArgumentFailsWithoutRunning()
    {
        list($ctrl, $name, $job) = $this->stateStubJob(['dryrun' => 1]);

        $this->callProtected($ctrl, 'considerJob', [$name, $job, false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);

        $this->assertNull(OwaTestStateStubCli::$seen, 'the job must not run');
        $this->assertSame('failed', (string) $state->get('last_status'));
        $this->assertStringContainsString('dryrun', (string) $state->get('last_message'));

        // Its arguments are the registration's, the same on every attempt: it gives up.
        $this->assertStringStartsWith('Gave up', (string) $state->get('last_message'));
        $this->assertGreaterThan(0, (int) $state->get('last_run_slot'));
    }

    /** Every shipped job's params are arguments its command declares. */
    public function testEveryShippedJobsParamsAreDeclared()
    {
        $s = \OWA\Core\CoreAPI::serviceSingleton();

        foreach ($this->callProtected($this->runner(), 'jobs') as $name => $job) {
            $map = $s->getMapValue('actions', $s->getCliCommandClass($job['command']));

            $this->assertSame([], \OWA\Core\Controller\Cli::undeclaredArguments($map['class_name'], (array) $job['params']),
                "job $name passes arguments cmd={$job['command']} does not declare");
        }
    }

    /**
     * An OWA_SCHEDULED_JOBS entry with a key that is not one of the documented
     * ones is skipped, whole, rather than applied without the misspelt key.
     */
    public function testAMisspeltJobKeySkipsTheEntry()
    {
        $jobs = $this->jobsWith([
            'rotate-partitions' => ['schedul' => 'off'],
            'owa-test-misspelt' => ['command' => 'storage-events-status', 'schedule' => '@daily', 'param' => ['table' => 'x']],
        ]);

        $this->assertSame('code', $jobs['rotate-partitions']['source'], 'the override is not applied');
        $this->assertArrayNotHasKey('owa-test-misspelt', $jobs);
    }

    /** A crashed run is distinguishable from a failed one. */
    public function testDiagnosisReportsARunThatNeverFinished()
    {
        $now      = $this->middayToday();
        $long_ago = $now - (40 * 86400);

        $row = [
            'job_name' => 'gone', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago - 500,      // finished BEFORE it started == died mid-run
            'last_status' => 'ok', 'last_message' => '-',
            'last_success_at' => $long_ago, 'last_failure_at' => 0, 'run_count' => 1, 'failure_count' => 0,
        ];

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'gone',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, true, $long_ago,
        ]);

        $this->assertStringContainsString('never finished', (string) $reason);
    }

    /** Due but inside the tolerance of a normal tick is not a fault. */
    public function testAJobDueMomentsAgoIsNotReportedAsBehind()
    {
        $now = time();

        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'fresh',
            ['command' => 'jobs-prune', 'schedule' => '* * * * *', 'params' => [], 'source' => 'code'],
            null, null, \OWA\Core\Cron::parse('* * * * *'), $now, false, true, $now,
        ]);

        $this->assertNull($reason, 'a job due within the grace period is simply waiting for the next tick');
    }

    /** An unreadable schedule is named as the reason, never defaulted. */
    public function testDiagnosisNamesAnUnreadableSchedule()
    {
        $reason = $this->callProtected($this->statusCli(), 'diagnose', [
            'wonky',
            ['command' => 'jobs-prune', 'schedule' => 'every thursday-ish', 'params' => [], 'source' => 'config'],
            null, null, null, time(), false, true, time(),
        ]);

        $this->assertStringContainsString('cannot be read', (string) $reason);
    }

    // -----------------------------------------------------------------------
    // Job lifecycle
    // -----------------------------------------------------------------------

    /**
     * A de-registered job keeps its row, is never run, and is listed as
     * orphaned. Auto-deleting would let a config typo destroy real history.
     */
    public function testAnOrphanedJobKeepsItsRowAndIsListed()
    {
        $name = $this->track('owa_test_orphan_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $db->query(sprintf(
            "INSERT INTO owa_scheduled_job (id, job_name, last_status, last_message, last_params, last_run_at, run_count)
             VALUES (%d, '%s', 'ok', '-', '-', %d, 4)",
            crc32($name), $db->prepare($name), time() - 100
        ));

        $lines = $this->callProtected($this->statusCli(), 'describeOrphans', [
            ['rotate-partitions' => []],
            $this->callProtected($this->statusCli(), 'allState'),
        ]);

        $this->assertStringContainsString($name, implode("\n", $lines));
        $this->assertStringContainsString('Orphaned', implode("\n", $lines));

        // Still there: nothing pruned it behind our back.
        $this->assertNotNull($this->callProtected($this->statusCli(), 'state', [$name]));
    }

    /**
     * A re-registered job resumes from its stored occurrence: due ONCE when the
     * slot is stale, rather than reading as never-run or firing repeatedly.
     */
    public function testAReRegisteredJobResumesFromItsStoredSlot()
    {
        $parsed = \OWA\Core\Cron::parse('@daily');
        $tz     = $this->callProtected($this->statusCli(), 'timezone');
        $stale  = time() - (10 * 86400);

        $slot = \OWA\Core\Cron::dueSlot($parsed, $stale, time(), $tz);
        $this->assertNotNull($slot, 'a ten-day-old slot must be due');

        // Once satisfied, not due again until the next occurrence.
        $this->assertNull(
            \OWA\Core\Cron::dueSlot($parsed, $slot, time(), $tz),
            'it must run once on return, not repeatedly'
        );
    }

    // -----------------------------------------------------------------------
    // Documentation is a fixture
    // -----------------------------------------------------------------------

    /**
     * The OWA_SCHEDULED_JOBS example in the shipped config template must satisfy
     * the merge rules it documents.
     *
     * Documentation fails silently: the prose says one thing and the
     * copy-pasteable block says another. While this feature was being designed
     * the example twice acquired a defect the rules forbid -- a duplicated key,
     * then an entry with no command.
     */
    public function testTheDocumentedExampleObeysItsOwnRules()
    {
        $template = \OWA\Core\Env::root() . '/owa-config-dist.php';

        if (! is_readable($template)) {
            $this->markTestSkipped('no config template to check');
        }

        $body = file_get_contents($template);

        if (strpos($body, 'OWA_SCHEDULED_JOBS') === false) {
            $this->markTestSkipped('the template does not document OWA_SCHEDULED_JOBS');
        }

        // Every commented example line naming a command must name a real one.
        preg_match_all("/'command'\s*=>\s*'([^']+)'/", $body, $m);

        $this->assertNotEmpty($m[1], 'the example should show at least one command');

        $s = \OWA\Core\CoreAPI::serviceSingleton();
        $s->loadCliCommands();

        foreach ($m[1] as $command) {
            $this->assertNotEmpty(
                $s->getCliCommandClass($command),
                "the documented example names '$command', which is not a registered command"
            );
        }

        // storage-events-rotate refuses keep=: retention is a setting.
        $this->assertDoesNotMatchRegularExpression("/'keep'|keep=/", $body,
            'the template shows keep=, which storage-events-rotate refuses');

        // Every argument the example gives a rotate is one storage-events-rotate takes.
        preg_match_all("/'params'\s*=>\s*array\(([^)]*)\)/", $body, $p);
        preg_match_all("/'([a-z-]+)'\s*=>/", implode(' ', $p[1]), $k);
        $takes = array_map(static function ($a) {
            return preg_replace('/^--|=.*$/', '', $a);
        }, array_keys(\OWA\Module\Base\Controller\PartitionRotateCli::usage()['arguments']));

        $this->assertNotEmpty($k[1]);
        $this->assertSame([], array_values(array_diff($k[1], $takes)), 'arguments storage-events-rotate does not take');
    }

    /**
     * A scheduled rotate over unpartitioned tables must report a REFUSAL, not
     * success: left as 'ok', it would show a clean history and a rising run
     * count while skipping every table.
     *
     * 'refused' rather than 'failed' so the occurrence is still consumed and it
     * is not retried every minute for a condition that will not change on its
     * own.
     */
    public function testRotateRefusesWhenNothingIsPartitioned()
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        // A scratch cube: rotate finds cubes by name, and a copy of a real one
        // is empty, so nothing another test reads is touched.
        $cubes = \OWA\Module\Base\Classes\Cube\Cubes::existing();

        if (! $cubes) {
            $this->markTestSkipped('no cube to copy the shape of.');
        }

        $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor('9' . random_int(100000000, 999999999));
        $db->query(sprintf('CREATE TABLE %s LIKE %s', $table, reset($cubes)));

        try {
            $db->query("ALTER TABLE $table REMOVE PARTITIONING");
            $this->assertFalse($db->isPartitioned($table), 'the fixture should be unpartitioned now');

            // Rotate keeps the event tables: this one stands in for an unpartitioned one.
            $ctrl = new class(['table' => $table]) extends \OWA\Module\Base\Controller\PartitionRotateCli {
                public static string $only = '';
                protected function factTables($only = null) { return [self::$only]; }
            };
            $ctrl::$only = $table;
            $ctrl->action();

            $out = $ctrl->getCliOutcome();

            $this->assertSame('refused', $out['outcome'], 'skipping every table is not success');
            $this->assertStringStartsWith('Nothing to rotate: ', $out['message']);

            // The message has to read as a sentence. The first version
            // rendered "no fact table is not partitioned" -- the plural branch
            // supplied "no fact table is" into a template that already said
            // "not partitioned".
            $this->assertStringContainsString('that table is not partitioned', $out['message'],
                'the single-table branch names the table it skipped');
            $this->assertDoesNotMatchRegularExpression(
                '/\bis not\b[^.]*\bnot\b/', $out['message'],
                'no double negative in the sentence'
            );

        } finally {

            $db->query('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /** ...and reports ok when it did rotate something. */
    public function testRotateReportsOkWhenItActuallyRotates()
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $partitioned = null;

        $ctrl = new \OWA\Module\Base\Controller\PartitionRotateCli([]);

        foreach ($this->callProtected($ctrl, 'factTables') as $t) {
            if ($db->isPartitioned($t)) { $partitioned = $t; break; }
        }

        if (! $partitioned) {
            $this->markTestSkipped('no partitioned fact table to rotate.');
        }

        $ctrl = new \OWA\Module\Base\Controller\PartitionRotateCli(['table' => $partitioned, 'dry-run' => true]);
        $ctrl->action();

        $this->assertSame('ok', $ctrl->getCliOutcome()['outcome']);
    }

    // -----------------------------------------------------------------------
    // Overrun: the lease running out while a job is still working
    // -----------------------------------------------------------------------

    /**
     * heartbeat() is what PREVENTS an overrun, and is the command's own job to
     * call -- the dispatcher is blocked inside the job and has no thread to do
     * it from.
     */
    public function testHeartbeatExtendsTheLease()
    {
        $name = $this->track('owa_test_hb_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $lease = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($lease->acquire(300));

        $before = (int) $db->getJobLock($name)['expires_at'];

        $ctrl = new \OWA\Module\Base\Controller\PartitionStatusCli([]);
        $ctrl->setJobLease($lease);

        $this->callProtected($ctrl, 'heartbeat');

        $after = (int) $db->getJobLock($name)['expires_at'];

        $this->assertGreaterThan($before, $after, 'a heartbeat must push the expiry out');
        $this->assertSame(
            $lease->getOwner(), $db->getJobLock($name)['owner'],
            'and must not change who holds it'
        );

        $lease->release();
    }

    /**
     * A heartbeat from a run that has already been superseded reports false, so
     * a long job can notice it lost the lock and stop rather than carrying on
     * alongside its replacement.
     */
    public function testHeartbeatReportsWhenTheLockHasBeenLost()
    {
        $name = $this->track('owa_test_hb_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $overrunning = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($overrunning->acquire(300));

        // Its lease runs out while it is still working, and the next tick takes
        // the lock over.
        $db->query(sprintf(
            "UPDATE owa_job_lock SET expires_at = %d WHERE job_name = '%s'",
            time() - 10, $db->prepare($name)
        ));

        $replacement = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($replacement->acquire(300));

        $this->assertFalse(
            $overrunning->refresh(300),
            'the superseded run must be told it no longer holds the lock'
        );

        $this->assertSame(
            $replacement->getOwner(), $db->getJobLock($name)['owner'],
            'and must not have stolen it back'
        );

        $replacement->release();
    }

    /**
     * Through heartbeat(): a run whose lock another run has taken over is
     * stopped, and the lock stays the replacement's.
     */
    public function testAHeartbeatAfterTheLockWasTakenOverStopsTheRun()
    {
        $name = $this->track('owa_test_hb_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        $overrunning = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($overrunning->acquire(300));

        $db->query(sprintf(
            "UPDATE owa_job_lock SET expires_at = %d WHERE job_name = '%s'",
            time() - 10, $db->prepare($name)
        ));

        $replacement = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($replacement->acquire(300));

        $ctrl = new \OWA\Module\Base\Controller\PartitionStatusCli([]);
        $ctrl->setJobLease($overrunning);

        try {
            $this->callProtected($ctrl, 'heartbeat');
            $this->fail('the superseded run carried on');
        } catch (\OWA\Core\Controller\JobLeaseLost $e) {
            $this->assertStringContainsString('lost its job lease', $e->getMessage());
        }

        $this->assertSame($replacement->getOwner(), $db->getJobLock($name)['owner'], 'the lock is still the replacement\'s');

        $replacement->release();
    }

    /** Run by hand, with no lease injected, heartbeat() does nothing at all. */
    public function testHeartbeatIsANoOpWhenRunByHand()
    {
        $ctrl = new \OWA\Module\Base\Controller\PartitionStatusCli([]);

        // No setJobLease() call: this is the hand-run case. It must not raise,
        // because a scheduled command and a hand-run one have to behave alike.
        $this->assertNull($this->callProtected($ctrl, 'heartbeat'));
    }

    /**
     * The dispatcher skips a job whose lock is live -- it does not wait, and it
     * does not start a second copy.
     *
     * This is the overrun case as the dispatcher sees it: a job that is still
     * working when the next tick arrives.
     */
    public function testTheDispatcherSkipsAJobThatIsStillRunning()
    {
        $name = $this->track('owa_test_busy_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();

        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', [
            $name => ['command' => 'jobs-prune', 'schedule' => '* * * * *'],
        ]);

        $ctrl = $this->runner();
        $jobs = $this->callProtected($ctrl, 'jobs');

        // Someone else is mid-run.
        $held = new \OWA\Module\Base\Classes\JobLease($name);
        $this->assertTrue($held->acquire(3600));

        $this->callProtected($ctrl, 'considerJob', [$name, $jobs[$name], false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);

        $this->assertNotNull($state, 'the state row is still materialised');
        $this->assertSame(0, (int) $state->get('run_count'), 'but no run was recorded');
        $this->assertSame(
            $held->getOwner(), $db->getJobLock($name)['owner'],
            'the running job keeps its lock'
        );

        $held->release();
    }

    /**
     * ...and once the lock is gone, the same job runs on the next tick. The
     * skip is a deferral, not a loss: the occurrence stays unsatisfied.
     */
    public function testASkippedJobRunsOnceTheLockClears()
    {
        $name = $this->track('owa_test_defer_' . bin2hex(random_bytes(3)));

        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', [
            $name => ['command' => 'jobs-prune', 'schedule' => '* * * * *'],
        ]);

        $ctrl = $this->runner();
        $jobs = $this->callProtected($ctrl, 'jobs');

        $held = new \OWA\Module\Base\Classes\JobLease($name);
        $held->acquire(3600);
        $this->callProtected($ctrl, 'considerJob', [$name, $jobs[$name], false, false]);
        $held->release();

        $this->callProtected($ctrl, 'considerJob', [$name, $jobs[$name], false, false]);

        $state = $this->callProtected($ctrl, 'state', [$name]);

        $this->assertSame(1, (int) $state->get('run_count'), 'the deferred occurrence still ran');
        $this->assertSame('ok', $state->get('last_status'));
    }

    /**
     * The lock is taken with the COMMAND's lease, not a fixed default -- which
     * is what lets storage-events-rotate ask for longer when it has more to do.
     *
     * Goes through the dispatcher on purpose. Constructing a JobLease directly
     * and handing it a number only proves the lease object honours what it is
     * given; it says nothing about whether runJob() asked the controller. That
     * distinction is not academic -- hardcoding the lease in the dispatcher
     * passed an earlier version of this test.
     */
    public function testTheDispatcherTakesTheLockWithTheCommandsOwnLease()
    {
        $name = $this->track('owa_test_lease_' . bin2hex(random_bytes(3)));
        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $s    = \OWA\Core\CoreAPI::serviceSingleton();

        // A command whose lease is unmistakable, so a hardcoded one cannot
        // masquerade as it.
        // Registered on the MODULE, not just the service map: loadJobs()
        // rebuilds the command map from the modules on every call, so anything
        // set only on the map is wiped before the registry is read.
        $s->modules['base']->cli_commands['owa-test-lease-stub'] = 'base.owaTestLeaseStub';
        $s->setMapValue('actions', 'base.owaTestLeaseStub', [
            'class_name' => 'OwaTestLeaseStubCli',
            'file'       => '',
        ]);

        \OWA\Core\CoreAPI::setSetting('base', 'scheduled_jobs', [
            $name => ['command' => 'owa-test-lease-stub', 'schedule' => '* * * * *'],
        ]);
        OwaTestLeaseStubCli::$job = $name;

        $ctrl = $this->runner();
        $jobs = $this->callProtected($ctrl, 'jobs');

        $this->assertArrayHasKey($name, $jobs, 'the stub job should be registered');

        // Hold the lock ourselves so the dispatcher's acquire fails and the row
        // it would have written is the one we can inspect... no: instead let it
        // run, and read the lock back from inside the job.
        OwaTestLeaseStubCli::$seen_expiry = 0;

        $this->callProtected($ctrl, 'considerJob', [$name, $jobs[$name], false, false]);

        $this->assertGreaterThan(
            0, OwaTestLeaseStubCli::$seen_expiry,
            'the job should have observed its own lock while running'
        );

        $this->assertEqualsWithDelta(
            time() + OwaTestLeaseStubCli::LEASE,
            OwaTestLeaseStubCli::$seen_expiry,
            10,
            'the lock must expire at the lease the COMMAND asked for, not a fixed default'
        );
    }

    /**
     * The lease arithmetic at sizes this installation does not have.
     *
     * Tested through leaseFor() because the interesting terms are both zero on
     * a maintained install -- so a test that only recomputes the estimate from
     * live state agrees with every wrong version of the formula.
     */
    public function testTheLeaseArithmetic()
    {
        $lease = fn(int $st, int $rows) => \OWA\Module\Base\Controller\PartitionRotateCli::leaseFor($st, $rows);

        // Nothing to do, and a few hundred rows, are both the floor.
        $this->assertSame(1800, $lease(0, 0));
        $this->assertSame(1800, $lease(1, 569), 'one cheap statement is still the floor');
        $this->assertSame(1800, $lease(0, 999999), 'sub-million never reaches the floor');

        // Rows drive it, and drive it smoothly.
        $this->assertSame(3120, $lease(1, 10000000), '10M rows: 120 + 3000');
        $this->assertSame(15120, $lease(1, 50000000), '50M rows: 120 + 15000');
        $this->assertGreaterThan($lease(1, 10000000), $lease(1, 20000000), 'more data means a longer lease');

        // Statements matter, but far less than data -- which is the whole point.
        $this->assertSame(1800, $lease(5, 0), 'five empty merges are still the floor');
        $this->assertLessThan($lease(1, 50000000), $lease(20, 0), 'twenty statements cost less than 50M rows');

        // Never negative, never below the floor.
        $this->assertSame(1800, $lease(0, -1));
        $this->assertSame(1800, $lease(-3, 0));
    }

    /**
     * A real lead gap: one statement creating many periods over a tiny table
     * must NOT be priced per period.
     *
     * This is the case that produced a 2.6-hour lease for 1.52 seconds of work.
     */
    public function testCreatingManyPeriodsOverLittleDataIsCheap()
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = 'owa_domstream';

        if (! $db->isPartitioned($table)) {
            $this->markTestSkipped("$table is not partitioned.");
        }

        $spans = $db->getPartitionSpans($table);

        if (count($spans) < 2) {
            $this->markTestSkipped("$table has too few partitions to open a gap in.");
        }

        $granularity = $db->inferPartitionGranularity($table) ?: 'monthly';

        // Keep ONE span, so the gap is the whole lead however much history this
        // installation has. Keeping six worked on a table with years behind it
        // and left only seven periods to rebuild on a freshly installed one,
        // where the six covered half of everything there was.
        $keep = array_slice($spans, 0, 1);

        try {
            // Strip the lead, leaving a gap a rotate would have to rebuild.
            $db->query("ALTER TABLE $table REMOVE PARTITIONING");
            owa_test_partition_table($table, \OWA\Core\Db::makePartitionRanges(
                $keep[0]['start'],
                date('Ymd', strtotime(end($keep)['less_than'] . ' -1 day')),
                $granularity
            ));

            $planned = (int) $db->extendPartitions(
                $table, $granularity, \OWA\Core\Db::partitionLeadBoundary(), true
            )['planned'];

            $this->assertGreaterThanOrEqual(10, $planned, 'the fixture should leave real work to do');

            $lease = (new \OWA\Module\Base\Controller\PartitionRotateCli(['table' => $table]))->getJobLease();

            $this->assertSame(
                1800, $lease,
                sprintf('%d periods over a few hundred rows is one cheap statement, not %ds of work', $planned, $lease)
            );

        } finally {
            $db->query("ALTER TABLE $table REMOVE PARTITIONING");
            owa_test_partition_table($table, \OWA\Core\Db::makePartitionRanges(
                $spans[0]['start'],
                date('Ymd', strtotime(end($spans)['less_than'] . ' -1 day')),
                $granularity
            ));
        }

        $this->assertCount(count($spans), $db->getPartitionSpans($table), 'the fixture must be restored');
    }

    // -----------------------------------------------------------------------
    // One cron line, from one place
    // -----------------------------------------------------------------------

    /**
     * The crontab line is emitted on four surfaces -- the status command, the
     * admin banner, the install page and the docblocks -- and an installation
     * shown two different lines for the same install has to guess which is
     * right. SchedulerHealth::cronLine() is the one source; this reddens if
     * anyone hand-rolls another.
     *
     * Two rules, because they fail differently. A doc example cannot call the
     * helper, so it is held to the FORM; runtime code can, so it is held to the
     * helper itself.
     */
    public function testEveryCronLineComesFromTheOneHelper()
    {
        $root  = dirname(__DIR__);
        $files = ['owa-config-dist.php'];

        foreach (['modules', 'Core'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getExtension() === 'php') {
                    $files[] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
        }

        $runtime = [];

        foreach ($files as $rel) {
            foreach (explode("\n", (string) file_get_contents($root . '/' . $rel)) as $n => $line) {

                // Only lines that actually present a crontab entry. Prose that
                // merely mentions the expression is not one.
                if (strpos($line, '* * * * *') === false || strpos($line, 'cmd=schedule-run') === false) {
                    continue;
                }

                $where = $rel . ':' . ($n + 1);

                $this->assertStringContainsString('&& php cli.php cmd=schedule-run', $line,
                    $where . ' presents a crontab line in a different form from '
                    . 'SchedulerHealth::cronLine(). Every surface must show the same line.');

                // A docblock cannot call the helper; runtime code has no excuse.
                $trimmed = ltrim($line);
                if ($trimmed[0] !== '*' && strpos($trimmed, '//') !== 0 && strpos($trimmed, '#') !== 0) {
                    $runtime[] = $where;
                }
            }
        }

        $this->assertCount(1, $runtime,
            'Exactly one place may BUILD the cron line at runtime; found: ' . implode(', ', $runtime));
        $this->assertStringContainsString('SchedulerHealth.php', $runtime[0],
            'The one place that builds it must be SchedulerHealth::cronLine().');
    }

    /**
     * ...and the diagnosis that tells an operator the dispatcher is dead prints
     * that exact line, not an approximation of it. This is the copy-paste the
     * whole feature exists to deliver.
     */
    public function testTheDispatcherDiagnosisPrintsTheCanonicalCronLine()
    {
        $now      = time();
        $long_ago = $now - (40 * 86400);

        // A stale row, not a missing one. With no row at all, dueSlot() returns
        // TODAY's occurrence, so a daily job is at most 24 hours late -- inside
        // its own one-interval grace period, therefore not behind, and diagnose()
        // correctly says nothing. Reaching the never-run branch needs a job that
        // is genuinely overdue.
        $row = [
            'job_name' => 'lonely', 'last_run_slot' => $long_ago, 'last_run_at' => $long_ago,
            'last_finished_at' => $long_ago, 'last_status' => 'ok', 'last_message' => '-',
            'last_success_at' => $long_ago, 'last_failure_at' => 0, 'run_count' => 1,
            'failure_count' => 0,
        ];

        $reason = (string) $this->callProtected($this->statusCli(), 'diagnose', [
            'lonely',
            ['command' => 'jobs-prune', 'schedule' => '@daily', 'params' => [], 'source' => 'code'],
            $row, null, \OWA\Core\Cron::parse('@daily'), $now, false, false, 0,
        ]);

        $this->assertStringContainsString(
            \OWA\Module\Base\Classes\SchedulerHealth::cronLine(), $reason,
            'The never-run diagnosis must print the same line the banner does.'
        );
    }

}


/**
 * A command with a distinctive lease, used to prove the dispatcher asks the
 * controller rather than using a constant. It records the lock's expiry as it
 * sees it from inside its own run.
 */
class OwaTestLeaseStubCli extends \OWA\Core\Controller\Cli {

    const LEASE = 4321;

    /** @var int */
    public static $seen_expiry = 0;

    /** @var string the job the test runs this as, whose lock it reads */
    public static $job = '';

    function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function getJobLease() {

        return self::LEASE;
    }

    function action() {

        // The dispatcher names the lock after the job. The newest lock is not
        // necessarily this one: others taken in the same second tie with it.
        $lock = \OWA\Core\CoreAPI::dbSingleton()->getJobLock( self::$job );

        self::$seen_expiry = (int) ( $lock['expires_at'] ?? 0 );
    }
}


/**
 * A command that reads its own job's state row while it runs, and fails when
 * told to.
 */
class OwaTestStateStubCli extends \OWA\Core\Controller\Cli {

    /** @var array|null the state row as the run saw it */
    public static $seen = null;

    public static function usage() {

        return [ 'description' => 'A test stub that reads its own state row.', 'arguments' => [
            'job'     => [ 'type' => 'string', 'description' => 'Its job name.' ],
            '--fail'  => [ 'type' => 'flag', 'description' => 'Fail.' ],
            '--final' => [ 'type' => 'flag', 'description' => 'Fail, and give up.' ],
            '--usage' => [ 'type' => 'flag', 'description' => 'Fail with a usage error.' ],
        ] ];
    }

    function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    function action() {

        self::$seen = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            'SELECT last_run_at, last_finished_at FROM owa_scheduled_job WHERE job_name = ?',
            [ (string) $this->param( 'job' ) ] );

        if ( $this->param( 'final' ) ) {

            return $this->fail( 'told to give up', true );
        }

        if ( $this->param( 'usage' ) ) {

            return $this->usageError( 'told to fail with a usage error' );
        }

        if ( $this->param( 'fail' ) ) {

            return $this->fail( 'told to fail' );
        }
    }
}
