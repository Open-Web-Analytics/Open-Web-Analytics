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
    // The account pages: v2-User-Accounts, v2-Application-Passwords,
    // v2-Organizations-Properties-and-Profiles, v2-Notifications.
    case 'seed-account':    out(seedAccount());    break;
    case 'cleanup-account': out(cleanupAccount()); break;
    default:
        fwrite(STDERR, "Unknown command '$cmd'. Use: seed | cleanup | seed-account | cleanup-account\n");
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
 * THE ACCOUNT PAGES (docs-screenshots-user-accounts, -application-passwords,
 * -organizations-properties-and-profiles, -notifications).
 *
 * Application passwords for the admin and reporter fixture users, the
 * reporter's access to the store's Property, and three notifications in the
 * admin's bell. The e2e fixture notifications are dismissed for the admin only
 * while the shots are taken; cleanup-account puts them back.
 */

/*
 * Functions rather than constants: these lines run after the switch above, so
 * a const declared here would not be defined yet when its command runs.
 */

/** The analyst fixture user of seed_reporting_fixtures.php. */
function docsReporterId(): string
{
    return 'owa-e2e-reporter@example.test';
}

/** user_id => list of [name, scope, days ago made, minutes ago last used or null, from]. */
function docsAppPasswords(): array
{
    return [
        DOCS_ADMIN_ID    => [
            ['Nightly export script', 'read', 21, 340,  '203.0.113.40'],
            ['Dashboard sync',        'full', 9,  12,   '203.0.113.7'],
            ['Old laptop',            'read', 64, null, ''],
        ],
        docsReporterId() => [
            ['Weekly report export',  'read', 5,  1500, '198.51.100.20'],
        ],
    ];
}

/** The name the application passwords spec types in the Add dialog, should it ever save one. */
function docsAppPasswordTyped(): string
{
    return 'Spreadsheet import';
}

/** The sources of the notifications seed-account writes. */
function docsNoticeSources(): array
{
    return ['docs_screenshots_release', 'docs_screenshots_update', 'docs_screenshots_app_password'];
}

/** The e2e fixture notifications' source (E2E_NOTIFICATION_SOURCE in seed_reporting_fixtures.php). */
function docsE2eNoticeSource(): string
{
    return 'e2e_fixture';
}

function seedAccount(): array
{
    cleanupAccount();

    $property_id = propertyOfSite();
    $out         = ['app_passwords' => 0, 'notifications' => 0, 'granted' => false];

    $table = \OWA\Module\Base\Classes\AppPasswords::table();

    foreach (docsAppPasswords() as $user_id => $rows) {

        foreach ($rows as [$name, $scope, $days, $used, $from]) {

            $made = \OWA\Module\Base\Classes\AppPasswords::create($user_id, $name, $scope);

            if (!$made) {
                fwrite(STDERR, "[docs_screenshots_helper] app password '$name' was not made.\n");
                exit(1);
            }

            $created = time() - $days * 86400 - 3 * 3600;
            db()->query(sprintf('UPDATE %s SET created_at = ? WHERE lookup_id = ?', $table), [$created, $made['lookup_id']]);

            if ($used !== null) {
                \OWA\Module\Base\Classes\AppPasswords::recordUse($made['lookup_id'], $from, time() - $used * 60);
            }

            $out['app_passwords']++;
        }
    }

    // The reporter may see the store's Property, so its Access screen has a grant ticked.
    $reporter = reporterRowId();

    if ($property_id !== '' && $reporter) {
        \OWA\Module\Base\Classes\PropertyGrants::apply($property_id, [$reporter], [$reporter]);
        $out['granted'] = true;
    }

    $out['notifications'] = seedAccountNotices();

    return $out;
}

