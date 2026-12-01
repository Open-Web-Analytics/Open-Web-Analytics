<?php
/**
 * Shared bootstrap for PHP tests that need the full OWA framework + DB
 * (the "beacon-contract" ingestion tests). Pure-helper tests like
 * OwaLibTest do NOT use this — they load owa_lib standalone.
 *
 * Boots OWA once in the same 'tracking' request type that log.php uses, so
 * \OWA\Core\CoreAPI::logEvent() runs the real ingestion pipeline synchronously
 * (queue_tracking_events defaults to false) down to the INSERT into the raw
 * event table (base.event_raw).
 *
 * These tests write to the configured OWA database (the dev/test schema in
 * owa-config.php). Each test uses a unique GUID and removes its own row in
 * tearDown, so residue is bounded to a single row even on failure.
 */

if (!defined('OWA_TEST_BOOTSTRAPPED')) {

    define('OWA_TEST_BOOTSTRAPPED', true);

    // Locate the OWA root (this file lives in <root>/tests).
    $owa_root = dirname(__DIR__) . '/';

    // A tracking beacon has no authenticated user. Ensure the CLI/test
    // context looks like an anonymous request.
    if (!isset($_SERVER['HTTP_USER_AGENT'])) {
        // Non-robotic UA: under the default spam_detection (normal) a robot
        // agent scores the default threshold and is not stored.
        $_SERVER['HTTP_USER_AGENT'] =
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/120.0 Safari/537.36';
    }
    $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '203.0.113.10';

    require_once($owa_root . 'owa.php');

    // Instantiate in the same role as log.php's beacon endpoint.
    $GLOBALS['owa_test_instance'] = new owa([
        'tracking_mode' => true,
        'request_type' => 'tracking',
    ]);

    owa_test_pause_scheduler();

    /*
     * PHPUnit must see PHP's warnings. Under OWA_DEBUG, which the dev config
     * defines, booting installs OWA's own PHP error handler, which writes a
     * warning to the log and returns -- so a warning that fails CI (where
     * there is no config and no debug) passed here unseen.
     */
    $handler = set_error_handler(null);
    if (!(is_array($handler) && $handler[0] instanceof \OWA\Module\Base\Classes\Error)) {
        set_error_handler($handler);
    }

    /*
     * Tracking bundles go to a directory of the suite's own. Creating a
     * Profile or saving its tag settings publishes its bundle,
     * and a test doing either would otherwise leave files under the
     * install's public/tracker/ for Profiles it then deletes.
     */
    if (defined('PHPUNIT_COMPOSER_INSTALL')) {
        \OWA\Module\Base\Classes\TrackerBundle::$outDir = sys_get_temp_dir() . '/owa-test-bundles-' . getmypid() . '/';
        register_shutdown_function(static function () {
            exec('rm -rf ' . escapeshellarg(sys_get_temp_dir() . '/owa-test-bundles-' . getmypid()));
        });
    }
}

/**
 * Hold every scheduled job's lease for as long as this PHPUnit process runs.
 *
 * The suite writes to the configured database, and on a development install
 * that database also has a cron running `cmd=schedule-run` every minute.
 * Unheld, the two collide both ways: a routine cube build can pick up a test's
 * fixture cube and drop its working tables mid-test, and a build of the
 * install's real cube can fail on a column an update test has just rolled
 * back. With the
 * leases held, schedule-run skips each job for the tick ("already running")
 * and nothing is recorded as a failure.
 *
 * Only in a PHPUnit process: a child PHP a test starts loads this file too,
 * and must not wait on leases its parent holds. A job running when the suite
 * starts is waited for.
 *
 * A run that is killed never runs its shutdown function, and its leases held
 * every job off the scheduler for the whole lease. So each is owned as
 * phpunit:<host>:<pid> (owa_test_lease_owner()), and a lease whose PHPUnit
 * on this host has gone is taken back at the next run's start
 * (owa_test_lease_is_orphaned()). One held elsewhere waits out its lease.
 */
function owa_test_pause_scheduler(): void
{
    if (!defined('PHPUNIT_COMPOSER_INSTALL') || !owa_test_db_available()) {
        return;
    }

    $lease = 3 * 3600;
    $held  = [];
    $db    = \OWA\Core\CoreAPI::dbSingleton();

    foreach (array_keys(\OWA\Module\Base\Classes\JobStatus::jobs()) as $name) {
        $lock = new \OWA\Module\Base\Classes\JobLease($name, owa_test_lease_owner());

        $holder = (string) ($db->getJobLock($name)['owner'] ?? '');

        if (owa_test_lease_is_orphaned($holder)) {
            fwrite(STDERR, "bootstrap: took back \"$name\" from $holder, a run that has ended.\n");
            $db->releaseJobLock($name, $holder);
        }

        for ($waited = 0; !$lock->acquire($lease); $waited += 2) {
            if ($waited >= 120) {
                fwrite(STDERR, "bootstrap: scheduled job \"$name\" is still running after 120s; "
                    . "the suite runs alongside it.\n");
                continue 2;
            }

            sleep(2);
        }

        $held[] = $lock;
    }

    register_shutdown_function(static function () use ($held) {
        foreach ($held as $lock) {
            $lock->release();
        }
    });
}

