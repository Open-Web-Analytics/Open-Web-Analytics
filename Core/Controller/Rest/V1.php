<?php
namespace OWA\Core\Controller\Rest;

/**
 * A route of REST v1, kept as released: only GET and POST base/v1/sites,
 * which PHP SDK 1.2.0 and the WordPress plugin call.
 *
 *  - Parameters as v1 names them, with or without the owa_ prefix (the SDK
 *    sends it), from the query string and a form-encoded body. A JSON body
 *    is refused (415).
 *  - The v1 envelope (View\RestApi): { requestId, httpResponse, error, data },
 *    `error` a list of messages.
 *
 * A v1 route is a 2.0 route's trait (params() and action(), in 2.0 names)
 * with the v1 names for its parameters (v1Names(), v1Params()) and for its
 * answer.
 */
abstract class V1 extends \OWA\Core\Controller\Rest {

    final public const AUTH_METHODS = [ 'app_password' ];

    /**
     * A v1 parameter's name => the trait's name for it, where they differ.
     *
     * @return array<string, string>
     */
    protected static function v1Names() {

        return [];
    }

    /**
     * The trait's declarations under their v1 names (v1Names()), and the v1
     * parameters 2.0 does not have.
     *
     * @param  array<string, array<string, mixed>> $declared the trait's params()
     * @param  array<string, array<string, mixed>> $v1Only   name => declaration
     * @return array<string, array<string, mixed>>
     */
    final protected static function v1Params( array $declared, array $v1Only = [] ) {

        $out = [];

        foreach ( $declared as $name => $d ) {

            $v1 = array_search( $name, static::v1Names(), true );

            $out[ $v1 === false ? $name : (string) $v1 ] = $d;
        }

        return $out + $v1Only;
    }

    /**
     * A parameter by the trait's name: the request's value under its v1 name.
     *
     * @param  string $name
     * @return mixed
     */
    final protected function param( $name ) {

        return parent::param( self::v1Name( $name ) );
    }

    /**
     * @param  string $name
     * @return bool
     */
    final protected function declaresParam( $name ) {

        return parent::declaresParam( self::v1Name( $name ) );
    }

    /**
     * @param  string $name the trait's
     * @return string
     */
    private static function v1Name( $name ) {

        $v1 = array_search( $name, static::v1Names(), true );

        return $v1 === false ? (string) $name : (string) $v1;
    }

    /**
     * The v1 envelope: $error is added to `error`, and `data` is $data, null
     * for none.
     *
     * @param  int                      $status
     * @param  string|array<mixed>|null $error  a message, or a getMsg() message
     * @param  mixed                    $data
     * @return array<string, mixed> the controller's data
     */
    final protected function answer( $status, $error = null, $data = null ) {

        if ( $error !== null ) {

            $this->set( 'error_msg', $error );
        }

        $this->set( 'rest_v1_data', $data );
        $this->restResponse( (int) $status, 'rest_v1_data' );

        return $this->data;
    }

    /**
     * @param  list<string> $allowed
     * @param  list<string> $allow
     * @return array<string, mixed>|null
     */
    final protected function refusalFor( array $allowed, array $allow ) {

        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $method  = $request->getRequestType();

        if ( ! in_array( $method === 'HEAD' ? 'GET' : $method, $allowed, true ) ) {

            \OWA\Core\Response::current()->allow( $allow );

            return $this->answer( 405, [
                'headline' => \OWA\Core\CoreAPI::t( 'Method not allowed.' ),
                'msg'      => sprintf( \OWA\Core\CoreAPI::t( 'This request must be a %s.' ), implode( ', ', $allowed ) ),
            ] );
        }

        if ( in_array( $method, \OWA\Core\RequestContainer::BODY_METHODS, true ) && $request->getMediaType() === 'application/json' ) {

            return $this->answer( 415, [
                'headline' => \OWA\Core\CoreAPI::t( 'Unsupported media type.' ),
                'msg'      => \OWA\Core\CoreAPI::t( 'A v1 route reads a form-encoded body.' ),
            ] );
        }

        return null;
    }

    /**
     * A 400 naming every refused parameter, as v1 has always answered one.
     *
     * @param  array<string, string> $problems name => message
     * @return array<string, mixed>
     */
    final protected function paramsRefused( array $problems ) {

        $this->set( 'validation_errors', $problems );

        return $this->answer( 400, [
            'headline' => \OWA\Core\CoreAPI::t( 'Bad request.' ),
            'msg'      => \OWA\Core\CoreAPI::t( 'A parameter is not one this route takes.' ),
        ] );
    }

    /**
     * A 422 with the validation messages, and false for data: what v1's
     * POST sites has answered.
     *
     * @return array<string, mixed>
     */
    final public function errorAction() {

        return $this->answer( 422, null, false );
    }

    /**
     * @return mixed
     */
    final public function notAuthenticatedAction() {

        return parent::notAuthenticatedAction();
    }

    /**
     * @return mixed
     */
    final public function nonceFailedAction() {

        return parent::nonceFailedAction();
    }

    /**
     * @param  string $additionalMessage
     * @return mixed
     */
    final public function authenticatedButNotCapableAction( $additionalMessage = '' ) {

        return parent::authenticatedButNotCapableAction( $additionalMessage );
    }

    /**
     * @return mixed
     */
    final public function updateAction() {

        return parent::updateAction();
    }
}
