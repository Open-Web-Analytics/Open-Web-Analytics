<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Built stylesheets and scripts are requested with ?version=, and a browser
 * keeps what it has for that URL. Env::VERSION is 'master' in a source checkout,
 * so the URL has to change with the build, not with the release.
 */
final class AssetVersionTest extends TestCase
{
    private string $dir;
    private $publicPath;

    protected function setUp(): void
    {
        $this->publicPath = \OWA\Core\CoreAPI::getSetting( 'base', 'public_path' );
        $this->dir = sys_get_temp_dir() . '/owa-asset-version-' . getmypid() . '/';
        @mkdir( $this->dir . 'base/css', 0777, true );
        \OWA\Core\CoreAPI::setSetting( 'base', 'public_path', $this->dir );
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting( 'base', 'public_path', $this->publicPath );
        @unlink( $this->dir . 'base/css/sample.css' );
        @rmdir( $this->dir . 'base/css' );
        @rmdir( $this->dir . 'base' );
        @rmdir( $this->dir );
    }

    /**
     * @covers-setting base.public_path
     */
    public function testARebuiltFileGetsANewUrl(): void
    {
        $file = $this->dir . 'base/css/sample.css';
        file_put_contents( $file, 'a{}' );
        touch( $file, 1700000000 );

        $view = new \OWA\Core\View();
        $view->setCss( 'base/css/sample.css' );
        $before = $view->css['base/css/sample.css']['url'];

        touch( $file, 1700000600 );
        clearstatcache();

        $view = new \OWA\Core\View();
        $view->setCss( 'base/css/sample.css' );
        $after = $view->css['base/css/sample.css']['url'];

        $this->assertStringEndsWith( '?version=' . \OWA\Core\Env::version() . '.1700000000', $before );
        $this->assertNotSame( $before, $after, 'A rebuilt stylesheet kept its URL, so a browser keeps the old one.' );
    }

    public function testScriptsAreVersionedTheSameWay(): void
    {
        $file = $this->dir . 'base/css/sample.css';
        file_put_contents( $file, 'a{}' );
        touch( $file, 1700000000 );

        $view = new \OWA\Core\View();
        $view->setJs( 'sample', 'base/css/sample.css' );

        $this->assertStringEndsWith( '?version=' . \OWA\Core\Env::version() . '.1700000000',
            current( array_filter( $view->js, fn( $js ) => str_contains( $js['url'], 'sample.css' ) ) )['url'] );
    }

    public function testAMissingFileFallsBackToTheRelease(): void
    {
        $this->assertSame( \OWA\Core\Env::version(), \OWA\Core\View::assetVersion( 'base/css/not-built.css' ) );
    }

    public function testAnExplicitVersionIsKept(): void
    {
        $view = new \OWA\Core\View();
        $view->setCss( 'base/css/sample.css', '9.9' );

        $this->assertStringEndsWith( '?version=9.9', $view->css['base/css/sample.css']['url'] );
    }

    /** A script flagged IE-only is not emitted: only IE read the conditional comment it went in. */
    public function testAnIeOnlyScriptIsNotEmitted(): void
    {
        $view = new \OWA\Core\View();
        $view->setJs( 'everyone', 'base/js/everyone.js', '1' );
        $view->setJs( 'old-ie', 'base/js/old-ie.js', '1', [], true );

        $urls = array_column( $view->js, 'url' );

        $this->assertCount( 1, $urls );
        $this->assertStringContainsString( 'everyone.js', $urls[0] );
    }

    /** The stylesheets a report page asks for, with additionalCss set to $value. */
    private static function reportCss( $value ): array
    {

        $was = \OWA\Core\CoreAPI::getSetting( 'base', 'additionalCss' );
        \OWA\Core\CoreAPI::setSetting( 'base', 'additionalCss', $value );

        try {
            $period = new \OWA\Module\Base\Classes\TimePeriod();
            $period->set( 'today' );

            $view = new \OWA\Module\Base\View\Report();
            $view->subview = new \OWA\Core\View();
            $view->data = [ 'period' => $period, 'params' => [], 'do' => 'base.report' ];
            $view->render( $view->data );

            return $view->css;
        } finally {
            \OWA\Core\CoreAPI::setSetting( 'base', 'additionalCss', $was );
        }
    }

    /**
     * additionalCss adds each stylesheet it lists to the report pages, from
     * the assets URL; a value that is not a list adds none.
     *
     * @covers-setting base.additionalCss
     */
    public function testAdditionalCssIsAddedToTheReportPages(): void
    {

        $css = self::reportCss( [ 'base/css/extra.css' ] );

        $this->assertArrayHasKey( 'base/css/extra.css', $css );
        $this->assertStringStartsWith( \OWA\Core\CoreAPI::configSingleton()->assetsUrl() . 'base/css/extra.css?version=',
            $css['base/css/extra.css']['url'] );

        $this->assertArrayNotHasKey( 'base/css/extra.css', self::reportCss( 'base/css/extra.css' ) );
        $this->assertArrayNotHasKey( 'base/css/extra.css', self::reportCss( [] ) );
    }
}
