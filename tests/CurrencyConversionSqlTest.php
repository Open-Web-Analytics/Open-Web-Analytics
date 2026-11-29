<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\Currency;
use OWA\Module\CurrencyConversion\Classes\Conversion;

/**
 * The currency_amount_sql listener's expression, as SQL text: no database.
 * CurrencyConversionDbTest runs it.
 *
 * Base's input is the amount as reported, in minor units of the Property's
 * currency; the listener multiplies it, before Base's rounding, by
 * r(Property) / r(row) for the last day before the row's with rates.
 */
final class CurrencyConversionSqlTest extends TestCase
{
    /** @var array<string, mixed> the event dispatch's filter listeners before the test */
    private $listeners;

    private const CONTEXT = [
        'currency_column'   => 'event.currency',
        'date_column'       => 'event.yyyymmdd',
        'property_currency' => 'USD',
    ];

    protected function setUp(): void
    {
        $this->listeners = \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType;
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType = $this->listeners;
    }

    private static function rate(string $code): string
    {
        return '(SELECT owa_fx.rate FROM owa_exchange_rate owa_fx WHERE owa_fx.currency = ' . $code
            . ' AND owa_fx.day < event.yyyymmdd ORDER BY owa_fx.day DESC LIMIT 1)';
    }

    private static function inner(string $property): string
    {
        return substr(Currency::asReportedSql('event.revenue', 'event.currency', $property), 6, -1);
    }

    public function testTheExpressionOnAUsdProperty(): void
    {
        $this->assertSame(
            'round((' . self::inner('USD') . ') * '
          . "CASE WHEN event.currency IS NULL OR event.currency = '' OR event.currency = 'USD' THEN 1 "
          . 'ELSE COALESCE(' . self::rate("'USD'") . ' / '
          . "CASE WHEN event.currency = 'EUR' THEN 1.0000000000 ELSE " . self::rate('event.currency') . ' END, 1) END)',
            Conversion::amountSql(Currency::asReportedSql('event.revenue', 'event.currency', 'USD'), self::CONTEXT));
    }

    /** The as-reported factors stay Base's: ¥ x100, KWD x0.1 on a USD Property. */
    public function testTheDecimalsAreBasesAndRoundedOnce(): void
    {
        $sql = Conversion::amountSql(Currency::asReportedSql('event.revenue', 'event.currency', 'USD'), self::CONTEXT);

        $this->assertStringStartsWith('round((event.revenue * CASE ', $sql);
        $this->assertMatchesRegularExpression("/'JPY'[^)]*\\) THEN 100 /", $sql);
        $this->assertMatchesRegularExpression("/'KWD'[^)]*\\) THEN 0\\.1 /", $sql);
        $this->assertSame(1, substr_count($sql, 'round('), 'the converted amount is rounded once, not the as-reported amount first');
    }

    /** A EUR Property's rate is 1, at the rate column's scale so the division keeps its digits. */
    public function testOnAEuroPropertyThePropertysRateIsOne(): void
    {
        $sql = Conversion::amountSql(Currency::asReportedSql('event.revenue', 'event.currency', 'EUR'),
            ['property_currency' => 'EUR'] + self::CONTEXT);

        $this->assertStringContainsString("event.currency = 'EUR' THEN 1 ELSE COALESCE(1.0000000000 / CASE WHEN event.currency = 'EUR'", $sql);
        $this->assertSame(1, substr_count($sql, 'SELECT owa_fx.rate'), 'only the row\'s currency is looked up');
    }

    public function testThePropertysCurrencyIsNormalized(): void
    {
        $this->assertSame(
            Conversion::amountSql('round(event.revenue)', self::CONTEXT),
            Conversion::amountSql('round(event.revenue)', ['property_currency' => ' usd '] + self::CONTEXT));
    }

    /** Where there is nothing to convert by, Base's value is returned as given. */
    public function testWithoutAColumnOrACodeTheValueIsBases(): void
    {
        $base = Currency::asReportedSql('event.revenue', 'event.currency', 'USD');

        foreach ([
            'no currency column'         => ['currency_column' => null],
            'no day column'              => ['date_column' => null],
            'not a currency code'        => ['property_currency' => 'US Dollar'],
            'no Property currency'       => ['property_currency' => ''],
            'not a column name'          => ['currency_column' => 'event.currency; DROP TABLE x'],
        ] as $case => $change) {
            $this->assertSame($base, Conversion::amountSql($base, $change + self::CONTEXT), $case);
        }

        $this->assertSame('event.revenue', Conversion::amountSql('event.revenue', []), 'no context');
    }

    /** Another listener's expression that is not one round() call is wrapped whole. */
    public function testAnExpressionThatIsNotRoundedIsWrapped(): void
    {
        $sql = Conversion::amountSql('event.revenue * 2', self::CONTEXT);

        $this->assertStringStartsWith('round((event.revenue * 2) * CASE WHEN event.currency IS NULL', $sql);
    }

    public function testTheOuterRoundIsTakenOffOnlyWhenItIsTheWholeExpression(): void
    {
        $this->assertSame('a * b', Conversion::unrounded('round(a * b)'));
        $this->assertSame('a * b', Conversion::unrounded('  ROUND(a * b) '));
        $this->assertSame('a * CASE WHEN c IN (\'X\') THEN 1 END', Conversion::unrounded('round(a * CASE WHEN c IN (\'X\') THEN 1 END)'));
        $this->assertSame("a * CASE WHEN c = ')' THEN 1 END", Conversion::unrounded("round(a * CASE WHEN c = ')' THEN 1 END)"), 'a parenthesis in a string');
        $this->assertSame("CASE WHEN c = 'it''s)' THEN 1 END", Conversion::unrounded("round(CASE WHEN c = 'it''s)' THEN 1 END)"), 'an escaped quote');
        $this->assertSame('round(a)', Conversion::unrounded('round(round(a))'));

        $this->assertNull(Conversion::unrounded('round(a) + round(b)'), 'two calls');
        $this->assertNull(Conversion::unrounded('round(a, 2)'), 'two arguments');
        $this->assertNull(Conversion::unrounded('a * b'));
        $this->assertNull(Conversion::unrounded('rounded(a)'));
        $this->assertNull(Conversion::unrounded('round(a'));
    }

    /** Registered, the listener's expression is what a revenue metric sums; registered twice, it converts once. */
    public function testThroughAMetric(): void
    {
        $module = \OWA\Core\CoreAPI::moduleClassFactory('currency_conversion', 'Module');

        $module->registerFilters();
        $module->registerFilters();

        $metric = \OWA\Core\CoreAPI::metricFactory('transactionRevenue');
        $metric->setPropertyId('', 'USD');

        $converted = Conversion::amountSql(Currency::asReportedSql('event.revenue', 'event.currency', 'USD'), self::CONTEXT);

        $this->assertSame(
            sprintf("COALESCE(sum(CASE WHEN event.event_type = 'purchase' THEN COALESCE(%s, 0) ELSE 0 END), 0)", $converted),
            $metric->getSelect()[0]);

        $page_views = \OWA\Core\CoreAPI::metricFactory('pageViews')->getSelect()[0];

        $this->assertStringNotContainsString('owa_fx', $page_views, 'a metric that is not money is not converted');
    }
}
