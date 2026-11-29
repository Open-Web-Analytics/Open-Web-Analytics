<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The tracking snippet: what it asks the browser to do before it asks for code.
 *
 * This template is the one piece of OWA that runs on somebody else's page, in
 * markup a site owner pasted by hand and will never revisit. It gets copied into
 * CMS templates, tag managers and theme headers, and a broken one fails silently
 * -- there is no error anywhere OWA can see, only a site that stopped reporting.
 *
 * So the properties worth pinning are the ones that decide whether it works AT
 * ALL on a page nobody tested it against, and the ones that decide how long the
 * visitor waits before the first byte of tracker code exists.
 */
final class TrackerSnippetTest extends TestCase
{
    /** The classic tag, through the real path, so the Profile's commands are in it. */
    private function render(array $options = []): string
    {
        return \OWA\Core\CoreAPI::getJsTrackerTag( 'snippet-site', $options );
    }

    public function testItPreconnectsToTheTrackerOriginBeforeAskingForTheScript(): void
    {
        $html = $this->render();

        $host = parse_url( \OWA\Core\CoreAPI::getSetting( 'base', 'public_url' ), PHP_URL_HOST );
        $this->assertNotEmpty( $host, 'the fixture needs a public_url with a host to be meaningful' );

        $this->assertStringContainsString( 'rel="preconnect"', $html );
        $this->assertStringContainsString( $host, $html );

        // Order is the entire point. A preconnect the parser meets AFTER the
        // script element has already been requested has nothing left to
        // overlap with.
        $this->assertLessThan(
            strpos( $html, 'createElement' ),
            strpos( $html, 'rel="preconnect"' ),
            'the preconnect hint must appear before the loader that depends on it'
        );
    }

    public function testThePreconnectIsNotCrossoriginBecauseNothingItCoversIsCors(): void
    {
        $html = $this->render();

        $preconnect_tag = substr( $html, strpos( $html, '<link rel="preconnect"' ), 120 );

        // An anonymous preconnect opens a connection the script fetch and the
        // beacon can never reuse, so the hint costs a connection and saves
        // nothing. This is the most common way preconnect is got wrong.
        $this->assertStringNotContainsString( 'crossorigin', $preconnect_tag );
    }

    public function testThePreconnectFollowsThePageProtocol(): void
    {
        $html = $this->render();

        // The loader rewrites owa_baseUrl to https when the PAGE is https. A
        // hint hardcoded to the stored scheme would preconnect to an origin the
        // script fetch then does not use.
        $this->assertMatchesRegularExpression( '#<link rel="preconnect" href="//[^"]+">#', $html );
        $this->assertStringNotContainsString( 'href="http://', $html );
        $this->assertStringNotContainsString( 'href="https://', $html );
    }

    public function testNoLinkTagsAreEmittedWhenTheOutputIsPlainJavascript(): void
    {
        $js = $this->render( [ 'no_script_wrapper' => true ] );

        // With no_script_wrapper the caller has already opened a <script> block
        // and is pasting this inside it. A <link> tag there is not an ignored
        // hint -- it is a syntax error that kills the whole block, tracker
        // included.
        $this->assertStringNotContainsString( '<link', $js );
        $this->assertStringNotContainsString( '<script', $js );
        $this->assertStringContainsString( 'owa_cmds.push', $js );
    }

    public function testTheLoaderDoesNotDependOnAnotherScriptTagExisting(): void
    {
        $html = $this->render();

        // getElementsByTagName('script')[0] is undefined on a page whose only
        // script is external and first -- and the next line dereferences its
        // parentNode. That is a TypeError before the tracker is ever requested.
        $this->assertStringNotContainsString( "getElementsByTagName('script')[0]", $html );
        $this->assertStringNotContainsString( 'parentNode.insertBefore', $html );
    }

