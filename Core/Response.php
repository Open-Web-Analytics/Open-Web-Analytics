<?php

namespace OWA\Core;

/**
 * The HTTP response of this request: its status, headers and cookies, sent
 * together by emit(), once.
 *
 * Nothing else in OWA calls header(), http_response_code() or setcookie()
 * (tests/ResponseOwnsHeadersTest.php). Code sets what the response carries on
 * Response::current(); the entry point emits it right before it echoes the
 * body, and code that ends the request early emits before it exits. On a web
 * request, a response not emitted by then is emitted at shutdown.
 *
 * A response has a kind, a named set of headers (SETS):
 *
 *   page   a screen: index.php's and install.php's views
 *   json   the Ajax view and the REST views, v1 and v2
 *   pixel  log.php's 1x1 GIF
 *   plain  a request refused at boot (ServerRole::refuse())
 *
 * The view that renders the response chooses it (View::responseKind()); an
 * entry point names one for a response no view renders. A header set by name
 * replaces the kind's header of that name.
 *
 * Loaded by log.php and cli.php before OWA boots, so it uses no other OWA
 * class until emit() has something to log.
 */
class Response {

    const PAGE  = 'page';
    const JSON  = 'json';
    const PIXEL = 'pixel';
    const PLAIN = 'plain';

    /** Each kind's headers: name => value. */
    const SETS = [

        self::PAGE  => [
            // The admin and the reports, for whoever is signed in: no shared cache stores one user's page.
            'Cache-Control'           => 'private, no-store',
            // Framed by OWA's own pages only. The overlay launcher frames the tracked site, not the reverse.
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'X-Frame-Options'         => 'SAMEORIGIN',
        ],

        self::JSON  => [
            'Content-Type'           => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ],

        self::PIXEL => [
            'Content-Type'  => 'image/gif',
            'Cache-Control' => 'private, no-store',
        ],

        self::PLAIN => [
            'Content-Type'  => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ],
    ];

    /** @var Response|null this request's */
    private static $current = null;

    /** @var ResponseSender|null null: PHP's own functions */
    private $sender;

    /** @var int|null null: PHP's default, 200 */
    private $status = null;

    /** @var string|null one of SETS' keys */
    private $kind = null;

    /** @var list<array{0: string, 1: string}> name, value; in the order set */
    private $headers = [];

    /** @var list<array{name: string, value: string, options: array<string, mixed>}> in the order set */
    private $cookies = [];

    /** @var bool */
    private $emitted = false;

    /**
     * @param ResponseSender|null $sender where emit() sends; PHP's functions when null
     */
    public function __construct( $sender = null ) {

        $this->sender = $sender;
    }

    /**
     * This request's response.
     *
     * @return Response
     */
    public static function current() {

        if ( self::$current === null ) {

            self::$current = new self();

            /*
             * Whatever ends the request without emitting -- a fatal error, an
             * exit, a host that runs OWA inside its own page -- the response
             * is still sent, or its loss logged.
             */
            if ( PHP_SAPI !== 'cli' ) {

                register_shutdown_function( static function () {

                    self::current()->emit();
                } );
            }
        }

        return self::$current;
    }

    /**
     * Starts a new response for this process: what a test does before each
     * request it makes.
     *
     * @param  ResponseSender|null $sender
     * @return Response the new current()
     */
    public static function begin( $sender = null ) {

        self::$current = new self( $sender );

        return self::$current;
    }

    /**
     * The kind index.php answers an action with when no view names one: JSON
     * for an Ajax action (its name ends in Ajax), a page otherwise.
     *
     * @param  mixed $action the request's do
     * @return string
     */
    public static function kindForAction( $action ) {

        return is_string( $action ) && substr( $action, -4 ) === 'Ajax' ? self::JSON : self::PAGE;
    }

    // ------------------------------------------------------------------
    // Status
    // ------------------------------------------------------------------

    /**
     * @param  int $code
     * @return $this
     */
    public function setStatus( $code ) {

        $this->status = (int) $code;

        return $this;
    }

