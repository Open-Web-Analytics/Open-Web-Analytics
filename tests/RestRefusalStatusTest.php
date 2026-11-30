<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * What a REST request answers when it is refused or reads: the base.restApi
 * view and a status a client can act on.
 *
 * No database: the controllers are built and their refusal or success
 * handlers called directly.
 */
final class RestRefusalStatusTest extends TestCase
{
    private $priorType;

    protected function setUp(): void
    {
        \OWA\Core\Response::begin();
        $this->priorType = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', \OWA\Core\RequestType::REST);
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', $this->priorType);
        \OWA\Core\Response::begin();
    }

    private function controller(): \OWA\Core\Controller
    {
        return new class([]) extends \OWA\Core\Controller {
            public function data(): array
            {
                return $this->data;
            }
        };
    }

    /** The envelope as the view renders it. */
    private function rendered(array $data): array
    {
        ob_start();
        $returned = \OWA\Core\CoreAPI::displayView($data);
        $captured = ob_get_clean();
        $json = json_decode(($returned !== null && $returned !== '') ? (string) $returned : (string) $captured, true);

        $this->assertIsArray($json, 'the answer is not JSON');

        return $json;
    }

    public function testASignedInCallerWithoutTheCapabilityGetsA403(): void
    {
        $c = $this->controller();
        $c->authenticatedButNotCapableAction('Profile: owatest-probe');
        $data = $c->data();

        $this->assertSame('base.restApi', $data['view']);
        $this->assertSame(403, \OWA\Core\Response::current()->status());

        $json = $this->rendered($data);

        $this->assertSame(403, $json['httpResponse']['status_code']);
        $this->assertSame('Profile: owatest-probe', $json['error'][0]['detail']);
    }

    /**
     * A request with an Authorization header whose application password is
     * refused gets its own 401 message, whether the route exists or not; one
     * without gets the general one. cmd=server-check tells the two apart.
     */
    public function testARefusedApplicationPasswordHasItsOwnMessage(): void
    {
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $server  = $request->server;
        $rest    = new ReflectionMethod(\OWA\Core\CoreAPI::class, 'restError');

        $answers = function () use ($rest): array {
            $c = $this->controller();
            $c->notAuthenticatedAction();
            $known = $c->data()['error_msg']['msg'];

            ob_start();
            $returned = $rest->invoke(null, 401);
            $captured = ob_get_clean();
            $json = json_decode(($returned !== null && $returned !== '') ? (string) $returned : (string) $captured, true);

            return [$known, $json['error'][0]['msg'] ?? null];
        };

        try {
            $request->server = ['HTTP_AUTHORIZATION' => 'Bearer x'];
            $this->assertSame(array_fill(0, 2, \OWA\Core\Controller::refusedAppPasswordMessage()), $answers());

            $request->server = ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer x'];
            $this->assertSame(array_fill(0, 2, \OWA\Core\Controller::refusedAppPasswordMessage()), $answers());

            $request->server = [];
            $this->assertSame(array_fill(0, 2, \OWA\Core\Controller::notAuthenticatedMessage()), $answers());

            // A site behind HTTP Basic auth sends its own password: not an application password.
            $request->server = ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('someone:site-password')];
            $this->assertSame(array_fill(0, 2, \OWA\Core\Controller::notAuthenticatedMessage()), $answers());
        } finally {
            $request->server = $server;
        }

