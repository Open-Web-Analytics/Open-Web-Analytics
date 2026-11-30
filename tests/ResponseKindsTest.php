<?php

use OWA\Core\Response;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RecordingResponseSender.php';

/**
 * The headers each kind of answer is sent with, as Response::emit() sends
 * them: a screen, an Ajax action, a v1 and a v2 REST route, a 405, a
 * redirect. The pixel's are tests/LogEndpointTest.php's, under php-cgi.
 *
 * And what a forward keeps: a cookie set by a controller reaches the
 * response; a status or header set before a controller hands the request to
 * another does not.
 */
final class ResponseKindsTest extends TestCase
{
    private RecordingResponseSender $sent;

    private string $requestType;

    private string $method;

    private array $server;

    private const PAGE = [
        'cache-control'           => ['private, no-store'],
        'content-security-policy' => ["frame-ancestors 'self'"],
        'x-frame-options'         => ['SAMEORIGIN'],
    ];

    private const JSON = [
        'cache-control'          => ['private, no-store'],
        'content-type'           => ['application/json; charset=utf-8'],
        'x-content-type-options' => ['nosniff'],
    ];

    protected function setUp(): void
    {
        $request           = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $this->requestType = (string) \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        $this->method      = (string) $request->request_type;
        $this->server      = (array) $request->server;
        unset($request->server['HTTP_ORIGIN']);

        $this->sent = new RecordingResponseSender();
        Response::begin($this->sent);
    }

