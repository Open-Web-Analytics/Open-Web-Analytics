<?php

use PHPUnit\Framework\TestCase;
use OWA\Core\Controller;
use OWA\Core\Params;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/tools/wiki/lib/rest.php';

/**
 * Every REST route declares the parameters it reads (Controller::params()),
 * each with a type Core\Params knows, and reads them through param(), or
 * input() and AddsProfile::profileInput(), which are param() on a controller
 * that declares them.
 *
 * Read from the source of the methods the route's controller runs
 * (sourceOf()). Controller::param() also throws at run time for a name the
 * controller does not declare.
 */
final class RestParamsContractTest extends TestCase
{
    /** @return array<string, string> "<METHOD> <route>" => controller class */
    private function routes(): array
    {
        $routes = array_map(static fn ($r) => $r['class'], owa_wiki_rest_routes());

        $this->assertArrayHasKey('GET domstream/overlay/recording', $routes);
        $this->assertArrayHasKey('DELETE base/v2/users', $routes);

        return $routes;
    }

    /**
     * The source of every method the controller runs that a module ships: its
     * own, and those it inherits from module classes or takes from a module's
     * trait, each as the class resolves it, so a method replaced by an
     * override is not read. Core's are not read: Core\Controller,
     * ReportController and PropertyScopedAccess read the request as they do
     * for every controller.
     */
    private function sourceOf(string $class): string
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

    public function testEveryDeclarationHasAKnownType(): void
    {
        foreach ($this->routes() as $route => $class) {

            $declared = Params::declarations($class::params());

            foreach ($declared as $name => $d) {

                if (isset($d['retired'])) {
                    continue;
                }

                $this->assertIsString($d['description'] ?? null, "$route $name has no description");
                $this->assertFalse(!empty($d['required']) && array_key_exists('default', $d), "$route $name is required and has a default");

                if (array_key_exists('default', $d) && $d['default'] !== null) {
                    $this->assertSame([], Params::problems([$d['key'] => $d], [$name => $d['default']]), "$route $name: its default is not a value it takes");
                }

                if (isset($d['not_before'])) {
                    $this->assertSame('date', $declared[$d['not_before']]['type'] ?? null, "$route $name follows no date");
                }
            }
        }
    }

    public function testNoRouteReadsAParameterAroundParam(): void
    {
        foreach ($this->routes() as $route => $class) {

            preg_match_all('/(?:->(?:getParam|isParam)\(|\$this->get\(|getRequestParam\(|->params\[|\$params\[|getAllOwaParams\()[^)\]]*/',
                $this->sourceOf($class), $m);

            $this->assertSame([], $m[0], "$route reads a parameter without param()");
        }
    }

    public function testEveryParameterARouteReadsIsDeclared(): void
    {
        foreach ($this->routes() as $route => $class) {

            $accepted = array_keys(Params::declarations($class::params()));

            // A v1 route's trait reads a parameter by its 2.0 name (Rest\V1::param()).
            if (is_subclass_of($class, \OWA\Core\Controller\Rest\V1::class)) {
                $names    = (new ReflectionMethod($class, 'v1Names'))->invoke(null);
                $accepted = array_merge($accepted, array_values(array_intersect_key($names, array_flip($accepted))));
            }

            preg_match_all('/->(?:param|input)\(\s*[\'"]([^\'"]+)[\'"]/', $this->sourceOf($class), $m);

            $this->assertSame([], array_values(array_diff(array_unique($m[1]), $accepted)),
                "$route reads parameters its params() does not declare");

            // AddsProfile's inputs, by the route's names for them (ProfilesCreate::profileParamName()).
            // ProfilesCreate::profileInput() reads only one the route declares: v2 takes no site_family.
            preg_match_all('/->profileInput\(\s*[\'"]([^\'"]+)[\'"]/', $this->sourceOf($class), $m);

            if (!$m[1]) {
                continue;
            }

            $this->assertTrue(method_exists($class, 'profileParamName'), "$route reads AddsProfile's inputs without naming its own");

            $read = array_map([$class, 'profileParamName'], array_unique($m[1]));

            $this->assertSame([], array_values(array_diff(array_diff($read, ['site_family']), $accepted)),
                "$route reads parameters its params() does not declare");
        }
    }

