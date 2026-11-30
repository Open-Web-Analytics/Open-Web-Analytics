<?php
namespace OWA\Core\Controller;

/**
 * The JSON transport of Controller\Ajax and Controller\Rest\V2.
 *
 * The answer is { "data": <payload or null>, "error": <message or null> }
 * (View\Ajax). A write's body is JSON (RequestContainer reads it). Every
 * outcome has its status:
 *
 *   400  a parameter is refused, or the body is not a JSON object
 *   401  not signed in with the credential the controller takes
 *   403  not capable, or the nonce did not verify
 *   404  what the request names does not exist (the action's answer())
 *   405  a method the controller does not take
 *   413  a body longer than RequestContainer::JSON_BODY_MAX_BYTES
 *   415  a write whose Content-Type is not application/json
 *   422  validate() refused the input
 *   503  updates are pending
 *
 * A concrete controller ends its action() with answer().
 */
trait JsonEnvelope {

    /**
     * The 401 message for a request with no credential this controller takes.
     *
     * @return string already translated
     */
    abstract protected function signedOutMessage();

    /**
     * Sets the response and returns the controller's data, so action() can end
     * with `return $this->answer( ... )`.
     *
     * @param  int                       $status HTTP status
     * @param  string|array<mixed>|null  $error  a message for the person, already
     *                                           translated, or a getMsg() message
     * @param  mixed                     $data   the payload, any JSON-encodable value
     * @return array<string, mixed> the controller's data: name => value
     */
    final protected function answer( $status, $error = null, $data = null ) {

        if ( is_array( $error ) ) {

            $error = (string) ( $error['message'] ?? '' );
        }

        http_response_code( (int) $status );

        $this->set( 'ajax_error', $error );
        $this->set( 'ajax_data', $data );
        $this->setView( 'base.ajax' );

        return $this->data;
    }

    /**
     * The refusal of a request whose method is not one of $allowed, whose
     * write is not JSON, or whose JSON body was not read; null for none.
     *
     * @param  list<string> $allowed HEAD is taken where GET is
     * @param  list<string> $allow   what a 405 lists in Allow; $allowed when empty
     * @return array<string, mixed>|null answer()'s data
     */
    final protected function jsonTransportRefusal( array $allowed, array $allow = [] ) {

        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $method  = $request->getRequestType();

        if ( ! in_array( $method === 'HEAD' ? 'GET' : $method, $allowed, true ) ) {

            if ( ! headers_sent() ) {

                header( 'Allow: ' . implode( ', ', $allow ?: $allowed ) );
            }

            return $this->answer( 405, sprintf( \OWA\Core\CoreAPI::t( 'This request must be a %s.' ), implode( ', ', $allowed ) ) );
        }

        if ( in_array( $method, \OWA\Core\RequestContainer::BODY_METHODS, true ) && $request->getMediaType() !== 'application/json' ) {

            return $this->answer( 415, \OWA\Core\CoreAPI::t( 'Send the request body as JSON, with the Content-Type application/json.' ) );
        }

        switch ( $request->jsonBodyProblem() ) {

            case \OWA\Core\RequestContainer::BODY_TOO_LARGE:

                return $this->answer( 413, sprintf( \OWA\Core\CoreAPI::t( 'The request body is longer than %d bytes.' ),
                    \OWA\Core\RequestContainer::JSON_BODY_MAX_BYTES ) );

            case \OWA\Core\RequestContainer::BODY_MALFORMED:

                return $this->answer( 400, \OWA\Core\CoreAPI::t( 'The request body is not valid JSON.' ) );

            case \OWA\Core\RequestContainer::BODY_NOT_OBJECT:

                return $this->answer( 400, \OWA\Core\CoreAPI::t( 'The request body is not a JSON object.' ) );
        }

        return null;
    }

    /**
     * A 400 naming every refused parameter.
     *
     * @param  array<string, string> $problems name => message
     * @return array<string, mixed> answer()'s data
     */
    final protected function paramsRefused( array $problems ) {

        return $this->answer( 400, implode( ' ', $problems ) );
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    final public function notAuthenticatedAction() {

        $auth = \OWA\Core\Auth::get_instance();

        if ( $auth->refusedLegacyApiKey() ) {

            return $this->answer( 401, \OWA\Core\Controller::legacyApiKeyMessage() );
        }

        if ( $auth->carriesAppPassword() ) {

            return $this->answer( 401, \OWA\Core\Controller::refusedAppPasswordMessage() );
        }

        return $this->answer( 401, $this->signedOutMessage() );
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    final public function nonceFailedAction() {

        if ( ! \OWA\Core\CoreAPI::getCurrentUser()->isAuthenticated() ) {

            return $this->notAuthenticatedAction();
        }

        return $this->answer( 403, $this->getMsg( 2005 )['message'] );
    }

    /**
     * @param  string $additionalMessage already translated; follows the message
     * @return array<string, mixed> answer()'s data
     */
    final public function authenticatedButNotCapableAction( $additionalMessage = '' ) {

        $message = $this->getMsg( 2003 )['message'];

        if ( ! empty( $additionalMessage ) ) {

            $message .= ' ' . $additionalMessage;
        }

        return $this->answer( 403, $message );
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    final public function updateAction() {

        return $this->answer( 503, \OWA\Core\CoreAPI::t( 'Cannot perform action. OWA Updates required.' ) );
    }

    /**
     * The first validation message.
     *
     * @return array<string, mixed> answer()'s data
     */
    final public function errorAction() {

        // Controller::get() reads request params, not data.
        $messages = array_values( array_filter( (array) ( $this->data['validation_errors'] ?? [] ), 'is_string' ) );

        return $this->answer( 422, $messages[0] ?? \OWA\Core\CoreAPI::t( 'The request was not valid.' ) );
    }
}
