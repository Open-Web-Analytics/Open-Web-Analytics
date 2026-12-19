<?php

use PHPUnit\Framework\TestCase;

/**
 * The GeoIP database can be refreshed, and only where that means something.
 *
 * The database ages in a way that is invisible: IP ranges are reassigned
 * between countries and cities continuously, and a stale file does not fail --
 * it answers, wrongly, and the reports look normal. MaxMind publish updates
 * twice a week, and OWA had no way to take them.
 *
 * THE COMMAND IS REGISTERED BY THE MODULE, NOT BY BASE
 * A module's constructor only runs for modules in the active list, and
 * registerCliCommands() is called from it. So an installation not doing GeoIP
 * lookups is never offered a command for maintaining a database it does not
 * read, and one that activates the module gets it with nothing further to do.
 * That is asserted below in both directions -- one half alone would pass with
 * the registration in the wrong place.
 */
final class MaxmindUpdateCliTest extends TestCase {

    public static function setUpBeforeClass(): void {

        require_once __DIR__ . '/bootstrap_owa.php';
    }

    private function commandsFor( $module_name ) {

        $module = \OWA\Core\CoreAPI::moduleClassFactory( $module_name, 'Module' );

        $property = new ReflectionProperty( $module, 'cli_commands' );

        return (array) $property->getValue( $module );
    }

    public function testTheModuleRegistersTheCommand(): void {

        $this->assertArrayHasKey(
            'geoip-update-db',
            $this->commandsFor( 'maxmind_geoip' ),
            'the module must offer the command when it is active'
        );
    }

    /**
     * The other half: Base must NOT register it, or it would exist on every
     * installation regardless of whether the module is active.
     */
    public function testBaseDoesNotRegisterIt(): void {

        $this->assertArrayNotHasKey(
            'geoip-update-db',
            $this->commandsFor( 'base' ),
            'registering this in Base would offer it to installations with no GeoIP module'
        );
    }

    private function jobsFor( $module_name ) {

        return (array) \OWA\Core\CoreAPI::moduleClassFactory( $module_name, 'Module' )->scheduled_jobs;
    }

    /**
     * The weekly refresh is the module's job, so it runs only while the module
     * is active, and as a scheduled run.
     */
    public function testTheModuleRegistersAWeeklyRefresh(): void {

        $jobs = $this->jobsFor( 'maxmind_geoip' );

        $this->assertArrayHasKey( 'refresh-geoip-db', $jobs );
        $this->assertArrayNotHasKey( 'refresh-geoip-db', $this->jobsFor( 'base' ) );

        $job = $jobs['refresh-geoip-db'];

        $this->assertSame( 'geoip-update-db', $job['command'] );
        $this->assertSame( [ 'scheduled' => 1 ], $job['params'] );
        $this->assertSame( 'maxmind_geoip', $job['module'] );
        $this->assertMatchesRegularExpression( '/^\d+ \d+ \* \* [0-6]$/', $job['schedule'],
            'weekly, at a time this install derives' );
        $this->assertNotSame( '0 0 * * 0', $job['schedule'] );
        $this->assertNotEmpty( $job['description'] );
    }

    /** On the servers that run the scheduler, and only there. */
    public function testTheCommandRunsOnTheSchedulerRoles(): void {

        $this->assertSame( \OWA\Core\ServerRole::SCHEDULER,
            \OWA\Module\MaxmindGeoip\Controller\GeoipUpdateDbCli::serverRoles() );
    }

    /**
     * The action name has to resolve to the class. This asks the ACTION REGISTRY,
     * which is where a registered action's class actually comes from -- not the
     * alias map, which would answer for a name that is merely listed and stay
     * silent for a class that loads perfectly well. It still catches what it was
     * written for: an action that 404s the moment someone runs it.
     */
    public function testTheActionResolvesToItsClass(): void {

        $this->assertSame(
            \OWA\Module\MaxmindGeoip\Controller\GeoipUpdateDbCli::class,
            ( \OWA\Core\CoreAPI::serviceSingleton()
                ->getMapValue( 'actions', 'maxmind_geoip.geoipUpdateDbCli' )['class_name'] ?? null )
        );
    }

    private function command() {

        return ( new ReflectionClass( \OWA\Module\MaxmindGeoip\Controller\GeoipUpdateDbCli::class ) )
            ->newInstanceWithoutConstructor();
    }

    private function invoke( $method, ...$args ) {

        $m = new ReflectionMethod( \OWA\Module\MaxmindGeoip\Controller\GeoipUpdateDbCli::class, $method );

        return $m->invoke( $this->command(), ...$args );
    }

