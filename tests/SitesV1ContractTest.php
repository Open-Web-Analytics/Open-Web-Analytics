<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * GET and POST base/v1/sites, sent exactly as PHP SDK 1.2.0's
 * Sites\SitesClient sends them, answered as it and the WordPress plugin
 * read them.
 *
 * The SDK (OwaClient::makeRequest()) calls <instance>api/base/v1/sites, which
 * OWA's .htaccess rewrites to api/index.php?owa_rest_params=base/v1/sites,
 * with `Authorization: Bearer <application password>` and
 * `Accept: application/json`. addSite() posts a form-encoded body of
 * owa_-prefixed fields (OwaClient::ns()), domain, name, description and
 * site_family always among them, '' when not given. It reads the envelope's
 * `data` on a 2xx and flattens `error` into messages otherwise. The plugin
 * reads site_id, domain and property_name from each row
 * (network::rowSiteId(), rowDomain(), cacheRows()).
 */
final class SitesV1ContractTest extends RestControllerTestCase
{
    use RestHttpTrait;

    /** What the rewrite leaves of the SDK's URL. */
    private const QUERY = ['owa_rest_params' => 'base/v1/sites'];

    /** The fields of a v1 row, in the order they are sent. */
    private const ROW = ['id', 'site_id', 'domain', 'name', 'description', 'property_id', 'site_family', 'settings', 'property_name'];

    /** The fields of the row POST answers with: the Profile's public columns. */
    private const CREATED = ['id', 'site_id', 'domain', 'name', 'description', 'property_id', 'site_family', 'settings'];

    /** @var list<string> */
    private $users = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        parent::tearDown();
    }

    /** The SDK's headers for an application password. */
    private function sdkHeaders(string $role = 'admin'): array
    {
        $user = $this->makeUser($role, 'sdk');
        $this->users[] = $user['user_id'];
        $made = AppPasswords::create($user['user_id'], 'SDK 1.2.0', AppPasswords::SCOPE_FULL);

        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $made['token'],
            'HTTP_ACCEPT'        => 'application/json',
            'HTTP_USER_AGENT'    => 'OWA SDK Client',
        ];
    }

    /** OwaClient::makeRequest()'s reading of an answer: data on success, else null. */
    private static function sdkData(array $r)
    {
        $json = $r['json'];

        return $r['status'] >= 200 && $r['status'] < 300 && is_array($json) && array_key_exists('data', $json) ? $json['data'] : null;
    }

    /** SitesClient::addSite()'s body: its defaults, then what was given, each prefixed. */
    private static function sdkForm(array $params): array
    {
        $params = array_merge(['domain' => '', 'name' => '', 'description' => '', 'site_family' => ''],
            array_filter($params, fn ($v) => $v !== null && $v !== ''));

        $form = [];

        foreach ($params as $k => $v) {
            $form['owa_' . $k] = $v;
        }

        return $form;
    }

    private function trackCreated(array $row): void
    {
        $this->trackForCleanup('base.site', $row['id'] ?? null, 'id');
        $this->trackForCleanup('base.property', $row['property_id'] ?? null, 'id');
    }

    public function testListSitesAsTheSdkSendsIt(): void
    {
        $site = $this->makeSite('sdk');
        $r    = $this->http('GET', self::QUERY, $this->sdkHeaders());

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame(['requestId', 'httpResponse', 'error', 'data'], array_keys($r['json']));
        $this->assertSame(['status_code' => 200], $r['json']['httpResponse']);
        $this->assertSame([], $r['json']['error']);

        $sites = self::sdkData($r);

        $this->assertIsArray($sites);
        $this->assertArrayHasKey($site['site_id'], $sites, 'keyed by site_id');

        $row = $sites[$site['site_id']];

        $this->assertSame(self::ROW, array_keys($row));
        $this->assertSame($site['site_id'], $row['site_id']);
        $this->assertSame(substr($site['domain'], strlen('https://')), $row['domain']);
        $this->assertIsString($row['property_name']);
        $this->assertSame('OWA Test Site sdk ' . $this->tok, $row['property_name']);
    }

    public function testAddSiteAsTheSdkSendsIt(): void
    {
        $domain = 'https://owatest-sdk-add-' . $this->tok . '.example.com';
        $r = $this->http('POST', self::QUERY,
            $this->sdkHeaders() + ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            self::sdkForm(['domain' => $domain, 'name' => 'SDK add ' . $this->tok]));

        $created = self::sdkData($r);

        if (is_array($created)) {
            $this->trackCreated($created);
        }

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertSame(['status_code' => 201], $r['json']['httpResponse']);
        $this->assertSame([], $r['json']['error']);
        $this->assertSame(self::CREATED, array_keys($created));
        $this->assertNotEmpty($created['site_id']);
        $this->assertSame(substr($domain, strlen('https://')), $created['domain']);

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->load($created['property_id']);
        $this->assertSame('SDK add ' . $this->tok, $property->get('name'), 'name is the new Property\'s');
    }

    /** site_family, which 2.0 does not take, is still taken and stored. */
    public function testAddSiteStoresSiteFamily(): void
    {
        $r = $this->http('POST', self::QUERY,
            $this->sdkHeaders() + ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            self::sdkForm(['domain' => 'owatest-sdk-family-' . $this->tok . '.example.com',
                'name' => 'SDK family ' . $this->tok, 'site_family' => 'family-' . $this->tok]));

        $created = (array) self::sdkData($r);
        $this->trackCreated($created);

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertSame('family-' . $this->tok, $created['site_family']);
    }

    /** A refusal: no data for the SDK, and the messages it flattens from error. */
    public function testARefusedAddSiteAsTheSdkReadsIt(): void
    {
        $r = $this->http('POST', self::QUERY,
            $this->sdkHeaders() + ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            self::sdkForm(['name' => 'No domain']));

        $this->assertSame(422, $r['status'], $r['raw']);
        $this->assertNull(self::sdkData($r));
        $this->assertSame(['requestId', 'httpResponse', 'error', 'data'], array_keys($r['json']));
        $this->assertSame([['domain' => 'Domain is required.']], $r['json']['error']);
        $this->assertFalse($r['json']['data']);
    }

    /** Without a credential, the SDK gets a 401 and a message. */
    public function testWithoutAnApplicationPasswordIs401(): void
    {
        $r = $this->http('GET', self::QUERY, ['HTTP_ACCEPT' => 'application/json']);

        $this->assertSame(401, $r['status']);
        $this->assertSame(\OWA\Core\Controller::notAuthenticatedMessage(), $r['json']['error'][0]['msg']);
    }

    /** The plugin reads these fields of each row; renaming any breaks every install. */
    public function testThePluginsFieldsAreSent(): void
    {
        $site  = $this->makeSite('plugin');
        $sites = (array) self::sdkData($this->http('GET', self::QUERY, $this->sdkHeaders()));
        $row   = $sites[$site['site_id']] ?? [];

        foreach (['site_id', 'domain', 'property_name'] as $field) {
            $this->assertArrayHasKey($field, $row, $field);
        }
    }
}
