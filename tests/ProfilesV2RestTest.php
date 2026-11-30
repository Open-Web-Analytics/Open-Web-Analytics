<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * GET and POST base/v2/profiles, over the path api/index.php serves: an
 * application password, a JSON body, the { data, error } envelope and 2.0
 * names.
 */
final class ProfilesV2RestTest extends RestControllerTestCase
{
    use RestHttpTrait;

    private const QUERY = ['owa_rest_params' => 'base/v2/profiles'];

    private const ROW = ['profileId', 'name', 'propertyId', 'propertyName', 'streamType', 'domain', 'appId', 'description'];

    /** @var list<string> */
    private $users = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        parent::tearDown();
    }

    private function bearer(string $role = 'admin'): array
    {
        $user = $this->makeUser($role, 'v2');
        $this->users[] = $user['user_id'];
        $made = AppPasswords::create($user['user_id'], 'v2 test', AppPasswords::SCOPE_FULL);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']];
    }

    private function post(array $body, array $headers = []): array
    {
        return $this->http('POST', self::QUERY, $headers + ['CONTENT_TYPE' => 'application/json'], [], json_encode($body));
    }

    private function trackCreated($row): void
    {
        if (!is_array($row) || empty($row['profileId'])) {
            return;
        }

        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->load($row['profileId'], 'site_id');
        $this->trackForCleanup('base.site', $site->get('id'), 'id');
        $this->trackForCleanup('base.property', $row['propertyId'], 'id');
    }

    public function testTheListIsOfProfilesByTheir20Names(): void
    {
        $site = $this->makeSite('v2list');

        $r = $this->http('GET', self::QUERY, $this->bearer());

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame(['data', 'error'], array_keys($r['json']));
        $this->assertNull($r['json']['error']);
        $this->assertTrue(array_is_list($r['json']['data']), 'a list');

        $rows = array_column($r['json']['data'], null, 'profileId');

        $this->assertArrayHasKey($site['site_id'], $rows);

        $row = $rows[$site['site_id']];

        $this->assertSame(self::ROW, array_keys($row));
        $this->assertSame('web', $row['streamType']);
        $this->assertSame('OWA Test Site v2list ' . $this->tok, $row['propertyName']);
        $this->assertIsString($row['propertyId']);
    }

    /** A user who has not been given a Property sees none of its Profiles. */
    public function testTheListIsOfTheUsersProfiles(): void
    {
        $site = $this->makeSite('v2hidden');

        $r = $this->http('GET', self::QUERY, $this->bearer('viewer'));

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertNotContains($site['site_id'], array_column((array) $r['json']['data'], 'profileId'));
    }

    public function testCreatingAnswersWithTheProfile(): void
    {
        $name = 'v2 create ' . $this->tok;
        $r = $this->post(['domain' => 'https://owatest-v2-create-' . $this->tok . '.example.com', 'propertyName' => $name,
            'description' => 'Made by a test'], $this->bearer());

        $this->trackCreated($r['json']['data'] ?? null);

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertNull($r['json']['error']);

        $row = $r['json']['data'];

        $this->assertSame(self::ROW, array_keys($row));
        $this->assertSame($name, $row['propertyName']);
        $this->assertSame('owatest-v2-create-' . $this->tok . '.example.com', $row['domain']);
        $this->assertSame('Made by a test', $row['description']);
        $this->assertSame('web', $row['streamType']);
        $this->assertNotSame('', $row['profileId']);

        $listed = array_column((array) $this->http('GET', self::QUERY, $this->bearer())['json']['data'], 'profileId');
        $this->assertContains($row['profileId'], $listed);
    }

    public function testAnAppProfileTakesItsAppId(): void
    {
        $r = $this->post(['streamType' => 'app', 'appId' => 'com.example.v2' . $this->tok, 'propertyName' => 'v2 app ' . $this->tok],
            $this->bearer());

        $this->trackCreated($r['json']['data'] ?? null);

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertSame('app', $r['json']['data']['streamType']);
        $this->assertSame('com.example.v2' . $this->tok, $r['json']['data']['appId']);
    }

    /** The v1 names are not v2's. */
    public function testTheV1NamesAreRefused(): void
    {
        foreach (['name' => 'v1 name', 'site_family' => 'x'] as $param => $value) {
            $r = $this->post(['domain' => 'owatest-v2-v1names.example.com', $param => $value], $this->bearer());

            $this->trackCreated($r['json']['data'] ?? null);

            $this->assertSame(400, $r['status'], $param);
            $this->assertStringContainsString($param . ' is not a parameter of this route', (string) $r['json']['error']);
        }
    }

    public function testInvalidInputIs422(): void
    {
        $r = $this->post(['propertyName' => 'No domain'], $this->bearer());

        $this->assertSame(422, $r['status'], $r['raw']);
        $this->assertSame(['data' => null, 'error' => 'Domain is required.'], $r['json']);
    }

    public function testAFormIs415(): void
    {
        $r = $this->http('POST', self::QUERY, $this->bearer() + ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            ['domain' => 'owatest-v2-form.example.com', 'propertyName' => 'Form']);

        $this->assertSame(415, $r['status'], $r['raw']);
        $this->assertNull($r['json']['data']);
    }

    public function testAMalformedBodyIs400(): void
    {
        $r = $this->http('POST', self::QUERY, $this->bearer() + ['CONTENT_TYPE' => 'application/json'], [], '{"domain": ');

        $this->assertSame(400, $r['status'], $r['raw']);
        $this->assertSame('The request body is not valid JSON.', $r['json']['error']);
    }

    public function testAnotherMethodIs405ForASignedInCaller(): void
    {
        $r = $this->http('PUT', self::QUERY, $this->bearer() + ['CONTENT_TYPE' => 'application/json'], [], '{}');

        $this->assertSame(405, $r['status'], $r['raw']);

        $anonymous = $this->http('PUT', self::QUERY, ['CONTENT_TYPE' => 'application/json'], [], '{}');

        $this->assertSame(401, $anonymous['status'], $anonymous['raw']);
    }

    /** An anonymous caller cannot tell a v2 route from no route. */
    public function testAnUnknownRouteAnswersAsARealOneWithoutCredentials(): void
    {
        $real    = $this->http('GET', self::QUERY);
        $unknown = $this->http('GET', ['owa_rest_params' => 'base/v2/nosuchroute']);
        $deeper  = $this->http('GET', ['owa_rest_params' => 'base/v2/profiles/x']);

        $this->assertSame(401, $real['status'], $real['raw']);
        $this->assertSame(['data' => null, 'error' => \OWA\Core\Controller::notAuthenticatedMessage()], $real['json']);

        foreach ([$unknown, $deeper] as $r) {
            $this->assertSame(401, $r['status']);
            $this->assertSame($real['raw'], $r['raw']);
        }
    }

    /** A user without edit_sites does not add one. */
    public function testCreatingNeedsEditSites(): void
    {
        $r = $this->post(['domain' => 'owatest-v2-viewer.example.com', 'propertyName' => 'Viewer'], $this->bearer('viewer'));

        $this->trackCreated($r['json']['data'] ?? null);

        $this->assertSame(403, $r['status'], $r['raw']);
    }
}
