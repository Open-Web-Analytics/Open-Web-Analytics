<?php

require_once(__DIR__ . '/RestControllerTestCase.php');

/**
 * Contract + auth tests for the realtime REST endpoint:
 *
 *   GET /owa/api/base/v1/realtime  -> RealtimeRest (view_reports)
 *
 * success() -> 200 with the cards; a missing siteId -> 422.
 */
final class RealtimeRestControllerTest extends RestControllerTestCase
{
    public function testRealtimeRejectsUnauthenticated(): void
    {
        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\RealtimeRest::class,
            'RealtimeRest.php', ['siteId' => 'any']);

        $this->assertNotAuthenticated($resp, 'GET /realtime');
    }

    public function testAPropertyIsRequired(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\RealtimeRest::class, 'RealtimeRest.php', []);

        $this->assertSame(422, $resp['status']);
        $this->assertSame('base.restApi', $resp['view']);
        $this->assertStringContainsString('Name the Property with propertyId', $resp['raw']);
    }

    /**
     * Every card, for a Profile whose Property has no cube: realtime reads
     * raw, so a site whose reports are not ready yet is still answered.
     */
    public function testEveryCardIsReturnedWithoutACube(): void
    {
        $this->authenticateAs('admin');

        $site = $this->makeSite('realtime');

        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\RealtimeRest::class,
            'RealtimeRest.php', ['siteId' => $site['site_id']]);

        $this->assertEnvelope($resp, 200);

        foreach (['window', 'activeUsers', 'perMinute', 'pages', 'events', 'goals', 'sources',
                  'countries', 'located', 'devices', 'recent', 'queued'] as $card) {
            $this->assertArrayHasKey($card, (array) $resp['data'], $card);
        }

        $this->assertSame(0, $resp['data']['activeUsers']['window']);
        $this->assertSame(0, $resp['data']['activeUsers']['recent']);
        $this->assertCount(\OWA\Module\Base\Classes\Realtime::WINDOW_MINUTES, $resp['data']['perMinute']);
        $this->assertSame(
            [\OWA\Module\Base\Classes\Realtime::WINDOW_MINUTES, \OWA\Module\Base\Classes\Realtime::RECENT_MINUTES],
            [$resp['data']['window']['minutes'], $resp['data']['window']['recentMinutes']],
            'the answer says the spans its two counts cover');
    }

    public function testOneVisitorsEventsAreReturned(): void
    {
        $this->authenticateAs('admin');

        $site = $this->makeSite('realtime-visitor');

        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\RealtimeRest::class,
            'RealtimeRest.php', ['siteId' => $site['site_id'], 'visitorId' => '8899500000000001']);

        $this->assertSame(200, $resp['status']);
        $this->assertSame('8899500000000001', $resp['data']['visitor']);
        $this->assertSame([], $resp['data']['events']);
    }

    /** A visitor id is a whole number; anything else is refused rather than answered with no events. */
    public function testAVisitorIdThatIsNotAnIdIsRefused(): void
    {
        $this->authenticateAs('admin');

        $site = $this->makeSite('realtime-badvisitor');

        $resp = $this->callEndpoint(\OWA\Module\Base\Controller\RealtimeRest::class,
            'RealtimeRest.php', ['siteId' => $site['site_id'], 'visitorId' => 'abc']);

        $this->assertSame(400, $resp['status']);
        $this->assertStringContainsString('A visitor id is a whole number.', $resp['raw']);
    }
}
