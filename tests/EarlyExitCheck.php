<?php

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Fails a PHPUnit process that ends before its run has finished: code under
 * test called exit(), which ends PHPUnit with that code (0 for a bare exit)
 * and no summary. The isolation sweep reads only the exit code, so the tests
 * after that point never ran and the file still passed.
 *
 * Registered in phpunit.xml. Prints the test that was running and exits 1.
 */
final class EarlyExitCheck implements Extension
{
    private static bool $finished = false;

    private static string $running = '';

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements \PHPUnit\Event\Test\PreparationStartedSubscriber {
            public function notify(\PHPUnit\Event\Test\PreparationStarted $event): void
            {
                EarlyExitCheck::running($event->test()->id());
            }
        });

        $facade->registerSubscriber(new class implements \PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber {
            public function notify(\PHPUnit\Event\TestRunner\ExecutionFinished $event): void
            {
                EarlyExitCheck::finished();
            }
        });

        register_shutdown_function([self::class, 'atShutdown']);
    }

    public static function running(string $test): void
    {
        self::$running = $test;
    }

    public static function finished(): void
    {
        self::$finished = true;
    }

    public static function atShutdown(): void
    {
        if (self::$finished || self::$running === '') {
            return;
        }

        fwrite(STDERR, sprintf("\nPHPUnit ended before the run finished, during %s: the code under test called exit().\n",
            self::$running));

        exit(1);
    }
}
