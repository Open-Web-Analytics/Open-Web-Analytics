<?php

use OWA\Core\Response;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RecordingResponseSender.php';

/**
 * Core\Response: what it holds, and what emit() sends.
 */
final class ResponseTest extends TestCase
{
    private RecordingResponseSender $sent;

    private Response $r;

    protected function setUp(): void
    {
        $this->sent = new RecordingResponseSender();
        $this->r    = new Response($this->sent);
    }

    public function testNothingSetSendsNothing(): void
    {
        $this->assertTrue($this->r->emit());
        $this->assertNull($this->sent->status, 'PHP keeps its own 200');
        $this->assertSame([], $this->sent->headers);
        $this->assertSame([], $this->sent->cookies);
        $this->assertSame(200, $this->r->status());
    }

    public function testSetReplacesEveryHeaderOfTheNameWhateverItsCase(): void
    {
        $this->r->addHeader('X-A', 'one')->addHeader('x-a', 'two')->setHeader('X-a', 'three');

        $this->assertSame(['X-a: three'], $this->r->headers());
        $this->assertSame(['three'], $this->r->headerValues('X-A'));
    }

    public function testAddKeepsEarlierValuesAndEachIsSentWithoutReplacing(): void
    {
        $this->r->addHeader('Vary', 'Origin')->addHeader('Vary', 'Accept-Encoding');
        $this->r->emit();

        $this->assertSame([['Vary: Origin', true], ['Vary: Accept-Encoding', false]], $this->sent->headers);
        $this->assertSame(['vary' => ['Origin', 'Accept-Encoding']], $this->sent->byName());
    }

    public function testRemoveDropsEveryHeaderOfTheName(): void
    {
        $this->r->setHeader('X-A', '1')->addHeader('X-A', '2')->setHeader('X-B', '3')->removeHeader('x-a');

        $this->assertSame(['X-B: 3'], $this->r->headers());
    }

    public function testAKindsHeadersComeFirstAndANamedHeaderReplacesOne(): void
    {
        $this->r->setKind(Response::PAGE)->setHeader('cache-control', 'no-store')->setHeader('X-Other', 'x');

        $this->assertSame([
            "Content-Security-Policy: frame-ancestors 'self'",
            'X-Frame-Options: SAMEORIGIN',
            'cache-control: no-store',
            'X-Other: x',
        ], $this->r->headers());
    }

    public function testRemovingANamedHeaderRestoresTheKinds(): void
    {
        $this->r->setKind(Response::JSON)->setHeader('Cache-Control', 'no-cache')->removeHeader('Cache-Control');

        $this->assertSame(['private, no-store'], $this->r->headerValues('Cache-Control'));
    }

    public function testTheLastKindSetIsTheResponses(): void
    {
        $this->r->setKind(Response::PAGE)->setKind(Response::JSON);

        $this->assertSame(Response::JSON, $this->r->kind());
        $this->assertSame([], $this->r->headerValues('X-Frame-Options'));
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->r->setKind('xml');
    }

    public function testEachKindsHeaders(): void
    {
        $sets = [];
        foreach (array_keys(Response::SETS) as $kind) {
            $sets[$kind] = (new Response())->setKind($kind)->headers();
        }

        $this->assertSame([
            'page'  => ['Cache-Control: private, no-store', "Content-Security-Policy: frame-ancestors 'self'", 'X-Frame-Options: SAMEORIGIN'],
            'json'  => ['Content-Type: application/json; charset=utf-8', 'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store'],
            'pixel' => ['Content-Type: image/gif', 'Cache-Control: private, no-store'],
            'plain' => ['Content-Type: text/plain; charset=utf-8', 'Cache-Control: no-store'],
        ], $sets);
    }

    public function testAHeaderIsOneLine(): void
    {
        $this->r->setHeader("X-A\r\nSet-Cookie: x", "a\r\nSet-Cookie: b=c");

        $this->assertSame(['X-ASet-Cookie x: a  Set-Cookie: b=c'], $this->r->headers());
    }

    public function testARedirectIsA302WithItsLocation(): void
    {
        $this->r->redirect('https://owa.example.test/owa/');
        $this->r->emit();

        $this->assertSame(302, $this->sent->status);
        $this->assertSame(['location' => ['https://owa.example.test/owa/']], $this->sent->byName());
    }

