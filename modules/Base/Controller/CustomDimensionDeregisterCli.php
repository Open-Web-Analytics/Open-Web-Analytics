<?php
namespace OWA\Module\Base\Controller;

/**
 * Stop reporting on a key, and take its column back.
 *
 *   cmd=custom-dimension-deregister property=<id> key=plan
 *   cmd=custom-dimension-deregister property=<id> key=plan --defer
 *
 * THE COLUMN GOES WITH IT, and so do the values in it. They are derived -- a
 * build put them there from `params`, which this does not touch -- so
 * registering again and rebuilding the range brings them back.
 *
 * The registration goes now and the column goes at the next reconcile, for the
 * same reason it arrived at one: the DROP is a full table rebuild, and pinned
 * to ALGORITHM=INPLACE because an instant DROP leaves the same row-format
 * metadata an instant ADD does, which makes EXCHANGE PARTITION refuse every
 * later build with error 1731. In between the column is INERT -- a build fills
 * the columns the registry names, and this one is no longer named. From a CLI
 * it is applied inline, since there is no request to time
 * out; --defer leaves it to the build.
 */
class CustomDimensionDeregisterCli extends CustomDimensionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Removes a custom dimension from a Property, and drops its cube column with the values in it. The collected values stay in the raw events, so registering again and rebuilding brings them back.',
            'arguments'   => [
                'property' => [
                    'type'        => 'property',
                    'required'    => true,
                    'description' => 'The Property.',
                ],
                'key' => [
                    'type'        => 'string',
                    'value'       => '<key>',
                    'required'    => true,
                    'description' => 'The collected key to stop reporting on.',
                ],
                '--defer' => [
                    'type'        => 'flag',
                    'description' => 'Remove the registration now and leave the column drop to the next reporting update or apply job.',
                ],
            ],
        ];
    }

    public function action() {

        $property_id = (string) $this->param( 'property' );
        $key         = trim( (string) $this->param( 'key' ) );

        $result = \OWA\Module\Base\Classes\Cube\Dimensions::deregister( $property_id, $key );

        if ( ! $result['ok'] ) {

            return $this->fail( $result['error'] );
        }

        $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id );

        $this->write( sprintf(
            '%s de-registered. %s will be dropped from %s; the values go with the column, '
          . 'and a later registration plus cmd=storage-reporting-build reproduces them from '
          . 'owa_event_raw.',
            $key, implode( ', ', $result['columns'] ), $table ), 'notice' );

        if ( $this->param( 'defer' ) ) {

            $this->write( sprintf(
                'Deferred: the column goes at the next reporting update of %s.', $table ) );

            return null;
        }

        $class = new \ReflectionClass( CustomDimensionApplyCli::class );
        $cli   = $class->newInstanceWithoutConstructor();

        $params = $class->getProperty( 'params' );
        $params->setValue( $cli, [ 'property' => $property_id ] );

        $cli->action();
    }
}
