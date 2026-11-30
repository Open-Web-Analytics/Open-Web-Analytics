<?php

use PHPUnit\Framework\TestCase;
use OWA\Core\Controller\Ajax;
use OWA\Core\Controller\Rest;
use OWA\Core\Controller\Rest\Overlay;
use OWA\Core\Controller\Rest\V1;
use OWA\Core\Controller\Rest\V2;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/tools/wiki/lib/rest.php';

/**
 * The transports by the registries: every REST route's controller is a
 * Controller\Rest\V1, Rest\V2 or Rest\Overlay by its version, every Ajax
 * action's a Controller\Ajax; each declares its parameters and reads them
 * through param(); only the bases decide the transport.
 */
final class RestRegistryTest extends TestCase
{
    /** The only routes on Rest\V1: the ones PHP SDK 1.2.0 and the WordPress plugin call. */
    private const ON_V1 = ['GET base/v1/sites', 'POST base/v1/sites'];

    /** A v1 route and the v2 route it is: the same trait answers both. */
    private const PAIRS = [
        'GET base/v1/sites'  => 'GET base/v2/profiles',
        'POST base/v1/sites' => 'POST base/v2/profiles',
    ];

    /** An Ajax action and the v2 route it is: the same trait answers both. */
    private const AJAX_PAIRS = [
        'base.reportQueryAjax' => 'POST base/v2/reports',
    ];

    /**
     * What only the bases decide: the credential, the method, the body, the
     * parameters a request may carry, and every answer.
     */
    private const TRANSPORT_METHODS = [
        'doAction', 'acceptedAuthMethods', 'transportRefusal', 'refusalFor', 'paramProblems',
        'paramsRefused', 'answer', 'param', 'declaresParam', 'allowedMethods', 'routeMethods',
        'notAuthenticatedAction', 'nonceFailedAction', 'authenticatedButNotCapableAction',
        'updateAction', 'errorAction', 'checkCapabilityAndAuthenticateUser',
    ];

    /** The classes whose methods are the transport's. */
    private const BASES = [
        \OWA\Core\Controller::class, \OWA\Core\AdminController::class, Rest::class, V1::class, V2::class, Overlay::class, Ajax::class,
    ];

    /** @return array<string, string> "<METHOD> <module>/<version>/<route>" => class */
    private static function routes(): array
    {
        return array_map(static fn ($r) => $r['class'], owa_wiki_rest_routes());
    }

    /** @return array<string, string> action => class, for every action named <module>.<name>Ajax */
    private static function ajaxActions(): array
    {
        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->getMap('actions') as $action => $map) {

            if (str_ends_with((string) $action, 'Ajax')) {
                $out[(string) $action] = (string) $map['class_name'];
            }
        }

