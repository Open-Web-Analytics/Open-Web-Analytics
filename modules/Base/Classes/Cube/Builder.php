<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * Builds one Property's reporting cube: raw events in one partition, enriched
 * into owa_event_<property id>.
 *
 * ONE BUILDER, ONE PROPERTY. Raw is shared and the cubes are not (Cubes), so a
 * builder is constructed with the Property whose cube it writes and restricts
 * every read of raw to that Property's profiles. Its staging and computed
 * tables are named after its target, so two Properties build concurrently
 * without contending for anything.
 *
 * One statement and a swap. The statement builds every row of the partition
 * into a staging table; the swap exchanges that table with the live partition.
 * It creates nothing, deletes nothing and updates nothing in place, so rows in
 * equals rows out and a mismatch is a bug -- checked below, before the swap.
 *
 * THE COLUMN LIST IS THE MAP. Every column past raw's has exactly one
 * registered Step, and this class composes their SQL into one statement. Zero
 * steps for a column is a fatal, and so is two. The previous shape appended
 * sixteen expressions in an order that had to match the entity's declaration
 * order by hand -- reorder the entity and the right values land in the wrong
 * columns, same types, no error.
 *
 * JOINS ARE DEMAND-DRIVEN. The windowed session subquery, the visitor store and
 * the computed side table are emitted only if some registered step asks for
 * them, so an install registering no compute steps pays for no candidate query.
 *
 * WHAT PHP MAY DO. Compute, not stream. Every compute step contributes to ONE
 * shared candidate query and ONE side table, whatever the number registered --
 * the rule that keeps "stackable" from meaning "one scan each". The write shape
 * is what the guarantees rest on, not the language: one bulk build, one swap,
 * no row-at-a-time writes.
 *
 * CONVERGENT. Running a build twice on a partition produces the same partition,
 * so the level-triggered scheduler needs no bookkeeping. That is why a step
 * failing aborts the run rather than being skipped: a build that sometimes
 * includes a column is not convergent.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-import-type Row from \OWA\Core\Db
 * @phpstan-import-type Clause from ComputeStep
 * @phpstan-type StepAccount array{step: string, column: string, kind: string, computed: int, msec: float, ok: bool, error: string}
 * @phpstan-type BuildResult array{ok: bool, partition: string, rows: int, sql: string, steps: int, computed: int, failed: int, error: string, after?: string[]}
 *
 * A StepAccount is what one step did on a build; a BuildResult is what
 * rebuild() did to one partition: after holds the statements run after the
 * build, by column, once the steps have run.
 */
class Builder {

    /**
     * Days of raw read before the partition starts, for the sessions that have
     * a row in it (spanSessions()).
     *
     * Covers a session that began the day before: its first event is the
     * landing page and the source of everything stamped from it. Sessions are
     * NOT split at midnight -- the tracker ends one only after the idle
     * timeout -- so a session can run across the boundary.
     */
    const LOOKBACK_DAYS = 1;

    /**
     * Days of raw read after the partition ends, for the sessions that have a
     * row in it (spanSessions()).
     *
     * The other side of a session that runs across midnight: without them a
     * day's build saw the session end at midnight, stamped is_exit on its last
     * page before midnight and the next day's build stamped another, and the
     * session aggregates (page views, engagement) counted half the session.
     * isCurrent() looks at the same rows, so a continuation arriving the next
     * day rebuilds this one.
     */
    const LOOKAHEAD_DAYS = 1;

    /**
     * The shortest time, in seconds from when its last build began, before a
     * routine run rebuilds today's partition again.
     *
     * Today's partition changes on every run, so a routine run rebuilds it
     * when it is due (nextBuildDue()) rather than whenever it has changed.
     * Past partitions, named ranges and catch-up are not spaced.
     */
    const NEXT_BUILD_FLOOR = 300;

    /**
     * ...and no sooner than this many times its last build's duration after
     * that build began, so rebuilding today takes no more than about a tenth
     * of the time.
     */
    const NEXT_BUILD_FACTOR = 10;

    /**
     * Seconds before it is due that a run still rebuilds today.
     *
     * The job runs every five minutes and a build begins some seconds into
     * its run, so the next run starts a little less than NEXT_BUILD_FLOOR
     * after the build began. Without this, a floor equal to the job's cadence
     * would skip every other run.
     */
    const NEXT_BUILD_EARLY = 60;

    /** The setting holding the last build's partition, built_at and duration (recordBuild()). */
    const LAST_BUILD_SETTING = 'cube_last_build';

    /** Suffix of the staging table, built and dropped around each swap. */
    const STAGING_SUFFIX = '_rebuild';

    /** Suffix of the side table the compute steps write. */
    const COMPUTED_SUFFIX = '_computed';

    /** Suffix of the table of values on a site list (writeLists()). */
    const LISTS_SUFFIX = '_lists';

    /** Distinct values read into PHP at a time, to classify against the site lists. */
    const LIST_PAGE = 10000;

    /**
     * Candidate rows read into PHP at a time.
     *
     * A page, not a cap. Every candidate is still computed -- skipping some
     * would make two builds of one partition disagree, and convergence is what
     * the swap rests on -- but no more than this many are held at once. As a
     * cap it refused any partition with more: a year of back-filled history,
     * or a busy site's month.
     */
    const CANDIDATE_PAGE = 50000;

    /**
     * How long before a build began a row's created_at can be and the row
     * still arrive after the build read raw, in microseconds.
     *
     * EventRaw::create() stamps created_at just before the insert commits, so
     * a row stamped a moment before built_at can commit after the build
     * statement's read. A writer that stamps a whole batch at once (the v1
     * migration) can exceed this; that build is refused as before, and the
     * next run builds the rows in.
     */
    const ARRIVAL_MARGIN = 5000000;

    /** @var int rows per candidate page; a test sets it small to cross pages */
    public $candidate_page = self::CANDIDATE_PAGE;

    /** @var int distinct values per page of writeLists(); a test sets it small to cross pages */
    public $list_page = self::LIST_PAGE;

    /** @var \OWA\Core\Db */
    protected $db;

    /** @var array<string, string> table name by role: target, raw, visitors, staging, computed, lists */
    protected $tables = [];

    /** @var Step[] keyed by column */
    protected $steps = [];

    /** @var list<StepAccount> per-step accounting from the last build */
    protected $accounting = [];

    /** @var Columns */
    protected $columns;

    /** @var string the Property this build is for */
    protected $property_id;

    /** @var Store the first of $stores: the one messages name; the build itself runs on $db */
    protected $store;

    /** @var string its name in Cubes::storeTypes() */
    protected $store_name;

    /** @var array<string, Store> every store the build is for, by name: what it judges and records */
    protected $stores = [];

    /** @var Store the store whose staging table an output is made of (shape()) */
    protected $shape;

    /** @var string[] the site ids whose raw rows belong in it */
    protected $site_ids;

    /** @var bool the caller queues the loads (loadLater()); rebuild() does not load */
    protected $load_later = false;

    /** @var array<string, list<BuildOutput>>|null each store's outputs still to load, once read */
    protected $pending;

    /** @var bool builtAt() counts outputs a store has still to load (forStores()); a store's status does not */
    protected $count_pending = false;

    /**
     * @param int|string $property_id  whose cube this builds
     * @param Store|null $store        which of its stores, by default the one
     *                                 its reports are read from
     * @param string     $store_name   that store's name in Cubes::storeTypes()
     */
    public function __construct( $property_id, $store = null, $store_name = '' ) {

        if ( $store instanceof Store ) {

            $stores = [ $store_name !== '' ? (string) $store_name : Cubes::MYSQL => $store ];

        } else {

            $read   = Cubes::readStore( $property_id );
            $stores = [ $read['name'] !== '' ? $read['name'] : Cubes::MYSQL => $read['store'] ];
        }

        $this->setUp( $property_id, $stores );
    }

    /**
     * A build for several stores at once: each batch built once, judged by
     * whichever store's copy of it is oldest, and recorded for all of them.
     *
     * @param int|string           $property_id
     * @param array<string, Store> $stores by name, as Cubes::writeStores() gives them
     * @return self
     */
    public static function forStores( $property_id, array $stores ) {

        $builder = ( new \ReflectionClass( static::class ) )->newInstanceWithoutConstructor();

        $builder->setUp( $property_id, $stores ?: [ Cubes::MYSQL => Cubes::store( $property_id ) ] );

        $builder->count_pending = true;

        return $builder;
    }

    /**
     * @param int|string           $property_id
     * @param array<string, Store> $stores
     * @return void
     */
    protected function setUp( $property_id, array $stores ) {

        $this->db          = \OWA\Core\CoreAPI::dbSingleton();
        $this->property_id = (string) $property_id;
        $this->site_ids    = Cubes::siteIds( $this->property_id );
        $this->stores      = $stores;
        $this->store_name  = (string) array_key_first( $stores );
        $this->store       = $stores[ $this->store_name ];
        $this->shape       = $this->store;

        // The store that reads the output's table gives it its shape, so its
        // EXCHANGE PARTITION accepts it.
        foreach ( $stores as $candidate ) {

            if ( $candidate->takesTable() ) {

                $this->shape = $candidate;

                break;
            }
        }

        $this->tables['target'] = $this->store->table();

        foreach ( [
            'raw'      => 'base.event_raw',
            'visitors' => 'base.visitor_acquisition',
        ] as $role => $entity ) {

            $this->tables[ $role ] =
                \OWA\Core\CoreAPI::entityFactory( $entity )->getTableName();
        }

        // The working tables are in the database the build runs on, whichever
        // store holds the cube.
        $working = Cubes::tableFor( $this->property_id );

        $this->tables['staging']  = $working . self::STAGING_SUFFIX;
        $this->tables['computed'] = $working . self::COMPUTED_SUFFIX;
        $this->tables['lists']    = $working . self::LISTS_SUFFIX;

        $this->columns = new Columns();
        $this->steps   = $this->columns->steps( $this->derivedColumns() );

        /*
         * And the registered custom dimensions, which are columns of the TABLE
         * rather than of the entity: they are this Property's, added by a
         * registration rather than by a release, so the entity cannot know
         * them. They arrive as ordinary Steps so the assembler needs no case
         * for them and the joins stay demand-driven.
         */
        foreach ( $this->dimensionSteps() as $column => $step ) {

            $this->steps[ $column ] = $step;
        }
    }

