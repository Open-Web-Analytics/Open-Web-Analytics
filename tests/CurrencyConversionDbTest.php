<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\CurrencyConversion\Classes\Conversion;
use OWA\Module\CurrencyConversion\Classes\Rates;

/**
 * Revenue converted on a real cube, against fixture rates: exact totals.
 *
 * Purchases on day D, in a Property whose currency is set per test. Rates:
 *
 *   D     USD 2, JPY 100, KWD 0.5, GBP 0.5, SEK 11   the row's own day: never used
 *   D-1   USD 1.0817, JPY 160.12, KWD 0.3325         the previous day: used
 *   D-2   USD 1.5, JPY 150, KWD 0.4                  older: not used
 *   D-3   USD 1.2, GBP 0.83                          GBP's last earlier day, as over a weekend
 *
 * SEK has a rate only on D and CHF none, so both are added as reported.
 *
 * Creates owa_exchange_rate and drops it after; skips where the table already
 * exists, so an installation's rates are never touched.
 */
final class CurrencyConversionDbTest extends TestCase
{
    const SITE     = 'owa-currency-conversion-site';
    const PROPERTY = 7775000000000197;

    /** id => [currency, revenue in the currency's minor units] */
    const PURCHASES = [
        909980 => ['EUR', 1999],   // €19.99
        909981 => ['JPY', 1000],   // ¥1000
        909982 => ['KWD', 12345],  // 12.345 KWD
        909983 => ['GBP', 1000],   // £10.00
        909984 => ['SEK', 1000],   // 10.00 SEK
        909985 => ['CHF', 500],    // 5.00 CHF
        909986 => ['USD', 700],    // $7.00
        909987 => [null, 300],     // the Property's currency
    ];

    /** @var bool whether owa_exchange_rate was there before this class ran */
    private static $had_table = false;

    /** @var array<string, mixed> */
    private $listeners;

    private static function day(int $back): int
    {
        return (int) (new \DateTimeImmutable(date('Y-m-d')))->modify('-' . $back . ' days')->format('Ymd');
    }

    /** @return list<array{day: int, currency: string, rate: string}> */
    private static function rates(): array
    {
        $rows = [];

        foreach ([
            0 => ['USD' => '2.0000', 'JPY' => '100.00', 'KWD' => '0.5000', 'GBP' => '0.5000', 'SEK' => '11.0000'],
            1 => ['USD' => '1.0817', 'JPY' => '160.12', 'KWD' => '0.3325'],
            2 => ['USD' => '1.5000', 'JPY' => '150.00', 'KWD' => '0.4000'],
            3 => ['USD' => '1.2000', 'GBP' => '0.8300'],
        ] as $back => $rates) {
            foreach ($rates as $currency => $rate) {
                $rows[] = ['day' => self::day($back), 'currency' => $currency, 'rate' => $rate];
            }
        }

        return $rows;
    }

    public static function setUpBeforeClass(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        self::$had_table = (bool) $db->tableExists(Rates::table());

        if (self::$had_table) {
            return;
        }

        if (!\OWA\Core\CoreAPI::entityFactory(Rates::ENTITY)->createTable()) {
            throw new \RuntimeException('creating owa_exchange_rate failed');
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties([
            'id'            => self::PROPERTY,
            'name'          => 'Currency conversion fixture',
            'domain'        => owa_test_property_domain(self::PROPERTY),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ]);

        if (!$property->create()) {
            throw new \RuntimeException('seeding owa_property failed');
        }

        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id'          => self::PROPERTY * 10,
            'site_id'     => self::SITE,
            'property_id' => self::PROPERTY,
            'name'        => 'Currency conversion fixture profile',
            'domain'      => 'fx.example.test',
        ]);

        if (!$site->create()) {
            throw new \RuntimeException('seeding owa_site failed');
        }

        if (!Cubes::create(self::PROPERTY)) {
            throw new \RuntimeException('creating the fixture cube failed');
        }

