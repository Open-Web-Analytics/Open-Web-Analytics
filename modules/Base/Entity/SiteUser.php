<?php

namespace OWA\Module\Base\Entity;

/**
 * User to Site Relation Entity
 *
 * One row per grant: a user's access to a Profile, by their numeric ids.
 * The UNIQUE index (GRANT_INDEX) holds a pair to one row; Update107 adds it
 * to an existing table.
 */
class SiteUser extends \OWA\Core\Entity {

    /** The UNIQUE index on (site_id, user_id). */
    const GRANT_INDEX = 'site_user_unique';

    public function __construct() {
        $this->setTableName('site_user');
        $this->setProperty( new \OWA\Module\Base\Classes\DbColumn( 'site_id' , OWA_DTD_BIGINT ) );
        $this->setProperty( new \OWA\Module\Base\Classes\DbColumn( 'user_id' , OWA_DTD_INT ) );
        $this->addUniqueIndex( self::GRANT_INDEX, [ 'site_id', 'user_id' ] );
    }
}
