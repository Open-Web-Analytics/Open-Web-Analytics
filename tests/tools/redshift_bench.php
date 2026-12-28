<?php

/**
 * Report reads timed on MySQL and on Redshift, on the same manufactured rows
 * (tests/BenchDataset.php) at growing sizes. Run by
 * .github/workflows/redshift-bench.yml, by hand only: a scratch install's
 * MySQL on the runner, and the workgroup ci/redshift/run.sh made.
 *
 *   OWA_BENCH_PHASE=mysql php tests/tools/redshift_bench.php
 *   OWA_BENCH_PHASE=redshift php tests/tools/redshift_bench.php
 *
 *   OWA_BENCH_PHASE    mysql: make the Property and its MySQL cube, then at
 *                      each size add rows and time the reads; redshift: the
 *                      same in Redshift for the sizes MySQL reached, compared
 *                      with MySQL's answers, then the report
 *   OWA_BENCH_SIZES    rows, ascending, comma-separated (1000000,10000000)
 *   OWA_BENCH_REPEATS  runs of each query at each size, the first included (5;
 *                      at most 3 from 100 million rows)
 *   OWA_BENCH_STORES   mysql to report after the MySQL phase, without AWS
 *   OWA_BENCH_OUT      the results as JSON, passed between phases (bench-results.json)
 *   OWA_BENCH_BLOCK    rows a MySQL insert adds, a power of ten; each size a multiple of it (1000000)
 *   OWA_BENCH_MYSQL_DIR where MySQL keeps its data: a size that would not fit is not tried
 *   OWA_TEST_REDSHIFT_* as tests/RedshiftLiveTest.php reads them
 *
 * Two phases because the AWS role's credentials last an hour, and MySQL's
 * inserts alone can take longer: the workflow assumes the role after the
 * MySQL phase. A query reads through ResultSetManager, as a report does,
 * with the Property's read store switched between them. The first run is
 * reported apart from the median of the rest; Redshift's result cache is off
 * for the login, so a repeat is computed again. Both stores' answers are
 * compared: a difference is reported, the timing kept.
 *
 * Results go to stdout and, in a workflow, its step summary, as a markdown
 * table. Nothing printed names the AWS account.
 */

require_once dirname(__DIR__) . '/bootstrap_owa.php';
require_once dirname(__DIR__) . '/PropertyFixtures.php';
require_once dirname(__DIR__) . '/BenchDataset.php';
require_once dirname(__DIR__) . '/BenchAnswers.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\ResultSetManager;
use OWA\Module\Redshift\Classes\Redshift;

const BENCH_PROPERTY = 7799000000000001;

/** MySQL's rows per insert, OWA_BENCH_BLOCK; Redshift's are this times ten. */
define('BENCH_BLOCK', (int) (getenv('OWA_BENCH_BLOCK') ?: 1000000));

/** A MySQL read stops after this long. */
const BENCH_MYSQL_TIMEOUT_MS = 300000;

/** The longest one Redshift fill statement may run: up to 10 blocks of rows. */
const BENCH_REDSHIFT_FILL_SECONDS = 1800;

/** How a read stopped at the report limit (ResultSetManager::QUERY_SECONDS) begins. */
const BENCH_CUT_OFF = 'cut off at the report limit: ';

function bench_say(string $line): void
{
    fwrite(STDERR, '[' . gmdate('H:i:s') . "] $line\n");
}

function bench_fail(string $why): void
{
    bench_say("FAILED: $why");
    exit(1);
}

