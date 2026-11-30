<?php
/**
 * The predefined reporting periods, in the order the picker offers them.
 *
 *   report-periods         label, the `owa_period` value and what each covers
 *   report-periods-user    label and what each covers, for the end-user pages
 *
 * Read from TimePeriod::getPeriodLabels(), the list TimePeriod::isValid()
 * accepts.
 */

use OWA\Module\Base\Classes\TimePeriod;

return function ( $arg = null ) {

    if ( $arg !== null && $arg !== 'user' ) {
        throw new RuntimeException( "report-periods takes no argument or 'user', got '$arg'." );
    }

    $cell = fn ( $v ) => str_replace( [ '|', "\n" ], [ '\\|', ' ' ], trim( (string) $v ) );
    $user = $arg === 'user';

    $out = $user
        ? "| Predefined period | Covers |\n|---|---|\n"
        : "| Predefined period | `owa_period` | Covers |\n|---|---|---|\n";

    foreach ( ( new TimePeriod() )->getPeriodLabels() as $period => $p ) {

        $label  = $cell( $p['label'] ?? '' ) ?: '—';
        $covers = $cell( $p['covers'] ?? '' ) ?: '—';

        $out .= $user
            ? sprintf( "| %s | %s |\n", $label, $covers )
            : sprintf( "| %s | `%s` | %s |\n", $label, $period, $covers );
    }

    return $out;
};
