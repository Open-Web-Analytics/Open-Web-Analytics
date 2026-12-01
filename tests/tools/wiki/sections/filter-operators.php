<?php
/**
 * The operators a filter is written with, and the empty tests.
 *
 * Read from ResultSetManager::FILTER_OPERATORS, the operators a filter
 * part may name, and FilterParts::EMPTY_TESTS, the two that take no value.
 */

use OWA\Module\Base\Classes\FilterParts;
use OWA\Module\Base\Classes\ResultSetManager;

return function () {

    $out = "| Operator | Meaning |\n|---|---|\n";

    foreach ( ResultSetManager::FILTER_OPERATORS as $operator => $meaning ) {
        $out .= sprintf( "| `%s` | %s |\n", $operator, $meaning );
    }

    foreach ( FilterParts::EMPTY_TESTS as $name => $form ) {

        $out .= sprintf( "| `%s` | %s, and is written without a `value`; `%s` with the value `%s` is the same test. |\n",
            $name, $name === 'empty' ? 'has no value' : 'has a value',
            substr( $form, 0, - strlen( ResultSetManager::NOT_SET_LABEL ) ), ResultSetManager::NOT_SET_LABEL );
    }

    return $out;
};