/** @return list<array{label: string, metrics: list<string>, dimensions: list<string>, filters?: list<array{0: string, 1: string, 2: string}>, sort?: string, limit?: int, days?: int}> */
function bench_queries(): array
{
    return [
        ['label' => 'Totals, 29 metrics', 'metrics' => ['eventCount', 'pageViews', 'exits', 'exitRate', 'entrances',
            'transactions', 'transactionRevenue', 'sessions', 'totalUsers', 'newUsers', 'pageViewsPerSession',
            'revenuePerTransaction', 'revenuePerSession', 'purchasingSessions', 'ecommerceConversionRate',
            'eventCountPerUser', 'pageViewsPerUser', 'averageEngagementTimePerUser', 'revenuePerUser', 'sessionsPerUser',
            'eventsPerSession', 'totalEngagementTime', 'averageEngagementTimePerSession', 'averageEngagementTimePerPageView',
            'engagedSessions', 'bouncedSessions', 'engagementRate', 'bounceRate', 'engagedSessionsPerUser'], 'dimensions' => []],
        ['label' => 'Daily trend', 'metrics' => ['sessions', 'totalUsers', 'pageViews', 'engagementRate'],
            'dimensions' => ['date'], 'limit' => 400],
        ['label' => 'Top pages', 'metrics' => ['pageViews', 'sessions', 'totalUsers', 'entrances', 'exits', 'exitRate',
            'totalEngagementTime'], 'dimensions' => ['pagePath'], 'sort' => 'pageViews'],
        ['label' => 'Landing page by channel', 'metrics' => ['sessions', 'engagedSessions', 'bounceRate', 'transactionRevenue'],
            'dimensions' => ['landingPage', 'sessionChannel'], 'sort' => 'sessions'],
        ['label' => 'Source / medium', 'metrics' => ['sessions', 'totalUsers', 'newUsers', 'ecommerceConversionRate',
            'transactionRevenue'], 'dimensions' => ['sessionSourceMedium'], 'sort' => 'sessions'],
        ['label' => 'Country and city', 'metrics' => ['totalUsers', 'sessions', 'pageViews'],
            'dimensions' => ['country', 'city'], 'sort' => 'totalUsers'],
        ['label' => 'Pages matching a pattern, by month', 'metrics' => ['pageViews', 'sessions'], 'dimensions' => ['yearMonth'],
            'filters' => [['pagePath', '^/(blog|docs)/item-00', '=~']]],
        ['label' => 'Device and browser', 'metrics' => ['sessions', 'engagementRate', 'averageEngagementTimePerSession'],
            'dimensions' => ['deviceType', 'browserType']],
        ['label' => 'Hour by day of week', 'metrics' => ['sessions'], 'dimensions' => ['hour', 'dayOfWeek'], 'limit' => 200],
        ['label' => 'Top pages, last 30 days', 'metrics' => ['pageViews', 'sessions', 'totalUsers'],
            'dimensions' => ['pagePath'], 'sort' => 'pageViews', 'days' => 30],
    ];
}

/**
 * One read through ResultSetManager from a store.
 *
 * @return array{seconds: float, errors: list<string>, answer: array<string, mixed>}
 */
function bench_read(string $store, array $query, string $yesterday): array
{
    CoreAPI::setSetting('base', 'cube_default_store', $store);
    Cubes::forgetExistence();

    $rsm = new ResultSetManager();
    $rsm->setMetrics($query['metrics']);
    $rsm->setDimensions($query['dimensions'] ?: null);
    $rsm->setTimePeriod('date_range', date('Ymd', strtotime($yesterday . ' -' . (($query['days'] ?? BenchDataset::DAYS) - 1) . ' days')), $yesterday);
    $rsm->setSiteId(BenchDataset::SITE);
    $rsm->setLimit($query['limit'] ?? 100);

    foreach ($query['filters'] ?? [] as [$name, $value, $operator]) {
        $rsm->addFilter($name, $value, $operator);
    }

    if (isset($query['sort'])) {
        $rsm->setSort([['name' => $query['sort'], 'descending' => true]]);
    }

    $db     = CoreAPI::dbSingleton();
    $before = $db->queryErrorCount();
    $start  = microtime(true);
    $rs     = $rsm->getResults();
    $failed = $db->queryErrorCount() > $before;

    $values = fn (array $row) => array_map(function ($cell) {
        $value = is_array($cell) ? ($cell['value'] ?? null) : $cell;

        return is_numeric($value) ? round((float) $value, 6) : $value;
    }, $row);

    $rows = array_map($values, array_values((array) $rs->resultsRows));

    if (!isset($query['sort'])) {
        usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
    }

    $errors = array_values(array_map('strval', (array) $rs->errors));

    // A report answers a failed statement with no rows and no error: the count of
    // refused statements tells it apart from a real empty answer.
    if ($failed) {
        $said     = $store === 'redshift' ? Redshift::connection('read')->lastQueryError() : $db->lastQueryError();
        $cut      = preg_match('/maximum statement execution time|max_statement_time|Cancelled after/i', $said);
        $errors[] = ($cut ? BENCH_CUT_OFF : 'a statement failed: ') . $said;
    }

    return [
        'seconds' => microtime(true) - $start,
        'errors'  => $errors,
        'answer'  => ['rows' => $rows, 'aggregates' => $values((array) $rs->aggregates)],
    ];
}

