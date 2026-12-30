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

    const NAMES = ['workgroup', 'cluster', 'database', 'region', 'secret_arn', 'db_user', 'cube_active'];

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

    public function testTheModuleIsShippedInactiveWithItsPageAndCommands(): void
    {
        $module = CoreAPI::moduleClassFactory('redshift', 'Module');

        $this->assertSame('redshift', Module::NAME);
        $this->assertNotContains('redshift', CoreAPI::getActiveModules(), 'shipped inactive');
        $this->assertSame(['redshift-check' => 'redshift.checkCli', 'redshift-provision' => 'redshift.provisionCli'],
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
    public function testAPropertyHasARedshiftStoreWhenEveryPropertyOrItSaysSo(): void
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

    public function testAnIncompleteConnectionReachesNoStoreAndSaysWhyOnceForAPropertyWithARedshiftStore(): void
    {
        $log = $this->logDuring(function () {
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
        });

        $this->assertSame('', $log, 'no Redshift reporting store: nothing to say');

        CoreAPI::setSetting('redshift', 'cube_active', true);

        $log = $this->logDuring(function () {
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
            $this->assertNull(Redshift::reachableStore(self::PROPERTY));
        });

        $this->assertSame(1, substr_count($log, 'Property ' . self::PROPERTY . ' has a Redshift reporting store, but no workgroup or cluster is set'));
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
        $this->assertSame('a cluster needs a login secret or a database user.', Redshift::problem());

        CoreAPI::setSetting('redshift', 'db_user', 'owa_user');
        $this->assertSame('', Redshift::problem());
    }

    /**
     * One login, for builds and reports: the secret when one is set.
     *
     * @covers-setting redshift.secret_arn
     */
    public function testOneLoginForBuildsAndReports(): void
    {
        $this->complete();
        $this->assertSame(['database' => 'owa', 'region' => 'eu-west-1', 'workgroup' => 'owa-reports'], Redshift::target());

        CoreAPI::setSetting('redshift', 'secret_arn', self::SECRET);
        $this->assertSame(['database' => 'owa', 'region' => 'eu-west-1', 'workgroup' => 'owa-reports', 'secret_arn' => self::SECRET],
            Redshift::target());
        $this->assertSame(Redshift::connection(), Redshift::store(self::PROPERTY)->reader(), 'the store reads and writes through it');
    }

    public function testTheDataApiPolicyNamesTheWorkgroupTheSecretsAndOwnStatementsOnly(): void
    {
        $this->complete();
        CoreAPI::setSetting('redshift', 'secret_arn', self::SECRET);

        $policy = json_decode(Redshift::dataApiPolicy(), true);
        $by     = array_column($policy['Statement'], null, 'Sid');

        $this->assertSame('arn:aws:redshift-serverless:eu-west-1:123456789012:workgroup/<workgroup-id>', $by['OwaRunStatements']['Resource'],
            'the account from the secret\'s ARN; a workgroup\'s ARN has its id, not its name');
        $this->assertSame(['redshift-data:ExecuteStatement', 'redshift-data:BatchExecuteStatement'], $by['OwaRunStatements']['Action']);
        $this->assertSame('*', $by['OwaReadOwnStatements']['Resource']);
        $this->assertSame(['StringEquals' => ['redshift-data:statement-owner-iam-userid' => '${aws:userid}']],
            $by['OwaReadOwnStatements']['Condition']);
        $this->assertSame(self::SECRET, $by['OwaLoginSecret']['Resource']);
        $this->assertArrayNotHasKey('OwaWorkgroupLogin', $by, 'the login is the secret');

        CoreAPI::setSetting('redshift', 'secret_arn', '');

        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');
        $this->assertSame('redshift-serverless:GetCredentials', $by['OwaWorkgroupLogin']['Action']);
        $this->assertStringContainsString('<account-id>', $by['OwaRunStatements']['Resource'], 'no ARN to read it from');
    }

    /**
     * @covers-setting redshift.db_user
     */
    public function testAClustersPolicyNamesItsDatabaseUser(): void
    {
        $this->complete();
        CoreAPI::setSetting('redshift', 'workgroup', '');
        CoreAPI::setSetting('redshift', 'cluster', 'owa-warehouse');
        CoreAPI::setSetting('redshift', 'db_user', 'owa_user');

        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');

        $this->assertSame('arn:aws:redshift:eu-west-1:<account-id>:cluster:owa-warehouse', $by['OwaRunStatements']['Resource']);
        $this->assertSame([
            'arn:aws:redshift:eu-west-1:<account-id>:dbuser:owa-warehouse/owa_user',
            'arn:aws:redshift:eu-west-1:<account-id>:dbname:owa-warehouse/owa',
        ], $by['OwaClusterLogin']['Resource']);
    }

    /** The policy lets the credentials write, read and delete the build's files: the bucket's, else a placeholder. */
    public function testThePolicyCoversTheBuildsFilesInTheBucket(): void
    {
        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');
        $this->assertSame('arn:aws:s3:::<bucket>/owa/redshift/*', $by['OwaBuildFiles']['Resource']);

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');

        $by = array_column(json_decode(Redshift::dataApiPolicy(), true)['Statement'], null, 'Sid');
        $this->assertSame('arn:aws:s3:::owa-example-bucket/owa/redshift/*', $by['OwaBuildFiles']['Resource']);
        $this->assertSame(['s3:PutObject', 's3:GetObject', 's3:DeleteObject'], $by['OwaBuildFiles']['Action']);
    }

    /** policyFor() is dataApiPolicy() for a connection that is not saved: a cluster with a secret, here. */
    public function testThePolicyForAConnectionNotSaved(): void
    {
        $by = array_column(json_decode(Redshift::policyFor(['cluster' => 'owa-warehouse', 'database' => 'owa', 'region' => 'eu-west-1',
            'secret_arn' => self::SECRET, 'db_user' => ''], 'owa-example-bucket'), true)['Statement'], null, 'Sid');

        $this->assertSame('arn:aws:redshift:eu-west-1:123456789012:cluster:owa-warehouse', $by['OwaRunStatements']['Resource']);
        $this->assertSame(self::SECRET, $by['OwaLoginSecret']['Resource']);
        $this->assertArrayNotHasKey('OwaClusterLogin', $by);
        $this->assertArrayNotHasKey('OwaWorkgroupLogin', $by);
        $this->assertSame('arn:aws:s3:::owa-example-bucket/owa/redshift/*', $by['OwaBuildFiles']['Resource']);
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