    /**
     * The status, 200 when none was set.
     *
     * @return int
     */
    public function status() {

        return $this->status ?? 200;
    }

    // ------------------------------------------------------------------
    // Kind
    // ------------------------------------------------------------------

    /**
     * @param  string $kind one of SETS' keys
     * @return $this
     */
    public function setKind( $kind ) {

        if ( ! isset( self::SETS[ $kind ] ) ) {

            throw new \InvalidArgumentException( sprintf( 'No response kind "%s".', $kind ) );
        }

        $this->kind = $kind;

        return $this;
    }

    /**
     * @return string|null
     */
    public function kind() {

        return $this->kind;
    }

    // ------------------------------------------------------------------
    // Headers
    // ------------------------------------------------------------------

    /**
     * Sets a header, replacing every earlier one of that name, the kind's included.
     *
     * @param  string $name
     * @param  string $value
     * @return $this
     */
    public function setHeader( $name, $value ) {

        $this->removeHeader( $name );
        $this->headers[] = [ self::headerName( $name ), self::headerValue( $value ) ];

        return $this;
    }

    /**
     * Adds a header beside any of that name: a second Vary value.
     *
     * @param  string $name
     * @param  string $value
     * @return $this
     */
    public function addHeader( $name, $value ) {

        $this->headers[] = [ self::headerName( $name ), self::headerValue( $value ) ];

        return $this;
    }

    /**
     * Removes every header set by that name. The kind's stays.
     *
     * @param  string $name
     * @return $this
     */
    public function removeHeader( $name ) {

        $name          = strtolower( self::headerName( $name ) );
        $this->headers = array_values( array_filter( $this->headers, static function ( $h ) use ( $name ) {

            return strtolower( $h[0] ) !== $name;
        } ) );

        return $this;
    }

    /**
     * The 405's Allow header.
     *
     * @param  list<string> $methods
     * @return $this
     */
    public function allow( array $methods ) {

        return $this->setHeader( 'Allow', implode( ', ', $methods ) );
    }

    /**
     * A 302 to $url. The caller resolves the URL (Lib::redirectBrowser()).
     *
     * @param  string $url
     * @return $this
     */
    public function redirect( $url ) {

        $this->setHeader( 'Location', (string) $url );

        return $this->setStatus( 302 );
    }

    /**
     * The values of a header, as emit() sends them; empty when it has none.
     *
     * @param  string $name
     * @return list<string>
     */
    public function headerValues( $name ) {

        $name   = strtolower( $name );
        $values = [];

        foreach ( $this->headerPairs() as [ $n, $v ] ) {

            if ( strtolower( $n ) === $name ) {

                $values[] = $v;
            }
        }

        return $values;
    }

    /**
     * Every header line emit() sends, the kind's first.
     *
     * @return list<string> "Name: value"
     */
    public function headers() {

        return array_map( static function ( $h ) {

            return $h[0] . ': ' . $h[1];
        }, $this->headerPairs() );
    }

    // ------------------------------------------------------------------
    // Cookies
    // ------------------------------------------------------------------

    /**
     * A Set-Cookie, as setcookie() takes it. Every call is its own header: the
     * same name may be set twice, for two domains.
     *
     * @param  string               $name
     * @param  string|false         $value false or '' deletes it
     * @param  array<string, mixed> $options setcookie()'s: expires, path, domain, secure, httponly, samesite
     * @return $this
     */
    public function setCookie( $name, $value, array $options = [] ) {

        $this->cookies[] = [ 'name' => (string) $name, 'value' => (string) $value, 'options' => $options ];

        return $this;
    }

    /**
     * @return list<array{name: string, value: string, options: array<string, mixed>}>
     */
    public function cookies() {

        return $this->cookies;
    }

    // ------------------------------------------------------------------
    // A request handed to another controller
    // ------------------------------------------------------------------

    /**
     * Drops the status and every header set by name, before a controller
     * hands the request to another (Controller::forwardTo()). The kind and
     * the cookies stay.
     *
     * @return $this
     */
    public function resetToBaseline() {

        $this->status  = null;
        $this->headers = [];

        return $this;
    }

