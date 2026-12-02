<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';
require_once __DIR__ . '/SettingsSingletonSnapshot.php';

/**
 * The REST API's 401: it carries `WWW-Authenticate: Bearer realm="OWA"`,
 * which 1.x never sent, and a request whose credential does not hold gets
 * it even where the everyone role may use the route. base/v1/sites and
 * base/v2/profiles both require view_site_list, which these tests grant to
 * everyone, as the public demo does.
 */
final class RestUnauthorizedTest extends RestControllerTestCase
{
    use RestHttpTrait;
    use SettingsSingletonSnapshot;

    private const ROUTES = [
        'v1' => ['owa_rest_params' => 'base/v1/sites'],
        'v2' => ['owa_rest_params' => 'base/v2/profiles'],
    ];

    protected function setUp(): void
    {
        // First: parent::setUp() skips the test without a database, and
        // tearDown() still restores the snapshot.
        $this->snapshotSettings();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->restoreSettings();
        parent::tearDown();
    }

    private function everyoneListsSites(): void
    {
        $this->settings()->addCapabilityToRole('everyone', 'view_site_list');
        $this->assertTrue(\OWA\Core\CoreAPI::isEveryoneCapable('view_site_list'));
    }

    /** @return list<string> */
    private static function wwwAuthenticate(): array
    {
        return \OWA\Core\Response::current()->headerValues('WWW-Authenticate');
    }

    /** A 401 in the route's envelope, with no payload and the header. */
    private function assertUnauthorized(array $r, string $version, string $context): void
    {
        $this->assertSame(401, $r['status'], "$context: " . $r['raw']);
        $this->assertSame(['Bearer realm="OWA"'], self::wwwAuthenticate(), $context);
        $this->assertIsArray($r['json'], $context);
        $this->assertNull($r['json']['data'] ?? null, $context);

        if ($version === 'v1') {
            $this->assertSame(['status_code' => 401], $r['json']['httpResponse'] ?? null, $context);
        } else {
            $this->assertNotEmpty($r['json']['error'] ?? null, $context);
        }
    }

    /** @return array<string, array{array<string, string>, array<string, string>}> query params, headers */
    public static function refusedCredentials(): array
    {
        return [
            'X-API-KEY header'    => [[], ['HTTP_X_API_KEY' => str_repeat('a', 32)]],
            'X-SIGNATURE header'  => [[], ['HTTP_X_SIGNATURE' => 'c2ln']],
            'apiKey parameter'    => [['owa_apiKey' => str_repeat('a', 32)], []],
            'signature parameter' => [['owa_signature' => 'c2ln'], []],
            'invalid Bearer'      => [[], ['HTTP_AUTHORIZATION' => 'Bearer not-a-real-token']],
        ];
    }

    /** @dataProvider refusedCredentials */
    public function testARefusedCredentialIs401WhereEveryoneMayListSites(array $query, array $headers): void
    {
        $this->everyoneListsSites();

        foreach (self::ROUTES as $version => $route) {
            $r = $this->http('GET', $route + $query, $headers);

            $this->assertUnauthorized($r, $version, $version);
        }
    }

    public function testTheLegacyRefusalNamesApplicationPasswords(): void
    {
        $this->everyoneListsSites();

        $r = $this->http('GET', self::ROUTES['v1'], ['HTTP_X_API_KEY' => str_repeat('a', 32)]);
        $this->assertSame(\OWA\Core\Controller::legacyApiKeyMessage(), $r['json']['error'][0]['msg'] ?? null, $r['raw']);

        $r = $this->http('GET', self::ROUTES['v2'], ['HTTP_X_API_KEY' => str_repeat('a', 32)]);
        $this->assertSame(\OWA\Core\Controller::legacyApiKeyMessage(), $r['json']['error'] ?? null, $r['raw']);
    }

    /** Without a credential, a route everyone may use answers as before, without the header. */
    public function testNoCredentialIsServedAsEveryone(): void
    {
        $this->everyoneListsSites();

        foreach (self::ROUTES as $version => $route) {
            $r = $this->http('GET', $route);

            $this->assertSame(200, $r['status'], "$version: " . $r['raw']);
            $this->assertIsArray($r['json']['data'] ?? null, $version);
            $this->assertSame([], self::wwwAuthenticate(), $version);
        }
    }

    public function testNoCredentialIs401WhereEveryoneMayNot(): void
    {
        $this->assertFalse(\OWA\Core\CoreAPI::isEveryoneCapable('view_site_list'));

        foreach (self::ROUTES as $version => $route) {
            $this->assertUnauthorized($this->http('GET', $route), $version, $version);
        }
    }

    /** No route is answered as a route without credentials, header included. */
    public function testAnUnknownRouteIs401WithTheHeader(): void
    {
        $this->assertUnauthorized($this->http('GET', ['owa_rest_params' => 'base/v1/nothing']), 'v1', 'v1');
        $this->assertUnauthorized($this->http('GET', ['owa_rest_params' => 'base/v2/nothing']), 'v2', 'v2');
    }
}
