<?php
namespace OWA\Module\Base\Controller\Traits;

/**
 * POST: adds an Observation Profile (Classes\AddsProfile), under an existing
 * Property or a new one.
 *
 * POST base/v2/profiles (Controller\AddProfileRestV2) and POST base/v1/sites
 * (Controller\AddSiteRest, which takes and answers with the v1 names).
 *
 * edit_sites on the Property the Profile is added to; create_properties when
 * a new one is made for it.
 */
trait ProfilesCreate {

    use ProfileRows;

    use \OWA\Core\PropertyScopedAccess, \OWA\Module\Base\Classes\AddsProfile {
        \OWA\Module\Base\Classes\AddsProfile::createsProperty insteadof \OWA\Core\PropertyScopedAccess;
        \OWA\Module\Base\Classes\AddsProfile::requestPropertyId insteadof \OWA\Core\PropertyScopedAccess;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_sites' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'domain' => [
                'type'        => 'string',
                'value'       => '<url>',
                'description' => 'Required for a web Profile. Its domain: an http:// or https:// prefix and trailing slashes are dropped, and a port or a path is kept.',
            ],
            'propertyId' => [
                'type'        => 'property',
                'description' => 'The Property to add the Profile to. Without it, the live Property with the same domain, else a new one.',
            ],
            'propertyName' => [
                'type'        => 'string',
                'value'       => '<text>',
                'description' => 'Required when a new Property is made: its name.',
            ],
            'streamType' => [
                'type'        => 'select',
                'options'     => [ \OWA\Module\Base\Entity\Site::STREAM_WEB, \OWA\Module\Base\Entity\Site::STREAM_APP ],
                'default'     => \OWA\Module\Base\Entity\Site::STREAM_WEB,
                'description' => 'What the Profile observes.',
            ],
            'appId' => [
                'type'        => 'string',
                'value'       => '<id>',
                'description' => 'Required for an app Profile: its bundle ID or package name.',
            ],
            'description' => [
                'type'        => 'string',
                'value'       => '<text>',
                'description' => 'Stored on the Profile.',
            ],
        ];
    }

    /**
     * An AddsProfile input's name => this route's parameter, where they differ.
     *
     * @param  string $name AddsProfile's
     * @return string
     */
    public static function profileParamName( $name ) {

        return [ 'name' => 'propertyName' ][ $name ] ?? (string) $name;
    }

    /**
     * AddsProfile's input: the parameter profileParamName() names, null when
     * this route does not declare it.
     *
     * @param  string $name
     * @return mixed
     */
    protected function profileInput( $name ) {

        $param = self::profileParamName( $name );

        return $this->declaresParam( $param ) ? $this->param( $param ) : null;
    }

    /**
     * 201 with the new Profile; 422 when none was made.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $site = $this->addProfile();

        if ( ! $site ) {

            return $this->answer( 422, $this->getMsg( 3203 ), $this->createdProfile( null ) );
        }

        return $this->answer( 201, null, $this->createdProfile( $site ) );
    }

    /**
     * The new Profile as a profileRow(); null for none.
     *
     * @param  \OWA\Module\Base\Entity\Site|null $site
     * @return mixed
     */
    protected function createdProfile( $site ) {

        return $site ? self::profileRow( $site, self::propertyNames() ) : null;
    }
}