    /**
     * A Step per column this Property's registered dimensions own.
     *
     * @return Step[] keyed by column
     */
    protected function dimensionSteps() {

        $steps = [];

        /*
         * THE TABLE IS THE AUTHORITY, NOT THE REGISTRY.
         *
         * A registration is recorded immediately and its column arrives at the
         * next reconcile (Dimensions::reconcile), so a row can name a column
         * that is not there yet -- and one whose ALTER was refused never gets
         * one. Naming it in the INSERT regardless would fail every build with
         * "Unknown column in field list", which is a Property's whole cube
         * stopping because somebody registered one dimension too many.
         *
         * So the registry says what to fill and this says what exists, and
         * only the intersection is built. A pending dimension is simply not
         * filled yet.
         */
        $present = array_flip( Dimensions::registeredColumnsOf( $this->property_id, $this->shape ) );

        foreach ( Dimensions::forProperty( $this->property_id ) as $row ) {

            $column = (string) $row['column_name'];
            $key    = (string) $row['dimension_key'];

            /*
             * The path needs no quoting because a key had to match the
             * tracker's own name pattern to be registered at all. That is the
             * whole reason the pattern is enforced there: a registration taking
             * arbitrary keys would have to build a JSON path out of user text
             * and then put it inside a SQL string literal, escaped twice.
             */
            if ( ! preg_match( Dimensions::KEY_PATTERN, $key ) || ! isset( $present[ $column ] ) ) {

                continue;
            }

            if ( (string) $row['scope'] === \OWA\Module\Base\Entity\CustomDimension::SCOPE_USER ) {

                $steps[ $column ] = new JsonStep( $column,
                    Context::VISITOR . '.properties', '$.' . $key . '.v',
                    (string) $row['data_type'], (int) $row['max_length'], Context::VISITOR );

                $ts = $column . \OWA\Module\Base\Entity\CustomDimension::SET_TS_SUFFIX;

                // Both columns go on in one ALTER, so one without the other
                // means a half-applied reconcile; fill what is there.
                if ( isset( $present[ $ts ] ) ) {

                    $steps[ $ts ] = new SetTimeStep( $ts,
                        Context::VISITOR . '.properties', '$.' . $key . '.ts' );
                }

                continue;
            }

            // Event scope reads the raw row itself, so it costs no join.
            $steps[ $column ] = new JsonStep( $column,
                Context::RAW . '.params', '$.' . $key,
                (string) $row['data_type'], (int) $row['max_length'] );
        }

        return $steps;
    }

    /** @return string the table this build writes */
    public function table() {

        return $this->tables['target'];
    }

    /**
     * The predicate restricting raw to this Property's rows.
     *
     * Raw is shared by every Property, so this is what makes one build's
     * partition its own. It goes on EVERY read of raw the build makes -- the
     * insert, the window, the candidate query, the row count and the last_seen
     * update -- because they have to agree about which rows exist: the build
     * refuses to swap when rows in does not equal rows out, so a filter on one
     * side and not the other would fail every build rather than mis-fill one.
     *
     * A PROPERTY WITH NO PROFILES MATCHES NOTHING, rather than everything. That
     * is a real state -- a cube whose profiles were all deleted or moved -- and
     * an unfiltered build would hand it every other Property's rows.
     *
     * @param string $alias
     * @return string  SQL, beginning with AND
     */
    protected function siteFilter( $alias ) {

        if ( ! $this->site_ids ) {

            return ' AND 1 = 0';
        }

        $quoted = [];

        foreach ( $this->site_ids as $site_id ) {

            $quoted[] = "'" . $this->db->prepare( $site_id ) . "'";
        }

        return sprintf( ' AND %s.site_id IN (%s)', $alias, implode( ', ', $quoted ) );
    }

    /**
     * The batches a build of a date range works through, oldest first
     * (Batches::covering()): the same whichever store it builds, since the
     * store fits them to its own layout (Store::load()).
     *
     * @param int $from yyyymmdd
     * @param int $to   yyyymmdd, inclusive
     * @return list<Span>
     */
    public function batches( $from, $to ) {

        return Batches::covering( $from, $to );
    }

    /**
     * When the build a batch's days were last given came, in the store that
     * is furthest behind: per store, its own built_at for them
     * (Store::builtAt()), or for a build of several stores (forStores()) an
     * output it has still to load that holds them all, whichever is newer.
     * Null if a store has neither.
     *
     * The oldest decides, since every later test of a batch -- current,
     * settled, due -- only holds of a build that came late enough, so a
     * batch is built whenever any store needs it.
     *
     * @param Span $span from batches()
     * @return int|null microseconds
     */
    public function builtAt( array $span ) {

        if ( $this->pending === null ) {

            $this->pending = [];

            foreach ( $this->stores as $name => $store ) {

                $this->pending[ $name ] = $this->count_pending ? Outputs::pendingFor( $this->property_id, $store, $name ) : [];
            }
        }

        $oldest = false;

        foreach ( $this->stores as $name => $store ) {

            $newest = Outputs::newest( $this->pending[ $name ], $span, $store->builtAt( $span ) );

            if ( $newest === null ) {

                return null;
            }

            $oldest = $oldest === false ? $newest : min( $oldest, $newest );
        }

        return $oldest === false ? null : $oldest;
    }

    /**
     * Whether raw holds any row of this Property in the partition's period.
     *
     * @param Span $span
     * @return bool
     */
    public function hasRaw( array $span ) {

        $row = $this->db->get_row( sprintf(
            'SELECT 1 AS present FROM %s r WHERE r.yyyymmdd >= %d AND r.yyyymmdd < %d%s LIMIT 1',
            $this->tables['raw'], (int) $span['start'], (int) $span['less_than'],
            $this->siteFilter( 'r' ) ) );

        return is_array( $row ) && ! empty( $row );
    }

    /**
     * Whether rebuilding this partition would change nothing.
     *
     * CURRENT means: no row has reached raw since the partition was built, and
     * every session in it had closed by then -- the build came at least one
     * session length after the newest arrival, which is when closedBefore()
     * would have finalised all of them. Both from one comparison, of built_at
     * with raw's created_at (EventRaw), so it holds whatever a build does with
     * the rows: it compares arrival times, not row counts.
     *
     * NOT CURRENT when it cannot tell -- a partition never built, or whose rows
     * all predate created_at -- so an unknown is always rebuilt.
     *
     * created_at is stamped just before ingest commits, so a build can miss a
     * row whose stamp is older than its built_at; the session-length margin
     * covers that, since no build within it counts as current.
     *
     * One statement, three EXISTS tests, evaluated in CASE order and stopping
     * at the first that decides: a row of the span that arrived later than a
     * session length before the build; no row of the span that says when it
     * arrived; a row after the span, in one of its sessions, that arrived
     * later than a session length before the build. For today's partition the
     * first test decides, at the first such row it finds.
     *
     * @param Span $span from partitions()
     * @return bool
     */
    public function isCurrent( array $span ) {

        $built_at = $this->builtAt( $span );

        if ( $built_at === null ) {

            return false;
        }

        $start = (int) $span['start'];
        $end   = (int) $span['less_than'];

        /*
         * The rows after the span that continue its sessions count too: the
         * build reads them (LOOKAHEAD_DAYS), so one arriving later changes
         * this partition. Only those -- the next day's other traffic changes
         * nothing here, and counting it would rebuild yesterday every time
         * today got a row.
         *
         * closedBefore() is "now minus a session length", so a row stamped
         * after closedBefore( built_at ) was in a session that could still be
         * open when the build ran.
         */
        $row = $this->db->get_row( sprintf(
            'SELECT CASE'
          . ' WHEN EXISTS (SELECT 1 FROM %1$s r WHERE r.yyyymmdd >= %2$d AND r.yyyymmdd < %3$d%5$s'
          . ' AND r.created_at > %7$d) THEN 0'
          . ' WHEN NOT EXISTS (SELECT 1 FROM %1$s r WHERE r.yyyymmdd >= %2$d AND r.yyyymmdd < %3$d%5$s'
          . ' AND r.created_at IS NOT NULL) THEN 0'
          . ' WHEN EXISTS (SELECT 1 FROM %1$s n WHERE n.yyyymmdd >= %3$d AND n.yyyymmdd < %4$d%6$s'
          . ' AND n.created_at > %7$d%8$s) THEN 0'
          . ' ELSE 1 END AS current',
            $this->tables['raw'], $start, $end, $this->lookahead( $end ),
            $this->siteFilter( 'r' ), $this->siteFilter( 'n' ),
            $this->closedBefore( $built_at ),
            $this->spanSessions( 'n', $start, $end ) ) );

        return is_array( $row ) && isset( $row['current'] ) && (int) $row['current'] === 1;
    }

    /**
     * Restricts a read of raw to the sessions that have a row in a span.
     *
     * The session window and the page-neighbour window read LOOKBACK_DAYS
     * before a span and LOOKAHEAD_DAYS after it, for the sessions that run
     * across its boundaries, and their output is joined to the span's rows
     * only. A session with no row in the span adds nothing to the build, so
     * its rows are kept out of the sort. Every row of the span passes.
     *
     * Keyed on the windows' PARTITION BY, so a session is the same set of rows
     * here as there. A semi-join: the planner can run it as lookups on raw's
     * session_id index from the span's sessions, or as one materialization of
     * them probed per row.
     *
     * @param string $alias  of raw in the read being restricted
     * @param int    $start  yyyymmdd, inclusive
     * @param int    $end    yyyymmdd, exclusive
     * @return string  SQL, beginning with AND
     */
    protected function spanSessions( $alias, $start, $end ) {

        return sprintf(
            ' AND (%1$s.site_id, %1$s.visitor_id, %1$s.session_id) IN (SELECT ss.site_id, ss.visitor_id,'
          . ' ss.session_id FROM %2$s ss WHERE ss.yyyymmdd >= %3$d AND ss.yyyymmdd < %4$d%5$s)',
            $alias, $this->tables['raw'], (int) $start, (int) $end, $this->siteFilter( 'ss' ) );
    }

