<?php
namespace OWA\Module\Base\Controller;

/**
 * One report describing the whole instance: `php cli.php cmd=instance-info`.
 *
 * WHY THIS EXISTS. Everything it reports can be found out otherwise, but only
 * with several commands, SQL queries and knowing which settings to read, and
 * the things that fail QUIETLY are the things nobody goes looking for. A stale user-agent database does
 * not error, it misattributes. An un-run scheduler does not error, it does
 * nothing. Retention that was never configured does not error, it accumulates.
 *
 * WHAT IT IS NOT. It changes nothing and it is safe to run on a live instance
 * at any time. Every query here is a count or a metadata read.
 *
 * It exits 0 whether or not it finds problems, because it is an INFO command
 * and its name says so. Pass `strict=1` to exit non-zero when anything is in a
 * FAIL state, which is what makes it usable from monitoring.
 *
 * @phpstan-import-type Row from \OWA\Core\Db
 * @phpstan-import-type JobRegistration from \OWA\Core\Module
 */
class InstanceInfoCli extends \OWA\Core\Controller\Cli {

    /** See \OWA\Core\Controller\Cli::serverRoles(). A diagnostic: every server can report on itself. */
    public static function serverRoles() {

        return \OWA\Core\ServerRole::ALL;
    }

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Prints one read-only report on the whole installation: versions, scheduler, retention, partitions and the other things that fail without an error. Exits 0 whatever it finds unless strict=1.',
            'arguments'   => [
                '--strict' => [
                    'type'        => 'flag',
                    'description' => 'Exit non-zero when anything is in a FAIL state, for monitoring.',
                ],
                '--no-color' => [
                    'type'        => 'flag',
                    'description' => 'Plain output with no colour. Also off when NO_COLOR is set.',
                ],
            ],
        ];
    }

    /** Status ranks, worst last -- the summary reports the worst seen. */
    const OK   = 'ok';
    const WARN = 'warn';
    const FAIL = 'fail';

    /**
     * Column at which values line up. Wide enough for the longest label used,
     * which is an indented owa_commerce_transaction_fact.
     */
    const LABEL_WIDTH = 32;

    /** @var bool */
    private $colour = false;

    /** @var array<string,int> */
    private $tally = [ self::OK => 0, self::WARN => 0, self::FAIL => 0 ];

    public function __construct( $params ) {

        /*
         * The same gate the other administrative CLI commands use. It reports
         * configuration, module state and row counts, which is administrator
         * information even though it changes nothing.
         */
        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        $this->colour = $this->useColour();

        $lines = [];

        // A server without a database (a collector) reports what it has.
        $database = \OWA\Core\ServerRole::current()->hasDatabase();

        $lines = array_merge( $lines, $this->heading() );
        $lines = array_merge( $lines, $this->section( 'Environment',  $this->environment() ) );
        $lines = array_merge( $lines, $this->section( 'Modules',      $this->modules() ) );

        if ( $database ) {

            $lines = array_merge( $lines, $this->section( 'Schema',       $this->schema() ) );
            $lines = array_merge( $lines, $this->section( 'Scheduler',    $this->scheduler() ) );
            $lines = array_merge( $lines, $this->section( 'Fact tables',  $this->factTables() ) );
            $lines = array_merge( $lines, $this->section( 'Freshness',    $this->freshness() ) );
        }

        $lines = array_merge( $lines, $this->section( 'Tracker ingest', $this->queue() ) );

        if ( $database ) {

            $lines = array_merge( $lines, $this->section( 'Settings',     $this->settings() ) );
            $lines = array_merge( $lines, $this->section( 'Contents',     $this->contents() ) );
        }

        $lines = array_merge( $lines, $this->summary() );

        $this->write( $lines );

        if ( $this->param( 'strict' ) && $this->tally[ self::FAIL ] ) {

            return $this->fail( sprintf( '%d check%s failed.', $this->tally[ self::FAIL ], $this->tally[ self::FAIL ] === 1 ? '' : 's' ) );
        }
    }

    // ---------------------------------------------------------------- sections

    /**
     * Who this instance is. No status marks: these are facts, not judgements.
     *
     * @return list<string> report lines
     */
    private function heading() {

        $url  = \OWA\Core\CoreAPI::getSetting( 'base', 'public_url' ) ?: '(no public url set)';
        $role = \OWA\Core\ServerRole::current();

        $rows = [
            $this->fact( 'Version',   \OWA\Core\Env::version() ),
            $this->fact( 'Location',  \OWA\Core\Env::root() . '/' ),
            $this->fact( 'Server role', sprintf( '%s (serves %s)', $role->name(), implode( ', ', $role->requestTypes() ) ) ),
            $this->fact( 'Public URL', $url ),
            $this->fact( 'Database',  $role->hasDatabase() ? $this->databaseName() : '(none: this role has no database)' ),
            $this->fact( 'PHP',       phpversion() . ' (' . PHP_OS . ')' ),
            $this->fact( 'Timezone',  $this->timezone() ),
            $this->fact( 'Reported',  date( 'Y-m-d H:i:s' ) ),
        ];

        return array_merge(
            [ '', $this->bold( 'Open Web Analytics -- instance info' ), '' ],
            $rows );
    }

    /**
     * The same questions the installer asks, from the same definition.
     *
     * @return list<string> report lines
     */
    private function environment() {

        $rows = [];

        foreach ( \OWA\Module\Base\Classes\EnvironmentCheck::all(
                      \OWA\Core\CoreAPI::getSetting( 'base', 'config_file' ) ) as $check ) {

            $rows[] = $this->row(
                $check['passed'] ? self::OK : self::FAIL,
                $check['name'], $check['value'], $check['msg'] );
        }

        // The error log has to stay writable by BOTH the web user and whoever
        // runs the CLI. When it is not, a notice becomes a fatal, because a log
        // write that cannot open its file raises.
        $log = \OWA\Core\CoreAPI::getSetting( 'base', 'error_log_file' );

        if ( $log ) {

            $exists   = file_exists( $log );
            $writable = $exists ? is_writable( $log ) : is_writable( dirname( $log ) );

            $rows[] = $this->row(
                $writable ? self::OK : self::FAIL,
                'Error log',
                $exists ? ( $writable ? 'writable' : 'NOT writable' ) : 'not created yet',
                'Make ' . $log . ' writable by both the web server user and the CLI user '
              . '(0664). A log write that cannot open its file turns a notice into a fatal.' );
        }

        return $rows;
    }

    /**
     * Which modules are switched on, and which are merely present.
     *
     * An inactive module is the answer to "why is geolocation not working" more
     * often than any setting is: it is on disk, it looks installed, and it is
     * simply switched off. Being active is not a pass or a fail, so these carry
     * no status mark -- they are inventory.
     *
     * @return list<string> report lines
     */
    private function modules() {

        $rows = [];

        $active  = (array) \OWA\Core\CoreAPI::getActiveModules();
        $present = (array) \OWA\Core\CoreAPI::getPresentModules();

        $rows[] = $this->fact( 'Active',
            $active ? implode( ', ', $active ) : 'none' );

        $inactive = [];

        foreach ( $present as $dir ) {

            $is_active = false;

            foreach ( $active as $name ) {

                if ( \OWA\Core\Lib::moduleDirName( $name ) === $dir ) {

                    $is_active = true;
                    break;
                }
            }

            if ( ! $is_active ) {

                $inactive[] = $dir;
            }
        }

        $rows[] = $this->fact( 'Present but inactive',
            $inactive ? implode( ', ', $inactive ) : 'none' );

        return $rows;
    }

    /**
     * Whether each active module's schema is current.
     *
     * Separate from the module list because it is a different question with a
     * different answer type: which modules exist is inventory, whether their
     * tables match the code is a health check that stops the scheduler dead
     * when it fails.
     *
     * @return list<string> report lines
     */
    private function schema() {

        $rows = [];

        $pending = (bool) \OWA\Core\CoreAPI::isUpdateRequired();

        /*
         * Ask each ACTIVE module, and name the ones that are behind. A single
         * "updates required" flag says an upgrade is needed but not by what, and
         * on an instance with several modules that is the question.
         */
        $behind = (array) \OWA\Core\CoreAPI::getModulesNeedingUpdates();

        foreach ( (array) \OWA\Core\CoreAPI::getActiveModules() as $name ) {

            $current = ! in_array( $name, $behind, true );

            /*
             * The STORED version, which is not the same question as the one the
             * verdict beside it answers. Module::getSchemaVersion() reads an
             * absent value as 1 for a module with no tables, so a module that
             * was never installed reads as current; printing the raw setting
             * instead rendered "(schema )".
             * Both are reported, because the gap between them IS the finding.
             */
            $stored = \OWA\Core\CoreAPI::getSetting( $name, 'schema_version' );

            $rows[] = $this->row(
                $current ? self::OK : self::FAIL,
                $name,
                sprintf( '%s (schema %s)',
                    $current ? 'up to date' : 'UPDATE REQUIRED',
                    $stored ? (string) $stored : 'not recorded' ),
                "Run 'php cli.php cmd=core-update-schema'. Until you do, the job scheduler "
              . 'refuses every job.' );

            /*
             * Active, but never installed.
             *
             * EVERY module records a version on its first activation, with or
             * without tables: install() writes one whenever none is recorded and
             * every table is new, and for a module with no entities the table
             * loop never runs, so that is trivially true (Core\Module::install).
             * activate() alone writes nothing.
             *
             * So an active module with no version is an anomaly whatever it
             * owns, and gets the same warning either way. Splitting it by
             * whether the module has tables said that a schemaless one was
             * expected to be missing a version, which is not what install()
             * does.
             */
            $module = \OWA\Core\CoreAPI::serviceSingleton()->getModule( $name );

            if ( ! $stored && $module instanceof \OWA\Core\Module && $module->hasUnknownSchemaState() ) {

                $rows[] = $this->row( self::FAIL, '  ' . $name, 'tables, but no recorded schema version',
                    \OWA\Core\Module::unknownStateMessage( $name ) );

            } elseif ( ! $stored ) {

                $rows[] = $this->row( self::WARN, '  ' . $name,
                    'active, but never installed',
                    sprintf( 'No schema version was recorded, so this module was activated '
                           . 'without being installed and its tables may never have been '
                           . "created. Run 'php cli.php cmd=activate module=%s' to install "
                           . 'it properly -- that calls install(), not activate(), and is '
                           . 'safe to run on an installed module.',
                             $name ) );
            }
        }

        if ( ! $rows ) {

            $rows[] = $this->row(
                $pending ? self::FAIL : self::OK,
                'Modules',
                $pending ? 'UPDATE REQUIRED' : 'up to date',
                "Run 'php cli.php cmd=core-update-schema'." );
        }

        return $rows;
    }

    /**
     * Nothing periodic happens without the cron entry, and nothing says so.
     *
     * @return list<string> report lines
     */
    private function scheduler() {

        $rows = [];

        $role = \OWA\Core\ServerRole::current();

        $rows[] = $this->fact( 'Runs here', $role->runsScheduler()
            ? 'yes'
            : sprintf( 'no (role %s): the full server runs the jobs', $role->name() ) );

        $problem = \OWA\Module\Base\Classes\SchedulerHealth::problem();

        $rows[] = $this->row(
            $problem ? self::FAIL : self::OK,
            'Cron entry',
            $problem ? 'not running' : 'running',
            'Add this line to the crontab of the user that owns the OWA files:  '
          . \OWA\Module\Base\Classes\SchedulerHealth::cronLine() );

        $rows[] = $this->autoUpdates();

        $jobs  = $this->registeredJobs();
        $state = $this->jobState();

        $rows[] = $this->fact( 'Jobs registered', (string) count( $jobs ) );

        foreach ( $jobs as $name => $job ) {

            $row = isset( $state[ $name ] ) ? $state[ $name ] : null;

            if ( ! $row ) {

                $rows[] = $this->row( self::WARN, '  ' . $name, 'never run',
                    'The dispatcher has not reached this job yet.' );

                continue;
            }

            $failures = (int) ( $row['failure_count'] ?? 0 );
            $last     = (int) ( $row['last_run_at'] ?? 0 );

            $rows[] = $this->row(
                $failures ? self::WARN : self::OK,
                '  ' . $name,
                sprintf( '%s, last run %s%s',
                    (string) ( $row['last_status'] ?? 'unknown' ),
                    $last ? date( 'Y-m-d H:i', $last ) : 'never',
                    $failures ? sprintf( ', %d failure%s', $failures, $failures === 1 ? '' : 's' ) : '' ),
                "See 'php cli.php cmd=schedule-status' for the detail." );
        }

        return $rows;
    }

    /**
     * Whether automatic updates run. A checkout above OWA is a warning: it may
     * be a site's repository that ignores OWA, which the setting is for.
     *
     * @param  string|null $root           the OWA directory; null is this one
     * @param  bool|null   $ignore_parents null reads auto_update_ignore_parent_vcs
     * @return string report line
     */
    private function autoUpdates( $root = null, $ignore_parents = null ) {

        $root     = $root ?? \OWA\Core\Env::root();
        $checkout = \OWA\Module\Base\Classes\AutoUpdate\Vcs::blocking( $root, $ignore_parents );

        if ( $checkout !== null && \OWA\Module\Base\Classes\AutoUpdate\Vcs::checkout( $root, false ) === null ) {

            return $this->row( self::WARN, 'Automatic updates',
                sprintf( 'never: a directory above OWA is a version control checkout (%s)', $checkout ),
                'If that repository ignores the OWA directory, define OWA_AUTO_UPDATE_IGNORE_PARENT_VCS as true in owa-config.php.' );
        }

        if ( $checkout !== null ) {

            return $this->fact( 'Automatic updates', sprintf( 'never: OWA runs from a version control checkout (%s)', $checkout ) );
        }

        return $this->fact( 'Automatic updates', \OWA\Core\CoreAPI::getSetting( 'base', 'auto_update' ) ? 'on' : 'off (the auto_update setting)' );
    }

    /**
     * Partitioning, and whether anything ever deletes.
     *
     * @return list<string> report lines
     */
    private function factTables() {

        $rows   = [];
        $counts = $this->partitionCounts();

        if ( $counts === null ) {

            return [ $this->row( self::WARN, 'Partitioning', 'could not be read',
                $this->partitionsUnreadableReason() ) ];
        }

        $partitioned = count( array_filter( $counts ) );
        $total       = count( $counts );

        $rows[] = $this->row(
            $partitioned ? self::OK : self::WARN,
            'Partitioned tables',
            sprintf( '%d of %d', $partitioned, $total ),
            'An install or upgrade creates these tables partitioned.' );

        foreach ( $counts as $table => $n ) {

            $rows[] = $this->fact( '  ' . $table,
                $n ? sprintf( '%d partition%s', $n, $n === 1 ? '' : 's' ) : 'not partitioned' );
        }

        /*
         * Retention is opt-in and silent. rotate-partitions EXTENDS the tables
         * and merges old periods; it deletes nothing unless raw_retention_months
         * is set. An instance that wanted a retention window and never set one
         * looks identical to an instance that wanted to keep everything.
         */
        $keep = \OWA\Module\Base\Classes\Retention::rawMonths();

        $rows[] = $this->row(
            $keep ? self::OK : self::WARN,
            'Retention',
            $keep ? sprintf( 'keeping %d month%s of event data', $keep, $keep === 1 ? '' : 's' ) : 'unlimited (nothing is deleted)',
            'Not an error, and a reasonable default -- but it is a choice. Set it on the '
          . 'Data Retention settings page.' );

        return $rows;
    }

    /**
     * The user-agent patterns the parser uses (Browscap::regexesFile()) and
     * the GeoIP database.
     *
     * @param  string|null $data_dir a test's; else the installation's
     * @return list<string> report lines
     */
    private function freshness( $data_dir = null ) {

        $rows = [];

        $file = \OWA\Module\Base\Classes\Browscap::regexesFile( $data_dir );

        if ( $file !== null ) {

            $rows[] = $this->row( self::OK, 'User-agent patterns',
                sprintf( '%s, updated %s', $file, date( 'Y-m-d', filemtime( $file ) ) ) );

        } else {

            $rows[] = $this->row( self::OK, 'User-agent patterns', 'the copy that ships with this release' );
        }

        $geo = $this->geoipStatus();

        if ( $geo ) {

            $rows[] = $geo;
        }

        return $rows;
    }

    /**
     * The tracker-ingest intake: a queue that stops draining
     * accumulates in silence, and a dead letter is a beacon not yet in a
     * report.
     *
     * @return list<string> report lines
     */
    private function queue() {

        try {

            $intake   = \OWA\Module\Base\Classes\TrackerIngest::queue();
            $main     = $intake->stats();
            $dlq      = $intake->deadLetterQueue() ? $intake->deadLetterQueue()->stats() : null;
            $fallback = \OWA\Module\Base\Classes\TrackerIngest::fallback();
            $kept     = $fallback ? $fallback->stats() : null;

        } catch ( \Throwable $t ) {

            return [ $this->row( self::WARN, 'Tracker ingest', 'unavailable', $t->getMessage() ) ];
        }

        $rows   = [];
        $rows[] = $this->fact( 'Queue type', \OWA\Module\Base\Classes\TrackerIngest::backend() );
        $rows[] = $this->fact( 'Queueing', \OWA\Module\Base\Classes\TrackerIngest::isQueued() ? 'on' : 'off (direct; failed writes retried)' );

        $behind = $main['oldest_age'] !== null && $main['oldest_age'] > 600;

        if ( $main['messages'] === null ) {

            $rows[] = $this->row( self::FAIL, 'Waiting', 'unknown',
                'The queue could not be read' . ( ! empty( $main['error'] ) ? ': ' . $main['error'] : '' )
                . ". Nothing is drained until it can: 'php cli.php cmd=drain-tracker-ingest' shows the error." );

        } else {

            $rows[] = $this->row( $behind ? self::WARN : self::OK,
                'Waiting', (string) $main['messages'],
                "The oldest has waited over ten minutes: check 'php cli.php cmd=schedule-status' for drain-tracker-ingest." );
        }

        if ( $kept ) {

            $rows[] = $this->row( $kept['messages'] ? self::WARN : self::OK,
                'Kept in the file queue', (string) (int) $kept['messages'],
                'Beacons the queue did not take. drain-tracker-ingest forwards them once it answers.' );
        }

        if ( $dlq ) {

            $rows[] = $this->row( $dlq['messages'] ? self::WARN : self::OK,
                'Dead letters', $dlq['messages'] === null ? 'unknown' : (string) $dlq['messages'],
                "Fix the cause, then 'php cli.php cmd=tracker-ingest-replay'." );
        }

        return $rows;
    }

    /**
     * The settings registry, and the mistakes in it that fail silently.
     *
     * Every problem here has the same shape: something LOOKS configured and is
     * not. A stored value for a setting nobody declared is loaded and then
     * ignored, so an administrator who saved it sees the code default and no
     * error. A fieldset naming an unregistered setting renders an empty row; one
     * naming a static setting renders a form whose save writes nothing. None of
     * these raise, and none of them are visible from the screens themselves --
     * which is the argument for reporting them somewhere an operator looks.
     *
     * The counts above them are the other half: what boot costs. Eager keys are
     * the ones fetched on every request, and a module that has not declared has
     * ALL of its rows fetched, because nothing says which ones it needs.
     *
     * @return list<string> report lines
     */
    private function settings() {

        $c = \OWA\Core\CoreAPI::configSingleton();

        if ( ! method_exists( $c, 'ignoredRows' ) ) {

            return [];
        }

        $rows = [];

        $declared = (array) $c->declaredModules();
        $fields   = (array) $c->registeredFields();

        $eager = 0;

        foreach ( (array) $c->eagerSettings() as $keys ) {

            $eager += count( (array) $keys );
        }

        $rows[] = $this->fact( 'Declared',
            sprintf( '%d setting%s across %d module%s',
                count( $fields ), \OWA\Core\Lib::plural( count( $fields ), '', 's' ), count( $declared ), \OWA\Core\Lib::plural( count( $declared ), '', 's' ) ) );

        $rows[] = $this->fact( 'Fetched at boot', sprintf( '%d', $eager ) );

        /*
         * Not a fault. It is the compatibility clause working as intended, and
         * a third-party module is entitled to rely on it -- but it is also the
         * only way to know which modules still are, and the clause is going to
         * be removed.
         */
        $undeclared = (array) $c->undeclaredModules();

        $rows[] = $this->row(
            $undeclared ? self::WARN : self::OK,
            'Modules declaring',
            $undeclared
                ? sprintf( 'all but %s', implode( ', ', $undeclared ) )
                : 'all of them',
            'Those modules store settings but ship no settings.php, so every row they own '
          . 'is loaded at boot. That fallback is temporary: when it is removed their '
          . 'stored values will revert to code defaults. Declare their settings in '
          . 'modules/<Module>/settings.php.' );

        foreach ( (array) $c->ignoredRows() as $problem ) {

            $rows[] = $this->row( self::WARN, '  stored', $problem['problem'],
                sprintf( 'The row is in the database and the value is not used. Remove it with '
                  . 'php cli.php cmd=settings-unset setting=%s.%s, or declare the setting storable.',
                    $problem['module'], $problem['name'] ) );
        }

        foreach ( (array) $c->fieldSetProblems() as $problem ) {

            $rows[] = $this->row( self::FAIL, '  fieldset', $problem,
                'The settings screen builds from the registry, so this field renders as an '
              . 'empty row or as a control whose save does nothing.' );
        }

        return $rows;
    }

    /**
     * What the instance actually holds.
     *
     * @return list<string> report lines
     */
    private function contents() {

        $rows = [];

        foreach ( [
            'Organizations' => 'base.organization',
            'Properties'    => 'base.property',
            'Sites'         => 'base.site',
            'Users'         => 'base.user',
        ] as $label => $entity ) {

            $n = null;

            try {

                $e = \OWA\Core\CoreAPI::entityFactory( $entity );
                $n = $this->countOf( sprintf( 'SELECT COUNT(*) AS n FROM %s', $e->getTableName() ) );

            } catch ( \Throwable $e ) {

                $n = null;
            }

            $rows[] = $this->fact( $label, $n === null ? 'not available' : (string) $n );
        }

        return $rows;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Why partition metadata could not be read: the database server's version
     * when the installer would refuse it (DatabaseRequirement), else that the
     * query failed.
     *
     * @return string
     */
    private function partitionsUnreadableReason() {

        try {

            $problem = \OWA\Module\Base\Classes\DatabaseRequirement::problem();

        } catch ( \Throwable $e ) {

            $problem = null;
        }

        return $problem ?: 'The partition list could not be read. The database error is in '
          . 'OWA\'s error log.';
    }

    /**
     * Partition count per fact table, or null when the metadata is unreadable.
     *
     * Through the dialect's listPartitions() rather than a query written here:
     * schema introspection is backend-specific, and a spelling that only works
     * on MySQL would be invisible until someone ran OWA on something else.
     *
     * @return array<string,int>|null
     */
    private function partitionCounts() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        // A backend with no partitioning at all is a fact about the backend,
        // not a fault in this instance -- say so rather than guessing zero.
        if ( ! is_object( $db ) || ! method_exists( $db, 'listPartitions' ) ) {

            return null;
        }

        // v2's partitioned tables: the raw store and one cube per Property.
        $tables = array_merge(
            [ \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName() ],
            array_values( \OWA\Module\Base\Classes\Cube\Cubes::existing() ) );

        $counts = [];

        foreach ( $tables as $table ) {

            try {

                $parts = $db->listPartitions( $table );

            } catch ( \Throwable $ex ) {

                return null;
            }

            $counts[ $table ] = count( (array) $parts );
        }

        return $counts;
    }

    /**
     * The GeoIP database, when the module that uses it is active.
     *
     * @return string|null a report line; null when the module is not active
     */
    private function geoipStatus() {

        if ( ! \OWA\Core\CoreAPI::getSetting( 'maxmind_geoip', 'is_active' ) ) {

            return null;
        }

        $file = \OWA\Module\MaxmindGeoip\Classes\Maxmind::dbFile();

        if ( ! file_exists( $file ) ) {

            return $this->row( self::WARN, 'GeoIP database', 'not downloaded',
                "Run 'php cli.php cmd=geoip-update-db'. Needs a MaxMind licence key." );
        }

        $age = (int) floor( ( time() - filemtime( $file ) ) / 86400 );

        return $this->row(
            $age > 60 ? self::WARN : self::OK,
            'GeoIP database',
            sprintf( 'updated %s (%d day%s ago)', date( 'Y-m-d', filemtime( $file ) ), $age, $age === 1 ? '' : 's' ),
            "Run 'php cli.php cmd=geoip-update-db'. A stale database does not fail; it "
          . 'answers, and the reports look normal.' );
    }

    /**
     * The jobs the scheduler knows about.
     *
     * Through the service rather than the raw setting: a job can be registered
     * by a module as well as declared in owa-config.php, and reading the setting
     * alone reports zero jobs on an instance that is running several.
     *
     * @return array<string, JobRegistration>
     */
    private function registeredJobs() {

        try {

            $s = \OWA\Core\CoreAPI::serviceSingleton();
            $s->loadCliCommands();
            $s->loadJobs();

            return (array) $s->getJobs();

        } catch ( \Throwable $e ) {

            return [];
        }
    }

    /**
     * Scheduler state rows, keyed by job name.
     *
     * @return array<string, Row> job name => its owa_scheduled_job row
     */
    private function jobState() {

        $out = [];

        try {

            $e = \OWA\Core\CoreAPI::entityFactory( 'base.scheduled_job' );
            $db = \OWA\Core\CoreAPI::dbSingleton();
            $rows = $db->get_results( sprintf( 'SELECT * FROM %s', $e->getTableName() ) );

            foreach ( (array) $rows as $row ) {

                $out[ (string) $row['job_name'] ] = $row;
            }

        } catch ( \Throwable $ex ) {

            return [];
        }

        return $out;
    }

    /**
     * A single numeric answer, or null when the query could not run.
     *
     * Db::query() swallows errors and returns falsy, so "0" and "the table is
     * not there" are the same value unless they are told apart here.
     *
     * @param  string $sql
     * @return int|null
     */
    private function countOf( $sql ) {

        try {

            $db  = \OWA\Core\CoreAPI::dbSingleton();
            $row = $db->get_row( $sql );

        } catch ( \Throwable $e ) {

            return null;
        }

        if ( ! is_array( $row ) || ! array_key_exists( 'n', $row ) || $row['n'] === null ) {

            return null;
        }

        return (int) $row['n'];
    }

    /**
     * @return string
     */
    private function databaseName() {

        $name = \OWA\Core\CoreAPI::getSetting( 'base', 'db_name' );
        $host = \OWA\Core\CoreAPI::getSetting( 'base', 'db_host' );

        return $name ? $name . ( $host ? ' @ ' . $host : '' ) : '(not configured)';
    }

    /**
     * @return string
     */
    private function timezone() {

        return \OWA\Core\CoreAPI::getSetting( 'base', 'timezone' ) ?: date_default_timezone_get();
    }

    // ------------------------------------------------------------- formatting

    /**
     * A row with a status mark, counted towards the summary.
     *
     * @param  string $status OK, WARN or FAIL
     * @param  string $label
     * @param  string $value
     * @param  string $remedy
     * @return string
     */
    private function row( $status, $label, $value, $remedy = '' ) {

        $this->tally[ $status ]++;

        $line = sprintf( '  %s  %s%s',
            $this->mark( $status ),
            $this->pad( $label ),
            $this->paint( $value, $status ) );

        if ( $status !== self::OK && $remedy ) {

            // Under the value, indented past the mark, so the eye can skip it.
            $line .= PHP_EOL . '        ' . $this->dim( $this->wrap( $remedy, 8 ) );
        }

        return $line;
    }

    /**
     * A row with no judgement attached -- a number or a name.
     *
     * @param  string     $label
     * @param  string|int $value
     * @return string
     */
    private function fact( $label, $value ) {

        return sprintf( '     %s%s', $this->pad( $label ), $value );
    }

    /**
     * @param  string       $title
     * @param  list<string> $rows
     * @return list<string> nothing for a section with no rows
     */
    private function section( $title, $rows ) {

        if ( ! $rows ) {

            return [];
        }

        return array_merge( [ '', $this->bold( strtoupper( $title ) ) ], $rows );
    }

    /**
     * @return list<string> report lines
     */
    private function summary() {

        $bad  = $this->tally[ self::FAIL ];
        $warn = $this->tally[ self::WARN ];

        if ( $bad ) {

            $verdict = $this->paint( sprintf( $bad === 1 ? '%d problem needs fixing' : '%d problems need fixing', $bad ), self::FAIL );

        } elseif ( $warn ) {

            $verdict = $this->paint( sprintf( '%d thing%s worth a look', $warn, $warn === 1 ? '' : 's' ), self::WARN );

        } else {

            $verdict = $this->paint( 'Everything checks out', self::OK );
        }

        return [
            '',
            str_repeat( '-', 64 ),
            sprintf( '  %s   (%d ok, %d warning%s, %d failure%s)',
                $verdict, $this->tally[ self::OK ], $warn, $warn === 1 ? '' : 's', $bad, $bad === 1 ? '' : 's' ),
            '',
        ];
    }

    /**
     * @param  string $label
     * @return string
     */
    private function pad( $label ) {

        $width = self::LABEL_WIDTH;

        return $label . str_repeat( ' ', max( 1, $width - strlen( $label ) ) );
    }

    /**
     * Wrap a remedy so a long one does not run off the terminal.
     *
     * @param  string $text
     * @param  int    $indent
     * @return string
     */
    private function wrap( $text, $indent ) {

        return str_replace( "\n", PHP_EOL . str_repeat( ' ', $indent ),
            wordwrap( $text, 72 - $indent, "\n", false ) );
    }

    /**
     * @param  string $status OK, WARN or FAIL
     * @return string
     */
    private function mark( $status ) {

        $glyphs = [ self::OK => '+', self::WARN => '!', self::FAIL => 'x' ];

        return $this->paint( $glyphs[ $status ], $status );
    }

    /**
     * Colour, but only when a person is looking at it.
     *
     * Piped or redirected output gets none: escape codes in a log file or a
     * monitoring check are noise that the reader cannot turn off.
     *
     * @return bool
     */
    private function useColour() {

        if ( $this->param( 'no-color' ) || getenv( 'NO_COLOR' ) !== false ) {

            return false;
        }

        if ( ! defined( 'STDOUT' ) ) {

            return false;
        }

        return function_exists( 'stream_isatty' ) ? @stream_isatty( STDOUT ) : false;
    }

    /**
     * @param  string $text
     * @param  string $status OK, WARN or FAIL
     * @return string
     */
    private function paint( $text, $status ) {

        if ( ! $this->colour ) {

            return $text;
        }

        $codes = [ self::OK => '0;32', self::WARN => '0;33', self::FAIL => '0;31' ];

        return "\033[" . $codes[ $status ] . 'm' . $text . "\033[0m";
    }

    /**
     * @param  string $text
     * @return string
     */
    private function bold( $text ) {

        return $this->colour ? "\033[1m" . $text . "\033[0m" : $text;
    }

    /**
     * @param  string $text
     * @return string
     */
    private function dim( $text ) {

        return $this->colour ? "\033[2m" . $text . "\033[0m" : $text;
    }
}