/** The owner this PHPUnit process holds the scheduled jobs' leases as. */
function owa_test_lease_owner(): string
{
    return 'phpunit:' . gethostname() . ':' . getmypid();
}

/**
 * Whether a lease's owner is a PHPUnit run on this host that has ended: its
 * pid no longer runs, or runs something other than PHPUnit (the pid reused).
 */
function owa_test_lease_is_orphaned(string $owner): bool
{
    if (!preg_match('/^phpunit:(.+):(\d+)$/', $owner, $m) || $m[1] !== gethostname() || (int) $m[2] === getmypid()) {
        return false;
    }

    $cmdline = @file_get_contents('/proc/' . $m[2] . '/cmdline');

    if ($cmdline === false) {
        // No /proc: only a pid signal 0 cannot reach is known to be gone.
        return function_exists('posix_kill') && !@posix_kill((int) $m[2], 0) && posix_get_last_error() === 3;
    }

    return strpos($cmdline, 'phpunit') === false;
}

/**
 * Returns true if the OWA database is reachable, so tests can skip cleanly
 * (rather than error) in environments without DB access. Uses a real
 * SELECT round-trip: mysqli_report is OFF and mysqli_init() leaves a truthy
 * handle even on a failed connect, so connection_status alone is unreliable.
 *
 * A FAILED probe is the expected, healthy path on a runner with no database --
 * it is how 143 tests know to skip. But mysqli_real_connect() reports failure
 * by raising a PHP warning, not by throwing, so the catch below never sees it
 * and the warning surfaces attributed to whichever test happened to probe
 * first. That one unavoidable warning is what kept failOnWarning off, which in
 * turn let real warnings accumulate unnoticed.
 *
 * So the probe swallows diagnostics for its own duration only. This suppresses
 * nothing else: the handler is installed immediately before the round-trip and
 * restored immediately after, including on the throw path.
 */
function owa_test_db_available(): bool
{
    set_error_handler(static function () { return true; });

    try {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $row = $db->get_row('SELECT 1 AS ok');
        $ok  = is_array($row) && isset($row['ok']) && $row['ok'] == 1;
    } catch (\Throwable $e) {
        $ok = false;
    } finally {
        restore_error_handler();
    }

    /*
     * Where a job promises a database (OWA_E2E_DB_HOST, as CI's database jobs
     * set), one that cannot be reached is a failure: answered false, every
     * database test skipped and the job passed green with none of them run.
     */
    if (!$ok && (string) getenv('OWA_E2E_DB_HOST') !== '') {
        throw new \RuntimeException('OWA_E2E_DB_HOST is set, but the database does not answer; the database tests would be skipped, not run.');
    }

    if (!$ok) {
        return false;
    }

    /*
     * A database behind the code is not one to test against: a test that runs
     * Module::update() or cmd=core-update-schema applies the code's pending
     * updates to it, or records their version without them -- a development
     * install's database left at a schema its tables do not have. Its tests
     * are skipped instead; a CI database is always current, so there it fails.
     */
    $behind = owa_test_schema_behind();

    if ($behind !== '') {

        if ((string) getenv('OWA_E2E_DB_HOST') !== '') {
            throw new \RuntimeException($behind);
        }

        static $told = false;

        if (!$told) {
            fwrite(STDERR, "\n[owa tests] {$behind} Database tests are skipped.\n");
            $told = true;
        }

        return false;
    }

    return true;
}

/**
 * Why the test database is behind the code: its stored Base schema version
 * is lower than the code requires. '' when it is not.
 *
 * Asked once per process, before any test has changed the stored version
 * (UpgradeGateTest and others set it lower and put it back), and read from
 * the table, not the settings in memory.
 */
function owa_test_schema_behind(): string
{
    static $answer = null;

    if ($answer === null) {

        $answer   = '';
        $required = (int) \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version;
        $row      = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            "SELECT value FROM %s WHERE module = 'base' AND name = 'schema_version' AND scope_type = 'install'",
            \OWA\Core\CoreAPI::entityFactory('base.setting')->getTableName()));
        $stored   = is_array($row) ? (int) @unserialize((string) $row['value']) : 0;

        if ($stored > 0 && $stored < $required) {
            $answer = sprintf('The test database is at Base schema %d and the code requires %d.', $stored, $required);
        }
    }

    return $answer;
}

