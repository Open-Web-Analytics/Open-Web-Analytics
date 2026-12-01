<?php
namespace OWA\Core\Controller;

/**
 * An internal endpoint that the admin's own pages call with fetch(), answered
 * in JSON. Named <module>.<name>Ajax.
 *
 * Reached through index.php like a screen, never through the REST API, and
 * only by a signed-in browser:
 *
 *  - POST only (405), with a JSON body (415 otherwise).
 *  - The session cookies are the only credential accepted. The other methods
 *    are not tried, so a login form's user_id and password cannot sign anyone
 *    in or set cookies here, and an application password is not read.
 *  - A nonce is required, checked like any admin form's.
 *  - It takes the parameters it declares (params()), `do` and `nonce`, and
 *    refuses any other (400).
 *  - Every outcome is JSON (JsonEnvelope), including the refusals that
 *    answer a screen with a redirect or an HTML page.
 *  - No CORS headers: same origin only.
 *
 * Controller\Rest\V2 answers the same way. Its credential is an application
 * password, and it takes no nonce.
 */
abstract class Ajax extends \OWA\Core\AdminController {

    use JsonEnvelope;

    /** What every request to an endpoint carries besides its own parameters. */
    const REQUEST_PARAMS = [ 'do', 'nonce' ];

    /**
     * @param array<string, mixed> $params request params: name => value, as sent
     */
    public function __construct( $params ) {

        parent::__construct( $params );

        $this->setNonceRequired();
    }

    /**
     * The session cookies, in every request mode.
     *
     * @return string[]
     */
    final public function acceptedAuthMethods() {

        return [ 'cookies' ];
    }

    /**
     * @return array<string, mixed>|null answer()'s data
     */
    final protected function transportRefusal() {

        return $this->jsonTransportRefusal( [ 'POST' ] );
    }

    /**
     * @return array<string, string>
     */
    final protected function paramProblems() {

        return static::strictParamProblems( (array) $this->params, self::REQUEST_PARAMS );
    }

    /**
     * @return string
     */
    final protected function signedOutMessage() {

        return \OWA\Core\CoreAPI::t( 'You are signed out. Sign in again and retry.' );
    }
}
