<?php
namespace OWA\Module\Base\Update;

/**
 * owa_app_password.scope is dropped. An application password acts with its
 * user's role and Property access; there is no read-only password.
 *
 * up() keeps each password's scope by lookup id in the
 * app_password_scope_before_110 setting, then drops the column. down() adds
 * the column back where Update069 placed it, gives each kept password its
 * scope, gives a password made after up() `full`, which is what it was
 * allowed, and removes the record.
 *
 * Idempotent: with no scope column up() changes nothing, and down() adds
 * the column only when it is missing.
 *
 * RAW SQL, not the entity, which no longer declares the column.
 *
 * NOT CLI-ONLY. One small table.
 */
class Update110 extends \OWA\Core\Update {

    use SettingRows;

    public $schema_version = 110;

    /** What up() kept: { scopes: lookup_id => scope }. */
    const BEFORE = 'app_password_scope_before_110';

    /** Settings::INSTALL_SCOPE_ID, spelled out as Update043 does. */
    const INSTALL_SCOPE_ID = '1';

    const COLUMN = 'scope';

    /** Update069's definition of the column. */
    const DEFINITION = 'varchar(16) NOT NULL';

    /** The column Update069 placed it after. */
    const AFTER = 'secret_hash';

    /** The scope of a password made after up(): every request its user's role allows. */
    const FULL = 'full';

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = $this->tableFor( 'base.app_password' );

        if ( ! in_array( self::COLUMN, $this->columns(), true ) ) {

            return true;
        }

        $scopes = [];

        foreach ( (array) $db->get_results( sprintf( 'SELECT lookup_id, scope FROM %s ORDER BY lookup_id', $table ) ) as $row ) {

            $row = (array) $row;
            $scopes[ (string) $row['lookup_id'] ] = (string) $row['scope'];
        }

        // Kept before the column goes, so a run that stops part way can still be undone.
        if ( $scopes && ! $this->writeRecord( serialize( [ 'scopes' => $scopes ] ) ) ) {

            $this->e->notice( sprintf( 'Keeping the application passwords\' scopes in %s failed.', self::BEFORE ) );

            return false;
        }

        if ( $db->query( sprintf( 'ALTER TABLE %s DROP COLUMN %s', $table, self::COLUMN ) ) === false ) {

            $this->e->notice( sprintf( 'Removing %s from %s failed.', self::COLUMN, $table ) );

            return false;
        }

        return true;
    }

    public function down() {

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $table   = $this->tableFor( 'base.app_password' );
        $columns = $this->columns();

        if ( ! in_array( self::COLUMN, $columns, true )
             && $db->query( sprintf( 'ALTER TABLE %s ADD COLUMN %s %s%s', $table, self::COLUMN, self::DEFINITION,
                    in_array( self::AFTER, $columns, true ) ? ' AFTER ' . self::AFTER : '' ) ) === false ) {

            $this->e->notice( sprintf( 'Adding %s to %s failed.', self::COLUMN, $table ) );

            return false;
        }

        $record = $this->record();
        $scopes = isset( $record['scopes'] ) && is_array( $record['scopes'] ) ? $record['scopes'] : [];

        foreach ( $scopes as $lookup_id => $scope ) {

            if ( $db->query( sprintf( 'UPDATE %s SET %s = ? WHERE lookup_id = ?', $table, self::COLUMN ),
                    [ (string) $scope, (string) $lookup_id ] ) === false ) {

                $this->e->notice( sprintf( 'Restoring the scope of application password %s failed.', $lookup_id ) );

                return false;
            }
        }

        if ( $db->query( sprintf( "UPDATE %s SET %s = ? WHERE %s = ''", $table, self::COLUMN, self::COLUMN ),
                [ self::FULL ] ) === false ) {

            $this->e->notice( sprintf( 'Giving the newer application passwords the %s scope failed.', self::FULL ) );

            return false;
        }

        if ( $record && ! $this->deleteRecord() ) {

            $this->e->notice( sprintf( 'Removing %s failed.', self::BEFORE ) );

            return false;
        }

        return true;
    }

    /**
     * The table's columns, in order.
     *
     * @return list<string>
     */
    private function columns() {

        $names = [];

        foreach ( (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf( 'SHOW COLUMNS FROM %s', $this->tableFor( 'base.app_password' ) ) ) as $row ) {

            $names[] = (string) ( (array) $row )['Field'];
        }

        return $names;
    }
}
