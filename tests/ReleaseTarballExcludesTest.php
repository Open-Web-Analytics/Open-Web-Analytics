<?php

use PHPUnit\Framework\TestCase;

/**
 * Every root-level tooling file is kept out of the release tarball.
 *
 * The exclude list in .github/scripts/release-tarball.sh, which the Release
 * Packager (.github/workflows/main.yml) runs, must cover every root-level
 * tooling file, or a config file added to the repository root ships to users.
 *
 * This asserts the list covers what is in the tree now, rather than that it
 * contains any particular string: a pattern rewritten from an exact path to a
 * glob still passes, and a new config file dropped in the root still fails.
 */
final class ReleaseTarballExcludesTest extends TestCase {

    /**
     * Root-level files that are build or test tooling rather than part of an
     * installation. Globs, because the point is to catch the next one added.
     */
    private const TOOLING = [
        'playwright*.config.js',
        'jest.config.js',
        'babel.config.js',
        'webpack*.js',
        'phpunit.xml',
        'phpstan*.neon',
        '.php-cs-fixer*.php',
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
        'ci',
    ];

    private function root(): string {

        return dirname( __DIR__ );
    }

    /**
     * The --exclude patterns from the packaging step.
     *
     * @return string[]
     */
    private function excludes(): array {

        $this->assertStringContainsString( 'bash .github/scripts/release-tarball.sh',
            (string) file_get_contents( $this->root() . '/.github/workflows/main.yml' ),
            'the Release Packager must still pack the tarball with the script' );

        $script = (string) file_get_contents( $this->root() . '/.github/scripts/release-tarball.sh' );

        $this->assertStringContainsString( 'tar --directory', $script,
            'the packaging step must still be a tar command this test can read' );

        preg_match_all( "/--exclude='([^']+)'/", $script, $matches );

        $this->assertNotEmpty( $matches[1],
            'the packaging step must still carry an exclude list' );

        return $matches[1];
    }

    public function testEveryRootToolingFileIsExcluded(): void {

        $excludes = $this->excludes();

        $found = [];

        foreach ( self::TOOLING as $pattern ) {

            foreach ( glob( $this->root() . '/' . $pattern ) ?: [] as $path ) {

                // Archive members are written relative to the root, as './name'.
                $found[] = './' . basename( $path );
            }
        }

        // Asserted before the loop: with an empty list the loop would run no
        // assertions at all and the test would pass by not looking.
        $this->assertNotEmpty( $found,
            'no tooling files found in the repository root -- this test has stopped testing anything' );

        foreach ( $found as $member ) {

            $covered = false;

            foreach ( $excludes as $pattern ) {

                // fnmatch() without FNM_PATHNAME lets '*' cross a slash, which
                // is how tar's --exclude patterns behave too.
                if ( fnmatch( $pattern, $member ) ) {

                    $covered = true;
                    break;
                }
            }

            $this->assertTrue( $covered,
                "$member would ship in the release tarball; add it to the exclude list in .github/scripts/release-tarball.sh" );
        }
    }

    /**
     * The build's generated inputs (webpack.config.js writes lazy-plugin stubs
     * to .build/) are not part of a release: public/ carries what they built.
     * Asserted by name, because the directory exists only after a build.
     */
    public function testTheGeneratedBuildInputsAreExcluded(): void {

        $covered = false;

        foreach ( $this->excludes() as $pattern ) {

            if ( fnmatch( $pattern, './.build' ) ) {

                $covered = true;
                break;
            }
        }

        $this->assertTrue( $covered, './.build would ship in the release tarball' );
    }

    /**
     * PHP-CS-Fixer's cache, written beside its config by `composer cs`.
     * Asserted by name, because the file exists only after a run.
     */
    public function testTheCodingStyleCacheIsExcluded(): void {

        $covered = false;

        foreach ( $this->excludes() as $pattern ) {

            if ( fnmatch( $pattern, './.php-cs-fixer.cache' ) ) {

                $covered = true;
                break;
            }
        }

        $this->assertTrue( $covered, './.php-cs-fixer.cache would ship in the release tarball' );
    }
}
