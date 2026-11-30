<?php

/**
 * Sets one cookie through CoreAPI::createCookie() under php-cgi, which prints
 * the response's headers (tests/CreateCookieOptionsTest.php). PROBE_SECURE=1
 * passes $secure true; PROBE_EXPIRES, an expiry; PROBE_PERSISTENCE, the
 * cookie_persistence setting, 1 or 0.
 */
require dirname( __DIR__ ) . '/bootstrap_owa.php';

if ( getenv( 'PROBE_PERSISTENCE' ) !== false ) {

    \OWA\Core\CoreAPI::setSetting( 'base', 'cookie_persistence', getenv( 'PROBE_PERSISTENCE' ) === '1' );
}

\OWA\Core\CoreAPI::createCookie( 'probe', 'v', (int) getenv( 'PROBE_EXPIRES' ), '/', '', getenv( 'PROBE_SECURE' ) === '1', false );

// The response is sent where an entry point sends it, at the end.
\OWA\Core\Response::current()->emit();
