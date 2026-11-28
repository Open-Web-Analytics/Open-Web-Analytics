<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\CurrencyConversion\Classes\Ecb;
use OWA\Module\CurrencyConversion\Classes\Rates;

/**
 * The ECB's files are read safely, and storing a file twice writes nothing the
 * second time (Rates::plan()). No request leaves the process: fetch() runs
 * through a Guzzle MockHandler.
 */
final class CurrencyConversionEcbTest extends TestCase
{
    protected function tearDown(): void
    {
        Ecb::$handler = null;
    }

    private static function fixture(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/ecb-eurofxref-weekend.xml');
    }

    /** @return list<array{day: int, currency: string, rate: string}> */
    private static function parse(string $xml): array
    {
        return iterator_to_array(Ecb::parse($xml), false);
    }

    private function assertRefused(string $xml, string $message): void
    {
        try {
            self::parse($xml);
            $this->fail('read: ' . $message);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /** Friday, then Monday and Tuesday, newest first as the ECB lists them: the weekend has no day. */
    public function testTheFileIsReadInItsOrderWithTheWeekendMissing(): void
    {
        $rates = self::parse(self::fixture());

        $this->assertCount(12, $rates);

        $this->assertSame([20241203, 20241202, 20241129], array_values(array_unique(array_column($rates, 'day'))),
            'no 20241130 or 20241201');

        $this->assertSame(['day' => 20241203, 'currency' => 'USD', 'rate' => '1.0500'], $rates[0],
            'the rate as published, as a string');
        $this->assertSame(['day' => 20241203, 'currency' => 'IDR', 'rate' => '16721.53'], $rates[3]);
        $this->assertSame(['day' => 20241129, 'currency' => 'GBP', 'rate' => '0.83100'], $rates[10]);
    }

    /** No entity is ever declared: a DOCTYPE is refused before anything after it is read. */
    public function testADoctypeIsRefusedAndNoEntityIsExpanded(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'owa-fx-');
        file_put_contents($secret, 'SECRET-CONTENT');

        try {
            $xxe = '<?xml version="1.0"?>' . "\n"
                . '<!DOCTYPE e [ <!ENTITY x SYSTEM "file://' . $secret . '"> ]>'
                . '<e><Cube><Cube time="2024-12-03"><Cube currency="USD" rate="&x;"/></Cube></Cube></e>';

            $this->assertRefused($xxe, 'DOCTYPE');

            $bomb = '<?xml version="1.0"?><!DOCTYPE e [ <!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"> ]>'
                . '<e><Cube time="2024-12-03"><Cube currency="USD" rate="&b;"/></Cube></e>';

            $this->assertRefused($bomb, 'DOCTYPE');
        } finally {
            unlink($secret);
        }
    }

    public function testADocumentThatIsNotTheEcbsIsRefused(): void
    {
        $day = static fn (string $cubes) => '<?xml version="1.0"?><e><Cube><Cube time="2024-12-03">' . $cubes . '</Cube></Cube></e>';

        $this->assertRefused('', 'empty or not XML');
        $this->assertRefused('<html><body>Service unavailable', 'not well-formed');
        $this->assertRefused('<?xml version="1.0"?><e><Cube></Cube></e>', 'holds no rates');
        $this->assertRefused('<?xml version="1.0"?><e><Cube><Cube currency="USD" rate="1.05"/></Cube></e>', 'outside a day');
        $this->assertRefused('<?xml version="1.0"?><e><Cube time="2024-02-30"><Cube currency="USD" rate="1.05"/></Cube></e>', 'not a date: 2024-02-30');
        $this->assertRefused($day('<Cube currency="usd" rate="1.05"/>'), 'not an ISO 4217 code: usd');
        $this->assertRefused($day('<Cube currency="USD" rate="0.0000"/>'), 'not a positive number: 0.0000');
        $this->assertRefused($day('<Cube currency="USD" rate="-1.05"/>'), 'not a positive number: -1.05');
        $this->assertRefused($day('<Cube currency="USD" rate="1,05"/>'), 'not a positive number: 1,05');
        $this->assertRefused($day('<Cube currency="USD"/>'), 'not a positive number');
        // More digits before the point than the column holds.
        $this->assertRefused($day('<Cube currency="USD" rate="12345678901.5"/>'), 'not a positive number');
    }

    /** Storing a file into a table that already holds it writes nothing. */
    public function testStoringTheSameRatesAgainChangesNothing(): void
    {
        $given = [];

        foreach (self::parse(self::fixture()) as $r) {
            $given[$r['day']][$r['currency']] = $r['rate'];
        }

        $first = Rates::plan($given, []);

        $this->assertCount(12, $first['insert']);
        $this->assertSame([], $first['update']);
        $this->assertSame(0, $first['unchanged']);

        // As the table reads them back: DECIMAL(20,10).
        $stored = [];

        foreach ($first['insert'] as $r) {
            $stored[$r['day']][$r['currency']] = number_format((float) $r['rate'], 10, '.', '');
        }

        $this->assertSame('16721.5300000000', $stored[20241203]['IDR']);

        $this->assertSame(['insert' => [], 'update' => [], 'unchanged' => 12], Rates::plan($given, $stored));

        $given[20241202]['JPY'] = '157.60';
        unset($stored[20241129]['GBP']);

        $plan = Rates::plan($given, $stored);

        $this->assertSame([['day' => 20241129, 'currency' => 'GBP', 'rate' => '0.83100']], $plan['insert']);
        $this->assertSame([['day' => 20241202, 'currency' => 'JPY', 'rate' => '157.60']], $plan['update'],
            'a corrected rate is rewritten');
        $this->assertSame(10, $plan['unchanged']);
    }

    public function testADecimalComparesByValue(): void
    {
        $this->assertSame('1.0817', Rates::canonical('1.0817000000'));
        $this->assertSame('157', Rates::canonical('157.0000000000'));
        $this->assertSame('157', Rates::canonical('157'));
        $this->assertSame('0.829', Rates::canonical('0.82900'));
        $this->assertSame('0.829', Rates::canonical('00.8290000000'));
        $this->assertSame('10', Rates::canonical('10'), 'a zero before the point stays');
        $this->assertSame('0', Rates::canonical('0.0000000000'));
    }

    /** One GET of the URL given, with OWA's user agent and a timeout. */
    public function testTheRequest(): void
    {
        $history = [];
        $stack   = new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(200, [], self::fixture())]);

