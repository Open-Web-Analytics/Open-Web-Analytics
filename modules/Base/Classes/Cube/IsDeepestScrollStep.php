<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * is_deepest_scroll: 1 on the deepest scroll of each page view, 0 on every
 * other row.
 *
 * A page view can send more than one scroll event -- again, deeper, when a
 * hidden page is shown and scrolled further -- so counting scroll events would
 * count it at two depths. Counted under this flag, each page view that
 * scrolled counts once, at the deepest threshold it reached (the Scroll Depth
 * report). Ranked in Builder::scrollsRaw().
 *
 * NOT TERMINAL. A deeper scroll arriving later moves the flag, and the next
 * rebuild settles it.
 */
class IsDeepestScrollStep extends Step {

    public function requires() {

        return [ Context::SCROLLS ];
    }

    public function execute( Context $context ) {

        return sprintf( 'CASE WHEN %s.sc_rank = 1 THEN 1 ELSE 0 END', Context::SCROLLS );
    }
}
