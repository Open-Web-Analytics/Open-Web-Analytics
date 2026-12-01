<?php
namespace OWA\Core;

/**
 * OWA Request Params
 */

// Request values are set as undeclared properties; this attribute is PHP 8.2's
// supported way to allow it.
#[\AllowDynamicProperties]
class RequestContainer {

    /** @var list<string>|null the CLI's argv; null on a web request */
    public $cli_args;

    /**
     * The request's params by their un-namespaced names.
     *
     * Keyed by name; PHP turns a numeric name into an int key.
     *
     * @var array<mixed> a string, or an array PHP decoded; setParam() stores anything
     */
    public $owa_params = [];

    /** @var array<list<string>> name => each value a cookie of that name carried */
    public $cookies = [];

    /** @var array<list<string>> the cookies in OWA's namespace, the prefix removed */
    public $owa_cookies = [];

    /** @var array<mixed> the PHP session's values */
    public $session = [];

    /** @var array<mixed> the request's params, cleaned, as named on the request */
    public $request = [];

    /** @var array<mixed>|null the request's server variables */
    public $server;

    /** @var string */
    public $guid;

    /** @var \OWA\Module\Base\Classes\State */
    public $state;

    /** @var string REQUEST_METHOD, 'cli', or '' */
    public $request_type = '';

    /** @var int the edge receipt in seconds */
    public $timestamp;

    /**
     * The same instant as $timestamp, in microseconds.
     *
     * Stamped from one microtime() reading alongside it so the two cannot
     * disagree -- calling time() and microtime() separately can straddle a
     * second boundary, which would put an event in one second and its
     * microsecond stamp in the next.
     *
     * @var int
     */
    public $timestamp_usec;

    /** @var string|null null on a CLI request */
    public $current_url;

    /** The largest JSON request body read, in bytes. */
    const JSON_BODY_MAX_BYTES = 1048576;

    /** The methods whose body is read. */
    const BODY_METHODS = [ 'POST', 'PUT', 'PATCH', 'DELETE' ];

    /** jsonBodyProblem(): the body is not JSON. */
    const BODY_MALFORMED = 'malformed';

    /** jsonBodyProblem(): the body is JSON, but not an object. */
    const BODY_NOT_OBJECT = 'not_object';

    /** jsonBodyProblem(): the body is longer than JSON_BODY_MAX_BYTES. */
    const BODY_TOO_LARGE = 'too_large';

    /**
     * Why a JSON body was not read: a BODY_ constant. Null when it was read,
     * or when the request has none.
     *
     * @var string|null
     */
    protected $json_body_problem = null;

