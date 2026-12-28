<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestControllerTestCase.php';

/**
 * RestControllerTestCase leaves no sign-in method behind when its class is
 * done: a later test's screen would refuse it and answer with the login form.
 */
final class RestControllerTestCaseTest extends TestCase
{
    public function testNoSignInMethodIsLeftAfterARestTestClass(): void
    {
        $before = \OWA\Core\CoreAPI::getSetting('base', 'request_type');

        try {
            RestControllerTestCaseTestProbe::setUpBeforeClass();

            \OWA\Core\Auth::get_instance()->auth_method = 'app_password';

            $this->assertSame('app_password', \OWA\Core\Auth::get_instance()->getAuthMethod());
        } finally {
            RestControllerTestCaseTestProbe::tearDownAfterClass();
        }

        $this->assertNull(\OWA\Core\Auth::get_instance()->getAuthMethod());
        $this->assertSame($before, \OWA\Core\CoreAPI::getSetting('base', 'request_type'));
    }
}

/** A REST test class with no tests of its own, for its class-level setup. */
abstract class RestControllerTestCaseTestProbe extends RestControllerTestCase
{
}
