<?php
/**
 * Bring a source checkout up to date after a pull, or set up a new one:
 * `composer setup`, which runs `composer install` and then this.
 *
 * Every step does nothing when nothing changed, so it is run after every
 * pull without reading what the pull brought:
 *
 *   1. The AWS SDK keeps the services composer.json lists. Its composer hook
 *      only ever removes services, and composer re-extracts a package only
 *      when its version changes, so a service added to the list is missing
 *      until the SDK is reinstalled; this reinstalls it then.
 *   2. The JavaScript and CSS are built (npm ci, npm run build) when what the
 *      build reads changed since the last build here, or nothing is built.
 *   3. On an installed checkout, cmd=core-install: it creates any missing
 *      table, applies the schema updates and republishes stale bundles.
 *   4. cli.php is 0700 again: git records it 0755, and a pull that changes
 *      it writes it so.
 *
 *   php ci/setup.php [--dry-run] [--no-build] [--sdk-only]
 *
 * --sdk-only is step 1 alone: composer runs it after every install and
 * update (post-install-cmd, post-update-cmd). COMPOSER_NO_DEV=1, as on a production checkout, keeps
 * dev dependencies out of the autoloader it dumps.
 *
 * Not in a release tarball, which ships vendor/ and the built files.
 */

final class OwaCheckoutSetup
{
    /** What the build reads, besides modules' src/ and css/ and build manifests. */
    const BUILD_INPUTS = ['package.json', 'package-lock.json', 'babel.config.js', 'webpack.config.js', 'webpack.public-htaccess.js'];

    /** Where the hash of the last build's inputs is kept. */
    const STAMP = '.build/setup-inputs.sha256';

    /** What a build writes, checked so a deleted public/ is built again. */
    const BUILD_OUTPUTS = ['public/base/dist/owa.tracker.js', 'modules/Base/build/owa.tracker.manifest.json'];

    /** @var callable(string): int runs a command, its output passed through; returns its exit code */
    private $run;

    /** @var callable(string): void says a line */
    private $say;

