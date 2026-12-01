<?php
namespace OWA\Module\Base\Update;

/**
 * Saved filters are stored as parts, not as text.
 *
 * A filter in a saved definition was a constraints string, `name<op>value`
 * clauses joined by commas. It is now a list of parts
 * (Classes\ConstraintParts), as the shipped reports write it:
 *
 *   "sessionMedium==referral,pageTitle=@tent,attributedAd!=(not set)"
 *     -> [ { dimension: sessionMedium, value: referral },
 *          { dimension: pageTitle, operator: '=@', value: tent },
 *          { dimension: attributedAd, operator: notEmpty } ]
 *
 * Every row of owa_custom_report is read: a report's settings.constraints and
 * each widget's constraints, and a funnel's constraints. A filter already
 * parts is left alone, so up() can run twice. down() writes a filter back as
 * text (textOf()), which is the string the editor wrote.
 *
 * WHICH FILTERS WERE PARTS BEFORE. down() turns back into text only what was
 * text before up():
 *
 *   custom reports and funnels  (replaces '') every filter. The application
 *                               wrote none as parts: the editor wrote a
 *                               widget's filter as text (applyPanel(), from
 *                               OWA.filterPills.get()) and a new report starts
 *                               with no settings; the funnel builder posted
 *                               its filter as text and VisualizationSave
 *                               stored it so; Update061 writes 1.x filters as
 *                               text.
 *   a user's version of a       (replaces set) only the filters up() wrote as
 *   shipped report              parts, kept by row id and place in the
 *                               filters_as_text_before_109 setting. The
 *                               editor passed a shipped report's settings
 *                               through as the shipped JSON gave them -- parts
 *                               for campaigns, clicks, forms, scroll-depth and
 *                               site-search -- and a widget it was not asked
 *                               to change kept its filter as it opened: parts
 *                               (content, dashboard, goals, latest-visits,
 *                               traffic) when saved before the editor read a
 *                               shipped widget's parts as text (#1724), text
 *                               after. So the shipped files alone cannot say
 *                               which a version held. down() removes the
 *                               record.
 *
 * A row is LEFT AS IT IS, and named in the notice, when its definition does
 * not decode, or when a clause of one of its filters has no operator after a
 * name. Such a clause was refused by ResultSetManager whenever the report
 * was drawn.
 *
 * THE STORED TEXT. A rewritten definition is written as json_encode() writes
 * it, entity-encoded again when it was stored that way (CustomReports::
 * hydrate() reads both), so a definition the application wrote comes back
 * from down() byte for byte.
 *
 * A USER'S VERSION of a shipped report stores the hash of the shipped
 * definition it was made from (Classes\ReportOverrides). The five shipped
 * reports in SHIPPED_TEXT gave their filter as text until this release; a
 * version made from one of them gets the hash of the shipped report as it is
 * now, so it is not told the shipped report changed. One made from an older
 * shipped report keeps its hash. down() puts the text form's hash back.
 *
 * RAW SQL, not the entity, which is cachable and would answer from a cache
 * the UPDATE leaves behind.
 *
 * NOT CLI-ONLY. Saved reports are a handful of rows.
 */
class Update109 extends \OWA\Core\Update {

    use SettingRows;

    public $schema_version = 109;

    /** What up() wrote as parts in users' versions of shipped reports: { rows: id => [ place, ... ] }. */
    const BEFORE = 'filters_as_text_before_109';

    /** Settings::INSTALL_SCOPE_ID, spelled out as Update043 does. */
    const INSTALL_SCOPE_ID = '1';

    /** The shipped reports whose settings.constraints was text before this release, and that text. */
    const SHIPPED_TEXT = [
        'ads'                  => 'attributedAd!=(not set)',
        'creative-performance' => 'attributedAd!=(not set)',
        'keywords'             => 'sessionChannel==Organic Search',
        'referring-sites'      => 'sessionMedium==referral',
        'search-engines'       => 'sessionChannel==Organic Search',
    ];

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
     * A definition with every filter that is text made parts; null when one
     * does not parse. Pure.
     *
     * @param  array<string, mixed> $definition decoded
     * @return array<string, mixed>|null
     */
    public static function toParts( array $definition ) {

        $unread = false;

        $converted = self::mapFilters( $definition, static function ( $filter ) use ( &$unread ) {

            if ( ! is_string( $filter ) ) {

                return $filter;
            }

            $parts  = self::partsOf( $filter );
            $unread = $unread || $parts === null;

            return $parts;
        } );

        return $unread ? null : $converted;
    }

