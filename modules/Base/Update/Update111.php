<?php
namespace OWA\Module\Base\Update;

/**
 * Saved definitions write a query as REST takes it.
 *
 * In every row of owa_custom_report -- custom reports, funnels, users'
 * versions of shipped reports:
 *
 *   a filter, `constraints`        -> `dimensionFilters` and `metricFilters`
 *     (settings, a widget's, a       (ResultSetManager::QUERY_PARAMS): a part
 *     funnel's)                      naming a metric moves to metricFilters,
 *                                    keyed `metric`; dimensionFilters takes the
 *                                    place `constraints` had
 *   a widget query's `metrics`,    -> lists: [ "sessions", "pageViews" ]
 *     `dimensions` (text)
 *   a widget query's `sort` (text) -> [ { "name": "sessions", "descending": true } ]
 *   the report's `metrics` (text)  -> a list
 *
 * down() writes them back as they were. The plain inverse (toOld()) gives the
 * stored text back byte for byte for a definition the application wrote; a
 * row it would not -- a filter with metric parts between dimension ones, a
 * name list with spaces in it -- keeps its stored text in the
 * query_text_before_111 setting, with the hash of what up() wrote, and down()
 * puts that text back when the row is still what up() left.
 *
 * A row is LEFT AS IT IS, and named in the notice, when its definition does
 * not decode or still holds a filter as text (one Update109 could not read).
 *
 * A USER'S VERSION of a shipped report stores the hash of the shipped
 * definition it was made from (Classes\ReportOverrides). The shipped reports
 * are written this way from this release; a version made from one as it was
 * before gets the hash of the shipped report as it is now, and down() puts
 * the earlier hash back.
 *
 * RAW SQL, not the entity, which is cachable and would answer from a cache
 * the UPDATE leaves behind.
 *
 * NOT CLI-ONLY. Saved reports are a handful of rows.
 */
class Update111 extends \OWA\Core\Update {

    use SettingRows;

    public $schema_version = 111;

    /** What down() cannot work out: { rows: id => { before: stored text, after: sha256 of up()'s } }. */
    const BEFORE = 'query_text_before_111';

