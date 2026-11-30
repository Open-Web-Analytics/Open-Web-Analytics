<?php

/**
 * Base's REST API routes: version => route => HTTP method => route.
 *
 * `class` is the controller, PSR-4 autoloadable; `conf` is the route's
 * configuration: params_order names the path segments after the route, and
 * reads says a route that is not a GET only reads, so a read-only application
 * password is taken (Core\Auth::routeOnlyReads()).
 * A route named <route>/<child> is reached at <route>/<id>/<child>: its
 * params_order names the id first.
 *
 * A v2 route's controller extends Core\Controller\Rest\V2. Of v1, sites is
 * on Core\Controller\Rest\V1, and reports serves the heatmap overlay alone,
 * signed in by its overlay token (Controller\ReportsRest).
 * Base\Module::registerApiMethods() registers each one with
 * registerRestApiRoute().
 */
return [

    'v1' => [

        'sites' => [
            'GET'  => [ 'class' => 'OWA\\Module\\Base\\Controller\\SitesRest' ],
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\AddSiteRest' ],
        ],

        'reports' => [
            'GET' => [ 'class' => 'OWA\\Module\\Base\\Controller\\ReportsRest', 'conf' => [ 'params_order' => [ 'report_name' ] ] ],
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
            'POST' => [ 'class' => 'OWA\\Module\\Base\\Controller\\ReportQueryRestV2', 'conf' => [ 'reads' => true ] ],
        ],
    ],
];