        return $out;
    }

    /** @return list<string> the Rest and Ajax controllers */
    private static function controllers(): array
    {
        return array_values(array_unique(array_merge(
            array_values(array_filter(self::routes(), static fn ($c) => is_subclass_of($c, Rest::class))),
            array_values(self::ajaxActions()))));
    }

    public function testEveryRouteIsOnItsVersionsBase(): void
    {
        $bases  = ['v1' => V1::class, 'v2' => V2::class, Overlay::VERSION => Overlay::class];
        $routes = owa_wiki_rest_routes();

        $versions = array_values(array_unique(array_column($routes, 'version')));
        sort($versions);

        $this->assertSame(['overlay', 'v1', 'v2'], $versions);

        foreach ($routes as $route => $r) {
            $this->assertArrayHasKey($r['version'], $bases, "$route is of no version");
            $this->assertTrue(is_subclass_of($r['class'], $bases[$r['version']]), "$route is not on " . $bases[$r['version']]);
        }
    }

    /** Every Rest\Overlay a module ships is registered under overlay, as a GET. */
    public function testEveryOverlayIsAnOverlayRoute(): void
    {
        $overlays = array_filter(self::routes(), static fn ($c) => is_subclass_of($c, Overlay::class));

        $this->assertSame(['GET base/overlay/clicks', 'GET domstream/overlay/recording'], array_keys($overlays));

        $found = [];

        foreach (glob(dirname(__DIR__) . '/modules/*/Controller/*.php') as $file) {
            $class = 'OWA\\Module\\' . basename(dirname($file, 2)) . '\\Controller\\' . basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, Overlay::class)) {
                $found[] = $class;
            }
        }

        sort($found);
        $registered = array_values($overlays);
        sort($registered);

        $this->assertSame($registered, $found, 'an Overlay that is not registered under overlay');
    }

    /** Each version's base names its one credential; a route cannot name another. */
    public function testEachVersionTakesItsOneCredential(): void
    {
        foreach (self::routes() as $route => $class) {
            $this->assertSame(is_subclass_of($class, Overlay::class) ? ['overlay_token'] : ['app_password'],
                (new $class([]))->acceptedAuthMethods(), $route);
        }

        foreach ([V1::class, V2::class, Overlay::class] as $base) {
            $this->assertTrue((new ReflectionClassConstant($base, 'AUTH_METHODS'))->isFinal(), $base);
        }
    }

    /** The UI's report query and POST v2/reports are one trait, so they answer alike. */
    public function testEachAjaxActionOfAV2RouteSharesItsTrait(): void
    {
        $routes = self::routes();
        $ajax   = self::ajaxActions();

        foreach (self::AJAX_PAIRS as $action => $route) {

            $this->assertArrayHasKey($action, $ajax);
            $this->assertArrayHasKey($route, $routes);
            $this->assertContains(\OWA\Module\Base\Controller\Traits\ReportQuery::class, self::routeTraits($ajax[$action]), $action);
            $this->assertContains(\OWA\Module\Base\Controller\Traits\ReportQuery::class, self::routeTraits($routes[$route]), $route);

            foreach (['params', 'action'] as $method) {
                $this->assertSame((new ReflectionMethod($ajax[$action], $method))->getFileName(),
                    (new ReflectionMethod($routes[$route], $method))->getFileName(), "$action and $route: $method");
            }

            $this->assertSame((new $ajax[$action]([]))->getRequiredCapability(), (new $routes[$route]([]))->getRequiredCapability(), $action);
        }
    }

    /** v1 is the routes PHP SDK 1.2.0 and the WordPress plugin call: sites. */
    public function testOnlySitesIsOnV1(): void
    {
        $onV1 = array_keys(array_filter(self::routes(), static fn ($c) => is_subclass_of($c, V1::class)));

        sort($onV1);

        $this->assertSame(self::ON_V1, $onV1);
    }

    /** A template posts to an Ajax action at makeAjaxLink(): makeLink() adds the screen's kept state, which the action refuses. */
    public function testNoTemplateLinksToAnAjaxActionWithMakeLink(): void
    {
        $found = [];

        foreach (glob(dirname(__DIR__) . '/modules/*/templates/*.php') as $file) {
            if (preg_match_all('/makeLink\s*\([^;]*?Ajax[\'"]/', (string) file_get_contents($file), $m)) {
                $found[] = basename(dirname($file, 2)) . '/' . basename($file);
            }
        }

        $this->assertSame([], $found);
    }

    public function testEveryAjaxActionIsAnAjax(): void
    {
        $this->assertArrayHasKey('base.myAppPasswordCreateAjax', self::ajaxActions());

        foreach (self::ajaxActions() as $action => $class) {
            $this->assertTrue(is_subclass_of($class, Ajax::class), $action);
        }

        // And no Ajax is reached under another name.
        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->getMap('actions') as $action => $map) {
            // An action registered without a class is not a controller.
            $class = is_array($map) ? (string) ($map['class_name'] ?? '') : '';

            if ($class !== '' && is_subclass_of($class, Ajax::class)) {
                $this->assertStringEndsWith('Ajax', (string) $action);
            }
        }
    }

    public function testEveryControllerDeclaresItsParameters(): void
    {
        foreach (self::controllers() as $class) {
            $declaring = (new ReflectionMethod($class, 'params'))->getDeclaringClass()->getName();

            $this->assertNotContains($declaring, self::BASES, "$class does not declare params()");
        }
    }

    /** A route's params() and action() read param(), never the request around it. */
    public function testNoControllerReadsTheRequestAroundParam(): void
    {
        foreach (self::controllers() as $class) {

            preg_match_all('/(?:->(?:getParam|isParam)\(|\$this->get\(|getRequestParam\(|->params\[|\$params\[|getAllOwaParams\(|getRequestType\(|getServerParam\(|\$_(?:GET|POST|SERVER|COOKIE|REQUEST)\b|php:\/\/input|getStateParam\()[^)\]]*/',
                self::moduleSource($class), $m);

            $this->assertSame([], $m[0], "$class reads the request without param()");
        }
    }

    public function testEachV1RouteSharesItsTraitWithItsV2Route(): void
    {
        $routes = self::routes();

        foreach (self::PAIRS as $v1 => $v2) {

            $shared = array_intersect(self::routeTraits($routes[$v1]), self::routeTraits($routes[$v2]));

            $this->assertNotEmpty($shared, "$v1 and $v2 share no trait");
            $this->assertSame((new ReflectionMethod($routes[$v1], 'action'))->getFileName(),
                (new ReflectionMethod($routes[$v2], 'action'))->getFileName(), "$v1 and $v2 act differently");
        }

        // Every V1 route is one of the pairs.
        foreach (self::ON_V1 as $route) {
            $this->assertArrayHasKey($route, self::PAIRS);
        }
    }

    /** The two of a pair need the same capability. */
    public function testAPairNeedsOneCapability(): void
    {
        $routes = self::routes();

        foreach (self::PAIRS as $v1 => $v2) {
            $this->assertSame((new $routes[$v1]([]))->getRequiredCapability(), (new $routes[$v2]([]))->getRequiredCapability(), $v1);
        }
    }

    public function testNoControllerDecidesTheTransport(): void
    {
        foreach (self::controllers() as $class) {

            foreach (self::TRANSPORT_METHODS as $method) {

                if (!method_exists($class, $method)) {
                    continue;
                }

                $declaring = (new ReflectionMethod($class, $method))->getDeclaringClass()->getName();

                $this->assertContains($declaring, self::BASES, "$class overrides $method");
            }
        }
    }

    /** The bases' own answers cannot be replaced. */
    public function testTheBasesAnswersAreFinal(): void
    {
        foreach ([V1::class, V2::class, Overlay::class, Ajax::class] as $base) {
            foreach (['doAction' => false, 'acceptedAuthMethods' => true, 'transportRefusal' => true, 'paramProblems' => true,
                      'answer' => true, 'paramsRefused' => true, 'notAuthenticatedAction' => true, 'nonceFailedAction' => true,
                      'authenticatedButNotCapableAction' => true, 'updateAction' => true, 'errorAction' => true] as $method => $final) {

                if ($final) {
                    $this->assertTrue((new ReflectionMethod($base, $method))->isFinal(), "$base::$method");
                }
            }
        }
    }

    // ------------------------------------------------------------------

    /** The traits a route's class uses, its own and theirs, in a module's Controller/Traits. */
    private static function routeTraits(string $class): array
    {
        $out  = [];
        $todo = array_values(class_uses($class));

        while ($todo) {
            $t = array_shift($todo);
            $out[] = $t;
            $todo = array_merge($todo, array_values(class_uses($t)));
        }

        return array_values(array_filter(array_unique($out), static fn ($t) => str_contains($t, '\\Controller\\Traits\\')));
    }

    /**
     * The source of every method the class runs that a module ships, as the
     * class resolves it (RestParamsContractTest::sourceOf()).
     */
    private static function moduleSource(string $class): string
    {
        $src     = '';
        $modules = realpath(dirname(__DIR__) . '/modules') . '/';

        foreach ((new ReflectionClass($class))->getMethods() as $method) {

            $file = $method->getFileName() ? realpath($method->getFileName()) : false;

            if (!$file || !str_starts_with($file, $modules)) {
                continue;
            }

            $lines = file($file);
            $src  .= implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        }

        return $src;
    }
}
