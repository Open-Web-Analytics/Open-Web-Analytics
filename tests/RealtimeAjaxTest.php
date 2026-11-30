<?php

require_once(__DIR__ . '/RestControllerTestCase.php');
require_once(__DIR__ . '/AjaxRequestTrait.php');

/**
 * base.realtimeAjax: the realtime screen's cards (view_reports on the
 * Property), or one visitor's events.
 */
final class RealtimeAjaxTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    protected function tearDown(): void
    {
        $this->signedInBy(null);

        parent::tearDown();
    }

    /** The action answered: status, raw (the body), data, error. */
    private function ask(array $params): array
    {
        $this->signedInBy('cookies');

        $r = $this->ajax(new \OWA\Module\Base\Controller\RealtimeAjax($params
            + ['do' => 'base.realtimeAjax', 'nonce' => self::nonceFor('base.realtimeAjax')]));

        return ['status' => $r['status'], 'raw' => (string) json_encode($r['json']),
                'data' => $r['json']['data'] ?? null, 'error' => $r['json']['error'] ?? null];
    }

    public function testAPropertyIsRequired(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask([]);

        $this->assertSame(422, $resp['status']);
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

        $resp = $this->ask(['siteId' => $site['site_id']]);

        $this->assertSame(200, $resp['status'], $resp['raw']);
        $this->assertNull($resp['error']);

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

        $resp = $this->ask(['siteId' => $site['site_id'], 'visitorId' => '8899500000000001']);

        $this->assertSame(200, $resp['status']);
        $this->assertSame('8899500000000001', $resp['data']['visitor']);
        $this->assertSame([], $resp['data']['events']);
    }

    /** A visitor id is a whole number; anything else is refused rather than answered with no events. */
    public function testAVisitorIdThatIsNotAnIdIsRefused(): void
    {
        $this->authenticateAs('admin');

        $site = $this->makeSite('realtime-badvisitor');

        $resp = $this->ask(['siteId' => $site['site_id'], 'visitorId' => 'abc']);

        $this->assertSame(400, $resp['status']);
        $this->assertStringContainsString('A visitor id is a whole number.', $resp['raw']);
    }
}
