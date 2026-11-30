<?php
namespace OWA\Core;

/**
 * Where a request to the REST API comes from: its Origin header, read by the
 * CORS headers (View\RestApi::addCorsHeaders()).
 */
class RequestOrigin {

    /**
     * The request's Origin header; '' when it sent none.
     *
     * @return string
     */
    public static function header() {

        $origin = \OWA\Core\CoreAPI::getServerParam( 'HTTP_ORIGIN' );

        return is_string( $origin ) ? $origin : '';
    }
}
