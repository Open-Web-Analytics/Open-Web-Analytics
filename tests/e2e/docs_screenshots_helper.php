<?php
/**
 * Data for the wiki's screenshots (docs-screenshots.spec.js): a store's site
 * with a month of traffic, and the custom reports and funnel a team would have
 * built on it.
 *
 * Usage (from the repo root, under the self-hosted e2e runner only):
 *   php tests/e2e/docs_screenshots_helper.php seed      # prints the ids as JSON
 *   php tests/e2e/docs_screenshots_helper.php cleanup   # removes the reports and favorites
 *
 * Its own site and Property, so the screenshots show none of the reporting
 * fixtures. The page views go through logEvent, as the tracker's do, and the
 * Property's cube is built from them at the end.
 *
 * Seeded with a fixed random seed, so every run draws the same traffic. The
 * reports' authors other than the admin fixture user are user ids nobody signs
 * in as.
 *
 * Cleanup removes what a rerun on the same install would duplicate. The site
 * and its events stay until the self-host teardown drops the scratch database.
 */

if (!isset($_SERVER['HTTP_USER_AGENT'])) {
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
}
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '198.51.100.1';

const SCRATCH_DB_SENTINEL = 'owa_e2e_selfhost';

const DOCS_SITE_DOMAIN = 'https://www.example.com';
const DOCS_SITE_ID     = 'OWA-docs-screenshots';
const DOCS_SITE_NAME   = 'Example Outdoor Supply';

// The admin fixture user of seed_reporting_fixtures.php, whom the spec signs in as.
const DOCS_ADMIN_ID = 'owa-e2e-admin@example.test';

const DOCS_PAGES = [
    '/'                                => 'Example Outdoor Supply - Gear for every trail',
    '/tents'                           => 'Tents',
    '/tents/alpine-2'                  => 'Alpine 2 Backpacking Tent',
    '/tents/basecamp-4'                => 'Basecamp 4 Family Tent',
    '/backpacks'                       => 'Backpacks',
    '/backpacks/trail-40'              => 'Trail 40 Backpack',
    '/sleeping-bags'                   => 'Sleeping Bags',
    '/blog'                            => 'Blog',
    '/blog/how-to-choose-a-tent'       => 'How to choose a tent',
    '/blog/weekend-hiking-packing-list' => 'Weekend hiking packing list',
    '/blog/leave-no-trace'             => 'Leave no trace: seven principles',
    '/cart'                            => 'Your cart',
    '/checkout'                        => 'Checkout',
    '/about'                           => 'About us',
    '/contact'                         => 'Contact',
];

/** The pages of one visit, in order, and how often a visit is that one. */
const DOCS_PATHS = [
    [14, ['/', '/tents', '/tents/alpine-2']],
    [6,  ['/', '/tents', '/tents/alpine-2', '/cart']],
    [4,  ['/', '/tents', '/tents/alpine-2', '/cart', '/checkout']],
    [2,  ['/', '/tents', '/cart', '/checkout']],
    [8,  ['/', '/backpacks', '/backpacks/trail-40']],
    [3,  ['/', '/backpacks', '/backpacks/trail-40', '/cart']],
    [7,  ['/blog/how-to-choose-a-tent', '/tents', '/tents/basecamp-4']],
    [9,  ['/blog/weekend-hiking-packing-list']],
    [5,  ['/blog/leave-no-trace', '/blog']],
    [10, ['/']],
    [3,  ['/', '/about', '/contact']],
    [4,  ['/sleeping-bags', '/']],
    [3,  ['/', '/sleeping-bags', '/cart']],
];

/**
 * Where a visit came from, and how often: the referring URL, and campaign tags
 * on the landing page. An empty referrer with no tags is direct.
 */
const DOCS_SOURCES = [
    [40, 'https://www.google.com/', ''],
    [8,  'https://www.bing.com/', ''],
    [6,  'https://duckduckgo.com/', ''],
    [22, '', ''],
    [7,  'https://www.facebook.com/', ''],
    [5,  'https://www.reddit.com/r/hiking/', ''],
    [4,  'https://www.trailguides.example.org/gear', ''],
    [10, '', 'source=newsletter&medium=email&campaign=spring-sale'],
];

const DOCS_USER_AGENTS = [
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
    'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36',
];

$owa_root = dirname(__DIR__, 2) . '/';
require_once($owa_root . 'owa.php');
new owa(['tracking_mode' => true, 'request_type' => 'tracking']);

