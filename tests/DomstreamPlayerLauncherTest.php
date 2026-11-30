<?php

use OWA\Module\Domstream\Controller\PlayerLauncher;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Play mints the player's overlay token when it is chosen, not when the
 * Recordings report renders: PlayerLauncher builds the overlay params at the
 * click, with a token good for OverlayToken::DEFAULT_TTL from then.
 *
 * Pure: the params need no database. Which page is opened is
 * DomstreamPlayerLauncherPageTest's.
 */
final class DomstreamPlayerLauncherTest extends TestCase
{
    private const SITE = 'owa-player-launcher-site';
    private const RECORDING = '4921417228';

    /**
     * The fragment's params, decoded in the tracker's steps
     * (Tracker.checkForOverlaySession()): url-decode, base64, url-decode, JSON.
     *
     * @return array<string, mixed>
     */
    private function params(): array
    {
        $fragment = PlayerLauncher::overlayParams( self::SITE, self::RECORDING );
        $decoded  = json_decode( self::urldecode( (string) base64_decode( self::urldecode( $fragment ), true ) ), true );

        $this->assertIsArray( $decoded, 'the fragment is not base64 JSON' );

        return $decoded;
    }

    /**
     * Util.urldecode(): decodeURIComponent() after `+` becomes a space. A `%`
     * not followed by two hex digits throws in the browser, where PHP's
     * rawurldecode() leaves it.
     */
    private static function urldecode( string $value ): string
    {
        $value = str_replace( '+', '%20', $value );

        if ( preg_match( '/%(?![0-9A-Fa-f]{2})/', $value ) ) {
            self::fail( 'decodeURIComponent() would throw: a % is not an escape in ' . substr( $value, 0, 200 ) );
        }

        return rawurldecode( $value );
    }

    /** @return array<string, string> the data link's query */
    private function query( string $api_url ): array
    {
        parse_str( (string) parse_url( $api_url, PHP_URL_QUERY ), $query );

        return $query;
    }

    public function testTheParamsStartThePlayerOnTheRecording(): void
    {
        $params = $this->params();
        $query  = $this->query( $params['api_url'] );

        $this->assertSame( 'loadPlayer', $params['action'] );
        $this->assertSame( [ 'domstream', 'overlay', 'recording' ], [ $query['module'], $query['version'], $query['do'] ] );
        $this->assertSame( self::RECORDING, $query['recording_id'] );
        $this->assertSame( self::SITE, $query['siteId'] );
    }

    public function testTheTokenIsFreshAndForThisRecordingOnly(): void
    {
        $before = time();
        $query  = $this->query( $this->params()['api_url'] );
        $claims = \OWA\Core\OverlayToken::verify( $query['overlayToken'] ?? null );

        $this->assertIsArray( $claims, 'the token does not verify' );
        $this->assertSame( 'recording', $claims['action'] );
        $this->assertSame( 'recording_id', $claims['resource_key'] );
        $this->assertSame( self::RECORDING, $claims['resource'] );
        $this->assertSame( self::SITE, $claims['scope']['siteId'] );
        $this->assertGreaterThanOrEqual( $before + \OWA\Core\OverlayToken::DEFAULT_TTL, (int) $claims['exp'] );
        $this->assertLessThanOrEqual( time() + \OWA\Core\OverlayToken::DEFAULT_TTL, (int) $claims['exp'] );

        $reader = static fn( string $key ) => $query[ $key ] ?? '';

        $this->assertTrue( \OWA\Core\OverlayToken::permits( $query['overlayToken'], 'recording', $reader ) );
    }

    /** The player shows it in its status line when the fetch fails (Player.js). */
    public function testTheParamsCarryTheFetchFailedMessage(): void
    {
        $this->assertSame( \OWA\Core\CoreAPI::t( 'The recording could not be loaded.' ),
            $this->params()['strings']['fetchFailed'] );
    }

    /** Every string Player.js shows is sent translated, under the key Player.js reads. */
    public function testTheParamsCarryEveryPlayerString(): void
    {
        $source = (string) file_get_contents( __DIR__ . '/../modules/Domstream/src/tracker/Player.js' );

        $this->assertSame( 1, preg_match( '/const STRINGS = \{(.*?)\n\};/s', $source, $m ), 'Player.js declares STRINGS' );
        preg_match_all( "/^\s*(\w+):\s*'((?:[^'\\\\]|\\\\.)*)',?\s*$/m", $m[1], $pairs, PREG_SET_ORDER );

        $english = [];
        foreach ( $pairs as $pair ) {
            $english[ $pair[1] ] = stripslashes( $pair[2] );
        }

        $this->assertNotEmpty( $english );
        $this->assertSame( $english, PlayerLauncher::playerStrings(), 'the English matches, key for key' );
        $this->assertSame( PlayerLauncher::playerStrings(), $this->params()['strings'] );
    }

    public function testARecordingIdThatIsNotOneOpensNothing(): void
    {
        foreach ( [ '', '0', '-1', 'abc', '1 OR 1=1', str_repeat( '9', 20 ) ] as $id ) {

            $this->assertSame( '', PlayerLauncher::pageOf( self::SITE, $id ), "opened: $id" );
        }
    }

    public function testTheLauncherNeedsViewReports(): void
    {
        $launcher = new PlayerLauncher( [ 'siteId' => self::SITE, 'recording_id' => self::RECORDING ] );

        $this->assertSame( 'view_reports', $launcher->getRequiredCapability() );
        $this->assertInstanceOf( \OWA\Core\AdminController::class, $launcher );
    }
}
