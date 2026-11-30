<?php

use PHPUnit\Framework\TestCase;

/** Run by EarlyExitCheckTest only: a test whose code under test calls exit(). */
final class ExitsFixture extends TestCase
{
    public function testFirst(): void
    {
        $this->assertTrue(true);
    }

    public function testExits(): void
    {
        exit;
    }

    public function testNeverRuns(): void
    {
        $this->assertTrue(true);
    }
}