    /**
     * Constructor
     *
     */
    public function __construct() {

        /*
         * EDGE RECEIPT. One reading, taken once, for the life of this request.
         *
         * v2 derives an event id from (site, visitor, session, ts, name) and
         * has no counter to fall back on, so two events of one session collide
         * exactly when they share a ts. At second resolution that is reachable
         * -- a page view and the click that follows it inside the same second.
         * At microsecond resolution it is not. So the RESOLUTION here is not a
         * nicety about ordering; it is what makes the id unique.
         *
         * Taken here rather than at write time on purpose: an event queued to
         * disk and drained minutes later must keep the instant it ARRIVED, or
         * the drain would restamp it and a redelivery would derive a different
         * id and fail to collapse.
         */
        $now = microtime( true );

        $this->timestamp      = (int) $now;
        $this->timestamp_usec = (int) round( $now * 1000000 );

        $this->guid = \OWA\Core\Lib::randomId();

        // php's server variables
        $this->server = $_SERVER;
      
        // setup cookies
        $this->cookies = [];

        // look for access to the raw HTTP cookie string. This is needed becuause OWA can set settings cookies
        // with the same name under different subdomains. Multiple cookies with the same name are not
        // available under $_COOKIE. Therefor OWA's cookie conainter must be an array of arrays.
        if ( isset( $_SERVER['HTTP_COOKIE'] ) && strpos( $_SERVER['HTTP_COOKIE'], ';') ) {

            $raw_cookie_array = explode(';', $_SERVER['HTTP_COOKIE']);

            foreach($raw_cookie_array as $raw_cookie ) {

                $nvp = explode( '=', trim( $raw_cookie ) );
                $this->cookies[ $nvp[0] ][] = urldecode($nvp[1]);
            }

        } else {
            // just use the normal cookie global
            if ( $_COOKIE ) {

                foreach ($_COOKIE as $n => $v) {
                    // hack against other frameworks sanitizing cookie data and blowing away our '>' delimiter
                    // this should be removed once all cookies are using json format.
                    if (strpos($v, '&gt;')) {
                        $v = str_replace("&gt;", ">", $v);
                    }

                    // $this->cookies, not a local: a request whose Cookie header holds a
                    // SINGLE cookie reaches only this branch, since the raw-header path above
                    // requires a ';'.
                    $this->cookies[ $n ][] = $v;
                }
            }
        }

        // populate owa_cookie container with just the cookies that have the owa namespace.
        $this->owa_cookies = \OWA\Core\Lib::stripParams( $this->cookies, \OWA\Core\CoreAPI::NS );


        // session
        if (!empty($_SESSION)) {
            $this->session = $_SESSION;
        }

        /* STATE CONTAINER */

        // state
        $this->state = new \OWA\Module\Base\Classes\State();
        // merges session
        if (!empty($this->session)) {
            $this->state->addStores(\OWA\Core\Lib::stripParams($this->session, \OWA\Core\CoreAPI::NS));
        }

        // merges cookies
        foreach ( $this->owa_cookies as $k => $owa_cookie ) {

            $this->state->setInitialState( $k, $owa_cookie );
        }

        // create request params and type
        $params = [];
        if ( array_key_exists('REQUEST_METHOD', $_SERVER) ) {

                $this->request_type = $_SERVER['REQUEST_METHOD'];

            if ( in_array( $_SERVER['REQUEST_METHOD'], self::BODY_METHODS, true ) && $this->getMediaType() === 'application/json' ) {

                // The body's values win over the query string's, as a form's do.
                $params = array_merge( $_GET, $this->readJsonBody() );

            } else if ( in_array( $_SERVER['REQUEST_METHOD'], [ 'PUT', 'PATCH', 'DELETE' ], true ) ) {

                parse_str( trim( $this->readBody( -1 ) ), $post_vars );
                $params = array_merge( $_GET, $post_vars);

            } else if ( $_SERVER['REQUEST_METHOD'] === 'GET' || $_SERVER['REQUEST_METHOD'] === 'HEAD' ) {

                // HEAD is a GET without the body.
                $params = $_GET;
                
            } else if ( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
                
                // merge in POST vars. GET and POST can occure on the same request.
                $params = array_merge( $_GET, $_POST);
            }
            
            $this->current_url = \OWA\Core\Lib::get_current_url();
            
            // Names only. The values include whatever a form posted, a
            // password among them, and this is written to a file.
            \OWA\Core\CoreAPI::debug( 'Request params: ' . implode( ', ', array_keys( (array) $params ) ) );
            
        } else {
            
            // CLI Request
            if (array_key_exists( 'argv', $_SERVER ) ) {
                
                $this->cli_args = $_SERVER['argv'];

                // parse arguments into key value pairs
                for ( $i=1; $i < count( $this->cli_args ); $i++ ) {
                    
                    $it = explode( "=", $this->cli_args[$i] );
    
                    if ( isset( $it[1] ) ) {
                        
                        $params[ $it[0] ] = $it[1];
                    
                    } else {
                           
                        $params[ $it[0] ] = '';
                    }
                }
    
                $this->request_type = 'cli';
            }
        }
        
        // Clean Input arrays
        if ( $params ) {

            if ( ! \OWA\Core\CoreAPI::getSetting('base', 'tracking_mode') ) {

                $params = \OWA\Module\Base\Classes\Sanitize::cleanInput( $params, [ 'remove_html' => true, 'escape_html' => false ] );

            }
            if ( is_array( $params ) && ! empty( $params ) ) {

                $this->request = $params;
            }
        }

        $ns = \OWA\Core\CoreAPI::NS;

        // strip action and do params of nasty include exploits.
        //
        // Both spellings are filtered. These two params choose which controller
        // runs, so the un-namespaced forms have to be sanitized the moment they
        // become readable -- filtering only the prefixed spelling would leave
        // the bare one an unfiltered path into the same dispatch.
        foreach ( [ $ns . 'action', $ns . 'do', 'action', 'do' ] as $exploitable ) {

            if ( array_key_exists( $exploitable, $this->request ) ) {

                $this->request[ $exploitable ] =
                    \OWA\Core\Lib::fileInclusionFilter( $this->request[ $exploitable ] );
            }
        }

        /*
         * Resolve every param to its un-namespaced name.
         *
         * OWA emits its own admin and reporting URLs without the prefix, but every
         * bookmark, saved report link and third-party API caller in existence
         * still spells them 'owa_do=...'.
         * Both are read. Where the two spellings of the SAME name collide, the
         * namespaced value wins: it is the older contract, so a stray bare param
         * can never displace one a caller deliberately namespaced.
         *
         * ORDER IS LOAD-BEARING, so this walks $this->request once rather than
         * merging two arrays. 'action' is rekeyed to 'do' immediately below
         * (see the reserved_words setting), which means a request carrying both
         * -- every admin form POST does: 'do' in the query string, 'action' in
         * the form body -- resolves to whichever sits LATER in the array. Any
         * regrouping silently changes which controller runs. Building both
         * spellings into one pass keeps each param in the position it arrived
         * in.
         *
         * Bare names are always read: OWA owns the whole query string of every
         * entry point, as embedding OWA in another application's request is not
         * supported. Cookies and the session are still read prefixed-only
         * (stripParams()).
         */
        $ns_len = strlen( $ns );

        $from_ns      = [];

        $this->owa_params = [];

        foreach ( $this->request as $n => $v ) {

            $n = (string) $n;

            if ( strpos( $n, $ns ) === 0 ) {

                $name = substr( $n, $ns_len );

                // a param named exactly the namespace has no name left
                if ( $name === '' ) {
                    continue;
                }

                // overwriting in place keeps the position of whichever
                // spelling arrived first
                $this->owa_params[ $name ] = $v;
                $from_ns[ $name ] = true;

                continue;
            }

            // the namespaced spelling of this name already supplied the value
            if ( isset( $from_ns[ $n ] ) ) {
                continue;
            }

            $this->owa_params[ $n ] = $v;
        }

        // translate certain request variables that are reserved in javascript
        $this->owa_params = \OWA\Core\Lib::rekeyArray($this->owa_params, array_flip(\OWA\Core\CoreAPI::getSetting('base', 'reserved_words')));
    }