    /**
     * The start, inclusive, of the raw a build of a partition starting at
     * $start reads: LOOKBACK_DAYS before it.
     *
     * @param int $start yyyymmdd, the partition's start
     * @return int yyyymmdd
     */
    protected function lookbehind( $start ) {

        return (int) gmdate( 'Ymd', strtotime( $start . ' -' . self::LOOKBACK_DAYS . ' day' ) );
    }

    /**
     * The end, exclusive, of the raw a build of a partition ending at $end
     * reads: LOOKAHEAD_DAYS past it.
     *
     * date(), not gmdate(): strtotime() reads the day in the configured zone,
     * and east of UTC its midnight is the day before in UTC, so gmdate() would
     * hand back $end itself and read nothing ahead.
     *
     * @param int $end yyyymmdd, the partition's less_than
     * @return int yyyymmdd
     */
    protected function lookahead( $end ) {

        return (int) date( 'Ymd', strtotime( $end . ' +' . self::LOOKAHEAD_DAYS . ' day' ) );
    }

    /**
     * A partition is SETTLED if it was last built after its period ended --
     * and after the sessions open at that moment had timed out, since a build
     * just past midnight still sees yesterday's last sessions as open.
     *
     * An unsettled partition may be missing rows and terminal values, so a
     * scheduled build rebuilds it.
     *
     * @param Span     $span
     * @param int|null $built_at from builtAt()
     * @return bool
     */
    public function isSettled( array $span, $built_at ) {

        if ( $built_at === null ) {

            return false;
        }

        $ended = strtotime( (string) $span['less_than'] );

        if ( $ended === false ) {

            return false;
        }

        $ended_usec = $ended * 1000000;

        // closedBefore() is "now minus a session length", so this is the end plus one.
        return $built_at >= $ended_usec + ( $ended_usec - $this->closedBefore( $ended_usec ) );
    }

    /**
     * Where a scheduled build of this cube has to start, when that is earlier
     * than $from.
     *
     * NOTHING RECORDS HOW FAR A BUILD GOT, so the store is asked, a batch at a
     * time. From the batch before $from, walk back: a batch that is unsettled,
     * or empty in the store while raw has rows for it, has to be rebuilt; the
     * first SETTLED batch ends the walk. That is sound because a build goes
     * oldest first and stops at its first failure (CubeRebuildCli), so a run
     * only ever leaves a contiguous stretch built -- nothing older than a
     * settled batch was left behind by it.
     *
     * A batch empty in both raw and the store says nothing either way and the
     * walk passes over it, so a dormant cube walks back to its last busy day,
     * which is settled. The walk ends at raw's first day.
     *
     * @param int $from yyyymmdd, the routine window's start
     * @return int|null yyyymmdd of the oldest batch to rebuild, if before $from
     */
    public function catchUpFrom( $from ) {

        $first = Cubes::earliestDay( $this->property_id );

        if ( ! $first || (int) $first >= (int) $from ) {

            return null;
        }

        $spans  = $this->batches( (int) $first, Batches::dayBefore( (int) $from ) );
        $oldest = null;

        for ( $i = count( $spans ) - 1; $i >= 0; $i-- ) {

            $span = $spans[ $i ];

            $built_at = $this->builtAt( $span );

            if ( $built_at !== null ) {

                if ( $this->isSettled( $span, $built_at ) ) {

                    break;
                }

                $oldest = (int) $span['start'];

                continue;
            }

            if ( $this->hasRaw( $span ) ) {

                $oldest = (int) $span['start'];
            }
        }

        return $oldest !== null && $oldest < (int) $from ? $oldest : null;
    }

    /**
     * Whether a partition holds today's date.
     *
     * @param Span     $span
     * @param int|null $today yyyymmdd; null for today
     * @return bool
     */
    public static function holdsToday( array $span, $today = null ) {

        $today = $today === null ? (int) date( 'Ymd' ) : (int) $today;

        return (int) $span['start'] <= $today && $today < (int) $span['less_than'];
    }

    /**
     * When a build that began at $built_at and took $msec makes the partition
     * due again: NEXT_BUILD_FACTOR times the duration after it began, and no
     * sooner than NEXT_BUILD_FLOOR. An unknown duration is the floor.
     *
     * @param int      $built_at microseconds
     * @param int|null $msec     how long that build took
     * @return int microseconds
     */
    public static function dueAt( $built_at, $msec ) {

        $wait = max( self::NEXT_BUILD_FLOOR * 1000000, self::NEXT_BUILD_FACTOR * max( 0, (int) $msec ) * 1000 );

        return (int) $built_at + $wait;
    }

    /**
     * Whether a run at $now rebuilds a partition due at $due: never built, or
     * no more than NEXT_BUILD_EARLY before it is due.
     *
     * @param int|null $due microseconds, from nextBuildDue()
     * @param int      $now microseconds
     * @return bool
     */
    public static function isDue( $due, $now ) {

        return $due === null || (int) $now >= (int) $due - self::NEXT_BUILD_EARLY * 1000000;
    }

    /**
     * When a routine run rebuilds this partition next, if it holds today
     * (holdsToday()); null if it was never built, which is due now.
     *
     * @param Span $span from partitions()
     * @return int|null microseconds
     */
    public function nextBuildDue( array $span ) {

        $built_at = $this->builtAt( $span );

        if ( $built_at === null ) {

            return null;
        }

        return self::dueAt( $built_at, $this->buildMsec( $span, $built_at ) );
    }

    /**
     * How long the build that published this partition took, if it was the
     * last build of this cube; null otherwise.
     *
     * One record per Property and store, of its last build there, matched on
     * partition and built_at: a build of another partition since, or a build
     * that recorded nothing, leaves the duration unknown, and dueAt() takes
     * the floor.
     *
     * @param Span $span
     * @param int  $built_at from builtAt()
     * @return int|null milliseconds
     */
    public function buildMsec( array $span, $built_at ) {

        $records = $this->lastBuilds();

        foreach ( array_keys( $this->stores ) as $name ) {

            $last = $records[ $name ] ?? null;

            if ( is_array( $last ) && isset( $last['partition'], $last['built_at'], $last['msec'] )
                 && (string) $last['partition'] === (string) $span['name'] && (int) $last['built_at'] === (int) $built_at ) {

                return (int) $last['msec'];
            }
        }

        return null;
    }

    /**
     * Record a published build: its partition, built_at, and how long it took
     * from built_at to the swap. One row per Property: MySQL's record at its
     * top level, another store's under `stores`, each replaced by its next
     * build.
     *
     * A failure is not the build's: the partition is published, and the next
     * routine run sees an unknown duration and waits the floor.
     *
     * @param Span $span
     * @param int  $built_at microseconds
     * @param int  $usec     how long the build took
     * @return void
     */
    protected function recordBuild( array $span, $built_at, $usec ) {

        $record = [
            'partition' => (string) $span['name'],
            'built_at'  => (int) $built_at,
            'msec'      => (int) round( max( 0, (int) $usec ) / 1000 ),
        ];

        $row = \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $this->property_id, 'base', self::LAST_BUILD_SETTING );
        $row = is_array( $row ) ? $row : [];

        // One build for every store it was for, so the same record for each.
        foreach ( array_keys( $this->stores ) as $name ) {

            if ( $name === Cubes::MYSQL ) {

                $row = array_merge( $row, $record );

            } else {

                $row['stores'] = ( isset( $row['stores'] ) && is_array( $row['stores'] ) ? $row['stores'] : [] );
                $row['stores'][ $name ] = $record;
            }
        }