    /**
     * MaxMind answers a bad key with 401 AND a body. Writing the body out
     * would leave an error page sitting where the database belongs, named as a
     * database, and lookups would fail confusingly ever after -- so the status
     * line is what the download decides on.
     */
    public function testAnErrorStatusIsRecognisedRatherThanWrittenOut(): void {

        $this->assertSame( 401, $this->invoke( 'statusFrom', [ 'HTTP/1.1 401 Unauthorized' ] ) );
        $this->assertSame( 200, $this->invoke( 'statusFrom', [ 'HTTP/1.1 200 OK' ] ) );
        $this->assertSame( 0, $this->invoke( 'statusFrom', [ 'Content-Type: text/html' ] ),
            'no status line means no opinion, not a false success' );
    }

    /**
     * Permissions are checked before the download, because the answer does not
     * depend on it and finding out after fetching tens of megabytes is a worse
     * experience. Reported per failure mode -- they need different fixes.
     */
    public function testAnUncreatableDestinationIsRefusedBeforeAnythingIsFetched(): void {

        $parent = sys_get_temp_dir() . '/owa-geoip-ro-' . getmypid();

        if ( ! @mkdir( $parent, 0500, true ) ) {
            $this->markTestSkipped( 'could not create a read-only directory' );
        }

        if ( is_writable( $parent ) ) {
            rmdir( $parent );
            $this->markTestSkipped( 'running as a user that ignores directory permissions' );
        }

        $problem = $this->invoke( 'whyNotWritable', $parent . '/maxmind/' );

        chmod( $parent, 0700 );
        rmdir( $parent );

        $this->assertNotNull( $problem );
        $this->assertStringContainsString( 'writable', $problem );
    }

    public function testAWritableDestinationIsAccepted(): void {

        $dir = sys_get_temp_dir() . '/owa-geoip-ok-' . getmypid() . '/';

        $this->assertNull( $this->invoke( 'whyNotWritable', $dir ),
            'a creatable directory inside a writable parent must be accepted' );
    }

    /**
     * Scheduling it while the module is inactive is refused, with a reason.
     *
     * OWA_SCHEDULED_JOBS can name any command, and command registration is
     * what this module gates. So an installation that schedules geoip-update-db
     * without activating the module would otherwise get a job listed as healthy
     * with a next-due time that failed silently at dispatch every time it fired.
     *
     * The scheduler resolves the command name up front and skips what nothing
     * answers to, which is what makes the gating safe to rely on rather than a
     * trap.
     */
    public function testTheSchedulerRefusesACommandNoModuleAnswersTo(): void {

        $service = \OWA\Core\CoreAPI::serviceSingleton();

        $resolved = $service->getCliCommandClass( 'geoip-update-db' );

        if ( $resolved ) {
            $this->markTestSkipped( 'the maxmind_geoip module is active on this installation' );
        }

        $this->assertEmpty( $resolved,
            'with the module inactive the command must resolve to nothing, so the scheduler '
          . 'skips it with a notice rather than listing a job that cannot run' );
    }

    /**
     * The downloader and the reader must resolve the same edition.
     *
     * They are separate pieces of code reading one setting, and the failure if
     * they disagree is quiet: Country gets downloaded, the reader goes looking
     * for City, and lookups fail against a database sitting right there in the
     * directory.
     *
     * For each edition the setting can name, a dry run of geoip-update-db (no
     * request made, writability not checked) must ask MaxMind for that edition
     * and name as its destination the file the reader opens.
     */
    public function testTheReaderAndTheDownloaderAgreeOnTheEdition(): void {

        $config   = \OWA\Core\CoreAPI::configSingleton();
        $previous = \OWA\Core\CoreAPI::getSetting( 'maxmind_geoip', 'db_edition' );

        try {

            foreach ( \OWA\Module\MaxmindGeoip\Classes\Maxmind::EDITIONS as $edition ) {

                $config->set( 'maxmind_geoip', 'db_edition', $edition );

                $reader = new \OWA\Module\MaxmindGeoip\Classes\Maxmind();
                $reader->isDbReady();

                $this->assertSame( $edition . '.mmdb', basename( (string) $reader->db_file_path ),
                    "the reader opens the $edition file" );

                $cli = $this->dryRun();

                $this->assertSame( 'refused', $cli->getCliOutcome()['outcome'], "a dry run of $edition stops before the transfer" );
                $this->assertCount( 1, $cli->checked, "a dry run of $edition asks MaxMind once" );
                $this->assertStringContainsString( 'edition_id=' . $edition . '&', $cli->checked[0],
                    "the downloader asks MaxMind for $edition" );
                $this->assertStringContainsString( 'and write ' . $reader->db_file_path . '.', $cli->said,
                    "the downloader writes $edition where the reader opens it" );
            }
        } finally {

            $config->set( 'maxmind_geoip', 'db_edition', $previous );
        }
    }