    /**
     * The request's Content-Type without its parameters, in lower case: ''
     * when it has none.
     *
     * @return string
     */
    public function getMediaType() {

        $type = (string) ( $this->getServerParam( 'CONTENT_TYPE' ) ?: $this->getServerParam( 'HTTP_CONTENT_TYPE' ) );

        return strtolower( trim( explode( ';', $type )[0] ) );
    }

    /**
     * Why the JSON body was not read (BODY_MALFORMED, BODY_NOT_OBJECT,
     * BODY_TOO_LARGE); null when it was, or when there is none. Its params
     * are then the query string's alone. Controller\Rest\V2 and
     * Controller\Ajax refuse such a request (JsonEnvelope).
     *
     * @return string|null
     */
    public function jsonBodyProblem() {

        return $this->json_body_problem;
    }

    /**
     * The request body: at most $max bytes and one more, so a longer body can
     * be told from one exactly $max long. -1 reads it all.
     *
     * @param  int $max
     * @return string
     */
    protected function readBody( $max ) {

        $body = $max < 0
            ? file_get_contents( 'php://input' )
            : file_get_contents( 'php://input', false, null, 0, $max + 1 );

        return is_string( $body ) ? $body : '';
    }

    /**
     * The params of a JSON body, as decodeJsonBody() gives them. A body that
     * is refused gives none, and jsonBodyProblem() says why.
     *
     * @return array<mixed>
     */
    protected function readJsonBody() {

        $length = $this->getServerParam( 'CONTENT_LENGTH' );

        if ( is_numeric( $length ) && (int) $length > self::JSON_BODY_MAX_BYTES ) {

            $this->json_body_problem = self::BODY_TOO_LARGE;

            return [];
        }

        $decoded = self::decodeJsonBody( $this->readBody( self::JSON_BODY_MAX_BYTES ) );

        $this->json_body_problem = $decoded['problem'];

        return $decoded['params'];
    }

    /**
     * A JSON request body as request params.
     *
     * The body is an object; an empty body is one with no members. Its
     * values arrive as a form's would, so a controller reads the same values
     * from either: a string as it is, a number as its digits, true as '1'
     * and false as '0'. A null member is not given. An array or an object is
     * an array of such values.
     *
     * @param  string $raw
     * @return array{params: array<mixed>, problem: string|null} problem is a BODY_ constant
     */
    public static function decodeJsonBody( $raw ) {

        $raw = (string) $raw;

        if ( strlen( $raw ) > self::JSON_BODY_MAX_BYTES ) {

            return [ 'params' => [], 'problem' => self::BODY_TOO_LARGE ];
        }

        if ( trim( $raw ) === '' ) {

            return [ 'params' => [], 'problem' => null ];
        }

        $decoded = json_decode( $raw, true, 64, JSON_BIGINT_AS_STRING );

        if ( json_last_error() !== JSON_ERROR_NONE ) {

            return [ 'params' => [], 'problem' => self::BODY_MALFORMED ];
        }

        // [] and {} both decode to an empty array; only an object starts with {.
        if ( ! is_array( $decoded ) || ltrim( $raw )[0] !== '{' ) {

            return [ 'params' => [], 'problem' => self::BODY_NOT_OBJECT ];
        }

        return [ 'params' => self::formValues( $decoded ), 'problem' => null ];
    }