        Ecb::$handler = static function ($request, array $options) use ($stack, &$history) {
            $history[] = ['request' => $request, 'options' => $options];

            return $stack($request, $options);
        };

        $this->assertSame(self::fixture(), Ecb::fetch(Ecb::RECENT));

        $this->assertCount(1, $history);

        $request = $history[0]['request'];

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml', (string) $request->getUri());
        $this->assertSame(\OWA\Module\Base\Classes\AutoUpdate\Releases::userAgent(), $request->getHeaderLine('User-Agent'));
        $this->assertStringStartsWith('OpenWebAnalytics/', $request->getHeaderLine('User-Agent'));
        $this->assertSame(Ecb::TIMEOUT, $history[0]['options']['timeout']);
        $this->assertSame(Ecb::CONNECT_TIMEOUT, $history[0]['options']['connect_timeout']);
        $this->assertSame(['https'], $history[0]['options']['allow_redirects']['protocols']);

        $this->assertSame('https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist.xml', Ecb::HISTORY,
            'directly from the ECB, not through the update host');
    }

    public function testAFailedRequestSaysWhy(): void
    {
        Ecb::$handler = new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(503, [], 'busy')]);

        try {
            Ecb::fetch(Ecb::HISTORY);
            $this->fail('a 503 gave a body');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Fetching ' . Ecb::HISTORY . ' failed: ', $e->getMessage());
            $this->assertStringContainsString('503', $e->getMessage());
        }

        Ecb::$handler = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Exception\ConnectException('timed out', new \GuzzleHttp\Psr7\Request('GET', Ecb::RECENT)),
        ]);

        try {
            Ecb::fetch(Ecb::RECENT);
            $this->fail('a timeout gave a body');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }
    }
}
