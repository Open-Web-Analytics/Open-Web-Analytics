<?php

use PHPUnit\Framework\TestCase;
use OWA\Core\Controller;

require_once __DIR__ . '/bootstrap_owa.php';

/** A REST route reading two declared parameters, answering 200 with them. */
class RestParamsProbe extends Controller
{
    public $ran = false;

    public static function params()
    {
        return [
            'count' => ['type' => 'integer', 'min' => 1, 'max' => 5, 'required' => true, 'description' => 'How many.'],
            'kind'  => ['type' => 'select', 'options' => ['a', 'b'], 'default' => 'a', 'description' => 'Which.'],
        ];
    }

    public static function passThroughParams()
    {
        return ['format' => 'Sent by a client.'];
    }

    public function action()
    {
        $this->ran = true;
        $this->set('response', ['count' => $this->param('count'), 'kind' => $this->param('kind')]);
    }

    public function success()
    {
        $this->restResponse(200, 'response');
    }

    public function data(): array
    {
        return $this->data;
    }
}

/** A REST route that takes no parameters. */
class RestParamsNoneProbe extends Controller
{
    public function action()
    {
    }

    public function success()
    {
        $this->restResponse(200);
    }
}

/**
 * The REST API's declared parameters: Controller::doAction() refuses, with a
 * 400 in the REST envelope naming each parameter, one a route does not
 * declare and a declared one whose value it does not take, before action().
 *
 * No database: the probes need no capability, and the routes' own
 * declarations are checked with restParamProblems().
 */
final class RestParamsTest extends TestCase
{
    private $priorType;

    private int $status;

