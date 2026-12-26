<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Redshift\Classes\Redshift;
use OWA\Module\Redshift\Classes\RedshiftStore;
use OWA\Module\Redshift\Module;

/**
 * The Redshift module: its registrations, the store each Property gets, the
 * two logins, and the policies its page shows. No database and no AWS.
 */
final class RedshiftModuleTest extends TestCase
{
    const PROPERTY = '7797000000000001';

    const NAMES = ['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'read_db_user', 'load_secret_arn',
        'load_db_user', 'copy_role_arn', 'cube_active'];

    const SECRET = 'arn:aws:secretsmanager:us-east-1:123456789012:secret:owa-reports-AbCdEf';

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var array<string, mixed> */
    private $listeners;

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->was[$name] = CoreAPI::getSetting('redshift', $name);
            CoreAPI::setSetting('redshift', $name, $name === 'cube_active' ? false : '');
        }

        $this->was['base.aws_region']     = CoreAPI::getSetting('base', 'aws_region');
        $this->was['base.aws_s3_bucket']  = CoreAPI::getSetting('base', 'aws_s3_bucket');
        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        $this->listeners = CoreAPI::getEventDispatch()->listenersByFilterType;

        Redshift::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $name => $value) {
            str_starts_with($name, 'base.')
                ? CoreAPI::setSetting('base', substr($name, 5), $value)
                : CoreAPI::setSetting('redshift', $name, $value);
        }

        CoreAPI::getEventDispatch()->listenersByFilterType = $this->listeners;

        Redshift::forget();
    }

    public function testTheModuleIsShippedInactiveWithItsPageAndCommand(): void
    {
        $module = CoreAPI::moduleClassFactory('redshift', 'Module');

        $this->assertSame('redshift', Module::NAME);
        $this->assertNotContains('redshift', CoreAPI::getActiveModules(), 'shipped inactive');
        $this->assertSame(['redshift-check' => 'redshift.checkCli'],
            (array) (new ReflectionProperty(Module::class, 'cli_commands'))->getValue($module));
        $this->assertTrue(\OWA\Module\Redshift\Controller\RedshiftCheckCli::QUEUEABLE, 'Check access queues it');

        $this->assertSame(['install', 'property'], CoreAPI::configSingleton()->scopesFor('redshift', 'cube_active'));
    }

    public function testTheStoreIsAddedOnlyByRegisterFilters(): void
    {
        $module = CoreAPI::moduleClassFactory('redshift', 'Module');

        $this->assertNotContains(Redshift::class . '::cubeStores', $this->listenersOf('cube_stores'), 'not by building the module');
        $this->assertArrayNotHasKey('redshift', Cubes::storeTypes());

        $module->registerFilters();

        $this->assertContains(Redshift::class . '::cubeStores', $this->listenersOf('cube_stores'));

        $types = Cubes::storeTypes();

        $this->assertSame(['mysql', 'redshift'], array_keys($types));
        $this->assertSame('Amazon Redshift', $types['redshift']['label']);
        $this->assertSame('redshift.optionsRedshift', $types['redshift']['page'], 'its switch is on its page');
    }

    /**
     * @covers-setting redshift.cube_active
     */
    public function testAPropertyIsKeptInRedshiftWhenEveryPropertyOrItSaysSo(): void
    {
        $this->assertFalse(Redshift::activeFor(self::PROPERTY));

        CoreAPI::setSetting('redshift', 'cube_active', true);

        $this->assertTrue(Redshift::activeFor(self::PROPERTY), 'every Property');
    }

    public function testAPropertyGetsOneStoreForTheProcess(): void
    {
        $this->complete();

        $store = Redshift::reachableStore(self::PROPERTY);

        $this->assertInstanceOf(RedshiftStore::class, $store);
        $this->assertSame(self::PROPERTY, $store->propertyId());
        $this->assertSame(Cubes::tableFor(self::PROPERTY), $store->table());
        $this->assertSame($store, Redshift::reachableStore(self::PROPERTY), 'its days are read once');
    }

    public function testAnIncompleteConnectionReachesNoStoreAndSaysWhyOnceForAPropertyKeptThere(): void
    {
        $log = $this->logDuring(function () {
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
        });

        $this->assertSame('', $log, 'not kept there: nothing to say');

        CoreAPI::setSetting('redshift', 'cube_active', true);

        $log = $this->logDuring(function () {
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
        });

        $this->assertSame(1, substr_count($log, 'Property ' . self::PROPERTY . ' is kept in Redshift, but no workgroup or cluster is set'));
    }

    /**
     * @covers-setting redshift.workgroup
     * @covers-setting redshift.cluster
     * @covers-setting redshift.database
     * @covers-setting redshift.region
     */
    public function testWhatAConnectionNeeds(): void
    {
        $this->assertSame('no workgroup or cluster is set on the Redshift page.', Redshift::problem());

        CoreAPI::setSetting('redshift', 'workgroup', 'owa-reports');
        CoreAPI::setSetting('redshift', 'cluster', 'owa-warehouse');
        $this->assertStringContainsString('set one', Redshift::problem());

        CoreAPI::setSetting('redshift', 'cluster', '');
        $this->assertSame('no database is set on the Redshift page.', Redshift::problem());

        CoreAPI::setSetting('redshift', 'database', 'owa');
        CoreAPI::setSetting('base', 'aws_region', '');
        if (\OWA\Core\Aws::defaultRegion() === null || \OWA\Core\Aws::defaultRegion() === '') {
            $this->assertStringContainsString('no region is set', Redshift::problem());
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        $this->assertSame('', Redshift::problem(), 'a workgroup logs in as the IAM identity');

        CoreAPI::setSetting('redshift', 'workgroup', '');
        CoreAPI::setSetting('redshift', 'cluster', 'owa-warehouse');
        $this->assertSame('a cluster needs a reports login secret or database user.', Redshift::problem());

        CoreAPI::setSetting('redshift', 'read_db_user', 'owa_reader');
        $this->assertSame('', Redshift::problem(), 'the build login is the reports login');
    }

    /**
     * @covers-setting redshift.read_secret_arn
     * @covers-setting redshift.load_secret_arn
     */
    public function testTheBuildLoginIsItsOwnWhenSetAndTheReportsLoginOtherwise(): void
    {
        $this->complete();
        CoreAPI::setSetting('redshift', 'read_secret_arn', self::SECRET);

        $read = ['database' => 'owa', 'region' => 'eu-west-1', 'workgroup' => 'owa-reports', 'secret_arn' => self::SECRET];

        $this->assertSame($read, Redshift::target('read'));
        $this->assertSame($read, Redshift::target('load'));

        CoreAPI::setSetting('redshift', 'load_secret_arn', str_replace('reports', 'build', self::SECRET));

        $this->assertSame(str_replace('reports', 'build', self::SECRET), Redshift::target('load')['secret_arn']);
        $this->assertSame(self::SECRET, Redshift::target('read')['secret_arn']);
    }

    public function testTheDataApiPolicyNamesTheWorkgroupTheSecretsAndOwnStatementsOnly(): void
    {
        $this->complete();
        CoreAPI::setSetting('redshift', 'read_secret_arn', self::SECRET);

        $policy = json_decode(Redshift::dataApiPolicy(), true);
        $by     = array_column($policy['Statement'], null, 'Sid');

        $this->assertSame('arn:aws:redshift-serverless:eu-west-1:123456789012:workgroup/<workgroup-id>', $by['OwaRunStatements']['Resource'],
            'the account from the secret\'s ARN; a workgroup\'s ARN has its id, not its name');
        $this->assertSame(['redshift-data:ExecuteStatement', 'redshift-data:BatchExecuteStatement'], $by['OwaRunStatements']['Action']);
        $this->assertSame('*', $by['OwaReadOwnStatements']['Resource']);
        $this->assertSame(['StringEquals' => ['redshift-data:statement-owner-iam-userid' => '${aws:userid}']],
            $by['OwaReadOwnStatements']['Condition']);
        $this->assertSame(self::SECRET, $by['OwaLoginSecrets']['Resource']);
        $this->assertArrayNotHasKey('OwaWorkgroupLogin', $by, 'both logins are the secret');

        CoreAPI::setSetting('redshift', 'load_secret_arn', '');
        CoreAPI::setSetting('redshift', 'read_secret_arn', '');

        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');
        $this->assertSame('redshift-serverless:GetCredentials', $by['OwaWorkgroupLogin']['Action']);
        $this->assertStringContainsString('<account-id>', $by['OwaRunStatements']['Resource'], 'no ARN to read it from');
    }

    /**
     * @covers-setting redshift.read_db_user
     * @covers-setting redshift.load_db_user
     */
    public function testAClustersPolicyNamesItsDatabaseUsers(): void
    {
        $this->complete();
        CoreAPI::setSetting('redshift', 'workgroup', '');
        CoreAPI::setSetting('redshift', 'cluster', 'owa-warehouse');
        CoreAPI::setSetting('redshift', 'read_db_user', 'owa_reader');
        CoreAPI::setSetting('redshift', 'load_db_user', 'owa_builder');

        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');

        $this->assertSame('arn:aws:redshift:eu-west-1:<account-id>:cluster:owa-warehouse', $by['OwaRunStatements']['Resource']);
        $this->assertSame([
            'arn:aws:redshift:eu-west-1:<account-id>:dbuser:owa-warehouse/owa_reader',
            'arn:aws:redshift:eu-west-1:<account-id>:dbuser:owa-warehouse/owa_builder',
            'arn:aws:redshift:eu-west-1:<account-id>:dbname:owa-warehouse/owa',
        ], $by['OwaClusterLogin']['Resource']);
    }

    /**
     * @covers-setting redshift.copy_role_arn
     */
    public function testDaysAreLoadedByCopyOnlyWithABucketAndARole(): void
    {
        $this->assertSame('insert', Redshift::loadMethod());
        $this->assertSame('', Redshift::copyRolePolicy());

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        $this->assertSame('insert', Redshift::loadMethod(), 'no role');

        CoreAPI::setSetting('redshift', 'copy_role_arn', 'arn:aws:iam::123456789012:role/owa-redshift-copy');
        $this->assertSame('copy', Redshift::loadMethod());

        $by = array_column(json_decode(Redshift::copyRolePolicy(), true)['Statement'], null, 'Sid');
        $this->assertSame('arn:aws:s3:::owa-example-bucket/' . \OWA\Core\Aws::s3Prefix() . 'redshift/*', $by['OwaReadBuildFiles']['Resource']);
        $this->assertSame('s3:GetObject', $by['OwaReadBuildFiles']['Action']);

        $trust = json_decode(Redshift::copyRoleTrust(), true);
        $this->assertContains('redshift.amazonaws.com', $trust['Statement'][0]['Principal']['Service']);
    }

    /**
     * Installing activates it at its schema; deactivating leaves the store
     * filter unregistered for the next boot.
     *
     * @covers-setting redshift.is_active
     * @covers-setting redshift.schema_version
     */
    public function testItInstallsAndDeactivates(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('installing a module writes its settings');
        }

        $s = CoreAPI::serviceSingleton();

        try {
            $this->assertTrue(CoreAPI::installModule('redshift', $problem), (string) $problem);
            $this->assertTrue((bool) CoreAPI::getSetting('redshift', 'is_active'));
            $this->assertSame(1, (int) CoreAPI::getSetting('redshift', 'schema_version'));
            $this->assertTrue($s->loadModule(CoreAPI::moduleClassFactory('redshift', 'Module')));
            $s->loadCliCommands();
            $this->assertSame('redshift.checkCli', $s->getCliCommandClass('redshift-check'), 'loaded: its command');
        } finally {
            $this->assertTrue(CoreAPI::deactivateModule('redshift'));
            unset($s->modules['redshift']);
            $s->loadCliCommands();
        }

        $this->assertFalse((bool) CoreAPI::getSetting('redshift', 'is_active'));
    }

    // ---- helpers ------------------------------------------------------------

    private function complete(): void
    {
        CoreAPI::setSetting('redshift', 'workgroup', 'owa-reports');
        CoreAPI::setSetting('redshift', 'database', 'owa');
        CoreAPI::setSetting('redshift', 'region', 'eu-west-1');
    }

    /** @return list<mixed> */
    private function listenersOf(string $filter): array
    {
        $d   = CoreAPI::getEventDispatch();
        $out = [];

        foreach ($d->listenersByFilterType[$filter] ?? [] as $ids) {
            foreach ($ids as $id) {
                $out[] = $d->listeners[$id];
            }
        }

        return $out;
    }

    /** What the error log is given while $fn runs. */
    private function logDuring(callable $fn): string
    {
        $e      = CoreAPI::errorSingleton();
        $p      = new ReflectionProperty($e, 'sinks');
        $was    = $p->getValue($e);
        $stream = fopen('php://memory', 'w+');
        $p->setValue($e, [['path' => null, 'stream' => $stream]]);

        try {
            $fn();
        } finally {
            $p->setValue($e, $was);
        }

        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
