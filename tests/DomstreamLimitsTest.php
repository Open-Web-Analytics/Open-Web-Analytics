<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The recorder's limits (Recorder.js LIMITS and MAX_TEXT) are within what the
 * server accepts of a chunk (Domstream\Classes\Chunk): a recorder sending past
 * them has its chunk refused whole.
 */
final class DomstreamLimitsTest extends TestCase
{
    private static function recorder(): string
    {
        return (string) file_get_contents(__DIR__ . '/../modules/Domstream/src/tracker/Recorder.js');
    }

    private static function limit(string $name): int
    {
        if (!preg_match('/\b' . preg_quote($name, '/') . ':\s*(\d+)/', self::recorder(), $m)) {
            self::fail("Recorder.js has no LIMITS.$name");
        }

        return (int) $m[1];
    }

    public function testTheRecordersLimitsAreWithinTheServers(): void
    {
        $chunk = \OWA\Module\Domstream\Classes\Chunk::class;

        $this->assertLessThanOrEqual($chunk::MAX_SAMPLES, self::limit('domstreamMaxSamples'));
        $this->assertLessThan($chunk::MAX_CHARS, self::limit('domstreamMaxChars'), 'with room for the sample that crosses it');
        $this->assertLessThanOrEqual($chunk::MAX_DT_MSEC, self::limit('domstreamMaxDurationMsec'));

        $this->assertMatchesRegularExpression('/const MAX_TEXT = ' . $chunk::MAX_TEXT . ';/', self::recorder());
    }

    /** The recorder stops within the recording ceilings the server refuses chunks past. */
    public function testTheRecorderStopsWithinTheRecordingCeilings(): void
    {
        $chunk = \OWA\Module\Domstream\Classes\Chunk::class;

        $this->assertLessThanOrEqual($chunk::MAX_RECORDING_MSEC, self::limit('domstreamMaxDurationMsec'));
        $this->assertLessThanOrEqual($chunk::MAX_RECORDING_MSEC, self::limit('domstreamFlushInterval'));
        $this->assertMatchesRegularExpression('/const MAX_CHUNKS = ' . $chunk::MAX_SEQ . ';/', self::recorder());
    }

    /** @return array<string, mixed> a valid chunk event's properties */
    private static function chunkEvent(array $over = []): array
    {
        return $over + [
            'site_id'      => 'limits-site',
            'recording_id' => '1764000000000000001',
            'visitor_id'   => '1764000000000000002',
            'session_id'   => '1764000000000000003',
            'seq'          => 1,
            'ts'           => mktime(12, 0, 0, 9, 28, 2026) * 1000000,
            'offset_ms'    => 0,
            'duration_ms'  => 1000,
            'samples'      => '[[0,"m",1,1]]',
        ];
    }

    private static function fromEvent(array $props): ?array
    {
        $event = new \OWA\Module\Base\Classes\Event();
        $event->setEventType('domstream');
        $event->setProperties($props);

        return \OWA\Module\Domstream\Classes\Chunk::fromEvent($event);
    }

    /** A padded recording: chunks past the last seq, or ending past the longest recording, are refused. */
    public function testChunksPastTheCeilingsAreRefused(): void
    {
        $chunk = \OWA\Module\Domstream\Classes\Chunk::class;

        $this->assertNotNull(self::fromEvent(self::chunkEvent(['seq' => $chunk::MAX_SEQ])));
        $this->assertNull(self::fromEvent(self::chunkEvent(['seq' => $chunk::MAX_SEQ + 1])));
        $this->assertSame('no valid seq', $chunk::refusal());

        $this->assertNotNull(self::fromEvent(self::chunkEvent(['offset_ms' => $chunk::MAX_RECORDING_MSEC - 1000])));
        $this->assertNull(self::fromEvent(self::chunkEvent(['offset_ms' => $chunk::MAX_RECORDING_MSEC - 999])));
        $this->assertSame('ends past the longest recording', $chunk::refusal());
    }

    public function testAChunkFitsABeaconBodyOnceEncoded(): void
    {

        // Form-urlencoded, a chunk's samples are about twice their characters;
        // a keepalive fetch or sendBeacon takes at most 64 KiB.
        $this->assertLessThan(65536, 2 * self::limit('domstreamMaxChars') + 4096);
    }
}
