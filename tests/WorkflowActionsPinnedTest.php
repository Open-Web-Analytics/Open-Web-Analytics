<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every action in every workflow names a commit. A tag can be moved to other
 * code; a commit cannot.
 */
final class WorkflowActionsPinnedTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function workflows(): array {

        $files = glob( dirname( __DIR__ ) . '/.github/workflows/*.yml' );
        $out   = [];

        foreach ( $files as $file ) {

            $out[ basename( $file ) ] = [ $file ];
        }

        return $out;
    }

    public function testTheWorkflowsAreFound(): void {

        $this->assertArrayHasKey( 'ci.yml', self::workflows() );
        $this->assertArrayHasKey( 'main.yml', self::workflows() );
        $this->assertArrayHasKey( 'publish-docs.yml', self::workflows() );
    }

    /** @dataProvider workflows */
    public function testEveryActionIsPinnedToACommit( string $file ): void {

        $uses = 0;

        foreach ( Yaml::parseFile( $file )['jobs'] as $job ) {

            foreach ( $job['steps'] ?? [] as $step ) {

                if ( isset( $step['uses'] ) ) {
                    $this->assertMatchesRegularExpression( '/@[0-9a-f]{40}$/', $step['uses'], basename( $file ) );
                    $uses++;
                }
            }
        }

        $this->assertGreaterThan( 0, $uses, basename( $file ) . ' uses no action' );
    }
}
