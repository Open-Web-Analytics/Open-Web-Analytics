<?php

use PHPUnit\Framework\TestCase;

/**
 * How cli.php reads its command line.
 *
 * Three spellings are accepted, and the reason is worth stating: a switch and a
 * value want different shapes. Nobody writes `dry-run=0` -- they leave it off --
 * so a switch has to mean true by its presence. Values still need `key=value`.
 *
 * The third form, `--force=1`, exists only for compatibility, and stores the
 * undashed name.
 */
final class CliArgumentParsingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap_owa.php';
    }

    /** @param string[] $args */
    private function parse(array $args)
    {
        return \OWA\Core\Lib::parseCliArgs(array_merge(['cli.php'], $args));
    }

    /** A switch is true by its presence. */
    public function testSwitchesAreTrue()
    {
        $this->assertSame(
            ['cmd' => 'storage-events-rotate', 'dry-run' => true],
            $this->parse(['cmd=storage-events-rotate', '--dry-run'])
        );

        $this->assertSame(
            ['cmd' => 'core-update-schema', 'list-pending' => true, 'force' => true],
            $this->parse(['cmd=core-update-schema', '--list-pending', '--force'])
        );
    }

    /** Values work with or without the dashes. */
    public function testValuesInBothSpellings()
    {
        $this->assertSame(
            ['cmd' => 'storage-events-rotate', 'raw-months' => '24'],
            $this->parse(['cmd=storage-events-rotate', 'raw-months=24'])
        );

        $this->assertSame(
            ['cmd' => 'storage-events-rotate', 'raw-months' => '24'],
            $this->parse(['cmd=storage-events-rotate', '--raw-months=24'])
        );
    }

    /**
     * The compatibility case: `--force=1` must arrive as `force`, since that is
     * how invocations in the wild are written and how the controller reads it.
     */
    public function testTheLegacyDashedValueFormStillWorks()
    {
        foreach ([['--force'], ['--force=1'], ['force=1']] as $spelling) {

            $parsed = $this->parse(array_merge(['cmd=core-update-schema'], $spelling));

            $this->assertArrayHasKey('force', $parsed, implode(' ', $spelling) . ' should set force');
            $this->assertArrayNotHasKey('--force', $parsed, 'the dashes must not survive into the name');
            $this->assertNotEmpty($parsed['force']);
        }
    }

    /** A value may contain an '=' without being split at the wrong place. */
    public function testValuesMayContainEquals()
    {
        $this->assertSame(
            ['cmd' => 'add-site', 'domain' => 'https://example.com/?a=b'],
            $this->parse(['cmd=add-site', 'domain=https://example.com/?a=b'])
        );
    }

    /**
     * A bare word is still an error. It is almost always a value whose key was
     * forgotten, and guessing at intent there would be worse than refusing.
     */
    public function testABareWordIsRefused()
    {
        foreach (['bogus', '-x', '--', '=novalue'] as $bad) {

            $result = $this->parse(['cmd=core-update-schema', $bad]);

            $this->assertIsString($result, var_export($bad, true) . ' should be refused');
            $this->assertStringContainsString('key=value', $result, 'the message should name the accepted forms');
        }
    }

    /** No arguments is an empty map, not an error -- cli.php checks that itself. */
    public function testNoArgumentsIsEmpty()
    {
        $this->assertSame([], $this->parse([]));
    }
}
