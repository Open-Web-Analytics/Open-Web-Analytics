<?php

namespace OWA\Core;

/**
 * Where Response::emit() sends a response. Response sends through PHP's own
 * functions when it is given none; a test gives it one that records.
 */
interface ResponseSender {

    /**
     * Where output started, as "file:line", or null when no headers have been sent.
     *
     * @return string|null
     */
    public function outputStartedAt();

    /**
     * @param  int $code
     * @return void
     */
    public function status( $code );

    /**
     * @param  string $line    "Name: value"
     * @param  bool   $replace whether it replaces an earlier header of the same name
     * @return void
     */
    public function header( $line, $replace );

    /**
     * @param  string               $name
     * @param  string               $value
     * @param  array<string, mixed> $options setcookie()'s
     * @return void
     */
    public function cookie( $name, $value, array $options );

    /**
     * @param  string $message
     * @return void
     */
    public function log( $message );
}
