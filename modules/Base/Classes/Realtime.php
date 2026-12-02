<?php

namespace OWA\Module\Base\Classes;

/**
 * What a site's last thirty minutes look like, read from raw.
 *
 * RAW, NOT THE CUBE. Reports read the cube and are as of the last build;
 * this is immediate, and reports only what is on the event or in the visitor
 * store. A classified source, medium or channel is the build's and is not
 * here: first-user acquisition is shown as it was collected -- the tagged
 * source, else the referring host.
 *
 * EVERY QUERY CARRIES A CLOSED WINDOW: site, a yyyymmdd range and a ts range.
 * The day range prunes raw's partitions; site_ts (Update064) makes the ts
 * range a range read, so the cost follows the window rather than the day.
 * The statements run are kept in $statements so a test can assert that on the
 * SQL itself, which a timing test on a small fixture cannot.
 *
 * @phpstan-import-type Row from \OWA\Core\Db
 * @phpstan-type RecentEvent array{ts: int, type: scalar|null, path: scalar|null, title: scalar|null, country: scalar|null, city: scalar|null, visitor: string}
 */
class Realtime {

    /** The window every card covers, and the screen's words name. */
    const WINDOW_MINUTES = 30;

    /** The second active-users count: the end of the window. */
    const RECENT_MINUTES = 5;

    /** How often the screen asks again while its tab is open. */
    const POLL_SECONDS = 15;

    /**
     * Rows per card: the busiest, not all of them.
     * Every card orders ties by its key as well, so equal counts come back in
     * the same order on every server -- MySQL and MariaDB do not agree without.
     */
    const TOP = 10;

    const RECENT_EVENTS = 20;

    const VISITOR_EVENTS = 100;

    /** @var string[] every statement run, in order */
    public $statements = [];

    /** @var string */
    private $property_id;

    /** @var string[] the Property's Profiles, which raw is keyed by */
    private $site_ids;

    /** @var int the window's end, microseconds */
    private $end;

    /** @var int the window's start, microseconds */
    private $start;

    /** @var list<int> the yyyymmdd of the window's start and of its end */
    private $days;

    /**
     * @param string   $property_id
     * @param int|null $now_usec the window's end, microseconds; now by default
     */
    public function __construct( $property_id, $now_usec = null ) {

        $this->property_id = (string) $property_id;
        $this->site_ids    = Cube\Cubes::siteIds( $this->property_id );
        $this->end     = $now_usec !== null ? (int) $now_usec : (int) round( microtime( true ) * 1000000 );
        $this->start   = $this->end - self::WINDOW_MINUTES * 60 * 1000000;

        // yyyymmdd is written in the installation's zone, so the window's
        // days are read in it too. Two days when the window spans midnight.
        $zone       = new \DateTimeZone( JobStatus::timezone() );
        $this->days = [
            (int) ( new \DateTimeImmutable( '@' . intdiv( $this->start, 1000000 ) ) )->setTimezone( $zone )->format( 'Ymd' ),
            (int) ( new \DateTimeImmutable( '@' . intdiv( $this->end, 1000000 ) ) )->setTimezone( $zone )->format( 'Ymd' ),
        ];
    }

    /** @return array<string, mixed> every card, in one answer */
    public function summary() {

        $recent_start = $this->end - self::RECENT_MINUTES * 60 * 1000000;

        return [
            'window'      => [ 'start' => $this->start, 'end' => $this->end,
                               'minutes' => self::WINDOW_MINUTES, 'recentMinutes' => self::RECENT_MINUTES ],
            // Over the window, and over its last recentMinutes.
            'activeUsers' => [
                'window' => $this->users( $this->start ),
                'recent' => $this->users( $recent_start ),
            ],
            'perMinute'   => $this->perMinute(),
            'pages'       => $this->pages(),
            'events'      => $this->events(),
            'goals'       => $this->goals(),
            'sources'     => $this->sources(),
            'countries'   => $this->countries(),
            'located'     => $this->located(),
            'devices'     => $this->devices(),
            'recent'      => $this->recent(),
            'queued'      => \OWA\Module\Base\Classes\TrackerIngest::isQueued(),
        ];
    }

