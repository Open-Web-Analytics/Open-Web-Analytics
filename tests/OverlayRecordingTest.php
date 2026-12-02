<?php

require_once(__DIR__ . '/RestControllerTestCase.php');
require_once(__DIR__ . '/DomstreamFixtures.php');

/**
 * GET domstream/overlay/recording: one recording's samples, for the player
 * (Controller\OverlayRecording). The refusals every overlay's route gives are
 * RestOverlayTest's.
 *
 * Reached through callEndpoint(), which builds the controller by its class, so
 * these run whether or not the Domstream module is active.
 *
 * 200 with the recording ({ data, error }); a parameter params() refuses -> 400.
 */
final class OverlayRecordingTest extends RestControllerTestCase
{
    private const CTRL = \OWA\Module\Domstream\Controller\OverlayRecording::class;

    private const RECORDING = '9100000000000000301';

    private array $seeded = [];

    protected function setUp(): void
    {
        parent::setUp();

        DomstreamFixtures::ensure();
    }

    protected function tearDown(): void
    {
        foreach ($this->seeded as $site) {
            DomstreamFixtures::deleteSite($site);
        }

        parent::tearDown();
    }

    private function ctrlFile(): string
    {
        return \OWA\Core\Env::modulesDir() . 'Domstream/Controller/OverlayRecording.php';
    }

    /** Two chunks, stored out of order. */
    private function seedRecording(array $site): void
    {
        $this->seeded[] = $site['site_id'];

        DomstreamFixtures::chunk($site['site_id'], ['recording_id' => self::RECORDING, 'seq' => 2,
            'viewport_w' => 999, 'viewport_h' => 999], [[5, 's', 200], [5, 'k', 'input', 'q', 'q']]);
        DomstreamFixtures::chunk($site['site_id'], ['recording_id' => self::RECORDING, 'seq' => 1,
            'viewport_w' => 1024, 'viewport_h' => 768], [[0, 'm', 10, 10], [7, 'c', 10, 10, 'a', 'buy', '']]);
    }

    private function call(array $params): array
    {
        // As CoreAPI routes it: the route is registered only while the module is active.
        return $this->callEndpoint(self::CTRL, $this->ctrlFile(), $params + ['rest_route' => ['class_name' => self::CTRL]]);
    }

    public function testRejectsUnauthenticated(): void
    {
        $site = $this->makeSite();

        $resp = $this->call(['siteId' => $site['site_id'], 'recording_id' => self::RECORDING]);

        $this->assertSame(401, $resp['status']);
        $this->assertSame(['data' => null, 'error' => \OWA\Core\Controller::notAuthenticatedMessage()], $resp['json']);
    }

    public function testSiteAndRecordingAreRequired(): void
    {
        $site = $this->makeSite();
        $this->authenticateAs('admin');

        $this->assertSame(400, $this->call(['recording_id' => self::RECORDING])['status']);
        $this->assertSame(400, $this->call(['siteId' => $site['site_id']])['status']);
    }

    /** The player's link carries the report's period; a parameter of no use is refused. */
    public function testTheLinksPeriodIsAcceptedAndAnythingElseRefused(): void
    {
        $site = $this->makeSite();
        $this->authenticateAs('admin');

        $base = ['siteId' => $site['site_id'], 'recording_id' => self::RECORDING];

        $this->assertSame(200, $this->call($base + ['period' => 'last_seven_days', 'startDate' => '20260801'])['status']);
        $this->assertSame(400, $this->call($base + ['metrics' => 'pageViews'])['status']);
        $this->assertSame(400, $this->call(['siteId' => $site['site_id'], 'recording_id' => 'abc'])['status']);
    }

    /**
     * The read is bounded: a batch of chunks at a time, and at most
     * MAX_SAMPLES samples, with `truncated` saying the rest were left out.
     */
    public function testAPaddedRecordingIsCutAtTheCeiling(): void
    {
        $site = $this->makeSite();
        $this->seeded[] = $site['site_id'];

        foreach ([1, 2, 3] as $seq) {
            DomstreamFixtures::chunk($site['site_id'], ['recording_id' => self::RECORDING, 'seq' => $seq],
                [[0, 'm', $seq, 1], [5, 'm', $seq, 2]]);
        }

        // A chunk past Chunk::MAX_SEQ, as stored before ingest refused it, is not read.
        DomstreamFixtures::chunk($site['site_id'], ['recording_id' => self::RECORDING,
            'seq' => \OWA\Module\Domstream\Classes\Chunk::MAX_SEQ + 1], [[0, 'm', 99, 99]]);

        $all = \OWA\Module\Domstream\Controller\OverlayRecording::recording($site['site_id'], self::RECORDING);

        $this->assertCount(6, $all['samples']);
        $this->assertFalse($all['truncated']);

        $small = new class([]) extends \OWA\Module\Domstream\Controller\OverlayRecording {
            const READ_BATCH  = 2;
            const MAX_SAMPLES = 5;
        };

        $cut = $small::recording($site['site_id'], self::RECORDING);

        $this->assertSame([[0, 'm', 1, 1], [5, 'm', 1, 2], [0, 'm', 2, 1], [5, 'm', 2, 2], [0, 'm', 3, 1]], $cut['samples'],
            'in seq order across batches, cut at MAX_SAMPLES');
        $this->assertTrue($cut['truncated']);
    }

    public function testTheRecordingIsItsChunksSamplesInSeqOrder(): void
    {
        $site = $this->makeSite();
        $this->seedRecording($site);
        $this->authenticateAs('admin');

        $resp = $this->call(['siteId' => $site['site_id'], 'recording_id' => self::RECORDING]);

        $this->assertSame(200, $resp['status']);
        $this->assertSame(['data', 'error'], array_keys($resp['json']));
        $this->assertNull($resp['json']['error']);

        $recording = \OWA\Module\Domstream\Controller\OverlayRecording::recording(
            $site['site_id'], self::RECORDING);

        $this->assertSame(json_decode(json_encode($recording), true), $resp['data'], 'the payload is the recording');

        $this->assertSame([
            [0, 'm', 10, 10], [7, 'c', 10, 10, 'a', 'buy', ''],
            [5, 's', 200], [5, 'k', 'input', 'q', 'q'],
        ], $recording['samples']);
        $this->assertSame(1024, $recording['viewport_w'], 'the first chunk\'s viewport');
        $this->assertSame(768, $recording['viewport_h']);
        $this->assertStringContainsString('"buy"', $resp['raw']);
    }

    public function testARecordingOnAnotherSiteIsNotServed(): void
    {
        $siteA = $this->makeSite('a');
        $siteB = $this->makeSite('b');
        $this->seedRecording($siteA);
        $this->authenticateAs('admin');

        $resp = $this->call(['siteId' => $siteB['site_id'], 'recording_id' => self::RECORDING]);

        $this->assertSame(200, $resp['status']);
        $this->assertStringNotContainsString('"buy"', $resp['raw']);
        $this->assertSame([], \OWA\Module\Domstream\Controller\OverlayRecording::recording(
            $siteB['site_id'], self::RECORDING)['samples']);
    }

    public function testARecordingIdThatIsNotAnIdFindsNothing(): void
    {
        $site = $this->makeSite();
        $this->seedRecording($site);

        foreach (["0", "-1", self::RECORDING . ' OR 1=1', 'abc'] as $id) {
            $this->assertSame([], \OWA\Module\Domstream\Controller\OverlayRecording::recording(
                $site['site_id'], $id)['samples'], $id);
        }
    }
}
