<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * search_terms: the session's tag if there was one, else what the search
 * engine that referred the session put in its own query parameter.
 *
 * THE FIRST COMPUTE STEP, and a deliberately cheap one. Pulling a named
 * parameter out of a referring URL and percent-decoding it is a few lines of
 * PHP and not expressible in SQL at all -- MySQL has no URL decode -- and
 * here, unlike at ingest, a corrected engine list reaches history.
 *
 * ONCE PER SESSION. The terms are read from the session's first row, the one
 * that arrived from the engine, and stamped on every row of the session
 * (ComputeStep::SCOPE_SESSION), as the tag beside them is. A later page view's
 * referrer is the site's own page.
 *
 * THE ENGINE IS THE HOST'S LONGEST MATCHING SITE-LIST ENTRY (SiteLists), so
 * `live` does not match olive.example, and mail.google.com is webmail rather
 * than Google. An engine listed with several parameters (aol) gives the first
 * one the referrer carries.
 *
 * Few organic-search sessions carry a real term now that the major engines
 * encrypt search. The column is built for the mechanism, not the volume: the
 * shared candidate query, the side table, the fill-never-overwrite rule and
 * the cap.
 *
 * NO `(not provided)`, the literal v1 returns when a known engine withheld the
 * term. A sentinel that looks like an observation is what 2.11 refuses; where nothing was
 * collected the column is NULL and the renderer says so once, at the edge.
 */
class SearchTermsStep extends ComputeStep {

    /** The width of search_terms and acq_search_terms, in characters. */
    const MAX_LENGTH = 255;

    /** @var array<string, string>|null SiteLists::ranked(), loaded on first use */
    private $ranked = null;

    /** @var array<string, list<string>>|null engine domain => its query parameters, loaded on first use */
    private $params = null;

    public function reads() {

        return [ 'referer_host', 'referer_query', 'tagged_search_terms' ];
    }

    public function when() {

        /*
         * Selective in SQL, not in PHP. "Every referral with a query string"
         * would stream the partition through PHP, having moved the problem
         * rather than solved it.
         */
        return [
            [ 'tagged_search_terms', 'is null' ],
            [ 'referer_query', 'is not null' ],
            [ 'referer_host', 'is not null' ],
        ];
    }

    public function scope() {

        return self::SCOPE_SESSION;
    }

    public function sessionReads() {

        return [ 'tagged_search_terms' ];
    }

    public function fallback( Context $context ) {

        return $context->text( Context::SESSION . '.s_tagged_search_terms' );
    }

    public function compute( array $row ) {

        if ( $this->ranked === null ) {

            $this->ranked = SiteLists::ranked();
            $this->params = self::engineParams();
        }

        return self::fromReferrer(
            isset( $row['referer_host'] ) ? (string) $row['referer_host'] : '',
            isset( $row['referer_query'] ) ? (string) $row['referer_query'] : '',
            $this->ranked, $this->params );
    }

    /**
     * The terms a search engine put in its referring URL, or null.
     *
     * Also what ingest stores as a new visitor's acquisition terms when the
     * landing was not tagged with any (EventRawHandlers::writeVisitorAcquisition()).
     *
     * @param  string $host   the referring host
     * @param  string $query  the referring URL's query string
     * @param  array<string, string>|null       $ranked SiteLists::ranked()
     * @param  array<string, list<string>>|null $params engineParams()
     * @return string|null
     */
    public static function fromReferrer( $host, $query, $ranked = null, $params = null ) {

        $host  = (string) $host;
        $query = (string) $query;

        if ( $host === '' || $query === '' ) {

            return null;
        }

        $match = SiteLists::longestMatch( $host, $ranked );

        if ( $match === null || $match['list'] !== 'search' ) {

            return null;
        }

        $params = $params ?? self::engineParams();

        parse_str( $query, $values );

        foreach ( $params[ $match['entry'] ] ?? [] as $param ) {

            if ( ! isset( $values[ $param ] ) || ! is_string( $values[ $param ] ) ) {

                continue;
            }

            $terms = trim( strtolower( $values[ $param ] ) );

            if ( $terms !== '' ) {

                // Cut to the VARCHAR(255) both the cube and the visitor store hold it in.
                return mb_substr( (string) \OWA\Module\Base\Classes\V2Event::strip( $terms ), 0, self::MAX_LENGTH, 'UTF-8' );
            }
        }

        // A known engine that sent no term. v1 writes '(not provided)' here;
        // see the class note for why this does not.
        return null;
    }

    /**
     * Each search engine's query parameters, in the order the list gives them.
     *
     * @return array<string, list<string>> domain, lowercased => parameters
     */
    public static function engineParams() {

        $out = [];

        foreach ( (array) \OWA\Module\Base\Classes\TrackingEventHelpers::getSearchEngineList() as $engine ) {

            $domain = strtolower( trim( (string) ( $engine['domain'] ?? '' ) ) );
            $param  = (string) ( $engine['query_param'] ?? '' );

            if ( $domain !== '' && $param !== '' && ! in_array( $param, $out[ $domain ] ?? [], true ) ) {

                $out[ $domain ][] = $param;
            }
        }

        return $out;
    }
}
