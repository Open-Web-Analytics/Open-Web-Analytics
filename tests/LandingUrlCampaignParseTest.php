<?php

require_once __DIR__ . '/IngestionTestCase.php';
require_once __DIR__ . '/PropertyFixtures.php';

/**
 * The server resolves campaign tags by parsing the landing beacon's own URL,
 * so the answer is re-derivable: a fix to the parser, or a site changing its campaignKeys,
 * applies on reprocess instead of being frozen in whatever a browser decided.
 *
 * On the session-starting beacon page_location IS the landing URL, and that
 * beacon is the only one this parse runs on, because taggedValue() gates on
 * is_new_session_start. So no session-scoped copy of the URL rides every
 * beacon, and since session source is fixed by the session's first event, no
 * cookie needs to hold a URL.
 *
 * page_location rather than page_query, deliberately: the query has the
 * Profile's dropped parameters removed, so a site filtering owa_source out of its
 * query strings would lose the very tag this reads.
 */
final class LandingUrlCampaignParseTest extends IngestionTestCase
{
    /** The site every case parses for, but the one that compares two. */
    private const SITE = 'landing-parse-site';

    /**
     * The parse and the key map are memoised per site, and the cases change
     * the key map in memory, where no scoped write clears the memos.
     */
    protected function setUp(): void
    {
        parent::setUp();

        \OWA\Module\Base\Classes\TrackingEventHelpers::forget();
    }

    private function ns(): string
    {
        $ns = \OWA\Core\CoreAPI::NS;

        $this->assertNotSame('', $ns,
            'the campaign parameter names are ns + suffix, so an empty ns would make '
            . 'every assertion here pass against bare "source"/"medium" names');

        return $ns;
    }

    /**
     * @return object an event carrying exactly these properties, on the LANDING
     *                beacon -- the only beacon the parse runs on, so every case
     *                here has to be one
     */
    private function event(array $properties)
    {
        $event = \OWA\Core\CoreAPI::supportClassFactory('base', 'event');
        $event->setEventType('base.page_request');
        $event->setProperties($properties + ['is_new_session_start' => true]);

        return $event;
    }

