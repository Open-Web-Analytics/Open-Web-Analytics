<?php
namespace OWA\Module\Base\Update;

/**
 * One owa_site_user row per grant: a UNIQUE index on (site_id, user_id)
 * (Entity\SiteUser::GRANT_INDEX).
 *
 * up() first deletes the repeated rows a grant made twice left behind,
 * keeping one row of each pair, then adds the index. A repeat POST to
 * v1/siteUsers inserted another identical row each time.
 *
 * Idempotent: with no repeats and the index there, up() changes nothing.
 * down() drops the index, and finds nothing to drop when run again. The
 * deleted repeats are not put back: each was a copy of the row kept.
 *
 * NOT CLI-ONLY. One row per grant.
 */
class Update107 extends \OWA\Core\Update {

    public $schema_version = 107;

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = $this->tableFor( 'base.site_user' );

        $repeated = (array) $db->get_results( sprintf(
            'SELECT site_id, user_id, COUNT(*) AS n FROM %s GROUP BY site_id, user_id HAVING COUNT(*) > 1', $table ) );

        foreach ( $repeated as $row ) {

            $row = (array) $row;

            // The table has no other column, so the rows of a pair are alike: all but one go.
            if ( $db->query( sprintf( 'DELETE FROM %s WHERE site_id = ? AND user_id = ? LIMIT %d', $table, (int) $row['n'] - 1 ),
                    [ $row['site_id'], $row['user_id'] ] ) === false ) {

                $this->e->notice( sprintf( 'Removing the repeated grants of user %s on Profile %s from %s failed.',
                    $row['user_id'], $row['site_id'], $table ) );

                return false;
            }
        }

        if ( $repeated ) {

            $this->e->notice( sprintf( 'Removed the repeats of %d grants from %s.', count( $repeated ), $table ) );
        }

        if ( ! $this->indexNamed( $table, \OWA\Module\Base\Entity\SiteUser::GRANT_INDEX )
             && $db->query( sprintf( 'ALTER TABLE %s ADD UNIQUE INDEX %s (site_id, user_id)',
                    $table, \OWA\Module\Base\Entity\SiteUser::GRANT_INDEX ) ) === false ) {

            $this->e->notice( sprintf( 'Adding the grant index to %s failed.', $table ) );

            return false;
        }

        return true;
    }

    /** The index goes. */
    public function down() {

        $table = $this->tableFor( 'base.site_user' );

        if ( $this->indexNamed( $table, \OWA\Module\Base\Entity\SiteUser::GRANT_INDEX )
             && \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP INDEX %s ON %s',
                    \OWA\Module\Base\Entity\SiteUser::GRANT_INDEX, $table ) ) === false ) {

            $this->e->notice( sprintf( 'Dropping the grant index from %s failed.', $table ) );

            return false;
        }

        return true;
    }

    /**
     * @param  string $table
     * @param  string $name
     * @return bool
     */
    private function indexNamed( $table, $name ) {

        return (bool) \OWA\Core\CoreAPI::dbSingleton()->get_results(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
          . ' AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [ $table, $name ] );
    }
}