    /**
     * geoip-update-db run with dry-run=1 and a licence key, its requests and
     * outcome recorded instead of made.
     */
    private function dryRun() {

        $cli = new class( [ 'license-key' => 'fixture-key-not-a-real-one', 'dry-run' => 1 ] )
            extends \OWA\Module\MaxmindGeoip\Controller\GeoipUpdateDbCli {

            /** @var string[] the URLs a HEAD request was asked for */
            public $checked = [];

            /** @var string the outcome's message */
            public $said = '';

            public function __construct( array $params ) {

                $this->params = $params;
                $this->data   = [];
            }

            protected function whyNotWritable( $dir, $edition = 'GeoLite2-City' ) { return null; }

            protected function lastModified( $url ) {

                $this->checked[] = $url;

                return 0;
            }

            protected function download( $url, $destination ) { return 'no transfer in a test'; }

            protected function write($lines, $log = null) {}

            protected function refuse( $msg ) { return $this->outcome( 'refused', $msg ); }

            protected function fail( $msg, $final = false ) { return $this->outcome( 'failed', $msg ); }

            protected function skip( $msg ) { return $this->outcome( 'ok', $msg ); }

            private function outcome( $outcome, $msg ) {

                $this->cli_outcome = $outcome;
                $this->said        = (string) $msg;

                return null;
            }
        };

        $cli->action();

        return $cli;
    }

    public function testCityIsTheDefaultWhenNothingIsConfigured(): void {

        $config = \OWA\Core\CoreAPI::configSingleton();
        $previous = \OWA\Core\CoreAPI::getSetting( 'maxmind_geoip', 'db_edition' );

        $config->set( 'maxmind_geoip', 'db_edition', '' );

        $resolved = \OWA\Module\MaxmindGeoip\Classes\Maxmind::edition();

        $config->set( 'maxmind_geoip', 'db_edition', $previous );

        $this->assertSame( 'GeoLite2-City', $resolved,
            'an installation that configures nothing keeps the behaviour it had' );
    }

    /**
     * Country is the reason this is configurable: a fraction of the size, for
     * an installation whose reports never go below country level. It works
     * because getLocation() reads the finer fields behind isset() guards.
     *
     * @covers-setting maxmind_geoip.db_edition
     */
    public function testCountryIsAcceptedAsAnEdition(): void {

        $config = \OWA\Core\CoreAPI::configSingleton();
        $previous = \OWA\Core\CoreAPI::getSetting( 'maxmind_geoip', 'db_edition' );

        $config->set( 'maxmind_geoip', 'db_edition', 'GeoLite2-Country' );

        $resolved = \OWA\Module\MaxmindGeoip\Classes\Maxmind::edition();

        $config->set( 'maxmind_geoip', 'db_edition', $previous );

        $this->assertSame( 'GeoLite2-Country', $resolved );
    }

    /**
     * ASN is free too, and deliberately not offered: it carries network data
     * and no location fields, so an installation pointed at it would look
     * healthy and silently resolve nothing.
     */
    public function testAnEditionWithNoLocationDataIsNotOffered(): void {

        $this->assertNotContains( 'GeoLite2-ASN',
            \OWA\Module\MaxmindGeoip\Classes\Maxmind::EDITIONS,
            'ASN has no location fields; accepting it would resolve nothing, quietly' );
    }

    /**
     * An unrecognised value falls back rather than being trusted, so a typo in
     * config cannot send the downloader after an edition nothing reads.
     */
    public function testAnUnknownEditionFallsBackToTheDefault(): void {

        $config = \OWA\Core\CoreAPI::configSingleton();
        $previous = \OWA\Core\CoreAPI::getSetting( 'maxmind_geoip', 'db_edition' );

        $config->set( 'maxmind_geoip', 'db_edition', 'GeoLite2-Kitchen-Sink' );

        $resolved = \OWA\Module\MaxmindGeoip\Classes\Maxmind::edition();

        $config->set( 'maxmind_geoip', 'db_edition', $previous );

        $this->assertSame( 'GeoLite2-City', $resolved );
    }

    /**
     * The archive is given a .tar.gz name before PharData opens it, because a
     * name without an extension throws, and tempnam() makes one
     * (MaxmindDownloadFlowTest::testAFullRunWritesTheDatabaseWhereLookupsReadIt
     * unpacks a real archive through the command).
     */
    public function testPharDataRejectsAnExtensionlessArchive(): void {

        if ( ! class_exists( 'PharData' ) ) {
            $this->markTestSkipped( 'phar is not available' );
        }

        $bare = tempnam( sys_get_temp_dir(), 'owa-phar-probe-' );
        file_put_contents( $bare, gzencode( str_repeat( "\0", 1024 ) ) );

        $threw = false;

        try {
            new \PharData( $bare );
        } catch ( \Throwable $e ) {
            $threw = true;
            $this->assertStringContainsString( 'extension', strtolower( $e->getMessage() ),
                'the failure must be about the name, which is what the fix addresses' );
        }

        @unlink( $bare );

        $this->assertTrue( $threw,
            'if PharData ever accepts an extensionless file, the rename is no longer needed' );
    }
}
