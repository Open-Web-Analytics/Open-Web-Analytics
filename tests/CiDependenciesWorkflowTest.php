<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * CI (.github/workflows/ci.yml) tests the packages the lock file names, and
 * fails when one a release ships has a security advisory.
 */
final class CiDependenciesWorkflowTest extends TestCase
{
    /** @return list<array<string, mixed>> every step, of every job */
    private static function steps(): array {

        $workflow = Yaml::parseFile( dirname( __DIR__ ) . '/.github/workflows/ci.yml' );

        return array_merge( ...array_values( array_map( fn ( $job ) => $job['steps'], $workflow['jobs'] ) ) );
    }

    /**
     * Without --no-plugins the merge plugin, newly installed, runs a partial
     * `composer update` of the modules' requirements: CI would test versions
     * the lock does not name, and a release would not ship them.
     */
    public function testEveryInstallIsTheLockFiles(): void {

        $installs = array_values( array_filter( array_map( fn ( $s ) => (string) ( $s['run'] ?? '' ), self::steps() ),
            fn ( $run ) => str_contains( $run, 'composer install' ) ) );

        $this->assertNotEmpty( $installs );

        foreach ( $installs as $run ) {
            $this->assertStringContainsString( 'composer install --no-plugins ', $run );
        }
    }

    public function testTheShippedPackagesAreAudited(): void {

        $runs = array_map( fn ( $s ) => trim( (string) ( $s['run'] ?? '' ) ), self::steps() );

        $this->assertContains( 'composer audit --locked --no-dev', $runs );
    }
}
