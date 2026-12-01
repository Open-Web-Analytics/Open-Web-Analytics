<?php

// Automatic updates: until a new release being installed has booted (the
// install marker), a 503 maintenance page, before any OWA file loads (updater.php).
if ((require __DIR__ . '/updater.php')['serveMaintenance'](__DIR__)) {
    exit;
}

require_once(__DIR__ . '/owa.php');

/**
 * Main Admin Page Wrapper Script
 */

// Initialize owa admin

$config = [

    'request_type' => 'ui'
];

$owa = new owa( $config );

$response = \OWA\Core\Response::current();

if (!$owa->isOwaInstalled()) {
    // redirect to install
    \OWA\Core\Lib::redirectBrowser(\OWA\Core\CoreAPI::getSetting('base','public_url').'install.php');
}

if ( $owa->isEndpointEnabled( basename( __FILE__ ) ) ) {

    $params = [];
    
    $do = \OWA\Core\CoreAPI::getRequestParam('do');

    /*
     * The headers of a response no view renders (a redirect, a request
     * refused before its controller runs): an Ajax action's are JSON's. The
     * view that renders the page names its own (View::responseKind()).
     */
    $response->setKind( \OWA\Core\Response::kindForAction( $do ) );
    
    if ( ! $do ) {
    
        $params['do'] = $owa->getSetting('base', 'start_page');
    }
    // run controller or view and echo page content
    $page = $owa->handleRequest( $params );

    $response->emit();
    echo $page;
    
}

$response->emit();
