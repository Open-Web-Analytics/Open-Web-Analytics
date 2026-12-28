<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';

use OWA\Module\CurrencyConversion\Classes\Ecb;
use OWA\Module\CurrencyConversion\Classes\Rates;
use OWA\Module\CurrencyConversion\Controller\FetchExchangeRatesCli;

/**
 * cmd=fetch-exchange-rates against a Guzzle MockHandler: the full history when
 * the table is empty, the last 90 days after; a failure fails the run for the
 * retry policy and is logged. And deactivating the module keeps the rates.
 *
 * Creates owa_exchange_rate and drops it after; skips where the table already
 * exists, so an installation's rates are never touched.
 */
final class CurrencyConversionFetchCliTest extends CliControllerTestCase
{
    use CapturesLog;

    /** @var bool */
    private static $had_table = false;

    /** @var list<string> the URLs requested */
    private $requested = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        try {
            self::$had_table = (bool) \OWA\Core\CoreAPI::dbSingleton()->tableExists(Rates::table());
        } catch (\Throwable $e) {
            self::$had_table = false;
        }
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        Ecb::$handler = null;

        if (self::$had_table) {
            return;
        }

        try {
            self::dropTable();
        } catch (\Throwable $e) {
            // no database
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$had_table) {
            $this->markTestSkipped('owa_exchange_rate already exists; this test creates and drops its own.');
        }

        self::dropTable();
        $this->assertTrue(\OWA\Core\CoreAPI::entityFactory(Rates::ENTITY)->createTable());
    }

    protected function tearDown(): void
    {
        Ecb::$handler = null;

        parent::tearDown();
    }

    private static function dropTable(): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf(OWA_SQL_DROP_TABLE, Rates::table()));
    }

    /** Answers each request with the next response, noting its URL. */
    private function respondWith(...$responses): void
    {
        $mock = new \GuzzleHttp\Handler\MockHandler($responses);

        Ecb::$handler = function ($request, array $options) use ($mock) {
            $this->requested[] = (string) $request->getUri();

            return $mock($request, $options);
        };
    }

    private static function fixture(): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, [], (string) file_get_contents(__DIR__ . '/fixtures/ecb-eurofxref-weekend.xml'));
    }

    /** @return array{outcome: string, message: string, final: bool} */
    private function fetch(array $params = []): array
    {
        $ctrl = new FetchExchangeRatesCli(['cmd' => 'fetch-exchange-rates'] + $params);
        $ctrl->doAction();

        return $ctrl->getCliOutcome();
    }

    public function testTheFirstRunFetchesTheHistoryAndLaterRunsTheLast90Days(): void
    {
        $this->respondWith(self::fixture(), self::fixture(), self::fixture());

        $this->assertTrue(Rates::isEmpty());

        $this->assertSame(['outcome' => 'ok', 'message' => 'Exchange rates: 12 added, 0 changed, 0 unchanged.', 'final' => false], $this->fetch());
        $this->assertSame([Ecb::HISTORY], $this->requested, 'empty: every day since 1999');

        $this->assertSame(['outcome' => 'ok', 'message' => 'Exchange rates: 0 added, 0 changed, 12 unchanged.', 'final' => false], $this->fetch());
        $this->assertSame([Ecb::HISTORY, Ecb::RECENT], $this->requested, 'then the last 90 days');

        $this->assertSame('ok', $this->fetch(['history' => true])['outcome']);
        $this->assertSame(Ecb::HISTORY, $this->requested[2], '--history by hand');

        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(
            sprintf('SELECT rate, source FROM %s WHERE currency = ? AND day = ?', Rates::table()), ['IDR', 20241203]);

        $this->assertSame(['rate' => '16721.5300000000', 'source' => 'ecb'], array_map('strval', (array) $row));
        $this->assertSame(20241203, Rates::latestDay());
    }

    /** Not final: the job's retry policy tries again. Logged at notice, so the error log has it. */
    public function testAFailedFetchFailsTheRunForARetry(): void
    {
        $this->respondWith(new \GuzzleHttp\Psr7\Response(503, [], 'busy'));

        $outcome = null;
        $log = $this->logDuring(function () use (&$outcome) {
            $outcome = $this->fetch();
        });

        $this->assertSame('failed', $outcome['outcome']);
        $this->assertFalse($outcome['final']);
        $this->assertStringStartsWith('Fetching ' . Ecb::HISTORY . ' failed: ', $outcome['message']);
        $this->assertStringContainsString($outcome['message'], $log);
        $this->assertTrue(Rates::isEmpty(), 'nothing stored');
    }

    public function testAFileThatIsNotTheEcbsStoresNothing(): void
    {
        $this->respondWith(new \GuzzleHttp\Psr7\Response(200, [], '<html><body>Maintenance</body></html>'));

        $outcome = $this->fetch();

        $this->assertSame('failed', $outcome['outcome']);
        $this->assertSame('The exchange rates file holds no rates.', $outcome['message']);
        $this->assertTrue(Rates::isEmpty());
    }

    /**
     * Deactivating stops the job (CurrencyConversionModuleTest) and keeps the table and its rates.
     *
     * @covers-setting currency_conversion.is_active
     * @covers-setting currency_conversion.schema_version
     */
    public function testDeactivatingKeepsTheRates(): void
    {
        self::dropTable();

        try {
            $this->assertTrue(\OWA\Core\CoreAPI::installModule('currency_conversion', $problem), (string) $problem);
            $this->assertTrue(\OWA\Core\CoreAPI::dbSingleton()->tableExists(Rates::table()), 'installing creates the table');
            $this->assertTrue((bool) \OWA\Core\CoreAPI::getSetting('currency_conversion', 'is_active'));
            $this->assertSame(1, (int) \OWA\Core\CoreAPI::getSetting('currency_conversion', 'schema_version'));

            $stored = Rates::store(\OWA\Module\CurrencyConversion\Classes\Ecb::parse(
                (string) file_get_contents(__DIR__ . '/fixtures/ecb-eurofxref-weekend.xml')));
            $this->assertSame(12, $stored['inserted']);

            $this->assertTrue(\OWA\Core\CoreAPI::deactivateModule('currency_conversion'));

            $this->assertFalse((bool) \OWA\Core\CoreAPI::getSetting('currency_conversion', 'is_active'));
            $this->assertTrue(\OWA\Core\CoreAPI::dbSingleton()->tableExists(Rates::table()), 'the table stays');

            $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf('SELECT COUNT(*) AS n FROM %s', Rates::table()));
            $this->assertSame(12, (int) $row['n'], 'and its rates');

        } finally {
            \OWA\Core\CoreAPI::persistSetting('currency_conversion', 'is_active', false);
            \OWA\Core\CoreAPI::persistSetting('currency_conversion', 'schema_version', false);
            \OWA\Core\CoreAPI::configSingleton()->save();
        }
    }
}