    /**
     * One visitor's events in the window, newest first.
     *
     * @param  string $visitor_id
     * @return array<RecentEvent>
     */
    public function visitor( $visitor_id ) {

        if ( ! ctype_digit( (string) $visitor_id ) ) {

            return [];
        }

        return array_map( [ $this, 'event' ], $this->rows(
            'SELECT id, ts, event_type, page_path, page_title, country, city, visitor_id FROM {raw} r'
          . ' WHERE {window} AND r.visitor_id = ' . (string) $visitor_id
          . ' ORDER BY ts DESC, id DESC LIMIT ' . self::VISITOR_EVENTS ) );
    }

    // ---- cards -------------------------------------------------------------

    /**
     * @param  int $from window start, microseconds
     * @return int
     */
    private function users( $from ) {

        $row = $this->rows( 'SELECT COUNT(DISTINCT visitor_id) AS n FROM {raw} r WHERE {window}', $from );

        return (int) ( $row[0]['n'] ?? 0 );
    }

    /**
     * Distinct visitors per clock minute, oldest first; the last is the
     * current minute so far. Each bar is a minute of the clock, so its count
     * is the same on the next poll.
     *
     * @return array<int, int>
     */
    private function perMinute() {

        $out   = array_fill( 0, self::WINDOW_MINUTES, 0 );
        $first = intdiv( $this->end, 60000000 ) - ( self::WINDOW_MINUTES - 1 );

        foreach ( $this->rows(
                'SELECT FLOOR(ts / 60000000) - ' . $first . ' AS m,'
              . ' COUNT(DISTINCT visitor_id) AS n FROM {raw} r WHERE {window} GROUP BY m',
                $first * 60000000 - 1 ) as $row ) {

            $m = (int) $row['m'];

            if ( $m >= 0 && $m < self::WINDOW_MINUTES ) {

                $out[ $m ] = (int) $row['n'];
            }
        }

        return $out;
    }

    /**
     * @return array<array{path: scalar|null, title: scalar|null, views: int, users: int}>
     */
    private function pages() {

        return array_map( function ( $r ) {

            return [ 'path' => $r['page_path'], 'title' => $r['title'],
                'views' => (int) $r['views'], 'users' => (int) $r['users'] ];

        }, $this->rows(
            "SELECT page_path, MAX(page_title) AS title, SUM(event_type = 'page_view') AS views,"
          . ' COUNT(DISTINCT visitor_id) AS users FROM {raw} r WHERE {window} AND page_path IS NOT NULL'
          . ' GROUP BY page_path ORDER BY views DESC, users DESC, page_path LIMIT ' . self::TOP ) );
    }

    /**
     * @return array<array{name: scalar|null, count: int}>
     */
    private function events() {

        return array_map( function ( $r ) {

            return [ 'name' => $r['event_type'], 'count' => (int) $r['n'] ];

        }, $this->rows(
            'SELECT event_type, COUNT(*) AS n FROM {raw} r WHERE {window}'
          . ' GROUP BY event_type ORDER BY n DESC, event_type LIMIT ' . self::TOP ) );
    }

    /**
     * Goal events, by goal event definition.
     *
     * Each goal event is a row named by its definition (Classes\GoalMarking),
     * so the breakdown is a GROUP BY.
     *
     * @return array{total: int, byGoal: list<array{name: string, count: int}>}
     */
    private function goals() {

        $out = [ 'total' => 0, 'byGoal' => [] ];

        foreach ( $this->rows( 'SELECT r.event_type, COUNT(*) AS n FROM {raw} r WHERE {window} AND r.is_goal_event = 1'
                . ' GROUP BY r.event_type ORDER BY n DESC, r.event_type' ) as $r ) {

            $out['total']   += (int) $r['n'];
            $out['byGoal'][] = [ 'name' => (string) $r['event_type'], 'count' => (int) $r['n'] ];
        }

        return $out;
    }

