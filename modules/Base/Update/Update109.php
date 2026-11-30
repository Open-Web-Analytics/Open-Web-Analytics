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
 * parts is left alone, so up() can run twice. down() writes each one back as
 * text (ConstraintParts::toText()), which is the string the editor wrote.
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

    public $schema_version = 109;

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

            $parts  = \OWA\Module\Base\Classes\ConstraintParts::fromText( $filter );
            $unread = $unread || $parts === null;

            return $parts;
        } );

        return $unread ? null : $converted;
    }

    /**
     * A definition with every filter that is parts made text. Pure.
     *
     * @param  array<string, mixed> $definition decoded
     * @return array<string, mixed>
     */
    public static function toText( array $definition ) {

        return self::mapFilters( $definition, static function ( $filter ) {

            return is_array( $filter ) ? \OWA\Module\Base\Classes\ConstraintParts::toText( $filter ) : $filter;
        } );
    }

    /**
     * The definition with $map applied to each filter it holds: settings,
     * each widget's, and a funnel's.
     *
     * @param  array<string, mixed> $definition
     * @param  callable(mixed): mixed $map
     * @return array<string, mixed>
     */
    private static function mapFilters( array $definition, callable $map ) {

        if ( isset( $definition['settings'] ) && is_array( $definition['settings'] )
             && array_key_exists( 'constraints', $definition['settings'] ) ) {

            $definition['settings']['constraints'] = $map( $definition['settings']['constraints'] );
        }

        if ( array_key_exists( 'constraints', $definition ) ) {

            $definition['constraints'] = $map( $definition['constraints'] );
        }

        foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {

            if ( is_array( $widget ) && array_key_exists( 'constraints', $widget ) ) {

                $definition['widgets'][ $i ]['constraints'] = $map( $widget['constraints'] );
            }
        }

        return $definition;
    }

    /**
     * A stored definition with its filters converted, in the encoding it was
     * stored in; the stored text itself when nothing changes, and null when
     * it cannot be converted.
     *
     * @param  string $stored  as the column holds it
     * @param  bool   $toParts up() or down()
     * @return string|null
     */
    public static function rewriteStored( $stored, $toParts ) {

        $stored  = (string) $stored;
        $decoded = html_entity_decode( $stored, ENT_QUOTES );
        $before  = json_decode( $decoded, true );

        if ( ! is_array( $before ) ) {

            return null;
        }

        $after = $toParts ? self::toParts( $before ) : self::toText( $before );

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
     * Convert every stored definition that has a filter.
     *
     * @param  bool $toParts
     * @return bool
     */
    private function rewriteAll( $toParts ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' )->getTableName();

        // Narrowed by text, decided by structure.
        $rows = (array) $db->get_results( sprintf( 'SELECT id, name, definition FROM %s WHERE definition LIKE ?', $table ),
            [ '%constraints%' ] );

        $rewritten = 0;

        foreach ( $rows as $row ) {

            $row    = (array) $row;
            $stored = (string) $row['definition'];
            $text   = self::rewriteStored( $stored, $toParts );

            if ( $text === null ) {

                $this->e->notice( sprintf( 'Custom report "%s" (%s): its definition or a filter in it cannot be read; left as it is.',
                    $row['name'], $row['id'] ) );

                continue;
            }

            if ( $text === $stored ) {

                continue;
            }

            if ( $db->query( sprintf( 'UPDATE %s SET definition = ? WHERE id = ?', $table ), [ $text, $row['id'] ] ) === false ) {

                $this->e->notice( sprintf( 'Rewriting the filters of custom report %s failed.', $row['id'] ) );

                return false;
            }

            $rewritten++;
        }

        if ( $rewritten ) {

            $this->e->notice( sprintf( 'Filters written as %s in %d saved %s.', $toParts ? 'parts' : 'text',
                $rewritten, \OWA\Core\Lib::plural( $rewritten, 'report', 'reports' ) ) );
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
        $table = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' )->getTableName();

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

        $before = $shipped;
        $before['settings']['constraints'] = $text;

        return [
            'parts' => \OWA\Module\Base\Classes\ReportOverrides::hashOf( $shipped ),
            'text'  => \OWA\Module\Base\Classes\ReportOverrides::hashOf( $before ),
        ];
    }
}
