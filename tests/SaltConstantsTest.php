<?php

use OWA\Core\CoreAPI;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * CoreAPI::getSalt() reads each scheme's key and salt from fixed constant
 * names, the ones owa-config.php defines and the boot check requires.
 *
 * No database: this runs in CI.
 */
final class SaltConstantsTest extends TestCase
{
    /** @var mixed */
    private $saved;

    protected function setUp(): void
    {
        $this->saved = CoreAPI::getSetting('base', 'ns');
        self::forgetSalts();
    }

    protected function tearDown(): void
    {
        CoreAPI::setSetting('base', 'ns', $this->saved);
        self::forgetSalts();
    }

    private static function forgetSalts(): void
    {
        $ref = new ReflectionProperty(CoreAPI::class, 'salts');
        $ref->setValue(null, null);
    }

    /** The scheme's constants that are defined, key then salt. */
    private static function expected(string $key, string $salt): string
    {
        return (defined($key) ? (string) constant($key) : '') . (defined($salt) ? (string) constant($salt) : '');
    }

    /** The names are the ones the boot check requires, and SECRET is not a scheme. */
    public function testTheNamesAreTheRequiredSecrets(): void
    {
        $this->assertSame(['NONCE', 'AUTH'], array_keys(CoreAPI::SALT_CONSTANTS));
        $this->assertSame(\OWA\Core\Requirements::SECRET_CONSTANTS,
            array_merge(...array_values(CoreAPI::SALT_CONSTANTS)));
        $this->assertSame('', CoreAPI::getSalt('secret'));
    }

    public function testEachSchemeReadsItsConstants(): void
    {
        $this->assertTrue(defined('OWA_AUTH_KEY'), 'tests/bootstrap.php defines it when there is no config file');

        $this->assertSame(self::expected('OWA_AUTH_KEY', 'OWA_AUTH_SALT'), CoreAPI::getSalt('auth'));
        $this->assertSame(self::expected('OWA_AUTH_KEY', 'OWA_AUTH_SALT'), CoreAPI::getSalt('AUTH'));
        $this->assertSame(self::expected('OWA_NONCE_KEY', 'OWA_NONCE_SALT'), CoreAPI::getSalt('nonce'));
        $this->assertStringStartsWith((string) constant('OWA_AUTH_KEY'), CoreAPI::getSalt('auth'));
    }

    /**
     * A setting named ns does not name the constants. Before its removal,
     * with ns at zz_, getSalt() read ZZ_AUTH_KEY.
     */
    public function testNoSettingRenamesTheConstants(): void
    {
        if (!defined('ZZ_AUTH_KEY')) {
            define('ZZ_AUTH_KEY', 'owatest-not-this-key');
            define('ZZ_NONCE_KEY', 'owatest-not-this-nonce');
        }

        CoreAPI::setSetting('base', 'ns', 'zz_');

        $this->assertSame(self::expected('OWA_AUTH_KEY', 'OWA_AUTH_SALT'), CoreAPI::getSalt('auth'));
        $this->assertSame(self::expected('OWA_NONCE_KEY', 'OWA_NONCE_SALT'), CoreAPI::getSalt('nonce'));
        $this->assertStringNotContainsString('owatest-not-this', CoreAPI::getSalt('auth') . CoreAPI::getSalt('nonce'));
    }

    /** @param array<string, string[]> $salts scheme => [key, salt], as getSalt() caches them */
    private static function useSalts(array $salts): void
    {

        (new ReflectionProperty(CoreAPI::class, 'salts'))->setValue(null, $salts);
    }

    private static function verifies(string $nonce, string $action): bool
    {

        return (bool) (new \OWA\Module\Base\Controller\ReportingHome([]))->verifyNonce($nonce, $action);
    }

    /**
     * A nonce is keyed by the nonce key and salt: one minted under another
     * key, or another salt, is refused.
     *
     * @covers-setting OWA_NONCE_KEY
     * @covers-setting OWA_NONCE_SALT
     */
    public function testTheNonceKeyAndSaltEachKeyTheNonce(): void
    {

        $auth = ['owatest-auth-key', 'owatest-auth-salt'];

        self::useSalts(['NONCE' => ['owatest-key-a', 'owatest-salt-1'], 'AUTH' => $auth]);
        $minted = CoreAPI::createNonce('base.optionsUpdate');
        $this->assertTrue(self::verifies($minted, 'base.optionsUpdate'));

        self::useSalts(['NONCE' => ['owatest-key-b', 'owatest-salt-1'], 'AUTH' => $auth]);
        $this->assertNotSame($minted, CoreAPI::createNonce('base.optionsUpdate'));
        $this->assertFalse(self::verifies($minted, 'base.optionsUpdate'), 'another nonce key');

        self::useSalts(['NONCE' => ['owatest-key-a', 'owatest-salt-2'], 'AUTH' => $auth]);
        $this->assertNotSame($minted, CoreAPI::createNonce('base.optionsUpdate'));
        $this->assertFalse(self::verifies($minted, 'base.optionsUpdate'), 'another nonce salt');

        self::useSalts(['NONCE' => ['owatest-key-a', 'owatest-salt-1'], 'AUTH' => ['owatest-other', 'owatest-other']]);
        $this->assertTrue(self::verifies($minted, 'base.optionsUpdate'), 'the auth secrets do not key a nonce');
    }

    /**
     * The sign-in cookie's credential and an application password's HMAC are
     * keyed by the auth key and salt: made under another key, or another salt,
     * they are refused.
     *
     * @covers-setting OWA_AUTH_KEY
     * @covers-setting OWA_AUTH_SALT
     */
    public function testTheAuthKeyAndSaltEachKeyTheSessionAndAppPasswords(): void
    {

        $nonce   = ['owatest-nonce-key', 'owatest-nonce-salt'];
        $expires = time() + 3600;
        $row     = ['lookup_id' => 'owatestlookup', 'user_id' => 'owatest-admin', 'created_at' => 1700000000];

        self::useSalts(['AUTH' => ['owatest-key-a', 'owatest-salt-1'], 'NONCE' => $nonce]);
        $cookie = \OWA\Core\Auth::sessionCredential('owatest-admin', 3, '$2y$10$abcdefghijkl', $expires);
        $revoke = \OWA\Module\Base\Classes\AppPasswords::revokeKey($row);
        $this->assertTrue(\OWA\Core\Auth::isValidSessionCredential($cookie, 'owatest-admin', 3, '$2y$10$abcdefghijkl'));

        foreach (['another auth key' => ['owatest-key-b', 'owatest-salt-1'],
            'another auth salt' => ['owatest-key-a', 'owatest-salt-2']] as $what => $auth) {

            self::useSalts(['AUTH' => $auth, 'NONCE' => $nonce]);

            $this->assertFalse(\OWA\Core\Auth::isValidSessionCredential($cookie, 'owatest-admin', 3, '$2y$10$abcdefghijkl'), $what);
            $this->assertNotSame($revoke, \OWA\Module\Base\Classes\AppPasswords::revokeKey($row), $what);
        }

        self::useSalts(['AUTH' => ['owatest-key-a', 'owatest-salt-1'], 'NONCE' => ['owatest-other', 'owatest-other']]);
        $this->assertTrue(\OWA\Core\Auth::isValidSessionCredential($cookie, 'owatest-admin', 3, '$2y$10$abcdefghijkl'),
            'the nonce secrets do not key a session');
        $this->assertSame($revoke, \OWA\Module\Base\Classes\AppPasswords::revokeKey($row));
    }
}
