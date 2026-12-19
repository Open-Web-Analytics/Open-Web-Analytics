<?php
namespace OWA\Module\Base\Classes;

/**
 * OWA's log: one file (base.error_log_file), and STDERR as well under the CLI.
 *
 * Written directly rather than through a logging library. All OWA ever used
 * one for was a single file stream with a level threshold and a line format,
 * and a library on the boot path meant a checkout without vendor/ could log
 * nothing at all.
 *
 * Each has its own threshold. The file's is base.log_level (OWA_LOG_LEVEL),
 * notice unless set, or debug when OWA_DEBUG is true (Lib::inDebug()).
 * STDERR's is warning, error with cli.php --quiet, and info with --verbose (debug
 * under OWA_DEBUG). A command's own output is not logged: Controller\Cli::write().
 */
class Error {

    /** Each priority logMsg() writes, by rank; a message below the threshold is not written. */
    const LEVELS = [
        'debug'     => 100,
        'info'      => 200,
        'notice'    => 250,
        'warning'   => 300,
        'error'     => 400,
        'critical'  => 500,
        'alert'     => 550,
        'emergency' => 600,
    ];

    /** The levels base.log_level takes. Debug lines are written only under OWA_DEBUG. */
    const SETTABLE_LEVELS = [ 'info', 'notice', 'warning', 'error' ];

    /**
     * Where messages go once the handler is set, each with the lowest
     * priority it takes: the file and, under the CLI, the STDERR stream.
     * Opened on the first message that is written.
     *
     * @var list<array{path: string|null, stream: resource|false|null, level?: string}>|null  null until opened; a stream fopen() failed to open is false; no level: getLogLevel()
     */
    private $sinks = null;

    /**
     * Messages logged before the configuration was loaded.
     *
     * @var list<array{error: mixed, priority: string}>|null  null until the first
     */
    public $bmsgs;

    /** @var bool whether setHandler() has run */
    public $init = false;

    /** @var string the CLI's STDERR threshold without --quiet or --verbose: setConsoleDefault() */
    private $console_default = 'warning';

    /**
     * Call once the configuration is loaded: it decides where the log is and
     * at what level. Flushes what was logged before.
     *
     * Under OWA_DEBUG, PHP's own errors are routed to the log too.
     *
     * @param mixed $type ignored; once 'development' or 'production', now OWA_DEBUG decides
     * @return void
     */
    public function setHandler( $type = null ) {

        if ( \OWA\Core\Lib::inDebug() ) {

            $this->logPhpErrors();
        }

        set_exception_handler( [ $this, 'handleUncaughtException' ] );

        $this->init = true;
        $this->logBufferedMsgs();
    }

    /**
     * Open the file (and STDERR under the CLI), once.
     *
     * @return list<array{path: string|null, stream: resource|false|null, level?: string}> the open sinks
     */
    private function sinks() {

        if ( $this->sinks !== null ) {

            return $this->sinks;
        }

        $this->sinks = [];

        $path = \OWA\Core\CoreAPI::getSetting( 'base', 'error_log_file' );

        if ( ! self::isSafeLogPath( $path ) ) {

            // refuse to open the file rather than write to an attacker-controlled sink
            error_log( sprintf( 'OWA: refusing unsafe error_log_file value (%s); file logging disabled.', $path ) );

        } else {

            $this->sinks[] = [ 'path' => (string) $path, 'stream' => null, 'level' => $this->getLogLevel() ];
        }

        if ( defined( 'OWA_CLI' ) ) {

            $this->sinks[] = [
                'path'   => null,
                'stream' => defined( 'STDERR' ) ? STDERR : fopen( 'php://stderr', 'w' ),
                'level'  => $this->currentConsoleLevel(),
            ];
        }

        return $this->sinks;
    }

    /**
     * The CLI's STDERR threshold when neither --quiet nor --verbose is given:
     * the command's Controller\Cli::defaultConsoleLevel(), which cli.php sets
     * before running it.
     *
     * @param  string $level a key of LEVELS
     * @return void
     */
    public function setConsoleDefault( $level ) {

        if ( ! isset( self::LEVELS[ $level ] ) ) {

            return;
        }

        $this->console_default = $level;

        foreach ( (array) $this->sinks as $i => $sink ) {

            if ( $sink['path'] === null ) {

                $this->sinks[ $i ]['level'] = $this->currentConsoleLevel();
            }
        }
    }

    /**
     * @return string
     */
    private function currentConsoleLevel() {

        return self::consoleLevel( defined( 'OWA_CLI_VERBOSITY' ) ? (string) OWA_CLI_VERBOSITY : '',
            \OWA\Core\Lib::inDebug(), $this->console_default );
    }

