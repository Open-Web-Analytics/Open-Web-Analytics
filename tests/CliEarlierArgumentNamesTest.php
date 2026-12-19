<?php

require_once __DIR__ . '/CliControllerTestCase.php';

use OWA\Core\Controller\Cli;
use OWA\Core\Params;
use OWA\Module\Base\Controller\CoreInstallCli;
use OWA\Module\Base\Controller\CoreUpdateSchemaCli;
use OWA\Module\Base\Controller\DrainTrackerIngestCli;
use OWA\Module\Base\Controller\SitesAddCli;

/**
 * An argument renamed to kebab-case is still taken under its earlier name
 * (a declaration's `was`): read as the argument, and refused when both are
 * given.
 */
final class CliEarlierArgumentNamesTest extends CliControllerTestCase
{
    /** @return iterable<string, array{class-string, string, string, mixed}> class, earlier name, name, a value */
    public static function renamed(): iterable
    {
        yield 'add-site propertyId'           => [SitesAddCli::class, 'propertyId', 'property-id', 'owatest-property'];
        yield 'add-site streamType'           => [SitesAddCli::class, 'streamType', 'stream-type', 'app'];
        yield 'add-site appId'                => [SitesAddCli::class, 'appId', 'app-id', 'com.example.app'];
        yield 'add-site site_family'          => [SitesAddCli::class, 'site_family', 'site-family', 'Alice sites'];
        yield 'core-install user_id'          => [CoreInstallCli::class, 'user_id', 'user-id', 'alice'];
        yield 'core-install email_address'    => [CoreInstallCli::class, 'email_address', 'email-address', 'alice@example.test'];
        yield 'core-install site_family'      => [CoreInstallCli::class, 'site_family', 'site-family', 'Alice sites'];
        yield 'drain-tracker-ingest forward_only' => [DrainTrackerIngestCli::class, 'forward_only', 'forward-only', true];
        yield 'core-update-schema listpending'    => [CoreUpdateSchemaCli::class, 'listpending', 'list-pending', true];
    }

    /** @dataProvider renamed */
    public function testTheEarlierNameIsReadAsTheArgument(string $class, string $old, string $name, $value): void
    {
        [$params, $problems] = Cli::currentNames($class, ['cmd' => 'x', $old => $value]);

        $this->assertSame([], $problems);
        $this->assertSame(['cmd' => 'x', $name => $value], $params);
        $this->assertSame([], Cli::undeclaredArguments($class, ['cmd' => 'x', $old => $value]), "$old is still taken");
        $this->assertSame(
            Params::values($class::params(), [$name => $value])[$name],
            Params::values($class::params(), $params)[$name]
        );
    }

    /** @dataProvider renamed */
    public function testBothNamesAreRefused(string $class, string $old, string $name, $value): void
    {
        [$params, $problems] = Cli::currentNames($class, [$old => $value, $name => $value]);

        $this->assertSame([$name => "$name and $old are the same argument. Give one"], $problems);
        $this->assertSame([$name => $value], $params);
    }

    /** The earlier name is left out of the reference. */
    public function testTheReferenceNamesOnlyTheArgument(): void
    {
        $keys = array_keys(SitesAddCli::params());

        $this->assertContains('property-id', $keys);
        $this->assertNotContains('propertyId', $keys);
    }

    /** add-site's Add Profile field names reach the error report as its arguments. */
    public function testAddSiteReadsTheFormFieldsAsItsArguments(): void
    {
        foreach (SitesAddCli::FORM_FIELDS as $field => $argument) {
            $this->assertArrayHasKey($argument, Params::declarations(SitesAddCli::params()), $field);
        }
    }

    /** From the command line: the earlier switch runs the command; given with the new one, nothing runs and cli.php exits 2. */
    public function testTheCommandLineTakesTheEarlierName(): void
    {
        $new = $this->cli('cmd=core-update-schema', '--list-pending');
        $old = $this->cli('cmd=core-update-schema', '--listpending');

        $this->assertSame(0, $new['code'], $new['err']);
        $this->assertSame(0, $old['code'], $old['err']);
        $this->assertSame(
            preg_replace('/^\[[^\]]*\] \[\d+\] /m', '', $new['out'] . $new['err']),
            preg_replace('/^\[[^\]]*\] \[\d+\] /m', '', $old['out'] . $old['err'])
        );

        $both = $this->cli('cmd=core-update-schema', '--listpending', '--list-pending');

        $this->assertSame(2, $both['code']);
        $this->assertStringContainsString('list-pending and listpending are the same argument. Give one. Nothing was done.', $both['err']);
    }

    /** @return array{code: int, out: string, err: string} */
    private function cli(string ...$args): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/cli.php');

        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        $out  = (string) stream_get_contents($pipes[1]);
        $err  = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
    }
}