/** @param list<float> $values */
function bench_median(array $values): ?float
{
    if (!$values) {
        return null;
    }

    sort($values);
    $mid = intdiv(count($values), 2);

    return count($values) % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}

function bench_seconds(?float $seconds): string
{
    if ($seconds === null) {
        return '–';
    }

    return $seconds < 10 ? sprintf('%.2f s', $seconds) : sprintf('%.0f s', $seconds);
}

/** Free bytes where the MySQL server keeps its data, from the workflow (OWA_BENCH_MYSQL_DIR), else null. */
function bench_free_bytes(): ?float
{
    $dir = (string) getenv('OWA_BENCH_MYSQL_DIR');

    return $dir !== '' && is_dir($dir) ? (float) disk_free_space($dir) : null;
}

// ---- the phases -------------------------------------------------------------

/**
 * Add rows to a cube until it holds $size, $per blocks a statement.
 *
 * @return float seconds
 */
function bench_fill(\OWA\Core\Db $conn, string $table, int $have, int $size, bool $mysql): float
{
    $start = microtime(true);
    $per   = $mysql ? 1 : 10;

    for ($offset = $have; $offset < $size; $offset += BENCH_BLOCK * $per) {
        $multiple = (int) min($per, ($size - $offset) / BENCH_BLOCK);

        $sql = BenchDataset::insertStatement($table, $offset, $multiple, BENCH_BLOCK, $mysql);

        // query() cancels a Data API statement after 60 seconds; batch() takes its own limit.
        if (($mysql ? $conn->query($sql) : $conn->batch([$sql], BENCH_REDSHIFT_FILL_SECONDS)) === false) {
            bench_fail(($mysql ? 'MySQL' : 'Redshift') . " adding rows from $offset: " . $conn->lastQueryError());
        }
    }

    if ($mysql) {
        $conn->query(sprintf('ANALYZE TABLE %s', $table));
    } else {
        $conn->batch([sprintf('ANALYZE %s', $table)], BENCH_REDSHIFT_FILL_SECONDS);
    }

    return microtime(true) - $start;
}

/**
 * Every query, $runs times, on one store.
 *
 * @return list<array{label: string, first: float, median: ?float, errors: list<string>, answer: array<string, mixed>}>
 */
function bench_queries_on(string $store, int $size, int $runs, string $yesterday): array
{
    $out = [];

    foreach (bench_queries() as $query) {
        $times = [];

        for ($i = 0; $i < $runs; $i++) {
            $read    = bench_read($store, $query, $yesterday);
            $times[] = $read['seconds'];

            if ($read['errors']) {
                break;
            }
        }

        $line  = ['label' => $query['label'], 'first' => $times[0], 'median' => bench_median(array_slice($times, 1)),
            'errors' => $read['errors'], 'answer' => $read['answer']];
        $out[] = $line;

        bench_say(sprintf('%s rows, %s, %s: first %s, then %s%s', number_format($size), $query['label'], $store,
            bench_seconds($line['first']), bench_seconds($line['median']),
            $line['errors'] ? ' ERRORS: ' . implode('; ', $line['errors']) : ''));
    }

    return $out;
}

/** 'cut off' or 'error' for a read with errors, else null. */
function bench_failure(array $errors): ?string
{
    if (!$errors) {
        return null;
    }

    return strpos($errors[0], BENCH_CUT_OFF) === 0 ? 'cut off' : 'error';
}