$connected_db = (string) \OWA\Core\CoreAPI::getSetting('base', 'db_name');
$allowed_db   = getenv('OWA_E2E_DB_NAME') ?: SCRATCH_DB_SENTINEL;

if ($connected_db !== $allowed_db) {
    fwrite(STDERR, "[docs_screenshots_helper] REFUSING: connected DB '$connected_db' is not "
        . "the scratch sentinel '$allowed_db'.\n");
    exit(3);
}

$cmd = $argv[1] ?? '';

switch ($cmd) {
    case 'seed':    out(seed());    break;
    case 'cleanup': out(cleanup()); break;
    // The Reports group's pages: Goals, Heatmaps and Recordings.
    case 'goals':      out(seedGoals());                           break;
    case 'clicks':     out(seedClicks(argJson($argv[2] ?? '')));     break;
    case 'recordings': out(seedRecordings(argJson($argv[2] ?? ''))); break;
    default:
        fwrite(STDERR, "Unknown command '$cmd'. Use: seed | cleanup | goals | clicks <json> | recordings <json>\n");
        exit(2);
}

function out(array $r): void
{
    echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}

function db()
{
    return \OWA\Core\CoreAPI::dbSingleton();
}

function seed(): array
{
    cleanup();

    $sm = \OWA\Core\CoreAPI::supportClassFactory('base', 'siteManager');
    $sm->createNewSite(DOCS_SITE_DOMAIN, DOCS_SITE_NAME, '', '', DOCS_SITE_ID);

    $property_id = propertyOfSite();

    if ($property_id === '') {
        fwrite(STDERR, "[docs_screenshots_helper] the site has no Property.\n");
        exit(1);
    }

    $events = rawCount() ? 0 : seedTraffic();
    $cube   = buildCube($property_id);

    if (!empty($cube['status'])) {
        fwrite(STDERR, "[docs_screenshots_helper] cube not built: {$cube['status']}\n");
        exit(1);
    }

    $reports = seedReports($property_id);
    markCubeBuildRan();

    return [
        'site_id'     => DOCS_SITE_ID,
        'property_id' => $property_id,
        'events'      => $events,
        'cube'        => $cube,
        'reports'     => $reports,
    ];
}

/** Remove the reports, funnel and favorites seed() writes, and the admin's own versions on this Property. */
function cleanup(): array
{
    $property_id = propertyOfSite();
    $removed     = 0;

    if ($property_id === '') {
        return ['removed' => 0];
    }

    db()->selectFrom('owa_custom_report');
    db()->selectColumn('id');
    db()->where('property_id', $property_id);

    foreach ((array) db()->getAllRows() as $row) {
        \OWA\Module\Base\Classes\CustomReports::delete((string) $row['id']);
        $removed++;
    }

    cleanupReportsGroup($property_id);

    return ['removed' => $removed];
}

/**
 * The site's Property, read each time: Cubes::propertyIdForSite() keeps its
 * first answer for the process, which before createNewSite() is none.
 */
function propertyOfSite(): string
{
    $site = \OWA\Core\CoreAPI::entityFactory('base.site');
    $site->load(DOCS_SITE_ID, 'site_id');

    return (string) $site->get('property_id');
}

function rawCount(): int
{
    $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
    $row = db()->get_row(sprintf("SELECT COUNT(*) AS c FROM %s WHERE site_id = '%s'",
        $raw, db()->prepare(DOCS_SITE_ID)));

    return (int) ($row['c'] ?? 0);
}

/** An entry of a [weight, ...] list, drawn by weight. */
function weighted(array $list): array
{
    $total = array_sum(array_column($list, 0));
    $pick  = mt_rand(1, $total);

    foreach ($list as $entry) {
        $pick -= $entry[0];

        if ($pick <= 0) {
            return $entry;
        }
    }

    return end($list);
}

function guid(): string
{
    return ((string) time())
        . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)
        . str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
}

/**
 * Four weeks of visits, from 28 days ago to yesterday: more on weekdays, a
 * slow rise, and the newsletter campaign in the last two weeks only.
 *
 * Planned first and logged in time order, so each visitor's prior-session
 * count and first visit are a running tally.
 *
 * @return int page views logged
 */
