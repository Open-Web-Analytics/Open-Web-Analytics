<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Module\Base\Classes\AppPasswords;

/**
 * GET, POST and DELETE base/v2/users, and POST base/v2/profiles/{id}/users,
 * over the path api/index.php serves: an application password, JSON, the
 * { data, error } envelope and 2.0 names. edit_users; a grant edit_sites.
 */
final class UsersV2RestTest extends RestControllerTestCase
{
    use RestHttpTrait;

    private const ROW = ['userId', 'realName', 'emailAddress', 'role', 'created'];

    /** @var list<string> */
    private $users = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            AppPasswords::revokeAllForUser($user_id);
        }

        parent::tearDown();
    }

    /** An application password of a new user of $role, as the request's header. */
    private function bearer(string $role = 'admin'): array
    {
        $user = $this->makeUser($role, 'v2u');
        $this->users[] = $user['user_id'];
        $made = AppPasswords::create($user['user_id'], 'v2 users test', AppPasswords::SCOPE_FULL);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['token']];
    }

    private function json(string $method, string $path, array $body, array $headers): array
    {
        return $this->http($method, ['owa_rest_params' => $path], $headers + ['CONTENT_TYPE' => 'application/json'], [],
            json_encode((object) $body));
    }

    public function testTheListIsOfUsersByTheir20NamesWithNoSecret(): void
    {
        $target = $this->makeUser('viewer', 'listed');

        $r = $this->http('GET', ['owa_rest_params' => 'base/v2/users'], $this->bearer());

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame(['data', 'error'], array_keys($r['json']));

        $rows = array_column($r['json']['data'], null, 'userId');

        $this->assertSame(self::ROW, array_keys($rows[$target['user_id']] ?? []));
        $this->assertSame('viewer', $rows[$target['user_id']]['role']);

        foreach (['password', 'temp_passkey', 'session_epoch', 'user_id'] as $field) {
            $this->assertStringNotContainsString('"' . $field . '"', $r['raw'], $field);
        }
    }

    public function testTheListNeedsEditUsers(): void
    {
        $r = $this->http('GET', ['owa_rest_params' => 'base/v2/users'], $this->bearer('viewer'));

        $this->assertSame(403, $r['status'], $r['raw']);
        $this->assertNull($r['json']['data']);
    }

    /** The account is made, and the answer says whether its invitation went out. */
    public function testAddingAnswersWithTheUser(): void
    {
        $user_id = 'v2add-' . $this->tok;
        $this->trackForCleanup('base.user', $user_id, 'user_id');

        $r = $this->json('POST', 'base/v2/users', ['userId' => $user_id, 'emailAddress' => $user_id . '@owatest.example.com',
            'realName' => 'Alice ' . $this->tok, 'role' => 'viewer'], $this->bearer());

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertSame(array_merge(self::ROW, ['invitationSent']), array_keys($r['json']['data']));
        $this->assertSame([$user_id, 'viewer', 'Alice ' . $this->tok],
            [$r['json']['data']['userId'], $r['json']['data']['role'], $r['json']['data']['realName']]);
        $this->assertFalse($r['json']['data']['invitationSent'], 'the mailer points at a closed port (RestControllerTestCase)');
        $this->assertTrue($this->userExists($user_id));
    }

    public function testAddingRefusesAUserNameInUseAndARoleNoUserHas(): void
    {
        $existing = $this->makeUser('viewer', 'taken');

        $taken = $this->json('POST', 'base/v2/users', ['userId' => $existing['user_id'],
            'emailAddress' => 'v2taken-' . $this->tok . '@owatest.example.com', 'role' => 'viewer'], $this->bearer());

        $this->assertSame(422, $taken['status'], $taken['raw']);
        $this->assertNull($taken['json']['data']);

        $role = $this->json('POST', 'base/v2/users', ['userId' => 'v2role-' . $this->tok,
            'emailAddress' => 'v2role-' . $this->tok . '@owatest.example.com', 'role' => 'everyone'], $this->bearer());

        $this->assertSame(400, $role['status'], $role['raw']);
        $this->assertFalse($this->userExists('v2role-' . $this->tok));
    }

    /** A read-only application password reads the users and adds none: of the v2 writes, only POST reports reads. */
    public function testAReadOnlyPasswordAddsNoUser(): void
    {
        $user = $this->makeUser('admin', 'v2ro');
        $this->users[] = $user['user_id'];
        $read = ['HTTP_AUTHORIZATION' => 'Bearer ' . AppPasswords::create($user['user_id'], 'read only', AppPasswords::SCOPE_READ)['token']];

        $this->assertSame(200, $this->http('GET', ['owa_rest_params' => 'base/v2/users'], $read)['status']);

        $r = $this->json('POST', 'base/v2/users', ['userId' => 'v2ro-' . $this->tok,
            'emailAddress' => 'v2ro-' . $this->tok . '@owatest.example.com', 'role' => 'viewer'], $read);

        $this->assertSame(401, $r['status'], $r['raw']);
        $this->assertFalse($this->userExists('v2ro-' . $this->tok));
    }

    /** The v1 names are not v2's. */
    public function testTheV1NamesAreRefused(): void
    {
        $r = $this->json('POST', 'base/v2/users', ['user_id' => 'v2v1-' . $this->tok,
            'email_address' => 'v2v1-' . $this->tok . '@owatest.example.com', 'role' => 'viewer'], $this->bearer());

        $this->assertSame(400, $r['status'], $r['raw']);
        $this->assertStringContainsString('user_id is not a parameter of this route', (string) $r['json']['error']);
        $this->assertFalse($this->userExists('v2v1-' . $this->tok));
    }

    /** The user is the path segment after users/. */
    public function testDeletingByThePath(): void
    {
        $target = $this->makeUser('viewer', 'gone');

        $r = $this->json('DELETE', 'base/v2/users/' . $target['user_id'], [], $this->bearer());

        $this->assertSame(200, $r['status'], $r['raw']);
        $this->assertSame(['userId' => $target['user_id']], $r['json']['data']);
        $this->assertFalse($this->userExists($target['user_id']));

        $again = $this->json('DELETE', 'base/v2/users/' . $target['user_id'], [], $this->bearer());

        $this->assertSame(404, $again['status'], $again['raw']);
        $this->assertSame('There is no user with that user name.', $again['json']['error']);
    }

    public function testDeletingNeedsEditUsers(): void
    {
        $target = $this->makeUser('viewer', 'kept');

        $r = $this->json('DELETE', 'base/v2/users/' . $target['user_id'], [], $this->bearer('viewer'));

        $this->assertSame(403, $r['status'], $r['raw']);
        $this->assertTrue($this->userExists($target['user_id']));
    }

    /**
     * POST profiles/{profileId}/users gives the user access to the Profile's
     * Property: 201 for the grant, 200 when they had it, one row either way.
     */
    public function testAGrantIsMadeOnce(): void
    {
        $site   = $this->makeSite('v2grant');
        $target = $this->makeUser('viewer', 'granted');
        $admin  = $this->bearer();
        $path   = 'base/v2/profiles/' . $site['site_id'] . '/users';

        $this->trackForCleanup('base.site_user', $site['id'], 'site_id');

        $first  = $this->json('POST', $path, ['userId' => $target['user_id']], $admin);
        $second = $this->json('POST', $path, ['userId' => $target['user_id']], $admin);

        $this->assertSame([201, 200], [$first['status'], $second['status']], $first['raw']);
        $this->assertSame(['profileId', 'propertyId', 'user', 'granted'], array_keys($first['json']['data']));
        $this->assertSame([$site['site_id'], true, false],
            [$first['json']['data']['profileId'], $first['json']['data']['granted'], $second['json']['data']['granted']]);
        $this->assertSame(self::ROW, array_keys($first['json']['data']['user']));
        $this->assertSame(1, $this->countSiteUserRows($site['id']));
    }

    /** A Profile of no Property is granted as one of a Property is; an empty body is refused for its type (415), not a 500. */
    public function testAProfileOfNoPropertyTakesAGrant(): void
    {
        $domain = 'https://owatest-v2noprop-' . $this->tok . '.example.com';
        $site   = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->set('id', $site->generateId($domain));
        $site->set('site_id', $site->generateId($domain));
        $site->set('domain', $domain);
        $site->set('name', 'No Property');
        $this->assertNotFalse($site->create());
        $this->trackForCleanup('base.site', $site->get('id'), 'id');
        $this->trackForCleanup('base.site_user', $site->get('id'), 'site_id');

        $target = $this->makeUser('viewer', 'noprop');
        $admin  = $this->bearer();
        $path   = 'base/v2/profiles/' . $site->get('site_id') . '/users';

        $this->assertSame(415, $this->http('POST', ['owa_rest_params' => $path], $admin)['status']);

        $r = $this->json('POST', $path, ['userId' => $target['user_id']], $admin);

        $this->assertSame(201, $r['status'], $r['raw']);
        $this->assertSame(1, $this->countSiteUserRows($site->get('id')));
    }

    public function testAGrantNamesAProfileAndAUserThatExist(): void
    {
        $site   = $this->makeSite('v2grantbad');
        $target = $this->makeUser('viewer', 'grantbad');
        $admin  = $this->bearer();

        // A path naming no Profile names no Property to be allowed on (403); a user that is not is a refused parameter (400).
        foreach ([
            'base/v2/profiles/owatest-no-such-profile/users' => [['userId' => $target['user_id']], 403],
            'base/v2/profiles/' . $site['site_id'] . '/users' => [['userId' => 'owatest-no-such-user'], 400],
        ] as $path => [$body, $status]) {
            $r = $this->json('POST', $path, $body, $admin);

            $this->assertSame($status, $r['status'], $path . ' ' . $r['raw']);
        }

        $this->assertSame(0, $this->countSiteUserRows($site['id']));
    }

    public function testAGrantNeedsEditSitesOnTheProperty(): void
    {
        $site   = $this->makeSite('v2grantviewer');
        $target = $this->makeUser('viewer', 'grantviewer');

        $this->trackForCleanup('base.site_user', $site['id'], 'site_id');

        $r = $this->json('POST', 'base/v2/profiles/' . $site['site_id'] . '/users', ['userId' => $target['user_id']], $this->bearer('viewer'));

        $this->assertSame(403, $r['status'], $r['raw']);
        $this->assertSame(0, $this->countSiteUserRows($site['id']));
    }

    /** The profile id is the path's; a path with no child route is no route. */
    public function testAGrantIsReachedOnlyAtItsPath(): void
    {
        $site  = $this->makeSite('v2grantpath');
        $admin = $this->bearer();

        foreach (['base/v2/profiles/' . $site['site_id'] . '/nothing', 'base/v2/profiles/' . $site['site_id'] . '/users/x'] as $path) {
            $r = $this->json('POST', $path, ['userId' => 'x'], $admin);

            $this->assertSame(401, $r['status'], $path . ' ' . $r['raw']);
        }
    }
}