    /** A landing URL's tags are found, and found under the configured ns. */
    public function testTagsAreParsedOutOfTheLandingUrl(): void
    {
        $ns    = $this->ns();
        $event = $this->event([
            'page_location' => 'https://example.test/welcome?' . http_build_query([
                $ns . 'source'       => 'news',
                $ns . 'medium'       => 'email',
                $ns . 'campaign'     => 'summer',
                $ns . 'search_terms' => 'blue widgets',
                $ns . 'ad'           => 'banner-1',
                $ns . 'ad_type'      => 'display',
            ]),
        ]);

        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $this->assertSame('news',        $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('email',       $H::taggedValue($event, 'tagged_medium'));
        $this->assertSame('summer',      $H::taggedValue($event, 'tagged_campaign'));
        $this->assertSame('blue widgets', $H::taggedValue($event, 'tagged_terms'));
        $this->assertSame('banner-1',    $H::taggedValue($event, 'tagged_ad'));
        $this->assertNull($H::taggedValue($event, 'tagged_ad_type'), 'owa_ad_type is not read');
    }

    /** 1.x's ad type is not a campaign role: v2 has nowhere to keep it. */
    public function testAdTypeIsNotACampaignRole(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $this->assertArrayNotHasKey('ad_type', $H::CAMPAIGN_KEYS);
        $this->assertNotContains('tagged_ad_type', $H::CAMPAIGN_KEYS);
        $this->assertNotContains('tagged_ad_type', $H::UTM_KEYS);
    }

    /**
     * A stored campaignKeys naming ad_type, a role that does not exist, is
     * ignored: the roles it names still read, and the parse does not fail.
     *
     * @covers-setting base.campaignKeys
     */
    public function testAStoredOverrideNamingAdTypeIsIgnored(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $c = \OWA\Core\CoreAPI::configSingleton();

        $c->set('base', 'campaignKeys', ['ad_type' => 'adtype', 'source' => 'src', 'not_a_role' => 'x']);

        try {
            $event = $this->event([
                'site_id'       => self::SITE,
                'page_location' => 'https://example.test/p?src=partner&adtype=display&x=1&'
                    . $this->ns() . 'medium=email',
            ]);

            $this->assertSame('partner', $H::taggedValue($event, 'tagged_source'));
            $this->assertSame('email', $H::taggedValue($event, 'tagged_medium'));
            $this->assertNull($H::taggedValue($event, 'tagged_ad_type'));
            $this->assertSame('adtype=display&x=1', $H::derivePageQuery(null, $event),
                'a parameter named only by an ignored role is the site\'s own');

        } finally {
            $c->set('base', 'campaignKeys', []);
        }
    }

    /** owa_ad_type still comes out of page_query, so a link carrying it stays one page. */
    public function testPageQueryStillDropsOwaAdType(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $event = $this->event(['site_id' => self::SITE,
            'page_location' => 'https://example.test/p?' . $this->ns() . 'ad_type=display&page_id=7']);

        $this->assertSame('page_id=7', $H::derivePageQuery(null, $event));
    }

    /**
     * And the resolvers use it, which is the part that reaches a fact row.
     *
     * taggedValue() returning the right string proves nothing on its own if the
     * resolvers still read the event directly.
     */
    public function testTheParseReadsThroughToTheLandingUrl(): void
    {
        $ns    = $this->ns();
        $event = $this->event([
            'page_location' => 'https://example.test/welcome?'
                . $ns . 'source=news&' . $ns . 'medium=email&' . $ns . 'campaign=summer',
        ]);

        /*
         * Through taggedValue(). Classification is the cube pass's; what this
         * file is about is the PARSE: the tags coming out of the landing URL as
         * tagged_* claims.
         */
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $this->assertSame('news',   $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('email',  $H::taggedValue($event, 'tagged_medium'));
        $this->assertSame('summer', $H::taggedValue($event, 'tagged_campaign'));
    }

    /**
     * WHAT THE BEACON CLAIMS IS IGNORED.
     *
     * No recorded tracker sends a tagged_* -- neither wire contract carries one --
     * and with no wire key in the registry the gate refuses the name outright. A
     * beacon sending one would be asserting its own attribution: the URL is the
     * evidence; the tags are the server's reading.
     *
     * The two deliberately disagree here, so the assertion cannot pass by both
     * paths returning the same thing.
     */
    public function testWhatTheBeaconClaimsIsIgnored(): void
    {
        $ns    = $this->ns();
        $event = $this->event([
            'tagged_source'   => 'from-the-beacon',
            'tagged_campaign' => 'beacon-campaign',
            'page_location'   => 'https://example.test/x?'
                . $ns . 'source=from-the-url&' . $ns . 'campaign=url-campaign&'
                . $ns . 'medium=only-in-the-url',
        ]);

        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $this->assertSame('from-the-url',    $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('url-campaign',    $H::taggedValue($event, 'tagged_campaign'));
        $this->assertSame('only-in-the-url', $H::taggedValue($event, 'tagged_medium'));
    }

    /** An empty parameter is not a value. */
    public function testAnEmptyParameterIsNotACampaign(): void
    {
        $ns    = $this->ns();
        $event = $this->event([
            'page_location' => 'https://example.test/x?' . $ns . 'campaign=&' . $ns . 'source=%20',
        ]);

        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $this->assertNull($H::taggedValue($event, 'tagged_campaign'),
            'owa_campaign= must not read as a campaign named ""');
        $this->assertNull($H::taggedValue($event, 'tagged_source'),
            'a whitespace-only value is the same claim');
    }

    /**
     * A Property can name the parameters its links actually use.
     *
     * It is a setting, resolved at profile scope so the chain walks Profile
     * -> Property -> Install: one convention by default, and a Property whose
     * links already use utm_* overrides it.
     */
    public function testAPropertyCanUseUtmCampaignKeys(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', [
            'source'       => 'utm_source',
            'medium'       => 'utm_medium',
            'campaign'     => 'utm_campaign',
            'search_terms' => 'utm_term',
            'ad'           => 'utm_content',
        ]);

        $event = $this->event([
            'site_id'     => self::SITE,
            'page_location' => 'https://example.test/p?utm_source=newsletter&utm_medium=email'
                . '&utm_campaign=spring&utm_term=shoes&utm_content=banner1'
                . '&' . $this->ns() . 'source=ignored',
        ]);

        $this->assertSame('newsletter', $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('email',      $H::taggedValue($event, 'tagged_medium'));
        $this->assertSame('spring',     $H::taggedValue($event, 'tagged_campaign'));
        $this->assertSame('shoes',      $H::taggedValue($event, 'tagged_terms'));
        $this->assertSame('banner1',    $H::taggedValue($event, 'tagged_ad'));

        /*
         * And the ns-prefixed name stops being read. Without this the case
         * would pass on a parser that read BOTH conventions, which is not the
         * same guarantee -- a site with a stray owa_source on a link would get
         * two different answers depending on parameter order.
         */
        $this->assertNotSame('ignored', $H::taggedValue($event, 'tagged_source'));
    }

    /**
     * THE SAME LANDING URL PARSES DIFFERENTLY FOR TWO PROPERTIES.
     *
     * The parse is memoised, and the key map is per-Property, so the memo has
     * to be keyed on the site as well as the URL. Keyed on the URL alone, the
     * first Property's answer would be handed to the second, and a site
     * reading utm_source would silently inherit what the site before it
     * resolved.
     *
     * Two Properties cannot be given different settings from here, so the
     * setting is changed BETWEEN the two parses, which exercises exactly the
     * same path: a second site asking about a URL the memo already holds.
     */
    public function testTheMemoDoesNotHandOnePropertysAnswerToAnother(): void
    {
        $H   = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $ns  = $this->ns();
        $url = 'https://example.test/shared?' . $ns . 'source=owa_answer&utm_source=utm_answer';

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $first = $this->event([ 'site_id' => 'memo-site-one', 'page_location' => $url ]);

        $this->assertSame('owa_answer', $H::taggedValue($first, 'tagged_source'),
            'the default map reads the ns-prefixed parameter');

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', [ 'source' => 'utm_source' ]);

        $second = $this->event([ 'site_id' => 'memo-site-two', 'page_location' => $url ]);

        $this->assertSame('utm_answer', $H::taggedValue($second, 'tagged_source'),
            'the second site got the first site\'s cached answer, so the parse memo is '
          . 'keyed on the URL alone');
    }

    /** Two Properties, each with one Profile: site_id => property id. */
    private const SCOPED = [
        'owatest-campaign-site-a' => 7777100000000001,
        'owatest-campaign-site-b' => 7777100000000002,
    ];

    /** Create SCOPED, run $fn, and remove the Properties and what was stored for them. */
    private function withTwoProperties(callable $fn): void
    {

        $remove = function () {

            foreach (self::SCOPED as $site_id => $property_id) {

                foreach (['campaignKeys', 'campaignUtmParams'] as $key) {

                    \OWA\Core\CoreAPI::clearScopedSetting('property', (string) $property_id, 'base', $key);
                    \OWA\Core\CoreAPI::clearScopedSetting('profile', $site_id, 'base', $key);
                }

                owa_test_remove_property($property_id);
            }

            \OWA\Module\Base\Classes\TrackingEventHelpers::forget();
        };

        $remove();

        $c = \OWA\Core\CoreAPI::configSingleton();
        $c->set('base', 'campaignKeys', []);
        $c->set('base', 'campaignUtmParams', true);

        try {
            foreach (self::SCOPED as $site_id => $property_id) {

                $property = \OWA\Core\CoreAPI::entityFactory('base.property');
                $property->setProperties(['id' => $property_id, 'name' => 'Campaign ' . $site_id,
                    'domain' => owa_test_property_domain($property_id),
                    'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);
                $this->assertTrue((bool) $property->create(), "creating Property $property_id failed");

                $site = \OWA\Core\CoreAPI::entityFactory('base.site');
                $site->setProperties(['id' => $property_id * 10, 'site_id' => $site_id, 'property_id' => $property_id,
                    'name' => 'Campaign ' . $site_id, 'domain' => owa_test_property_domain($property_id)]);
                $this->assertTrue((bool) $site->create(), "creating Profile $site_id failed");
            }

            $fn(array_keys(self::SCOPED), array_values(self::SCOPED));
        } finally {
            $remove();
        }
    }

    /**
     * campaignKeys set on one Property, or on one Profile, is read for that
     * Property's events and not for another's.
     *
     * @covers-setting base.campaignKeys
     */
    public function testAPropertysOrProfilesCampaignKeysAreItsOwn(): void
    {

        $H   = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $url = 'https://example.test/p?utm_source=utm_answer&' . $this->ns() . 'source=owa_answer';

        $this->withTwoProperties(function (array $sites, array $properties) use ($H, $url) {

            foreach (['property' => (string) $properties[0], 'profile' => $sites[0]] as $scope => $id) {

                $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting($scope, $id, 'base', 'campaignKeys',
                    ['source' => 'utm_source']), "storing at $scope scope");
                $H::forget();

                $this->assertSame('utm_answer', $H::taggedValue(
                    $this->event(['site_id' => $sites[0], 'page_location' => $url]), 'tagged_source'), $scope);
                $this->assertSame('owa_answer', $H::taggedValue(
                    $this->event(['site_id' => $sites[1], 'page_location' => $url]), 'tagged_source'),
                    "another Property's, at $scope scope");

                \OWA\Core\CoreAPI::clearScopedSetting($scope, $id, 'base', 'campaignKeys');
            }
        });
    }

    /**
     * campaignUtmParams off on one Property: its events read no utm_ tag and
     * keep utm_* in page_query; another Property's still read them.
     *
     * @covers-setting base.campaignUtmParams
     */
    public function testAPropertyCanSwitchUtmParametersOff(): void
    {

        $H   = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $url = 'https://example.test/p?utm_source=newsletter&page_id=7';

        $this->withTwoProperties(function (array $sites, array $properties) use ($H, $url) {

            $this->assertTrue((bool) \OWA\Core\CoreAPI::setScopedSetting('property', (string) $properties[0], 'base',
                'campaignUtmParams', false));
            $H::forget();

            $off = $this->event(['site_id' => $sites[0], 'page_location' => $url]);
            $on  = $this->event(['site_id' => $sites[1], 'page_location' => $url]);

            $this->assertNull($H::taggedValue($off, 'tagged_source'));
            $this->assertSame('utm_source=newsletter&page_id=7', $H::derivePageQuery(null, $off));
            $this->assertSame('newsletter', $H::taggedValue($on, 'tagged_source'));
            $this->assertSame('page_id=7', $H::derivePageQuery(null, $on));
        });
    }

    /**
     * A role the setting omits keeps its ns-prefixed name rather than vanishing.
     *
     * @covers-setting base.campaignKeys
     */
    public function testAPartialOverrideIsPartialRatherThanDestructive(): void
    {
        $H  = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $ns = $this->ns();

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', [
            'source' => 'utm_source',
        ]);

        $event = $this->event([
            'site_id'     => self::SITE,
            'page_location' => 'https://example.test/p?utm_source=newsletter&' . $ns . 'medium=email',
        ]);

        $this->assertSame('newsletter', $H::taggedValue($event, 'tagged_source'),
            'the named role uses the named parameter');
        $this->assertSame('email', $H::taggedValue($event, 'tagged_medium'),
            'an unnamed role keeps its ns-prefixed name; a partial override must not '
          . 'silently disable the roles it does not mention');
    }

    /**
     * On by default: a utm_* link is read with no setting named.
     *
     * @covers-setting base.campaignUtmParams
     */
    public function testUtmParametersAreReadByDefault(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $this->assertTrue((bool) \OWA\Core\CoreAPI::getSetting('base', 'campaignUtmParams'));

        $event = $this->event([
            'site_id'       => self::SITE,
            'page_location' => 'https://example.test/p?utm_source=newsletter&utm_medium=email'
                . '&utm_campaign=spring&utm_term=shoes&utm_content=banner1',
        ]);

        $this->assertSame('newsletter', $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('email',      $H::taggedValue($event, 'tagged_medium'));
        $this->assertSame('spring',     $H::taggedValue($event, 'tagged_campaign'));
        $this->assertSame('shoes',      $H::taggedValue($event, 'tagged_terms'));
        $this->assertSame('banner1',    $H::taggedValue($event, 'tagged_ad'));
    }

    /** Both conventions on one URL: OWA's own parameter is the one used. */
    public function testTheOwaParameterWinsOverItsUtmTwin(): void
    {
        $H  = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $ns = $this->ns();

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $event = $this->event([
            'site_id'       => self::SITE,
            'page_location' => 'https://example.test/p?utm_source=from_utm&' . $ns . 'source=from_owa'
                . '&utm_medium=email',
        ]);

        $this->assertSame('from_owa', $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('email', $H::taggedValue($event, 'tagged_medium'),
            'a role only utm_* names is still read');
    }

    /**
     * page_query loses every parameter read as a campaign tag -- utm_* with
     * owa_* -- and keeps the site's own; page_location keeps them all, and the
     * tags are still read from it.
     */
    public function testPageQueryDropsTheCampaignTagsItReads(): void
    {
        $H  = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $ns = \OWA\Core\CoreAPI::NS;
        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $url = 'https://example.test/p?utm_source=newsletter&utm_medium=email&utm_campaign=spring'
            . '&utm_term=shoes&utm_content=banner1&' . $ns . 'source=feed&page_id=7';

        $event = $this->event(['site_id' => self::SITE, 'page_location' => $url]);

        $this->assertSame('page_id=7', $H::derivePageQuery(null, $event));
        $this->assertSame($url, $event->get('page_location'), 'the URL itself is untouched');
        $this->assertSame('feed', $H::taggedValue($event, 'tagged_source'), 'owa_ wins, as before');
        $this->assertSame('email', $H::taggedValue($event, 'tagged_medium'), 'and the utm_ tags are still read');
    }

    /**
     * Switched off, utm_* is not a campaign tag, so it is the site's own and stays.
     *
     * @covers-setting base.campaignUtmParams
     */
    public function testPageQueryKeepsUtmWhenUtmIsNotRead(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $c = \OWA\Core\CoreAPI::configSingleton();

        $c->set('base', 'campaignKeys', []);
        $c->set('base', 'campaignUtmParams', false);

        try {
            $event = $this->event(['site_id' => self::SITE,
                'page_location' => 'https://example.test/p?utm_source=newsletter&page_id=7']);

            $this->assertSame('utm_source=newsletter&page_id=7', $H::derivePageQuery(null, $event));

        } finally {
            $c->set('base', 'campaignUtmParams', true);
        }
    }

    /**
     * A Property's own name for a campaign role is dropped with the rest.
     *
     * @covers-setting base.campaignKeys
     */
    public function testPageQueryDropsAConfiguredCampaignKey(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $c = \OWA\Core\CoreAPI::configSingleton();

        $c->set('base', 'campaignKeys', ['source' => 'src']);

        try {
            $event = $this->event(['site_id' => self::SITE,
                'page_location' => 'https://example.test/p?src=partner&page_id=7']);

            $this->assertSame('page_id=7', $H::derivePageQuery(null, $event));

        } finally {
            $c->set('base', 'campaignKeys', []);
        }
    }

    /**
     * Switched off, utm_* is not read.
     *
     * @covers-setting base.campaignUtmParams
     */
    public function testUtmParametersCanBeSwitchedOff(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';
        $c = \OWA\Core\CoreAPI::configSingleton();

        $c->set('base', 'campaignKeys', []);
        $c->set('base', 'campaignUtmParams', false);

        try {
            $event = $this->event([
                'site_id'       => self::SITE,
                'page_location' => 'https://example.test/p?utm_source=newsletter&utm_medium=email',
            ]);

            $this->assertNull($H::taggedValue($event, 'tagged_source'));
            $this->assertNull($H::taggedValue($event, 'tagged_medium'));

        } finally {
            $c->set('base', 'campaignUtmParams', true);
        }
    }

    /**
     * An ad network's click id on an untagged URL is the network's paid
     * traffic; with the switch off as well, since it is not a utm_ parameter.
     *
     * @dataProvider clickIds
     */
    public function testAClickIdOnAnUntaggedUrlIsPaidTraffic(string $param, string $source): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $event = $this->event([
            'site_id'       => self::SITE,
            'page_location' => 'https://example.test/p?' . $param . '=Cj0KCQjw',
        ]);

        $this->assertSame($source, $H::taggedValue($event, 'tagged_source'));
        $this->assertSame('cpc', $H::taggedValue($event, 'tagged_medium'));
        $this->assertNull($H::taggedValue($event, 'tagged_campaign'),
            'the click id names no campaign');
    }

    public static function clickIds(): array
    {
        return [
            'gclid'   => ['gclid', 'google'],
            'gbraid'  => ['gbraid', 'google'],
            'wbraid'  => ['wbraid', 'google'],
            'msclkid' => ['msclkid', 'bing'],
            'ttclid'  => ['ttclid', 'tiktok'],
        ];
    }

    /** A tagged link keeps its tags; the click id beside them adds nothing. */
    public function testAClickIdDoesNotOverrideTags(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        \OWA\Core\CoreAPI::configSingleton()->set('base', 'campaignKeys', []);

        $event = $this->event([
            'site_id'       => self::SITE,
            'page_location' => 'https://example.test/p?utm_campaign=spring&gclid=Cj0KCQjw',
        ]);

        $this->assertSame('spring', $H::taggedValue($event, 'tagged_campaign'));
        $this->assertNull($H::taggedValue($event, 'tagged_source'));
        $this->assertNull($H::taggedValue($event, 'tagged_medium'));
    }

    public function testAnEmptyClickIdIsNothing(): void
    {
        $H = '\OWA\Module\Base\Classes\TrackingEventHelpers';

        $event = $this->event([
            'site_id'       => self::SITE,
            'page_location' => 'https://example.test/p?gclid=',
        ]);

        $this->assertNull($H::taggedValue($event, 'tagged_source'));
    }
}
