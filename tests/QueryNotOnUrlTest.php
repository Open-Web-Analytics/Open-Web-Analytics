<?php

use PHPUnit\Framework\TestCase;
use OWA\Core\Controller\Ajax;
use OWA\Core\Controller\Rest\V2;
use OWA\Module\Base\Classes\ResultSetManager;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/tools/wiki/lib/rest.php';
require_once __DIR__ . '/tools/wiki/lib/modules.php';

/**
 * No URL carries a report query. A query's parts -- the parameter types of
 * ResultSetManager::QUERY_PARAMS -- are declared only by controllers that
 * take a JSON body by POST (an Ajax action, a REST v2 route that is not a
 * GET), and Core\Params decodes no text into one. The scripts' side is
 * tests/js/reporting/ReportingNamespace.test.js.
 */
final class QueryNotOnUrlTest extends TestCase
{
    /** @return list<string> the parameter types of a query's parts */
    private static function queryTypes(): array
    {
        return array_values(array_unique(array_column(ResultSetManager::QUERY_PARAMS, 'type')));
    }

    /** @return array<string, array{class: string, method: string}> every registered action and REST route */
    private static function controllers(): array
    {
        owa_wiki_all_modules();

        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->getMap('actions') as $action => $map) {
            $out["action $action"] = ['class' => (string) (is_array($map) ? ($map['class_name'] ?? '') : $map), 'method' => ''];
        }

        // Read from the route map, as the router reads it: a test module's
        // route may name a class that is not loaded.
        foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->restApiRoutes as $module => $versions) {
            foreach ((array) $versions as $version => $routes) {
                foreach ((array) $routes as $route => $methods) {
                    foreach ((array) $methods as $method => $r) {
                        $out["route $method $module/$version/$route"] = ['class' => (string) ($r['class_name'] ?? ''), 'method' => (string) $method];
                    }
                }
            }
        }

        return $out;
    }

    public function testTheQueryTypesAreTheListTypes(): void
    {
        $this->assertEqualsCanonicalizing(['names', 'sorts', 'filters'], self::queryTypes());
    }

    public function testOnlyAJsonBodyTakesAQueryPart(): void
    {
        $takers = [];

        foreach (self::controllers() as $label => $c) {

            if (!class_exists($c['class']) || !method_exists($c['class'], 'params')) {
                continue;
            }

            $parts = array_keys(array_filter((array) $c['class']::params(),
                static fn ($d) => in_array($d['type'] ?? '', self::queryTypes(), true)));

            if (!$parts) {
                continue;
            }

            $takers[] = $label;
            $body = is_subclass_of($c['class'], Ajax::class)
                || (is_subclass_of($c['class'], V2::class) && $c['method'] !== 'GET');

            $this->assertTrue($body, "$label takes " . implode(', ', $parts) . ' but is reachable by a link');
        }

        // The scan found the query's own takers, so it can fail.
        $this->assertContains('action base.reportQueryAjax', $takers);
        $this->assertContains('action base.funnelRowsAjax', $takers);
        $this->assertContains('action domstream.recordingsRowsAjax', $takers);
        $this->assertContains('route POST base/v2/reports', $takers);
    }

    /** A query string gives text; text in a query part's place is refused, never decoded. */
    public function testNoQueryPartIsDecodedFromText(): void
    {
        foreach (ResultSetManager::QUERY_PARAMS as $name => $declared) {

            $listed = [
                'names'   => ['pageViews'],
                'sorts'   => [['name' => 'pageViews']],
                'filters' => [[($declared['kind'] ?? 'dimension') => 'pagePath', 'value' => '/a']],
            ][$declared['type']];

            $this->assertSame([], \OWA\Core\Params::problems([$name => $declared], [$name => $listed]), "$name as a list");
            $this->assertNotSame([], \OWA\Core\Params::problems([$name => $declared], [$name => json_encode($listed)]),
                "$name as the JSON text a URL would carry");
        }
    }

    /** The heatmap's route takes its page as text, and no query part. */
    public function testTheOverlayRouteTakesAPageNotAQuery(): void
    {
        $params = \OWA\Module\Base\Controller\OverlayClicks::params();

        $this->assertSame('string', $params['pagePath']['type'] ?? null);
        $this->assertSame('string', $params['pagePathPlusQuery']['type'] ?? null);
        $this->assertSame([], array_intersect_key($params, ResultSetManager::QUERY_PARAMS));
    }
}
