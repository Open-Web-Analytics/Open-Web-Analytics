<?php

require_once __DIR__ . '/IngestionTestCase.php';
require_once __DIR__ . '/DomstreamFixtures.php';

/**
 * v2 ingest, end to end: one beacon in, its rows out of owa_event_raw.
 *
 * Fires through the real pipeline -- logEvent -> base.processRequest ->
 * eventDispatch -> Handler\EventRawHandlers -> entity->create() -- so these
 * exercise the property callbacks, the campaign parse and the storage rules
 * together, which is where the first round of defects actually lived.
 */
final class EventRawIngestionTest extends IngestionTestCase
{
    /** @var string */
    private $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = md5('owa-test-site');
        $this->ensureSiteRegistered($this->site);

    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Fire a first-session page view for a given visitor and return whether the
     * acquisition write reported success.
     *
     * Drives the real handler rather than calling the protected method, so the
     * path under test is the one ingest actually takes.
     */
    private function callWriteAcquisition($visitor): bool
    {
        $this->firePageView([
            'visitor_id' => $visitor,
            'session_id' => $this->uniqueSessionId(),
        ]);

        $check = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $check->load($visitor, 'visitor_id');

        return $check->wasPersisted();
    }

    /**
     * Fire a page view and hand back its raw rows, keyed by event_type.
     */
    private function firePageView(array $override = []): array
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $props = $override + [
            'site_id'    => $this->site,
            'visitor_id' => $visitor,
            'session_id' => $session,
            // page_url as well as page_location, because Compat::apply() is
            // meant to leave page_location alone when a beacon carries both.
            // landing_url is NOT here: the tracker does not send it and the
            // registry does not declare it.
            'page_url'      => 'https://owa-test-site/v2/a?owa_campaign=spring&keep=me',
            'page_location' => 'https://owa-test-site/v2/a?owa_campaign=spring&keep=me',
            'page_title'    => 'V2 A',
            'HTTP_REFERER'  => 'https://www.example.net/x?q=shoes',
            'is_new_session_start'   => true,
            'is_new_visitor_created' => true,
            'fsts' => time(),
            'sts'  => time(),
            'nps'  => 0,
            'num_prior_sessions' => 0,
        ];

        $this->fireEvent('base.page_request', $props);