    /**
     * A definition with every filter that is parts made text, or only those
     * at $places. Pure.
     *
     * @param  array<string, mixed> $definition decoded
     * @param  list<string>|null    $places     textPlaces()'s names; null for every filter
     * @return array<string, mixed>
     */
    public static function toText( array $definition, $places = null ) {

        return self::mapFilters( $definition, static function ( $filter, $place ) use ( $places ) {

            if ( $places !== null && ! in_array( $place, $places, true ) ) {

                return $filter;
            }

            return is_array( $filter ) ? self::textOf( $filter ) : $filter;
        } );
    }

    /**
     * Where a definition holds a filter as text: `settings`, `constraints` (a
     * funnel's) or `widgets.<key>`. Pure.
     *
     * @param  array<string, mixed> $definition decoded
     * @return list<string>
     */
    public static function textPlaces( array $definition ) {

        $places = [];

        self::mapFilters( $definition, static function ( $filter, $place ) use ( &$places ) {

            if ( is_string( $filter ) ) {

                $places[] = $place;
            }

            return $filter;
        } );

        return $places;
    }

    /**
     * The definition with $map applied to each filter it holds, with the name
     * of its place: settings, each widget's, and a funnel's.
     *
     * @param  array<string, mixed> $definition
     * @param  callable(mixed, string): mixed $map
     * @return array<string, mixed>
     */
    private static function mapFilters( array $definition, callable $map ) {

        if ( isset( $definition['settings'] ) && is_array( $definition['settings'] )
             && array_key_exists( 'constraints', $definition['settings'] ) ) {

            $definition['settings']['constraints'] = $map( $definition['settings']['constraints'], 'settings' );
        }

        if ( array_key_exists( 'constraints', $definition ) ) {

            $definition['constraints'] = $map( $definition['constraints'], 'constraints' );
        }

        foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {

            if ( is_array( $widget ) && array_key_exists( 'constraints', $widget ) ) {

                $definition['widgets'][ $i ]['constraints'] = $map( $widget['constraints'], 'widgets.' . $i );
            }
        }

        return $definition;
    }

    /**
     * A stored definition with its filters converted, in the encoding it was
     * stored in; the stored text itself when nothing changes, and null when
     * it cannot be converted.
     *
     * @param  string            $stored  as the column holds it
     * @param  bool              $toParts up() or down()
     * @param  list<string>|null $places  down() only: the filters to make text; null for every one
     * @return string|null
     */
    public static function rewriteStored( $stored, $toParts, $places = null ) {

        $stored  = (string) $stored;
        $decoded = html_entity_decode( $stored, ENT_QUOTES );
        $before  = json_decode( $decoded, true );

        if ( ! is_array( $before ) ) {

            return null;
        }

        $after = $toParts ? self::toParts( $before ) : self::toText( $before, $places );

        if ( $after === null ) {

            return null;
        }

        if ( $after === $before ) {

            return $stored;
        }

        $text = (string) json_encode( $after );

        return $decoded !== $stored ? htmlspecialchars( $text, ENT_QUOTES ) : $text;
    }