    /**
     * First-user acquisition of the window's visitors, as collected.
     *
     * The tagged source, else the referring host, else (direct): the build's
     * reading (Cube\SourceStep), unclassified. NULL where no acquisition was
     * captured -- acq_ts, not the row, which a user property can create for a
     * visitor whose acquisition is unknown (Cube\Columns) -- and the screen
     * labels it (unknown), as a report does.
     *
     * @return array<array{source: scalar|null, medium: scalar|null, campaign: scalar|null, users: int}>
     */
    private function sources() {

        $store = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' )->getTableName();

        return array_map( function ( $r ) {

            return [ 'source' => $r['source'], 'medium' => $r['medium'],
                'campaign' => $r['campaign'], 'users' => (int) $r['users'] ];

        }, $this->rows(
            "SELECT CASE WHEN a.acq_ts IS NULL THEN NULL"
          . ' ELSE ' . \OWA\Module\Base\Classes\Cube\SourceStep::resolve( 'a.acq_source', 'a.acq_referer_host' )
          . ' END AS source,'
          . ' a.acq_medium AS medium, a.acq_campaign AS campaign, COUNT(*) AS users'
          . ' FROM (SELECT DISTINCT visitor_id FROM {raw} r WHERE {window}) v'
          . ' LEFT JOIN ' . $store . ' a ON a.visitor_id = v.visitor_id'
          . ' GROUP BY source, medium, campaign ORDER BY users DESC, source, medium, campaign LIMIT ' . self::TOP ) );
    }

    /**
     * Every country with a visitor, for the map; the table shows the first few.
     *
     * @return array<array{code: scalar|null, name: scalar|null, users: int}>
     */
    private function countries() {

        return array_map( function ( $r ) {

            return [ 'code' => $r['country_code'], 'name' => $r['country'], 'users' => (int) $r['users'] ];

        }, $this->rows(
            'SELECT country_code, MAX(country) AS country, COUNT(DISTINCT visitor_id) AS users'
          . ' FROM {raw} r WHERE {window} AND country_code IS NOT NULL'
          . ' GROUP BY country_code ORDER BY users DESC, country_code' ) );
    }

    /**
     * Visitors whose location is known, so the map can say how many it cannot show.
     *
     * @return int
     */
    private function located() {

        $row = $this->rows(
            'SELECT COUNT(DISTINCT visitor_id) AS n FROM {raw} r WHERE {window} AND country_code IS NOT NULL' );

        return (int) ( $row[0]['n'] ?? 0 );
    }

    /**
     * @return array<array{type: scalar|null, users: int}>
     */
    private function devices() {

        return array_map( function ( $r ) {

            return [ 'type' => $r['device_type'], 'users' => (int) $r['users'] ];

        }, $this->rows(
            'SELECT device_type, COUNT(DISTINCT visitor_id) AS users FROM {raw} r WHERE {window}'
          . ' GROUP BY device_type ORDER BY users DESC, device_type LIMIT ' . self::TOP ) );
    }

    /**
     * @return array<RecentEvent>
     */
    private function recent() {

        return array_map( [ $this, 'event' ], $this->rows(
            'SELECT id, ts, event_type, page_path, page_title, country, city, visitor_id FROM {raw} r WHERE {window}'
          . ' ORDER BY ts DESC, id DESC LIMIT ' . self::RECENT_EVENTS ) );
    }

    // ---- plumbing ----------------------------------------------------------

    /**
     * @param  Row $r
     * @return RecentEvent
     */
    private function event( array $r ) {

        return [
            'ts'      => (int) $r['ts'],
            'type'    => $r['event_type'],
            'path'    => $r['page_path'],
            'title'   => $r['page_title'],
            'country' => $r['country'],
            'city'    => $r['city'],
            // As text: a visitor id is a 64-bit integer, past what JSON's
            // numbers hold exactly in a browser.
            'visitor' => (string) $r['visitor_id'],
        ];
    }

    /**
     * Run one card's statement over the window.
     *
     * {raw} is raw's table and {window} the Profiles, day and time bounds.
     *
     * @param  string   $sql
     * @param  int|null $from   window start, microseconds; the window's own by default
     * @return array<Row>
     */
    private function rows( $sql, $from = null ) {

        /*
         * No Profiles is no rows, not no restriction: an empty IN list is a
         * syntax error, and dropping the clause would read every Property.
         */
        $sites = $this->site_ids
            ? 'r.site_id IN (' . implode( ', ', array_fill( 0, count( $this->site_ids ), '?' ) ) . ')'
            : '1 = 0';

        $window = sprintf( '%s AND r.yyyymmdd BETWEEN %d AND %d AND r.ts > %d AND r.ts <= %d',
            $sites, min( $this->days ), max( $this->days ), $from !== null ? (int) $from : $this->start, $this->end );

        $sql = str_replace( [ '{raw}', '{window}' ],
            [ \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName(), $window ], $sql );

        $this->statements[] = $sql;

        return array_map( function ( $r ) { return (array) $r; },
            (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( $sql, $this->site_ids ) );
    }
}
