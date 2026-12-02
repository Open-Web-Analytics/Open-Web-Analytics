<?php
/**
 * A result set's fields, as the response holds them: the table on Reporting
 * API and REST API.
 *
 * Read from Classes\PaginatedResultSet::FIELDS, which is what the response
 * serializes (jsonSerialize()) and what OWA.resultSet copies.
 */

use OWA\Module\Base\Classes\PaginatedResultSet;

return function () {

    $cell = fn ( $v ) => str_replace( [ '|', "\n" ], [ '\\|', ' ' ], trim( (string) $v ) );

    $out = "| Field | Type | |\n|---|---|---|\n";

    foreach ( PaginatedResultSet::FIELDS as $name => $field ) {

        $out .= sprintf( "| `%s` | %s | %s |\n", $name,
            $cell( implode( ' or ', explode( '|', $field['type'] ) ) ), $cell( $field['description'] ) );
    }

    return $out;
};