    // ------------------------------------------------------------------
    // Sending
    // ------------------------------------------------------------------

    /**
     * Sends the status, the headers and the cookies, the first time it is
     * called; later calls send nothing. When output has already started,
     * nothing can be sent: the error log names what was lost and where the
     * output began.
     *
     * @return bool whether this call sent the response
     */
    public function emit() {

        if ( $this->emitted ) {

            return false;
        }

        $this->emitted = true;

        $started = $this->outputStartedAt();

        if ( $started !== null ) {

            $lost = $this->describe();

            if ( $lost !== '' ) {

                $this->log( sprintf( 'The response was not sent, because output started at %s. Lost: %s.', $started, $lost ) );
            }

            return false;
        }

        if ( $this->status !== null ) {

            $this->send( 'status', $this->status );
        }

        $seen = [];

        foreach ( $this->headerPairs() as [ $name, $value ] ) {

            $key = strtolower( $name );
            $this->send( 'header', $name . ': ' . $value, ! isset( $seen[ $key ] ) );
            $seen[ $key ] = true;
        }

        foreach ( $this->cookies as $c ) {

            $this->send( 'cookie', $c['name'], $c['value'], $c['options'] );
        }

        return true;
    }

    /**
     * @return bool
     */
    public function emitted() {

        return $this->emitted;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function headerPairs() {

        $named = [];

        foreach ( $this->headers as [ $name ] ) {

            $named[ strtolower( $name ) ] = true;
        }

        $pairs = [];

        foreach ( $this->kind !== null ? self::SETS[ $this->kind ] : [] as $name => $value ) {

            if ( ! isset( $named[ strtolower( $name ) ] ) ) {

                $pairs[] = [ $name, $value ];
            }
        }

        return array_merge( $pairs, $this->headers );
    }

    /**
     * What emit() would send, for the log: the status, header names and cookie names.
     *
     * @return string
     */
    private function describe() {

        $parts = [];

        if ( $this->status !== null ) {

            $parts[] = 'status ' . $this->status;
        }

        $names = array_values( array_unique( array_map( static function ( $h ) {

            return $h[0];
        }, $this->headerPairs() ) ) );

        if ( $names ) {

            $parts[] = 'headers ' . implode( ', ', $names );
        }

        if ( $this->cookies ) {

            $parts[] = 'cookies ' . implode( ', ', array_column( $this->cookies, 'name' ) );
        }

        return implode( '; ', $parts );
    }

    /**
     * @return string|null
     */
    private function outputStartedAt() {

        if ( $this->sender !== null ) {

            return $this->sender->outputStartedAt();
        }

        return headers_sent( $file, $line ) ? ( $file !== '' ? $file . ':' . $line : 'an unknown place' ) : null;
    }

    /**
     * @param  string $what status, header or cookie
     * @param  mixed  ...$args
     * @return void
     */
    private function send( $what, ...$args ) {

        if ( $this->sender !== null ) {

            $this->sender->$what( ...$args );

            return;
        }

        switch ( $what ) {

            case 'status':

                http_response_code( $args[0] );
                break;

            case 'header':

                header( $args[0], $args[1] );
                break;

            case 'cookie':

                setcookie( $args[0], $args[1], $args[2] );
                break;
        }
    }

    /**
     * @param  string $message
     * @return void
     */
    private function log( $message ) {

        if ( $this->sender !== null ) {

            $this->sender->log( $message );

            return;
        }

        if ( class_exists( CoreAPI::class, false ) ) {

            CoreAPI::error( $message );

            return;
        }

        error_log( 'OWA: ' . $message );
    }

    /**
     * @param  string $name
     * @return string
     */
    private static function headerName( $name ) {

        return trim( str_replace( [ "\r", "\n", ':' ], '', (string) $name ) );
    }

    /**
     * One line: a CR or LF would end the header.
     *
     * @param  string $value
     * @return string
     */
    private static function headerValue( $value ) {

        return trim( str_replace( [ "\r", "\n" ], ' ', (string) $value ) );
    }
}
