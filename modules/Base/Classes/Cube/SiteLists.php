<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The site lists attribution is classified by, as SQL tests and in PHP.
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
     * The list $value is on, or null: the PHP form of classify().
     *
     * @param  string|null $value
     * @return string|null a key of FILES
     */
    public static function listOf( $value ) {

        $match = self::longestMatch( $value );

        return $match === null ? null : $match['list'];
    }

    /**
     * The list $value, an already-lowercased SQL expression, is on, as SQL: a
     * key of FILES, or '' when it is on none.
     *
     * One CASE over every entry, longest first, so the first entry that
     * matches is the longest. `.value.` LIKE `%.entry.%` is the whole-label
     * test in one comparison.
     *
     * @param  string  $value
     * @param  Context $context
     * @return string  SQL
     */
    public static function classify( $value, Context $context ) {

        $whens = [];

        foreach ( self::ranked() as $entry => $list ) {

            $whens[] = sprintf( "WHEN CONCAT('.', %s, '.') LIKE %s THEN %s",
                $value,
                $context->literal( '%.' . addcslashes( (string) $entry, '\\%_' ) . '.%' ),
                $context->literal( $list ) );
        }

        return $whens ? 'CASE ' . implode( ' ', $whens ) . " ELSE '' END" : "''";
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

        return sprintf( '(%s = %s)', self::classify( $value, $context ), $context->literal( $list ) );
    }
}