/** The results as markdown. */
function bench_report(array $results): string
{
    $md = ['## Report reads: MySQL and Redshift', ''];

    if (isset($results['round_trip'])) {
        $md[] = sprintf('Redshift is read through the Data API; a `SELECT 1` takes %s there, and that is in every Redshift time below.',
            bench_seconds($results['round_trip']));
        $md[] = '';
    }

    foreach ($results['sizes'] as $entry) {
        $stores = array_keys($entry['stores']);
        $md[]   = sprintf('### %s rows', number_format($entry['rows']));
        $md[]   = '';
        $md[]   = 'Rows added in: ' . implode(', ', array_map(fn ($n) => "$n " . bench_seconds($entry['stores'][$n]['load_seconds']), $stores));
        $md[]   = '';

        $head = ['Query'];

        foreach ($stores as $name) {
            $head[] = "$name first";
            $head[] = "$name median";
        }

        if (count($stores) === 2) {
            $head[] = 'Same answer';
        }

        $md[] = '| ' . implode(' | ', $head) . ' |';
        $md[] = '|' . str_repeat(' --- |', count($head));

        $differences = [];

        foreach ($entry['stores'][$stores[0]]['queries'] as $i => $first) {
            $cells = [$first['label']];

            foreach ($stores as $name) {
                $line    = $entry['stores'][$name]['queries'][$i];
                $said    = bench_failure($line['errors']);
                $cells[] = $said ?? bench_seconds($line['first']);
                $cells[] = $said ?? bench_seconds($line['median']);
            }

            if (count($stores) === 2) {
                $mysqlLine    = $entry['stores']['mysql']['queries'][$i];
                $redshiftLine = $entry['stores']['redshift']['queries'][$i];
                $difference   = $mysqlLine['errors'] || $redshiftLine['errors'] ? null
                    : BenchAnswers::difference($mysqlLine['answer'], $redshiftLine['answer']);
                $cells[]      = $mysqlLine['errors'] || $redshiftLine['errors'] ? '-' : ($difference === null ? 'yes' : '**no**');

                if ($difference !== null) {
                    $differences[] = sprintf('- %s: `%s`', $first['label'], $difference);
                }
            }

            $md[] = '| ' . implode(' | ', $cells) . ' |';
        }

        $md[] = '';

        if ($differences) {
            $md[] = 'Where the answers first differ:';
            $md[] = '';
            array_push($md, ...$differences);
            $md[] = '';
        }
    }

    $md[] = sprintf('*cut off*: a statement of the report ran past OWA\'s %d-second report limit, and the report came back without its rows or totals. *error*: a statement failed. Neither is compared.',
        \OWA\Module\Base\Classes\ResultSetManager::QUERY_SECONDS);
    $md[] = '';

    foreach ($results['notes'] ?? [] as $note) {
        $md[] = $note;
        $md[] = '';
    }

    return implode("\n", $md) . "\n";
}

// ---- set up -------------------------------------------------------------------

$sizes   = array_map('intval', array_filter(explode(',', (string) (getenv('OWA_BENCH_SIZES') ?: '1000000,10000000'))));
$repeats = max(2, (int) (getenv('OWA_BENCH_REPEATS') ?: 5));
$phase   = (string) (getenv('OWA_BENCH_PHASE') ?: 'mysql');
$out     = (string) (getenv('OWA_BENCH_OUT') ?: 'bench-results.json');

foreach ($sizes as $size) {
    if ($size % BENCH_BLOCK !== 0) {
        bench_fail(sprintf('%d rows is not a multiple of %d.', $size, BENCH_BLOCK));
    }
}

if (!in_array($phase, ['mysql', 'redshift'], true)) {
    bench_fail('OWA_BENCH_PHASE is mysql or redshift.');
}

if (!owa_test_db_available()) {
    bench_fail('the OWA database is not reachable.');
}

$yesterday = date('Ymd', strtotime('-1 day'));
$db        = CoreAPI::dbSingleton();
$table     = Cubes::tableFor(BENCH_PROPERTY);
$site      = CoreAPI::entityFactory('base.site');
$runsAt    = fn (int $size) => $size >= 100000000 ? min($repeats, 3) : $repeats;

// ---- MySQL: each size, then its reads -------------------------------------------------

