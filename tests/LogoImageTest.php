<?php

require_once __DIR__ . '/bootstrap_owa.php';

use PHPUnit\Framework\TestCase;

/**
 * The header's logo is the image logo_image_path names under the public
 * path, from the assets URL; a path with no readable file there draws the
 * name instead (logo_image.php, Template::makeImageLinkIfPresent()).
 *
 * The public path is a temporary directory, and the build is taken as made.
 */
final class LogoImageTest extends TestCase
{

    private string $dir = '';

    /** @var array<string, mixed> */
    private array $was = [];

    protected function setUp(): void
    {

        $this->dir = sys_get_temp_dir() . '/owa-logo-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir . 'brand', 0700, true);
        file_put_contents($this->dir . 'brand/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        foreach (['public_path', 'logo_image_path'] as $key) {

            $this->was[$key] = \OWA\Core\CoreAPI::getSetting('base', $key);
        }

        \OWA\Core\CoreAPI::setSetting('base', 'public_path', $this->dir);
        (new ReflectionProperty(\OWA\Core\Template::class, 'assets_built'))->setValue(null, true);
    }

    protected function tearDown(): void
    {

        foreach ($this->was as $key => $value) {

            \OWA\Core\CoreAPI::setSetting('base', $key, $value);
        }

        \OWA\Core\Template::forgetAssetsBuilt();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function logo(string $path): string
    {

        \OWA\Core\CoreAPI::setSetting('base', 'logo_image_path', $path);

        $t = new \OWA\Core\Template('base');
        $this->assertTrue($t->set_template('logo_image.php'));

        return trim((string) $t->fetch());
    }

    /**
     * @covers-setting base.logo_image_path
     */
    public function testTheConfiguredImageIsTheLogo(): void
    {

        $this->assertSame('<img src="' . htmlspecialchars(\OWA\Core\CoreAPI::configSingleton()->assetsUrl() . 'brand/logo.svg')
            . '" alt="Open Web Analytics">', $this->logo('brand/logo.svg'));
    }

    /**
     * @covers-setting base.logo_image_path
     */
    public function testAPathWithNoFileDrawsTheName(): void
    {

        $this->assertSame('Open Web Analytics', $this->logo('brand/missing.svg'));
    }
}
