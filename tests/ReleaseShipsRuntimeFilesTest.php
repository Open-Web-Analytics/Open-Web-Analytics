<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Every repository file PHP reads at runtime ships in the release tarball.
 *
 * A git checkout has every file, so a file the tarball leaves out still
 * passes every other test: tracker defaults read from modules/Base/src (which
 * the tarball excludes) were empty on every install from a release.
 *
 * The members come from .github/scripts/release-tarball.sh --list, run on
 * this checkout.
 */
final class ReleaseShipsRuntimeFilesTest extends TestCase
{
    /**
     * Shipped PHP that names an excluded path on purpose, without reading a
     * repository file there. file => the excluded path it names.
     */
    private const NAMES_EXCLUDED_ON_PURPOSE = [
        // Looks for a VCS marker to tell a checkout from a release.
        'modules/Base/Classes/AutoUpdate/Vcs.php' => '.git',
    ];

    /** @var list<string>|null */
    private static $members;

    private static function root(): string {

        return dirname( __DIR__ );
    }

    /**
     * The tarball's file members, relative to the root, without './'.
     *
     * @return list<string>
     */
    private function members(): array {

        if ( self::$members === null ) {

            exec( 'cd ' . escapeshellarg( self::root() ) . ' && bash .github/scripts/release-tarball.sh 0.0.0 --list 2>&1', $out, $code );
            $this->assertSame( 0, $code, implode( "\n", $out ) );

            self::$members = [];

            foreach ( $out as $line ) {

                if ( str_starts_with( $line, './' ) && ! str_ends_with( $line, '/' ) ) {

                    self::$members[] = substr( $line, 2 );
                }
            }
        }

        $this->assertNotEmpty( self::$members, 'release-tarball.sh --list printed no files' );

        return self::$members;
    }

    /** @return list<string> the --exclude patterns, without './' */
    private function excludes(): array {

        preg_match_all( "#--exclude='\\./([^']+)'#", (string) file_get_contents( self::root() . '/.github/scripts/release-tarball.sh' ), $m );

        $this->assertContains( 'modules/Base/src', $m[1], 'the exclude list could not be read' );

        return $m[1];
    }

    public function testTheTrackerDefaultsShip(): void {

        $this->assertFileExists( self::root() . '/' . \OWA\Module\Base\Classes\TrackerDefaults::FILE );
        $this->assertContains( \OWA\Module\Base\Classes\TrackerDefaults::FILE, $this->members(),
            'the tracker defaults would be missing from a release, and every tracker_* default empty' );
    }

    /** The data files PHP reads by path from the repository. */
    public function testTheDataFilesPhpReadsShip(): void {

        $files = [
            \OWA\Module\Base\Classes\TrackerDefaults::FILE,
            'modules/Base/config/tracking_properties.json',
            'owa-config-dist.php',
            'conf/channels.php',
        ];

        foreach ( glob( self::root() . '/modules/*/reports/*.json' ) ?: [] as $path ) {

            $files[] = substr( $path, strlen( self::root() ) + 1 );
        }

        $this->assertGreaterThan( 4, count( $files ), 'no report definitions were found' );

        $members = $this->members();

        foreach ( $files as $file ) {

            $this->assertFileExists( self::root() . '/' . $file );
            $this->assertContains( $file, $members, "$file would be missing from a release" );
        }
    }

    /**
     * The strings in $source that name a path the tarball excludes.
     * Comments are not looked at.
     *
     * @param  list<string> $excludes
     * @return list<string>
     */
    private static function excludedPathsNamed( string $file, string $source, array $excludes ): array {

        $found = [];

        foreach ( token_get_all( $source ) as $token ) {

            if ( ! is_array( $token ) || ! in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) ) {

                continue;
            }

            preg_match_all( '#[A-Za-z0-9_.\-/*]+#', $token[1], $m );

            foreach ( $m[0] as $path ) {

                $path = ltrim( $path, '/' );

                // A bare word ('tests') is not a path.
                if ( strpbrk( $path, '/.' ) === false ) {

                    continue;
                }

                foreach ( $excludes as $pattern ) {

                    if ( ( self::NAMES_EXCLUDED_ON_PURPOSE[ $file ] ?? null ) === $pattern ) {

                        continue;
                    }

                    // A module's directory is often joined to Env::modulesDir().
                    foreach ( array_unique( [ $pattern, (string) preg_replace( '#^modules/#', '', $pattern ) ] ) as $p ) {

                        if ( fnmatch( $p, $path ) || fnmatch( "$p/*", $path ) ) {

                            $found[] = "$file:$token[2] names $path, which the tarball excludes ($pattern)";
                        }
                    }
                }
            }
        }

        return $found;
    }

    /** No string in shipped PHP names a path the tarball excludes. */
    public function testShippedPhpNamesNoExcludedPath(): void {

        $excludes = $this->excludes();
        $scanned  = 0;
        $found    = [];

        foreach ( $this->members() as $file ) {

            if ( ! str_ends_with( $file, '.php' ) || str_starts_with( $file, 'vendor/' ) ) {

                continue;
            }

            $scanned++;
            $found = array_merge( $found, self::excludedPathsNamed( $file, (string) file_get_contents( self::root() . '/' . $file ), $excludes ) );
        }

        $this->assertGreaterThan( 100, $scanned, 'too few shipped PHP files were scanned' );
        $this->assertSame( [], $found );
    }

    /** The scan catches the tracker defaults' old path, and skips comments. */
    public function testTheScanCatchesAPathUnderModuleSource(): void {

        $excludes = $this->excludes();

        $this->assertCount( 1, self::excludedPathsNamed( 'x.php', "<?php const FILE = 'modules/Base/src/tracker/defaults.json';", $excludes ) );
        $this->assertCount( 1, self::excludedPathsNamed( 'x.php', "<?php \$f = \$dir . \"Base/src/tracker/\$name\";", $excludes ) );
        $this->assertCount( 1, self::excludedPathsNamed( 'x.php', "<?php \$f = \$root . '/composer.json';", $excludes ) );
        $this->assertSame( [], self::excludedPathsNamed( 'x.php', "<?php // modules/Base/src/tracker/defaults.json\n\$f = 'modules/Base/config/tracker_defaults.json';", $excludes ) );
        $this->assertSame( [], self::excludedPathsNamed( 'x.php', "<?php \$re = '#/(vendor|node_modules|tests)/#';", $excludes ) );
    }
}