if ($phase === 'mysql') {
    bench_say('Creating the Property and its MySQL cube.');

    owa_test_remove_property(BENCH_PROPERTY);
    $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'", $site->getTableName(), BenchDataset::SITE));
    $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));

    $property = CoreAPI::entityFactory('base.property');
    $property->setProperties(['id' => BENCH_PROPERTY, 'name' => 'Store comparison', 'domain' => owa_test_property_domain(BENCH_PROPERTY),
        'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);
    $site->setProperties(['id' => BENCH_PROPERTY * 10, 'site_id' => BenchDataset::SITE, 'property_id' => BENCH_PROPERTY,
        'name' => 'Store comparison', 'domain' => 'bench.example']);

    if (!$property->create() || !$site->create() || !Cubes::create(BENCH_PROPERTY)) {
        bench_fail('creating the Property, its Profile or its MySQL cube: ' . $db->lastQueryError());
    }

    $db->extendPartitionsBack($table, date('Ymd', strtotime($yesterday . ' -' . BenchDataset::DAYS . ' days')));
    $db->query(sprintf('SET SESSION max_execution_time = %d', BENCH_MYSQL_TIMEOUT_MS));

    foreach (BenchDataset::lookupStatements($yesterday, BENCH_BLOCK, true) as $sql) {
        if ($db->query($sql) === false) {
            bench_fail('MySQL lookups: ' . $db->lastQueryError());
        }
    }

    $results = ['sizes' => [], 'repeats' => $repeats, 'notes' => []];
    $have    = 0;

    foreach ($sizes as $size) {
        $free = bench_free_bytes();

        if ($free !== null && $have > 0) {
            $row  = $db->get_row(sprintf("SELECT SUM(data_length + index_length) AS bytes FROM information_schema.partitions
                WHERE table_schema = DATABASE() AND table_name = '%s'", $table));
            $need = (float) ($row['bytes'] ?? 0) / $have * ($size - $have) * 1.3;

            if ($need > $free) {
                $results['notes'][] = sprintf('Stopped before %s rows: MySQL would need about %.0f GB more, and the runner had %.0f GB free.',
                    number_format($size), $need / 1e9, $free / 1e9);
                bench_say(end($results['notes']));
                break;
            }
        }

        bench_say(sprintf('MySQL: adding rows %s to %s.', number_format($have), number_format($size)));
        $load = bench_fill($db, $table, $have, $size, true);
        $have = $size;
        bench_say(sprintf('MySQL: %s rows in %s.', number_format($size), bench_seconds($load)));

        $results['sizes'][] = ['rows' => $size, 'stores' => ['mysql' => ['load_seconds' => $load,
            'queries' => bench_queries_on('mysql', $size, $runsAt($size), $yesterday)]]];
        file_put_contents($out, json_encode($results, BenchAnswers::JSON));
    }

    foreach (array_keys(BenchDataset::lookupShapes()) as $lookup) {
        $db->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
    }
}

// ---- Redshift: the sizes MySQL reached ------------------------------------------------

if ($phase === 'redshift') {
    $results = json_decode((string) @file_get_contents($out), true);

    if (!is_array($results) || empty($results['sizes'])) {
        bench_fail("no MySQL results in $out: run OWA_BENCH_PHASE=mysql first.");
    }

    $env = [];

    foreach (['WORKGROUP', 'DATABASE', 'SECRET', 'BUCKET', 'COPY_ROLE', 'REGION'] as $name) {
        $env[$name] = (string) getenv('OWA_TEST_REDSHIFT_' . $name);
    }

    if (in_array('', $env, true)) {
        bench_fail('no Redshift workgroup: .github/workflows/redshift-bench.yml sets OWA_TEST_REDSHIFT_*.');
    }

    CoreAPI::setSetting('base', 'aws_region', $env['REGION']);
    CoreAPI::setSetting('base', 'aws_s3_bucket', $env['BUCKET']);
    CoreAPI::setSetting('redshift', 'workgroup', $env['WORKGROUP']);
    CoreAPI::setSetting('redshift', 'cluster', '');
    CoreAPI::setSetting('redshift', 'database', $env['DATABASE']);
    CoreAPI::setSetting('redshift', 'region', $env['REGION']);
    CoreAPI::setSetting('redshift', 'read_secret_arn', $env['SECRET']);
    CoreAPI::setSetting('redshift', 'load_secret_arn', $env['SECRET']);
    CoreAPI::setSetting('redshift', 'copy_role_arn', $env['COPY_ROLE']);
    CoreAPI::setSetting('redshift', 'cube_active', true);
    CoreAPI::registerFilter('cube_stores', [Redshift::class, 'cubeStores']);
    Redshift::forget();

    $phaseStart = microtime(true);
    $store      = Redshift::reachableStore(BENCH_PROPERTY);

    if ($store === null) {
        bench_fail('the Redshift store is not reachable: ' . Redshift::problem());
    }

    $load = Redshift::connection('load');
    $load->query(sprintf('DROP TABLE IF EXISTS %s', $table));

    if (!$store->create()) {
        bench_fail('creating the Redshift cube: ' . $load->lastQueryError());
    }

    foreach (BenchDataset::lookupStatements($yesterday, BENCH_BLOCK, false) as $sql) {
        if ($load->query($sql) === false) {
            bench_fail('Redshift lookups: ' . $load->lastQueryError());
        }
    }

    // A repeated read is computed again, not answered from the result cache.
    $user = (string) ($load->get_row('SELECT current_user AS u')['u'] ?? '');

    if ($user === '' || $load->query(sprintf('ALTER USER %s SET enable_result_cache_for_session TO off', $user)) === false) {
        bench_fail('turning off the result cache: ' . $load->lastQueryError());
    }

    // The Data API's own cost: a statement that does nothing, submitted and polled.
    $reader = Redshift::connection('read');
    $trips  = [];

    for ($i = 0; $i < 5; $i++) {
        $start = microtime(true);
        $reader->get_row('SELECT 1 AS one');
        $trips[] = microtime(true) - $start;
    }

    $results['round_trip'] = bench_median($trips);
    bench_say(sprintf('Data API round trip for SELECT 1: %s.', bench_seconds($results['round_trip'])));

    $have = 0;

    foreach ($results['sizes'] as $i => $entry) {
        $size = (int) $entry['rows'];

        bench_say(sprintf('Redshift: adding rows %s to %s.', number_format($have), number_format($size)));
        $seconds = bench_fill($load, $table, $have, $size, false);
        $have    = $size;
        bench_say(sprintf('Redshift: %s rows in %s.', number_format($size), bench_seconds($seconds)));

        $results['sizes'][$i]['stores']['redshift'] = ['load_seconds' => $seconds,
            'queries' => bench_queries_on('redshift', $size, $runsAt($size), $yesterday)];
        file_put_contents($out, json_encode($results, BenchAnswers::JSON));
    }

    $results['redshift_seconds'] = microtime(true) - $phaseStart;
    $results['notes'][] = sprintf('The Redshift phase ran %s at %s RPUs: about $%.2f of compute at $0.375 an RPU-hour, at most.',
        bench_seconds($results['redshift_seconds']), getenv('OWA_CI_REDSHIFT_CAPACITY') ?: '4',
        $results['redshift_seconds'] / 3600 * (int) (getenv('OWA_CI_REDSHIFT_CAPACITY') ?: 4) * 0.375);

    foreach (array_keys(BenchDataset::lookupShapes()) as $lookup) {
        $load->query(sprintf('DROP TABLE IF EXISTS %s', $lookup));
    }

    $load->query(sprintf('DROP TABLE IF EXISTS %s', $table));
}

// ---- report, after the last phase ------------------------------------------------------------

if ($phase === 'redshift' || (string) getenv('OWA_BENCH_STORES') === 'mysql') {
    $text = bench_report($results);
    echo $text;

    if (getenv('GITHUB_STEP_SUMMARY')) {
        file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $text, FILE_APPEND);
    }

    foreach ($results['sizes'] as $i => $entry) {
        foreach ($entry['stores'] as $name => $store) {
            foreach ($store['queries'] as $q => $line) {
                unset($results['sizes'][$i]['stores'][$name]['queries'][$q]['answer']);
            }
        }
    }

    file_put_contents($out, json_encode($results, BenchAnswers::JSON));

    $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'", $site->getTableName(), BenchDataset::SITE));
    owa_test_remove_property(BENCH_PROPERTY);
    $db->query(sprintf('DROP TABLE IF EXISTS %s', $table));
}
