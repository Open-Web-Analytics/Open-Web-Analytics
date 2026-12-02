<?php

/**
 * Base's REST API routes: version => route => HTTP method => route.
 *
 * `class` is the controller, PSR-4 autoloadable; `conf` is the route's
 * configuration: params_order names the path segments after the route.
 * A route named <route>/<child> is reached at <route>/<id>/<child>: its
 * params_order names the id first.
 *
 * A v2 route's controller extends Core\Controller\Rest\V2, a v1 route's
 * (sites alone) Core\Controller\Rest\V1. An `overlay` route is not part of
 * the API: the heatmap overlay fetches it with its token, and its controller
 * extends Core\Controller\Rest\Overlay.
 * Base\Module::registerApiMethods() registers each one with
 * registerRestApiRoute().
 */
return [

    'v1' => [

        'sites' => [
            'GET'  => [ 'class' => 'OWA\\Module\\Base\\Controller\\SitesRest' ],
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\AddSiteRest' ],
        ],
    ],

    'v2' => [

        'profiles' => [
            'GET'  => [ 'class' => 'OWA\\Module\\Base\\Controller\\ProfilesRestV2' ],
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\AddProfileRestV2' ],
        ],

        'profiles/users' => [
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\ProfileUserAddRestV2', 'conf' => [ 'params_order' => [ 'profileId' ] ] ],
        ],

        'users' => [
            'GET'    => [ 'class' => 'OWA\\Module\\Base\\Controller\\UsersRestV2' ],
            'POST'   => [ 'class' => 'OWA\\Module\\Base\\Controller\\AddUserRestV2' ],
            'DELETE' => [ 'class' => 'OWA\\Module\\Base\\Controller\\DeleteUserRestV2', 'conf' => [ 'params_order' => [ 'userId' ] ] ],
        ],

        'reports' => [
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\ReportQueryRestV2' ],
        ],
    ],

    'overlay' => [

        'clicks' => [
            'GET' => [ 'class' => 'OWA\\Module\\Base\\Controller\\OverlayClicks' ],
        ],
    ],
];