        return $this->rowsFor($props['site_id'], $props['visitor_id'], $props['session_id']);
    }

    /**
     * Read back straight through the driver: the rows are keyed by a derived
     * id this test does not want to re-derive, which would only prove the test
     * and the handler share a bug.
     */
    private function rowsFor(string $site, string $visitor, string $session): array
    {
        // site_id is an md5 and the two ids are BIGINTs, all asserted here
        // rather than escaped: this is a fixture reading back what it wrote,
        // and a value that is not those shapes is a broken test, not input.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $site);

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $rows = (array) $db->get_results(sprintf(
            "SELECT * FROM owa_event_raw WHERE site_id = '%s' AND visitor_id = %d AND session_id = %d",
            $site, (int) $visitor, (int) $session));

        $byType = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $byType[$row['event_type']] = $row;
            $this->trackForCleanup('base.event_raw', (string) $row['id'], 'id');
        }

        $this->trackForCleanup('base.visitor_acquisition', $visitor, 'visitor_id');

        return $byType;
    }

    /**
     * An event with no NAME is refused, like one with no visitor.
     *
     * The id is derived from five things -- site, visitor, session, ts and the
     * event name -- and the guard checks all five. The column would not catch a
     * missing name: event_type is NOT NULL, and '' satisfies that. So every
     * nameless event of one visitor in one microsecond would derive the SAME id
     * and collide onto one row.
     *
     * DRIVEN AT row() RATHER THAN THROUGH A BEACON, deliberately. Dispatch will
     * not route an event with no type to a handler, so the public path cannot
     * reach this line -- a test that fired a nameless beacon would pass with
     * the guard REMOVED, proving only that dispatch drops it. This is a backstop against a caller passing an empty name, and the only
     * honest way to test a backstop is to call it.
     */
    public function testAnEventWithNoNameIsRefused(): void
    {
        $handler = new \OWA\Module\Base\Handler\EventRawHandlers;

        $method = new ReflectionMethod($handler, 'row');

        $event = new \OWA\Module\Base\Classes\Event;
        $event->setProperties([
            'site_id'    => $this->site,
            'visitor_id' => $this->uniqueGuid(),
            'session_id' => $this->uniqueSessionId(),
            'ts'         => (int) (microtime(true) * 1000000),
        ]);

        $this->assertNull($method->invoke($handler, $event, ''),
            'an event that cannot name itself is not an observation');

        // And the same event WITH a name is accepted, so the assertion above
        // is not passing because the fixture is malformed.
        $this->assertNotNull($method->invoke($handler, $event, 'page_view'));
    }

    /**
     * One beacon carrying both flags becomes three rows, written together.
     *
     * The client sends one page_view; the server raises session_start and
     * first_visit from flags already on that beacon. Both are pure functions of
     * ONE beacon, which is the test for whether a derivation belongs at ingest
     * or in the pass.
     */
    public function testABeaconExpandsIntoItsMarkers(): void
    {
        $rows = $this->firePageView();

        $this->assertSame(['page_view', 'session_start', 'first_visit'],
            array_values(array_intersect(
                ['page_view', 'session_start', 'first_visit'], array_keys($rows))),
            'A first page view of a new visitor is three rows.');

        $ids = array_column($rows, 'id');
        $this->assertCount(3, array_unique($ids), 'Each row gets its own derived id.');

        foreach ($rows as $type => $row) {
            $this->assertSame($rows['page_view']['ts'], $row['ts'],
                'Every row of one beacon shares the instant the beacon arrived.');
        }
    }

    /**
     * A SESSION WITH NO PAGE VIEW still gets its marker rows.
     *
     * The tracker is not coupled to page views: raiseEvent() goes through
     * manageState() like everything else, so a scroll or a form_start that is the
     * first event of a session mints the session id and stamps
     * is_new_session_start on THAT beacon, and ingest raises the markers from it.
     * Gated on page_view, the session would still be counted -- `sessions` is a
     * distinct count over session_id -- while it had no session_start row and a
     * new visitor no first_visit.
     *
     * @dataProvider firstEventProvider
     */
    public function testAnyFirstEventRaisesTheMarkers(string $type, string $stored): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent($type, [
            'site_id'                => $this->site,
            'visitor_id'             => $visitor,
            'session_id'             => $session,
            'page_url'               => 'https://owa-test-site/v2/a',
            'page_location'          => 'https://owa-test-site/v2/a',
            'is_new_session_start'   => true,
            'is_new_visitor_created' => true,
            'fsts'                   => time(),
            'sts'                    => time(),
            'num_prior_sessions'     => 0,
        ]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertArrayHasKey($stored, $rows, "$type stores its own row");

        $this->assertArrayHasKey('session_start', $rows,
            "a session created by $type must still have a session_start row");
        $this->assertArrayHasKey('first_visit', $rows,
            "and a visitor minted on $type must still have a first_visit row");

        // One instant for every row of one beacon, markers included.
        $this->assertSame($rows[$stored]['ts'], $rows['session_start']['ts']);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function firstEventProvider(): array
    {
        return [
            'a scroll'     => ['scroll', 'scroll'],
            'a form_start' => ['form_start', 'form_start'],
            'a click'      => ['dom.click', 'click'],
            'a custom event' => ['my_site_signup', 'my_site_signup'],
        ];
    }

    /**
     * A MATERIALIZED EVENT CARRIES THE CONTEXT, NOT THE CARRIER'S MEASUREMENTS.
     *
     * session_start and first_visit were copies of the ROW of whatever event
     * carried the flags, so a landing click's target, coordinates, outbound flag,
     * element params and engagement time appeared three times. engagement_msec
     * is summed over every row by totalEngagementTime, so five seconds counted as
     * fifteen. Now each is built from the registry: what is declared for its
     * name, less what is declared `"materialize": false`.
     */
    public function testMaterializedEventsCarryTheContextAndNotTheCarriersMeasurements(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('dom.click', [
            'site_id'                => $this->site,
            'visitor_id'             => $visitor,
            'session_id'             => $session,
            'page_url'               => 'https://owa-test-site/v2/landing',
            'page_location'          => 'https://owa-test-site/v2/landing',
            'page_title'             => 'Landing',
            'HTTP_REFERER'           => 'https://www.example.net/from',
            'target_url'             => 'https://elsewhere.example/guide.pdf',
            'click_x'                => 120,
            'click_y'                => 340,
            'is_outbound'            => 1,
            'dom_element_class'      => 'cta',
            'engagement_msec'        => 5000,
            'is_new_session_start'   => true,
            'is_new_visitor_created' => true,
            'fsts'                   => time(),
            'sts'                    => time(),
            'num_prior_sessions'     => 0,
        ]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertSame(['click', 'first_visit', 'session_start'],
            array_values(array_intersect(['click', 'first_visit', 'session_start'],
                array_keys($rows))), 'one click of a new visitor is three events');

        // The carrier keeps its own measurements, so the absences below are not
        // the fixture failing to send them.
        $this->assertSame('https://elsewhere.example/guide.pdf', $rows['click']['target_url']);
        $this->assertSame(5000, (int) $rows['click']['engagement_msec']);
        $this->assertSame(1, (int) $rows['click']['is_outbound']);

        foreach (['session_start', 'first_visit'] as $name) {

            $row = $rows[$name];

            // The context is shared.
            $this->assertSame($rows['click']['page_location'], $row['page_location'], $name);
            $this->assertSame($rows['click']['referer_url'], $row['referer_url'], $name);
            $this->assertSame($rows['click']['ts'], $row['ts'], $name);

            // The click's measurements are not.
            $this->assertNull($row['target_url'], "$name copied the click's target");
            $this->assertNull($row['target_host'], "$name copied the click's target host");
            $this->assertNull($row['click_x'], "$name copied the click's coordinates");
            $this->assertSame(0, (int) $row['is_outbound'], "$name copied is_outbound");
            $this->assertNull($row['params'], "$name copied the click's params");
            $this->assertNull($row['engagement_msec'],
                "$name copied the click's engagement time, which totalEngagementTime then sums");
        }
    }

    /** A purchase that starts a session does not put its revenue on the session_start. */
    public function testAMaterializedEventCarriesNoRevenue(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'              => $this->site,
            'visitor_id'           => $visitor,
            'session_id'           => $session,
            'page_url'             => 'https://owa-test-site/v2/checkout',
            'page_location'        => 'https://owa-test-site/v2/checkout',
            'ct_order_id'          => 'order-' . $visitor,
            'ct_total'             => 19.99,
            'currency'             => 'USD',
            'is_new_session_start' => true,
            'sts'                  => time(),
            'num_prior_sessions'   => 1,
        ]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertArrayHasKey('purchase', $rows);
        $this->assertSame(1999, (int) $rows['purchase']['revenue'],
            'the purchase keeps its revenue, so the absence below is not the fixture');

        $this->assertArrayHasKey('session_start', $rows);
        $this->assertNull($rows['session_start']['revenue']);
        $this->assertNull($rows['session_start']['transaction_id']);
        $this->assertNull($rows['session_start']['currency']);
    }

    /**
     * A purchase through the whole pipeline: amounts converted by the currency's
     * own decimal places, revenue excluding tax and shipping, and the currency
     * stored canonical.
     *
     * @dataProvider purchases
     */
    public function testAPurchaseStoresRevenueByItsCurrency(array $sent, array $stored): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', $sent + [
            'site_id'            => $this->site,
            'visitor_id'         => $visitor,
            'session_id'         => $session,
            'page_url'           => 'https://owa-test-site/v2/receipt',
            'page_location'      => 'https://owa-test-site/v2/receipt',
            'ct_order_id'        => 'order-' . $visitor,
            'sts'                => time(),
            'num_prior_sessions' => 1,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['purchase'] ?? null;

        $this->assertNotNull($row, 'the purchase was not stored');

        foreach ($stored as $column => $value) {
            $this->assertSame($value, $row[$column] === null ? null : (string) $row[$column], $column);
        }

        if (isset($sent['coupon'])) {
            $this->assertSame($sent['coupon'],
                json_decode((string) $row['params'], true)['coupon'] ?? null, 'the coupon rides params');
        }
    }

    public static function purchases(): array
    {
        return [
            'dollars, tax and shipping out of revenue' => [
                ['ct_total' => 25.00, 'ct_tax' => 2.00, 'ct_shipping' => 3.00, 'currency' => 'usd'],
                ['revenue' => '2000', 'tax' => '200', 'shipping' => '300', 'currency' => 'USD'],
            ],
            'yen has no minor unit' => [
                ['ct_total' => 1500, 'currency' => 'JPY'],
                ['revenue' => '1500', 'currency' => 'JPY'],
            ],
            'three places for the Kuwaiti dinar' => [
                ['ct_total' => 1.234, 'currency' => 'KWD'],
                ['revenue' => '1234', 'currency' => 'KWD'],
            ],
            'trackPurchase: the value is the revenue, not total less the rest' => [
                ['ct_value' => 59.98, 'ct_tax' => 4.9, 'ct_shipping' => 5.99, 'currency' => 'USD', 'coupon' => 'SPRING'],
                ['revenue' => '5998', 'tax' => '490', 'shipping' => '599', 'currency' => 'USD'],
            ],
        ];
    }

    /**
     * A PURCHASE IS STORED ONCE PER TRANSACTION ID. A reloaded receipt page sends
     * it again with a new arrival time -- a new row id -- and it was stored twice.
     */
    public function testAPurchaseSentAgainIsNotStoredAgain(): void
    {
        $visitor = $this->uniqueGuid();
        $order   = 'order-dup-' . $visitor;

        $first  = $this->uniqueSessionId();
        $second = $this->uniqueSessionId();

        foreach ([$first, $second] as $session) {
            $this->fireEvent('ecommerce.transaction', $this->purchase($visitor, $session, $order));
        }

        $this->assertArrayHasKey('purchase', $this->rowsFor($this->site, $visitor, $first));
        $this->assertArrayNotHasKey('purchase', $this->rowsFor($this->site, $visitor, $second),
            'the same transaction id was stored a second time');
    }

    /**
     * Only the purchase is dropped: a session_start the duplicate carried is the
     * session's, and is kept.
     */
    public function testADuplicateKeepsTheEventsMaterializedBesideIt(): void
    {
        $visitor = $this->uniqueGuid();
        $order   = 'order-dup-marker-' . $visitor;

        $this->fireEvent('ecommerce.transaction', $this->purchase($visitor, $this->uniqueSessionId(), $order));

        $session = $this->uniqueSessionId();
        $this->fireEvent('ecommerce.transaction',
            $this->purchase($visitor, $session, $order) + ['is_new_session_start' => true]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertArrayNotHasKey('purchase', $rows);
        $this->assertArrayHasKey('session_start', $rows,
            'the new session marker went with the duplicate purchase');
    }

    /**
     * TWO CLICKS THAT ARRIVE IN THE SAME MICROSECOND ARE TWO ROWS. ts is the
     * edge receipt, and this process stamps every event it fires with one, so
     * the two clicks below share every input of the id but the sequence number
     * the tracker counted them by, which is part of the id.
     *
     * The same click sent again, sequence and all, is still stored once.
     */
    public function testTwoClicksAtOneInstantAreTwoRowsAndARedeliveryIsNot(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        foreach ([28, 29, 29] as $seq) {
            $this->fireEvent('dom.click', [
                'site_id'       => $this->site,
                'visitor_id'    => $visitor,
                'session_id'    => $session,
                'page_url'      => 'https://owa-test-site/v2/a',
                'page_location' => 'https://owa-test-site/v2/a',
                'event_seq'     => $seq,
                'fsts'          => time(),
                'sts'           => time(),
                'num_prior_sessions' => 0,
            ]);
        }

        $rows = array_map(fn ($r) => (array) $r, (array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
            "SELECT id, ts, event_seq FROM owa_event_raw WHERE visitor_id = ? AND session_id = ? AND event_type = 'click' ORDER BY event_seq",
            [$visitor, $session]));

        foreach ($rows as $row) {
            $this->trackForCleanup('base.event_raw', (string) $row['id'], 'id');
        }
        $this->trackForCleanup('base.visitor_acquisition', $visitor, 'visitor_id');

        $this->assertSame(['28', '29'], array_map('strval', array_column($rows, 'event_seq')));
        $this->assertSame($rows[0]['ts'], $rows[1]['ts'], 'the two clicks share one ts, which is the case under test');
    }

    /**
     * An EMPTY transaction id is not a duplicate of another empty one: treating
     * it as one would keep only the first id-less purchase a site ever made.
     */
    public function testPurchasesWithNoTransactionIdAreAllKept(): void
    {
        $visitor = $this->uniqueGuid();
        $sessions = [$this->uniqueSessionId(), $this->uniqueSessionId()];

        foreach ($sessions as $session) {
            $this->fireEvent('ecommerce.transaction', ['ct_order_id' => ''] + $this->purchase($visitor, $session, ''));
        }

        foreach ($sessions as $session) {
            $this->assertArrayHasKey('purchase', $this->rowsFor($this->site, $visitor, $session));
        }
    }

    /**
     * A refund's amount: the value it sent, else its items' price times
     * quantity, else -- the transaction id alone -- the whole purchase.
     */
    public function testARefundStoresTheAmountRefunded(): void
    {
        $visitor = $this->uniqueGuid();
        $order   = 'order-refund-' . $visitor;

        $this->fireEvent('ecommerce.transaction', ['ct_value' => 59.98] + $this->purchase($visitor, $this->uniqueSessionId(), $order));

        $cases = [
            'a value'               => [['ct_value' => 19.99], '1999'],
            'items'                 => [['ct_line_items' => json_encode([
                                            ['item_id' => 'A', 'price' => 10, 'quantity' => 2],
                                            ['item_id' => 'B', 'price' => 5.5]])], '2550'],
            'the transaction alone' => [[], '5998'],
        ];

        foreach ($cases as $name => [$extra, $expected]) {

            $session = $this->uniqueSessionId();

            $this->fireEvent('refund', $extra + [
                'site_id'       => $this->site,
                'visitor_id'    => $visitor,
                'session_id'    => $session,
                'page_url'      => 'https://owa-test-site/v2/refunds',
                'page_location' => 'https://owa-test-site/v2/refunds',
                'ct_order_id'   => $order,
                'currency'      => 'USD',
            ]);

            $row = $this->rowsFor($this->site, $visitor, $session)['refund'] ?? null;

            $this->assertNotNull($row, "$name: the refund was not stored");
            $this->assertSame($expected, (string) $row['revenue'], $name);
            $this->assertSame($order, $row['transaction_id'], $name);
        }
    }

    private function purchase(string $visitor, string $session, string $order): array
    {
        return [
            'site_id'            => $this->site,
            'visitor_id'         => $visitor,
            'session_id'         => $session,
            'page_url'           => 'https://owa-test-site/v2/receipt',
            'page_location'      => 'https://owa-test-site/v2/receipt',
            'ct_order_id'        => $order,
            'ct_total'           => 10,
            'currency'           => 'USD',
            'sts'                => time(),
            'num_prior_sessions' => 1,
        ];
    }

    /**
     * A tracker cannot send a materialized name. The server is their only
     * source; a beacon naming one would be stored beside the real one.
     */
    public function testATrackerCannotSendAMaterializedName(): void
    {
        $this->assertFalse(\OWA\Core\CoreAPI::isTrackingEventType('session_start'));
        $this->assertFalse(\OWA\Core\CoreAPI::isTrackingEventType('first_visit'));

        // And the gate still admits what it should, so the two refusals above
        // are not the gate refusing everything.
        $this->assertTrue(\OWA\Core\CoreAPI::isTrackingEventType('page_view'));
        $this->assertTrue(\OWA\Core\CoreAPI::isTrackingEventType('my_site_signup'));
    }

    /**
     * Materialized events are raised from the INCOMING event only, once each.
     *
     * A materialized event copies the `*` properties of its carrier, so it holds
     * the flags too. If a materializer read every event in the set, the
     * session_start appended first would raise a second first_visit.
     */
    public function testMaterializedEventsAreRaisedOnceFromTheIncomingEvent(): void
    {
        $event = new \OWA\Module\Base\Classes\Event();
        $event->setEventType('page_view');
        $event->setProperties([
            'site_id'                => $this->site,
            'visitor_id'             => $this->uniqueGuid(),
            'session_id'             => $this->uniqueSessionId(),
            'ts'                     => time() * 1000000,
            'is_new_session_start'   => true,
            'is_new_visitor_created' => true,
        ]);

        $events = \OWA\Module\Base\Classes\Ingest::at(
            \OWA\Module\Base\Classes\Ingest::TRACKING_EVENTS_PRE_SAVE, [$event]);

        $this->assertSame(['page_view', 'session_start', 'first_visit'],
            array_map(fn($e) => $e->getEventType(), $events));
    }

    /**
     * The markers key off the REQUEST-scoped flags. is_new_session and
     * is_new_visitor are page- and session-scoped: they ride every event of a
     * page or a session, so raising a marker from them would raise one per
     * event rather than one per session.
     */
    public function testNoMarkersWithoutTheRequestScopedFlags(): void
    {
        $rows = $this->firePageView([
            'is_new_session_start'   => false,
            'is_new_visitor_created' => false,
        ]);

        $this->assertArrayHasKey('page_view', $rows);
        $this->assertArrayNotHasKey('session_start', $rows);
        $this->assertArrayNotHasKey('first_visit', $rows);
    }

    /**
     * page_location keeps the whole URL. page_url has had the campaign params
     * and the site's query_string_filters stripped from it by the time a
     * handler sees it -- right for v1's document identity, and useless as the
     * evidence the tags are parsed back out of.
     */
    public function testRawKeepsTheCompleteUrlAndItsReadings(): void
    {
        $row = $this->firePageView()['page_view'];

        $this->assertStringContainsString('owa_campaign=spring', $row['page_location'],
            'The campaign parameter is the evidence; stripping it makes the answer unreproducible.');

        $this->assertSame('/v2/a', $row['page_path'], 'No scheme, host or query.');
        $this->assertSame('owa-test-site', $row['host']);

        // THE READING IS CANONICALISED WHERE THE EVIDENCE IS NOT. owa_campaign
        // is OWA's own control parameter, and a page report that groups on the
        // raw query shows it as a different page every time a campaign changes.
        $this->assertSame('keep=me', $row['page_query'],
            'the site\'s own parameter survives and OWA\'s does not');
        $this->assertStringNotContainsString('owa_campaign', (string) $row['page_query']);
    }

    /**
     * The row carries its time of day beside its day: both are ts read in the
     * install's zone, so hhmm and yyyymmdd name the same local moment. The
     * hour, minute and date-hour dimensions read hhmm.
     */
    public function testTheRowStoresItsTimeOfDayBesideItsDay(): void
    {
        $row = $this->firePageView()['page_view'];

        $seconds = intdiv((int) $row['ts'], 1000000);

        $this->assertSame((int) date('Hi', $seconds), (int) $row['hhmm']);
        $this->assertSame((int) date('Ymd', $seconds), (int) $row['yyyymmdd']);
    }

    /**
     * A row for a day the routine cube build does not cover queues a rebuild
     * of that day, once per Property and day; a row for yesterday or today
     * queues nothing, since the routine build covers those.
     */
    public function testALateRowQueuesARebuildOfItsDay(): void
    {
        $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($this->site);
        $this->assertNotSame('', $property, 'the test site has a Property');

        $late  = (int) date('Ymd', strtotime('-5 days'));
        $today = (int) date('Ymd');
        $key   = 'cube-late:' . $property . ':' . $late;
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = \OWA\Module\Base\Classes\JobQueue::table();

        $db->query("DELETE FROM $table WHERE dedupe_key LIKE ?", ['cube-late:' . $property . ':%']);

        $handler = new \OWA\Module\Base\Handler\EventRawHandlers;
        $queue   = new ReflectionMethod($handler, 'queueLateRebuilds');

        try {
            $queue->invoke($handler, [
                ['site_id' => $this->site, 'yyyymmdd' => $late],
                ['site_id' => $this->site, 'yyyymmdd' => $late],
                ['site_id' => $this->site, 'yyyymmdd' => $today],
            ]);
            $queue->invoke($handler, [['site_id' => $this->site, 'yyyymmdd' => $late]]);

            $jobs = (array) $db->get_results("SELECT command, params FROM $table WHERE dedupe_key LIKE ? AND status = 'pending'",
                ['cube-late:' . $property . ':%']);

            $this->assertCount(1, $jobs, 'one job for the late day, none for today');
            $this->assertSame('storage-reporting-build', $jobs[0]['command']);
            $this->assertSame(['property' => $property, 'from' => (string) $late, 'to' => (string) $late],
                json_decode($jobs[0]['params'], true));
            $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueued('storage-reporting-build', $key));
        } finally {
            $db->query("DELETE FROM $table WHERE dedupe_key LIKE ?", ['cube-late:' . $property . ':%']);
        }
    }

    /**
     * Text is stored as it was sent, and escaped where it is shown.
     *
     * Ingest HTML-escaped tracking values and stripped anything shaped like a
     * tag: "a<b and c>d" was stored as "ad", "&" as "&amp;", and a search for
     * "<script>" as "alert(1)" -- a record of something nobody sent.
     */
    public function testTextIsStoredAsItWasSent(): void
    {
        $row = $this->firePageView([
            'page_title' => 'a<b and c>d & "quoted" \'x\' Café',
            'eps_query'  => '<script>alert(1)</script>',
        ])['page_view'];

        $this->assertSame('a<b and c>d & "quoted" \'x\' Café', $row['page_title']);
        $this->assertSame('<script>alert(1)</script>',
            json_decode((string) $row['params'], true)['query'] ?? null);
    }

    /**
     * Text that is not UTF-8 lands converted, on the first attempt.
     *
     * A Latin-1 byte failed the insert under a strict sql_mode, so the beacon
     * went to the retry queue, whose JSON encoding then replaced the character.
     * Read as Windows-1252, "Caf\xe9" is "Café".
     */
    public function testTextThatIsNotUtf8LandsConverted(): void
    {
        $row = $this->firePageView([
            'page_title' => "Caf\xe9 cr\xe8me",
            'eps_note'   => "\xe9t\xe9",
        ])['page_view'];

        $this->assertSame('Café crème', $row['page_title'], 'converted, not blanked');
        $this->assertSame('été', json_decode((string) $row['params'], true)['note'] ?? null,
            'a param that is not UTF-8 is converted, not dropped with the rest');
    }

    /**
     * A display name is a custom USER property, and reaches the visitor store.
     *
     * user_name and user_email are ordinary custom user properties (v2 offers
     * site authors event and user scope and nothing else, and a value
     * describing the PERSON is the second). user_id is the identity field
     * that has a column.
     *
     * So the path under test is the `vps_` one, the same path any other user
     * property takes.
     */
    public function testADisplayNameIsAUserProperty(): void
    {
        $visitor = $this->uniqueGuid();

        $this->firePageView([
            'visitor_id'    => $visitor,
            'vps_user_name' => 'Owner',
        ]);

        $store = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $store->load($visitor, 'visitor_id');

        $this->assertTrue($store->wasPersisted(), 'no visitor record was written');

        $properties = json_decode((string) $store->get('properties'), true) ?: [];

        $this->assertSame('Owner', $properties['user_name']['v'] ?? null,
            'a user property must reach the visitor store under its bare name');

        $this->assertArrayHasKey('ts', (array) ($properties['user_name'] ?? []),
            'and carry when it was set, which is what makes a temporal value answerable');
    }

    /**
     * And the bare name an OLDER tracker sends still lands there.
     *
     * setUserName() wrote the visitor cookie and the value rode every beacon as
     * `user_name`, with no prefix. That name now declares nothing, so without a
     * bridge admitRequestParams() would drop it -- conf/beacon_compat.php renames
     * it onto vps_user_name, which is the shape the current tracker sends directly.
     */
    public function testAnOlderTrackersBareUserNameIsBridged(): void
    {
        $visitor = $this->uniqueGuid();

        $this->firePageView([
            'visitor_id' => $visitor,
            'user_name'  => 'Colleague',
        ]);

        $store = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $store->load($visitor, 'visitor_id');

        $properties = json_decode((string) $store->get('properties'), true) ?: [];

        $this->assertSame('Colleague', $properties['user_name']['v'] ?? null,
            'the compat rename did not reach the visitor store');
    }

    /**
     * A beacon's user_id, user_name and user_email are stored as it sent them:
     * user_id in its column, the other two in the visitor store. A 1.x
     * tracker's email_address is renamed onto user_email.
     */
    public function testTheIdentityFieldsAreStoredAsSent(): void
    {
        $visitor = $this->uniqueGuid();

        $row = $this->firePageView([
            'visitor_id'    => $visitor,
            'user_id'       => 'person-42',
            'vps_user_name' => 'Display Name',
            'email_address' => 'person@example.test',
        ])['page_view'];

        $this->assertSame('person-42', $row['user_id']);

        $store = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $store->load($visitor, 'visitor_id');

        $properties = json_decode((string) $store->get('properties'), true) ?: [];

        $this->assertSame('Display Name', $properties['user_name']['v'] ?? null);
        $this->assertSame('person@example.test', $properties['user_email']['v'] ?? null);
    }

    /**
     * Line items nest as a real array, so JSON_TABLE can read one row per item.
     *
     * ct_line_items arrives from the wire as JSON TEXT, and Sanitize::cleanJson()
     * validates it and hands the text back. Assigned straight into the params map,
     * json_encode() would escape it a second time and the value at $.items would be
     * one scalar string, which JSON_TABLE over '$.items[*]' cannot expand. Asserted
     * both ways: the document nests, and the server can expand it.
     */
    public function testLineItemsNestAndExpandWithJsonTable(): void
    {
        $order = 'items-' . $this->uniqueGuid();

        $items = [
            [ 'sku' => 'SKU-A', 'name' => 'Widget', 'price' => 10.20, 'quantity' => 2 ],
            [ 'sku' => 'SKU-B', 'name' => 'Gadget', 'price' => 5.50,  'quantity' => 1 ],
        ];

        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'guid'          => $this->uniqueGuid(),
            'page_url'      => 'https://owa-test-site/checkout',
            'page_location' => 'https://owa-test-site/checkout',
            'page_title'    => 'Checkout',
            'ct_order_id'   => $order,
            'ct_total'      => '25.90',
            'currency'      => 'USD',
            'ct_line_items' => json_encode($items),
        ]);

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $row = (array) $db->get_row(sprintf(
            "SELECT id, params FROM owa_event_raw WHERE site_id = '%s' AND session_id = %d "
            . "AND event_type = 'purchase'", $this->site, (int) $session));

        $this->assertNotEmpty($row, 'the purchase was not stored');
        $this->trackForCleanup('base.event_raw', (string) $row['id'], 'id');

        $params = json_decode((string) $row['params'], true);

        $this->assertIsArray($params['items'] ?? null,
            'items must nest as an array; a JSON string here is the double-encoding bug');

        $this->assertCount(2, $params['items']);
        $this->assertSame('SKU-A', $params['items'][0]['sku']);

        /*
         * AND THE SERVER CAN EXPAND IT. The shape above could be right while the
         * query the Products report needs still fails, so this asks MySQL rather
         * than trusting the document.
         */
        $expanded = (array) $db->get_results(sprintf(
            "SELECT li.sku, li.quantity FROM owa_event_raw e,"
            . " JSON_TABLE(e.params, '$.items[*]' COLUMNS ("
            . "   sku VARCHAR(64) PATH '$.sku',"
            . "   quantity INT PATH '$.quantity')) li"
            . " WHERE e.site_id = '%s' AND e.session_id = %d AND e.event_type = 'purchase'"
            . " ORDER BY li.sku", $this->site, (int) $session));

        $this->assertCount(2, $expanded,
            'JSON_TABLE must yield one row per line item');

        $first = (array) $expanded[0];

        $this->assertSame('SKU-A', $first['sku']);
        $this->assertEquals(2, $first['quantity']);
    }

    /**
     * Line items as the tracker sends them: bracketed keys, which PHP parses
     * into an array of strings. They were handed to json_decode() as they were,
     * which threw, and the purchase was not stored.
     */
    public function testLineItemsSentAsBracketedKeysAreStored(): void
    {
        $order   = 'bracket-' . $this->uniqueGuid();
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'guid'          => $this->uniqueGuid(),
            'page_url'      => 'https://owa-test-site/checkout',
            'page_location' => 'https://owa-test-site/checkout',
            'page_title'    => 'Checkout',
            'ct_order_id'   => $order,
            'ct_total'      => '25.90',
            'currency'      => 'USD',
            'ct_line_items' => [
                [ 'item_id' => 'SKU-A', 'price' => '10.20', 'quantity' => '2' ],
                [ 'item_id' => 'SKU-B', 'price' => '5.50',  'quantity' => '1' ],
            ],
        ]);

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $row = (array) $db->get_row(sprintf(
            "SELECT id, params FROM owa_event_raw WHERE site_id = '%s' AND session_id = %d "
            . "AND event_type = 'purchase'", $this->site, (int) $session));

        $this->assertNotEmpty($row, 'the purchase was not stored');
        $this->trackForCleanup('base.event_raw', (string) $row['id'], 'id');

        $params = json_decode((string) $row['params'], true);

        $this->assertSame(['SKU-A', 'SKU-B'], array_column($params['items'] ?? [], 'item_id'));
    }

    /**
     * The referrer is read for its host and its query, and edited no further.
     *
     * The host is what the cube pass classifies source and medium from, so it is
     * the reading that has to be there. Beyond that the URL is SOMEBODY ELSE'S,
     * and canonicalising it with this install's directory index pages or filtering it
     * against OWA's own and the campaign parameters would be a category error --
     * their ?q=shoes is the search term, not plumbing to strip. Only the names
     * query_string_filters lists are removed from it (the test below).
     */
    public function testTheReferrerIsReadForItsHostAndQuery(): void
    {
        $row = $this->firePageView()['page_view'];

        $this->assertSame('https://www.example.net/x?q=shoes', $row['referer_url'],
            'the referrer is stored exactly as the browser sent it');

        $this->assertSame('www.example.net', $row['referer_host']);
        $this->assertSame('q=shoes', $row['referer_query'],
            'their parameter survives -- the dropped list is this site\'s, not theirs');
    }

    /**
     * Fire a landing page view with query_string_filters set install-wide.
     *
     * @return array the rows, keyed by event_type
     */
    private function firePageViewFiltered(string $filters, array $override): array
    {
        $before = \OWA\Core\CoreAPI::getSetting('base', 'query_string_filters');
        \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', $filters);

        try {
            return $this->firePageView($override);
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', $before);
        }
    }

    /**
     * A query_string_filters parameter is removed from every URL a row stores
     * whole -- page_location, referer_url, referer_query -- on the landing
     * page view and the markers materialised beside it, after the campaign
     * tags have been read: owa_campaign filtered out of the URL is still the
     * session's campaign.
     *
     * @covers-setting base.query_string_filters
     */
    public function testQueryStringFiltersLeaveEveryStoredUrl(): void
    {
        $rows = $this->firePageViewFiltered('email, owa_campaign', [
            'page_url'      => 'https://owa-test-site/v2/a?owa_campaign=spring&email=a%40b.test&keep=me',
            'page_location' => 'https://owa-test-site/v2/a?owa_campaign=spring&email=a%40b.test&keep=me',
            'HTTP_REFERER'  => 'https://www.example.net/x?email=a%40b.test&q=shoes',
        ]);

        $this->assertArrayHasKey('session_start', $rows);

        foreach (['page_view', 'session_start'] as $type) {
            $row = $rows[$type];

            $this->assertSame('https://owa-test-site/v2/a?keep=me', $row['page_location'], $type);
            $this->assertSame('https://www.example.net/x?q=shoes', $row['referer_url'], $type);
            $this->assertSame('q=shoes', $row['referer_query'], $type);
            $this->assertSame('keep=me', $row['page_query'], $type);
            $this->assertSame('spring', $row['tagged_campaign'], $type . ': the tag is read before it is removed');
        }
    }

    /** With a filter set, a URL that names none of its parameters is stored byte for byte. */
    public function testAUrlNamingNoFilteredParameterIsStoredAsItArrived(): void
    {
        $page    = 'https://owa-test-site/v2/a?keep=me&&two=a+b%20c';
        $referer = 'https://www.example.net/x?q=shoes&&page=2';

        $row = $this->firePageViewFiltered('email', [
            'page_url'      => $page,
            'page_location' => $page,
            'HTTP_REFERER'  => $referer,
        ])['page_view'];

        $this->assertSame($page, $row['page_location']);
        $this->assertSame($referer, $row['referer_url']);
        $this->assertSame('q=shoes&&page=2', $row['referer_query']);
    }

    /**
     * An off-site click's target host, so outbound is a comparison rather than a
     * string test.
     *
     * target_host is derived AFTER makeUrlCanonical() has been over target_url,
     * which the property scopes settle: target_url is client-set and target_host
     * is event-set, so the filter has run by the time the host is read. The two
     * therefore cannot disagree about which URL they describe.
     */
    public function testAClickReadsItsTargetHost(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('dom.click', [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'page_url'      => 'https://owa-test-site/v2/a',
            'page_location' => 'https://owa-test-site/v2/a',
            'target_url'    => 'https://shop.example.org/cart?sku=9',
            'fsts'          => time(),
            'sts'           => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['click'] ?? null;

        $this->assertNotNull($row, 'dom.click stores a row named click');

        $this->assertSame('shop.example.org', $row['target_host']);
        $this->assertSame('owa-test-site', $row['host'],
            'and the page host is the page\'s, not the target\'s');
    }

    /**
     * Where on the clicked element, which the heatmap draws a click by: stored
     * as sent when it is a whole anchor, and dropped when it would not fit its
     * columns -- strict mode would otherwise refuse the whole click.
     *
     * @dataProvider anchorProvider
     */
    public function testAClickStoresWhereOnItsElementItLanded(array $sent, array $stored): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('dom.click', $sent + [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'page_url'      => 'https://owa-test-site/v2/a',
            'page_location' => 'https://owa-test-site/v2/a',
            'click_x'       => '120',
            'click_y'       => '340',
            'page_width'    => '1280',
            'page_height'   => '800',
            'fsts'          => time(),
            'sts'           => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['click'] ?? null;

        $this->assertNotNull($row, 'the click was stored');
        $this->assertSame([1280, 800], [(int) $row['page_width'], (int) $row['page_height']],
            'the viewport the click was made in, as sent');
        $this->assertSame($stored, [
            'element_anchor' => $row['element_anchor'] === null ? null : (string) $row['element_anchor'],
            'anchor_x'       => $row['anchor_x'] === null ? null : (int) $row['anchor_x'],
            'anchor_y'       => $row['anchor_y'] === null ? null : (int) $row['anchor_y'],
        ]);
        $this->assertSame(120, (int) $row['click_x'], 'and the page coordinate beside it');
    }

    public static function anchorProvider(): array
    {
        return [
            'a whole anchor' => [
                ['element_anchor' => '9007199254740991', 'anchor_x' => '250', 'anchor_y' => '1000'],
                ['element_anchor' => '9007199254740991', 'anchor_x' => 250, 'anchor_y' => 1000],
            ],
            'a point past the box' => [
                ['element_anchor' => '12345', 'anchor_x' => '99999', 'anchor_y' => '5'],
                ['element_anchor' => null, 'anchor_x' => null, 'anchor_y' => 5],
            ],
            'none sent' => [
                [],
                ['element_anchor' => null, 'anchor_x' => null, 'anchor_y' => null],
            ],
        ];
    }

    /**
     * The row stores whether the click left the site; THE CLIENT decides it.
     *
     * A server derivation off target_url's host against page_location's would only
     * serve a sender shaped like a browser -- a non-web client has neither property
     * and still knows whether what it raised left the property -- and only the
     * client can see the DOM, where an href may have been rewritten by script. The
     * host-comparison rules are asserted against OWATracker.isOutboundUrl().
     *
     * What is left here is the mapping, and it has a real edge: the column is
     * NOT NULL, so a beacon that says nothing must land as 0 rather than aborting
     * the insert under strict mode.
     *
     * @dataProvider outboundProvider
     */
    public function testTheRowStoresTheOutboundFlagTheBeaconSent(
        $sent, int $expected, string $because): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $properties = [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'page_url'      => 'https://owa-test-site/v2/a',
            'page_location' => 'https://owa-test-site/v2/a',
            'target_url'    => 'https://shop.example.org/cart?sku=9',
            'fsts'          => time(),
            'sts'           => time(),
            'num_prior_sessions' => 0,
        ];

        if ($sent !== null) {
            $properties['is_outbound'] = $sent;
        }

        $this->fireEvent('dom.click', $properties);

        $row = $this->rowsFor($this->site, $visitor, $session)['click'] ?? null;

        $this->assertNotNull($row, 'dom.click stores a row named click');
        $this->assertSame($expected, (int) $row['is_outbound'], $because);
    }

    /** @return array<string,array{0:mixed,1:int,2:string}> */
    public static function outboundProvider(): array
    {
        return [
            'the beacon says it left' => [
                1, 1, 'what the client decided is what the row records'],
            'the beacon says it did not' => [
                0, 0, 'and 0 is a reading, not an absence'],
            "'0' off a query string" => [
                '0', 0, 'the wire carries strings, and "0" is not truthy'],
            /*
             * THE EDGE. A tracker too old to send it, or any sender that omits it,
             * must land as 0: the column is NOT NULL and strict mode aborts the
             * whole insert on a NULL. beacon_version on the same row says which
             * generation wrote it, so the 0 is not mistaken for a measurement.
             */
            'the beacon says nothing' => [
                null, 0, 'absence is stored as 0 because the column is NOT NULL'],
        ];
    }

    /**
     * A FILE DOWNLOAD IS NOT OUTBOUND, however far away the file is.
     *
     * classifyClickTarget() raises file_download beside the click and sets
     * target_url on it, so the download row carries a target host like the click
     * does -- and a PDF linked from a CDN stored is_outbound = 1, claiming a
     * departure that never happened. The visitor stayed on the page and a file
     * arrived.
     *
     * `events` in the registry cannot enforce this: setTrackerProperties() walks
     * the whole derived map for every event and does not read it, so the gate has
     * to be in the callback. This is the test that says which.
     *
     * The target host is still recorded, so "which hosts do our downloads come
     * from" survives; only the verdict about leaving is withheld.
     */
    public function testAFileDownloadIsNotAnOutboundClick(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('file_download', [
            'site_id'        => $this->site,
            'visitor_id'     => $visitor,
            'session_id'     => $session,
            'page_url'       => 'https://owa-test-site/v2/docs',
            'page_location'  => 'https://owa-test-site/v2/docs',
            // Another host entirely, which is what a CDN-hosted asset looks like.
            'target_url'     => 'https://cdn.example.org/files/guide.pdf',
            'file_extension' => 'pdf',
            'file_name'      => '/files/guide.pdf',
            'fsts'           => time(),
            'sts'            => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['file_download'] ?? null;

        $this->assertNotNull($row, 'file_download stores a row');

        $this->assertSame(0, (int) $row['is_outbound'],
            'a download is a file arriving, not the visitor leaving');

        $this->assertSame('cdn.example.org', $row['target_host'],
            'and the target host is still recorded -- the only thing withheld is the '
            . 'verdict about whether the visitor left');
    }

    /**
     * The download's name and extension are COLUMNS, and are not also in params.
     *
     * A params key is unreportable until a site registers it as a custom
     * dimension, so as params a downloads report would cost every install one of
     * its 20 registration slots for a value OWA set itself.
     *
     * NOT ALSO IN THE BAG is the half worth asserting. params() is built from the
     * registry's param destinations, so moving one to `column` should take it out
     * of the JSON -- and a value in both places is two authorities for one fact.
     *
     * The element and form params are NOT promoted, and the same row proves it:
     * element_class is still only in the bag.
     */
    public function testTheDownloadNameAndExtensionAreColumns(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('file_download', [
            'site_id'           => $this->site,
            'visitor_id'        => $visitor,
            'session_id'        => $session,
            'page_url'          => 'https://owa-test-site/v2/docs',
            'page_location'     => 'https://owa-test-site/v2/docs',
            'target_url'        => 'https://owa-test-site/files/guide.pdf',
            'file_name'         => '/files/guide.pdf',
            'file_extension'    => 'pdf',
            'fsts'              => time(),
            'sts'               => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['file_download'] ?? null;

        $this->assertNotNull($row, 'file_download stores a row');

        // The PATH, which is what the tracker cuts: as a basename, two files of
        // the same name in different folders were one row of a downloads report.
        $this->assertSame('/files/guide.pdf', $row['file_name']);
        $this->assertSame('pdf', $row['file_extension']);

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertArrayNotHasKey('file_name', $params,
            'a promoted property must leave the bag, or one fact has two authorities');
        $this->assertArrayNotHasKey('file_extension', $params);
    }

    /**
     * A download says which link: the link's id in element_id, its text in
     * params, as on the click that raised it. Two links to one file are then
     * two rows of a downloads-by-link breakdown instead of one.
     */
    public function testADownloadCarriesTheLinksIdAndText(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('file_download', [
            'site_id'            => $this->site,
            'visitor_id'         => $visitor,
            'session_id'         => $session,
            'page_url'           => 'https://owa-test-site/v2/docs',
            'page_location'      => 'https://owa-test-site/v2/docs',
            'target_url'         => 'https://owa-test-site/files/guide.pdf',
            'file_name'          => '/files/guide.pdf',
            'file_extension'     => 'pdf',
            'dom_element_id'     => 'header-cta',
            'dom_element_text'   => 'Get the guide',
            'fsts'               => time(),
            'sts'                => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['file_download'] ?? null;

        $this->assertNotNull($row, 'file_download stores a row');
        $this->assertSame('header-cta', $row['element_id']);

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertSame('Get the guide', $params['element_text'] ?? null);
    }

    /**
     * The search term is a COLUMN, and not also in params, so "what do people
     * search this site for" needs no custom dimension registration -- one of a
     * Property's twenty slots spent on a value OWA set itself.
     */
    public function testTheSearchTermIsAColumn(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('view_search_results', [
            'site_id'        => $this->site,
            'visitor_id'     => $visitor,
            'session_id'     => $session,
            'page_url'       => 'https://owa-test-site/search?q=table+partitioning',
            'page_location'  => 'https://owa-test-site/search?q=table+partitioning',
            'search_term'    => 'table partitioning',
            'fsts'           => time(),
            'sts'            => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['view_search_results'] ?? null;

        $this->assertNotNull($row, 'view_search_results stores a row');
        $this->assertSame('table partitioning', $row['search_term']);

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertArrayNotHasKey('search_term', $params,
            'a promoted property must leave the bag, or one fact has two authorities');
    }

    /**
     * Fire one event of a type with the page context and read back its rows.
     *
     * @return array<string, array<string, mixed>> rows by event_type
     */
    private function fireOne(string $type, array $props, ?string $visitor = null, ?string $session = null): array
    {
        $visitor = $visitor ?? $this->uniqueGuid();
        $session = $session ?? $this->uniqueSessionId();

        $this->fireEvent($type, $props + [
            'site_id'            => $this->site,
            'visitor_id'         => $visitor,
            'session_id'         => $session,
            'page_url'           => 'https://owa-test-site/v2/signup',
            'page_location'      => 'https://owa-test-site/v2/signup',
            'fsts'               => time(),
            'sts'                => time(),
            'num_prior_sessions' => 0,
        ]);

        return $this->rowsFor($this->site, $visitor, $session);
    }

    /**
     * An uncaught error: its message and file in params as text, its line as
     * a number, on one exception row.
     */
    public function testAnExceptionStoresItsDescriptionSourceAndLine(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $row = $this->fireOne('exception', [
            'eps_description' => 'TypeError: cart is undefined',
            'eps_source'      => 'https://owa-test-site/js/app.js',
            'epn_line'        => '42',
        ], $visitor, $session)['exception'] ?? null;

        $this->assertNotNull($row, 'the exception is stored');

        $count = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            "SELECT COUNT(*) AS n FROM owa_event_raw WHERE site_id = '%s' AND visitor_id = %d AND session_id = %d"
          . " AND event_type = 'exception'", $this->site, (int) $visitor, (int) $session));
        $this->assertSame(1, (int) ((array) $count)['n'], 'one row');

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertSame('TypeError: cart is undefined', $params['description'] ?? null);
        $this->assertSame('https://owa-test-site/js/app.js', $params['source'] ?? null);
        $this->assertSame(42, $params['line'] ?? null, 'the line is a number');
    }

    /** The scroll depth is a column, and not also in params. */
    public function testTheScrollDepthIsAColumn(): void
    {
        $row = $this->fireOne('scroll', ['scroll_depth' => '50'])['scroll'] ?? null;

        $this->assertNotNull($row, 'the scroll is stored');
        $this->assertSame(50, (int) $row['scroll_depth']);
        $this->assertArrayNotHasKey('scroll_depth', (array) json_decode((string) $row['params'], true));
    }

    /**
     * A form's beacons, form_start then form_submit, as the tracker sends them:
     * each property in params under its own key, the counts as numbers, and
     * each event only with the properties it declares.
     */
    public function testAFormsStartAndSubmitStoreTheirPropertiesInParams(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();
        $form = [
            'form_id'          => 'signup',
            'form_name'        => 'newsletter-signup',
            'form_length'      => '4',
            'form_destination' => 'https://owa-test-site/v2/send?owa_state=v.1.s.2&keep=1#done',
        ];

        $this->fireOne('form_start', $form + [
            'first_field_id'       => 'signup-email',
            'first_field_name'     => 'email',
            'first_field_type'     => 'email',
            'first_field_position' => '2',
            'form_submit_text'     => 'not on a start',
        ], $visitor, $session);

        $rows = $this->fireOne('form_submit', $form + [
            'form_submit_text' => 'Join now',
            'first_field_id'   => 'not on a submit',
        ], $visitor, $session);

        $this->assertArrayHasKey('form_start', $rows);
        $this->assertArrayHasKey('form_submit', $rows);

        $start  = (array) json_decode((string) $rows['form_start']['params'], true);
        $submit = (array) json_decode((string) $rows['form_submit']['params'], true);

        foreach (['form_start' => $start, 'form_submit' => $submit] as $type => $params) {
            $this->assertSame('signup', $params['form_id'] ?? null, $type);
            $this->assertSame('newsletter-signup', $params['form_name'] ?? null, $type);
            $this->assertSame(4, $params['form_length'] ?? null, "$type: the length is a number");
            $this->assertSame('https://owa-test-site/v2/send?keep=1', $params['form_destination'] ?? null,
                "$type: the destination is filtered as a page URL is");
        }

        $this->assertSame('signup-email', $start['first_field_id'] ?? null);
        $this->assertSame('email', $start['first_field_name'] ?? null);
        $this->assertSame('email', $start['first_field_type'] ?? null);
        $this->assertSame(2, $start['first_field_position'] ?? null, 'the position is a number');
        $this->assertArrayNotHasKey('form_submit_text', $start, 'form_start does not declare it');

        $this->assertSame('Join now', $submit['form_submit_text'] ?? null);
        $this->assertArrayNotHasKey('first_field_id', $submit, 'form_submit does not declare it');
    }

    /** A form count that is not a number is absent, not 0. */
    public function testAFormCountThatIsNotANumberIsAbsent(): void
    {
        $row = $this->fireOne('form_start', [
            'form_id'              => 'signup',
            'form_length'          => 'four',
            'first_field_position' => 'abc',
        ])['form_start'] ?? null;

        $this->assertNotNull($row, 'the form_start is stored');

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertSame('signup', $params['form_id'] ?? null);
        $this->assertArrayNotHasKey('form_length', $params);
        $this->assertArrayNotHasKey('first_field_position', $params);
    }

    /**
     * AND THE ELEMENT PARAMS STAY IN THE BAG -- the other half of the decision.
     *
     * Only file_name and file_extension are columns. Most installs will never
     * group by an element class or name, and a column is width on every row of
     * every Property whether anyone reads it or not: promoting nine of these
     * would take the custom-dimension ceiling from 62 to 37 on MySQL 8.4.
     * A site that does want one registers it, which is the route its own values
     * take.
     *
     * So this asserts a NON-promotion, which is the kind of decision that
     * otherwise erodes one column at a time.
     */
    public function testTheElementParamsStayInTheBag(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('dom.click', [
            'site_id'           => $this->site,
            'visitor_id'        => $visitor,
            'session_id'        => $session,
            'page_url'          => 'https://owa-test-site/v2/a',
            'page_location'     => 'https://owa-test-site/v2/a',
            'target_url'        => 'https://owa-test-site/v2/b',
            'dom_element_class' => 'download-link',
            'dom_element_name'  => 'cta',
            'dom_element_text'  => 'Get the guide',
            'fsts'              => time(),
            'sts'               => time(),
            'num_prior_sessions' => 0,
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['click'] ?? null;

        $this->assertNotNull($row, 'dom.click stores a row');

        $params = (array) json_decode((string) $row['params'], true);

        $this->assertSame('download-link', $params['element_class'] ?? null);
        $this->assertSame('cta', $params['element_name'] ?? null);
        $this->assertSame('Get the guide', $params['element_text'] ?? null);

        // And none of the three gained a column on the way.
        $columns = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns();

        foreach (['element_class', 'element_name', 'element_text'] as $name) {
            $this->assertNotContains($name, $columns,
                "$name is a param by decision, not an oversight -- see Update054.");
        }
    }

    /**
     * And every other event answers 0 rather than NULL.
     *
     * The column is NOT NULL because a boolean holding three values groups as
     * three things, and the boolean formatter renders NULL and 0 both as 'No' --
     * two GROUP BY buckets under one label. A page_view is not an outbound click,
     * so 0 is the true answer rather than a stand-in for one.
     */
    public function testANonClickIsNotAnOutboundClick(): void
    {
        $row = $this->firePageView()['page_view'];

        $this->assertNotNull($row['is_outbound'],
            'is_outbound is NOT NULL, and strict mode aborts an insert that hands it NULL');

        $this->assertSame(0, (int) $row['is_outbound']);
    }

    /**
     * The path collapses, so one page is one row in a page report.
     *
     * /store, /store/ and /store/index.html are the case v1 handles and v2 did
     * not until this. The URL itself is still stored as it arrived.
     */
    public function testThePagePathIsCanonicalisedAndTheUrlIsNot(): void
    {
        $row = $this->firePageView([
            'page_location' => 'https://owa-test-site/v2/store/?keep=me',
        ])['page_view'];

        $this->assertSame('/v2/store', $row['page_path'], 'the trailing slash is collapsed');

        $this->assertStringContainsString('/v2/store/', $row['page_location'],
            'and the URL still says exactly what arrived');
    }

    /**
     * A directory index page collapses with no setting stored: the default list
     * names index.html. Set for this request, so a list the install stored does
     * not decide it.
     */
    public function testADirectoryIndexPageIsCollapsed(): void
    {
        $before = \OWA\Core\CoreAPI::getSetting('base', 'directory_index_pages');

        \OWA\Core\CoreAPI::setSetting('base', 'directory_index_pages',
            \OWA\Module\Base\Classes\V2Event::DIRECTORY_INDEX_PAGES);

        try {
            $row = $this->firePageView([
                'page_location' => 'https://owa-test-site/v2/store/index.html?keep=me',
            ])['page_view'];

            $this->assertSame('/v2/store', $row['page_path']);
            $this->assertStringContainsString('/v2/store/index.html', $row['page_location']);

        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'directory_index_pages', $before);
        }
    }

    /**
     * Ingest transcribes what the URL claimed and stops. The reading over it --
     * organic search, social, referral, direct -- is a table that gets
     * corrected, so it belongs on the denormalised row where a fix can be
     * re-applied.
     */
    public function testTaggedValuesAreTranscribedAndNotClassified(): void
    {
        $row = $this->firePageView()['page_view'];

        $this->assertSame('spring', $row['tagged_campaign']);
        $this->assertNull($row['tagged_medium'],
            'The URL carried no medium, so nothing is written -- not a guess from the referrer.');

        $this->assertArrayNotHasKey('source', $row);
        $this->assertArrayNotHasKey('medium', $row);
    }

    /**
     * applyStorageDefault() looks the sentinel up by PROPERTY NAME across every
     * registered map, with no notion of which entity is being written -- so a
     * column that did not opt out would store language, host and page_title as the
     * literal '(not set)'.
     */
    public function testAbsenceIsStoredAsNull(): void
    {
        $row = $this->firePageView(['language' => ''])['page_view'];

        foreach (['language', 'user_id', 'content_group', 'consent_state',
                  'currency', 'target_url'] as $column) {
            $this->assertNull($row[$column],
                "$column was absent, and absence is NULL -- never '(not set)' and never ''.");
        }
    }

    /**
     * A numeric column that cannot store NULL has no way to say "absent",
     * because 0 is a real number. A beacon carrying no client clock is not a
     * beacon reporting zero skew.
     */
    public function testAnAbsentNumberIsNullAndNotZero(): void
    {
        $row = $this->firePageView()['page_view'];

        $this->assertNull($row['engagement_msec']);
        $this->assertNull($row['scroll_depth']);
    }

    /**
     * params holds only what cannot be a column, and only what the event type
     * actually carries. A flat list of declared names collected numeric_value
     * -- registered with a default of 0 -- onto every page view.
     */
    public function testParamsCarryNothingTheEventDoesNotHave(): void
    {
        $this->assertNull($this->firePageView()['page_view']['params']);
    }

    public function testCustomVariablesAreCarriedByName(): void
    {
        $row = $this->firePageView(['cv1' => 'author=ada'])['page_view'];

        $this->assertNotNull($row['params']);
        $this->assertSame(['author' => 'ada'], json_decode($row['params'], true),
            'Keyed by name, not by the numbered slot 1.x reports as a dimension.');
    }

    public function testTheVisitorStoreGetsTheFirstSessionsAcquisition(): void
    {
        $rows = $this->firePageView();

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $row = (array) $db->get_row(sprintf(
            'SELECT * FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame('spring', $row['acq_campaign']);
        $this->assertSame('https://www.example.net/x?q=shoes', $row['acq_referer_url'],
            'the acquisition keeps the referrer whole, query included');
        /*
         * Derived from the ROW's own date, not from today's. An earlier test in
         * the suite moves the request container's clock -- which is what
         * yyyymmdd is stamped from -- so asserting date('Ym') passes alone and
         * fails in a full run, for a reason that has nothing to do with this
         * code. The invariant is that last_seen is the period of the event that
         * created the row.
         */
        $this->assertSame(
            (int) substr((string) $rows['page_view']['yyyymmdd'], 0, 6),
            (int) $row['last_seen'],
            'last_seen stores a PERIOD, so it changes at most once per visitor per month.');
    }

    /**
     * A LANDING WITH NO TAGS AND NO REFERRER IS DIRECT, and is written as a
     * captured acquisition with nothing in it: acq_ts set, which the build
     * reads as direct rather than as the sentinel.
     */
    public function testADirectLandingWritesADirectAcquisition(): void
    {
        $rows = $this->firePageView([
            'page_url'      => 'https://owa-test-site/v2/plain',
            'page_location' => 'https://owa-test-site/v2/plain',
            'landing_url'   => 'https://owa-test-site/v2/plain',
            'HTTP_REFERER'  => '',
        ]);

        $this->assertArrayHasKey('first_visit', $rows, 'the fixture is a landing');

        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT * FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame((string) $rows['page_view']['ts'], (string) ($row['acq_ts'] ?? ''),
            'captured, at the landing');

        foreach (['acq_source', 'acq_medium', 'acq_campaign', 'acq_ad', 'acq_search_terms',
                  'acq_referer_url', 'acq_referer_host'] as $column) {
            $this->assertNull($row[$column], $column);
        }
    }

    /**
     * AN UNTAGGED LANDING FROM A SEARCH ENGINE stores the engine's terms as the
     * acquisition's, read as the cube reads a session's (Cube\SearchTermsStep).
     */
    public function testAnOrganicLandingStoresTheEnginesTerms(): void
    {
        $rows = $this->firePageView([
            'page_url'      => 'https://owa-test-site/v2/found',
            'page_location' => 'https://owa-test-site/v2/found',
            'landing_url'   => 'https://owa-test-site/v2/found',
            'HTTP_REFERER'  => 'https://yandex.ru/search/?text=open+web+analytics',
        ]);

        $this->assertArrayHasKey('first_visit', $rows, 'the fixture is a landing');

        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT * FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame('open web analytics', $row['acq_search_terms']);
        $this->assertSame('yandex.ru', $row['acq_referer_host']);
        $this->assertNull($row['acq_source'], 'untagged');
    }

    /**
     * ANY OTHER EVENT WITH NOTHING GETS NO ROW. The tags ride the landing
     * alone, so a later event of the first session with neither tags nor a
     * referrer says nothing -- and a row written from it would block a tagged
     * landing arriving late on a queue drain, permanently and silently.
     */
    public function testANonLandingEventWithNothingWritesNoRow(): void
    {
        $rows = $this->firePageView([
            'page_url'               => 'https://owa-test-site/v2/second-page',
            'page_location'          => 'https://owa-test-site/v2/second-page',
            'HTTP_REFERER'           => '',
            'is_new_session_start'   => false,
            'is_new_visitor_created' => false,
        ]);

        $this->assertArrayNotHasKey('first_visit', $rows, 'the fixture is not a landing');

        $count = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT COUNT(*) AS n FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame(0, (int) $count['n']);
    }

    /**
     * A tagged landing with no referrer, as from an email client that sends
     * none: the tags are the acquisition.
     */
    public function testATaggedLandingWithNoReferrerWritesItsTags(): void
    {
        $rows = $this->firePageView([
            'HTTP_REFERER' => '',
        ]);

        $this->assertArrayHasKey('first_visit', $rows, 'the fixture is a landing');

        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT * FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame('spring', $row['acq_campaign'] ?? null);
        $this->assertNull($row['acq_referer_host']);
    }

    /**
     * Only the landing writes the acquisition. A later page view of the first
     * session refers from the site's own landing page: a row written from it
     * read as direct, and the tagged landing, arriving after it out of order,
     * was ignored.
     */
    public function testANonLandingEventWithAnInternalReferrerWritesNoRow(): void
    {
        $rows = $this->firePageView([
            'page_url'               => 'https://owa-test-site/v2/second-page',
            'page_location'          => 'https://owa-test-site/v2/second-page',
            'HTTP_REFERER'           => 'https://owa-test-site/v2/landing',
            'is_new_session_start'   => false,
            'is_new_visitor_created' => false,
        ]);

        $this->assertArrayNotHasKey('first_visit', $rows, 'the fixture is not a landing');
        $this->assertNull($rows['page_view']['referer_host'], 'the site is not its own referrer');

        $count = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT COUNT(*) AS n FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame(0, (int) $count['n']);
    }

    /**
     * Nor does a later event with an external referrer, a visitor coming back
     * mid-session from another site: that is not how they arrived.
     */
    public function testANonLandingEventWithAnExternalReferrerWritesNoRow(): void
    {
        $rows = $this->firePageView([
            'page_url'               => 'https://owa-test-site/v2/third-page',
            'page_location'          => 'https://owa-test-site/v2/third-page',
            'HTTP_REFERER'           => 'https://www.example.net/forum/thread',
            'is_new_session_start'   => false,
            'is_new_visitor_created' => false,
        ]);

        $this->assertArrayNotHasKey('first_visit', $rows, 'the fixture is not a landing');
        $this->assertSame('www.example.net', $rows['page_view']['referer_host']);

        $count = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf(
            'SELECT COUNT(*) AS n FROM owa_visitor_acquisition WHERE visitor_id = %d',
            (int) $rows['page_view']['visitor_id']));

        $this->assertSame(0, (int) $count['n']);
    }

    /**
     * An `eps_` property lands in params, by name, with the prefix stripped.
     *
     * The prefix is how the beacon says which scope a value belongs to, so this
     * needs no allowlist -- unlike the per-event-type params, which are names
     * the release knows.
     */
    public function testAnEventPropertyLandsInParamsUnderItsBareName(): void
    {
        $rows = $this->firePageView(['eps_coupon_code' => 'SPRING']);

        $params = json_decode($rows['page_view']['params'], true);

        $this->assertSame('SPRING', $params['coupon_code'] ?? null);
        $this->assertArrayNotHasKey('eps_coupon_code', $params,
            'the prefix is routing, not part of the name');
    }

    /** A `vps_` property goes to the visitor store, not to params. */
    public function testAUserPropertyGoesToTheVisitorStoreAndNotToParams(): void
    {
        $visitor = $this->uniqueGuid();

        $rows = $this->firePageView([
            'visitor_id' => $visitor,
            'vps_plan'   => 'enterprise',
        ]);

        $params = json_decode((string) $rows['page_view']['params'], true) ?: [];

        $this->assertArrayNotHasKey('plan', $params, 'a user property is not an event param');
        $this->assertArrayNotHasKey('vps_plan', $params);

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->load($visitor, 'visitor_id');

        $stored = json_decode((string) $entity->get('properties'), true);

        $this->assertSame('enterprise', $stored['plan']['v'] ?? null);
        $this->assertSame(
            (int) $rows['page_view']['ts'],
            (int) ($stored['plan']['ts'] ?? 0),
            'and it carries when it was set'
        );
    }

    /**
     * Last value wins, but an OLDER beacon never displaces a newer value.
     *
     * A queue drain can deliver events out of order; without the timestamp
     * guard the last one WRITTEN would win rather than the last one SET.
     */
    public function testAnOlderBeaconNeverOverwritesANewerProperty(): void
    {
        $visitor = $this->uniqueGuid();

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id' => $visitor,
            'site_id'    => $this->site,
            'properties' => json_encode([
                'plan' => ['v' => 'newer', 'ts' => (int) (microtime(true) * 1000000) + 60000000],
            ]),
        ]);
        $this->assertTrue($entity->create());

        $this->firePageView(['visitor_id' => $visitor, 'vps_plan' => 'older']);

        $check = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $check->load($visitor, 'visitor_id');
        $stored = json_decode((string) $check->get('properties'), true);

        $this->assertSame('newer', $stored['plan']['v'] ?? null,
            'the value set later stands, whichever beacon arrived last');
    }

    /** A second property merges rather than replacing the first. */
    public function testASecondPropertyMergesWithTheFirst(): void
    {
        $visitor = $this->uniqueGuid();

        $this->firePageView(['visitor_id' => $visitor, 'vps_plan' => 'pro']);
        $this->firePageView(['visitor_id' => $visitor, 'vps_tier' => 'gold']);

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->load($visitor, 'visitor_id');
        $stored = json_decode((string) $entity->get('properties'), true);

        $this->assertSame('pro', $stored['plan']['v'] ?? null);
        $this->assertSame('gold', $stored['tier']['v'] ?? null);
    }

    /**
     * A late first_visit still lands on a row that a property created.
     *
     * A user property can create a row for a visitor whose acquisition is unknown,
     * and a queue drain can deliver the real first_visit afterwards -- so the
     * write does not skip on row presence, which would lose the acquisition
     * permanently and silently: the placeholder hazard 2.9 refuses.
     */
    public function testALateFirstVisitFillsARowThatHasNoAcquisitionYet(): void
    {
        // A fresh id each run: this seeds a row directly, and a fixed id would
        // make create() fail the second time the suite is run against the same
        // database.
        $visitor = $this->uniqueGuid();

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id' => $visitor,
            'site_id'    => $this->site,
            'acq_ts'     => null,
            'properties' => json_encode(['plan' => ['v' => 'pro', 'ts' => 1790000000000000]]),
        ]);
        $this->assertTrue($entity->create());

        $written = $this->callWriteAcquisition($visitor);

        $this->assertTrue($written, 'the write should fill rather than skip');

        $check = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $check->load($visitor, 'visitor_id');

        $this->assertNotEmpty($check->get('acq_ts'), 'the acquisition landed');
        $this->assertNotEmpty($check->get('properties'), 'and the property survived it');
    }

    /** Once acq_ts is set, write-once still holds. */
    public function testASecondAcquisitionNeverOverwritesTheFirst(): void
    {
        $visitor = $this->uniqueGuid();

        $entity = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $entity->setProperties([
            'visitor_id' => $visitor,
            'site_id'    => $this->site,
            'acq_source' => 'first-source',
            'acq_ts'     => 1790000000000000,
        ]);
        $this->assertTrue($entity->create());

        $this->callWriteAcquisition($visitor);

        $check = \OWA\Core\CoreAPI::entityFactory('base.visitor_acquisition');
        $check->load($visitor, 'visitor_id');

        $this->assertSame('first-source', $check->get('acq_source'),
            'write-once: an acquisition already captured is never moved');
        $this->assertSame('1790000000000000', (string) $check->get('acq_ts'));
    }

    /**
     * Every site collects, with nothing to opt into: there is no
     * `v2_raw_collection` gate.
     */
    public function testEverySiteCollectsWithNoSettingToTurnOn(): void
    {
        $this->assertNotSame([], $this->firePageView(),
            'a site that was never configured for v2 still writes to owa_event_raw');
    }

    /**
     * A recording chunk is an attachment to a page view. Promoting chunks --
     * or worse, their samples -- would swamp the table: one corpus of 229,663
     * chunks carries 5,767,986 samples.
     */
    public function testDomstreamIsNotStoredAsAnEvent(): void
    {
        // Base knows nothing of recordings (BaseKnowsNothingOfDomstreamTest):
        // without the module a `domstream` event is an ordinary custom event,
        // and storing it is right.
        if ( ! \OWA\Core\CoreAPI::getSetting('domstream', 'is_active')
          || ! \OWA\Core\CoreAPI::serviceSingleton()->getMapValue('event_processors',
                \OWA\Core\CoreAPI::trackingDispatchName('domstream'))) {
            $this->markTestSkipped('the Domstream module is not active here');
        }

        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('domstream', [
            'site_id'       => $this->site,
            'visitor_id'    => $visitor,
            'session_id'    => $session,
            'page_location' => 'https://owa-test-site/v2/stream',
            'recording_id'  => $this->uniqueGuid(),
            'seq'           => 1,
            'samples'       => '[[0,"s",1]]',
        ]);

        // Where the Domstream module is active the chunk went to its tables.
        DomstreamFixtures::deleteSite($this->site);

        $this->assertSame([], $this->rowsFor($this->site, $visitor, $session));
    }

    /**
     * A PURCHASE STORES ITS REVENUE, in minor units.
     *
     * It stored NULL. row() read a property named `revenue`, which the registry
     * does not declare and no tracker sends -- the wire name is ct_total, and has
     * been since 1.x. So every purchase ever ingested by v2 recorded its currency
     * and no amount, and nothing said so because absence is a legitimate value in
     * that column.
     *
     * 12.50 is the value to test with rather than a round number: the column is
     * minor units, so the conversion multiplies by 100, and (int) truncation of
     * the binary float gives 1249 instead of 1250. A round amount would pass
     * either way.
     */
    public function testAPurchaseStoresItsRevenueInMinorUnits(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'    => $this->site,
            'visitor_id' => $visitor,
            'session_id' => $session,
            'page_url'   => 'https://owa-test-site/v2/thanks',
            'ct_order_id' => 'A-1',
            'ct_total'    => '12.50',
            'currency'    => 'USD',
        ]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertArrayHasKey('purchase', $rows, 'the purchase was not stored at all');

        $this->assertSame('1250', (string) $rows['purchase']['revenue'],
            'The purchase stored no revenue. The row reads ct_total -- the name the '
            . 'registry declares for this event -- not a property called revenue.');

        $this->assertSame('USD', $rows['purchase']['currency'],
            'minor units without the currency sum different things together');
    }

    /**
     * THE REST OF THE TRANSACTION LANDS: three columns and three params.
     *
     * It landed nowhere. The per-event param list named `transaction_id, tax,
     * shipping, gateway, items` and the wire sends `ct_order_id, ct_tax,
     * ct_shipping, ct_gateway, ct_line_items`, so every lookup missed, `params`
     * came back NULL, and a NULL params column is indistinguishable from an
     * event that carried none.
     *
     * Tax and shipping are COLUMNS because each is a summed metric and a metric
     * needs a column to sum; transaction_id is a column because it is what makes
     * a purchase countable once. The gateway and the order source are labels
     * nobody adds up, so they are params -- under the names a report reaches,
     * without 1.x's ct_ prefix.
     */
    public function testAPurchaseStoresItsOrderTaxAndShipping(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'    => $this->site,
            'visitor_id' => $visitor,
            'session_id' => $session,
            'page_url'   => 'https://owa-test-site/v2/thanks',
            'ct_order_id'      => 'ORD-1234',
            'ct_total'         => '25.00',
            'ct_tax'           => '2.50',
            'ct_shipping'      => '4.99',
            'ct_gateway'       => 'stripe',
            'ct_order_source'  => 'web',
            'currency'         => 'USD',
        ]);

        $row = $this->rowsFor($this->site, $visitor, $session)['purchase'] ?? null;

        $this->assertNotNull($row, 'the purchase was not stored at all');

        $this->assertSame('ORD-1234', $row['transaction_id']);
        $this->assertSame('250', (string) $row['tax'], 'tax is minor units');
        $this->assertSame('499', (string) $row['shipping'], 'shipping is minor units');

        $params = json_decode((string) $row['params'], true);

        $this->assertIsArray($params, 'params did not arrive as JSON: ' . var_export($row['params'], true));

        $this->assertSame('stripe', $params['gateway'] ?? null,
            'the gateway is reached as params.gateway, without the ct_ prefix');
        $this->assertSame('web', $params['order_source'] ?? null);

        $this->assertArrayNotHasKey('ct_gateway', $params,
            "1.x's wire prefix must not reach the reporting vocabulary");
    }

    /**
     * THE BILLING ADDRESS IS NOT COLLECTED, and the allowlist is what refuses it.
     *
     * city, state and country are the SERVER-DERIVED geolocation readings from the
     * observed IP, so a billing address sent under those names would replace the
     * visitor's location on purchase rows. No billing field is declared under any
     * other name either: nothing reports on a billing address.
     */
    public function testTheBillingAddressIsRefused(): void
    {
        $admitted = \OWA\Module\Base\Classes\TrackingEventHelpers::admitRequestParams([
            'ct_city'    => 'Boston',
            'ct_state'   => 'MA',
            'ct_country' => 'US',
            'ct_total'   => '10.00',
        ]);

        $this->assertSame(['ct_total' => '10.00'], $admitted,
            'a name the registry does not declare must not reach the event');
    }

    /**
     * A purchase that sent NO total stores NULL, not 0.
     *
     * The two have to be distinguishable: 0 is a free order, NULL is a store
     * that did not tell us. Asserted for the ABSENT case because that is the one
     * the pipeline can still express -- ct_total is declared with data_type
     * integer, and that applies `$var + 0`, so a total of 'free' has already
     * become 0 before the row is built. The conversion's own not-a-number branch
     * is therefore unreachable from the wire, and 0 in this column can mean
     * either a free order or a garbled one.
     */
    public function testAPurchaseWithNoTotalStoresNullNotZero(): void
    {
        $visitor = $this->uniqueGuid();
        $session = $this->uniqueSessionId();

        $this->fireEvent('ecommerce.transaction', [
            'site_id'    => $this->site,
            'visitor_id' => $visitor,
            'session_id' => $session,
            'page_url'   => 'https://owa-test-site/v2/thanks',
            'ct_order_id' => 'A-2',
            'currency'    => 'USD',
        ]);

        $rows = $this->rowsFor($this->site, $visitor, $session);

        $this->assertArrayHasKey('purchase', $rows);

        $this->assertNull($rows['purchase']['revenue']);
    }
}
