<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The site lists attribution is classified by.
 *
 *   search     conf/searchengines.php   medium organic; Organic / Paid Search
 *   social     conf/socialnetworks.php  Organic / Paid Social
 *   ai         conf/aiassistants.php    medium ai-agent; AI Agent
 *   video      conf/videosites.php      Organic / Paid Video
 *   shopping   conf/shoppingsites.php   Organic / Paid Shopping
 *   webmail    conf/webmailsites.php    no medium or channel of its own: referral
 *
 * An entry matches as WHOLE LABELS of the value: `google` matches
 * www.google.com and a tagged utm_source=google, `t.co` matches t.co and
 * x.t.co. Substring containment, which the build used before, also matched
 * `t.co` inside microsoft.com, so every Microsoft referral read as social.
 *
 * A VALUE IS ON ONE LIST AT MOST: the list of the LONGEST entry that matches
 * it, across every list. gemini.google.com is ai and mail.google.com webmail,
 * although both match search's `google`; an exact host is the longest match
 * there can be, so it always wins. Ties in length go to the entry that sorts
 * first, so the answer does not depend on the order of the lists or of their
 * entries. An entry on two lists is the first list's, in FILES order;
 * SiteListsTest refuses one in the shipped lists.
 *
 * CLASSIFIED IN PHP, LOOKED UP IN SQL. A build collects the distinct values
 * its steps test, classifies each once with longestMatch(), and writes the
 * ones on a list to a working table (Builder::writeLists()). A step's SQL
 * reads a value's list from that table by key (lookup()), so a row costs
 * one key lookup per test rather than a comparison per entry.
 */
class SiteLists {

    const FILES = [
        'search'   => [ 'searchengines.php', 'tracking.search_engine_registry' ],
        'social'   => [ 'socialnetworks.php', 'tracking.social_network_registry' ],
        'ai'       => [ 'aiassistants.php', 'tracking.ai_assistant_registry' ],
        'video'    => [ 'videosites.php', 'tracking.video_site_registry' ],
        'shopping' => [ 'shoppingsites.php', 'tracking.shopping_site_registry' ],
        'webmail'  => [ 'webmailsites.php', 'tracking.webmail_site_registry' ],
    ];

    /** The lists table's key: a value as the step's SQL spells it. */
    const VALUE_COLUMN = 'sl_value';

    /**
     * The lists table's other column: the value's list, a key of FILES.
     *
     * Both prefixed, because the lookup is a subquery inside a statement over
     * the cube, which has a column called value.
     */
    const LIST_COLUMN = 'sl_list';

    /**
     * A list's entries, lowercased, without duplicates.
     *
     * @param  string $list a key of FILES
     * @return string[]
     */
    public static function entries( $list ) {

        if ( ! isset( self::FILES[ $list ] ) ) {

            throw new \InvalidArgumentException( sprintf( 'no site list "%s"', $list ) );
        }

        $out = [];

        foreach ( (array) \OWA\Core\CoreAPI::loadConf( self::FILES[ $list ][0], self::FILES[ $list ][1] ) as $entry ) {

            $domain = strtolower( trim( (string) ( is_array( $entry ) ? ( $entry['domain'] ?? '' ) : $entry ) ) );

            if ( $domain !== '' ) {

                $out[ $domain ] = true;
            }
        }

        return array_keys( $out );
    }

    /**
     * Every list's entries, longest first, then in byte order: entry => list.
     *
     * @return array<string, string>
     */
    public static function ranked() {

        $out = [];

        foreach ( array_keys( self::FILES ) as $list ) {

            foreach ( self::entries( $list ) as $entry ) {

                if ( ! isset( $out[ $entry ] ) ) {

                    $out[ $entry ] = $list;
                }
            }
        }

        uksort( $out, static function ( $a, $b ) {

            return strlen( (string) $b ) <=> strlen( (string) $a ) ?: strcmp( (string) $a, (string) $b );
        } );

        return $out;
    }

    /**
     * Whether $entry matches $value as whole labels.
     *
     * @param  string $value lowercased
     * @param  string $entry
     * @return bool
     */
    public static function labelsMatch( $value, $entry ) {

        return $value !== '' && strpos( '.' . $value . '.', '.' . $entry . '.' ) !== false;
    }

    /**
     * The longest entry matching $value, and its list, or null.
     *
     * @param  string|null $value  a host or a tagged source
     * @param  array<string, string>|null $ranked  ranked(), for a caller that asks many times
     * @return array{entry: string, list: string}|null
     */
    public static function longestMatch( $value, $ranked = null ) {

        $value = strtolower( trim( (string) $value ) );

        if ( $value === '' ) {

            return null;
        }

        foreach ( $ranked ?? self::ranked() as $entry => $list ) {

            if ( self::labelsMatch( $value, (string) $entry ) ) {

                return [ 'entry' => (string) $entry, 'list' => $list ];
            }
        }

        return null;
    }

    /**
     * The list $value is on, or null.
     *
     * @param  string|null $value
     * @return string|null a key of FILES
     */
    public static function listOf( $value ) {

        $match = self::longestMatch( $value );

        return $match === null ? null : $match['list'];
    }

    /**
     * The values on a list, of those given: value => its list.
     *
     * What a build writes to its lists table. A value on no list is left
     * out, and reads as '' (lookup()).
     *
     * @param  iterable<mixed> $values
     * @param  array<string, string>|null $ranked  ranked(), for a caller that asks many times
     * @return array<string, string>
     */
    public static function listsOf( $values, $ranked = null ) {

        $ranked = $ranked ?? self::ranked();
        $out    = [];

        foreach ( $values as $value ) {

            $match = self::longestMatch( (string) $value, $ranked );

            if ( $match !== null ) {

                $out[ (string) $value ] = $match['list'];
            }
        }

        return $out;
    }

    /**
     * The list $value, an SQL expression, is on, as SQL: a key of FILES, or
     * '' when it is on none.
     *
     * A key lookup in the build's lists table, which holds $value's values
     * only if the build collected them first. So the expression is recorded
     * on the context, and the builder refuses a build that uses one it does
     * not collect (Builder::collectedLists()).
     *
     * @param  string  $value
     * @param  Context $context
     * @return string  SQL
     */
    public static function lookup( $value, Context $context ) {

        if ( $context->lists === '' ) {

            throw new \RuntimeException( 'a site list lookup needs the build\'s lists table' );
        }

        $context->listed[ (string) $value ] = true;

        return sprintf( "COALESCE((SELECT sl.%s FROM %s sl WHERE sl.%s = %s), '')",
            self::LIST_COLUMN, $context->lists, self::VALUE_COLUMN, $value );
    }

    /**
     * A test that $value, an already-lowercased SQL expression, is on $list.
     *
     * @param  string  $value
     * @param  string  $list
     * @param  Context $context
     * @return string  a parenthesised boolean
     */
    public static function matches( $value, $list, Context $context ) {

        if ( ! isset( self::FILES[ $list ] ) ) {

            throw new \InvalidArgumentException( sprintf( 'no site list "%s"', $list ) );
        }

        return sprintf( '(%s = %s)', self::lookup( $value, $context ), $context->literal( $list ) );
    }
}