    protected function setUp(): void
    {
        $this->priorType = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        $this->status    = http_response_code() ?: 200;
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::REST);
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->priorType);
        http_response_code($this->status);
    }

    /** @return array{0: RestParamsProbe, 1: array<string, mixed>} the probe, and its answer rendered */
    /** The probe as the route of a REST request: CoreAPI passes the route as rest_route. */
    private function ask(array $params, string $class = RestParamsProbe::class): array
    {
        $c    = new $class($params + ['rest_route' => ['class_name' => $class]]);
        $data = (array) $c->doAction();

        ob_start();
        $returned = \OWA\Core\CoreAPI::displayView($data);
        $captured = ob_get_clean();
        $json = json_decode(($returned !== null && $returned !== '') ? (string) $returned : (string) $captured, true);

        $this->assertIsArray($json, 'the answer is not JSON');

        return [$c, $json];
    }

    /** @return array<string, string> name => message, from the envelope's errors */
    private static function problems(array $json): array
    {
        $out = [];

        foreach ((array) $json['error'] as $error) {
            if (is_array($error) && !isset($error['headline'])) {
                $out += $error;
            }
        }

        return $out;
    }

    public function testDeclaredValuesReachTheActionTyped(): void
    {
        [$c, $json] = $this->ask(['count' => '3']);

        $this->assertTrue($c->ran);
        $this->assertSame(200, $json['httpResponse']['status_code']);
        $this->assertSame(['count' => 3, 'kind' => 'a'], $json['data']);
    }

    public function testAnUndeclaredParameterIsRefusedNamingWhatTheRouteTakes(): void
    {
        [$c, $json] = $this->ask(['count' => '3', 'colour' => 'red']);

        $this->assertFalse($c->ran, 'the action ran');
        $this->assertSame(400, $json['httpResponse']['status_code']);
        $this->assertSame(400, http_response_code());
        $this->assertNull($json['data']);
        $this->assertSame('Bad request.', $json['error'][0]['headline']);
        $this->assertSame(['colour' => 'colour is not a parameter of this route. It takes: count, kind.'], self::problems($json));
    }

    public function testAValueTheTypeDoesNotTakeIsRefused(): void
    {
        [$c, $json] = $this->ask(['count' => '9', 'kind' => 'c']);

        $this->assertFalse($c->ran);
        $this->assertSame(400, $json['httpResponse']['status_code']);
        $this->assertSame([
            'count' => 'count=9: Must be a whole number from 1 to 5.',
            'kind'  => 'kind=c: "c" is not an allowed value. Allowed: a | b',
        ], self::problems($json));
    }

    public function testARequiredParameterIsRefusedWhenMissing(): void
    {
        [$c, $json] = $this->ask([]);

        $this->assertFalse($c->ran);
        $this->assertSame(['count' => 'count=<n> is required.'], self::problems($json));
    }

    /** The route, its nonce and what the route passes through are taken on every request. */
    public function testWhatEveryRequestCarriesIsAccepted(): void
    {
        [$c] = $this->ask(['count' => '1', 'do' => 'probe', 'module' => 'base', 'version' => 'v1',
            'rest_params' => 'base/v1/probe', 'rest_route' => ['class_name' => RestParamsProbe::class],
            'nonce' => 'x', 'format' => 'json']);

        $this->assertTrue($c->ran);
    }

    /** ReportController sets siteId to false when the request has none. */
    public function testAValueTheControllerSetItselfIsNotTheRequests(): void
    {
        [$c] = $this->ask(['count' => '1', 'siteId' => false, 'other' => null]);

        $this->assertTrue($c->ran);
    }

    public function testARouteThatTakesNoneSaysSo(): void
    {
        [, $json] = $this->ask(['period' => 'today'], RestParamsNoneProbe::class);

        $this->assertSame(400, $json['httpResponse']['status_code']);
        $this->assertSame(['period' => 'period is not a parameter of this route, which takes none.'], self::problems($json));
    }

    /** A screen is not refused a parameter it does not declare. */
    public function testOnlyTheRestApiRefusesUndeclaredParameters(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::UI);

        $c = new RestParamsProbe(['count' => '2', 'colour' => 'red']);
        $c->doAction();

        $this->assertTrue($c->ran);
    }

    /**
     * A controller code runs in process during a REST request, such as the
     * mail an event handler sends, is not the route, and is not refused a
     * parameter it does not declare.
     */
    public function testAControllerRunInProcessIsNotTheRoute(): void
    {
        $c = new RestParamsProbe(['count' => '2', 'event' => 'an event']);
        $c->doAction();

        $this->assertTrue($c->ran);

        $data = (array) (new RestParamsProbe(['count' => '9']))->doAction();
        $this->assertNotSame('base.restApi', $data['view'] ?? null, 'nor answered as one');
    }

    /** A registered route's controller is the route without rest_route, as tests build it. */
    public function testARegisteredRoutesControllerIsTheRoute(): void
    {
        $c = new \OWA\Module\Base\Controller\NotificationMarkReadRest(['notificationId' => 'abc']);

        $this->assertTrue((new ReflectionMethod($c, 'servesRestRoute'))->invoke($c));
        $probe = new RestParamsProbe([]);
        $this->assertFalse((new ReflectionMethod($probe, 'servesRestRoute'))->invoke($probe));
    }

    /**
     * A REST link carries the link state only when asked: a settings screen
     * keeps the Property and the period in its own links, and the retention
     * preview declares neither.
     */
    public function testARestLinkCarriesNoKeptState(): void
    {
        $t = new \OWA\Core\Template();
        $t->caller_params['link_state'] = ['propertyId' => '42', 'period' => 'last_month'];
        $t->caller_params['keep_state'] = Controller::reportState();

        $route = ['do' => 'retentionPreview', 'module' => 'base', 'version' => 'v1'];

        $this->assertStringContainsString('propertyId=42', $t->makeLink(['do' => 'base.optionsRetention']), 'a screen link keeps it');
        $this->assertStringNotContainsString('propertyId', $t->makeApiLink($route));
        $this->assertStringNotContainsString('period', $t->makeApiLink($route));
        $this->assertStringContainsString('propertyId=42', $t->makeApiLink($route, true));
        $this->assertStringContainsString('period=last_month', $t->makeApiLink($route, ['period']));
    }

    // ------------------------------------------------------------------
    // The routes' declarations
    // ------------------------------------------------------------------

    /** F55: a period, which the roster does not read, is a JSON 400; no period check is made. */
    public function testTheSitesRouteRefusesAPeriodAsJson(): void
    {
        $this->assertSame(['period'], array_keys(\OWA\Module\Base\Controller\SitesRest::restParamProblems(['period' => 'x'])));

        $c = new class([]) extends \OWA\Module\Base\Controller\SitesRest {
            public function answer(): array
            {
                $this->validate();
                $this->errorAction();

                return $this->data;
            }
        };

        $data = $c->answer();

        $this->assertNull($c->v, 'no period or date validation');
        $this->assertSame('base.restApi', $data['view']);
    }

    /** F53: a Profile observes web or app. */
    public function testAProfileIsAWebOrAppProfile(): void
    {
        $problems = \OWA\Module\Base\Controller\AddSiteRest::restParamProblems(['domain' => 'example.test', 'streamType' => 'foo']);

        $this->assertSame(['streamType'], array_keys($problems));
        $this->assertStringContainsString('Allowed: web | app', $problems['streamType']);
        $this->assertSame([], \OWA\Module\Base\Controller\AddSiteRest::restParamProblems(['appId' => 'com.example', 'streamType' => 'app', 'name' => 'App']));
    }

    public function testTheUserRoutesTakeTheirParameters(): void
    {
        $this->assertSame(['email_address', 'role'], array_keys(\OWA\Module\Base\Controller\AddUserRest::restParamProblems(
            ['user_id' => 'owatest-new', 'email_address' => 'not an address', 'role' => 'everyone'])));
        $this->assertSame(['user_id'], array_keys(\OWA\Module\Base\Controller\DeleteUserRest::restParamProblems([])));
        $this->assertSame(['protocol'], array_keys(\OWA\Module\Base\Controller\UsersRest::restParamProblems(['protocol' => ''])));
    }

    public function testANotificationIdIsAWholeNumber(): void
    {
        foreach ([\OWA\Module\Base\Controller\NotificationMarkReadRest::class, \OWA\Module\Base\Controller\NotificationDismissRest::class] as $class) {
            $this->assertSame(['notificationId' => 'notificationId=abc: A notification id is a whole number.'],
                $class::restParamProblems(['notificationId' => 'abc']), $class);
            $this->assertSame([], $class::restParamProblems(['notificationId' => '-4611686018427387904']), $class);
        }

        $this->assertSame(['notificationId'], array_keys(\OWA\Module\Base\Controller\NotificationsRest::restParamProblems(['notificationId' => '1'])));
    }

    public function testTheRealtimeVisitorIsAnId(): void
    {
        $this->assertSame(['visitorId'], array_keys(\OWA\Module\Base\Controller\RealtimeRest::restParamProblems(['visitorId' => '1 OR 1=1'])));
    }

    /** An empty window is a value of its own: keep everything, or the install's. */
    public function testARetentionWindowIsMonthsOrEmpty(): void
    {
        $class = \OWA\Module\Base\Controller\RetentionPreviewRest::class;

        $this->assertSame([], $class::restParamProblems(['raw' => '', 'cube_default' => '24']));
        $this->assertSame([], $class::restParamProblems(['cube_inherit' => '1']));
        $this->assertSame(['raw', 'cube_default'], array_keys($class::restParamProblems(['raw' => 'abc', 'cube_default' => '0'])));
        $this->assertSame(['cube_inherit'], array_keys($class::restParamProblems(['cube_inherit' => 'maybe'])));
    }

    public function testAReportTakesItsParametersAndFormat(): void
    {
        $class = \OWA\Module\Base\Controller\ReportsRest::class;

        $this->assertSame([], $class::restParamProblems(['metrics' => 'pageViews', 'format' => 'json', 'period' => 'last_seven_days',
            'resultsPerPage' => '1000', 'page' => '2', 'sort' => 'pageViews-']));

        $this->assertSame(['page', 'resultsPerPage'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'resultsPerPage' => '5000', 'page' => '0'])));
        $this->assertSame(['sessionId'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'sessionId' => '1'])));
        $this->assertSame(['offset', 'limit'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'offset' => '10', 'limit' => '5'])),
            '1.x paging: page and resultsPerPage choose the rows');
        $this->assertSame(['period'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'period' => 'all_time'])));
        $this->assertSame(['compare'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'compare' => 'same_month_last_year'])));
        $this->assertSame(['endDate'], array_keys($class::restParamProblems(['metrics' => 'pageViews', 'startDate' => '20260810', 'endDate' => '20260801'])));
        $this->assertSame(['metrics'], array_keys($class::restParamProblems([])));
    }

    public function testAReportNameIsRefusedInPlainWords(): void
    {
        $this->assertSame(['report_name' => 'report_name is not supported. Ask for metrics and dimensions instead.'],
            \OWA\Module\Base\Controller\ReportsRest::restParamProblems(['report_name' => 'clickstream', 'metrics' => 'pageViews']));
    }

    /** The player's link carries the report's period, which a recording does not read. */
    public function testARecordingTakesTheLinksPeriod(): void
    {
        $class = \OWA\Module\Domstream\Controller\DomstreamsRestController::class;

        $this->assertSame(['siteId', 'recording_id'], array_keys($class::restParamProblems(['recording_id' => 'abc'])));
        $this->assertArrayNotHasKey('period', $class::restParamProblems(['period' => 'last_seven_days', 'startDate' => '20260801']));
        $this->assertArrayHasKey('metrics', $class::restParamProblems(['metrics' => 'pageViews']));
    }
}
