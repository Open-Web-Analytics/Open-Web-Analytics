<?php

/**
 * What OWA's error log is sent during a callable: the logger's sinks are
 * pointed at memory for its length, so nothing reaches the install's log.
 */
trait CapturesLog
{
    /** @param string|null $level the lowest level kept; null: the log file's (Error::getLogLevel()) */
    protected function logDuring(callable $fn, ?string $level = null): string
    {
        $e   = \OWA\Core\CoreAPI::errorSingleton();
        $p   = new ReflectionProperty($e, 'sinks');
        $was = $p->getValue($e);
        $stream = fopen('php://memory', 'w+');
        $p->setValue($e, [['path' => null, 'stream' => $stream] + ($level !== null ? ['level' => $level] : [])]);

        try {
            $fn();
        } finally {
            $p->setValue($e, $was);
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * What CLI commands printed (Controller\Cli::write()) during a callable,
     * kept instead of printed. $log gets what was logged, as logDuring() with $level.
     */
    protected function outputDuring(callable $fn, ?string &$log = null, ?string $level = null): string
    {
        $was = \OWA\Core\Controller\Cli::$output_stream;
        $out = fopen('php://memory', 'w+');
        \OWA\Core\Controller\Cli::$output_stream = $out;

        try {
            $log = $this->logDuring($fn, $level);
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** What a person running a command sees during a callable: its output, then what it logged. */
    protected function saidDuring(callable $fn): string
    {
        $out = $this->outputDuring($fn, $log);

        return $out . $log;
    }
}
