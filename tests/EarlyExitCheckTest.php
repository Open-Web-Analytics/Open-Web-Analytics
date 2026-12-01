<?php

use PHPUnit\Framework\TestCase;

/**
 * A run that a test ends with exit() fails, and says which test, rather than
 * ending with exit code 0 and the remaining tests unrun.
 */
final class EarlyExitCheckTest extends TestCase
{
    public function testARunEndedByExitFails(): void
    {
        $dir = __DIR__ . '/fixtures/early_exit';
        $cmd = sprintf('%s %s --configuration %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__) . '/vendor/bin/phpunit'),
            escapeshellarg($dir . '/phpunit.xml'));

        exec($cmd, $output, $code);
        $text = implode("\n", $output);

        $this->assertSame(1, $code, $text);
        $this->assertStringContainsString('PHPUnit ended before the run finished, during ExitsFixture::testExits', $text);
    }
}