    /**
     * Record an exception nothing else caught, and answer with a server error.
     *
     * Registered by the production handler too, so an uncaught exception is
     * recorded in OWA's own log, where an administrator would look for it,
     * rather than becoming a PHP fatal in the web server's.
     *
     * The status is set deliberately rather than inherited from PHP's fatal, and
     * the response body is left empty: the message and stack trace go to the log,
     * never to the visitor.
     *
     * @param \Throwable $exception
     * @return void
     */
    public function handleUncaughtException( $exception ) {

        $this->logException( $exception );

        // The CLI reports through its own console logger and exit status.
        if ( defined( 'OWA_CLI' ) ) {

            return;
        }

        // The request ends here: what the response holds is sent now, with a
        // 500. Once output has begun, nothing is (Response::emit()).
        \OWA\Core\Response::current()->setStatus( 500 )->emit();
    }

    /**
     * Nothing is formatted unless debug logging is on, which Lib::inDebug()
     * alone decides (see getLogLevel()). $context is appended as one line.
     *
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @param  mixed $context any value
     * @return true|null true when buffered, null otherwise
     */
    public function debug( $message, $context = null ) {

        if ( ! \OWA\Core\Lib::inDebug() ) {

            return null;
        }

        if ( $context !== null ) {

            $message = \OWA\Core\Lib::forLog( $message ) . ' ' . \OWA\Core\Lib::forLog( $context );
        }

        return $this->log( $message, 'debug' );
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function info($message) {

        return $this->log($message, 'info');
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function notice($message) {

        return $this->log($message, 'notice');
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function warning($message) {

        return $this->log($message, 'warning');
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function err($message) {

        return $this->log($message, 'error');
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function crit($message) {

        return $this->log($message, 'critical');
    }

    /**
     * @param  mixed $message a string, or a value Lib::forLog() formats
     * @return true|null true when buffered, null otherwise
     */
    public function alert($message) {

        return $this->log($message, 'alert');
    }

    /**
     * @param  mixed  $err      a string, or a value Lib::forLog() formats
     * @param  string $priority a key of LEVELS
     * @return true|null true when buffered, null once written
     */
    public function log( $err, $priority = 'notice' ) {


        if ( $this->init) {
            // log to normal loggers
            $this->logMsg($err, $priority);

            return null;

        } else {
            // buffer msgs untill the global config object has been loaded
            // and a proper logger can be setup
            return $this->bufferMsg($err, $priority);
        }
    }
    
    /**
     * @param  mixed  $msg      a string, or a value Lib::forLog() formats
     * @param  string $priority a key of LEVELS
     * @return void
     */
    public function logMsg( $msg, $priority ) {

        if ( ! isset( self::LEVELS[ $priority ] ) ) {

            return;
        }

        $sinks = [];

        foreach ( $this->sinks() as $sink ) {

            $level = $sink['level'] ?? $this->getLogLevel();

            if ( self::LEVELS[ $priority ] >= ( self::LEVELS[ $level ] ?? self::LEVELS['notice'] ) ) {

                $sinks[] = $sink;
            }
        }

        if ( ! $sinks ) {

            return;
        }

        if ( is_object( $msg ) || is_array( $msg ) ) {

            $msg = \OWA\Core\Lib::forLog( $msg );
        }

        $line = sprintf( "[%s] [%d] [%s] %s\n",
            date( $this->getDateTimestamp() ), getmypid(), strtoupper( $priority ), $msg );

        /*
         * A write that fails is dropped, never thrown: logging must not be the
         * thing that turns a request into an error. At shutdown the console
         * stream can be closed before an object whose destructor still logs
         * (the cache persisting itself), which once made a successful
         * `cmd=core-update-schema` exit 255.
         */
        foreach ( $sinks as $sink ) {

            if ( $sink['path'] !== null ) {

                // Both the web server's user and the CLI's append: group-writable, whatever the umask of the one that makes it.
                \OWA\Core\SafeFile::append( $sink['path'], $line, 0664 );

            } elseif ( is_resource( $sink['stream'] ) ) {

                @fwrite( $sink['stream'], $line );
            }
        }
    }

    /**
     * @param  mixed  $err      a string, or a value Lib::forLog() formats
     * @param  string $priority a key of LEVELS
     * @return true
     */
    public function bufferMsg($err, $priority) {

        $this->bmsgs[] = ['error' => $err, 'priority' => $priority];
        return true;
    }

    /**
     * @return void
     */
    public function logBufferedMsgs() {

        if (!empty($this->bmsgs)) {

            foreach($this->bmsgs as $msg) {

                $this->log($msg['error'], $msg['priority']);
            }

            $this->bmsgs = [];
        }
    }

    /**
     * The lowest priority the file takes: debug under OWA_DEBUG, otherwise
     * base.log_level, and notice when that is not one of SETTABLE_LEVELS.
     *
     * @return string
     */
    public function getLogLevel() {

        return self::fileLevel( \OWA\Core\CoreAPI::getSetting( 'base', 'log_level' ), \OWA\Core\Lib::inDebug() );
    }

    /**
     * The file's threshold: debug when debugging, else $setting when it is one
     * of SETTABLE_LEVELS, else notice.
     *
     * @param  mixed $setting base.log_level
     * @param  bool  $debug   Lib::inDebug()
     * @return string
     */
    public static function fileLevel( $setting, $debug ) {

        if ( $debug ) {

            return 'debug';
        }

        return in_array( $setting, self::SETTABLE_LEVELS, true ) ? $setting : 'notice';
    }

    /**
     * The lowest priority the CLI's STDERR takes, by cli.php's switch:
     * 'quiet' (--quiet) error, 'verbose' (--verbose) info, or debug when
     * debugging, and anything else $default: the command's own, warning
     * unless it says otherwise.
     *
     * @param  string $verbosity OWA_CLI_VERBOSITY: quiet, verbose or normal
     * @param  bool   $debug     Lib::inDebug()
     * @param  string $default   Controller\Cli::defaultConsoleLevel()
     * @return string
     */
    public static function consoleLevel( $verbosity, $debug, $default = 'warning' ) {

        if ( $verbosity === 'quiet' ) {

            return 'error';
        }

        if ( $verbosity === 'verbose' ) {

            return $debug ? 'debug' : 'info';
        }

        return $default;
    }

    /**
     * @return string a date() format
     */
    public function getDateTimestamp() {

        return "H:i:s Y-m-d";
    }

    /**
     * Reject PHP stream wrappers (php://, data://, phar://, expect://, etc.)
     * as log destinations. A quoted-printable / base64 filter wrapper can be
     * abused to decode an attacker-controlled log line into an executable
     * PHP file under the docroot.
     *
     * A plain absolute or relative filesystem path is allowed; anything with
     * a `scheme://` prefix is rejected.
     *
     * @param  mixed $path the error_log_file setting, any type
     * @return bool
     */
    public static function isSafeLogPath( $path ) {

        if ( ! is_string( $path ) || $path === '' ) {
            return false;
        }

        // any URL-style stream wrapper is disallowed
        if ( preg_match( '#^[A-Za-z][A-Za-z0-9+.\-]*://#', $path ) ) {
            return false;
        }

        return true;
    }

    /**
     * @return void
     */
    public function logPhpErrors() {

        self::phpErrorSettings();
        set_error_handler( [ $this, "handlePhpError" ] );
    }
    
    /**
     * @return void
     */
    public static function phpErrorSettings() {

        error_reporting( -1 );
        ini_set('display_errors', 'On');
        ini_set("log_errors", 1);

        $path = \OWA\Core\CoreAPI::getSetting('base', 'error_log_file');

        if ( self::isSafeLogPath( $path ) ) {
            ini_set("error_log", $path );
        }
    }

    /**
     * Alternative error handler for PHP specific errors.
     *
     * @param int    $errno
     * @param string $errmsg
     * @param string $filename
     * @param int    $linenum
     * @return true  handled: PHP's own handler does not run
     */
    public function handlePhpError($errno, $errmsg, $filename = '', $linenum = 0) {

        $dt = date("Y-m-d H:i:s (T)");
        
        $err = "<errorentry>\n";
        $err .= "\t<datetime>" . $dt . "</datetime>\n";
        $err .= "\t<errornum>" . $errno . "</errornum>\n";
        $err .= "\t<errormsg>" . $errmsg . "</errormsg>\n";
        $err .= "\t<scriptname>" . $filename . "</scriptname>\n";
        $err .= "\t<scriptlinenum>" . $linenum . "</scriptlinenum>\n";

        $err .= "</errorentry>\n\n";

        $this->debug( $err );

        return true;
    }

    /**
     * @param  \Throwable $exception
     * @return void
     */
    public function logException($exception) {

        $msg = $exception->getMessage() . ' // '.$exception->getTraceAsString();

        $this->log( $msg, 'error' );
    }
}