    public function testTheLoaderAppendsSomewhereThatAlwaysExists(): void
    {
        $html = $this->render();

        // documentElement is the last resort precisely because a document
        // without one is not a document at all.
        $this->assertStringContainsString( 'document.documentElement', $html );
        $this->assertStringContainsString( 'appendChild', $html );
    }

    public function testTheScriptIsStillAsync(): void
    {
        $html = $this->render();

        // The whole reason the insert-before-first-script dance can be dropped
        // is that async decides fetch behaviour now, not document position. If
        // async ever goes, the loader becomes render-blocking on every page
        // running OWA.
        $this->assertStringContainsString( '_owa.async = true', $html );
    }

    /**
     * A bare <script> (#916). JavaScript is the default type, and a validator
     * warns about naming it on a page the site owner is checking.
     */
    public function testTheScriptTagNamesNoType(): void
    {
        $html = $this->render();

        $this->assertStringContainsString( '<script>', $html );
        $this->assertStringNotContainsString( 'text/javascript', $html );
    }

    /**
     * Vacuity guard.
     *
     * Every assertion above is a substring check against rendered markup, and
     * substring checks against a template that failed to render pass or fail for
     * the wrong reason. Prove the render produced the snippet at all.
     */
    public function testTheFixtureActuallyRendersTheSnippet(): void
    {
        $html = $this->render();

        $this->assertStringContainsString( 'owa_cmds', $html );
        $this->assertStringContainsString( 'owa_cmds.push(["setSiteId","snippet-site"]);', $html );
        $this->assertStringContainsString( 'public/base/dist/owa.tracker.js', $html );
    }

    /**
     * The classic tag carries the Profile's commands: the ones its bundle would
     * bake in, from its tag settings, not a list of its own.
     */
    public function testTheClassicTagCarriesTheProfilesCommands(): void
    {
        $html = $this->render();

        foreach ( \OWA\Module\Base\Classes\TrackerBundle::commandLines( 'snippet-site' ) as $line ) {
            $this->assertStringContainsString( $line, $html );
        }

        $this->assertStringContainsString( 'owa_cmds.push(["trackPageView"]);', $html );
        $this->assertStringContainsString( '"stateStoreExpirations"', $html );
    }

    /** setApiEndpoint does nothing in the tracker, so the tag does not emit it, even when asked. */
    public function testTheTagEmitsNoSetApiEndpoint(): void
    {
        $this->assertStringNotContainsString( 'setApiEndpoint', $this->render( [ 'apiEndpoint' => 'https://owa.example.test/api/' ] ) );
    }

    private function bundleTag(): string
    {
        return \OWA\Core\CoreAPI::getJsTrackerBundleTag( 'snippet-site' );
    }

    /** The bundle tag is one async script for the Profile's bundle, at its full URL, scheme and all. */
    public function testTheBundleTagLoadsTheProfilesBundle(): void
    {
        $html = $this->bundleTag();
        $url  = \OWA\Module\Base\Classes\TrackerBundle::url( 'snippet-site' );

        $this->assertMatchesRegularExpression( '#^https?://#', $url );

        $this->assertStringContainsString( '<script async src="' . $url . '"></script>', $html );
        $this->assertSame( 2, substr_count( $html, '<script' ), 'the command queue and the bundle, nothing else' );
        $this->assertStringContainsString( '<script>var owa_cmds = owa_cmds || [];</script>', $html );
    }

    public function testTheBundleTagPreconnectsAndCarriesNoComments(): void
    {
        $html = $this->bundleTag();

        $this->assertMatchesRegularExpression( '#<link rel="preconnect" href="https?://[^/"]+">#', $html );
        $this->assertDoesNotMatchRegularExpression( '#(src|href)="//#', $html, 'nothing protocol-relative' );
        $this->assertStringNotContainsString( 'crossorigin', $html );
        $this->assertStringNotContainsString( '//<![CDATA[', $html );
        $this->assertSame( 2, substr_count( $html, '<!--' ), 'only the start and end markers' );
        $this->assertStringNotContainsString( '/*', $html );
    }