/**
 * One partition per day of a fixture cube, from $from to today.
 *
 * A new cube's partitions are daily from the 1st of this month, and
 * extendPartitionsBack() adds earlier months whole. So a test using days
 * counted back from today has them in a month-wide partition early in a month
 * and in day partitions later -- built together or apart, settled at a
 * different moment -- and passes or fails by the date. This makes the days it
 * uses day partitions on any date.
 *
 * @param string $table cube table
 * @param int    $from  yyyymmdd, the first day the test uses
 */
function owa_test_daily_partitions(string $table, int $from): void
{
    $db = \OWA\Core\CoreAPI::dbSingleton();

    $db->extendPartitionsBack($table, (string) $from);

    $to    = (int) date('Ymd', strtotime('+1 day'));
    $names = [];
    $start = null;
    $end   = null;

    foreach ($db->getPartitionSpans($table) as $span) {

        if ((int) $span['less_than'] > $from && (int) $span['start'] < $to) {

            $names[] = $span['name'];
            $start   = $start ?? (string) $span['start'];
            $end     = (string) $span['less_than'];
        }
    }

    $ranges = \OWA\Core\Db::makePartitionRangesForSpan($start, $end, 'daily');

    if (count($ranges) !== count($names)
        && !$db->reshapePartitions($table, $names, $ranges)) {

        throw new \RuntimeException('splitting ' . $table . ' into day partitions failed: '
            . $db->lastQueryError());
    }
}

/**
 * A module's settings-page fieldsets, whether or not the module is switched on.
 *
 * registerAdminPanels() runs only for an ACTIVE module, and is_active lives in
 * the database -- so on an install with no database (CI's unit job) the page is
 * not registered and a test asserting what it renders has nothing to look at.
 * Registering the module directly exercises the real registration code without
 * needing an activated install, which keeps those tests RUNNING in CI rather
 * than skipping there and only ever being checked on a developer's box.
 *
 * @param  string $do    the page's action name
 * @param  string $class the module class to fall back to
 * @return array ordered fieldset declarations
 */
function owa_test_page_fieldsets( string $do, string $class ): array
{
    $sets = \OWA\Module\Base\Classes\SettingsForm::pageFieldSets( $do );

    if ( $sets ) {
        return $sets;
    }

    $module = new $class();
    $module->registerAdminPanels();

    return \OWA\Module\Base\Classes\SettingsForm::pageFieldSets(
        $do, [ $module->getAdminPanels() ] );
}

/**
 * A controller built as its request would build it. A CLI command's
 * constructor exits outside a CLI request, so one is built with the request
 * type set to cli, and the type is put back after.
 *
 * @param class-string $class
 * @param array<string, mixed> $params
 * @return object
 */
function owa_test_controller( string $class, array $params ): object {

    if ( ! is_subclass_of( $class, \OWA\Core\Controller\Cli::class ) ) {
        return new $class( $params );
    }

    $was = \OWA\Core\CoreAPI::getSetting( 'base', 'request_type' );
    \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', \OWA\Core\RequestType::CLI );

    try {
        return new $class( $params );
    } finally {
        \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', $was );
    }
}

/**
 * A test's filters written short, `pagePath==/a,pageViews>1`, as the parts a
 * query takes: dimensionFilters, and metricFilters for a metric's name. Test
 * shorthand only -- OWA reads no filter text -- through the reader Update109
 * keeps for the text it converts.
 *
 * @param  string $text
 * @return array{dimensionFilters: list<array<string, mixed>>, metricFilters: list<array<string, mixed>>}
 */
function owa_test_filters(string $text): array
{
    $metrics = \OWA\Core\CoreAPI::getAllMetrics();
    $out     = ['dimensionFilters' => [], 'metricFilters' => []];

    foreach ((array) \OWA\Module\Base\Update\Update109::partsOf($text) as $part) {

        if (array_key_exists($part['dimension'], $metrics)) {
            $out['metricFilters'][] = ['metric' => $part['dimension']] + array_diff_key($part, ['dimension' => true]);
        } else {
            $out['dimensionFilters'][] = $part;
        }
    }

    return $out;
}

/** Filter a query by owa_test_filters()'s shorthand. */
function owa_test_set_filters(\OWA\Module\Base\Classes\ResultSetManager $rsm, string $text): void
{
    $filters = owa_test_filters($text);

    $rsm->setFilters($filters['dimensionFilters'], $filters['metricFilters']);
}