function seedTraffic(): int
{
    mt_srand(20261101);

    $visits = [];

    for ($day_ago = 28; $day_ago >= 1; $day_ago--) {

        $midnight = strtotime('today UTC') - $day_ago * 86400;
        $weekday  = (int) gmdate('N', $midnight) <= 5;
        $count    = 4 + ($weekday ? 3 : 0) + intdiv(28 - $day_ago, 7) + mt_rand(0, 3);

        for ($i = 0; $i < $count; $i++) {

            $source = weighted(DOCS_SOURCES);

            // The campaign started two weeks ago; before that the visit is direct.
            if ($source[2] !== '' && $day_ago > 14) {
                $source = [0, '', ''];
            }

            $visits[] = [
                'at'     => $midnight + mt_rand(7 * 3600, 21 * 3600),
                'pages'  => weighted(DOCS_PATHS)[1],
                'source' => $source,
            ];
        }
    }

    usort($visits, static fn($a, $b) => $a['at'] <=> $b['at']);

    $rc      = \OWA\Core\CoreAPI::requestContainerSingleton();
    $ns      = \OWA\Core\CoreAPI::NS;
    $people  = [];
    $logged  = 0;

    foreach ($visits as $visit) {

        // A quarter of visits are by someone who has been before.
        if ($people && mt_rand(1, 4) === 1) {
            $who = mt_rand(0, count($people) - 1);
        } else {
            $people[] = [
                'id'       => guid(),
                'ua'       => DOCS_USER_AGENTS[mt_rand(0, count(DOCS_USER_AGENTS) - 1)],
                'ip'       => '198.51.100.' . (1 + count($people) % 250),
                'first'    => $visit['at'],
                'sessions' => 0,
            ];
            $who = count($people) - 1;
        }

        $person     = $people[$who];
        $session_id = guid();
        $at         = $visit['at'];
        $engaged    = 0;

        foreach (array_values($visit['pages']) as $i => $path) {

            $url = DOCS_SITE_DOMAIN . $path;

            if ($i === 0 && $visit['source'][2] !== '') {
                $url .= '?' . implode('&', array_map(static fn($pair) => $ns . $pair,
                    explode('&', $visit['source'][2])));
            }

            $referer = $i === 0
                ? $visit['source'][1]
                : DOCS_SITE_DOMAIN . $visit['pages'][$i - 1];

            $rc->setTimestamp($at);

            $props = [
                'site_id'                => DOCS_SITE_ID,
                'session_id'             => $session_id,
                'visitor_id'             => $person['id'],
                'is_new_session_start'   => $i === 0,
                'is_new_visitor_created' => $i === 0 && $person['sessions'] === 0,
                'num_prior_sessions'     => $person['sessions'],
                'sts'                    => $visit['at'],
                'fsts'                   => $person['first'],
                'page_url'               => $url,
                'page_location'          => $url,
                'page_title'             => DOCS_PAGES[$path],
                'HTTP_USER_AGENT'        => $person['ua'],
                'ip_address'             => $person['ip'],
                'guid'                   => guid(),
            ];

            // Time engaged on the previous page arrives with the next event.
            if ($engaged > 0) {
                $props['engagement_msec'] = $engaged;
            }

            if ($referer !== '') {
                $props['HTTP_REFERER'] = $referer;
            }

            $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
            $event->setEventType('base.page_request');
            $event->setProperties($props);

            if (\OWA\Core\CoreAPI::logEvent('base.page_request', $event) !== false) {
                $logged++;
            }

            $gap      = mt_rand(30, 150);
            $at      += $gap;
            $engaged  = $gap * mt_rand(500, 950);
        }

        $people[$who]['sessions']++;
    }

    $rc->setTimestamp(time());

    return $logged;
}

/** Build the Property's cube from its raw rows, back to the first seeded day. */
function buildCube(string $property_id): array
{
    $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
    $span = db()->get_row(sprintf(
        "SELECT MIN(yyyymmdd) AS lo, MAX(yyyymmdd) AS hi FROM %s WHERE site_id = '%s'",
        $raw, db()->prepare(DOCS_SITE_ID)));

    if (empty($span['lo'])) {
        return ['status' => 'no raw rows to build from'];
    }

    $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor($property_id);

    if (!db()->tableExists($table) && !\OWA\Module\Base\Classes\Cube\Cubes::create($property_id)) {
        return ['status' => 'could not create the cube'];
    }

    // As seed_reporting_fixtures.php seedCube(): early in a month the first days have no partition yet.
    db()->extendPartitionsBack($table, (string) $span['lo'],
        (int) \OWA\Core\CoreAPI::getSetting('base', 'partition_detail_months') ?: \OWA\Core\Db::PARTITION_DETAIL_MONTHS,
        (int) \OWA\Core\CoreAPI::getSetting('base', 'partition_max_partitions') ?: \OWA\Core\Db::PARTITION_COUNT_LIMIT);

    $builder = new \OWA\Module\Base\Classes\Cube\Builder($property_id);
    $rows    = 0;

    foreach ($builder->partitions((int) $span['lo'], (int) $span['hi']) as $partition) {

        $result = $builder->rebuild($partition);

        if (empty($result['ok'])) {
            return ['status' => 'partition ' . $partition['name'] . ' failed to build'];
        }

        $rows += (int) $result['rows'];
    }

    return ['property' => $property_id, 'rows_built' => $rows];
}

