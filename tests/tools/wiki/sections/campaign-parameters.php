<?php
/**
 * The campaign parameters OWA reads off a landing URL: each role's own
 * parameter (CoreAPI::NS plus the role,
 * TrackingEventHelpers::CAMPAIGN_KEYS) and its utm_ counterpart (UTM_KEYS).
 */

use OWA\Module\Base\Classes\TrackingEventHelpers;

return function () {

    $ns  = \OWA\Core\CoreAPI::NS;
    $out = "| Role | OWA parameter | `utm_` parameter |\n|---|---|---|\n";

    foreach ( TrackingEventHelpers::CAMPAIGN_KEYS as $role => $property ) {

        $utm = array_keys( TrackingEventHelpers::UTM_KEYS, $property, true );

        $out .= sprintf( "| `%s` | `%s` | %s |\n", $role, $ns . $role,
            $utm ? '`' . implode( '`, `', $utm ) . '`' : '—' );
    }

    return $out;
};
