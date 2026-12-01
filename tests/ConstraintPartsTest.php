<?php

use OWA\Module\Base\Classes\ConstraintParts;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Filters as parts (Classes\ConstraintParts) in the shipped definitions. The
 * cases of the check of a part are QueryShapeTest's.
 */
final class ConstraintPartsTest extends TestCase
{
    /**
     * Every filter in every shipped definition is parts in dimensionFilters
     * or metricFilters, at the report and at each widget, and none is under
     * the old key.
     */
    public function testEveryShippedFilterIsParts(): void
    {
        $seen = 0;
        $bad  = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );
            $name       = basename( $file );
            $holders    = [ "$name settings" => (array) ( $definition['settings'] ?? [] ) ];

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {
                $holders[ "$name widget $i" ] = (array) $widget;
            }

            foreach ( $holders as $where => $holder ) {

                if ( array_key_exists( 'constraints', $holder ) ) {
                    $bad[] = "$where: constraints";
                }

                foreach ( [ 'dimension', 'metric' ] as $kind ) {

                    if ( ! array_key_exists( $kind . 'Filters', $holder ) ) {
                        continue;
                    }

                    $seen++;

                    foreach ( ConstraintParts::problems( $holder[ $kind . 'Filters' ], $kind, true ) as $problem ) {
                        $bad[] = "$where: $problem";
                    }
                }
            }
        }

        $this->assertGreaterThan( 15, $seen, 'no filters were read, so this would pass vacuously' );
        $this->assertSame( [], $bad, "Shipped filters that are not parts:\n" . implode( "\n", $bad ) );
    }
}