/**
 * The team's reports, through CustomReports::save() so each is validated as
 * the editor's would be, then dated over the last fortnight.
 *
 * @return array<string, string> key => report id
 */
function seedReports(string $property_id): array
{
    $reports = [
        'overview' => [
            'name' => 'Weekly traffic overview', 'author' => DOCS_ADMIN_ID, 'shared' => 1, 'favorite' => true, 'days' => 2,
            'widgets' => [
                ['type' => 'metric-boxes', 'title' => 'This period',
                 'query' => ['metrics' => 'sessions,totalUsers,pageViews,engagementRate']],
                ['type' => 'trend', 'title' => 'Sessions over time', 'chartMetric' => 'sessions',
                 'query' => ['metrics' => 'sessions,totalUsers', 'dimensions' => 'date', 'sort' => 'date']],
                ['type' => 'pie', 'title' => 'Channels', 'colspan' => 6, 'chartMetric' => 'sessions',
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'attributedChannel', 'sort' => 'sessions-']],
                ['type' => 'grid-card', 'title' => 'Top landing pages', 'colspan' => 6,
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'landingPage', 'sort' => 'sessions-']],
            ],
        ],
        'blog' => [
            'name' => 'Blog performance', 'author' => 'content@example.com', 'shared' => 1, 'favorite' => false, 'days' => 6,
            'widgets' => [
                ['type' => 'trend-card', 'title' => 'Blog page views', 'colspan' => 6, 'chartMetric' => 'pageViews',
                 'constraints' => 'pagePath=@/blog/',
                 'query' => ['metrics' => 'pageViews', 'dimensions' => 'date', 'sort' => 'date']],
                ['type' => 'grid-card', 'title' => 'Posts', 'colspan' => 6,
                 'constraints' => 'pagePath=@/blog/',
                 'query' => ['metrics' => 'pageViews', 'dimensions' => 'pageTitle', 'sort' => 'pageViews-']],
            ],
        ],
        'campaign' => [
            'name' => 'Spring sale newsletter', 'author' => DOCS_ADMIN_ID, 'shared' => 0, 'favorite' => false, 'days' => 1,
            'widgets' => [
                ['type' => 'metric-boxes', 'title' => 'Newsletter visits', 'constraints' => 'sessionMedium==email',
                 'query' => ['metrics' => 'sessions,pageViews,pageViewsPerSession']],
                ['type' => 'grid', 'title' => 'Where newsletter readers landed', 'constraints' => 'sessionMedium==email',
                 'query' => ['metrics' => 'sessions,pageViews', 'dimensions' => 'landingPage', 'sort' => 'sessions-']],
            ],
        ],
        'sources' => [
            'name' => 'Traffic sources', 'author' => 'marketing@example.com', 'shared' => 1, 'favorite' => true, 'days' => 9,
            'widgets' => [
                ['type' => 'pie', 'title' => 'Sessions by source', 'colspan' => 6, 'chartMetric' => 'sessions',
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'sessionSource', 'sort' => 'sessions-']],
                ['type' => 'grid-card', 'title' => 'Mediums', 'colspan' => 6,
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'sessionMedium', 'sort' => 'sessions-']],
            ],
        ],
        'browsers' => [
            'name' => 'Browsers and devices', 'author' => 'analyst@example.com', 'shared' => 0, 'favorite' => false, 'days' => 12,
            'widgets' => [
                ['type' => 'grid-card', 'title' => 'Browsers', 'colspan' => 6,
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'browserType', 'sort' => 'sessions-']],
                ['type' => 'grid-card', 'title' => 'Devices', 'colspan' => 6,
                 'query' => ['metrics' => 'sessions', 'dimensions' => 'deviceType', 'sort' => 'sessions-']],
            ],
        ],
    ];

    $ids = [];

    foreach ($reports as $key => $r) {

        $widgets = [];

        foreach ($r['widgets'] as $n => $w) {
            $widgets[] = array_merge(['id' => $key . $n, 'container' => $key . '-' . $n], $w);
        }

        $result = \OWA\Module\Base\Classes\CustomReports::save([
            'name'       => $r['name'],
            'is_shared'  => $r['shared'],
            'definition' => ['title' => $r['name'], 'widgets' => $widgets],
        ], $r['author'], $property_id);

        if (empty($result['ok'])) {
            fwrite(STDERR, "[docs_screenshots_helper] '{$r['name']}' was refused: {$result['error']}\n");
            exit(1);
        }

        $ids[$key] = (string) $result['id'];

        dateReport($ids[$key], $r['days']);

        if ($r['favorite']) {
            \OWA\Module\Base\Classes\CustomReportFavorites::toggle($ids[$key], DOCS_ADMIN_ID);
        }
    }

    $ids['funnel'] = seedFunnel($property_id);
    dateReport($ids['funnel'], 3);
    \OWA\Module\Base\Classes\CustomReportFavorites::toggle($ids['funnel'], DOCS_ADMIN_ID);

    return $ids;
}

