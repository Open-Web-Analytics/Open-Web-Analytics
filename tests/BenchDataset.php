<?php

/**
 * A manufactured reporting dataset for comparing stores: the same rows in a
 * Property's cube in MySQL and in Redshift, made where they are kept by the
 * same SQL, so nothing passes between the two.
 *
 * Every value is integer arithmetic on the row's number n (a multiplicative
 * hash, h()), or a row of a small lookup table that PHP writes to both: days,
 * pages, sources, places and browsers. No randomness, no floating point, so
 * both databases compute the same rows; the spellings that differ are a
 * cast to text and integer division.
 *
 * Shape: four events a session (session_start, two page views, then a click
 * or a purchase), two sessions a visitor, sessions spread over the year
 * before yesterday, pages, sources and places skewed so a few are common and
 * most are rare. Used by tests/tools/redshift_bench.php, and checked against
 * Postgres by BenchDatasetPostgresTest.
 */
final class BenchDataset
{
    const DAYS = 365;

    const PAGES = 5000;

    const SOURCES = 200;

    const PLACES = 100;

    const BROWSERS = 30;

    const SITE = 'bench-site';

    /** The cube's built_at for every row. */
    const BUILT_AT = 1767225600;

    /**
     * The lookup tables: name => [columns, rows].
     *
     * @param string $yesterday yyyymmdd, the last day the data reaches
     * @return array<string, array{0: list<string>, 1: list<list<int|string>>}>
     */
    public static function lookups(string $yesterday): array
    {
        $days = [];
        $end  = strtotime($yesterday . ' 00:00:00 UTC');

        for ($i = 0; $i < self::DAYS; $i++) {
            $day    = $end - $i * 86400;
            $days[] = [$i, (int) gmdate('Ymd', $day), $day];
        }

        $sections = ['blog', 'docs', 'shop', 'help', 'news'];
        $pages    = [];

        for ($i = 0; $i < self::PAGES; $i++) {
            $pages[] = [$i, sprintf('/%s/item-%04d', $sections[$i % 5], $i), sprintf('%s item %d', ucfirst($sections[$i % 5]), $i)];
        }

        $channels = [['(direct)', '(none)', 'Direct', ''], ['search', 'organic', 'Organic Search', 'search'],
            ['social', 'social', 'Organic Social', 'social'], ['partner', 'referral', 'Referral', 'partner'],
            ['newsletter', 'email', 'Email', ''], ['ads', 'cpc', 'Paid Search', 'ads']];
        $sources  = [];

        for ($i = 0; $i < self::SOURCES; $i++) {
            [$source, $medium, $channel, $host] = $channels[$i % 6];
            $sources[] = [$i, $i < 6 ? $source : "$source-$i", $medium, $channel, $host === '' ? '' : "$host-$i.example"];
        }

        $places = [];

        for ($i = 0; $i < self::PLACES; $i++) {
            $places[] = [$i, sprintf('Country %02d', $i % 40), sprintf('%c%c', 65 + intdiv($i % 40, 26), 65 + $i % 26), "City $i"];
        }

        $kinds    = [['Chrome', 'Windows', 'desktop'], ['Safari', 'iOS', 'mobile'], ['Firefox', 'Linux', 'desktop'],
            ['Chrome', 'Android', 'mobile'], ['Edge', 'Windows', 'desktop'], ['Safari', 'macOS', 'tablet']];
        $browsers = [];

        for ($i = 0; $i < self::BROWSERS; $i++) {
            [$browser, $os, $device] = $kinds[$i % 6];
            $browsers[] = [$i, $browser, $os . ' ' . intdiv($i, 6), $device];
        }

        $digits = [];

        for ($i = 0; $i < 10; $i++) {
            $digits[] = [$i];
        }

        return [
            'bench_digits'   => [['i'], $digits],
            'bench_days'     => [['i', 'yyyymmdd', 'epoch'], $days],
            'bench_pages'    => [['i', 'path', 'title'], $pages],
            'bench_sources'  => [['i', 'source', 'medium', 'channel', 'host'], $sources],
            'bench_places'   => [['i', 'country', 'country_code', 'city'], $places],
            'bench_browsers' => [['i', 'browser', 'os', 'device'], $browsers],
        ];
    }

