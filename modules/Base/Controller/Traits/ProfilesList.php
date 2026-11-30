<?php
namespace OWA\Module\Base\Controller\Traits;

/**
 * GET: the Observation Profiles the user may see. Every live one for an
 * administrator, else those of the Properties the user has been given;
 * archived Profiles are not listed.
 *
 * GET base/v2/profiles (Controller\ProfilesRestV2) and GET base/v1/sites
 * (Controller\SitesRest, which answers with v1 rows).
 */
trait ProfilesList {

    use ProfileRows;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct( $params ) {

        // Any signed-in user: the answer holds only the Profiles they may see.
        $this->setRequiredCapability( 'view_site_list' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [];
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        return $this->answer( 200, null,
            $this->profileRows( (array) $this->getSitesAllowedForCurrentUser(), self::propertyNames() ) );
    }

    /**
     * The Profiles as a list of profileRow()s.
     *
     * @param  array<\OWA\Module\Base\Entity\Site> $sites         site_id => the Profile
     * @param  array<string, string>               $propertyNames Property id => name
     * @return mixed
     */
    protected function profileRows( array $sites, array $propertyNames ) {

        $rows = [];

        foreach ( $sites as $site ) {

            $rows[] = self::profileRow( $site, $propertyNames );
        }

        return $rows;
    }
}