/** A checkout funnel, written as seed_reporting_fixtures.php seedFunnelVisualization() writes one. */
function seedFunnel(string $property_id): string
{
    $steps = [];

    foreach ([['Home', '/'], ['Tents', '/tents'], ['Cart', '/cart'], ['Checkout', '/checkout']] as $i => [$name, $path]) {
        $steps[] = [
            'name'        => $name,
            'kind'        => 'event',
            'event'       => 'page_view',
            'match'       => 'all',
            'conditions'  => [['property' => 'page_path', 'operator' => 'exact', 'value' => $path]],
            'step_number' => $i + 1,
        ];
    }

    $report = \OWA\Core\CoreAPI::entityFactory('base.custom_report');
    $id     = $report->generateId('visualization:docs:' . DOCS_SITE_ID);

    $report->set('id', $id);
    $report->set('name', 'Checkout funnel');
    $report->set('report_type', \OWA\Module\Base\Entity\CustomReport::TYPE_VISUALIZATION);
    $report->set('visualization_type', 'funnel');
    $report->set('definition', json_encode(['steps' => $steps]));
    $report->set('is_shared', 1);
    $report->set('user_id', DOCS_ADMIN_ID);
    $report->set('property_id', $property_id);
    $report->set('creation_timestamp', time());
    $report->set('last_updated_timestamp', time());
    $report->create();

    return $id;
}

/**
 * Record a successful run of the cube build job, as the scheduler would.
 *
 * The scratch install has no cron, so every page would carry the "Job
 * Scheduler is not running" banner and every report's "Data as of" would say
 * the scheduled build is not running (SchedulerHealth, Cube\Status). The
 * scheduler itself is not run: its jobs include the automatic update check.
 */
function markCubeBuildRan(): void
{
    $now = time();
    $job = \OWA\Core\CoreAPI::entityFactory('base.scheduled_job');
    $job->getByColumn('job_name', \OWA\Module\Base\Classes\Cube\Status::JOB);

    $exists = (bool) $job->get('id');

    if (!$exists) {
        $job->set('id', $job->generateId(\OWA\Module\Base\Classes\Cube\Status::JOB));
        $job->set('job_name', \OWA\Module\Base\Classes\Cube\Status::JOB);
    }

    $job->set('last_run_slot', intdiv($now, 60));
    $job->set('last_run_at', $now);
    $job->set('last_finished_at', $now);
    $job->set('last_duration', 1);
    $job->set('last_status', 'ok');
    $job->set('last_message', '');
    $job->set('last_params', '');
    $job->set('last_success_at', $now);

    $exists ? $job->update() : $job->create();
}

/** Created and last updated this many days ago, in the afternoon. */
function dateReport(string $id, int $days): void
{
    $when = strtotime('today UTC') - $days * 86400 + 15 * 3600 + 20 * 60;

    db()->query('UPDATE owa_custom_report SET creation_timestamp = ?, last_updated_timestamp = ? WHERE id = ?',
        [$when - 86400, $when, $id]);
}

/*
 * ---------------------------------------------------------------------------
 * The Reports group: goal event definitions, clicks and recordings, for the
 * wiki's Goals and Heatmaps and Recordings pages
 * (docs-screenshots-goals.spec.js, docs-screenshots-heatmaps-and-recordings.spec.js).
 *
 * Each adds events to sessions seedTraffic() already logged, so the Property's
 * session and visitor counts stay as the other pages' screenshots show them.
 * Each is idempotent: run again, it finds its events and logs none.
 * ---------------------------------------------------------------------------
 */

/**
 * The definitions: name, event, all/any, how often, value in cents, active,
 * conditions [property, operator, value]. A function, not a const: the switch
 * above runs before a const down here is defined.
 */