        \OWA\Core\CoreAPI::setScopedSetting( 'property', $this->property_id, 'base', self::LAST_BUILD_SETTING, $row );
    }

    /**
     * Each store's last-build record, by store name.
     *
     * @return array<string, mixed>
     */
    protected function lastBuilds() {

        $row = \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $this->property_id, 'base', self::LAST_BUILD_SETTING );

        if ( ! is_array( $row ) ) {

            return [];
        }

        $out = isset( $row['stores'] ) && is_array( $row['stores'] ) ? $row['stores'] : [];

        unset( $out[ Cubes::MYSQL ] );

        if ( isset( $row['partition'] ) ) {

            $out[ Cubes::MYSQL ] = $row;
        }

        return $out;
    }

    /**
     * The store this builds.
     *
     * @return Store
     */
    public function store() {

        return $this->store;
    }

    /**
     * The stores this builds, by name.
     *
     * @return array<string, Store>
     */
    public function stores() {

        return $this->stores;
    }

    /**
     * Leave the loads to the caller, which queues them (cmd=cube-load) once
     * its batches are built. Without it, each rebuild() loads every store
     * before it returns (Loads::run()).
     *
     * @return void
     */
    public function loadLater() {

        $this->load_later = true;
    }

    /**
     * What each step did on the last build.
     *
     * @return list<StepAccount>
     */
    public function accounting() {

        return $this->accounting;
    }

    /**
     * A Property's attribution lookback, in days: its own setting, else the
     * install's, else 90. Read at build time, so a change reaches history when
     * its partitions are rebuilt.
     *
     * @param string $property_id
     * @return int
     */
    public static function lookbackDays( $property_id ) {

        $days = \OWA\Core\CoreAPI::getSetting( 'base', 'attribution_lookback_days', 'property', (string) $property_id );

        if ( ! is_numeric( $days ) ) {

            $days = \OWA\Core\CoreAPI::getSetting( 'base', 'attribution_lookback_days' );
        }

        return is_numeric( $days ) && (int) $days >= 0 ? (int) $days : Context::DEFAULT_LOOKBACK_DAYS;
    }

    /**
     * Build one batch, reading raw at READ COMMITTED, then load it into
     * every store unless the caller loads them (loadLater()).
     *
     * At REPEATABLE READ, InnoDB's default, the SELECT of an INSERT ... SELECT
     * and the JOIN of an UPDATE are LOCKING reads: shared next-key locks on
     * every raw row and gap the build scans, held until the statement ends.
     * log.php's inserts into that range wait for the build, and a beacon that
     * writes several rows can deadlock against it. At READ COMMITTED the same reads are a consistent
     * snapshot and lock nothing. A row that arrives while the build reads is
     * what refusal() already allows for.
     *
     * The connection is shared -- the scheduler drains the ingest queue on it
     * too -- so the level it had is put back, whatever the build does.
     *
     * @param Span $span    from partitions()
     * @param bool $dry_run compose the statement, run nothing
     * @return BuildResult
     */
    public function rebuild( array $span, $dry_run = false ) {

        $restore = $dry_run ? null : $this->readCommitted();

        try {

            $result = $this->build( $span, $dry_run );

            if ( $result['ok'] && ! $dry_run && ! $this->load_later ) {

                foreach ( $this->stores as $name => $store ) {

                    $loaded = Loads::run( $this->property_id, $store, $name );

                    if ( $loaded['error'] !== '' ) {

                        $result['ok']    = false;
                        $result['error'] = $loaded['error'];

                        break;
                    }
                }
            }

            return $result;

        } finally {

            if ( $restore !== null ) {

                $this->db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $restore );
            }
        }
    }

    /**
     * Put this connection at READ COMMITTED, if that is both a change and allowed.
     *
     * @return string|null  the level to put back, or null when nothing was changed
     */
    protected function readCommitted() {

        $variables = [];

        foreach ( (array) $this->db->get_results( 'SHOW SESSION VARIABLES WHERE Variable_name IN '
            . "('transaction_isolation', 'tx_isolation', 'log_bin', 'binlog_format')" ) as $row ) {

            $variables[ strtolower( $row['Variable_name'] ) ] = $row['Value'];
        }

        $restore = self::levelToRestore( $variables );

        if ( $restore === null ) {

            return null;
        }

        if ( $this->db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ) === false ) {

            return null;
        }

        return $restore;
    }

    /**
     * Whether a build should change the isolation level, and to come back to what.
     *
     * Only from the two levels that lock what they read. And not where the
     * binary log is statement-based: InnoDB refuses a write at READ COMMITTED
     * there (1665), so that server keeps the locking read. MIXED logs those
     * writes by row, which is allowed.
     *
     * @param array<string, scalar|null> $variables  the session's, by lowercase name: transaction_isolation
     *                          (MySQL 8, MariaDB 11.1) or tx_isolation (MariaDB before
     *                          it), log_bin, binlog_format
     * @return string|null  the level as SET spells it, or null to leave it alone
     */
    public static function levelToRestore( array $variables ) {

        $level = isset( $variables['transaction_isolation'] )
            ? $variables['transaction_isolation']
            : ( isset( $variables['tx_isolation'] ) ? $variables['tx_isolation'] : '' );

        $level = strtoupper( (string) $level );

        if ( $level !== 'REPEATABLE-READ' && $level !== 'SERIALIZABLE' ) {

            return null;
        }

        $logging   = isset( $variables['log_bin'] ) && strtoupper( (string) $variables['log_bin'] ) === 'ON';
        $statement = isset( $variables['binlog_format'] ) && strtoupper( (string) $variables['binlog_format'] ) === 'STATEMENT';

        if ( $logging && $statement ) {

            return null;
        }

        return str_replace( '-', ' ', $level );
    }

    /**
     * Build one batch into a build output (BuildOutput): its table, and its
     * files when a store reads files (Export).
     *
     * @param Span $span    from partitions()
     * @param bool $dry_run compose the statement, run nothing
     * @return BuildResult
     */
    protected function build( array $span, $dry_run ) {

        $built_at = (int) round( microtime( true ) * 1000000 );

        $result = [
            'ok'        => false,
            'partition' => $span['name'],
            'rows'      => 0,
            'sql'       => '',
            'steps'     => count( $this->steps ),
            'computed'  => 0,
            'failed'    => 0,
            // Why it failed, short enough to survive the scheduler's 250 characters.
            'error'     => '',
        ];

        $context = new Context( $span, $built_at, $this->closedBefore( $built_at ),
            self::lookbackDays( $this->property_id ) );

        $context->lists = $this->tables['lists'];

        try {

            /*
             * The compute steps see every candidate, a page at a time, before
             * the steps run for their expressions; their values accumulate.
             */
            foreach ( $this->steps as $step ) {

                if ( $step instanceof ComputeStep ) {

                    $step->reset();
                }
            }

            $context->candidates = [];

            if ( ! $dry_run ) {

                foreach ( $this->candidatePages( $span ) as $page ) {

                    $context->candidates = $page;

                    foreach ( $this->steps as $step ) {

                        if ( $step instanceof ComputeStep ) {

                            $step->execute( $context );
                        }
                    }
                }

                $context->candidates = [];
            }

            $expressions = $this->runSteps( $context );

            /*
             * The values the site lists classify: before the build statement,
             * what its steps look up; after it, what the statements over the
             * staging table do (Step::after()).
             */
            $listed_before   = $this->sourceSelects( $span, $this->collectedLists( $context->listed ) );
            $context->listed = [];

            $after        = $this->afterStatements( $context );
            $listed_after = array_keys( $context->listed );

        } catch ( \RuntimeException $e ) {

            $result['failed'] = $this->countFailed();
            $result['error']  = $e->getMessage();

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: %s. %s is unchanged.', $e->getMessage(), $this->tables['target'] ) );

            return $result;
        }

        $result['computed'] = $this->countComputed();
        $result['sql']      = $this->statement( $span, $expressions );

        // What runs after the build statement, so a dry run shows it too.
        $result['after'] = $after;

        if ( $dry_run ) {

            $result['ok'] = true;

            return $result;
        }

        if ( ! $this->makeStaging() ) {

            $result['error'] = 'creating the staging table failed';

            return $result;
        }

        if ( ! $this->writeComputed( $context ) ) {

            $result['error'] = 'writing the computed values failed';

            $this->dropWorkingTables();

            return $result;
        }

        if ( ( $listed_before || $listed_after )
             && ! ( $this->makeLists() && $this->writeLists( $listed_before ) ) ) {

            $result['error'] = 'classifying the site list values failed';

            $this->dropWorkingTables();

            return $result;
        }

        if ( $this->db->query( $result['sql'] ) === false ) {

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: building %s failed; %s is unchanged.',
                $span['name'], $this->tables['target'] ) );

            $result['error'] = 'the build statement failed';

            $this->dropWorkingTables();

            return $result;
        }

        if ( ! $this->writeLists( $this->stagingSelects( $listed_after ) ) ) {

            $result['error'] = 'classifying the site list values failed';

            $this->dropWorkingTables();

            return $result;
        }

        /*
         * The columns computed from other columns of the same row (Step::
         * after()), now that the row holds them. Before the count and the
         * swap, so a refused one publishes nothing.
         */
        foreach ( $after as $column => $sql ) {

            if ( $this->db->query( $sql ) === false ) {

                \OWA\Core\CoreAPI::error( sprintf(
                    'Cube build: computing %s for %s failed; %s is unchanged.',
                    $column, $span['name'], $this->tables['target'] ) );

                $result['error'] = sprintf( 'computing %s failed', $column );

                $this->dropWorkingTables();

                return $result;
            }
        }

        $built   = $this->count( $this->tables['staging'], '' );
        $refused = $this->refusal( $span, $built, $built_at );

        if ( $refused !== null ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: %s %s. Not swapped.', $span['name'], $refused ) );

            $result['error'] = $refused;

            $this->dropWorkingTables();

            return $result;
        }

        $output = new BuildOutput( $this->property_id, $span, $built_at );

        if ( ! $this->db->renameTable( $this->tables['staging'], $output->table() ) ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: keeping %s as %s failed; %s is unchanged.',
                $span['name'], $output->table(), $this->tables['target'] ) );

            $result['error'] = 'keeping the build failed';

            $this->dropWorkingTables();

            return $result;
        }

        $takes = false;
        $files = false;

        foreach ( $this->stores as $store ) {

            $takes = $takes || $store->takesTable();
            $files = $files || $store->wantsFile();
        }

        // The files first: a store that takes the table consumes it.
        if ( $files && ! Export::write( $output, $output->table() ) ) {

            $result['error'] = 'writing the files of the build failed';

            Outputs::dropTable( $output );
            $this->dropWorkingTables();

            return $result;
        }

        if ( ! $takes ) {

            Outputs::dropTable( $output );
        }

        $this->dropWorkingTables();

        // Its outputs are read again: this one is now among them.
        $this->pending = null;

        $this->advanceLastSeen( $span );

        $this->recordBuild( $span, $built_at, (int) round( microtime( true ) * 1000000 ) - $built_at );

        $result['ok']   = true;
        $result['rows'] = $built;

        return $result;
    }

    /**
     * Run every step, recording what each one did.
     *
     * A step that throws aborts the build. It is not skipped: a build that
     * sometimes fills a column is not convergent, and the swap's whole
     * guarantee is that running it twice produces the same partition.
     *
     * @param Context $context
     * @return array<string, string> column => SQL expression
     * @throws \RuntimeException
     */
    protected function runSteps( Context $context ) {

        $this->accounting = [];

        $expressions = [];

        foreach ( $this->steps as $column => $step ) {

            $compute = $step instanceof ComputeStep;

            $entry = [
                'step'     => $step->name(),
                'column'   => $column,
                'kind'     => $compute ? 'compute' : 'sql',
                'computed' => 0,
                'msec'     => 0.0,
                'ok'       => false,
                'error'    => '',
            ];

            /*
             * Timed because a compute step is the one place a build spends time
             * outside SQL, and the one place a slow callback would be invisible
             * -- it would just look like the build got slower.
             */
            $started = microtime( true );

            try {

                $expressions[ $column ] = $step->execute( $context );

                $entry['msec']     = round( ( microtime( true ) - $started ) * 1000, 2 );
                $entry['computed'] = $compute ? count( $step->values() ) : 0;
                $entry['ok']       = true;

            } catch ( \Exception $e ) {

                $entry['msec']      = round( ( microtime( true ) - $started ) * 1000, 2 );
                $entry['error']     = $e->getMessage();
                $this->accounting[] = $entry;

                throw new \RuntimeException( sprintf(
                    'step %s failed: %s', $step->name(), $e->getMessage() ) );
            }

            $this->accounting[] = $entry;
        }

        return $expressions;
    }

    /** @return int */
    protected function countComputed() {

        $n = 0;

        foreach ( $this->accounting as $entry ) {

            $n += (int) $entry['computed'];
        }

        return $n;
    }

    /** @return int */
    protected function countFailed() {

        $n = 0;

        foreach ( $this->accounting as $entry ) {

            $n += $entry['ok'] ? 0 : 1;
        }

        return $n;
    }

    /**
     * The one candidate query every compute step shares.
     *
     * Projects the union of their reads, and ORs their rendered predicates. One
     * query per page however many are registered, and none at all when none is.
     *
     * @param Span $span
     * @return \Generator<int, list<Row>> pages of at most $candidate_page rows
     */
    protected function candidatePages( array $span ) {

        $reads = [];
        $where = [];

        $session_scoped = false;

        foreach ( $this->steps as $step ) {

            if ( ! $step instanceof ComputeStep ) {

                continue;
            }

            $session_scoped = $session_scoped || $step->scope() === ComputeStep::SCOPE_SESSION;

            foreach ( $step->reads() as $column ) {

                if ( ! in_array( $column, $this->rawColumns(), true ) ) {

                    throw new \RuntimeException( sprintf(
                        '%s reads %s, which is not a column of %s',
                        $step->name(), $column, $this->tables['raw'] ) );
                }

                $reads[ $column ] = true;
            }

            $rendered = [];

            foreach ( $step->when() as $clause ) {

                $rendered[] = $this->renderClause( $clause );
            }

            if ( $rendered ) {

                $where[] = '(' . implode( ' AND ', $rendered ) . ')';
            }
        }

        if ( ! $where ) {

            return [];
        }

        /*
         * A session-scoped step reads the session's first row, which can be in
         * the days around the span, so the candidates cover the days the
         * session window reads.
         */
        $from_day = (int) $span['start'];
        $to_day   = (int) $span['less_than'];

        if ( $session_scoped ) {

            $from_day = $this->lookbehind( $from_day );
            $to_day   = $this->lookahead( $to_day );
        }

        $columns = 'r.' . implode( ', r.', array_merge( [ 'id', 'yyyymmdd' ], array_keys( $reads ) ) );
        $after   = null;

        // Keyed on (yyyymmdd, id), raw's primary key, so each page is a
        // pruned range scan rather than a sort of the partition.
        do {

            $from = $after === null ? '' : sprintf( ' AND (r.yyyymmdd > %d OR (r.yyyymmdd = %d AND r.id > %d))',
                $after[0], $after[0], $after[1] );

            $refused = $this->db->queryErrorCount();

            $rows = (array) $this->db->get_results( sprintf(
                'SELECT %s FROM %s r WHERE r.yyyymmdd >= %d AND r.yyyymmdd < %d%s%s AND (%s)'
              . ' ORDER BY r.yyyymmdd, r.id LIMIT %d',
                $columns,
                $this->tables['raw'],
                $from_day,
                $to_day,
                $this->siteFilter( 'r' ),
                $from,
                implode( ' OR ', $where ),
                max( 1, (int) $this->candidate_page )
            ) );

            // Refused, the page read as no rows: the last page, and the
            // partition built without the rest of its candidates.
            if ( $this->db->queryErrorCount() !== $refused ) {

                throw new \RuntimeException( sprintf( 'the candidate query on %s was refused', $this->tables['raw'] ) );
            }

            if ( $rows ) {

                $last  = (array) end( $rows );
                $after = [ (int) $last['yyyymmdd'], (int) $last['id'] ];

                yield $rows;
            }

        } while ( count( $rows ) === max( 1, (int) $this->candidate_page ) );
    }

    /**
     * A predicate shape rendered to SQL.
     *
     * Shapes rather than SQL strings in the registration, for the reason
     * A.1.23 gives about dimensions: the first non-MySQL store would otherwise
     * rewrite every one by hand.
     *
     * @param Clause $clause (column, operator[, value])
     * @return string
     * @throws \RuntimeException on an unknown operator or column
     */
    protected function renderClause( array $clause ) {

        $column   = isset( $clause[0] ) ? (string) $clause[0] : '';
        $operator = isset( $clause[1] ) ? strtolower( (string) $clause[1] ) : '';

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $column )
          || ! in_array( $column, $this->rawColumns(), true ) ) {

            throw new \RuntimeException( sprintf(
                '%s is not a column of %s', $column, $this->tables['raw'] ) );
        }

        switch ( $operator ) {

            case 'is null':
                return $column . ' IS NULL';

            case 'is not null':
                return $column . ' IS NOT NULL';

            case 'equals':
                return sprintf( "%s = '%s'", $column, $this->db->prepare( (string) $clause[2] ) );
        }

        throw new \RuntimeException( sprintf( 'unknown predicate operator "%s"', $operator ) );
    }

    /**
     * The side table holding what the compute steps worked out.
     *
     * One table, one column per step, bulk-inserted. A step never writes rows
     * of its own.
     *
     * @param Context $context
     * @return bool
     */
    protected function writeComputed( Context $context ) {

        $steps = [];

        foreach ( $this->steps as $column => $step ) {

            if ( $step instanceof ComputeStep ) {

                $steps[ $column ] = $step;
            }
        }

        if ( ! $steps ) {

            return true;
        }

        $definitions = [ 'c_id BIGINT NOT NULL', 'c_yyyymmdd INT NOT NULL' ];

        foreach ( array_keys( $steps ) as $column ) {

            $definitions[] = $column . ' VARCHAR(255) NULL';
        }

        // In raw's key order, which is the order candidatePages() reads.
        $definitions[] = 'PRIMARY KEY (c_yyyymmdd, c_id)';

        $this->db->query( sprintf( OWA_SQL_DROP_TABLE, $this->tables['computed'] ) );

        // Declared like every other OWA table: left to the database's
        // default, a search term outside Latin-1 failed the whole build.
        if ( ! $this->db->query( sprintf( 'CREATE TABLE %s (%s) %s',
                $this->tables['computed'], implode( ', ', $definitions ), $this->db->tableOptions() ) ) ) {

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: could not create %s.', $this->tables['computed'] ) );

            return false;
        }

        // Collect by row, so one row carries every step's answer for it.
        $rows = [];

        foreach ( $steps as $column => $step ) {

            foreach ( $step->values() as $key => $value ) {

                $rows[ $key ][ $column ] = $value;
            }
        }

        if ( ! $rows ) {

            return true;
        }

        $columns = array_merge( [ 'c_id', 'c_yyyymmdd' ], array_keys( $steps ) );
        $tuples  = [];

        foreach ( $rows as $key => $values ) {

            list( $id, $yyyymmdd ) = explode( ':', $key );

            $tuple  = [ (int) $id, (int) $yyyymmdd ];
            $params = [];

            foreach ( array_keys( $steps ) as $column ) {

                if ( isset( $values[ $column ] ) ) {

                    $tuple[]  = '?';
                    $params[] = (string) $values[ $column ];

                } else {

                    $tuple[] = 'NULL';
                }
            }

            $tuples[] = [ '(' . implode( ', ', $tuple ) . ')', $params ];
        }

        // Chunked so one oversized statement cannot exceed max_allowed_packet.
        foreach ( array_chunk( $tuples, 500 ) as $chunk ) {

            $params = array_merge( ...array_column( $chunk, 1 ) );

            if ( ! $this->db->query( sprintf( 'INSERT INTO %s (%s) VALUES %s',
                    $this->tables['computed'], implode( ', ', $columns ),
                    implode( ', ', array_column( $chunk, 0 ) ) ), $params ) ) {

                \OWA\Core\CoreAPI::error( 'Cube build: writing the computed values failed.' );

                return false;
            }
        }

        return true;
    }

    /**
     * The sources whose values the build statement's site list lookups read,
     * from what the steps looked up.
     *
     * A lookup finds only the values collected into the lists table. One of
     * an expression whose values are not collected would read every row as
     * on no list, so the build refuses it.
     *
     * @param  array<string, true> $listed  Context::$listed after the steps ran
     * @return array<string, string> logical source => its SQL (Columns::listedSources())
     * @throws \RuntimeException
     */
    protected function collectedLists( array $listed ) {

        $sources = $this->columns->listedSources();
        $known   = [];

        foreach ( $sources as $sql ) {

            $known[ sprintf( 'LOWER(%s)', $sql ) ] = true;
        }

        foreach ( array_keys( $listed ) as $expression ) {

            if ( ! isset( $known[ $expression ] ) ) {

                throw new \RuntimeException( sprintf(
                    'the build statement looks up %s in the site lists, and the build collects no values for it',
                    $expression ) );
            }
        }

        return $listed ? $sources : [];
    }

    /**
     * The lists table, empty: a value on a site list => that list.
     *
     * @return bool
     */
    protected function makeLists() {

        $this->db->query( sprintf( OWA_SQL_DROP_TABLE, $this->tables['lists'] ) );

        if ( ! $this->db->query( sprintf( 'CREATE TABLE %s (%s VARCHAR(255) NOT NULL, %s VARCHAR(16) NOT NULL, PRIMARY KEY (%s)) %s',
                $this->tables['lists'], SiteLists::VALUE_COLUMN, SiteLists::LIST_COLUMN,
                SiteLists::VALUE_COLUMN, $this->db->tableOptions() ) ) ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: could not create %s.', $this->tables['lists'] ) );

            return false;
        }

        return true;
    }

    /**
     * Queries for the values of each listed source, a superset of what the
     * build statement reads: a session value from every raw row the session
     * window reads, a visitor value from the visitors with a row in the span.
     *
     * @param  Span $span
     * @param  array<string, string> $sources  logical source => its SQL, from collectedLists()
     * @return list<string> SQL, each selecting one column, list_value
     * @throws \RuntimeException
     */
    protected function sourceSelects( array $span, array $sources ) {

        $out = [];

        foreach ( array_keys( $sources ) as $source ) {

            list( $scope, $name ) = array_pad( explode( '.', (string) $source, 2 ), 2, '' );

            if ( $scope === 'session' && in_array( $name, $this->rawColumns(), true ) ) {

                $out[] = sprintf( 'SELECT LOWER(w.%1$s) AS list_value FROM %2$s w'
                  . ' WHERE w.yyyymmdd >= %3$d AND w.yyyymmdd < %4$d%5$s AND w.%1$s IS NOT NULL',
                    $name, $this->tables['raw'],
                    $this->lookbehind( (int) $span['start'] ), $this->lookahead( (int) $span['less_than'] ),
                    $this->siteFilter( 'w' ) );

                continue;
            }

            if ( $scope === 'visitor' ) {

                $out[] = sprintf( 'SELECT LOWER(va.%1$s) AS list_value FROM %2$s va WHERE va.%1$s IS NOT NULL'
                  . ' AND va.visitor_id IN (SELECT r.visitor_id FROM %3$s r'
                  . ' WHERE r.yyyymmdd >= %4$d AND r.yyyymmdd < %5$d%6$s)',
                    $name, $this->tables['visitors'], $this->tables['raw'],
                    (int) $span['start'], (int) $span['less_than'], $this->siteFilter( 'r' ) );

                continue;
            }

            throw new \RuntimeException( sprintf(
                'a medium is read from %s, and the site lists can classify only a session or visitor value',
                $source ) );
        }

        return $out;
    }

    /**
     * Queries for the values the statements over the staging table look up.
     *
     * @param  list<string> $expressions  over the staging table's columns
     * @return list<string> SQL, each selecting one column, list_value
     */
    protected function stagingSelects( array $expressions ) {

        $out = [];

        foreach ( $expressions as $expression ) {

            $out[] = sprintf( 'SELECT %1$s AS list_value FROM %2$s WHERE %1$s IS NOT NULL',
                $expression, $this->tables['staging'] );
        }

        return $out;
    }

    /**
     * Classify the distinct values the queries return, and write the ones on
     * a site list to the lists table.
     *
     * A page of values at a time, in the database's order, so a partition
     * with an unbounded number of distinct hosts is never held in PHP at
     * once. A value already in the table is not read again.
     *
     * @param  list<string> $selects  each selecting one column, list_value
     * @return bool
     */
    protected function writeLists( array $selects ) {

        if ( ! $selects ) {

            return true;
        }

        $ranked = SiteLists::ranked();
        $last   = null;

        do {

            $refused = $this->db->queryErrorCount();

            $rows = (array) $this->db->get_results( sprintf(
                "SELECT DISTINCT u.list_value FROM (%s) u WHERE u.list_value <> ''%s"
              . ' AND NOT EXISTS (SELECT 1 FROM %s sl WHERE sl.%s = u.list_value)'
              . ' ORDER BY u.list_value LIMIT %d',
                implode( ' UNION ', $selects ),
                $last === null ? '' : sprintf( " AND u.list_value > '%s'", $this->db->prepare( $last ) ),
                $this->tables['lists'], SiteLists::VALUE_COLUMN, max( 1, (int) $this->list_page ) ) );

            if ( $this->db->queryErrorCount() !== $refused ) {

                \OWA\Core\CoreAPI::error( 'Cube build: reading the values to classify failed.' );

                return false;
            }

            $values = array_map( 'strval', array_column( $rows, 'list_value' ) );
            $found  = SiteLists::listsOf( $values, $ranked );

            // Chunked so one oversized statement cannot exceed max_allowed_packet.
            foreach ( array_chunk( $found, 500, true ) as $chunk ) {

                $params = [];

                foreach ( $chunk as $value => $list ) {

                    $params[] = (string) $value;
                    $params[] = $list;
                }

                if ( ! $this->db->query( sprintf( 'INSERT INTO %s (%s, %s) VALUES %s',
                        $this->tables['lists'], SiteLists::VALUE_COLUMN, SiteLists::LIST_COLUMN,
                        implode( ', ', array_fill( 0, count( $chunk ), '(?, ?)' ) ) ), $params ) ) {

                    \OWA\Core\CoreAPI::error( 'Cube build: writing the site list values failed.' );

                    return false;
                }
            }

            $last = $values ? end( $values ) : null;

        } while ( count( $values ) === max( 1, (int) $this->list_page ) );

        return true;
    }

    /**
     * Which joins some registered step asked for.
     *
     * @return array<string, true> alias => true
     */
    protected function requiredJoins() {

        $required = [];

        foreach ( $this->steps as $step ) {

            foreach ( $step->requires() as $alias ) {

                $required[ $alias ] = true;
            }
        }

        // The page views are joined through the session window (statement()).
        if ( isset( $required[ Context::PAGES ] ) ) {

            $required[ Context::SESSION ] = true;
        }

        return $required;
    }

    /**
     * Compose the one statement a build runs.
     *
     * @param Span $span
     * @param array<string, string> $expressions column => SQL
     * @return string
     */
    protected function statement( array $span, array $expressions ) {

        $raw_columns = $this->copiedColumns();

        $start    = (int) $span['start'];
        $end      = (int) $span['less_than'];
        $lookback = $this->lookbehind( $start );
        $ahead    = $this->lookahead( $end );

        $select = [];

        foreach ( $raw_columns as $column ) {

            $select[] = Context::RAW . '.' . $column;
        }

        /*
         * In the entity's order, then the registered dimensions'. Keyed lookup
         * rather than a parallel list, so the two cannot drift apart -- and
         * the INSERT names its columns, so this order need only agree with
         * itself rather than with the table's.
         */
        $derived = array_merge( $this->derivedColumns(), $this->dimensionColumns() );

        foreach ( $derived as $column ) {

            $select[] = $expressions[ $column ];
        }

        $required = $this->requiredJoins();
        $joins    = '';

        if ( isset( $required[ Context::SESSION ] ) ) {

            $joins .= sprintf( ' JOIN (%s) %s ON %s.w_id = %s.id AND %s.w_yyyymmdd = %s.yyyymmdd',
                $this->windowedRaw( $lookback, $ahead, $start, $end ), Context::SESSION,
                Context::SESSION, Context::RAW, Context::SESSION, Context::RAW );
        }

        if ( isset( $required[ Context::PAGES ] ) ) {

            // On the page view each row happened on (windowedRaw()'s session_row_pv_key), not on the row.
            $joins .= sprintf( ' %s (%s) %s ON %s.pg_key = %s.session_row_pv_key',
                OWA_SQL_JOIN_LEFT_OUTER, $this->pagesRaw( $lookback, $ahead, $start, $end ), Context::PAGES,
                Context::PAGES, Context::SESSION );
        }

        if ( isset( $required[ Context::SCROLLS ] ) ) {

            $joins .= sprintf( ' %s (%s) %s ON %s.sc_id = %s.id AND %s.sc_yyyymmdd = %s.yyyymmdd',
                OWA_SQL_JOIN_LEFT_OUTER, $this->scrollsRaw( $lookback, $ahead, $start, $end ), Context::SCROLLS,
                Context::SCROLLS, Context::RAW, Context::SCROLLS, Context::RAW );
        }

        if ( isset( $required[ Context::VISITOR ] ) ) {

            $joins .= sprintf( ' %s %s %s ON %s.visitor_id = %s.visitor_id',
                OWA_SQL_JOIN_LEFT_OUTER, $this->tables['visitors'], Context::VISITOR,
                Context::VISITOR, Context::RAW );
        }

        // The Profile row, for what the cube carries about the Profile itself.
        if ( isset( $required[ Context::PROFILE ] ) ) {

            $joins .= sprintf( ' %s %s %s ON %s.site_id = %s.site_id',
                OWA_SQL_JOIN_LEFT_OUTER, \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName(),
                Context::PROFILE, Context::PROFILE, Context::RAW );
        }

        if ( isset( $required[ Context::COMPUTED ] ) ) {

            $joins .= sprintf( ' %s %s %s ON %s.c_id = %s.id AND %s.c_yyyymmdd = %s.yyyymmdd',
                OWA_SQL_JOIN_LEFT_OUTER, $this->tables['computed'], Context::COMPUTED,
                Context::COMPUTED, Context::RAW, Context::COMPUTED, Context::RAW );
        }

        // The side table again, on the session's first row: a session-scoped
        // compute step's value (ComputeStep::SCOPE_SESSION).
        if ( isset( $required[ Context::COMPUTED_SESSION ] ) ) {

            $joins .= sprintf( ' %s %s %s ON %s.c_id = %s.%s AND %s.c_yyyymmdd = %s.%s',
                OWA_SQL_JOIN_LEFT_OUTER, $this->tables['computed'], Context::COMPUTED_SESSION,
                Context::COMPUTED_SESSION, Context::SESSION, Columns::SESSION['id'],
                Context::COMPUTED_SESSION, Context::SESSION, Columns::SESSION['yyyymmdd'] );
        }

        return sprintf(
            'INSERT INTO %s (%s) SELECT %s FROM %s %s%s WHERE %s.yyyymmdd >= %d AND %s.yyyymmdd < %d%s',
            $this->tables['staging'],
            implode( ', ', array_merge( $raw_columns, $derived ) ),
            implode( ', ', $select ),
            $this->tables['raw'],
            Context::RAW,
            $joins,
            Context::RAW, $start,
            Context::RAW, $end,
            $this->siteFilter( Context::RAW )
        );
    }

    /**
     * The session context each row needs, keyed back to the row it belongs to.
     *
     * One window over the session, framed across the whole of it, so
     * FIRST_VALUE reads the landing event and LAST_VALUE the final one. Window
     * functions are why v2 requires MySQL 8.0.
     *
     * It selects the primary key and its own outputs and nothing else. The sort
     * is the cost of this statement, so the width of the rows entering it is
     * what the cost is made of -- selecting every raw column here was 412s at a
     * million rows against 195s this way. For the same reason it reads only
     * the sessions that have a row in the span (spanSessions()): the days
     * around the span are read for the sessions running across its
     * boundaries, not for their other traffic.
     *
     * @param int $from  yyyymmdd, inclusive: the span's start less LOOKBACK_DAYS
     * @param int $to    yyyymmdd, exclusive: the span's end plus LOOKAHEAD_DAYS
     * @param int $start yyyymmdd, inclusive: the span's start
     * @param int $end   yyyymmdd, exclusive: the span's end
     * @return string
     */
    protected function windowedRaw( $from, $to, $start, $end ) {

        $columns = [ 'w.id AS w_id', 'w.yyyymmdd AS w_yyyymmdd' ];

        // Only what a column definition actually references. Removing the last
        // definition that reads a value removes it from the sort too.
        foreach ( $this->columns->sessionSources() as $column => $alias ) {

            $columns[] = sprintf( 'FIRST_VALUE(w.%s) OVER session_w AS %s', $column, $alias );
        }

        /*
         * The session's first and last PAGE VIEWS, which is what an entrance and
         * an exit are: the page it began on and the page it ended on. Keyed on
         * the page view's position (Context::pageViewKey), so only page views can
         * hold either -- not a click after the last page, and not the
         * session_start or first_visit materialized beside the first.
         *
         * An aggregate over the same frame, so it adds no sort. A session with no
         * page view has neither.
         */
        $pv_key = Context::pageViewKey( 'w' );

        $columns[] = sprintf( "MIN(CASE WHEN w.event_type = 'page_view' THEN %s END) OVER session_w"
                   . ' AS session_first_pv_key', $pv_key );
        $columns[] = sprintf( "MAX(CASE WHEN w.event_type = 'page_view' THEN %s END) OVER session_w"
                   . ' AS session_last_pv_key', $pv_key );

        /*
         * But the most recent ARRIVAL, which is a different question.
         *
         * This feeds the idle-timeout test -- "has this session gone quiet long
         * enough to call its exit final" -- and that is about wall-clock
         * recency, not about position. The sort is on event_seq, so LAST_VALUE
         * would judge a session whose latest beacon arrived late closed on an
         * earlier timestamp.
         */
        $columns[] = 'MAX(w.ts) OVER session_w AS session_last_ts';

        /*
         * WHAT DECIDES WHETHER THE SESSION WAS ENGAGED -- see IsEngagedSessionStep.
         *
         * Aggregates over the same window, so they cost no second sort. The goal
         * test leaves out goal events met by a materialized event: a goal event
         * triggered by session_start or first_visit is not the visitor engaging.
         * The trigger is goal_trigger_event_name on the goal row (GoalMarking::
         * goalEvent()); a row with none is read by its own event_type, which is
         * the shape a flagged row had before Update075.
         */
        $materialized = [];

        foreach ( \OWA\Module\Base\Classes\TrackingEventHelpers::materializedEventNames() as $name ) {

            $materialized[] = "'" . $this->db->prepare( $name ) . "'";
        }

        $not_materialized = $materialized
            ? 'COALESCE(w.goal_trigger_event_name, w.event_type) NOT IN (' . implode( ', ', $materialized ) . ')'
            : '1 = 1';

        $columns[] = 'SUM(COALESCE(w.engagement_msec, 0)) OVER session_w AS session_engagement_msec';
        $columns[] = "SUM(CASE WHEN w.event_type = 'page_view' THEN 1 ELSE 0 END) OVER session_w"
                   . ' AS session_page_views';
        $columns[] = sprintf( 'MAX(CASE WHEN w.is_goal_event = 1%s THEN 1 ELSE 0 END) OVER session_w'
                   . ' AS session_has_goal',
            ' AND ' . $not_materialized );

        /*
         * How many page views the session has had up to and including this
         * row: a page view's own position, and for any other event the page it
         * happened on (PageDepthStep). A running count over the same partition
         * and order, so it shares session_w's sort; it needs its own window
         * only because its frame ends at the current row.
         */
        $columns[] = "SUM(CASE WHEN w.event_type = 'page_view' THEN 1 ELSE 0 END) OVER session_to_row"
                   . ' AS session_page_depth';

        /*
         * The page view this row happened on, named by its position: the row
         * itself for a page view, and for any other event the latest page view
         * at or before it -- the page page_depth counts. The Context::PAGES join
         * reads that page view's neighbours through it, so every event of a
         * page carries the page's previous_page_path. The same frame as
         * session_page_depth, so no second sort; NULL before the session's
         * first page view, where page_depth has none either.
         */
        $columns[] = sprintf( "MAX(CASE WHEN w.event_type = 'page_view' THEN %s END) OVER session_to_row"
                   . ' AS session_row_pv_key', $pv_key );

        /*
         * DEVICE ORDER FIRST, arrival order second.
         *
         * `ts` is stamped at edge receipt, so sorting a session on it orders
         * events by when they ARRIVED rather than by when they happened. A
         * beacon that lands late -- the unload beacon is the standing case --
         * sorts after events that occurred after it, which puts is_exit on the
         * wrong row and mis-orders any funnel spanning it.
         *
         * event_seq is counted on the device as each event is built, so it says
         * what the sort needs and no clock can be wrong about it.
         *
         * COALESCE to 0, not to ts -- the two are not comparable scales, and a
         * fallback that mixed them would sort a microsecond timestamp above
         * every real position. 0 is below every position (they count from 1),
         * so:
         *
         *   - a session whose rows all carry a sequence sorts by it, with ts
         *     breaking ties between duplicates from two tabs;
         *   - a session from a tracker that sends no sequence has 0 on every
         *     row, so ts orders it;
         *   - a session spanning a tracker upgrade puts its un-sequenced rows
         *     first, in arrival order. Rare, bounded to one session, and the
         *     alternative -- sorting them last -- would move a real exit onto
         *     an older event.
         *
         * A goal row (GoalMarking::goalEvent()) has its trigger's event_seq
         * and ts but not the session values the registry stamps only on real
         * events (tagged_*, prior_touch_*), so it sorts after every other row
         * at that place: FIRST_VALUE reads the trigger, never the goal row.
         *
         * `id` stays the final tiebreak so the sort is deterministic: it is
         * derived from the event's own inputs, so a rebuild reaches the same
         * answer as the build before it.
         */
        return sprintf(
            'SELECT %s FROM %s w WHERE w.yyyymmdd >= %d AND w.yyyymmdd < %d%s%s '
          . 'WINDOW session_w AS (PARTITION BY w.site_id, w.visitor_id, w.session_id '
          . 'ORDER BY COALESCE(w.event_seq, 0), w.ts, COALESCE(w.is_goal_event, 0), w.id '
          . 'ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING), '
          . 'session_to_row AS (PARTITION BY w.site_id, w.visitor_id, w.session_id '
          . 'ORDER BY COALESCE(w.event_seq, 0), w.ts, COALESCE(w.is_goal_event, 0), w.id '
          . 'ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW)',
            implode( ', ', $columns ),
            $this->tables['raw'],
            (int) $from,
            (int) $to,
            $this->siteFilter( 'w' ),
            $this->spanSessions( 'w', $start, $end )
        );
    }

    /**
     * Each page view's neighbours: the page viewed before it and after it in
     * its session, keyed by the page view's position (Context::pageViewKey).
     * Every row of the page joins on that key through windowedRaw()'s
     * session_row_pv_key, so the page view and the events on its page read
     * the same neighbours.
     *
     * LAG and LEAD over the page views alone, in the session window's order: a
     * MIN or MAX over a frame running to either end of the session is
     * recomputed for every row on MySQL 8.4, where this is one sort of the page
     * views.
     *
     * has_prev and has_next say whether there IS a neighbour, apart from what
     * its path is: a page view with no path is still a page view, and must not
     * read as the session's entrance or exit.
     *
     * Joined only when a step requires Context::PAGES. Reads only the sessions
     * that have a row in the span, as windowedRaw() does.
     *
     * @param int $from  yyyymmdd, inclusive: the span's start less LOOKBACK_DAYS
     * @param int $to    yyyymmdd, exclusive: the span's end plus LOOKAHEAD_DAYS
     * @param int $start yyyymmdd, inclusive: the span's start
     * @param int $end   yyyymmdd, exclusive: the span's end
     * @return string
     */
    protected function pagesRaw( $from, $to, $start, $end ) {

        return sprintf(
            'SELECT %s AS pg_key, '
          . 'LAG(p.page_path) OVER pages_w AS prev_path, LAG(1) OVER pages_w AS has_prev, '
          . 'LEAD(p.page_path) OVER pages_w AS next_path, LEAD(1) OVER pages_w AS has_next '
          . "FROM %s p WHERE p.event_type = 'page_view' AND p.yyyymmdd >= %d AND p.yyyymmdd < %d%s%s "
          . 'WINDOW pages_w AS (PARTITION BY p.site_id, p.visitor_id, p.session_id '
          . 'ORDER BY COALESCE(p.event_seq, 0), p.ts, p.id)',
            Context::pageViewKey( 'p' ),
            $this->tables['raw'],
            (int) $from,
            (int) $to,
            $this->siteFilter( 'p' ),
            $this->spanSessions( 'p', $start, $end )
        );
    }

    /**
     * Each scroll's rank among the scrolls of its page view, deepest first,
     * keyed back to the row like windowedRaw().
     *
     * A page view can send more than one scroll: the tracker sends again,
     * deeper, when a hidden page is shown and scrolled further. The page view a
     * scroll happened on is the latest page view at or before it in the
     * session window's order, named by its position (Context::pageViewKey).
     * Rank 1 is the deepest, and among equal depths the first in that order,
     * so each page view that scrolled has exactly one.
     *
     * Over page views and scrolls only, in two steps: a running MAX finds each
     * scroll's page view, and ROW_NUMBER ranks the scrolls of each. Joined only
     * when a step requires Context::SCROLLS. Reads only the sessions that have a
     * row in the span, as windowedRaw() does.
     *
     * @param int $from  yyyymmdd, inclusive: the span's start less LOOKBACK_DAYS
     * @param int $to    yyyymmdd, exclusive: the span's end plus LOOKAHEAD_DAYS
     * @param int $start yyyymmdd, inclusive: the span's start
     * @param int $end   yyyymmdd, exclusive: the span's end
     * @return string
     */
    protected function scrollsRaw( $from, $to, $start, $end ) {

        return sprintf(
            'SELECT x.id AS sc_id, x.yyyymmdd AS sc_yyyymmdd, ROW_NUMBER() OVER '
          . '(PARTITION BY x.site_id, x.visitor_id, x.session_id, x.pv_key '
          . 'ORDER BY x.scroll_depth DESC, COALESCE(x.event_seq, 0), x.ts, x.id) AS sc_rank FROM '
          . '(SELECT p.id, p.yyyymmdd, p.site_id, p.visitor_id, p.session_id, p.event_type, p.scroll_depth, '
          . 'p.event_seq, p.ts, MAX(CASE WHEN p.event_type = \'page_view\' THEN %s END) OVER '
          . '(PARTITION BY p.site_id, p.visitor_id, p.session_id ORDER BY COALESCE(p.event_seq, 0), p.ts, p.id '
          . 'ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS pv_key '
          . "FROM %s p WHERE p.event_type IN ('page_view', 'scroll') AND p.yyyymmdd >= %d AND p.yyyymmdd < %d%s%s) x "
          . "WHERE x.event_type = 'scroll' AND x.scroll_depth IS NOT NULL",
            Context::pageViewKey( 'p' ),
            $this->tables['raw'],
            (int) $from,
            (int) $to,
            $this->siteFilter( 'p' ),
            $this->spanSessions( 'p', $start, $end )
        );
    }

    /**
     * An empty, unpartitioned copy of the cube.
     *
     * Dropped first: a run that died before its swap left one behind, holding a
     * half-built partition that must not be swapped in.
     *
     * @return bool
     */
    protected function makeStaging() {

        $this->dropWorkingTables();

        // Built fresh every run rather than kept and emptied, in the shape the
        // store taking the output's table accepts (MysqlStore::createStaging()).
        if ( ! $this->shape->createStaging( $this->tables['staging'] ) ) {

            \OWA\Core\CoreAPI::error( sprintf(
                'Cube build: could not create %s.', $this->tables['staging'] ) );

            return false;
        }

        return true;
    }

    /**
     * Each step's statement over the staging table, by column.
     *
     * @return string[]
     */
    public function afterStatements( Context $context ) {

        $out = [];

        foreach ( $this->steps as $column => $step ) {

            $sql = $step->after( $context, $this->tables['staging'] );

            if ( $sql !== null ) {

                $out[ $column ] = $sql;
            }
        }

        return $out;
    }

    /** @return void */
    protected function dropWorkingTables() {

        foreach ( [ 'staging', 'computed', 'lists' ] as $role ) {

            $this->db->query( sprintf( OWA_SQL_DROP_TABLE, $this->tables[ $role ] ) );
        }
    }

    /**
     * The instant a session must have ended before to count as closed.
     *
     * @param int $now microseconds
     * @return int microseconds
     */
    protected function closedBefore( $now ) {

        $length = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'session_length' );

        if ( $length <= 0 ) {

            $length = 1800;
        }

        return $now - ( $length * 1000000 );
    }

    /**
     * Advance last_seen for every visitor seen in the partition.
     *
     * One set-based UPDATE, and the only write a build makes outside its own
     * tables. It stores a period, so it usually changes nothing; GREATEST keeps
     * it monotonic, so rebuilding partitions out of order cannot move it back.
     *
     * UPDATE ... JOIN is MySQL's spelling of a joined update; PostgreSQL writes
     * UPDATE ... FROM. One statement behind one dialect constant when a second
     * backend exists -- there is nothing to abstract over with one.
     *
     * @param Span $span
     * @return bool
     */
    protected function advanceLastSeen( array $span ) {

        return (bool) $this->db->query( sprintf(
            'UPDATE %s v JOIN (SELECT r.visitor_id, FLOOR(MAX(r.yyyymmdd) / 100) AS period FROM %s r '
          . 'WHERE r.yyyymmdd >= %d AND r.yyyymmdd < %d%s GROUP BY r.visitor_id) seen '
          . 'ON seen.visitor_id = v.visitor_id '
          . 'SET v.last_seen = GREATEST(COALESCE(v.last_seen, 0), seen.period)',
            $this->tables['visitors'],
            $this->tables['raw'],
            (int) $span['start'],
            (int) $span['less_than'],
            $this->siteFilter( 'r' )
        ) );
    }

    /**
     * The columns this Property's registered dimensions own, in registry order.
     *
     * Read off the steps rather than the registry a second time, so a
     * registration the constructor skipped cannot reappear in the INSERT's
     * column list with no expression behind it.
     *
     * @return string[]
     */
    protected function dimensionColumns() {

        return array_values( array_diff(
            array_keys( $this->steps ), $this->derivedColumns() ) );
    }

    /** @return string[] owa_event_raw's columns, in declaration order */
    protected function rawColumns() {

        return \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getColumns();
    }

    /**
     * The raw columns a build copies onto the cube: raw's, less any the cube
     * does not carry -- created_at, which is ingest provenance (EventRaw).
     *
     * Not rawColumns(), which stays raw's whole list: a step may still READ a
     * raw column the cube does not keep.
     *
     * @return string[]
     */
    protected function copiedColumns() {

        return array_values( array_intersect(
            $this->rawColumns(),
            \OWA\Core\CoreAPI::entityFactory( 'base.event' )->getColumns() ) );
    }

    /**
     * The columns the cube adds, in declaration order.
     *
     * Derived by difference rather than listed, so a column added to either
     * entity cannot leave this out of step with them.
     *
     * @return string[]
     */
    protected function derivedColumns() {

        return array_values( array_diff(
            \OWA\Core\CoreAPI::entityFactory( 'base.event' )->getColumns(),
            $this->rawColumns() ) );
    }

    /**
     * Why staging must not be swapped in, or null when it may be.
     *
     * A build enriches; it does not create or drop. A raw row missing from
     * staging means a predicate excluded it, and swapping that in would
     * publish it. (A join multiplying a row fails the build statement itself,
     * on staging's primary key.)
     *
     * Except a row that reached raw during the build. log.php writes while a
     * build runs, so a row committed after the build statement read raw is
     * counted here and rightly absent from staging. That is not a fault: the
     * next run builds it in, because isCurrent() sees its created_at. A raw
     * row missing that was stamped before the build began is one.
     *
     * @param Span $span
     * @param int   $built    rows in staging
     * @param int   $built_at microseconds, when this build began
     * @return string|null
     */
    protected function refusal( array $span, $built, $built_at ) {

        if ( $built === $this->countRaw( $span ) ) {

            return null;
        }

        /*
         * One statement, so what it says of raw is one moment of it: raw's
         * rows, those not in staging, and those of them that were there
         * before the build began.
         */
        $raw = $this->db->get_row( sprintf(
            'SELECT COUNT(*) AS n, COALESCE(SUM(s.id IS NULL), 0) AS missing,'
          . ' COALESCE(SUM(s.id IS NULL AND (r.created_at IS NULL OR r.created_at < %d)), 0) AS missed'
          . ' FROM %s r LEFT JOIN %s s ON s.id = r.id AND s.yyyymmdd = r.yyyymmdd'
          . ' WHERE r.yyyymmdd >= %d AND r.yyyymmdd < %d%s',
            (int) $built_at - self::ARRIVAL_MARGIN, $this->tables['raw'], $this->tables['staging'],
            (int) $span['start'], (int) $span['less_than'], $this->siteFilter( 'r' ) ) );

        $expected = is_array( $raw ) ? (int) $raw['n'] : 0;
        $missing  = is_array( $raw ) ? (int) $raw['missing'] : 0;
        $missed   = is_array( $raw ) ? (int) $raw['missed'] : 0;

        // Staging holding a row raw does not, or one there before the build left out.
        if ( $built !== $expected - $missing || $missed > 0 ) {

            return sprintf( 'built %d rows from %d raw rows', $built, $expected );
        }

        \OWA\Core\CoreAPI::info( sprintf(
            'Cube build: %s: %d %s raw during the build; the next run builds %s in.',
            $span['name'], $missing, \OWA\Core\Lib::plural( $missing, 'row reached', 'rows reached' ), \OWA\Core\Lib::plural( $missing, 'it', 'them' ) ) );

        return null;
    }

    /**
     * @param  Span $span
     * @return int raw rows the partition should hold
     */
    protected function countRaw( array $span ) {

        return $this->count( $this->tables['raw'] . ' r', sprintf(
            'WHERE r.yyyymmdd >= %d AND r.yyyymmdd < %d%s',
            (int) $span['start'], (int) $span['less_than'],
            $this->siteFilter( 'r' ) ) );
    }

    /**
     * @param string $table
     * @param string $where
     * @return int
     */
    protected function count( $table, $where ) {

        $row = $this->db->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s %s', $table, $where ) );

        return $row ? (int) $row['n'] : 0;
    }
}
