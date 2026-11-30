<?php
/**
 * The fixed limits on custom dimensions, in the terms of the Custom
 * dimensions screen, each read from the constant the code enforces:
 *
 *   Cube\Dimensions::KEY_PATTERN, MAX_PER_PROPERTY, DIMENSION_LENGTH
 *   Handler\EventRawHandlers::MAX_CUSTOM_PROPERTIES
 */

use OWA\Module\Base\Classes\Cube\Dimensions;
use OWA\Module\Base\Entity\CustomDimension;

return static function () {

    // The Name row describes this pattern in words; only its length may change.
    if ( ! preg_match( '/^\/\^\[A-Za-z\]\[A-Za-z0-9_\]\{0,(\d+)\}\$\/$/', Dimensions::KEY_PATTERN, $m ) ) {
        throw new RuntimeException( 'Dimensions::KEY_PATTERN is no longer a letter then {0,N} letters, digits and underscores; reword the Name row.' );
    }

    $per_event = \OWA\Module\Base\Handler\EventRawHandlers::MAX_CUSTOM_PROPERTIES;

    $rows = [
        '**Name**'
            => sprintf( 'A letter, then letters, digits and underscores, up to %d characters', (int) $m[1] + 1 ),
        'Dimensions per Property'
            => sprintf( '%d, or fewer on some database servers', Dimensions::MAX_PER_PROPERTY ),
        'A `' . CustomDimension::TYPE_STRING . '` value'
            => sprintf( 'Reports show up to %d characters of it', Dimensions::DIMENSION_LENGTH ),
        'Custom values on one event'
            => sprintf( '%d `%s` and %d `%s` values. Any beyond those are not kept; the event is still recorded',
                $per_event, CustomDimension::SCOPE_EVENT, $per_event, CustomDimension::SCOPE_USER ),
    ];

    $out = "| Limit | Value |\n|---|---|\n";

    foreach ( $rows as $limit => $value ) {
        $out .= "| $limit | " . str_replace( '|', '\\|', $value ) . " |\n";
    }

    return $out;
};
