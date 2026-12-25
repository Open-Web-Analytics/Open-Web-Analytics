<?php

use PHPUnit\Framework\TestCase;

/**
 * Platform-specific SQL belongs in the dialect, not scattered through the app.
 *
 * OWA has a dialect layer -- the OWA_SQL_* and OWA_DTD_* constants -- whose job
 * is to be the one place a backend's spelling lives. It works, and the pattern
 * is followed almost everywhere. The failures are individual lines that slip
 * past, usually with the correct pattern in view: LOCATE(a, b) beside =~ using
 * OWA_SQL_REGEXP, SHOW TABLES beside OWA_SQL_SHOW_TABLE, IFNULL() where ANSI
 * COALESCE means the same thing.
 *
 * That is what makes a lint the right shape for this rather than a note in a
 * review. These are not caught by reading, because each one looks ordinary
 * where it sits, and none of them fail on MySQL -- which is the only backend
 * anyone runs today, so nothing else can catch them either. The cost of missing
 * one is a silent wrong answer on the first non-MySQL install, not an error.
 *
 * Scans STRING LITERALS ONLY, via token_get_all. A comment explaining that
 * PostgreSQL uses ON CONFLICT must not trip a check for ON DUPLICATE KEY, and
 * a grep cannot tell those apart -- this file's own docblock would fail it.
 */
final class SqlPortabilityLintTest extends TestCase {

    /**
     * MySQL-only constructs, with what a portable equivalent would be. Keep the
     * reason with the pattern: the message is the whole value of a lint.
     */
    private const MYSQL_ONLY = [
        'ON DUPLICATE KEY' => 'PostgreSQL spells this ON CONFLICT ... DO UPDATE',
        'INSERT IGNORE'    => 'PostgreSQL spells this ON CONFLICT DO NOTHING',
        'REPLACE INTO'     => 'not standard; an upsert belongs in the dialect',
        'SHOW TABLES'      => 'use OWA_SQL_SHOW_TABLE, which already exists',
        'SHOW INDEX'       => 'index introspection belongs in the dialect',
        'IFNULL('          => 'use COALESCE(), which is ANSI SQL and works in MySQL too',
        'UNIX_TIMESTAMP('  => 'date handling differs per dialect; put it behind a constant',
        'FROM_UNIXTIME('   => 'date handling differs per dialect; put it behind a constant',
        'DATE_FORMAT('     => 'date formatting differs per dialect',
        'GROUP_CONCAT('    => 'PostgreSQL spells this string_agg()',
        'SUBSTRING_INDEX(' => 'no standard equivalent; put it behind a constant',
        'LOCATE('          => 'use OWA_SQL_CONTAINS / OWA_SQL_NOT_CONTAINS',
        'SQL_CALC_FOUND_ROWS' => 'MySQL-only and removed in MySQL 8.0.17+',
        'STRAIGHT_JOIN'    => 'MySQL-only optimiser hint',
        'information_schema' => 'schema introspection belongs in the dialect',
        // SQL:2016, and Postgres 17 has it -- but the RETURNING clause and what
        // happens on a conversion error are not uniform, so it goes behind
        // OWA_SQL_JSON_VALUE and its typed variants like everything else.
        'JSON_VALUE('      => 'use OWA_SQL_JSON_VALUE / _SIGNED / _UNSIGNED / _DOUBLE',
        'JSON_EXTRACT('    => 'use OWA_SQL_JSON_VALUE -- and note JSON_UNQUOTE(JSON_EXTRACT()) '
                            . 'is NOT equivalent: it turns a stored JSON null into the string "null"',
        ' REGEXP '         => 'use OWA_SQL_REGEXP / OWA_SQL_NOTREGEXP',
        'CONCAT_WS('       => 'not in SQLite or standard SQL; put it behind a constant',
        'VERSION()'        => 'server identification belongs in the dialect',
        '@@'               => 'server variables belong in the dialect',
        'SET SESSION'      => 'session settings belong in the dialect',
        'SHOW COLUMNS'     => 'use Db::listColumns()',
        'SHOW SESSION'     => 'server variables belong in the dialect',
        // A regex, case-sensitive: needles that are words elsewhere.
        '/(?<![A-Za-z_])IF\\(/' => 'MySQL\'s IF(); CASE WHEN is ANSI SQL and works in MySQL too',
        '/\\bDELETE\\b(?:(?!\\bSELECT\\b).)*\\bLIMIT\\b/is' => 'PostgreSQL has no DELETE ... LIMIT; a batched delete belongs in the dialect',
        '/\\bDELETE\\s+\\w+\\s+FROM\\b/i' => 'a multi-table DELETE is MySQL\'s; delete by key from one table',
        '/\\bUPDATE\\s+%?\\S+\\s+\\w+\\s+JOIN\\b/i' => 'UPDATE ... JOIN is MySQL\'s; PostgreSQL writes UPDATE ... FROM',
    ];