    /**
     * Sets tracking_url and assets_url for one test, as OWA_TRACKING_URL and
     * OWA_ASSETS_URL would (null: not set, so derived from public_url), and
     * puts them back.
     */
    private function withUrls(?string $tracking, ?string $assets, callable $test): void
    {
        $saved = [
            'tracking_url' => \OWA\Core\CoreAPI::getSetting( 'base', 'tracking_url' ),
            'assets_url'   => \OWA\Core\CoreAPI::getSetting( 'base', 'assets_url' ),
        ];

        \OWA\Core\CoreAPI::setSetting( 'base', 'tracking_url', $tracking ?? '' );
        \OWA\Core\CoreAPI::setSetting( 'base', 'assets_url', $assets ?? '' );

        try {
            $test();
        } finally {
            foreach ( $saved as $key => $value ) {
                \OWA\Core\CoreAPI::setSetting( 'base', $key, $value );
            }
        }
    }

    /** With neither set, the classic tag is what it was: no owa_assetsUrl, the loader under owa_baseUrl. */
    public function testByDefaultTheTagLoadsTheTrackerFromThePublicUrl(): void
    {
        $this->withUrls( null, null, function () {

            $html = $this->render();

            $this->assertStringNotContainsString( 'owa_assetsUrl', $html );
            $this->assertStringNotContainsString( 'setLoggerEndpoint', $html );
            $this->assertStringContainsString( "_owa.src = owa_baseUrl + 'public/base/dist/owa.tracker.js';", $html );
            $this->assertSame( 1, substr_count( $html, 'rel="preconnect"' ), 'one origin' );
        } );
    }

    /**
     * OWA_ASSETS_URL: the tracker loads from there, and its chunks follow owa_assetsUrl.
     *
     * @covers-setting base.assets_url
     */
    public function testAnAssetsUrlLoadsTheTrackerFromThere(): void
    {
        $this->withUrls( null, 'https://cdn.example.test/owa/', function () {

            $html = $this->render();

            $this->assertStringContainsString( "var owa_assetsUrl = 'https://cdn.example.test/owa/';", $html );
            $this->assertStringContainsString( "_owa.src = owa_assetsUrl + 'base/dist/owa.tracker.js';", $html );
            $this->assertStringContainsString( '<link rel="preconnect" href="//cdn.example.test">', $html );
            $this->assertMatchesRegularExpression( "#var owa_baseUrl = 'https?://#", $html, 'owa_baseUrl stays the public URL' );
        } );
    }

    /**
     * OWA_TRACKING_URL: beacons go there; the tag preconnects to it as well.
     *
     * @covers-setting base.tracking_url
     */
    public function testATrackingUrlIsWhereBeaconsGo(): void
    {
        $this->withUrls( 'https://t.example.test/', null, function () {

            $html = $this->render();

            $this->assertStringContainsString( 'owa_cmds.push(["setLoggerEndpoint","https://t.example.test/"]);', $html );
            $this->assertStringContainsString( '<link rel="preconnect" href="//t.example.test">', $html );
            $this->assertSame( 2, substr_count( $html, 'rel="preconnect"' ), 'the tracker\'s origin and the beacons\'' );

            $bundle = $this->bundleTag();

            $this->assertStringContainsString( '<link rel="preconnect" href="https://t.example.test">', $bundle );
            $this->assertSame( 2, substr_count( $bundle, 'rel="preconnect"' ) );
        } );
    }

    public function testTheBundleTagLoadsFromTheAssetsUrl(): void
    {
        $this->withUrls( null, 'https://cdn.example.test/owa/', function () {

            $this->assertStringContainsString( '<script async src="https://cdn.example.test/owa/tracker/snippet-site.js"></script>',
                $this->bundleTag() );
        } );
    }
}
