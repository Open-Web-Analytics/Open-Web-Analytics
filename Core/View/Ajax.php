<?php
namespace OWA\Core\View;

/**
 * The response of a Controller\Ajax endpoint and of a Controller\Rest\V2
 * route: { "data": <payload or null>, "error": <message or null> }.
 */
class Ajax extends \OWA\Core\View {

    /**
     * @return void
     */
    public function render() {

        $this->t->set_template( 'wrapper_blank.php' );
        $this->body->set_template( 'json.php' );

        $this->body->set( 'json', json_encode( [
            'data'  => $this->data['ajax_data'] ?? null,
            'error' => $this->get( 'ajax_error' ) ?: null,
        ] ) );

        if ( ! headers_sent() ) {

            header( 'Content-Type: application/json; charset=utf-8' );
            header( 'X-Content-Type-Options: nosniff' );
            header( 'Cache-Control: private, no-store' );
        }
    }
}
