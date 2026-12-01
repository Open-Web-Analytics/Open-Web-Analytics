<?php
/**
 * The actions a report table's rows can offer, and the shipped widgets that
 * offer each.
 *
 * Read from ConfiguredReport::rowActions(), which is ROW_ACTIONS plus what
 * modules add through the report_row_actions filter. An action a module adds is
 * attributed to that module by asking each of the filter's listeners on its own.
 * "Offered on" is every shipped report definition's widgets that name the
 * action in `rowActions`, less a card whose dimension is not the one the action
 * needs first.
 *
 * Every shipped module is active when the generator runs (generate.php), so a
 * module's actions and reports are present.
 */

use OWA\Core\ConfiguredReport;
use OWA\Core\CoreAPI;

return function () {

    $cell = fn ( $v ) => str_replace( [ '|', "\n" ], [ '\\|', ' ' ], trim( (string) $v ) );

    $actions = ConfiguredReport::rowActions();

    // Which module added each action that ROW_ACTIONS does not declare.
    $added_by = [];
    $ed       = CoreAPI::getEventDispatch();

    foreach ( (array) ( $ed->listenersByFilterType['report_row_actions'] ?? [] ) as $ids ) {

        foreach ( (array) $ids as $id ) {

            $listener = $ed->listeners[ $id ] ?? null;

            if ( ! is_array( $listener ) || ! $listener[0] instanceof \OWA\Core\Module ) {
                continue;
            }

            foreach ( array_keys( (array) call_user_func( $listener, [] ) ) as $name ) {
                $added_by[ $name ] = $listener[0]->display_name ?: $listener[0]->name;
            }
        }
    }

    // Which shipped widgets name each action.
    $offered = [];

    $registry = CoreAPI::getReportRegistry();
    ksort( $registry );

    foreach ( $registry as $id => $entry ) {

        if ( ! isset( $entry['json'] ) ) {
            continue;
        }

        $d     = json_decode( (string) file_get_contents( $entry['json'] ), true );
        $title = rtrim( (string) ( $d['title'] ?? $id ), ': ' );

        foreach ( (array) ( $d['widgets'] ?? [] ) as $widget ) {

            $card  = ( $widget['type'] ?? '' ) === 'grid-card';
            $first = trim( explode( ',', (string) ( $widget['query']['dimensions'] ?? '' ) )[0] );

            foreach ( (array) ( $widget['rowActions'] ?? [] ) as $name ) {

                // A card cannot be regrouped: an action needing another first dimension never shows on it.
                $needs = $actions[ $name ]['first'] ?? '';

                if ( $card && $needs !== '' && $needs !== $first ) {
                    continue;
                }

                $where = '**' . $title . '**';

                if ( ! empty( $widget['title'] ) ) {
                    $where .= ': the **' . $widget['title'] . '** '
                            . ( $card ? 'card' : 'table' );
                }

                $offered[ $name ][] = $where;
            }
        }
    }

    $out = "| Action | Opens | Needs first dimension | Offered on |\n|---|---|---|---|\n";

    foreach ( $actions as $name => $a ) {

        $on = isset( $offered[ $name ] ) ? implode( ', ', $offered[ $name ] ) : 'No shipped report';

        if ( isset( $added_by[ $name ] ) && ! isset( ConfiguredReport::ROW_ACTIONS[ $name ] ) ) {
            $on .= '. Needs the ' . $added_by[ $name ] . ' module';
        }

        $out .= sprintf( "| **%s** (`%s`) | %s | %s | %s |\n",
            $cell( $a['label'] ?? $name ),
            $name,
            $cell( $a['description'] ?? '' ) ?: '—',
            isset( $a['first'] ) && $a['first'] !== '' ? '`' . $a['first'] . '`' : '—',
            $cell( $on ) );
    }

    return $out;
};
