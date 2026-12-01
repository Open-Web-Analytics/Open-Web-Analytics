<?php
namespace OWA\Core\Controller;

/**
 * A REST API route: what Controller\Rest\V1, Controller\Rest\V2 and
 * Controller\Rest\Overlay share.
 *
 *  - One credential (AUTH_METHODS): an application password in the
 *    Authorization header, or on an overlay's route its token. The session
 *    cookies are not read, and there is no nonce.
 *  - The request's method is one the route registers this controller under
 *    (405 otherwise, once the caller is signed in).
 *  - It takes the parameters it declares (params()), what it passes through
 *    (passThroughParams()) and ROUTE_PARAMS, and refuses any other (400).
 *  - Pending updates refuse it (503).
 *
 * A route's params() and action() do not read the method, the cookies or
 * the raw input; they read param() and end with answer(). The version's base
 * class decides the rest: the body it reads and the envelope it answers in.
 * A route on both versions is one trait used by a class of each.
 */
abstract class Rest extends \OWA\Core\Controller {

    public $is_admin = true;

    /**
     * What every request to a route carries besides its own parameters: the
     * route (module, version, do, or rest_params, which CoreAPI resolves to
     * rest_route).
     */
    const ROUTE_PARAMS = [ 'module', 'version', 'do', 'rest_params', 'rest_route' ];

    /** The credential, in every request mode: an application password. Rest\Overlay takes its token. */
    const AUTH_METHODS = [ 'app_password' ];

    /**
     * @return string[]
     */
    final public function acceptedAuthMethods() {

        return static::AUTH_METHODS;
    }

    /**
     * @return array<string, string>
     */
    final protected function paramProblems() {

        return static::strictParamProblems( (array) $this->params,
            array_merge( self::ROUTE_PARAMS, array_keys( static::passThroughParams() ) ) );
    }

    /**
     * @return mixed the version's answer, or null to go on
     */
    final protected function transportRefusal() {

        return $this->refusalFor( $this->allowedMethods(), $this->routeMethods() );
    }

    /**
     * The refusal of a request whose method is not one of $allowed, or whose
     * body this version does not read; null for none.
     *
     * @param  list<string> $allowed this controller's methods; HEAD is taken where GET is
     * @param  list<string> $allow   the route's, which a 405 lists in Allow
     * @return mixed
     */
    abstract protected function refusalFor( array $allowed, array $allow );

    /**
     * The value under which answer() sets the payload, and returns the
     * controller's data.
     *
     * @param  int                      $status
     * @param  string|array<mixed>|null $error
     * @param  mixed                    $data
     * @return array<string, mixed>
     */
    abstract protected function answer( $status, $error = null, $data = null );

    /**
     * The methods the request's route registers this controller under. A
     * controller run without a route (in process, or a test) takes those it
     * is registered under anywhere.
     *
     * @return list<string>
     */
    final protected function allowedMethods() {

        $methods = [];

        foreach ( $this->registrations() as $methodsOfRoute ) {

            foreach ( $methodsOfRoute as $method => $route ) {

                if ( is_a( $this, (string) ( $route['class_name'] ?? '' ) ) ) {

                    $methods[] = (string) $method;
                }
            }
        }

        return array_values( array_unique( $methods ) );
    }

    /**
     * Every method the request's route registers: what a 405 lists in Allow.
     *
     * @return list<string>
     */
    final protected function routeMethods() {

        $methods = [];

        foreach ( $this->registrations() as $methodsOfRoute ) {

            $methods = array_merge( $methods, array_keys( $methodsOfRoute ) );
        }

        return array_values( array_unique( array_map( 'strval', $methods ) ) );
    }

    /**
     * The routes to look in: the request's (module, version, do), or every
     * registered route when the request names none.
     *
     * @return list<array<string, array<string, mixed>>> each a route's method => registration
     */
    private function registrations() {

        $all    = (array) \OWA\Core\CoreAPI::serviceSingleton()->getAllRestApiRoutes();
        $module = (string) $this->getParam( 'module' );
        $route  = (string) $this->getParam( 'do' );
        $named  = $all[ $module ][ (string) $this->getParam( 'version' ) ][ $route ] ?? null;

        if ( is_array( $named ) ) {

            return [ $named ];
        }

        $out = [];

        foreach ( $all as $versions ) {

            foreach ( (array) $versions as $routes ) {

                foreach ( (array) $routes as $methodsOfRoute ) {

                    $out[] = (array) $methodsOfRoute;
                }
            }
        }

        return $out;
    }
}