    /** Settings::INSTALL_SCOPE_ID, spelled out as Update043 does. */
    const INSTALL_SCOPE_ID = '1';

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        return $this->rewriteAll( true ) && $this->rehash( true );
    }

    /** The exact inverse. */
    public function down() {

        return $this->rehash( false ) && $this->rewriteAll( false );
    }

    /**
     * A definition as REST writes a query; null when a filter in it is still
     * text. A definition already written this way comes back unchanged. Pure.
     *
     * @param  array<string, mixed>   $definition decoded
     * @param  callable(string): bool $isMetric
     * @return array<string, mixed>|null
     */
    public static function toNew( array $definition, callable $isMetric ) {

        $unread = false;

        $split = static function ( array $holder ) use ( $isMetric, &$unread ) {

            if ( ! array_key_exists( 'constraints', $holder ) ) {

                return $holder;
            }

            if ( ! is_array( $holder['constraints'] ) ) {

                $unread = true;

                return $holder;
            }

            $kinds = [ 'dimensionFilters' => [], 'metricFilters' => [] ];

            foreach ( $holder['constraints'] as $part ) {

                $part = (array) $part;
                $name = (string) ( $part['dimension'] ?? '' );

                if ( $name !== '' && $isMetric( $name ) ) {

                    $kinds['metricFilters'][] = self::rekey( $part, 'dimension', 'metric' );

                } else {

                    $kinds['dimensionFilters'][] = $part;
                }
            }

            if ( ! $kinds['metricFilters'] ) {

                unset( $kinds['metricFilters'] );
            }

            return self::replaceKey( $holder, 'constraints', $kinds );
        };

        $lists = static function ( array $query ) {

            foreach ( [ 'metrics', 'dimensions', 'sort' ] as $field ) {

                if ( isset( $query[ $field ] ) && is_string( $query[ $field ] ) ) {

                    $query[ $field ] = self::listOf( $field, $query[ $field ] );
                }
            }

            return $query;
        };

        $out = self::mapPlaces( $definition, $split, $lists );

        if ( isset( $out['metrics'] ) && is_string( $out['metrics'] ) ) {

            $out['metrics'] = self::listOf( 'metrics', $out['metrics'] );
        }

        return $unread ? null : $out;
    }

    /**
     * A definition as it was written before this update: toNew()'s inverse
     * for anything toNew() can write. A definition already written that way
     * comes back unchanged. Pure.
     *
     * @param  array<string, mixed> $definition decoded
     * @return array<string, mixed>
     */
    public static function toOld( array $definition ) {

        $merge = static function ( array $holder ) {

            if ( ! array_key_exists( 'dimensionFilters', $holder ) && ! array_key_exists( 'metricFilters', $holder ) ) {

                return $holder;
            }

            $parts = array_values( (array) ( $holder['dimensionFilters'] ?? [] ) );

            foreach ( (array) ( $holder['metricFilters'] ?? [] ) as $part ) {

                $parts[] = self::rekey( (array) $part, 'metric', 'dimension' );
            }

            $first = array_key_exists( 'dimensionFilters', $holder ) ? 'dimensionFilters' : 'metricFilters';
            unset( $holder[ $first === 'dimensionFilters' ? 'metricFilters' : 'dimensionFilters' ] );

            return self::replaceKey( $holder, $first, [ 'constraints' => $parts ] );
        };

        $text = static function ( array $query ) {

            foreach ( [ 'metrics', 'dimensions', 'sort' ] as $field ) {

                if ( isset( $query[ $field ] ) && is_array( $query[ $field ] ) ) {

                    $query[ $field ] = self::textOf( $field, $query[ $field ] );
                }
            }

            return $query;
        };

        $out = self::mapPlaces( $definition, $merge, $text );

        if ( isset( $out['metrics'] ) && is_array( $out['metrics'] ) ) {

            $out['metrics'] = self::textOf( 'metrics', $out['metrics'] );
        }

        return $out;
    }

    /**
     * The definition with $filters applied to each place that holds filters
     * -- its settings, a funnel's top level, each widget -- and $query to each
     * widget's query.
     *
     * @param  array<string, mixed>                        $definition
     * @param  callable(array<mixed>): array<mixed>        $filters
     * @param  callable(array<mixed>): array<mixed>        $query
     * @return array<string, mixed>
     */
    private static function mapPlaces( array $definition, callable $filters, callable $query ) {

        if ( isset( $definition['settings'] ) && is_array( $definition['settings'] ) ) {

            $definition['settings'] = $filters( $definition['settings'] );
        }

        $definition = $filters( $definition );

        foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {

            if ( ! is_array( $widget ) ) {

                continue;
            }

            $widget = $filters( $widget );

            if ( isset( $widget['query'] ) && is_array( $widget['query'] ) ) {

                $widget['query'] = $query( $widget['query'] );
            }

            $definition['widgets'][ $i ] = $widget;
        }

        return $definition;
    }

    /**
     * $array with the key $key replaced, in its place, by the pairs of $with.
     *
     * @param  array<mixed> $array
     * @param  string       $key
     * @param  array<mixed> $with
     * @return array<mixed>
     */
    private static function replaceKey( array $array, $key, array $with ) {

        $out = [];

        foreach ( $array as $k => $v ) {

            if ( $k === $key ) {

                $out += $with;
                continue;
            }

            $out[ $k ] = $v;
        }

        return $out;
    }

    /**
     * A part with its name key renamed, in its place.
     *
     * @param  array<mixed> $part
     * @param  string       $from
     * @param  string       $to
     * @return array<mixed>
     */
    private static function rekey( array $part, $from, $to ) {

        return array_key_exists( $from, $part ) ? self::replaceKey( $part, $from, [ $to => $part[ $from ] ] ) : $part;
    }

    /**
     * The stored text of a decoded definition, entity-encoded again when the
     * original was (CustomReports::hydrate() reads both).
     *
     * @param  array<string, mixed> $definition
     * @param  bool                 $encoded
     * @return string
     */
    private static function encode( array $definition, $encoded ) {

        $text = (string) json_encode( $definition );

        return $encoded ? htmlspecialchars( $text, ENT_QUOTES ) : $text;
    }

    /**
     * A stored definition rewritten as toNew() writes it: the new stored
     * text, and the stored text toOld() would not give back (null when it
     * would); null when the row cannot be converted. The stored text itself
     * when nothing changes.
     *
     * @param  string                 $stored
     * @param  callable(string): bool $isMetric
     * @return array{0: string, 1: string|null}|null
     */
    public static function rewriteUp( $stored, callable $isMetric ) {

        $stored  = (string) $stored;
        $decoded = html_entity_decode( $stored, ENT_QUOTES );
        $before  = json_decode( $decoded, true );

        if ( ! is_array( $before ) ) {

            return null;
        }

        $after = self::toNew( $before, $isMetric );

        if ( $after === null ) {

            return null;
        }

        if ( $after === $before ) {

            return [ $stored, null ];
        }

        $encoded = $decoded !== $stored;
        $text    = self::encode( $after, $encoded );

        return [ $text, self::encode( self::toOld( $after ), $encoded ) === $stored ? null : $stored ];
    }

    /**
     * A stored definition written back as toOld() writes it; the stored text
     * itself when nothing changes, null when it does not decode.
     *
     * @param  string $stored
     * @return string|null
     */
    public static function rewriteDown( $stored ) {

        $stored  = (string) $stored;
        $decoded = html_entity_decode( $stored, ENT_QUOTES );
        $after   = json_decode( $decoded, true );

        if ( ! is_array( $after ) ) {

            return null;
        }

        $before = self::toOld( $after );

        return $before === $after ? $stored : self::encode( $before, $decoded !== $stored );
    }

    /**
     * Rewrite every stored definition: up() as toNew(), keeping what down()
     * cannot work out; down() as toOld(), or the kept text.
     *
     * @param  bool $up
     * @return bool
     */
    private function rewriteAll( $up ) {

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $table   = $this->tableFor( 'base.custom_report' );
        $metrics = \OWA\Core\CoreAPI::getAllMetrics();
        $isMetric = static fn ( $name ) => array_key_exists( $name, $metrics );

        $rows = (array) $db->get_results( sprintf( 'SELECT id, name, definition FROM %s', $table ) );

        $record = $this->record();
        $kept   = isset( $record['rows'] ) && is_array( $record['rows'] ) ? $record['rows'] : [];
        $writes = [];

        foreach ( $rows as $row ) {

            $row    = (array) $row;
            $id     = (string) $row['id'];
            $stored = (string) $row['definition'];

            if ( $up ) {

                $result = self::rewriteUp( $stored, $isMetric );

                if ( $result === null ) {

                    $this->e->notice( sprintf( 'Custom report "%s" (%s): its definition, or a filter in it, cannot be read; left as it is.',
                        $row['name'], $id ) );

                    continue;
                }

                [ $text, $keep ] = $result;

                if ( $keep !== null ) {

                    $kept[ $id ] = [ 'before' => $keep, 'after' => hash( 'sha256', $text ) ];
                }

            } else {

                $mine = $kept[ $id ] ?? null;
                $text = is_array( $mine ) && ( $mine['after'] ?? '' ) === hash( 'sha256', $stored )
                    ? (string) $mine['before']
                    : self::rewriteDown( $stored );

                if ( $text === null ) {

                    continue;
                }
            }

            if ( $text !== $stored ) {

                $writes[ $id ] = $text;
            }
        }

        // Kept before anything changes, so a run that stops part way can still be undone.
        if ( $up && $kept && ! $this->writeRecord( serialize( [ 'rows' => $kept ] ) ) ) {

            $this->e->notice( sprintf( 'Keeping the saved definitions in %s failed.', self::BEFORE ) );

            return false;
        }

        foreach ( $writes as $id => $text ) {

            if ( $db->query( sprintf( 'UPDATE %s SET definition = ? WHERE id = ?', $table ), [ $text, $id ] ) === false ) {

                $this->e->notice( sprintf( 'Rewriting the definition of custom report %s failed.', $id ) );

                return false;
            }
        }

        if ( ! $up && $record && ! $this->deleteRecord() ) {

            $this->e->notice( sprintf( 'Removing %s failed.', self::BEFORE ) );

            return false;
        }

        if ( $writes ) {

            $this->e->notice( sprintf( 'Queries written as %s in %d saved %s.', $up ? 'lists' : 'text',
                count( $writes ), \OWA\Core\Lib::plural( count( $writes ), 'definition', 'definitions' ) ) );
        }

        return true;
    }

    /**
     * Move each user's version of a shipped report from the hash of the
     * shipped report as it was written before this release to its hash now
     * (up), or back (down).
     *
     * @param  bool $up
     * @return bool
     */
    private function rehash( $up ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = $this->tableFor( 'base.custom_report' );

        $replaced = (array) $db->get_results( sprintf( "SELECT DISTINCT replaces FROM %s WHERE replaces IS NOT NULL AND replaces <> ''", $table ) );

        foreach ( $replaced as $row ) {

            $report_id = (string) ( (array) $row )['replaces'];
            $hashes    = self::shippedHashes( $report_id );

            if ( $hashes === null || $hashes['now'] === $hashes['before'] ) {

                continue;
            }

            $from = $up ? $hashes['before'] : $hashes['now'];
            $to   = $up ? $hashes['now'] : $hashes['before'];

            if ( $db->query( sprintf( 'UPDATE %s SET replaces_hash = ? WHERE replaces = ? AND replaces_hash = ?', $table ),
                    [ $to, $report_id, $from ] ) === false ) {

                $this->e->notice( sprintf( 'Updating the shipped hash of the versions of %s failed.', $report_id ) );

                return false;
            }
        }

        return true;
    }

    /**
     * A shipped report's hash as it is now, and as it was written before
     * this release; null when the report is not a shipped definition.
     *
     * @param  string $report_id
     * @return array{now: string, before: string}|null
     */
    public static function shippedHashes( $report_id ) {

        $shipped = \OWA\Module\Base\Classes\ReportOverrides::shipped( $report_id );

        if ( $shipped === null ) {

            return null;
        }

        return [
            'now'    => \OWA\Module\Base\Classes\ReportOverrides::hashOf( $shipped ),
            'before' => \OWA\Module\Base\Classes\ReportOverrides::hashOf( self::toOld( $shipped ) ),
        ];
    }

    /**
     * A query field's text, as a definition stored it before this update,
     * as its list: names split at commas; a sort name followed by `-` is
     * descending.
     *
     * @param  string $field metrics, dimensions or sort
     * @param  string $text
     * @return list<mixed>
     */
    private static function listOf( $field, $text ) {

        $items = array_values( array_filter( array_map( 'trim', explode( ',', (string) $text ) ), static fn ( $i ) => $i !== '' ) );

        if ( $field !== 'sort' ) {

            return $items;
        }

        return array_map( static function ( $item ) {

            return substr( $item, -1 ) === '-' && strlen( $item ) > 1
                ? [ 'name' => substr( $item, 0, -1 ), 'descending' => true ]
                : [ 'name' => $item ];
        }, $items );
    }

    /**
     * A query field's list as the text a definition stored before this update.
     *
     * @param  string       $field metrics, dimensions or sort
     * @param  array<mixed> $list
     * @return string
     */
    private static function textOf( $field, array $list ) {

        if ( $field !== 'sort' ) {

            return implode( ',', $list );
        }

        return implode( ',', array_map( static function ( $sort ) {

            $sort = (array) $sort;

            return $sort['name'] . ( ! empty( $sort['descending'] ) ? '-' : '' );
        }, $list ) );
    }
}
