<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Classes\TrackingEventHelpers as Helpers;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * makeUrlCanonical() removes the filtered query parameters and nothing else
 * (#895).
 *
 * It used a regex that took a filtered parameter and everything after it,
 * matched a name inside a longer one, and read an empty name -- a trailing
 * comma in the list -- as every parameter. So
 * index.php?route=product/product&path=59_65&product_id=50 was stored as
 * index.php?route=product/product.
 */
final class CanonicalUrlQueryFiltersTest extends TestCase
{
    /** @var mixed the install's query_string_filters before the test */
    private $filters;

    protected function setUp(): void
    {
        $this->filters = \OWA\Core\CoreAPI::getSetting('base', 'query_string_filters');
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', $this->filters);
    }

    private function canonical(string $url, string $filters = ''): string
    {
        \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', $filters);

        $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
        $event->setSiteId('no-such-site-for-this-test');

        return (string) Helpers::makeUrlCanonical($url, $event);
    }

    /**
     * A Profile's filters are added to the install's for that Profile's
     * events, and not for another Profile's.
     *
     * @covers-setting base.query_string_filters
     */
    public function testAProfilesFiltersAddToTheInstallsForItsEventsOnly(): void
    {

        if (!owa_test_db_available()) {

            $this->markTestSkipped('stores a Profile setting');
        }

        $site  = 'owatest-qsf-profile';
        $other = 'owatest-qsf-other';
        $url   = 'https://shop.example.test/p?token=abc&sessionid=1&item=7';

        \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', 'sessionid');

        try {
            $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('profile', $site, 'base', 'query_string_filters', 'token'));

            foreach ([$site => 'https://shop.example.test/p?item=7', $other => 'https://shop.example.test/p?token=abc&item=7'] as $id => $expected) {

                $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
                $event->setSiteId($id);

                $this->assertSame($expected, (string) Helpers::makeUrlCanonical($url, $event), $id);
            }
        } finally {
            \OWA\Core\CoreAPI::clearScopedSetting('profile', $site, 'base', 'query_string_filters');
        }
    }

    public function testParametersSurviveWhenNoneIsFiltered(): void
    {
        $url = 'http://shop.example.com/index.php?route=product/product&path=59_65&product_id=50';

        $this->assertSame($url, $this->canonical($url));
    }

    /**
     * @covers-setting base.query_string_filters
     */
    public function testAFilteredParameterLeavesTheOnesAfterIt(): void
    {
        $this->assertSame('http://shop.example.com/index.php?route=product/product&product_id=50',
            $this->canonical('http://shop.example.com/index.php?route=product/product&path=59_65&product_id=50', 'path'));
    }

    public function testANameIsMatchedWhole(): void
    {
        $this->assertSame('http://shop.example.com/p?product_id=50',
            $this->canonical('http://shop.example.com/p?product_id=50&id=7', 'id'));
    }

    /** Spaces around names, and a trailing comma, in the list an operator typed. */
    public function testTheListIsTrimmedAndAnEmptyNameMatchesNothing(): void
    {
        $this->assertSame('http://shop.example.com/p?a=1&b=2',
            $this->canonical('http://shop.example.com/p?a=1&sessionid=x&b=2&path=3', 'path, sessionid,'));
    }

    public function testOwasOwnParametersGoWhereverTheyAre(): void
    {
        $this->assertSame('http://shop.example.com/p?a=1',
            $this->canonical('http://shop.example.com/p?owa_source=x&a=1&owa_medium=y'));
    }

    /**
     * A click's target_url drops what page_query and referer_query drop
     * (droppedQueryParams()): search terms, the Property's own campaign keys
     * and utm_* where read, not only source, medium and campaign. Two lists
     * split one URL into several rows in the outbound-click reports.
     */
    public function testItDropsWhatThePageQueryDrops(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'query_string_filters', 'sessionid');
        $dropped = Helpers::droppedQueryParams('no-such-site-for-this-test');

        $this->assertContains('sessionid', $dropped);

        $this->assertContains(\OWA\Core\CoreAPI::NS . 'search_terms', $dropped);

        foreach ($dropped as $name) {
            $this->assertSame('http://shop.example.com/p?a=1',
                $this->canonical('http://shop.example.com/p?' . $name . '=x&a=1', 'sessionid'), $name);
        }
    }

    public function testNoQuestionMarkIsLeftWithNothingAfterIt(): void
    {
        $this->assertSame('http://shop.example.com/p', $this->canonical('http://shop.example.com/p?owa_campaign=z'));
    }

    public function testAFilteredNameInsideAValueIsNotAParameter(): void
    {
        $this->assertSame('http://shop.example.com/p?q=path%3D1&id=2',
            $this->canonical('http://shop.example.com/p?q=path%3D1&id=2', 'path'));
    }

    /** The feed subscriber parameter (owa_sid) went with feed tracking: kept, like any parameter not listed. */
    public function testTheFeedSubscriberParameterIsNoLongerDropped(): void
    {
        $this->assertNotContains(\OWA\Core\CoreAPI::getSetting('base', 'ns') . 'sid', Helpers::droppedQueryParams('no-such-site-for-this-test'));
        $this->assertSame([], \OWA\Core\CoreAPI::configSingleton()->registeredField('base', 'feed_subscription_param'));
        $this->assertArrayHasKey('OWA_FEED_SUBSCRIPTION_PARAM', \OWA\Core\Requirements::RETIRED_CONSTANTS);
    }
}
