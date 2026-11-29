<?php
namespace OWA\Module\Base\Controller;

/**
 * POST v1/sites: adds a Profile (Classes\AddsProfile), under an existing
 * Property or a new one.
 */
class AddSiteRest extends \OWA\Module\Base\Controller\SitesAdd {

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        $text = [ 'type' => 'string', 'value' => '<text>' ];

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
            'name' => $text + [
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
            'description' => $text + [
                'description' => 'Stored on the Profile.',
            ],
            'site_family' => $text + [
                'description' => 'Stored on the Profile.',
            ],
        ];
    }

    /** 201 with the new Profile; 422 when createSite() made none. */
    public function success() {

        if ( empty( $this->data['site']['site_id'] ) ) {

            $this->set( 'error_msg', $this->getMsg( 3203 ) );
            $this->restResponse( 422, 'site' );

            return;
        }

        $this->restResponse( 201, 'site' );
    }

    public function errorAction() {

        $this->restResponse( 422, 'site' );
    }
}