    /** What every request carries, and what a route passes through, is not also declared. */
    public function testTheAcceptedNamesAreEachAcceptedOnce(): void
    {
        foreach ($this->routes() as $route => $class) {

            $declared = array_keys(Params::declarations($class::params()));
            $through  = array_keys($class::passThroughParams());

            $this->assertSame([], array_values(array_intersect($declared, Controller::REST_REQUEST_PARAMS)), "$route declares a request parameter");
            $this->assertSame([], array_values(array_intersect($declared, $through)), "$route declares what it passes through");
            $this->assertSame([], array_values(array_intersect($through, Controller::REST_REQUEST_PARAMS)), "$route passes through a request parameter");
        }
    }

    /** Only the recording player's route passes parameters through (its link's period), and says why. */
    public function testOnlyTheOverlayRoutesPassParametersThrough(): void
    {
        $through = [];

        foreach ($this->routes() as $route => $class) {

            foreach ($class::passThroughParams() as $name => $why) {
                $this->assertNotSame('', trim((string) $why), "$route passes $name through without saying why");
            }

            if ($class::passThroughParams()) {
                $through[] = $route;
            }
        }

        $this->assertSame(['GET domstream/overlay/recording'], $through);
    }

    /** Each route's path segments are parameters it declares. */
    public function testEveryPathSegmentIsDeclared(): void
    {
        foreach (owa_wiki_rest_routes() as $route => $r) {

            $this->assertSame([], array_values(array_diff($r['path'], array_keys(Params::declarations($r['class']::params())))),
                "$route names a path segment it does not declare");
        }
    }

    /** The route reference is generated from the declarations. */
    public function testTheReferenceShowsEachRoutesParameters(): void
    {
        $section = require __DIR__ . '/tools/wiki/sections/rest.php';

        $this->assertStringContainsString("Takes no parameters.\n", $section('get-base-v2-users'));
        $this->assertStringContainsString('| `streamType` | One of `web`, `app`. | `web` |', $section('post-base-v1-sites'));
        $this->assertStringContainsString('Also the path segment: `base/v2/users/<userId>`.', $section('delete-base-v2-users'));
        $this->assertStringContainsString('Also the path segment: `base/v2/profiles/<profileId>/users`.', $section('post-base-v2-profiles-users'));
        $this->assertStringContainsString('| `dimensionFilters` | A JSON list: `[{"dimension": <name>', $section('post-base-v2-reports'));
        $this->assertStringContainsString('| `rowValues` | A JSON object: `{<dimension>: [<value>, ...], ...}` |', $section('post-base-v2-reports'));
        $this->assertStringContainsString('| Required | The user to delete. Also the path segment', $section('delete-base-v2-users'));
        $this->assertStringContainsString('#### `POST base/v1/sites`', $section());

        $this->expectException(RuntimeException::class);
        $section('get-base-v1-nosuchroute');
    }

    /** An overlay's route (Controller\Rest\Overlay) is not part of the API, so the reference leaves it out. */
    public function testTheReferenceLeavesTheOverlayRoutesOut(): void
    {
        $section = require __DIR__ . '/tools/wiki/sections/rest.php';

        $this->assertArrayHasKey('GET base/overlay/clicks', $this->routes());
        $this->assertStringNotContainsString('overlay', $section());

        foreach (['get-base-overlay-clicks', 'get-domstream-overlay-recording'] as $route) {
            try {
                $section($route);
                $this->fail("$route is in the reference");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('no route by that name', $e->getMessage());
            }
        }
    }
}