    /**
     * Where platform-specific SQL is allowed to live, and why.
     *
     * The dialect files ARE the abstraction, so they are exempt by definition.
     * The two CLI commands are exempt by DECISION: they drive MySQL table
     * partitioning, which has no equivalent elsewhere, and they say so in their
     * own docblocks. Their SQL is not a cheat -- there is nothing to abstract
     * over. Anything added to this list should be an argument, not a shortcut.
     */
    private const EXEMPT = [
        'Core/Db/MysqlDialect.php',
        'Core/Db/Mysql.php',
        'Core/Db/PdoMysql.php',
        'Core/Db/Pdo.php',
        // The partition commands: MySQL table partitioning has no equivalent
        // elsewhere, and these say so in their own docblocks.
        'modules/Base/Controller/PartitionDropCli.php',
        'modules/Base/Controller/PartitionReorganizeCli.php',
        'modules/Base/Controller/PartitionRotateCli.php',
        'modules/Base/Controller/PartitionStatusCli.php',
        'modules/Base/Controller/PartitionsCli.php',
        // information_schema and UNION SELECT here are patterns matched against
        // visitor URLs, not SQL: the spam rule that finds injection probes.
        'modules/Base/Classes/Spam/Rules/QueryAttackPayload.php',
    ];

    /**
     * One construct in one file, allowed where it is the only spelling there is
     * and the file says so. A file here is still linted for everything else.
     */
    private const EXEMPT_SITES = [
        'modules/Base/Classes/Cube/Builder.php' => [
            // readCommitted(): MySQL's isolation and binlog variables decide
            // whether a build may run at READ COMMITTED.
            'SET SESSION'  => 'the build\'s isolation switch, which reads MySQL\'s binlog settings',
            'SHOW SESSION' => 'the build\'s isolation switch, which reads MySQL\'s binlog settings',
            // advanceLastSeen()'s own docblock: one joined update, behind a
            // constant when a second backend exists.
            '/\\bUPDATE\\s+%?\\S+\\s+\\w+\\s+JOIN\\b/i' => 'advanceLastSeen(), one joined update',
        ],
        // Run on the Redshift connection, not MySQL's: the cube's own table
        // and columns, from Redshift's catalogue.
        'modules/Redshift/Classes/RedshiftStore.php' => [
            'information_schema' => 'the Redshift cube\'s table and columns, read in Redshift',
        ],
        // Run only by Update066, on an upgrade from 1.x, which is MySQL.
        'modules/Base/Classes/TouchBackfill.php' => [
            '/\\bUPDATE\\s+%?\\S+\\s+\\w+\\s+JOIN\\b/i' => 'the 1.x upgrade\'s backfill',
        ],
    ];

    /**
     * Every module's update scripts: modules/<Module>/Update/.
     *
     * Update scripts are historical: each one migrates a schema that existed at
     * one moment in the past, and every installation that has ever run one was
     * on MySQL, because MySQL is the only backend OWA has ever had. A new
     * install on another backend starts at the current schema -- Base's, and
     * each module's, whose tables are created from its entities when it is
     * installed -- and never executes them. Their SQL is a record of what
     * happened, not a statement about what OWA supports, and rewriting it would
     * be editing history to no effect.
     */
    private const EXEMPT_UPDATE_DIRS = '#^modules/[^/]+/Update/#';

    /** Exempt directories, by path. */
    private const EXEMPT_DIRS = [
        // The v1 migration, for the same reason as the update scripts: it runs
        // once, on an installation upgrading from 1.14, and every one of those
        // is MySQL.
        'modules/Base/Classes/Migration/',
    ];

    /**
     * @return array<string> absolute paths
     */
    private function sourceFiles(): array {

        $root = dirname( __DIR__ );
        $files = [];

        foreach ( [ 'Core', 'modules' ] as $dir ) {

            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS )
            );