    protected function tearDown(): void
    {
        $request               = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $request->request_type = $this->method;
        $request->server       = $this->server;
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->requestType);
        Response::begin();
    }

    private function as(string $requestType, string $method = 'GET'): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $requestType);
        \OWA\Core\CoreAPI::serviceSingleton()->request->request_type = $method;
    }

    /** Render $data's view and emit: what was sent, and the body. */
    private function render(array $data): string
    {
        ob_start();
        $returned = \OWA\Core\CoreAPI::displayView($data);
        $printed  = ob_get_clean();

        Response::current()->emit();

        return (string) ($returned ?: $printed);
    }

    private static function sorted(array $headers): array
    {
        ksort($headers);

        return $headers;
    }

    /** A controller's protected method, called as the controller calls it. */
    private static function call(object $controller, string $method, ...$args)
    {
        return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
    }

    private static function v1(): \OWA\Module\Base\Controller\SitesRest
    {
        return new \OWA\Module\Base\Controller\SitesRest(['module' => 'base', 'version' => 'v1', 'do' => 'sites']);
    }

    private static function v2(): \OWA\Module\Base\Controller\ProfilesRestV2
    {
        return new \OWA\Module\Base\Controller\ProfilesRestV2(['module' => 'base', 'version' => 'v2', 'do' => 'profiles']);
    }

    public function testAScreenIsAPage(): void
    {
        $this->as(\OWA\Core\RequestType::UI);

        $this->render(['view' => 'base.error', 'error_msg' => 'Something.']);

        $this->assertNull($this->sent->status);
        $this->assertSame(self::sorted(self::PAGE), $this->sent->byName());
    }

    public function testAnAjaxActionIsJson(): void
    {
        $this->as(\OWA\Core\RequestType::UI, 'POST');

        $c = new class(['do' => 'base.testAjax']) extends \OWA\Core\Controller\Ajax {
            static function params()
            {
                return [];
            }
        };

        $body = $this->render(self::call($c, 'answer', 201, null, ['a' => 1]));

        $this->assertSame(201, $this->sent->status);
        $this->assertSame(self::sorted(self::JSON), $this->sent->byName());
        $this->assertSame(['data' => ['a' => 1], 'error' => null], json_decode($body, true));
    }

    public function testAV1RouteIsJsonAndVariesByOrigin(): void
    {
        $this->as(\OWA\Core\RequestType::REST);

        $body = $this->render(self::call(self::v1(), 'answer', 200, null, ['a' => 1]));

        $this->assertSame(200, $this->sent->status);
        $this->assertSame(self::sorted(self::JSON + ['vary' => ['Origin']]), $this->sent->byName());
        $this->assertSame(200, json_decode($body, true)['httpResponse']['status_code'] ?? null, $body);
    }

    public function testAV2RouteIsJson(): void
    {
        $this->as(\OWA\Core\RequestType::REST);

        $this->render(self::call(self::v2(), 'answer', 201, null, ['a' => 1]));

        $this->assertSame(201, $this->sent->status);
        $this->assertSame(self::sorted(self::JSON), $this->sent->byName());
    }

    public function testAV1405ListsTheRoutesMethods(): void
    {
        $this->as(\OWA\Core\RequestType::REST, 'DELETE');

        $body = $this->render(self::call(self::v1(), 'refusalFor', ['GET'], ['GET', 'POST']));

        $this->assertSame(405, $this->sent->status);
        $this->assertSame(self::sorted(self::JSON + ['allow' => ['GET, POST'], 'vary' => ['Origin']]), $this->sent->byName());
        $this->assertSame(405, json_decode($body, true)['httpResponse']['status_code'] ?? null, $body);
    }

    public function testAV2405ListsTheRoutesMethods(): void
    {
        $this->as(\OWA\Core\RequestType::REST, 'DELETE');

        $this->render(self::call(self::v2(), 'refusalFor', ['GET', 'POST'], []));

        $this->assertSame(405, $this->sent->status);
        $this->assertSame(self::sorted(self::JSON + ['allow' => ['GET, POST']]), $this->sent->byName());
    }

    /** A redirect from index.php: the page's headers, the 302 and its Location, once. */
    public function testARedirectIsA302WithThePagesHeaders(): void
    {
        $target = \OWA\Core\Lib::resolveRedirectUrl(\OWA\Core\CoreAPI::getSetting('base', 'public_url') . 'index.php?owa_do=base.reportDashboard');

        Response::current()->setKind(Response::kindForAction('base.loginForm'));
        \OWA\Core\Lib::redirectBrowser($target);
        Response::current()->emit();

        $this->assertSame(302, $this->sent->status);
        $this->assertSame(self::sorted(self::PAGE + ['location' => [$target]]), $this->sent->byName());
        $this->assertCount(1, array_filter($this->sent->headers, static fn ($h) => stripos($h[0], 'Location:') === 0));
    }

    /** index.php's kind for a response no view renders. */
    public function testAnAjaxActionsNameAsksForJson(): void
    {
        $this->assertSame(Response::JSON, Response::kindForAction('base.myAppPasswordCreateAjax'));
        $this->assertSame(Response::PAGE, Response::kindForAction('base.reportDashboard'));
        $this->assertSame(Response::PAGE, Response::kindForAction(false));
        $this->assertSame(Response::PAGE, Response::kindForAction(['base.xAjax']));
    }

    /** A mail renders no response: the request's own kind stays. */
    public function testAMailViewLeavesTheKind(): void
    {
        Response::current()->setKind(Response::JSON);

        $this->assertNull((new \OWA\Core\View\Mail())->responseKind());
        $this->assertNull((new \OWA\Core\View\Cli())->responseKind());
        $this->assertSame(Response::JSON, Response::current()->kind());
    }

    public function testACookieSetByAControllerReachesTheResponse(): void
    {
        $this->as(\OWA\Core\RequestType::UI);

        $c = new class([]) extends \OWA\Core\Controller {
            function action()
            {
                \OWA\Core\CoreAPI::createCookie('kinds_probe', 'v', 0, '/', '');
                $this->setView('base.error');
                $this->set('error_msg', 'Something.');
            }
        };

        $this->render((array) $c->doAction());

        $this->assertSame(['owa_kinds_probe'], array_column($this->sent->cookies, 'name'));
        $this->assertSame('v', $this->sent->cookies[0]['value']);
    }

    /**
     * A controller that hands the request to another: the status and the
     * headers it set are not the other's; its cookie is still sent.
     */
    public function testAForwardDropsTheStatusAndHeadersSetBeforeIt(): void
    {
        $this->as(\OWA\Core\RequestType::UI);

        $target = new class([]) extends \OWA\Core\Controller {
            function action()
            {
                $this->setView('base.error');
                $this->set('error_msg', 'Refused.');
            }
        };

        $c = new class([], $target) extends \OWA\Core\Controller {
            function __construct($params, private \OWA\Core\Controller $target)
            {
                parent::__construct($params);
            }
            function action()
            {
                \OWA\Core\CoreAPI::createCookie('kinds_probe', 'v', 0, '/', '');
                \OWA\Core\Response::current()->setStatus(422)->setHeader('X-Before', 'forward')->redirect('https://elsewhere.example.com/');

                return self::forwardTo($this->target);
            }
        };

        $this->render((array) $c->doAction());

        $this->assertNull($this->sent->status, 'the forwarded response has its own status');
        $this->assertSame(self::sorted(self::PAGE), $this->sent->byName());
        $this->assertSame(['owa_kinds_probe'], array_column($this->sent->cookies, 'name'));
    }
}
