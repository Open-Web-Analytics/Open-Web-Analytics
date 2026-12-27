<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * Where one Property's cube lives, and what a build and the cube's status
 * screens need from it.
 *
 * THE BUILD STAYS IN THE DATABASE OWA RUNS ON. Each batch of days (Batches)
 * is built there once, whichever stores the Property is kept in, into a build
 * output (BuildOutput). Each store then loads it in its own job
 * (cmd=storage-reporting-load), the way it does that natively: load() takes the output
 * and makes it those days' contents. MysqlStore exchanges partitions; a
 * column store loads the files and replaces the range.
 *
 * The build knows nothing of how a store lays out its rows. A span is a range
 * of days, {name, start, less_than} with yyyymmdd bounds, and a store takes
 * any span it is given.
 *
 * Cubes::store() names the store for a Property.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
interface Store {

    /** load() succeeded. */
    const REPLACED = '';

    /** load() gave up because a report was reading the cube; the next run retries. */
    const BUSY = 'busy';

    /** load() kept the rows, to publish with the rest of what holds them (finish()). */
    const HELD = 'held';

    /**
     * The Property whose cube this is. Cubes::store() uses a store only for
     * the Property it says.
     *
     * @return string
     */
    public function propertyId();

    /**
     * The cube's name: in messages, and in the FROM of a read run on reader().
     *
     * @return string
     */
    public function table();

    /**
     * The connection a read of this cube runs on: report queries, funnels,
     * the overlay's page lookup, and the counts the CLI prints.
     *
     * Reads only. A load writes through load(), and
     * the tables it reads from stay on the installation's own connection.
     *
     * @return \OWA\Core\Db
     */
    public function reader();

    /** @return bool */
    public function exists();

    /**
     * Create the cube, with spans covering its lead.
     *
     * @return bool
     */
    public function create();

    /**
     * Why load() cannot publish an output, or '' when it can.
     *
     * @return string a sentence naming the cube, such as "owa_event_1 is not partitioned, ..."
     */
    public function replaceRefusal();

    /**
     * How the store lays out the days it holds, oldest first, without any
     * catch-all: MySQL's partitions; the build's batches for a store with
     * no layout of its own.
     *
     * @return list<Span>
     */
    public function spans();

    /**
     * Spans back to $day, adding only what is missing.
     *
     * @param int $day yyyymmdd
     * @return array{added: list<string>, start: string|null, covered: bool}
     */
    public function coverFrom( $day );

    /**
     * When the oldest build of a span's days ran, or null when it holds no row.
     *
     * @param Span $span
     * @return int|null microseconds
     */
    public function builtAt( array $span );

    /**
     * Whether a span holds any day before $day.
     *
     * @param Span $span
     * @param int  $day yyyymmdd
     * @return bool
     */
    public function holdsDaysBefore( array $span, $day );

    /**
     * The cube's oldest day for these Profiles, or null.
     *
     * @param string[] $sites
     * @return int|null yyyymmdd
     */
    public function firstDay( array $sites );

    /**
     * The cube's rows per day.
     *
     * @param int $from yyyymmdd
     * @param int $to   yyyymmdd, inclusive
     * @return array<int, int> yyyymmdd => rows
     */
    public function countsByDay( $from, $to );

    /**
     * Rows held outside every span, and where.
     *
     * @return array{name: string, rows: int} name is '' when the store has no such place
     */
    public function outsideSpans();

    /**
     * Create an empty staging table, in the database the build runs on, in
     * the shape load() accepts as an output's table: the cube's columns,
     * unpartitioned.
     *
     * @param string $name
     * @return bool
     */
    public function createStaging( $name );

    /**
     * Whether load() reads an output's table, in the database the build runs
     * on. A store that does consumes it: no other store may read it after.
     *
     * @return bool
     */
    public function takesTable();

    /**
     * Whether load() reads an output's files (Export).
     *
     * @return bool
     */
    public function wantsFile();

    /**
     * Make a build output's rows the contents of its days.
     *
     * A store that can only replace a larger unit than the output's days -- a
     * MySQL partition holding a month or a year -- may keep the rows and
     * answer HELD, publishing them with the rest of that unit when a later
     * output reaches past it or at finish(). Outputs arrive oldest build first.
     *
     * On a failure the days are unchanged and the store has logged the error.
     *
     * @param BuildOutput $output
     * @return string REPLACED, HELD, BUSY, or what failed, such as "EXCHANGE PARTITION failed"
     */
    public function load( BuildOutput $output );

    /**
     * Publish whatever load() kept, keeping the days no output named as they
     * are. Called once the last output of a run has been given, or after it
     * stopped.
     *
     * @return string REPLACED, BUSY, or what failed
     */
    public function finish();

    /**
     * The store's own upkeep of the cube, as cmd=storage-reporting-optimize
     * runs it daily: whatever keeps it in shape for builds and reports.
     * MysqlStore keeps its partitions: the lead ahead of the calendar, the
     * rebuild window's days, old periods merged under the partition ceiling
     * and split at the retention cutoff. A store with nothing to do returns
     * true.
     *
     * @param array{dry_run?: bool, months_ahead?: int, force?: bool} $options
     * @param callable(string|string[], string|null=): void $report says what it does, or would
     * @return bool false when something failed, said through $report
     */
    public function optimize( array $options, callable $report );

    /**
     * Delete every row before $day: the cube's retention window, applied by
     * cmd=storage-reporting-prune.
     *
     * At the store's own grain: a store that deletes by whole partitions
     * drops those wholly before $day and keeps one that holds days on both
     * sides of it until it lies wholly before. MysqlStore's partitions in the
     * old tier are split at the cutoff by its optimize().
     *
     * @param int $day yyyymmdd, the first day kept
     * @return int|false rows deleted; false on a failure, logged
     */
    public function pruneBefore( $day );

    /**
     * The cube's column names.
     *
     * @param string $prefix only those starting with it
     * @return string[]
     */
    public function columns( $prefix = '' );

    /**
     * Add and drop columns in one change.
     *
     * @param array<string, string> $add  column => definition
     * @param string[]              $drop
     * @return bool
     */
    public function alterColumns( array $add, array $drop );
}