            foreach ( $it as $file ) {

                if ( $file->getExtension() !== 'php' ) {
                    continue;
                }

                $path = $file->getPathname();

                // Third-party code vendored inside a module is not ours to fix.
                if ( strpos( $path, '/includes/' ) !== false || strpos( $path, '/vendor/' ) !== false ) {
                    continue;
                }

                $relative = str_replace( $root . '/', '', $path );

                if ( in_array( $relative, self::EXEMPT, true ) ) {
                    continue;
                }

                if ( preg_match( self::EXEMPT_UPDATE_DIRS, $relative ) ) {
                    continue;
                }

                foreach ( self::EXEMPT_DIRS as $dir ) {

                    if ( strpos( $relative, $dir ) === 0 ) {
                        continue 2;
                    }
                }

                $files[ $relative ] = $path;
            }
        }

        ksort( $files );

        return $files;
    }

    /**
     * @return array<string> the string literals in a file
     */
    private function stringLiterals( string $path ): array {

        $out = [];

        foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {

            if ( ! is_array( $token ) ) {
                continue;
            }

            if ( $token[0] === T_CONSTANT_ENCAPSED_STRING || $token[0] === T_ENCAPSED_AND_WHITESPACE
                || $token[0] === T_INLINE_HTML ) {

                $out[] = $token[1];
            }
        }

        return $out;
    }

    public function testNoMysqlOnlySqlOutsideTheDialect(): void {

        $findings = [];

        foreach ( $this->sourceFiles() as $relative => $path ) {

            foreach ( $this->stringLiterals( $path ) as $literal ) {

                foreach ( self::MYSQL_ONLY as $needle => $why ) {

                    $found = $needle[0] === '/'
                        ? preg_match( $needle, $literal ) === 1
                        : stripos( $literal, $needle ) !== false;

                    if ( $found && ! isset( self::EXEMPT_SITES[ $relative ][ $needle ] ) ) {

                        $findings[] = sprintf( '%s: "%s" -- %s', $relative, $needle, $why );
                    }
                }
            }
        }

        $findings = array_values( array_unique( $findings ) );

        $this->assertSame(
            [],
            $findings,
            "MySQL-specific SQL found outside the dialect layer.\n\n"
          . "Each of these will keep working on MySQL and produce a wrong answer or an error on\n"
          . "any other backend, which is why nothing else catches them. Move the spelling into\n"
          . "Core/Db/MysqlDialect.php behind an OWA_SQL_* constant, or -- if the feature genuinely\n"
          . "has no equivalent elsewhere -- add the file to EXEMPT with the reason.\n\n"
          . implode( "\n", $findings )
        );
    }

    /**
     * A lint nobody can see the scope of is a lint nobody trusts. If the exempt
     * list grows a stale entry, this says so rather than quietly covering a file
     * that does not exist.
     */
    public function testEveryExemptFileStillExists(): void {

        $root = dirname( __DIR__ );

        foreach ( self::EXEMPT as $relative ) {

            $this->assertFileExists(
                $root . '/' . $relative,
                sprintf( '%s is exempted from the SQL portability lint but no longer exists', $relative )
            );
        }

        foreach ( self::EXEMPT_SITES as $relative => $needles ) {

            $literals = $this->stringLiterals( $root . '/' . $relative );

            foreach ( array_keys( $needles ) as $needle ) {

                $this->assertArrayHasKey( $needle, self::MYSQL_ONLY, "$relative exempts a pattern the lint does not have" );

                $this->assertNotEmpty( array_filter( $literals, static function ( $literal ) use ( $needle ) {

                    return $needle[0] === '/' ? preg_match( $needle, $literal ) === 1 : stripos( $literal, $needle ) !== false;
                } ), sprintf( '%s is exempted for %s, which it no longer has', $relative, $needle ) );
            }
        }

        foreach ( self::EXEMPT_DIRS as $relative ) {

            $this->assertDirectoryExists(
                $root . '/' . $relative,
                sprintf( '%s is exempted from the SQL portability lint but no longer exists', $relative )
            );
        }
    }

    /**
     * Only a module's Update/ directory is exempt: the rest of the module is
     * linted, and so is a file elsewhere whose path merely contains Update.
     */
    public function testOnlyEachModulesUpdateDirectoryIsExempt(): void {

        $files = $this->sourceFiles();

        $this->assertArrayNotHasKey( 'modules/Base/Update/Update094.php', $files );
        $this->assertArrayNotHasKey( 'modules/Domstream/Update/Update003.php', $files );

        $this->assertArrayHasKey( 'modules/Domstream/Controller/ProcessEvent.php', $files );
        $this->assertArrayHasKey( 'modules/Domstream/Entity/DomstreamChunk.php', $files );
        $this->assertArrayHasKey( 'modules/Base/Controller/CoreUpdateSchemaCli.php', $files );
        $this->assertArrayHasKey( 'Core/Update.php', $files );

        $this->assertNotEmpty( glob( dirname( __DIR__ ) . '/modules/*/Update', GLOB_ONLYDIR ),
            'no module has an Update directory, so the exemption covers nothing' );
    }
}
