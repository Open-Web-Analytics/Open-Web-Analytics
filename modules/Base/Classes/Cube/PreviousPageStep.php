<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * previous_page_path: the page viewed before this one in its session, or
 * (entrance) on the session's first page view.
 *
 * Every event carries the value of the page it happened on, as page_depth
 * carries its depth: a search term sent from /search after /pricing has
 * /pricing, so the terms searched from a page are a filter on it. An event
 * before the session's first page view has none.
 *
 * Final as soon as the page view is built: an earlier page view cannot arrive
 * later and change it, except as a late beacon that a rebuild puts in place.
 */
class PreviousPageStep extends Step {

    /** What a session's first page view had before it. */
    const ENTRANCE = '(entrance)';

    public function requires() {

        return [ Context::SESSION, Context::PAGES ];
    }

    public function execute( Context $context ) {

        return sprintf( 'CASE WHEN %1$s.pg_key IS NOT NULL THEN'
                      . ' CASE WHEN %1$s.has_prev = 1 THEN %1$s.prev_path ELSE %2$s END END',
            Context::PAGES, $context->literal( self::ENTRANCE ) );
    }
}
