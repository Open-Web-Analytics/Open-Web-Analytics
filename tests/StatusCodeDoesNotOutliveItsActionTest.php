<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A status message must not outlive the action that produced it.
 *
 * status_code travels on the query string of a redirect, so it describes the
 * outcome of the action that redirected you -- not whatever you do next from
 * the same URL.
 *
 * Every controller copied it out of the request params unconditionally, and the
 * login form posts back to the URL it was served from. So a completed password
 * reset, which redirects to '...do=base.loginForm&status_code=3006', left that
 * code in the URL, and a FAILED login from that page rendered "your password
 * has been changed" beside "login failed". Two messages, contradicting each
 * other, describing two different actions, with nothing to say which was which
 * -- reported from a live install as "one success and one failure".
 *
 * A redirect always arrives as a GET, so scoping the carry-over to non-POST
 * keeps every legitimate use and drops exactly the stale case.
 */
final class StatusCodeDoesNotOutliveItsActionTest extends TestCase
{
    private function requestType( string $method ): void
    {
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;

        $property = new \ReflectionProperty( $request, 'request_type' );
        $property->setValue( $request, $method );
    }

    private function statusCodeSeenByTheView( string $method )
    {
        $this->requestType( $method );

        $controller = new \OWA\Module\Base\Controller\LoginForm(
            [ 'status_code' => 3006 ] );

        $controller->doAction();

        $data = new \ReflectionProperty( \OWA\Core\Controller::class, 'data' );

        return ( (array) $data->getValue( $controller ) )['status_code'] ?? null;
    }

    /** @var mixed the request type an earlier test left */
    private $priorType;

    /** The login form is a screen: a REST request type left by another test would refuse its status_code. */
    protected function setUp(): void
    {
        $this->priorType = \OWA\Core\CoreAPI::getSetting( 'base', 'request_type' );
        \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', \OWA\Core\RequestType::UI );
    }

    protected function tearDown(): void
    {
        $this->requestType( 'GET' );
        \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', $this->priorType );
    }

    /** The redirect that carries a status_code is a GET, and must still work. */
    public function testARedirectStillShowsItsStatusMessage(): void
    {
        $this->assertSame( 3006, $this->statusCodeSeenByTheView( 'GET' ) );
    }

    /** A form post is a new action and reports its own outcome, not the last one's. */
    public function testAFormPostDoesNotInheritThePreviousActionsStatus(): void
    {
        $this->assertNull(
            $this->statusCodeSeenByTheView( 'POST' ),
            'A failed login inherited "your password has been changed" from the URL the '
            . 'password reset redirected to.' );
    }
}