    /** @return array<string, string> lookup table => its columns' declaration, the same in both */
    public static function lookupShapes(): array
    {
        return [
            'bench_digits'   => '(i INTEGER NOT NULL)',
            'bench_days'     => '(i INTEGER NOT NULL, yyyymmdd INTEGER NOT NULL, epoch BIGINT NOT NULL)',
            'bench_pages'    => '(i INTEGER NOT NULL, path VARCHAR(255) NOT NULL, title VARCHAR(255) NOT NULL)',
            'bench_sources'  => '(i INTEGER NOT NULL, source VARCHAR(64) NOT NULL, medium VARCHAR(32) NOT NULL, '
                . 'channel VARCHAR(32) NOT NULL, host VARCHAR(64) NOT NULL)',
            'bench_places'   => '(i INTEGER NOT NULL, country VARCHAR(64) NOT NULL, country_code CHAR(2) NOT NULL, city VARCHAR(64) NOT NULL)',
            'bench_browsers' => '(i INTEGER NOT NULL, browser VARCHAR(32) NOT NULL, os VARCHAR(32) NOT NULL, device VARCHAR(16) NOT NULL)',
            'bench_n'        => '(i INTEGER NOT NULL)',
        ];
    }

    /**
     * Statements that make the lookup tables in a database, and bench_n,
     * the numbers 0 to $block - 1 that each insert counts through.
     *
     * @param string $yesterday as lookups()
     * @param int    $block     a power of ten up to 10^6
     * @param bool   $mysql     MySQL gets a primary key on each, for its joins
     * @return list<string>
     */
    public static function lookupStatements(string $yesterday, int $block, bool $mysql): array
    {
        $out    = [];
        $shapes = self::lookupShapes();

        foreach (self::lookups($yesterday) + ['bench_n' => [['i'], []]] as $table => [$columns, $rows]) {
            $shape = $shapes[$table];

            if ($mysql) {
                $shape = substr($shape, 0, -1) . ', PRIMARY KEY (i))';
            }

            $out[] = sprintf('DROP TABLE IF EXISTS %s', $table);
            $out[] = sprintf('CREATE TABLE %s %s', $table, $shape);

            foreach (array_chunk($rows, 500) as $chunk) {
                $values = array_map(fn ($row) => '(' . implode(', ', array_map([self::class, 'literal'], $row)) . ')', $chunk);
                $out[]  = sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), implode(', ', $values));
            }
        }

        $digits = (int) round(log10($block));
        $from   = [];
        $terms  = [];

        for ($d = 0; $d < $digits; $d++) {
            $from[]  = "bench_digits d$d";
            $terms[] = $d === 0 ? 'd0.i' : sprintf('%d * d%d.i', 10 ** $d, $d);
        }

        $out[] = sprintf('INSERT INTO bench_n (i) SELECT %s FROM %s', implode(' + ', $terms), implode(' CROSS JOIN ', $from));

        return $out;
    }

    /**
     * The statement that adds rows $offset to $offset + $block * $multiple - 1
     * to a cube.
     *
     * @param string $table    the cube
     * @param int    $offset   the first row's number
     * @param int    $multiple how many blocks (bench_n's size), at most 10
     * @param bool   $mysql    the dialect: the cast to text and integer division differ
     */
    public static function insertStatement(string $table, int $offset, int $multiple, int $block, bool $mysql): string
    {
        $text = $mysql ? 'CAST(%s AS CHAR(20))' : 'CAST(%s AS VARCHAR(20))';

        // Integer division: MySQL's / gives a decimal, and FLOOR() of an integer is a float in Postgres.
        $div = fn (string $x, int $by) => $mysql ? "($x DIV $by)" : "($x / $by)";

        // A hash of x: a multiplier and a prime per salt, so no two attributes move together. Every
        // multiplier is past 2^31: Postgres and Redshift read a smaller literal as a 32-bit integer,
        // and the product would overflow it.
        $h = function (string $x, int $salt) {
            $multipliers = [2654435761, 2246822519, 3266489917, 4294967291, 3735928559, 2971215073, 2869860233];
            $primes      = [1000003, 999983, 1000033, 999979, 1000037, 999961, 1000039];

            return sprintf('(((%s) + %d) * %d %% %d)', $x, $salt, $multipliers[$salt % 7], $primes[intdiv($salt, 7) % 7]);
        };

        // A skewed pick of 0..$count-1: most rows get small numbers.
        $skewed = fn (string $x, int $salt, int $count) => sprintf('(%s %% (1 + %s %% %d))', $h($x, $salt), $h($x, $salt + 1), $count);

        $purchase = sprintf('(seq = 3 AND %s %% 40 = 0)', $h('s', 19));

        $columns = [
            'id'                    => 'n + 1',
            'event_type'            => sprintf("CASE WHEN seq = 0 THEN 'session_start' WHEN %s THEN 'purchase' WHEN seq = 3 THEN 'click' ELSE 'page_view' END", $purchase),
            'site_id'               => "'" . self::SITE . "'",
            'visitor_id'            => $div('s', 2) . ' + 1',
            'session_id'            => 's + 1',
            'ts'                    => sprintf('dy.epoch + (%s %% 24) * 3600 + (%s %% 60) * 60 + seq * 20', $h('s', 13), $h('s', 14)),
            'yyyymmdd'              => 'dy.yyyymmdd',
            'hhmm'                  => sprintf('(%s %% 24) * 100 + (%s %% 60)', $h('s', 13), $h('s', 14)),
            'session_start_ts'      => sprintf('dy.epoch + (%s %% 24) * 3600 + (%s %% 60) * 60', $h('s', 13), $h('s', 14)),
            'prior_sessions'        => 's % 2',
            'new_vs_returning'      => "CASE WHEN s % 2 = 0 THEN 'new' ELSE 'returning' END",
            'event_seq'             => 'seq',
            'page_location'         => "CONCAT('https://bench.example', pg.path)",
            'page_path'             => 'pg.path',
            'page_title'            => 'pg.title',
            'host'                  => "'bench.example'",
            'landing_page_location' => "CONCAT('https://bench.example', lp.path)",
            'landing_page_path'     => 'lp.path',
            'landing_page_title'    => 'lp.title',
            'referer_host'          => "CASE WHEN so.host = '' THEN NULL ELSE so.host END",
            'source'                => 'so.source',
            'medium'                => 'so.medium',
            'channel'               => 'so.channel',
            'acq_source'            => 'so.source',
            'acq_medium'            => 'so.medium',
            'acq_channel'           => 'so.channel',
            'attributed_source'     => 'so.source',
            'attributed_medium'     => 'so.medium',
            'attributed_channel'    => 'so.channel',
            'country'               => 'pl.country',
            'country_code'          => 'pl.country_code',
            'city'                  => 'pl.city',
            'browser_type'          => 'br.browser',
            'os'                    => 'br.os',
            'device_type'           => 'br.device',
            'is_entrance'           => 'CASE WHEN seq = 1 THEN 1 ELSE 0 END',
            'is_exit'               => 'CASE WHEN seq = 2 THEN 1 ELSE 0 END',
            'page_depth'            => 'CASE WHEN seq IN (1, 2) THEN seq ELSE NULL END',
            'is_engaged_session'    => sprintf('CASE WHEN %s %% 3 = 0 THEN 0 ELSE 1 END', $h('s', 23)),
            'engagement_msec'       => sprintf('CASE WHEN seq IN (1, 2) THEN %s %% 120000 ELSE NULL END', $h('n', 29)),
            'is_outbound'           => sprintf('CASE WHEN seq = 3 AND NOT %s AND %s %% 4 = 0 THEN 1 ELSE 0 END', $purchase, $h('n', 37)),
            'revenue'               => sprintf('CASE WHEN %s THEN 1000 + %s %% 20000 ELSE NULL END', $purchase, $h('s', 31)),
            'currency'              => sprintf("CASE WHEN %s THEN 'USD' ELSE NULL END", $purchase),
            'transaction_id'        => sprintf("CASE WHEN %s THEN CONCAT('t', %s) ELSE NULL END", $purchase, sprintf($text, 's')),
            'is_goal_event'         => '0',
            'is_deepest_scroll'     => '0',
            'built_at'              => (string) self::BUILT_AT,
        ];

        $numbers = $multiple > 1
            ? sprintf('SELECT %d + d.i * %d + m.i AS n FROM bench_n m CROSS JOIN bench_digits d WHERE d.i < %d', $offset, $block, $multiple)
            : sprintf('SELECT %d + m.i AS n FROM bench_n m', $offset);

        return sprintf(
            'INSERT INTO %s (%s) SELECT %s FROM (SELECT n, %s AS s, n %% 4 AS seq FROM (%s) nn) x'
            . ' JOIN bench_days dy ON dy.i = %s'
            . ' JOIN bench_pages pg ON pg.i = %s'
            . ' JOIN bench_pages lp ON lp.i = %s'
            . ' JOIN bench_sources so ON so.i = %s'
            . ' JOIN bench_places pl ON pl.i = %s'
            . ' JOIN bench_browsers br ON br.i = %s',
            $table, implode(', ', array_keys($columns)), implode(', ', $columns), $div('n', 4), $numbers,
            $h('s', 11) . ' % ' . self::DAYS,
            $skewed('n', 3, self::PAGES),
            $skewed('s * 4 + 1', 3, self::PAGES),
            $skewed('s', 41, self::SOURCES),
            $skewed('s', 47, self::PLACES),
            $h('s', 59) . ' % ' . self::BROWSERS
        );
    }

    /** @param int|string $value */
    private static function literal($value): string
    {
        return is_int($value) ? (string) $value : "'" . str_replace("'", "''", $value) . "'";
    }
}
