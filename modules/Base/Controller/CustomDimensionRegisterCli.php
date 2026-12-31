<?php
namespace OWA\Module\Base\Controller;

/**
 * Promote a collected key to a column of a Property's cube.
 *
 *   cmd=custom-dimension-register property=<id> key=plan scope=user
 *   cmd=custom-dimension-register property=<id> key=tier scope=event type=integer
 *   cmd=custom-dimension-register property=<id> key=plan,tier,region scope=event
 *   cmd=custom-dimension-register property=<id> key=plan scope=user --defer
 *   cmd=custom-dimension-register property=<id> key=plan scope=user --dry-run
 *
 * TWENTY PER PROPERTY, each VARCHAR(64). A flat cap rather than a byte sum,
 * because a byte sum is not a number anyone can plan against -- it moves
 * whenever a release adds a column to the cube. Nothing here prices the row:
 * that twenty still fit is a fact about the schema, checked by a test rather
 * than on every registration.
 *
 * REGISTERING RECORDS IT; THE COLUMN ARRIVES SEPARATELY. Adding it is a full
 * table rebuild, so it happens under the cube's own lock, either at the next build or at
 * the next cmd=custom-dimension-apply, whichever comes first. From a CLI there
 * is no request to time out, so this applies it inline unless told not to.
 *
 *   --defer   record it and leave the ALTER to the build or the apply job
 *
 * SEVERAL AT ONCE COSTS ONE REBUILD. The ALTER rewrites the table whatever it
 * carries -- ten columns cost about what one does -- so `key=a,b,c` is one
 * rebuild rather than three, and everything registered between two applies
 * goes on in one statement.
 *
 * NOTHING IS BACKFILLED. The column is NULL for rows that already exist and the
 * next build fills it going forward. To reach back, run cmd=storage-reporting-build over
 * the range wanted -- which is possible at all because `params` is kept on
 * every raw row.
 */
class CustomDimensionRegisterCli extends CustomDimensionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Registers a collected key as a custom dimension, adding a column to the Property\'s reporting cube. Existing rows are not backfilled; rebuild the range with storage-reporting-build to fill them.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'required'    => true,
                    'description' => 'The Property.',
                ],
                'key' => [
                    'type'        => 'string',
                    'value'       => '<key>',
                    'list'        => true,
                    'required'    => true,
                    'description' => 'The collected key, or several separated by commas, which are added in one table rebuild.',
                ],
                'scope' => [
                    'type'        => 'select',
                    'options'     => \OWA\Module\Base\Entity\CustomDimension::scopes(),
                    'required'    => true,
                    'description' => 'event reads the value from each event; user reads it from the visitor store.',
                ],
                'type' => [
                    'type'        => 'select',
                    'options'     => \OWA\Module\Base\Entity\CustomDimension::types(),
                    'default'     => \OWA\Module\Base\Entity\CustomDimension::TYPE_STRING,
                    'description' => 'The column type.',
                ],
                'label' => [
                    'type'        => 'string',
                    'value'       => '<text>',
                    'description' => 'The name shown in reports. Only with a single key.',
                ],
                '--defer' => [
                    'type'        => 'flag',
                    'description' => 'Record the registration and leave the column to the next reporting update or apply job.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what would be registered, and change nothing.',
                ],
            ],
        ];
    }

    public function action() {

        $property_id = (string) $this->param( 'property' );
        $keys        = (array) $this->param( 'key' );

        $requests = [];

        foreach ( $keys as $key ) {

            $requests[] = [
                'key'    => $key,
                'scope'  => (string) $this->param( 'scope' ),
                'type'   => (string) $this->param( 'type' ),
                // One label for several keys would be wrong, so a label is only
                // taken when one key was named.
                'label'  => count( $keys ) === 1 ? (string) $this->param( 'label' ) : '',
            ];
        }

        if ( $this->param( 'dry-run' ) ) {

            $this->reportPlan( $property_id, $requests );

            return;
        }

        $result = \OWA\Module\Base\Classes\Cube\Dimensions::register( $property_id, $requests );

        if ( ! $result['ok'] ) {

            return $this->fail( $result['error'] );
        }

        foreach ( $result['registered'] as $row ) {

            $this->write( $this->describe( $row ), 'notice' );
        }

        $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id );

        $this->write( sprintf( 'Recorded %d dimension%s for %s.',
            count( $result['registered'] ), \OWA\Core\Lib::plural( count( $result['registered'] ), '', 's' ), $table ), 'notice' );

        if ( $this->param( 'defer' ) ) {

            $this->write( sprintf(
                'Deferred: the column goes on at the next reporting update of %s, or sooner with '
              . 'cmd=custom-dimension-apply property=%s.', $table, $property_id ) );

            return null;
        }

        /*
         * Applied inline because this is a CLI: there is no request to time
         * out, and an operator who typed the command wants the column, not a
         * promise of one. It is the same reconcile the build runs, under the
         * same lock.
         */
        $this->apply( $property_id );

        $this->write( sprintf(
            'Nothing is backfilled -- run cmd=storage-reporting-build property=%s from=<date> to fill '
          . 'it over history.', $property_id ) );
    }

    /**
     * Put the columns on now, by running the apply command's own action.
     *
     * Delegated rather than reimplemented, so the locking and the reporting are
     * the same however the reconcile was reached.
     *
     * @param string $property_id
     * @return void
     */
    protected function apply( $property_id ) {

        $class = new \ReflectionClass( CustomDimensionApplyCli::class );
        $cli   = $class->newInstanceWithoutConstructor();

        $params = $class->getProperty( 'params' );
        $params->setValue( $cli, [ 'property' => $property_id ] );

        $cli->action();
    }

    /**
     * What it would do, without the rebuild.
     *
     * @param string $property_id
     * @param list<array<string, mixed>> $requests
     * @return void
     */
    protected function reportPlan( $property_id, array $requests ) {

        $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id );
        $names = [];

        foreach ( $requests as $request ) {

            $names[] = \OWA\Module\Base\Classes\Cube\Dimensions::columnFor( $request['key'] )
                ?: ( $request['key'] . ' (not a usable name)' );
        }

        $this->write( sprintf(
            'Would record %s against %s, and add them in one ALTER ... ALGORITHM=INPLACE, '
          . 'which rebuilds the table once. Dry run; nothing was changed.',
            implode( ', ', $names ), $table ) );
    }
}