    public function testAllowListsTheMethods(): void
    {
        $this->r->allow(['GET', 'POST']);

        $this->assertSame(['Allow: GET, POST'], $this->r->headers());
    }

    public function testEveryCookieIsSentInOrderEvenTwoOfOneName(): void
    {
        $this->r->setCookie('owa_p', '', ['expires' => 1, 'domain' => '.example.test'])
            ->setCookie('owa_p', 'v', ['expires' => 0])
            ->setCookie('owa_x', false);
        $this->r->emit();

        $this->assertSame([
            ['name' => 'owa_p', 'value' => '', 'options' => ['expires' => 1, 'domain' => '.example.test']],
            ['name' => 'owa_p', 'value' => 'v', 'options' => ['expires' => 0]],
            ['name' => 'owa_x', 'value' => '', 'options' => []],
        ], $this->sent->cookies);
    }

    public function testEmitSendsStatusThenHeadersThenCookies(): void
    {
        $calls  = new \ArrayObject();
        $sender = new class ($calls) extends RecordingResponseSender {
            public function __construct(private \ArrayObject $calls)
            {
            }
            public function status($code)
            {
                $this->calls[] = 'status';
            }
            public function header($line, $replace)
            {
                $this->calls[] = 'header';
            }
            public function cookie($name, $value, array $options)
            {
                $this->calls[] = 'cookie';
            }
        };

        (new Response($sender))->setCookie('c', 'v')->setHeader('X-A', 'a')->setStatus(201)->emit();

        $this->assertSame(['status', 'header', 'cookie'], $calls->getArrayCopy());
    }

    public function testEmitSendsOnceAndLaterCallsSendNothing(): void
    {
        $this->r->setStatus(404)->setHeader('X-A', 'a')->setCookie('c', 'v');

        $this->assertFalse($this->r->emitted());
        $this->assertTrue($this->r->emit());
        $this->assertTrue($this->r->emitted());

        $this->r->setHeader('X-B', 'b');
        $this->assertFalse($this->r->emit());
        $this->assertFalse($this->r->emit());

        $this->assertSame(404, $this->sent->status);
        $this->assertSame([['X-A: a', true]], $this->sent->headers);
        $this->assertCount(1, $this->sent->cookies);
    }

    public function testOutputAlreadyStartedSendsNothingAndLogsWhatWasLostAndWhere(): void
    {
        $this->sent->startedAt = '/var/www/owa/modules/Base/templates/stray.php:12';
        $this->r->setKind(Response::PAGE)->redirect('https://owa.example.test/')->setCookie('owa_u', 'secret')->setCookie('owa_p', 'secret');

        $this->assertFalse($this->r->emit());

        $this->assertNull($this->sent->status);
        $this->assertSame([], $this->sent->headers);
        $this->assertSame([], $this->sent->cookies);
        $this->assertSame([
            'The response was not sent, because output started at /var/www/owa/modules/Base/templates/stray.php:12.'
            . ' Lost: status 302; headers Cache-Control, Content-Security-Policy, X-Frame-Options, Location; cookies owa_u, owa_p.',
        ], $this->sent->logged);
        $this->assertStringNotContainsString('secret', $this->sent->logged[0]);
    }

    public function testOutputAlreadyStartedWithNothingToSendLogsNothing(): void
    {
        $this->sent->startedAt = 'somewhere.php:1';

        $this->assertFalse($this->r->emit());
        $this->assertSame([], $this->sent->logged);
    }

    public function testResetToBaselineKeepsTheKindAndTheCookies(): void
    {
        $this->r->setKind(Response::PAGE)->setStatus(422)->redirect('https://owa.example.test/')
            ->setHeader('Allow', 'GET')->setCookie('owa_u', 'v');

        $this->r->resetToBaseline();

        $this->assertSame(200, $this->r->status());
        $this->assertSame(Response::PAGE, $this->r->kind());
        $this->assertSame((new Response())->setKind(Response::PAGE)->headers(), $this->r->headers());
        $this->assertCount(1, $this->r->cookies());
    }

    public function testBeginStartsANewCurrentResponse(): void
    {
        $first = Response::begin();
        $first->setStatus(500);

        $this->assertSame($first, Response::current());

        $second = Response::begin($this->sent);

        $this->assertNotSame($first, $second);
        $this->assertSame($second, Response::current());
        $this->assertSame(200, Response::current()->status());
    }
}
