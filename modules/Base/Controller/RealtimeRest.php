<?php
namespace OWA\Module\Base\Controller;

/**
 * A Property's last thirty minutes, from raw (Classes\Realtime).
 *
 *   GET v1/realtime?propertyId=<property>                  every card
 *   GET v1/realtime?propertyId=<property>&visitorId=<id>   one visitor's events
 *
 * A siteId names its Property instead, as on every report route. A request
 * naming neither is refused (422, ReportController::isCurrentUserCapable()).
 *
 * A ReportController for its access checks -- view_reports on the Property
 * named -- and nothing else it offers: it reads no cube, so a Property whose
 * reports are not ready yet still has a realtime view.
 */
class RealtimeRest extends \OWA\Core\ReportController {

    public function __construct( $params ) {

        parent::__construct( $params );

        $this->setRequiredCapability( 'view_reports' );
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

    public function validate() {

        $this->addValidation( 'propertyId', $this->param( 'propertyId' ) ?: $this->param( 'siteId' ),
            'required', [ 'stopOnError' => true ] );
    }

    public function action() {

        // pre() has set propertyId to siteId's Property when only siteId was given.
        $realtime = new \OWA\Module\Base\Classes\Realtime( (string) $this->param( 'propertyId' ) );
        $visitor  = (string) $this->param( 'visitorId' );

        $this->set( 'realtime', (array) ( $visitor !== ''
            ? [ 'visitor' => $visitor, 'events' => $realtime->visitor( $visitor ) ]
            : $realtime->summary() ) );
    }

    public function success() {

        $this->restResponse( 200, 'realtime' );
    }

    public function errorAction() {

        $this->restResponse( 422 );
    }
}