    public function __construct(private string $root, ?callable $run = null, ?callable $say = null)
    {
        $this->run = $run ?? static function (string $command): int {
            passthru($command, $code);

            return (int) $code;
        };
        $this->say = $say ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };
    }

    /**
     * @param list<string> $args
     * @return int the exit code: 0 when every step succeeded
     */
    public function main(array $args): int
    {
        $dry = in_array('--dry-run', $args, true);

        if (!$this->sdk($dry)) {
            return 1;
        }

        if (in_array('--sdk-only', $args, true)) {
            return 0;
        }

        if (!in_array('--no-build', $args, true) && !$this->build($dry)) {
            return 1;
        }

        if (!$this->install($dry)) {
            return 1;
        }

        $this->cliMode($dry);

        return 0;
    }

    /** Step 1: reinstall the AWS SDK when a service composer.json keeps is missing. */
    public function sdk(bool $dry): bool
    {
        $missing = $this->missingSdkServices();

        if (!$missing) {
            return true;
        }

        $this->say(sprintf('The AWS SDK lacks %s, which composer.json keeps: reinstalling it.', implode(', ', $missing)));

        if ($dry) {
            return true;
        }

        $composer = escapeshellarg((string) (getenv('COMPOSER_BINARY') ?: 'composer'));
        $no_dev   = getenv('COMPOSER_NO_DEV') ? ' --no-dev' : '';

        // Inner: the reinstall's own install hooks need not check again.
        if ($this->exec("OWA_SETUP_INNER=1 $composer reinstall aws/aws-sdk-php --no-interaction") !== 0
            || $this->exec("OWA_SETUP_INNER=1 $composer dump-autoload$no_dev --no-interaction") !== 0) {
            $this->say('Reinstalling the AWS SDK failed.');

            return false;
        }

        if ($still = $this->missingSdkServices()) {
            $this->say(sprintf('The AWS SDK still lacks %s.', implode(', ', $still)));

            return false;
        }

        return true;
    }

    /** Step 2: build the JavaScript and CSS when what the build reads changed. */
    public function build(bool $dry): bool
    {
        $hash    = $this->inputsHash();
        $stamp   = $this->root . '/' . self::STAMP;
        $outputs = array_filter(self::BUILD_OUTPUTS, fn ($file) => !is_file($this->root . '/' . $file));

        if (!$outputs && is_file($stamp) && trim((string) file_get_contents($stamp)) === $hash) {
            $this->say('The JavaScript and CSS are built from what is checked out: nothing to build.');

            return true;
        }

        $this->say($outputs ? 'The JavaScript and CSS are not built: building them.' : 'What the JavaScript and CSS are built from changed: building them.');

        if ($dry) {
            return true;
        }

        if ($this->exec('npm --version > /dev/null 2>&1') !== 0) {
            $this->say('npm is not installed: install Node.js, then run composer setup again.');

            return false;
        }

        if ($this->exec('npm ci') !== 0 || $this->exec('npm run build') !== 0) {
            $this->say('The build failed: nothing was recorded, so the next composer setup builds again.');

            return false;
        }

        if (!is_dir(dirname($stamp))) {
            mkdir(dirname($stamp), 0775, true);
        }

        file_put_contents($stamp, $hash . "\n");

        return true;
    }

    /** Step 3: on an installed checkout, cmd=core-install. */
    public function install(bool $dry): bool
    {
        if (!is_file($this->root . '/owa-config.php')) {
            $this->say('Not installed yet (no owa-config.php): open install.php in a browser to install.');

            return true;
        }

        if ($dry) {
            $this->say('Would run php cli.php cmd=core-install.');

            return true;
        }

        if ($this->exec(sprintf('%s %s cmd=core-install', escapeshellarg(PHP_BINARY), escapeshellarg($this->root . '/cli.php'))) !== 0) {
            $this->say('php cli.php cmd=core-install failed.');

            return false;
        }

        return true;
    }

    /** Step 4: cli.php 0700, so the web server cannot run it. */
    public function cliMode(bool $dry): void
    {
        $file = $this->root . '/cli.php';

        clearstatcache(true, $file);

        if (is_file($file) && (fileperms($file) & 0777) !== 0700) {
            $this->say(sprintf('cli.php was %o: setting it to 700.', fileperms($file) & 0777));

            if (!$dry) {
                chmod($file, 0700);
            }
        }
    }

    /** @return list<string> the services composer.json keeps that vendor/ lacks */
    public function missingSdkServices(): array
    {
        $composer = json_decode((string) @file_get_contents($this->root . '/composer.json'), true);
        $src      = $this->root . '/vendor/aws/aws-sdk-php/src/';

        if (!is_dir($src)) {
            return [];
        }

        return array_values(array_filter((array) ($composer['extra']['aws/aws-sdk-php'] ?? []),
            fn ($service) => !is_dir($src . $service)));
    }

    /** A hash of every file the build reads, by path and content. */
    public function inputsHash(): string
    {
        $files = array_filter(self::BUILD_INPUTS, fn ($file) => is_file($this->root . '/' . $file));

        foreach ((array) glob($this->root . '/modules/*', GLOB_ONLYDIR) as $module) {
            if (is_file($module . '/build.manifest.json')) {
                $files[] = substr($module, strlen($this->root) + 1) . '/build.manifest.json';
            }

            foreach (['src', 'css'] as $dir) {
                if (!is_dir($module . '/' . $dir)) {
                    continue;
                }

                $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module . '/' . $dir, FilesystemIterator::SKIP_DOTS));

                foreach ($walk as $file) {
                    if ($file->isFile()) {
                        $files[] = substr($file->getPathname(), strlen($this->root) + 1);
                    }
                }
            }
        }

        sort($files);

        $hash = hash_init('sha256');

        foreach ($files as $file) {
            hash_update($hash, $file . "\0" . hash_file('sha256', $this->root . '/' . $file) . "\n");
        }

        return hash_final($hash);
    }

    private function exec(string $command): int
    {
        return ($this->run)($command);
    }

    private function say(string $line): void
    {
        ($this->say)('setup: ' . $line);
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($argv[0] ?? '')) === realpath(__FILE__)) {
    if (getenv('OWA_SETUP_INNER') && in_array('--sdk-only', $argv, true)) {
        exit(0);
    }

    exit((new OwaCheckoutSetup(dirname(__DIR__)))->main(array_slice($argv, 1)));
}