function docsGoals(): array
{
    return [
        ['Order_Completed', 'page_view', 'all', 'once_per_session', 0, 1,
            [['page_path', 'exact', docsThanksPath()]]],
        ['Newsletter_Signup', 'page_view', 'all', 'once_per_event', 100, 1,
            [['page_path', 'exact', '/newsletter/thanks']]],
        ['Size_Guide_Opened', 'size_guide_opened', 'all', 'once_per_event', 0, 0, []],
    ];
}

/** The page a goal completes on, after /checkout. */
function docsThanksPath(): string
{
    return '/checkout/thank-you';
}

/** A command's JSON argument, or exit. */
function argJson(string $arg): array
{
    $data = json_decode($arg, true);

    if (!is_array($data)) {
        fwrite(STDERR, "[docs_screenshots_helper] expected a JSON argument.\n");
        exit(2);
    }

    return $data;
}

/**
 * The goal event definitions, then the events they count: an order
 * confirmation page after most checkouts, and the newsletter's thank-you page
 * in a third of the sessions that read the blog. The cube is built again at the end.
 */
function seedGoals(): array
{
    $property_id = propertyOfSite();

    if ($property_id === '') {
        fwrite(STDERR, "[docs_screenshots_helper] run seed first.\n");
        exit(1);
    }

    $ids = [];

    foreach (docsGoals() as $i => [$name, $event, $match, $count, $value, $active, $conditions]) {

        $definition = \OWA\Core\CoreAPI::entityFactory('base.goal_event_definition');
        $id         = (string) $definition->generateId('goal_event:docs:' . $name);

        $definition->load($id);
        $definition->set('property_id', $property_id);
        $definition->set('name', $name);
        $definition->set('trigger_event_type', $event);
        $definition->set('condition_match', $match);
        $definition->set('count_mode', $count);
        $definition->set('value', $value);
        $definition->set('is_active', $active);

        if ($definition->wasPersisted()) {
            $definition->update();
        } else {
            $definition->set('id', $id);
            $definition->set('creation_date', time() - (30 - $i) * 86400);
            $definition->create();
        }

        db()->deleteFrom(\OWA\Core\CoreAPI::entityFactory('base.goal_event_definition_condition')->getTableName());
        db()->where('goal_event_definition_id', $id);
        db()->executeQuery();

        foreach ($conditions as $n => [$property, $operator, $match_value]) {
            $condition = \OWA\Core\CoreAPI::entityFactory('base.goal_event_definition_condition');
            $condition->set('id', $condition->generateId('goal_event_condition:' . $id . ':' . ($n + 1)));
            $condition->set('goal_event_definition_id', $id);
            $condition->set('sort_order', $n + 1);
            $condition->set('condition_property', $property);
            $condition->set('condition_operator', $operator);
            $condition->set('condition_value', $match_value);
            $condition->set('creation_date', time());
            $condition->create();
        }

        $ids[$name] = $id;
    }

    \OWA\Module\Base\Classes\GoalMarking::forget();

    mt_srand(20261102);

    $logged = 0;

    if (!sessionsThatViewed(docsThanksPath())) {

        foreach (sessionsThatViewed('/checkout') as $s) {
            if (mt_rand(1, 10) <= 7) {
                $logged += logInSession($s, 'base.page_request', docsThanksPath(), 'Thank you for your order', 40, [
                    'HTTP_REFERER' => DOCS_SITE_DOMAIN . '/checkout',
                ]);
            }
        }

        foreach (sessionsThatViewed('/blog/', true) as $s) {
            if (mt_rand(1, 3) === 1) {
                $logged += logInSession($s, 'base.page_request', '/newsletter/thanks', 'You are subscribed', 25, [
                    'HTTP_REFERER' => DOCS_SITE_DOMAIN . $s['page_path'],
                ]);
            }
        }
    }

    $cube = buildCube($property_id);

    $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
    $kept = db()->get_results(sprintf(
        "SELECT event_type, is_goal_event, COUNT(*) AS n FROM %s WHERE site_id = '%s'"
        . " AND is_goal_event = 1 GROUP BY event_type, is_goal_event",
        $raw, db()->prepare(DOCS_SITE_ID)));

    return ['goals' => $ids, 'events' => $logged, 'stored' => $kept, 'cube' => $cube];
}

/**
 * Clicks on /tents, as the heatmap draws them: each page view of it gets one or
 * two, on the elements the spec measured on its stand-in page, at a window
 * width of 1280.
 *
 * @param array $points [{x, y, w, h, weight, id, tag}] page boxes of the elements clicked
 */
