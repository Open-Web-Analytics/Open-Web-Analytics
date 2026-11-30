<?php
namespace OWA\Core\Controller\Rest;

/**
 * A route of REST v2.
 *
 *  - GET and HEAD read the query string. A write (POST, PUT, PATCH,
 *    DELETE) sends its parameters as a JSON object, with the Content-Type
 *    application/json (415 otherwise); they win over the query string's.
 *  - Parameters by their 2.0 names, which carry no prefix.
 *  - The answer is Controller\Ajax's: { "data": ..., "error": ... }, and
 *    the same status for each refusal (JsonEnvelope).
 */
abstract class V2 extends \OWA\Core\Controller\Rest {

    use \OWA\Core\Controller\JsonEnvelope;

    final public const AUTH_METHODS = [ 'app_password' ];

    /**
     * @param  list<string> $allowed
     * @param  list<string> $allow
     * @return array<string, mixed>|null
     */
    final protected function refusalFor( array $allowed, array $allow ) {

        return $this->jsonTransportRefusal( $allowed, $allow );
    }

    /**
     * @return string
     */
    final protected function signedOutMessage() {

        return \OWA\Core\Controller::notAuthenticatedMessage();
    }
}
