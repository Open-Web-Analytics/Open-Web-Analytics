<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CliControllerTestCase.php';

/**
 * CliControllerTestCase declares a CLI request for its class, and puts the
 * request type back when the class is done, so the tests after it run as
 * the request they were written for.
 */
final class CliControllerTestCaseTest extends TestCase
{
    public function testTheRequestTypeIsPutBackAfterACliTestClass(): void
    {
        $before = \OWA\Core\CoreAPI::getSetting('base', 'request_type');

        try {
            CliControllerTestCaseTestProbe::setUpBeforeClass();

            $this->assertSame('cli', \OWA\Core\CoreAPI::getSetting('base', 'request_type'));
            $this->assertFalse(\OWA\Core\RequestType::isWebApp());
        } finally {
            CliControllerTestCaseTestProbe::tearDownAfterClass();
        }

        $this->assertSame($before, \OWA\Core\CoreAPI::getSetting('base', 'request_type'));
    }
}

/** A CLI test class with no tests of its own, for its class-level setup. */
abstract class CliControllerTestCaseTestProbe extends CliControllerTestCase
{
}
