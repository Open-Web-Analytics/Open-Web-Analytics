<?php
namespace OWA\Core\Controller\Rest;

/**
 * A route an overlay fetches from the tracked site: the heatmap's clicks, the
 * recording player's recording. Registered under the version `overlay`
 * (VERSION), on the REST endpoint; not part of the REST API.
 *
 *  - The overlay's token (Core\OverlayToken), in the query string, is the
 *    only credential. It names the route's `do` and the value of one of its
 *    parameters.
 *  - GET and HEAD only (405 otherwise). Parameters by their 2.0 names, from
 *    the query string.
 *  - The answer is Rest\V2's: { "data": ..., "error": ... }, and the same
 *    status for each refusal (JsonEnvelope). Every answer carries the CORS
 *    headers (View\RestApi::addCorsHeaders()): the request comes from the
 *    tracked site's origin.
 */
abstract class Overlay extends \OWA\Core\Controller\Rest {

    use \OWA\Core\Controller\JsonEnvelope;

    /** The version segment an overlay's route is registered under. */
    const VERSION = 'overlay';

    final public const AUTH_METHODS = [ 'overlay_token' ];

    /**
     * @return mixed
     */
    final public function doAction() {

        \OWA\Core\View\RestApi::addCorsHeaders();

        return parent::doAction();
    }

    /**
     * @param  list<string> $allowed
     * @param  list<string> $allow
     * @return array<string, mixed>|null
     */
    final protected function refusalFor( array $allowed, array $allow ) {

        return $this->jsonTransportRefusal( [ 'GET' ], [ 'GET' ] );
    }

    /**
     * @return string
     */
    final protected function signedOutMessage() {

        return \OWA\Core\Controller::notAuthenticatedMessage();
    }
}
