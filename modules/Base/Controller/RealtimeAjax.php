<?php
namespace OWA\Module\Base\Controller;

/**
 * base.realtimeAjax: a Property's last thirty minutes, from raw
 * (Classes\Realtime), for the realtime screen (owa.realtime.js).
 *
 *   { propertyId }              every card
 *   { propertyId, visitorId }   one visitor's events
 *
 * A siteId names its Property instead. view_reports on the Property.
 */
class RealtimeAjax extends \OWA\Core\Controller\Ajax {

    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        $this->setRequiredCapability( 'view_reports' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'propertyId' => [
                'type'        => 'property',
                'description' => 'The Property. Required unless siteId is given.',
            ],
            'siteId' => [
                'type'        => 'profile',
                'description' => 'A Profile, naming its Property in place of propertyId.',
            ],
            'visitorId' => [
                'type'        => 'string',
                'value'       => '<id>',
                'pattern'     => '/^[0-9]{1,20}$/',
                'pattern_problem' => \OWA\Core\CoreAPI::t( 'A visitor id is a whole number.' ),
                'description' => 'One visitor\'s events in the window, instead of the summary.',
            ],
        ];
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $propertyId = (string) ( $this->param( 'propertyId' )
            ?: \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( (string) $this->param( 'siteId' ) ) );

        if ( $propertyId === '' ) {

            return $this->answer( 422, \OWA\Core\CoreAPI::t( 'Name the Property with propertyId, or a Profile with siteId.' ) );
        }

        $realtime = new \OWA\Module\Base\Classes\Realtime( $propertyId );
        $visitor  = (string) $this->param( 'visitorId' );

        return $this->answer( 200, null, (array) ( $visitor !== ''
            ? [ 'visitor' => $visitor, 'events' => $realtime->visitor( $visitor ) ]
            : $realtime->summary() ) );
    }
}