    /**
     * Convert every stored definition that has a filter: up() each one held
     * as text, keeping the places of those in users' versions of shipped
     * reports; down() every filter of a custom report or funnel, and of a
     * version only the kept places.
     *
     * @param  bool $toParts
     * @return bool
     */
    private function rewriteAll( $toParts ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = $this->tableFor( 'base.custom_report' );

        // Narrowed by text, decided by structure.
        $rows = (array) $db->get_results( sprintf( 'SELECT id, name, replaces, definition FROM %s WHERE definition LIKE ?', $table ),
            [ '%constraints%' ] );

        $record = $this->record();
        $kept   = isset( $record['rows'] ) && is_array( $record['rows'] ) ? $record['rows'] : [];
        $writes = [];

        foreach ( $rows as $row ) {

            $row     = (array) $row;
            $id      = (string) $row['id'];
            $stored  = (string) $row['definition'];
            $version = (string) ( $row['replaces'] ?? '' ) !== '';
            $places  = null;

            if ( ! $toParts && $version ) {

                $places = isset( $kept[ $id ] ) ? array_values( (array) $kept[ $id ] ) : [];

                if ( ! $places ) {

                    continue;
                }
            }

            $text = self::rewriteStored( $stored, $toParts, $places );

            if ( $text === null ) {

                $this->e->notice( sprintf( 'Custom report "%s" (%s): its definition or a filter in it cannot be read; left as it is.',
                    $row['name'], $id ) );

                continue;
            }

            if ( $text === $stored ) {

                continue;
            }

            if ( $toParts && $version ) {

                $decoded     = (array) json_decode( html_entity_decode( $stored, ENT_QUOTES ), true );
                $kept[ $id ] = array_values( array_unique( array_merge(
                    (array) ( $kept[ $id ] ?? [] ), self::textPlaces( $decoded ) ) ) );
            }

            $writes[ $id ] = $text;
        }

        // Kept before anything changes, so a run that stops part way can still be undone.
        if ( $toParts && $kept && ! $this->writeRecord( serialize( [ 'rows' => $kept ] ) ) ) {

            $this->e->notice( sprintf( 'Keeping the converted filters in %s failed.', self::BEFORE ) );

            return false;
        }

        foreach ( $writes as $id => $text ) {

            if ( $db->query( sprintf( 'UPDATE %s SET definition = ? WHERE id = ?', $table ), [ $text, $id ] ) === false ) {

                $this->e->notice( sprintf( 'Rewriting the filters of custom report %s failed.', $id ) );

                return false;
            }
        }

        if ( ! $toParts && $record && ! $this->deleteRecord() ) {

            $this->e->notice( sprintf( 'Removing %s failed.', self::BEFORE ) );

            return false;
        }

        if ( $writes ) {

            $this->e->notice( sprintf( 'Filters written as %s in %d saved %s.', $toParts ? 'parts' : 'text',
                count( $writes ), \OWA\Core\Lib::plural( count( $writes ), 'report', 'reports' ) ) );
        }

        return true;
    }

    /**
     * Move each user's version of a SHIPPED_TEXT report from the hash of the
     * shipped report with its filter as text to the hash with it as parts
     * (up), or back (down).
     *
     * @param  bool $toParts
     * @return bool
     */
    private function rehash( $toParts ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = $this->tableFor( 'base.custom_report' );

        foreach ( self::SHIPPED_TEXT as $report_id => $text ) {

            $hashes = self::shippedHashes( $report_id, $text );

            if ( $hashes === null ) {

                continue;
            }

            $from = $toParts ? $hashes['text'] : $hashes['parts'];
            $to   = $toParts ? $hashes['parts'] : $hashes['text'];

            if ( $db->query( sprintf( 'UPDATE %s SET replaces_hash = ? WHERE replaces = ? AND replaces_hash = ?', $table ),
                    [ $to, $report_id, $from ] ) === false ) {

                $this->e->notice( sprintf( 'Updating the shipped hash of the versions of %s failed.', $report_id ) );

                return false;
            }
        }

        return true;
    }

    /**
     * A shipped report's hash as it is now, and with its filter as the text
     * it was; null when the report is not a shipped definition.
     *
     * @param  string $report_id
     * @param  string $text
     * @return array{parts: string, text: string}|null
     */
    public static function shippedHashes( $report_id, $text ) {

        $shipped = \OWA\Module\Base\Classes\ReportOverrides::shipped( $report_id );

        if ( $shipped === null ) {

            return null;
        }

        // As it was written before Update111, which this update precedes.
        $shipped = Update111::toOld( $shipped );
        $before  = $shipped;
        $before['settings']['constraints'] = $text;

        return [
            'parts' => \OWA\Module\Base\Classes\ReportOverrides::hashOf( $shipped ),
            'text'  => \OWA\Module\Base\Classes\ReportOverrides::hashOf( $before ),
        ];
    }

