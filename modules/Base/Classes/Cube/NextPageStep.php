<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * next_page_path: the page viewed after this one in its session, or (exit) on
 * the session's last page view once the session has closed.
 *
 * Every event carries the value of the page it happened on, as
 * previous_page_path does: a click on the session's last page has (exit), so
 * the links a session left by are a filter on it (Next Page Path = (exit), by
 * Click Target). An event before the session's first page view has none.
 *
 * The session's newest page stays NULL while the session is open -- the next
 * page may still come -- and a later rebuild settles it, the rule is_exit
 * follows. "Closed" is read the same way, off the session's newest arrival.
 */
class NextPageStep extends Step {

    /** What a closed session's last page view had after it. */
    const EXIT = '(exit)';

    public function requires() {

        return [ Context::SESSION, Context::PAGES ];
    }

    public function execute( Context $context ) {

        return sprintf( 'CASE WHEN %1$s.pg_key IS NOT NULL THEN'
                      . ' CASE WHEN %1$s.has_next = 1 THEN %1$s.next_path'
                      . ' WHEN %2$s.session_last_ts < %3$d THEN %4$s END END',
            Context::PAGES, Context::SESSION, $context->closed_before,
            $context->literal( self::EXIT ) );
    }
}