function cleanupAccount(): array
{
    $removed = ['app_passwords' => 0, 'notifications' => 0];

    foreach (docsAppPasswords() as $user_id => $rows) {

        $names = array_merge(array_column($rows, 0), [docsAppPasswordTyped()]);

        foreach (\OWA\Module\Base\Classes\AppPasswords::forUser($user_id) as $row) {

            if (in_array((string) $row['name'], $names, true)
                && \OWA\Module\Base\Classes\AppPasswords::revoke((string) $row['lookup_id'], $user_id)) {
                $removed['app_passwords']++;
            }
        }
    }

    $property_id = propertyOfSite();
    $reporter    = reporterRowId();

    if ($property_id !== '' && $reporter) {
        \OWA\Module\Base\Classes\PropertyGrants::apply($property_id, [$reporter], []);
    }

    foreach (noticeRows() as $row) {

        if (in_array((string) $row['source'], docsNoticeSources(), true)
            || (string) $row['source'] === 'app_password' && (string) $row['user_id'] === DOCS_ADMIN_ID) {

            \OWA\Core\CoreAPI::entityFactory('base.notification')->delete($row['id']);
            $removed['notifications']++;
        }

        // Every state row of these, and the admin's of the e2e fixture ones.
        if (in_array((string) $row['source'], docsNoticeSources(), true)
            || (string) $row['source'] === 'app_password' && (string) $row['user_id'] === DOCS_ADMIN_ID) {
            noticeStateDelete((string) $row['id'], '');
        } elseif ((string) $row['source'] === docsE2eNoticeSource()) {
            noticeStateDelete((string) $row['id'], DOCS_ADMIN_ID);
        }
    }

    return $removed;
}

/** The release announcement, an update installed, and an application password notice. */
function seedAccountNotices(): int
{
    $nm  = \OWA\Module\Base\Classes\NotificationManager::class;
    $now = time();
    $n   = 0;

    $n += $nm::record([[
        'source_key'   => '2.1.0',
        'title'        => 'OWA 2.1.0',
        'body'         => 'Scheduled e-mail reports, a heatmap for scroll depth, and faster cube builds on large Properties. Read the release notes before upgrading.',
        'url'          => 'https://example.test/releases/2.1.0',
        'published_at' => $now - 2 * 86400,
    ]], 'docs_screenshots_release', '', $nm::TYPE_RELEASE);

    if ($nm::notify([
        'source'     => 'docs_screenshots_update',
        'source_key' => 'installed:2.0.1',
        'title'      => sprintf(\OWA\Core\CoreAPI::t('OWA %s is installed'), '2.0.1'),
        'body'       => sprintf(\OWA\Core\CoreAPI::t('OWA %s is installed and its schema updates are applied.'), '2.0.1'),
        'severity'   => 'info',
        'email'      => false,
    ])) {
        $n++;
        noticeDate('docs_screenshots_update', $now - 5 * 3600);
    }

    $n += $nm::record([[
        'source_key'   => 'docs-made',
        'title'        => sprintf(\OWA\Core\CoreAPI::t('An application password, %s, was made for your account.'), 'Dashboard sync'),
        'body'         => \OWA\Core\CoreAPI::t('If you did not make it, revoke it under My application passwords.'),
        'url'          => '',
        'published_at' => $now - 9 * 86400,
    ]], 'docs_screenshots_app_password', DOCS_ADMIN_ID);

    foreach (noticeRows() as $row) {

        // Out of the admin's bell while the shots are taken.
        if ((string) $row['source'] === docsE2eNoticeSource()) {
            $nm::dismiss((string) $row['id'], DOCS_ADMIN_ID);
        }

        // The oldest already read.
        if ((string) $row['source'] === 'docs_screenshots_app_password') {
            $nm::markRead((string) $row['id'], DOCS_ADMIN_ID);
        }
    }

    return $n;
}

function noticeRows(): array
{
    db()->selectFrom('owa_notification');
    db()->selectColumn('*');

    return (array) db()->getAllRows();
}

function noticeDate(string $source, int $when): void
{
    db()->query('UPDATE owa_notification SET published_at = ?, created_at = ? WHERE source = ?', [$when, $when, $source]);
}

/** Delete a notification's state rows: every user's, or one user's. */
function noticeStateDelete(string $notification_id, string $user_id): void
{
    if ($notification_id === '') {
        return;
    }

    if ($user_id === '') {
        db()->query('DELETE FROM owa_notification_state WHERE notification_id = ?', [$notification_id]);
    } else {
        db()->query('DELETE FROM owa_notification_state WHERE notification_id = ? AND user_id = ?', [$notification_id, $user_id]);
    }
}

function reporterRowId(): int
{
    $u = \OWA\Core\CoreAPI::entityFactory('base.user');
    $u->load(docsReporterId(), 'user_id');

    return (int) $u->get('id');
}
