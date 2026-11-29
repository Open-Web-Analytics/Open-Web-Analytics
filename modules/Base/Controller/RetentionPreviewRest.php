<?php
namespace OWA\Module\Base\Controller;

/**
 * GET v1/retentionPreview -- what saving the Data Retention form would do.
 *
 * Read-only: it plans and describes, and stores nothing. The browser asks it
 * before a save and shows the confirmation it returns (owa.retention.js).
 *
 *   raw=N             the install page's event-data window; blank keeps everything
 *   cube_default=N    the install page's reporting window; blank is raw's
 *   property_id=ID    the Property page, with cube=N when overriding, or
 *   cube_inherit=1    when it takes the install's window
 *
 * Each as params() declares it: a value of another form is refused (400).
 */
class RetentionPreviewRest extends \OWA\Core\AdminController {

    // edit_settings, and access to the Property its property_id names.
    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        parent::__construct( $params );

        $this->setRequiredCapability( 'edit_settings' );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        $months = [ 'type' => 'integer', 'min' => 1, 'max' => 1200, 'value' => '<months>' ];

        return [
            'raw' => $months + [
                'blank'       => 'Keep everything',
                'description' => 'The install\'s proposed event-data window.',
            ],
            'cube_default' => $months + [
                'blank'       => 'Same as event data',
                'description' => 'The install\'s proposed reporting window.',
            ],
            'property_id' => [
                'type'        => 'property',
                'description' => 'The Property whose reporting window is proposed, with cube or cube_inherit.',
            ],
            'cube' => $months + [
                'blank'       => 'Same as event data',
                'description' => 'property_id\'s proposed reporting window.',
            ],
            'cube_inherit' => [
                'type'        => 'flag',
                'description' => 'property_id goes back to the install\'s reporting window.',
            ],
        ];
    }

    /**
     * The Property the request's property_id names.
     *
     * @return string|null
     */
    protected function requestObjectPropertyId() {

        $propertyId = (string) $this->param( 'property_id' );

        return $propertyId === '' ? null : $propertyId;
    }

    public function action() {

        // A parameter not given is null, which proposed() leaves out; a blank one is ''.
        $given = [];

        foreach ( array_keys( self::params() ) as $name ) {

            $given[ $name ] = $this->param( $name );
        }

        $this->set( 'response', [ 'preview' => (array) \OWA\Module\Base\Classes\Retention::preview( self::proposed( $given ) ) ] );
    }

    /**
     * The request's values as Retention::preview() takes them. A blank value is
     * the field left empty, which keeps everything (0). Anything else that is
     * not a whole number of months is left out, so a malformed request asks
     * about no change rather than "keep everything".
     *
     * @param array<string, mixed> $values the request's, as params() reads them
     * @return array<string, int|string> raw, cube_default and cube in months; property_id
     */
    public static function proposed( array $values ) {

        $out = [];

        foreach ( [ 'raw' => 'raw', 'cube_default' => 'cube_default', 'cube' => 'cube' ] as $param => $key ) {

            if ( ! array_key_exists( $param, $values ) || $values[ $param ] === null ) {

                continue;
            }

            $value = trim( (string) $values[ $param ] );

            if ( $value === '' ) {

                $out[ $key ] = 0;

            } elseif ( ctype_digit( $value ) ) {

                $out[ $key ] = (int) $value;
            }
        }

        if ( ! empty( $values['property_id'] ) && ctype_digit( (string) $values['property_id'] ) ) {

            $out['property_id'] = (string) $values['property_id'];

            // Taking the install's window again: preview it as that window.
            if ( ! empty( $values['cube_inherit'] ) ) {

                $out['cube'] = \OWA\Module\Base\Classes\Retention::months(
                    \OWA\Core\CoreAPI::getSetting( 'base', \OWA\Module\Base\Classes\Retention::CUBE ) );
            }
        }

        return $out;
    }

    public function success() {

        $this->restResponse( 200, 'response' );
    }
}
