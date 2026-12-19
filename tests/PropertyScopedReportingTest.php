<?php

require_once( __DIR__ . '/AsAdministrator.php' );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

/**
 * Reports are of a Property, and every Profile in it.
 *
 * The cube is per Property. This covers access granted at the Property,
 * report requests that name a Property, and the roster a Profile is reached
 * from, since the site control stops at the Property.
 */
final class PropertyScopedReportingTest extends TestCase
{
    use AsAdministrator;

    /** High and fixed, like the funnel fixtures'. */
    const PROPERTY = 92000080;

    const OTHER_PROPERTY = 92000081;

    /** A Property with no Profile at all. */
    const EMPTY_PROPERTY = 92000082;

    const ONE      = 'psr-one';
    const TWO      = 'psr-two';
    const ARCHIVED = 'psr-archived';
    const OTHER    = 'psr-other';
    const DOOMED   = 'psr-doomed';

    /** @var string[] user_id of each user made, removed afterwards */
    private array $users = [];

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('needs Profiles, Properties and grants');
        }

        $this->dropFixture();

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ([self::PROPERTY, self::OTHER_PROPERTY] as $property) {
            $db->query(sprintf("INSERT INTO owa_property (id, name, domain) VALUES (%d, 'PSR fixture', 'psr.test')", $property));
        }

        $db->query(sprintf("INSERT INTO owa_property (id, name, domain) VALUES (%d, 'PSR empty', '')", self::EMPTY_PROPERTY));

        // Named out of id order, so the roster's ordering is by name.
        // Ids as a Profile's are minted, which is how SitesDelete finds one.
        $entity = \OWA\Core\CoreAPI::entityFactory('base.site');

        foreach ([
            [self::ONE,      self::PROPERTY,       'B profile', null],
            [self::TWO,      self::PROPERTY,       'A profile', null],
            [self::ARCHIVED, self::PROPERTY,       'C profile', time()],
            [self::OTHER,    self::OTHER_PROPERTY, 'Other',     null],
            // Archived until the delete test needs it live.
            [self::DOOMED,   self::PROPERTY,       'D profile', time()],
        ] as [$site, $property, $name, $archived]) {
            $db->query(sprintf("INSERT INTO owa_site (id, site_id, property_id, name, domain, archived_date) VALUES (%s, ?, %d, ?, 'psr.test', ?)",
                $entity->generateId($site), $property), [$site, $name, $archived]);
        }

        \OWA\Module\Base\Entity\Site::forgetAssignedUsers();
    }

    protected function tearDown(): void
    {
        if (owa_test_db_available()) {
            $this->dropFixture();
        }

        \OWA\Module\Base\Entity\Site::forgetAssignedUsers();
    }

    private function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ($this->users as $user_id) {
            $user = \OWA\Core\CoreAPI::entityFactory('base.user');
            $user->load($user_id, 'user_id');

            if ($user->wasPersisted()) {
                $db->query('DELETE FROM owa_site_user WHERE user_id = ?', [$user->get('id')]);
                $user->delete($user_id, 'user_id');
            }
        }

        $this->users = [];

        $entity = \OWA\Core\CoreAPI::entityFactory('base.site');

        foreach ([self::ONE, self::TWO, self::ARCHIVED, self::OTHER, self::DOOMED] as $site) {
            $db->query(sprintf('DELETE FROM owa_site_user WHERE site_id = %s', $entity->generateId($site)));
            $db->query('DELETE FROM owa_site WHERE site_id = ?', [$site]);
        }

        // Profiles a test added to the empty Property.
        foreach ((array) $db->get_results(sprintf('SELECT id FROM owa_site WHERE property_id = %d', self::EMPTY_PROPERTY)) as $row) {
            $db->query('DELETE FROM owa_site_user WHERE site_id = ?', [((array) $row)['id']]);
            $db->query('DELETE FROM owa_site WHERE id = ?', [((array) $row)['id']]);
        }
        foreach ((array) $db->get_results(sprintf('SELECT id FROM owa_goal_event_definition WHERE property_id IN (%d, %d)',
                self::PROPERTY, self::OTHER_PROPERTY)) as $goal) {
            $db->query('DELETE FROM owa_goal_event_definition_condition WHERE goal_event_definition_id = ?', [((array) $goal)['id']]);
            \OWA\Core\CoreAPI::entityFactory('base.goal_event_definition')->delete(((array) $goal)['id']);
        }

        foreach ([self::PROPERTY, self::OTHER_PROPERTY, self::EMPTY_PROPERTY] as $property) {
            owa_test_remove_property($property);
        }
    }

    /** A user of the role granted the given Profiles, as the database holds them. @return array [entity, row id] */
    private function viewer(array $sites, string $role = 'viewer'): array
    {
        $user_id = 'psr-' . substr(md5(uniqid('', true)), 0, 8);

        $um = \OWA\Core\CoreAPI::supportClassFactory('base', 'userManager');
        $this->assertNotFalse($um->createNewUser([
            'user_id' => $user_id, 'role' => $role, 'password' => 'psr-' . uniqid('', true),
            'email_address' => $user_id . '@example.test', 'real_name' => 'PSR probe',
        ]), 'could not create the probe user');

        $this->users[] = $user_id;

        $user = \OWA\Core\CoreAPI::entityFactory('base.user');
        $user->load($user_id, 'user_id');

        foreach ($sites as $site) {
            $grant = \OWA\Core\CoreAPI::entityFactory('base.site_user');
            $grant->set('user_id', $user->get('id'));
            $grant->set('site_id', $this->rowId($site));
            $grant->create();
        }

        return [$user, (int) $user->get('id')];
    }

    private function serviceUser(\OWA\Module\Base\Entity\User $user): \OWA\Module\Base\Classes\ServiceUser
    {
        $su = new \OWA\Module\Base\Classes\ServiceUser();
        $su->loadNewUserByObject($user);

        return $su;
    }

    private function rowId(string $site): int
    {
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row('SELECT id FROM owa_site WHERE site_id = ?', [$site]);

        return (int) $row['id'];
    }

    private function grantedSites(int $user): array
    {
        $out = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
                'SELECT s.site_id FROM owa_site_user g JOIN owa_site s ON s.id = g.site_id WHERE g.user_id = ?', [$user]) as $row) {
            $out[] = ((array) $row)['site_id'];
        }

        sort($out);

        return $out;
    }

    private function data($controller): array
    {
        $p = new ReflectionProperty(\OWA\Core\Controller::class, 'data');

        return (array) $p->getValue($controller);
    }

    // ---------------------------------------------------------------- access

    public function testAGrantOnOneProfileIsAGrantOnItsProperty(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);

        $sites = array_keys($su->getAssignedSites());
        sort($sites);

        $this->assertSame([self::ONE, self::TWO], $sites,
            'the sibling is missing, or an archived Profile or another Property came with it');

        $this->assertTrue($su->isSiteAccessible(self::TWO), 'a sibling of a granted Profile');
        $this->assertFalse($su->isSiteAccessible(self::OTHER), 'a Profile of another Property');
        $this->assertTrue($su->canAccessProperty((string) self::PROPERTY));
        $this->assertFalse($su->canAccessProperty((string) self::OTHER_PROPERTY));
    }

    /** The granted Profiles are one query however many there are, and a missing one keeps its place. */
    public function testTheGrantedProfilesAreReadTogether(): void
    {
        [$user, $id] = $this->viewer([self::ONE, self::TWO, self::ARCHIVED, self::OTHER]);

        // A grant naming a Profile row that is gone.
        \OWA\Core\CoreAPI::dbSingleton()->query('INSERT INTO owa_site_user (user_id, site_id) VALUES (?, ?)', [$id, 1]);

        $su     = new \OWA\Module\Base\Classes\ServiceUser();
        $method = new ReflectionMethod($su, 'loadAssignedSites');
        $p      = new ReflectionProperty($su, 'user');
        $p->setValue($su, $user);

        $db     = \OWA\Core\CoreAPI::dbSingleton();
        $before = $db->num_queries;
        $method->invoke($su);

        $this->assertSame(3, $db->num_queries - $before, 'the grants, their Profiles, and the siblings');

        $sites = array_keys($su->getAssignedSites());
        sort($sites);

        $this->assertSame(['', self::ONE, self::OTHER, self::TWO], $sites,
            'the archived Profile is left out, and the missing one is an empty Site as a load gave');
    }

    public function testAPropertysCapabilitiesAreCheckedAgainstAProfileTheUserMaySee(): void
    {
        [$user] = $this->viewer([self::TWO]);
        $su = $this->serviceUser($user);

        $this->assertContains($su->siteIdForProperty((string) self::PROPERTY), [self::ONE, self::TWO]);
        $this->assertSame('', $su->siteIdForProperty((string) self::OTHER_PROPERTY));
        $this->assertSame('', $su->siteIdForProperty(''));
    }

    public function testAReportIsCheckedAgainstThePropertyItNames(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);

        $check = function (array $params) use ($su): bool {
            $controller = new \OWA\Core\ConfiguredReport($params);
            $m = new ReflectionMethod($controller, 'isCurrentUserCapable');

            return $m->invoke($controller, $su);
        };

        $this->assertTrue($check(['propertyId' => (string) self::PROPERTY]));
        $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY]));

        // A siteId the reader may see cannot carry them into a Property they may not.
        $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY, 'siteId' => self::ONE]));

        // Without a propertyId the site decides, as before.
        $this->assertTrue($check(['siteId' => self::TWO]));
        $this->assertFalse($check(['siteId' => self::OTHER]));
    }

    /**
     * The custom report and funnel lists are refused for a Property the
     * reader has no Profile of, whatever the capability: a viewer of one
     * Property cannot list another's reports by naming its id.
     */
    public function testTheReportListsAreRefusedForAPropertyTheReaderCannotSee(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);

        foreach ([\OWA\Module\Base\Controller\CustomReports::class, \OWA\Module\Base\Controller\Visualizations::class] as $class) {

            $check = function (array $params) use ($su, $class): bool {
                $controller = new $class($params);
                $m = new ReflectionMethod($controller, 'isCurrentUserCapable');

                return $m->invoke($controller, $su);
            };

            $this->assertTrue($check(['propertyId' => (string) self::PROPERTY]), "$class refused the reader's own Property");
            $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY]), "$class opened another Property");
        }
    }

    /**
     * A siteId alone names its Property, so a list that requires a capability
     * not held per site is refused for a Profile of a Property the reader may
     * not see.
     */
    public function testTheReportListsAreRefusedForAProfileOfAPropertyTheReaderCannotSee(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);

        foreach ([\OWA\Module\Base\Controller\CustomReports::class, \OWA\Module\Base\Controller\Visualizations::class] as $class) {

            $check = function (array $params) use ($su, $class): bool {
                $controller = new $class($params);
                $m = new ReflectionMethod($controller, 'isCurrentUserCapable');

                return $m->invoke($controller, $su);
            };

            $this->assertTrue($check(['siteId' => self::TWO]), "$class refused a Profile of the reader's own Property");
            $this->assertFalse($check(['siteId' => self::OTHER]), "$class opened another Property through its Profile");
        }
    }

    /**
     * The Property screens hold edit_sites on the Property they act on. A
     * user who may edit one Property's Profiles cannot reach another Property
     * by sending a siteId of their own beside its propertyId.
     */
    public function testThePropertyScreensAreCheckedAgainstThePropertyTheyActOn(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        foreach ([
            \OWA\Module\Base\Controller\PropertyAccess::class,
            \OWA\Module\Base\Controller\PropertyAccessUpdate::class,
            \OWA\Module\Base\Controller\PropertyEdit::class,
            \OWA\Module\Base\Controller\PropertyProfile::class,
            \OWA\Module\Base\Controller\PropertyProfiles::class,
        ] as $class) {

            $check = function (array $params) use ($su, $class): bool {
                $controller = new $class($params);
                $m = new ReflectionMethod($controller, 'isCurrentUserCapable');

                return $m->invoke($controller, $su);
            };

            $this->assertTrue($check(['propertyId' => (string) self::PROPERTY]), "$class refused the user's own Property");
            $this->assertTrue($check(['propertyId' => (string) self::PROPERTY, 'siteId' => self::TWO]), "$class refused the user's own Property");
            $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY, 'siteId' => self::ONE]),
                "$class acted on another Property through the user's own siteId");
            $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY]), "$class acted on another Property");
            $this->assertFalse($check(['siteId' => self::OTHER]), "$class acted on another Property through its Profile");
        }

        // Adding a Property names no propertyId. It asks create_properties,
        // whatever siteId is sent: edit_sites on the user's own is not enough.
        $maker = $this->serviceUser($user);
        $maker->capabilities[] = 'edit_sites';
        $maker->capabilities[] = 'create_properties';

        foreach ([
            [\OWA\Module\Base\Controller\PropertyEdit::class, ['siteId' => self::ONE, 'name' => 'New']],
            [\OWA\Module\Base\Controller\PropertyProfile::class, ['siteId' => self::ONE]],
            [\OWA\Module\Base\Controller\SitesProfile::class, []],
        ] as [$class, $params]) {
            $add = new $class($params);
            $m   = new ReflectionMethod($add, 'isCurrentUserCapable');

            $this->assertFalse($m->invoke($add, $su), "$class made a Property with edit_sites alone");
            $this->assertTrue($m->invoke($add, $maker), "$class refused create_properties");
        }

        // The Profile screen with a siteId is the Profile's Property's.
        $own = new \OWA\Module\Base\Controller\SitesProfile(['siteId' => self::ONE]);
        $this->assertTrue((new ReflectionMethod($own, 'isCurrentUserCapable'))->invoke($own, $su));
        $other = new \OWA\Module\Base\Controller\SitesProfile(['siteId' => self::OTHER]);
        $this->assertFalse((new ReflectionMethod($other, 'isCurrentUserCapable'))->invoke($other, $maker));

        // Without edit_sites, the user's own Property is refused too.
        $viewer = $this->serviceUser($user);
        $own = new \OWA\Module\Base\Controller\PropertyEdit(['propertyId' => (string) self::PROPERTY]);
        $this->assertFalse((new ReflectionMethod($own, 'isCurrentUserCapable'))->invoke($own, $viewer));
    }

    /** Whether a controller of the class, built from the params, lets the user in. */
    private function admits(string $class, array $params, \OWA\Module\Base\Classes\ServiceUser $su): bool
    {
        $controller = owa_test_controller($class, $params);

        return (bool) (new ReflectionMethod($controller, 'isCurrentUserCapable'))->invoke($controller, $su);
    }

    /**
     * A request's siteId names its own Property. A user who may edit one
     * Property's Profiles cannot open another Property's Profile by sending
     * their own propertyId beside its siteId.
     */
    public function testAPropertyIdBesideAnotherPropertysSiteIdIsRefused(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
            ['propertyId' => (string) self::PROPERTY, 'siteId' => self::OTHER], $su), 'another Property\'s Profile');
        $this->assertTrue($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
            ['propertyId' => (string) self::PROPERTY, 'siteId' => self::TWO], $su), 'a Profile of the Property named');

        // Refused to an administrator too: the two ids name different Properties.
        [$admin] = $this->viewer([], 'admin');
        $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
            ['propertyId' => (string) self::PROPERTY, 'siteId' => self::OTHER], $this->serviceUser($admin)));
    }

    /** A siteId alone is checked on its Profile's Property, a propertyId alone on itself. */
    public function testASiteIdAloneIsOfItsPropertyAndAPropertyIdAloneIsUnchanged(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        $property = function (array $params): string {
            $controller = new \OWA\Module\Base\Controller\SitesProfile($params);

            return (string) (new ReflectionMethod($controller, 'requestPropertyId'))->invoke($controller);
        };

        $this->assertSame((string) self::OTHER_PROPERTY, $property(['siteId' => self::OTHER]));
        $this->assertSame((string) self::PROPERTY, $property(['site_id' => self::TWO]));
        $this->assertSame((string) self::OTHER_PROPERTY, $property(['propertyId' => (string) self::OTHER_PROPERTY]));
        $this->assertSame('', $property([]));

        $this->assertTrue($this->admits(\OWA\Module\Base\Controller\SitesProfile::class, ['siteId' => self::TWO], $su));
        $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class, ['siteId' => self::OTHER], $su));
        $this->assertTrue($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
            ['propertyId' => (string) self::PROPERTY], $su));
        $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
            ['propertyId' => (string) self::OTHER_PROPERTY], $su));
    }

    /** A siteId that is no Profile is refused, alone or beside a propertyId, to anyone. */
    public function testASiteIdThatIsNoProfileIsRefused(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        [$admin] = $this->viewer([], 'admin');

        foreach ([$su, $this->serviceUser($admin)] as $who) {
            $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
                ['siteId' => 'psr-missing'], $who));
            $this->assertFalse($this->admits(\OWA\Module\Base\Controller\SitesProfile::class,
                ['propertyId' => (string) self::PROPERTY, 'siteId' => 'psr-missing'], $who));
        }
    }

    /**
     * Every controller with Property-scoped access refuses a siteId of one
     * Property beside the propertyId of another, and admits the matching
     * pair. Checked as an administrator, who holds every capability, so a
     * refusal is the mismatch.
     */
    public function testEveryPropertyScopedControllerRefusesAMismatchedPair(): void
    {
        [$admin] = $this->viewer([], 'admin');
        $su = $this->serviceUser($admin);

        $root    = dirname(__DIR__);
        $classes = [];

        foreach (array_merge(glob($root . '/modules/*/Controller/*.php'), glob($root . '/Core/*.php')) as $file) {
            $class = preg_match('#/modules/([^/]+)/Controller/#', $file, $m)
                ? 'OWA\\Module\\' . $m[1] . '\\Controller\\' . basename($file, '.php')
                : 'OWA\\Core\\' . basename($file, '.php');

            if (!class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            for ($r = new ReflectionClass($class); $r; $r = $r->getParentClass()) {
                if (in_array(\OWA\Core\PropertyScopedAccess::class, $r->getTraitNames(), true)) {
                    $classes[] = $class;
                    break;
                }
            }
        }

        // The discovery found the trait's users, not nothing.
        foreach ([\OWA\Module\Base\Controller\SitesProfile::class, \OWA\Module\Base\Controller\SitesAdd::class,
                  \OWA\Module\Base\Controller\PropertyAccess::class, \OWA\Module\Base\Controller\OverlayClicks::class,
                  \OWA\Module\Base\Controller\CustomReportMarkFavorite::class, \OWA\Core\ConfiguredReport::class] as $known) {
            $this->assertContains($known, $classes);
        }

        foreach ($classes as $class) {
            $this->assertFalse($this->admits($class, ['propertyId' => (string) self::PROPERTY, 'siteId' => self::OTHER], $su),
                "$class admitted a propertyId beside another Property's siteId");
            $this->assertTrue($this->admits($class, ['propertyId' => (string) self::PROPERTY, 'siteId' => self::ONE], $su),
                "$class refused a propertyId beside a siteId of that Property");
        }

        // add-site takes the Property as property-id= (its earlier name propertyId= too, above).
        $add = \OWA\Module\Base\Controller\SitesAddCli::class;
        $this->assertFalse($this->admits($add, ['property-id' => (string) self::PROPERTY, 'siteId' => self::OTHER], $su),
            'add-site admitted a property-id beside another Property\'s siteId');
        $this->assertTrue($this->admits($add, ['property-id' => (string) self::PROPERTY, 'siteId' => self::ONE], $su),
            'add-site refused a property-id beside a siteId of that Property');
    }

    /**
     * Adding a Profile holds edit_sites on the Property it is added to: the
     * one the request names, else the one its domain is on.
     */
    public function testAddingAProfileIsCheckedAgainstThePropertyItGoesUnder(): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf("UPDATE owa_property SET domain = 'psr-other.test' WHERE id = %d", self::OTHER_PROPERTY));

        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        foreach ([\OWA\Module\Base\Controller\SitesAdd::class, \OWA\Module\Base\Controller\AddSiteRest::class] as $class) {

            $check = function (array $params) use ($su, $class): bool {
                $controller = new $class($params + ['siteId' => self::ONE]);
                $m = new ReflectionMethod($controller, 'isCurrentUserCapable');

                return $m->invoke($controller, $su);
            };

            $this->assertTrue($check(['propertyId' => (string) self::PROPERTY, 'domain' => 'psr.test']), "$class: the user's own Property");
            $this->assertFalse($check(['propertyId' => (string) self::OTHER_PROPERTY, 'domain' => 'psr-new.test']), "$class: another Property by its id");
            $this->assertFalse($check(['domain' => 'https://PSR-other.test/']), "$class: another Property by its domain");
            $this->assertFalse($check(['domain' => 'psr-new.test']), "$class: a new Property with edit_sites alone");
        }

        $su->capabilities[] = 'create_properties';

        foreach ([\OWA\Module\Base\Controller\SitesAdd::class, \OWA\Module\Base\Controller\AddSiteRest::class] as $class) {
            $controller = new $class(['domain' => 'psr-new.test', 'siteId' => self::ONE]);

            $this->assertTrue((new ReflectionMethod($controller, 'isCurrentUserCapable'))->invoke($controller, $su), "$class: a new Property");

            $controller = new $class(['domain' => 'https://PSR-other.test/']);
            $this->assertFalse((new ReflectionMethod($controller, 'isCurrentUserCapable'))->invoke($controller, $su),
                "$class: create_properties reached another Property by its domain");
        }
    }

    /** Deleting a Property asks create_properties, on a Property the user may see. */
    public function testDeletingAPropertyAsksCreateProperties(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        $check = function (string $property) use ($su): bool {
            $controller = new \OWA\Module\Base\Controller\PropertyDelete(['propertyId' => $property]);

            return (new ReflectionMethod($controller, 'isCurrentUserCapable'))->invoke($controller, $su);
        };

        $this->assertFalse($check((string) self::PROPERTY), 'edit_sites deleted the user\'s own Property');

        $su->capabilities[] = 'create_properties';

        $this->assertTrue($check((string) self::PROPERTY));
        $this->assertFalse($check((string) self::OTHER_PROPERTY), 'deleted a Property the user may not see');
    }

    /**
     * A Property with no Profile is open to whoever may make one: no grant can
     * be held on it until its first Profile, the step after making it.
     */
    public function testAPropertyWithNoProfileIsOpenToWhoeverMayCreateOne(): void
    {
        [$user] = $this->viewer([self::ONE]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'edit_sites';

        $check = function (string $class, string $property) use ($su): bool {
            $controller = new $class(['propertyId' => $property, 'domain' => 'psr-empty.test']);

            return (new ReflectionMethod($controller, 'isCurrentUserCapable'))->invoke($controller, $su);
        };

        $classes = [
            \OWA\Module\Base\Controller\PropertyEdit::class,
            \OWA\Module\Base\Controller\PropertyProfile::class,
            \OWA\Module\Base\Controller\SitesProfile::class,
            \OWA\Module\Base\Controller\SitesAdd::class,
            \OWA\Module\Base\Controller\PropertyDelete::class,
        ];

        foreach ($classes as $class) {
            $this->assertFalse($check($class, (string) self::EMPTY_PROPERTY), "$class: an empty Property with edit_sites alone");
        }

        $su->capabilities[] = 'create_properties';

        foreach ($classes as $class) {
            $this->assertTrue($check($class, (string) self::EMPTY_PROPERTY), "$class: an empty Property with create_properties");
            $this->assertFalse($check($class, '92000099'), "$class: a Property that does not exist");
        }
    }

    /** A Profile's maker who is not an administrator is granted it, and so its Property. */
    public function testWhoeverAddsAProfileIsGrantedIt(): void
    {
        [$user, $id] = $this->viewer([]);
        $su = $this->serviceUser($user);
        $su->capabilities[] = 'create_properties';

        $service = \OWA\Core\CoreAPI::serviceSingleton();
        $was     = $service->current_user;
        $service->current_user = $su;

        try {
            $controller = new \OWA\Module\Base\Controller\SitesAdd([
                'propertyId' => (string) self::EMPTY_PROPERTY, 'name' => 'PSR app',
                'streamType' => \OWA\Module\Base\Entity\Site::STREAM_APP, 'appId' => 'test.psr.empty',
            ]);
            $controller->action();
        } finally {
            $service->current_user = $was;
        }

        $site = $this->data($controller)['site'] ?? [];
        $this->assertNotEmpty($site['site_id'] ?? '', 'no Profile was made');
        $this->assertSame([(string) $site['site_id']], $this->grantedSites($id));
        $this->assertContains($id, \OWA\Module\Base\Classes\PropertyGrants::userIds((string) self::EMPTY_PROPERTY));
    }

    public function testPropertyAccessShowsAGrantOnAnyProfile(): void
    {
        [, $id] = $this->viewer([self::TWO]);

        $this->assertContains($id, \OWA\Module\Base\Classes\PropertyGrants::userIds((string) self::PROPERTY));
        $this->assertNotContains($id, \OWA\Module\Base\Classes\PropertyGrants::userIds((string) self::OTHER_PROPERTY));
    }

    public function testPropertyAccessWritesEveryProfile(): void
    {
        [, $granted]   = $this->viewer([]);
        [, $untouched] = $this->viewer([self::ONE]);

        // Rendered both, ticked the first: the second is revoked, the first granted.
        \OWA\Module\Base\Classes\PropertyGrants::apply((string) self::PROPERTY, [$granted, $untouched], [$granted]);

        $this->assertSame([self::ARCHIVED, self::DOOMED, self::ONE, self::TWO], $this->grantedSites($granted),
            'every Profile, archived ones included, so a restore comes back with the Property\'s grants');
        $this->assertSame([], $this->grantedSites($untouched));

        // A user the form did not render is left alone.
        [, $unrendered] = $this->viewer([self::ONE]);
        \OWA\Module\Base\Classes\PropertyGrants::apply((string) self::PROPERTY, [$granted], []);

        $this->assertSame([self::ONE], $this->grantedSites($unrendered));
        $this->assertSame([], $this->grantedSites($granted));
    }

    public function testTheAccessSaveReturnsToTheAccessScreen(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyAccessUpdate([
            'propertyId' => (string) self::PROPERTY, 'rendered_users' => [], 'allowed_users' => [],
        ]);
        $controller->action();

        $data = $this->data($controller);

        $this->assertSame('base.propertyAccess', $data['do'] ?? null);
        $this->assertSame((string) self::PROPERTY, $data['propertyId'] ?? null);
        $this->assertSame(3217, $data['status_code'] ?? null);
    }

    // --------------------------------------------------------------- reports

    public function testAReportScreenIsOfThePropertyItsSiteIdNames(): void
    {
        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole('admin');
        $user->setAuthStatus(true);

        $data = (array) (new \OWA\Module\Base\Controller\Report(
            ['reportId' => 'pages', 'siteId' => self::TWO, 'period' => 'last_seven_days']))->doAction();

        $this->assertSame((string) self::PROPERTY, $data['params']['propertyId'] ?? null);
        $this->assertSame((string) self::PROPERTY, $data['currentPropertyId'] ?? null);
        $this->assertArrayNotHasKey('siteId', $data['params'],
            'the screen kept the siteId, so its links would carry one Profile');
    }

    public function testTheHeatmapsQueryKeepsASiteIdAsAFilter(): void
    {
        $c   = new \OWA\Module\Base\Controller\OverlayClicks(['pagePath' => '/a', 'siteId' => self::TWO, 'period' => 'today']);
        $rsm = (new ReflectionMethod($c, 'runner'))->invoke($c)->resultSetManager();

        $this->assertSame(self::TWO, $rsm->query_params['siteId'] ?? null,
            'the heatmap of one Profile would plot the whole Property\'s clicks');

        $p = new ReflectionProperty(\OWA\Core\ReportController::class, 'filters_by_site');
        $this->assertFalse($p->getValue(new \OWA\Core\ConfiguredReport([])));
    }

    public function testAQueryOfAPropertyIsNotNarrowedToAProfile(): void
    {
        $property = new ReflectionMethod(\OWA\Module\Base\Classes\ResultSetManager::class, 'propertyIdForRequest');

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager();
        $rsm->setPropertyId((string) self::PROPERTY);

        $this->assertSame((string) self::PROPERTY, $property->invoke($rsm));
        $this->assertEmpty($rsm->getFilter('siteId'), 'a Property query was narrowed to a Profile');

        // A siteId narrows it; with no propertyId it also names the cube.
        $filtered = new \OWA\Module\Base\Classes\ResultSetManager();
        $filtered->setSiteId(self::TWO);

        $this->assertSame((string) self::PROPERTY, $property->invoke($filtered));
        $this->assertSame(self::TWO, $filtered->getFilter('siteId')['value'] ?? null);
    }

    // ---------------------------------------------------------------- roster

    public function testTheRosterListsLiveProfilesByName(): void
    {
        $this->assertSame(['A profile', 'B profile'], array_column(
            \OWA\Module\Base\Controller\PropertyProfiles::rowsFor((string) self::PROPERTY), 'name'));
    }

    public function testDeletingAProfileReturnsToItsRoster(): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query("UPDATE owa_site SET archived_date = NULL WHERE site_id = ?", [self::DOOMED]);

        $controller = new \OWA\Module\Base\Controller\SitesDelete(['siteId' => self::DOOMED]);
        $controller->action();

        $data = $this->data($controller);

        $this->assertSame('base.propertyProfiles', $data['do'] ?? null);
        $this->assertSame((string) self::PROPERTY, $data['propertyId'] ?? null);
    }

    public function testTheProfileGroupIsOnlyOnAProfilesOwnScreens(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile([]);

        $nav = new ReflectionMethod(\OWA\Core\Controller::class, 'getHierarchyNav');

        $property = (array) self::asAdministrator(fn () => $nav->invoke($controller, '', (string) self::PROPERTY));

        $this->assertArrayNotHasKey('Observation Profile', $property,
            'a Property screen offers one Profile\'s screens');

        // Access needs only the Property now.
        $access = array_column($property['Property'], 'params', 'do')['base.propertyAccess'] ?? null;
        $this->assertSame(['propertyId' => (string) self::PROPERTY], $access);

        $this->assertArrayHasKey('Observation Profile', (array) self::asAdministrator(fn () => $nav->invoke($controller, self::ONE, '')));
    }

    // ------------------------------------------- Property-addressed screens

    public function testAPropertyScreenResolvesItsProperty(): void
    {
        $controller = new \OWA\Module\Base\Controller\GoalEventDefinitions([]);
        $m = new ReflectionMethod(\OWA\Core\Controller::class, 'resolveCurrentPropertyId');

        $this->assertSame((string) self::OTHER_PROPERTY, $m->invoke($controller, (string) self::OTHER_PROPERTY, self::ONE),
            'a named Property wins over a siteId');
        $this->assertSame((string) self::PROPERTY, $m->invoke($controller, '', self::TWO),
            'an old link naming a Profile lands on its Property');
    }

    public function testGoalEventDefinitionsAndCustomDimensionsAreReachedByTheProperty(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile([]);

        $nav = new ReflectionMethod(\OWA\Core\Controller::class, 'getHierarchyNav');

        // No Profile in context, and a Property with no Profile.
        $params = array_column((array) self::asAdministrator(fn () => $nav->invoke($controller, '', '7000000000000099'))['Property'], 'params', 'do');

        $this->assertSame(['propertyId' => '7000000000000099'], $params['base.goalEventDefinitions'] ?? null);
        $this->assertSame(['propertyId' => '7000000000000099'], $params['base.customDimensions'] ?? null);
    }

    private function goalEventDefinitionSave(array $params): \OWA\Module\Base\Controller\GoalEventDefinitionSave
    {
        return new \OWA\Module\Base\Controller\GoalEventDefinitionSave($params + [
            'name' => 'PSR_goal', 'triggerEvent' => 'page_view',
            'conditionProperty' => ['page_path'], 'conditionOperator' => ['eq'], 'conditionValue' => ['/thanks'],
        ]);
    }

    private function refuses(\OWA\Core\Controller $controller): bool
    {
        $controller->validate();

        $v = new ReflectionProperty(\OWA\Core\Controller::class, 'v');
        $validator = $v->getValue($controller);
        $validator->doValidations();

        return (bool) $validator->hasErrors;
    }

    public function testAGoalEventDefinitionIsSavedToTheProperty(): void
    {
        $this->assertTrue($this->refuses($this->goalEventDefinitionSave([])), 'saved with no Property');
        $this->assertTrue($this->refuses($this->goalEventDefinitionSave(['propertyId' => '7000000000000099'])),
            'saved to a Property that does not exist');

        $save = $this->goalEventDefinitionSave(['propertyId' => (string) self::PROPERTY]);
        $this->assertFalse($this->refuses($save));
        $save->action();

        $data = $this->data($save);

        $this->assertSame('base.goalEventDefinitions', $data['do'] ?? null);
        $this->assertSame((string) self::PROPERTY, $data['propertyId'] ?? null);
        $this->assertSame(3219, $data['status_code'] ?? null);

        $listed = \OWA\Module\Base\Controller\GoalEventDefinitions::listForProperty((string) self::PROPERTY);
        $this->assertSame(['PSR_goal'], array_column($listed, 'name'));

        $delete = new \OWA\Module\Base\Controller\GoalEventDefinitionDelete([
            'goalEventDefinitionId' => $listed[0]['id'], 'propertyId' => (string) self::PROPERTY]);
        $delete->action();

        $data = $this->data($delete);

        $this->assertSame((string) self::PROPERTY, $data['propertyId'] ?? null);
        $this->assertSame(3220, $data['status_code'] ?? null);
        $this->assertSame([], \OWA\Module\Base\Controller\GoalEventDefinitions::listForProperty((string) self::PROPERTY));
    }
}