    /*
     * The filter text this update reads and down() writes: the form a filter
     * was stored in before it, kept here, where it is still needed.
     */

    /**
     * Parts as text.
     *
     * Every value is escaped (self::escape()), so a comma
     * or % in it stays its own. A part's fromParam value is read from
     * $values. The text is not URL-encoded here: the link that carries it is
     * (Template::makeLink()).
     *
     * @param  array<mixed>          $parts
     * @param  array<string, string> $values parameter name => value, for a part's fromParam
     * @return string
     */
    public static function textOf( array $parts, array $values = [] ) {

        $out = [];

        foreach ( $parts as $part ) {

            $part     = (array) $part;
            $operator = isset( $part['operator'] ) ? (string) $part['operator'] : '==';

            if ( isset( \OWA\Module\Base\Classes\ConstraintParts::EMPTY_TESTS[ $operator ] ) ) {

                $out[] = \OWA\Module\Base\Classes\ConstraintParts::nameOf( $part ) . \OWA\Module\Base\Classes\ConstraintParts::EMPTY_TESTS[ $operator ];
                continue;
            }

            if ( array_key_exists( 'fromParam', $part ) ) {

                $name  = (string) $part['fromParam'];
                $value = isset( $values[ $name ] ) ? $values[ $name ] : '';

            } else {

                $value = isset( $part['value'] ) ? $part['value'] : '';
            }

            $out[] = \OWA\Module\Base\Classes\ConstraintParts::nameOf( $part ) . $operator . self::escape( (string) $value );
        }

        return implode( ',', $out );
    }

    /**
     * Text as parts, or null when a clause has no operator after a name.
     *
     * Split as ResultSetManager reads it (clause()). `name==(not set)` is the
     * part `empty`, `name!=(not set)` the part `notEmpty`. `==` is left out,
     * as an author leaves it out. An empty clause -- between two commas, or
     * after the last -- is no part.
     *
     * @param  string $text
     * @return list<array{dimension: string, operator?: string, value?: string}>|null
     */
    public static function partsOf( $text ) {

        $parts = [];

        foreach ( explode( ',', (string) $text ) as $clause ) {

            if ( trim( $clause ) === '' ) {

                continue;
            }

            $c = self::clause( $clause );

            if ( $c === null ) {

                return null;
            }

            $part = [ 'dimension' => trim( $c['name'] ) ];
            $test = array_search( $c['operator'] . trim( $c['value'] ), \OWA\Module\Base\Classes\ConstraintParts::EMPTY_TESTS, true );

            if ( $test !== false ) {

                $part['operator'] = $test;

            } else {

                if ( $c['operator'] !== '==' ) {

                    $part['operator'] = $c['operator'];
                }

                $part['value'] = $c['value'];
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * One clause of the text as name, operator and value, or null when no
     * operator follows a name.
     *
     * At the first operator, in the order of ResultSetManager::
     * CONSTRAINT_OPERATORS, found after the clause's first character; the
     * value may hold one too. The value has escape()'s escapes read
     * back. The name and the value are as written.
     *
     * @param  string $clause
     * @return array{name: string, operator: string, value: string}|null
     */
    private static function clause( $clause ) {

        $clause = (string) $clause;

        foreach ( array_keys( \OWA\Module\Base\Classes\ResultSetManager::CONSTRAINT_OPERATORS ) as $operator ) {

            if ( strpos( $clause, $operator ) ) {

                list( $name, $value ) = explode( $operator, $clause, 2 );

                return [
                    'name'     => $name,
                    'operator' => $operator,
                    'value'    => self::unescape( $value ),
                ];
            }
        }

        return null;
    }

    /**
     * A value as filter text held it: each % as %25 and each comma as %2C.
     *
     * @param  string $value
     * @return string
     */
    private static function escape( $value ) {

        return str_replace( [ '%', ',' ], [ '%25', '%2C' ], (string) $value );
    }

    /**
     * A value with escape()'s escapes read back; any other % is the value's own.
     *
     * @param  string $value
     * @return string
     */
    private static function unescape( $value ) {

        return (string) preg_replace_callback( '/%(25|2C)/i', static function ( $m ) {

            return $m[1] === '25' ? '%' : ',';
        }, (string) $value );
    }
}