function seedClicks(array $points): array
{
    $property_id = propertyOfSite();
    $logged      = 0;

    if (!$points) {
        fwrite(STDERR, "[docs_screenshots_helper] no points to click.\n");
        exit(2);
    }

    mt_srand(20261103);

    if (rawEventCount('click') === 0) {

        $weighted = array_map(static fn($p) => [max(1, (int) $p['weight']), $p], $points);

        foreach (sessionsThatViewed('/tents') as $s) {

            for ($k = mt_rand(1, 2); $k > 0; $k--) {

                $p = weighted($weighted)[1];

                $logged += logInSession($s, 'dom.click', '/tents', DOCS_PAGES['/tents'], 5 + $k * 7, [
                    // Near the middle of the element, on a few points, so the busiest elements are the hottest.
                    'click_x'         => (int) round($p['x'] + $p['w'] / 2) + mt_rand(-2, 2) * 4,
                    'click_y'         => (int) round($p['y'] + $p['h'] / 2) + mt_rand(-1, 1) * 3,
                    'page_width'      => 1280,
                    'page_height'     => 800,
                    'dom_element_id'  => (string) ($p['id'] ?? ''),
                    'dom_element_tag' => (string) ($p['tag'] ?? 'a'),
                    'target_url'      => DOCS_SITE_DOMAIN . (string) ($p['href'] ?? '/tents'),
                ]);
            }
        }
    }

    return ['clicks' => $logged, 'cube' => buildCube($property_id)];
}

/**
 * Recordings of the latest page views of two pages, each a short script of
 * pointer moves, a scroll and clicks on the elements the spec measured.
 *
 * @param array $pages {path: {element: {x, y, w, h, tag, id}}} page boxes
 */
function seedRecordings(array $pages): array
{
    require_once dirname(__DIR__) . '/DomstreamFixtures.php';

    DomstreamFixtures::ensure();
    DomstreamFixtures::deleteSite(DOCS_SITE_ID);

    mt_srand(20261104);

    $made = [];

    foreach ([['/tents/alpine-2', 5], ['/tents', 3]] as [$path, $count]) {

        $boxes    = (array) ($pages[$path] ?? []);
        $sessions = array_slice(array_reverse(sessionsThatViewed($path)), 0, $count);

        foreach ($sessions as $n => $s) {

            $samples = recordingScript($path, $boxes, $n);
            $length  = array_sum(array_column($samples, 0));
            $id      = (string) (1000000000 + crc32('docs-recording:' . $path . ':' . $n) % 1000000000);

            DomstreamFixtures::chunk(DOCS_SITE_ID, [
                'recording_id'  => $id,
                'visitor_id'    => (string) $s['visitor_id'],
                'session_id'    => (string) $s['session_id'],
                'page_location' => DOCS_SITE_DOMAIN . $path,
                'page_path'     => $path,
                'ts'            => (int) $s['ts'] + 1000000,
                'duration_ms'   => $length,
                'viewport_w'    => 1280,
                'viewport_h'    => 800,
            ], $samples);

            $made[] = ['recording_id' => $id, 'page_path' => $path, 'samples' => count($samples), 'ms' => $length];
        }
    }

    return ['recordings' => $made];
}

/**
 * One recording's samples: [ms since the one before, type, ...], as the
 * recorder sends them. Pointer moves are relative; clicks are page positions.
 */
function recordingScript(string $path, array $boxes, int $variant): array
{
    $samples = [];
    $x = 0;
    $y = 0;

    $moveTo = static function (array $box, int $ms) use (&$samples, &$x, &$y): void {
        $tx = (int) round($box['x'] + $box['w'] / 2);
        $ty = (int) round($box['y'] + $box['h'] / 2);

        // Three steps, as a pointer travels.
        for ($i = 1; $i <= 3; $i++) {
            $nx = (int) round($x + ($tx - $x) * $i / 3);
            $ny = (int) round($y + ($ty - $y) * $i / 3);
            $samples[] = [$i === 1 ? $ms : 120, 'm', $nx - $x, $ny - $y];
            $x = $nx;
            $y = $ny;
        }
    };

    $click = static function (array $box, int $ms) use (&$samples, &$x, &$y): void {
        $samples[] = [$ms, 'c', $x, $y, (string) ($box['tag'] ?? 'a'), (string) ($box['id'] ?? ''), ''];
    };

    $start = ['x' => 620, 'y' => 380, 'w' => 0, 'h' => 0];
    $moveTo($start, mt_rand(2000, 3500));

    $order = $path === '/tents'
        ? [['basecamp', false], ['alpine', true]]
        : ($variant % 2 === 0
            ? [['gallery', false], ['sand', true], ['forest', true], ['cart', true]]
            : [['gallery', false], ['reviews', false], ['cart', true]]);

    if ($variant % 2 === 1) {
        $samples[] = [mt_rand(3000, 6000), 's', 420];
        $samples[] = [mt_rand(4000, 9000), 's', 0];
    }

    foreach ($order as [$name, $clicks]) {

        if (empty($boxes[$name])) {
            continue;
        }

        $moveTo($boxes[$name], mt_rand(3000, 8000));

        if ($clicks) {
            $click($boxes[$name], mt_rand(800, 2000));
        }
    }

    return $samples;
}

