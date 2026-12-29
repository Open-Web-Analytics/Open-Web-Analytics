<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../ci/setup.php';
require_once __DIR__ . '/bootstrap_owa.php';

/**
 * composer setup (ci/setup.php) against a scratch checkout: what each step
 * runs, and that each runs nothing when nothing changed. Commands are
 * recorded, not run; the ones that would make files make them.
 */
final class CheckoutSetupTest extends TestCase
{
    private string $root = '';

    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $said = [];

    /** @var array<string, int> command fragment => the exit code it gives */
    private array $fails = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/owa-setup-' . bin2hex(random_bytes(6));

        foreach (['vendor/aws/aws-sdk-php/src/Sqs', 'modules/Base/src/tracker', 'modules/Base/css', '.build'] as $dir) {
            mkdir($this->root . '/' . $dir, 0775, true);
        }

        file_put_contents($this->root . '/composer.json', json_encode(['extra' => ['aws/aws-sdk-php' => ['Sqs', 'RedshiftServerless']]]));
        file_put_contents($this->root . '/package-lock.json', '{"lockfileVersion": 3}');
        file_put_contents($this->root . '/modules/Base/build.manifest.json', '{}');
        file_put_contents($this->root . '/modules/Base/src/tracker/Tracker.js', 'var a = 1;');
        file_put_contents($this->root . '/modules/Base/css/owa.css', 'body {}');
        file_put_contents($this->root . '/cli.php', '<?php');
        chmod($this->root . '/cli.php', 0755);

