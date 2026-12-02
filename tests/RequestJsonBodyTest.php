<?php

use PHPUnit\Framework\TestCase;
use OWA\Core\RequestContainer;

require_once __DIR__ . '/bootstrap_owa.php';

/** A request whose body is given rather than read from php://input. */
class RequestJsonBodyProbe extends RequestContainer
{
    public static $body = '';

    public static $reads = [];

    protected function readBody($max)
    {
        self::$reads[] = $max;

        return $max < 0 ? self::$body : substr(self::$body, 0, $max + 1);
    }
}

/**
 * Core\RequestContainer reads a JSON request body once, into the request's
 * params, as it reads a form's.
 */
final class RequestJsonBodyTest extends TestCase
{
    private $server;
    private $get;
    private $post;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->get    = $_GET;
        $this->post   = $_POST;
        RequestJsonBodyProbe::$reads = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET    = $this->get;
        $_POST   = $this->post;
    }

    private function request(string $method, string $type, string $body, array $get = [], array $post = []): RequestJsonBodyProbe
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_HOST']      = 'owa.example.test';
        $_SERVER['SERVER_PORT']    = 443;
        $_SERVER['REQUEST_URI']    = '/owa/api/index.php';
        $_SERVER['CONTENT_TYPE']   = $type;
        unset($_SERVER['CONTENT_LENGTH']);
        $_GET  = $get;
        $_POST = $post;

        RequestJsonBodyProbe::$body = $body;

        return new RequestJsonBodyProbe();
    }

    public function testAJsonObjectIsReadIntoTheParams(): void
    {
        $r = $this->request('POST', 'application/json; charset=utf-8',
            '{"owa_domain": "example.test", "propertyName": "Example", "tags": ["a", "b"]}');

        $this->assertNull($r->jsonBodyProblem());
        $this->assertSame('example.test', $r->getParam('domain'));
        $this->assertSame('Example', $r->getParam('propertyName'));
        $this->assertSame(['a', 'b'], $r->getParam('tags'));
    }

    /** As a form's: the body wins over the query string. */
    public function testTheBodyWinsOverTheQueryString(): void
    {
        $r = $this->request('POST', 'application/json', '{"name": "from the body"}',
            ['owa_do' => 'base.example', 'name' => 'from the query']);

        $this->assertSame('from the body', $r->getParam('name'));
        $this->assertSame('base.example', $r->getParam('do'));
    }

    /** A value arrives as a form would send it, so the controller reads one type from either. */
    public function testValuesArriveAsAFormSendsThem(): void
    {
        $r = $this->request('PATCH', 'application/json', '{"n": 5, "f": 1.5, "on": true, "off": false, "gone": null, "nested": {"x": 2}}');

        $this->assertSame('5', $r->getParam('n'));
        $this->assertSame('1.5', $r->getParam('f'));
        $this->assertSame('1', $r->getParam('on'));
        $this->assertSame('0', $r->getParam('off'));
        $this->assertFalse($r->getParam('gone'));
        $this->assertSame(['x' => '2'], $r->getParam('nested'));
    }

    /** Stripped of HTML as a form's values are. */
    public function testValuesAreCleanedAsAFormsAre(): void
    {
        // Not on a tracking request, as this test process boots (bootstrap_owa.php).
        $mode = \OWA\Core\CoreAPI::getSetting('base', 'tracking_mode');
        \OWA\Core\CoreAPI::setSetting('base', 'tracking_mode', false);

        try {
            $json = $this->request('POST', 'application/json', '{"name": "<b>Example</b>"}');
            $form = $this->request('POST', 'application/x-www-form-urlencoded', '', [], ['name' => '<b>Example</b>']);
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'tracking_mode', $mode);
        }

        $this->assertSame($form->getParam('name'), $json->getParam('name'));
        $this->assertStringNotContainsString('<b>', $json->getParam('name'));
    }

    public function testAnEmptyBodyIsOneWithNoMembers(): void
    {
        $r = $this->request('DELETE', 'application/json', '', ['owa_id' => '7']);

        $this->assertNull($r->jsonBodyProblem());
        $this->assertSame('7', $r->getParam('id'));
    }

    /** @dataProvider refusedBodies */
    public function testARefusedBodyGivesNoParams(string $body, string $problem): void
    {
        $r = $this->request('POST', 'application/json', $body, ['owa_do' => 'base.example']);

        $this->assertSame($problem, $r->jsonBodyProblem());
        $this->assertFalse($r->getParam('name'));
        $this->assertSame('base.example', $r->getParam('do'), 'the query string is still read');
    }

    public static function refusedBodies(): array
    {
        return [
            'not JSON'        => ['{"name": ', RequestContainer::BODY_MALFORMED],
            'form-encoded'    => ['name=Example', RequestContainer::BODY_MALFORMED],
            'a list'          => ['["name"]', RequestContainer::BODY_NOT_OBJECT],
            'an empty list'   => ['[]', RequestContainer::BODY_NOT_OBJECT],
            'a string'        => ['"name"', RequestContainer::BODY_NOT_OBJECT],
            'a number'        => ['5', RequestContainer::BODY_NOT_OBJECT],
            'too deep'        => [str_repeat('{"a":', 70) . '1' . str_repeat('}', 70), RequestContainer::BODY_MALFORMED],
        ];
    }

    public function testAnEmptyObjectIsAccepted(): void
    {
        $this->assertNull($this->request('POST', 'application/json', ' {} ')->jsonBodyProblem());
    }

    /** At most JSON_BODY_MAX_BYTES and one more is read, so a longer body is refused, not cut. */
    public function testALongerBodyIsRefused(): void
    {
        $fits = '{"name": "' . str_repeat('a', RequestContainer::JSON_BODY_MAX_BYTES - 12) . '"}';
        $this->assertSame(RequestContainer::JSON_BODY_MAX_BYTES, strlen($fits));

        $this->assertNull($this->request('POST', 'application/json', $fits)->jsonBodyProblem());
        $this->assertSame([RequestContainer::JSON_BODY_MAX_BYTES], RequestJsonBodyProbe::$reads);

        $over = $this->request('POST', 'application/json', '{"name": "' . str_repeat('a', RequestContainer::JSON_BODY_MAX_BYTES) . '"}');

        $this->assertSame(RequestContainer::BODY_TOO_LARGE, $over->jsonBodyProblem());
        $this->assertFalse($over->getParam('name'));
    }

    /** A Content-Length over the cap is refused without reading the body. */
    public function testALongerContentLengthIsRefusedUnread(): void
    {
        $this->request('GET', 'application/json', '');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_LENGTH'] = (string) (RequestContainer::JSON_BODY_MAX_BYTES + 1);
        RequestJsonBodyProbe::$body = '{"name": "x"}';

        $r = new RequestJsonBodyProbe();

        $this->assertSame(RequestContainer::BODY_TOO_LARGE, $r->jsonBodyProblem());
        $this->assertSame([], RequestJsonBodyProbe::$reads);
    }

    /** Other content types are read as before. */
    public function testAFormIsReadAsBefore(): void
    {
        $r = $this->request('POST', 'application/x-www-form-urlencoded', '{"name": "ignored"}', [], ['owa_name' => 'Example']);

        $this->assertNull($r->jsonBodyProblem());
        $this->assertSame('Example', $r->getParam('name'));
        $this->assertSame([], RequestJsonBodyProbe::$reads);

        $put = $this->request('PUT', 'application/x-www-form-urlencoded', 'owa_name=Put+example');

        $this->assertSame('Put example', $put->getParam('name'));
        $this->assertSame([-1], RequestJsonBodyProbe::$reads);
    }

    public function testAGetBodyIsNotRead(): void
    {
        $r = $this->request('GET', 'application/json', '{"name": "ignored"}', ['owa_metrics' => 'pageViews']);

        $this->assertSame('pageViews', $r->getParam('metrics'));
        $this->assertFalse($r->getParam('name'));
        $this->assertNull($r->jsonBodyProblem());
        $this->assertSame([], RequestJsonBodyProbe::$reads);
    }

    public function testTheMediaTypeIsReadWithoutItsParameters(): void
    {
        $this->assertSame('application/json', $this->request('GET', 'Application/JSON ; charset=UTF-8', '')->getMediaType());
        $this->assertSame('', $this->request('GET', '', '')->getMediaType());
    }
}