        $this->assertNotSame(\OWA\Core\Controller::notAuthenticatedMessage(), \OWA\Core\Controller::refusedAppPasswordMessage());
    }

    public function testAPendingUpdateAnswers503(): void
    {
        $c = $this->controller();
        $data = $c->updateAction();

        $this->assertSame('base.restApi', $data['view']);
        $this->assertSame(503, \OWA\Core\Response::current()->status());
        $this->assertSame(503, $this->rendered($data)['httpResponse']['status_code']);
    }

    public function testASiteThatWasNotCreatedAnswers422(): void
    {
        $c = new class([]) extends \OWA\Module\Base\Controller\AddSiteRest {
            public $made = null;

            protected function addProfile()
            {
                return $this->made;
            }
        };

        $data = $c->action();

        $this->assertSame(422, \OWA\Core\Response::current()->status());
        $this->assertNotEmpty($this->rendered($data)['error']);
        $this->assertSame([], $this->rendered($data)['data']);

        $c->made = \OWA\Core\CoreAPI::entityFactory('base.site');
        $c->made->set('site_id', 'owatest-site');
        $data = $c->action();

        $this->assertSame(201, \OWA\Core\Response::current()->status());
        $this->assertSame('owatest-site', $this->rendered($data)['data']['site_id']);
    }

    public function testAReportReadAnswers200(): void
    {
        $c = new class([]) extends \OWA\Module\Base\Controller\ReportsRest {
            public function answer($response): void
            {
                $this->set('response', $response);
                $this->success();
            }
        };

        $c->answer(new \OWA\Module\Base\Classes\PaginatedResultSet());

        $this->assertSame(200, \OWA\Core\Response::current()->status());
    }

    public function testARecordingReadAnswers200(): void
    {
        $c = new \OWA\Module\Domstream\Controller\DomstreamsRestController([]);
        $c->success();

        $this->assertSame(200, \OWA\Core\Response::current()->status());
    }

    public function testAReportNameIsRefusedInPlainWords(): void
    {
        $this->assertSame(
            ['report_name' => 'report_name is not supported. Ask for metrics and dimensions instead.'],
            \OWA\Module\Base\Controller\ReportsRest::restParamProblems(['report_name' => 'clickstream', 'metrics' => 'pageViews']));
    }

    /** A parameter a route does not take answers 400 with the envelope, naming it. */
    public function testARefusedParameterAnswers400(): void
    {
        $c = new class(['metrics' => 'pageViews', 'page' => '0']) extends \OWA\Module\Base\Controller\ReportsRest {
            public function refuse(): array
            {
                return $this->paramsRefused(static::restParamProblems($this->params));
            }
        };

        $json = $this->rendered($c->refuse());

        $this->assertSame(400, \OWA\Core\Response::current()->status());
        $this->assertSame(400, $json['httpResponse']['status_code']);
        $this->assertSame(['page'], array_keys($json['error'][1]));
    }

    /** F54: no such user is a 404, a delete that failed a 500, a refused one a 422. */
    public function testAUserDeleteAnswersWhyItDidNot(): void
    {
        foreach ([
            \OWA\Module\Base\Classes\UserManager::NO_SUCH_USER        => 404,
            \OWA\Module\Base\Classes\UserManager::DELETE_FAILED       => 500,
            \OWA\Module\Base\Classes\UserManager::REFUSED_OWN_ACCOUNT => 422,
            0                                                           => 200,
        ] as $refusal => $status) {

            $c = new class(['userId' => 'owatest-gone']) extends \OWA\Module\Base\Controller\DeleteUserRestV2 {
                public $refusal = 0;

                protected function userManager()
                {
                    $refusal = $this->refusal;

                    return new class($refusal) extends \OWA\Module\Base\Classes\UserManager {
                        private $refusal;
                        public function __construct($refusal) { parent::__construct(); $this->refusal = $refusal; }
                        public function userExists($user_id) { return $this->refusal !== self::NO_SUCH_USER; }
                        public function deleteRefusal($user_id, $acting) { return $this->refusal === self::DELETE_FAILED ? 0 : $this->refusal; }
                        public function deleteUser($user_id, $new_owner = '') { return $this->refusal !== self::DELETE_FAILED; }
                    };
                }
            };

            $c->refusal = $refusal;
            $data = $c->action();

            $this->assertSame($status, \OWA\Core\Response::current()->status(), (string) $refusal);
            $this->assertSame('base.ajax', $data['view'] ?? null);
        }
    }

    /**
     * A request whose server variables were never read answers false for any of
     * them. The REST view asks for HTTP_ORIGIN, and a null array threw there in
     * a full suite run.
     */
    public function testARequestWithoutServerVariablesAnswersFalse(): void
    {
        $r = new \OWA\Core\RequestContainer();
        $r->server = null;

        $this->assertFalse($r->getServerParam('HTTP_ORIGIN'));
    }
}