    /**
     * @param  array<mixed> $values decoded JSON
     * @return array<mixed>
     */
    private static function formValues( array $values ) {

        $out = [];

        foreach ( $values as $k => $v ) {

            if ( $v === null ) {

                continue;
            }

            if ( is_array( $v ) ) {

                $out[ $k ] = self::formValues( $v );

            } elseif ( is_bool( $v ) ) {

                $out[ $k ] = $v ? '1' : '0';

            } else {

                $out[ $k ] = (string) $v;
            }
        }

        return $out;
    }

    /**
     * @param  string $name
     * @return mixed  as owa_params holds it; false when absent
     */
    public function getParam($name) {

        if (array_key_exists($name, $this->owa_params)) {
            return $this->owa_params[$name];
        } else {
            return false;
        }

    }

    /**
     * @param  string $name
     * @param  mixed  $value any type a caller stores
     * @return true
     */
    public function setParam($name, $value) {

        $this->owa_params[$name] = $value;
        return true;
    }

    /**
     * @param  string $name
     * @return mixed  as the request carried it; false when absent
     */
    public function getRequestParam($name) {

        if (array_key_exists($name, $this->request)) {
            return $this->request[$name];
        } else {
            return false;
        }
    }

    /**
     * @return array<mixed>
     */
    public function getAllOwaParams() {

        return $this->owa_params;
    }

    /**
     * @param  array<mixed> $params name => value; each replaces the one held
     * @return void
     */
    public function mergeParams($params) {

        $this->owa_params = array_merge($this->owa_params, $params);
        return;
    }

    /**
     * @param  string $name
     * @return mixed  as $_SERVER holds it; false when absent
     */
    public function getServerParam($name) {

        // Null on a request built without $_SERVER, as a CLI one can be.
        if (is_array($this->server) && array_key_exists($name, $this->server)) {
            return $this->server[$name];
        } else {
            return false;
        }
    }

    /**
     * URL-decode every param a second time, after PHP's decode. For an older
     * beacon only: Beacon\Compat::decodeOlderBeacon() decides.
     *
     * @return void
     */
    public function decodeRequestParams() {

        $params = [];
        // Apply caller specific params
        foreach ($this->owa_params as $k => $v) {
            // An array's values are kept as PHP decoded them.
            if (is_array($v)) {
                $params[$k] = $v;
            } else {
                $params[$k] = is_null($v)?$v:rawurldecode($v);
            }
        }

        // replace owa params
        $this->owa_params = $params;
        //debug
        // Names only, as for the request's own params.
        \OWA\Core\CoreAPI::debug( 'Decoded OWA params: ' . implode( ', ', array_keys( (array) $this->owa_params ) ) );
        return;

    }

    /**
     * @return int
     */
    public function getTimestamp() {

        return $this->timestamp;
    }

    /**
     * Move the request clock, BOTH readings of it.
     *
     * $timestamp is seconds and $timestamp_usec is the same instant in
     * microseconds; the constructor takes them from a single microtime() reading
     * so they cannot disagree, and this keeps them that way. Assigning
     * ->timestamp alone would not move what v2 reads: `ts` is
     * TrackingEventHelpers::edgeTimestampMicroseconds(), yyyymmdd is derived from
     * ts, and the event id is a hash over ts.
     *
     * Seconds in, because that is what every caller has and it is the coarser of
     * the two: multiplying up cannot invent precision, where truncating down would
     * throw some away.
     *
     * Nothing in OWA calls it; tests use it to fix the request's time.
     *
     * @param  int $seconds
     * @return void
     */
    public function setTimestamp( $seconds ) {

        $this->timestamp      = (int) $seconds;
        $this->timestamp_usec = ( (int) $seconds ) * 1000000;
    }

    /**
     * Edge receipt in microseconds. See the constructor.
     *
     * @return int
     */
    public function getTimestampMicroseconds() {

        return $this->timestamp_usec;
    }

    /**
     * @return string|null
     */
    public function getCurrentUrl() {

        return $this->current_url;
    }

    /**
     * @return string
     */
    public function getRequestType() {

        return strtoupper( $this->request_type );
    }

}