        putenv('COMPOSER_NO_DEV');
        putenv('COMPOSER_BINARY=composer');
    }

    protected function tearDown(): void
    {
        putenv('COMPOSER_NO_DEV');
        putenv('COMPOSER_BINARY');

        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAServiceComposerJsonKeepsThatVendorLacksIsReinstalled(): void
    {
        $setup = $this->checkout();

        $this->assertSame(['RedshiftServerless'], $setup->missingSdkServices());
        $this->assertTrue($setup->sdk(false));
        $this->assertSame(["OWA_SETUP_INNER=1 'composer' reinstall aws/aws-sdk-php --no-interaction",
            "OWA_SETUP_INNER=1 'composer' dump-autoload --no-interaction"], $this->ran);
        $this->assertSame([], $setup->missingSdkServices());

        $this->ran = [];

        $this->assertTrue($setup->sdk(false));
        $this->assertSame([], $this->ran, 'nothing missing, nothing run');
    }

    public function testOnAProductionCheckoutTheAutoloaderIsDumpedWithoutDevDependencies(): void
    {
        putenv('COMPOSER_NO_DEV=1');

        $this->checkout()->sdk(false);

        $this->assertContains("OWA_SETUP_INNER=1 'composer' dump-autoload --no-dev --no-interaction", $this->ran);
    }

    public function testAServiceStillMissingAfterTheReinstallFails(): void
    {
        $setup = new OwaCheckoutSetup($this->root, function (string $command): int {
            $this->ran[] = $command;

            return 0;
        }, fn ($line) => $this->said[] = $line);

        $this->assertFalse($setup->sdk(false));
        $this->assertStringContainsString('still lacks RedshiftServerless', implode("\n", $this->said));
    }

    public function testTheBuildRunsWhenItsSourcesChangedAndOnlyThen(): void
    {
        $setup = $this->checkout();

        $this->assertTrue($setup->build(false));
        $this->assertSame(['npm --version > /dev/null 2>&1', 'npm ci', 'npm run build'], $this->ran, 'never built here');
        $this->assertFileExists($this->root . '/' . OwaCheckoutSetup::STAMP);

        $this->ran = [];

        $this->assertTrue($setup->build(false));
        $this->assertSame([], $this->ran, 'built from what is checked out');

        file_put_contents($this->root . '/modules/Base/src/tracker/Tracker.js', 'var a = 2;');

        $setup->build(false);

        $this->assertContains('npm run build', $this->ran, 'a source changed');

        $this->ran = [];
        unlink($this->root . '/public/base/dist/owa.tracker.js');

        $setup->build(false);

        $this->assertContains('npm run build', $this->ran, 'the output was deleted');
    }

    public function testAFailedBuildRecordsNothingSoTheNextSetupBuildsAgain(): void
    {
        $this->fails['npm run build'] = 2;

        $this->assertFalse($this->checkout()->build(false));
        $this->assertFileDoesNotExist($this->root . '/' . OwaCheckoutSetup::STAMP);
        $this->assertStringContainsString('The build failed', implode("\n", $this->said));
    }

    public function testWithoutNpmItSaysWhatToInstall(): void
    {
        $this->fails['npm --version'] = 127;

        $this->assertFalse($this->checkout()->build(false));
        $this->assertSame(['npm --version > /dev/null 2>&1'], $this->ran);
        $this->assertStringContainsString('npm is not installed', implode("\n", $this->said));
    }

    public function testCoreInstallRunsOnlyOnAnInstalledCheckout(): void
    {
        $setup = $this->checkout();

        $this->assertTrue($setup->install(false));
        $this->assertSame([], $this->ran);
        $this->assertStringContainsString('Not installed yet', implode("\n", $this->said));

        file_put_contents($this->root . '/owa-config.php', '<?php');

        $this->assertTrue($setup->install(false));
        $this->assertCount(1, $this->ran);
        $this->assertStringEndsWith('cmd=core-install', $this->ran[0]);
    }

    public function testAFailedCoreInstallStopsSetup(): void
    {
        file_put_contents($this->root . '/owa-config.php', '<?php');
        $this->fails['core-install'] = 1;

        $this->assertSame(1, $this->checkout()->main(['--no-build']));
        $this->assertCount(3, $this->ran, 'the SDK reinstall, its dump, the failed install');
        $this->assertStringContainsString('cmd=core-install failed', implode("\n", $this->said));
    }

    public function testCliPhpIsSetBackTo0700(): void
    {
        $this->checkout()->cliMode(false);

        clearstatcache();

        $this->assertSame(0700, fileperms($this->root . '/cli.php') & 0777);
    }

    public function testADryRunRunsAndChangesNothing(): void
    {
        file_put_contents($this->root . '/owa-config.php', '<?php');

        $this->assertSame(0, $this->checkout()->main(['--dry-run']));
        $this->assertSame([], $this->ran);
        $this->assertFileDoesNotExist($this->root . '/' . OwaCheckoutSetup::STAMP);

        clearstatcache();

        $this->assertSame(0755, fileperms($this->root . '/cli.php') & 0777);
        $this->assertStringContainsString('Would run php cli.php cmd=core-install.', implode("\n", $this->said));
    }

    public function testSdkOnlyIsWhatComposerInstallRuns(): void
    {
        $this->assertSame(0, $this->checkout()->main(['--sdk-only']));
        $this->assertSame(2, count($this->ran), 'the reinstall and its dump; no build');

        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        $this->assertSame('@php ci/setup.php --sdk-only', $composer['scripts']['post-install-cmd']);
        $this->assertSame('@php ci/setup.php --sdk-only', $composer['scripts']['post-update-cmd']);
        $this->assertSame(['@composer install --no-interaction', '@php ci/setup.php'], $composer['scripts']['setup']);
    }

    public function testRequirementsListsTheServicesComposerJsonKeeps(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        $this->assertSame($composer['extra']['aws/aws-sdk-php'], \OWA\Core\Requirements::AWS_SDK_SERVICES);
    }

    public function testSystemHealthNamesAMissingServiceAndTheFix(): void
    {
        $this->assertSame([], \OWA\Module\Base\Classes\EnvironmentCheck::missingAwsServices(), 'this checkout has them all');

        $ok      = \OWA\Module\Base\Classes\EnvironmentCheck::awsSdk([]);
        $missing = \OWA\Module\Base\Classes\EnvironmentCheck::awsSdk(['RedshiftServerless']);

        $this->assertTrue($ok['passed']);
        $this->assertFalse($missing['passed']);
        $this->assertStringContainsString('RedshiftServerless', json_encode($missing));
        $this->assertStringContainsString('composer setup', json_encode($missing));
    }

    private function checkout(): OwaCheckoutSetup
    {
        return new OwaCheckoutSetup($this->root, function (string $command): int {
            $this->ran[] = $command;

            foreach ($this->fails as $fragment => $code) {
                if (strpos($command, $fragment) !== false) {
                    return $code;
                }
            }

            if (strpos($command, 'reinstall aws/aws-sdk-php') !== false) {
                mkdir($this->root . '/vendor/aws/aws-sdk-php/src/RedshiftServerless', 0775, true);
            }

            if ($command === 'npm run build') {
                foreach (OwaCheckoutSetup::BUILD_OUTPUTS as $file) {
                    @mkdir(dirname($this->root . '/' . $file), 0775, true);
                    file_put_contents($this->root . '/' . $file, 'built');
                }
            }

            return 0;
        }, fn ($line) => $this->said[] = $line);
    }
}
