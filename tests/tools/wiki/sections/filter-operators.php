<?php
/**
 * The operators a filter is written with, and the empty tests.
 *
 * Read from ResultSetManager::FILTER_OPERATORS, the list a filter
 * string is parsed with, in the order it is tested; and from
 * FilterParts::EMPTY_TESTS, the `(not set)` forms and the operator a
 * report definition's filter part writes each as.
 */

use OWA\Module\Base\Classes\FilterParts;
use OWA\Module\Base\Classes\ResultSetManager;

return function () {

    $out = "| Operator | Meaning |\n|---|---|\n";

    foreach ( ResultSetManager::FILTER_OPERATORS as $operator => $meaning ) {
        $out .= sprintf( "| `%s` | %s |\n", $operator, $meaning );
    }

    foreach ( FilterParts::EMPTY_TESTS as $name => $form ) {

        $operator = substr( $form, 0, - strlen( ResultSetManager::NOT_SET_LABEL ) );

        $out .= sprintf( "| `%s` | %s empty. A report definition's filter part writes it as the operator `%s`. |\n",
            str_replace( '|', '\\|', $form ), ResultSetManager::FILTER_OPERATORS[ $operator ] ?? $operator, $name );
    }

    return $out;
};