        foreach (self::PURCHASES as $id => [$currency, $revenue]) {
            $event = Cubes::entityFor(self::PROPERTY);
            $event->setProperties([
                'id'             => $id,
                'event_type'     => 'purchase',
                'site_id'        => self::SITE,
                'visitor_id'     => 7775100000000197,
                'session_id'     => 8885100000000197,
                'prior_sessions' => 0,
                'ts'             => time() * 1000000,
                'yyyymmdd'       => self::day(0),
                'page_path'      => '/buy',
                'revenue'        => $revenue,
                'currency'       => $currency,
            ]);

            if (!$event->create()) {
                throw new \RuntimeException('seeding the ' . $currency . ' purchase failed');
            }
        }

        if (Rates::store(self::rates(), 1700000000) === false) {
            throw new \RuntimeException('storing the fixture rates failed');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!owa_test_db_available() || self::$had_table) {
            return;
        }

        self::dropFixture();

        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(OWA_SQL_DROP_TABLE, Rates::table()));
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query(sprintf('DELETE FROM %s WHERE site_id = ?', \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName()), [self::SITE]);

        owa_test_remove_property(self::PROPERTY);

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor(self::PROPERTY), $suffix));
        }

        \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3');
    }

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('OWA database not reachable; this converts on a real cube.');
        }

        if (self::$had_table) {
            $this->markTestSkipped('owa_exchange_rate already exists; this test creates and drops its own.');
        }

        $this->listeners = \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType;

        \OWA\Core\CoreAPI::moduleClassFactory('currency_conversion', 'Module')->registerFilters();
    }

    protected function tearDown(): void
    {
        if ($this->listeners !== null) {
            \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType = $this->listeners;
        }

        if (owa_test_db_available() && !self::$had_table) {
            \OWA\Core\CoreAPI::clearScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3');
        }
    }

    /**
     * transactionRevenue in total and by currency, in the Property's minor units.
     *
     * @return array{0: int, 1: array<string, int>}
     */
    private function revenueIn(string $currency): array
    {
        \OWA\Core\CoreAPI::setScopedSetting('property', (string) self::PROPERTY, 'base', 'currencyISO3', $currency);

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;
        $rsm->metrics = $rsm->metricsStringToArray('transactions,transactionRevenue');
        $rsm->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $rsm->setSiteId(self::SITE);
        $rsm->setLimit(25);

        $rs = $rsm->getResults();

        $this->assertSame([], (array) $rs->errors);
        $this->assertSame(count(self::PURCHASES), (int) $rs->aggregates['transactions']['value']);

        $by = new \OWA\Module\Base\Classes\ResultSetManager;
        $by->metrics = $by->metricsStringToArray('transactionRevenue');
        $by->setDimensions($by->dimensionsStringToArray('currencyCode'));
        $by->setTimePeriod('date_range', date('Ymd'), date('Ymd'));
        $by->setSiteId(self::SITE);
        $by->setLimit(25);

        $byRs = $by->getResults();

        $this->assertSame([], (array) $byRs->errors);

        $rows = [];

        foreach ((array) $byRs->resultsRows as $row) {
            $rows[(string) $row['currencyCode']['value']] = (int) $row['transactionRevenue']['value'];
        }

        ksort($rows);

        return [(int) $rs->aggregates['transactionRevenue']['value'], $rows];
    }

    /**
     * USD Property, at D-1's rates (GBP at D-3's), each row rounded once:
     *
     *   €19.99      1999 × 1.0817                 = 2162.3183   2162
     *   ¥1000     100000 × 1.0817 ÷ 160.12        =  675.5558    676
     *   12.345 KWD 1234.5 × 1.0817 ÷ 0.3325       = 4016.1162   4016   (1235 as reported)
     *   £10.00      1000 × 1.0817 ÷ 0.83          = 1303.2530   1303   (USD at D-1, GBP at D-3)
     *   10.00 SEK   1000, as reported: its only rate is on D itself
     *   5.00 CHF     500, as reported: no rate
     *   $7.00, and 300 with no currency, as they are
     */
    public function testAUsdPropertyConvertsEachRowAtThePreviousDaysRate(): void
    {
        [$total, $by] = $this->revenueIn('USD');

        $this->assertSame([
            '(unknown)' => 300,
            'CHF' => 500,
            'EUR' => 2162,
            'GBP' => 1303,
            'JPY' => 676,
            'KWD' => 4016,
            'SEK' => 1000,
            'USD' => 700,
        ], $this->withoutLabelOfNone($by));

        $this->assertSame(2162 + 676 + 4016 + 1303 + 1000 + 500 + 700 + 300, $total);
    }

    /**
     * EUR Property: the Property's rate is 1.
     *
     *   ¥1000      100000 ÷ 160.12 =  624.5316   625
     *   12.345 KWD 1234.5 ÷ 0.3325 = 3712.7820  3713
     *   £10.00       1000 ÷ 0.83   = 1204.8193  1205
     *   $7.00         700 ÷ 1.0817 =  647.1295   647
     */
    public function testAEuroPropertyDividesByTheRowsRate(): void
    {
        [$total, $by] = $this->revenueIn('EUR');

        $this->assertSame([
            '(unknown)' => 300,
            'CHF' => 500,
            'EUR' => 1999,
            'GBP' => 1205,
            'JPY' => 625,
            'KWD' => 3713,
            'SEK' => 1000,
            'USD' => 647,
        ], $this->withoutLabelOfNone($by));

        $this->assertSame(1999 + 625 + 3713 + 1205 + 1000 + 500 + 647 + 300, $total);
    }

    /**
     * A Property currency the table has no rate for: every row as reported,
     * decimals corrected to CLP's none (×10^(0 - the row's exponent)).
     */
    public function testWithoutAPropertyRateEveryRowIsAddedAsReported(): void
    {
        [$total, $by] = $this->revenueIn('CLP');

        $this->assertSame([
            '(unknown)' => 300,
            'CHF' => 5,
            'EUR' => 20,     // 19.99
            'GBP' => 10,
            'JPY' => 1000,
            'KWD' => 12,     // 12.345
            'SEK' => 10,
            'USD' => 7,
        ], $this->withoutLabelOfNone($by));

        $this->assertSame(1364, $total);
    }

    /**
     * The purchase with no currency groups under the dimension's label for none.
     *
     * @param  array<string, int> $by
     * @return array<string, int>
     */
    private function withoutLabelOfNone(array $by): array
    {
        $out = [];

        foreach ($by as $code => $amount) {
            $out[preg_match('/^[A-Z]{3}$/', $code) ? $code : '(unknown)'] = $amount;
        }

        ksort($out);

        return $out;
    }

    public function testTheStatusMessages(): void
    {
        $this->assertTrue(Rates::publishes('USD'));
        $this->assertTrue(Rates::publishes('EUR'));
        $this->assertFalse(Rates::publishes('CLP'));

        $on = 'Conversion is on: revenue in other currencies is converted at the European Central Bank\'s daily reference rate.';

        $this->assertSame($on, \OWA\Module\Base\Classes\Currency::conversionStatus('USD'));
        $this->assertSame($on, \OWA\Module\Base\Classes\Currency::conversionStatus('EUR'));
        $this->assertSame('CLP isn\'t a currency the European Central Bank publishes, so revenue in other currencies is added as reported.',
            \OWA\Module\Base\Classes\Currency::conversionStatus('CLP'));
        $this->assertSame($on, Conversion::status(null, 'jpy'));
    }

    /** The same rates again write nothing; a corrected rate rewrites that row alone. */
    public function testStoringIsIdempotent(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $count = count(self::rates());

        $this->assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => $count], Rates::store(self::rates(), 1800000000));

        $rows = self::rates();
        $rows[6]['rate'] = '160.13';   // D-1's JPY

        try {
            $this->assertSame(['inserted' => 0, 'updated' => 1, 'unchanged' => $count - 1], Rates::store($rows, 1800000000));

            $stored = $db->get_results(sprintf('SELECT currency, day, rate, fetched_at FROM %s WHERE fetched_at = 1800000000', Rates::table()));

            $this->assertSame([['currency' => 'JPY', 'day' => (string) self::day(1), 'rate' => '160.1300000000', 'fetched_at' => '1800000000']],
                array_map(static fn ($r) => array_map('strval', $r), (array) $stored));

            $row = $db->get_row(sprintf('SELECT COUNT(*) AS n FROM %s', Rates::table()));
            $this->assertSame($count, (int) $row['n']);

        } finally {
            Rates::store(self::rates(), 1700000000);
        }
    }

    public function testTheLatestDay(): void
    {
        $this->assertSame(self::day(0), Rates::latestDay());
        $this->assertFalse(Rates::isEmpty());
    }
}