/** Events of one type logged for the docs site. */
function rawEventCount(string $event_type): int
{
    $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
    $row = db()->get_row(sprintf("SELECT COUNT(*) AS c FROM %s WHERE site_id = '%s' AND event_type = '%s'",
        $raw, db()->prepare(DOCS_SITE_ID), db()->prepare($event_type)));

    return (int) ($row['c'] ?? 0);
}

/**
 * The sessions with a page view of the path (or, with $prefix, of a path
 * starting with it), oldest first: what logInSession() needs to add an event
 * to each, as of its last page view of that path.
 *
 * @return list<array<string, mixed>>
 */
function sessionsThatViewed(string $path, bool $prefix = false): array
{
    $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();
    $rows = db()->get_results(sprintf(
        "SELECT session_id, visitor_id, MAX(ts) AS ts, MIN(page_path) AS page_path, MIN(prior_sessions) AS prior_sessions,"
        . " MIN(visitor_fsts) AS fsts, MIN(session_start_ts) AS sts, MIN(raw_ua) AS ua, MIN(ip_address) AS ip"
        . " FROM %s WHERE site_id = '%s' AND event_type = 'page_view' AND page_path %s '%s'"
        . " GROUP BY session_id, visitor_id ORDER BY ts",
        $raw, db()->prepare(DOCS_SITE_ID), $prefix ? 'LIKE' : '=',
        db()->prepare($path) . ($prefix ? '%' : '')));

    return array_map(static fn($r) => (array) $r, (array) $rows);
}

/**
 * Log one event into a session seedTraffic() made, $after seconds after the
 * session's page view in $s.
 *
 * @return int 1 if logged
 */
function logInSession(array $s, string $type, string $path, string $title, int $after, array $extra = []): int
{
    $rc  = \OWA\Core\CoreAPI::requestContainerSingleton();
    $url = DOCS_SITE_DOMAIN . $path;

    $rc->setTimestamp(intdiv((int) $s['ts'], 1000000) + $after);

    $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
    $event->setEventType($type);
    $event->setProperties([
        'site_id'                => DOCS_SITE_ID,
        'session_id'             => (string) $s['session_id'],
        'visitor_id'             => (string) $s['visitor_id'],
        'is_new_session_start'   => false,
        'is_new_visitor_created' => false,
        'num_prior_sessions'     => (int) $s['prior_sessions'],
        'sts'                    => $s['sts'],
        'fsts'                   => $s['fsts'],
        'page_url'               => $url,
        'page_location'          => $url,
        'page_title'             => $title,
        'HTTP_USER_AGENT'        => (string) ($s['ua'] ?: DOCS_USER_AGENTS[0]),
        'ip_address'             => (string) $s['ip'],
        'guid'                   => guid(),
    ] + $extra);

    $ok = \OWA\Core\CoreAPI::logEvent($type, $event) !== false;

    $rc->setTimestamp(time());

    return $ok ? 1 : 0;
}

/** Remove the goal event definitions and the recordings; the events stay, as seedTraffic()'s do. */
function cleanupReportsGroup(string $property_id): void
{
    foreach (docsGoals() as [$name]) {

        $id = (string) \OWA\Core\CoreAPI::entityFactory('base.goal_event_definition')
            ->generateId('goal_event:docs:' . $name);

        db()->deleteFrom(\OWA\Core\CoreAPI::entityFactory('base.goal_event_definition_condition')->getTableName());
        db()->where('goal_event_definition_id', $id);
        db()->executeQuery();

        db()->deleteFrom(\OWA\Core\CoreAPI::entityFactory('base.goal_event_definition')->getTableName());
        db()->where('id', $id);
        db()->where('property_id', $property_id);
        db()->executeQuery();
    }

    require_once dirname(__DIR__) . '/DomstreamFixtures.php';
    DomstreamFixtures::deleteSite(DOCS_SITE_ID);
}
