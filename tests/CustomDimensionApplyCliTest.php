<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Dimensions;
use OWA\Module\Base\Controller\CustomDimensionDeregisterCli as DeregisterCli;
use OWA\Module\Base\Controller\CustomDimensionRegisterCli as RegisterCli;

/**
 * cmd=custom-dimension-apply's summary, and the register and de-register
 * commands that change what it applies. The reconcile itself is
 * CustomDimensionBuildTest's.
 */
final class CustomDimensionApplyCliTest extends CliControllerTestCase
{
    use CapturesLog;

    const PROPERTY = 7776000000000001;

    /** @var mixed Dimensions' measured capacity before the test */
    private $capacityWas = null;

    private bool $fixture = false;

    protected function setUp(): void
    {
        parent::setUp();

        \OWA\Core\CoreAPI::entityFactory('base.job_lock')->createTable();
    }

    protected function tearDown(): void
    {

        if ($this->fixture) {

            (new ReflectionProperty(Dimensions::class, 'capacity'))->setValue(null, $this->capacityWas);
            $this->removeFixture();
            $this->fixture = false;
        }

        parent::tearDown();
    }

    /** A Property with a cube, and room on it for 20 dimensions without measuring. */
    private function propertyWithACube(): void
    {

        $this->removeFixture();
        $this->fixture = true;

        $property = \OWA\Core\CoreAPI::entityFactory('base.property');
        $property->setProperties(['id' => self::PROPERTY, 'name' => 'Custom dimension CLI fixture',
            'domain' => owa_test_property_domain(self::PROPERTY),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);

        $this->assertTrue((bool) $property->create(), 'creating the Property failed');
        $this->assertTrue(Cubes::create(self::PROPERTY), 'creating the fixture cube failed');
        Cubes::forgetExistence();

        $capacity = new ReflectionProperty(Dimensions::class, 'capacity');
        $this->capacityWas = $capacity->getValue();
        $capacity->setValue(null, [(string) self::PROPERTY => 20]);
    }

    private function removeFixture(): void
    {

        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DELETE FROM %s WHERE property_id = ?',
            \OWA\Core\CoreAPI::entityFactory('base.custom_dimension')->getTableName()), [(string) self::PROPERTY]);
        owa_test_remove_property(self::PROPERTY);
        Cubes::forgetExistence();
        \OWA\Module\Base\Classes\DimensionRegistry::forget(self::PROPERTY);
    }

    /** @return list<string> the keys registered against the Property, sorted */
    private static function registeredKeys(): array
    {

        // forProperty() orders by id, a hash of the column name, not by when each was registered.
        $keys = array_map(fn ($row) => (string) $row['dimension_key'], Dimensions::forProperty(self::PROPERTY));
        sort($keys);

        return $keys;
    }

    /** @return list<string> the cube's custom dimension columns */
    private static function cubeColumns(): array
    {

        $columns = Dimensions::registeredColumnsOf(self::PROPERTY);
        sort($columns);

        return $columns;
    }

    /** @return array{0: \OWA\Core\Controller\Cli, 1: string} the command, run, and what it logged */
    private function runCli(string $class, array $params): array
    {

        \OWA\Core\Controller\Cli::$exit_code = 0;

        $cli = new $class($params);

        return [$cli, $this->saidDuring(fn () => $cli->doAction())];
    }

    public function testRegisteringRecordsEachKeyAndAddsItsColumn(): void
    {

        $this->propertyWithACube();

        [$cli, $log] = $this->runCli(RegisterCli::class,
            ['property' => (string) self::PROPERTY, 'key' => 'plan,tier', 'scope' => 'event']);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertSame(['plan', 'tier'], self::registeredKeys());
        $this->assertSame([Dimensions::columnFor('plan'), Dimensions::columnFor('tier')], self::cubeColumns());
        $this->assertStringContainsString('Recorded 2 dimensions for ' . Cubes::tableFor(self::PROPERTY) . '.', $log);
    }

    public function testADeferredRegistrationIsRecordedWithoutItsColumn(): void
    {

        $this->propertyWithACube();

        [$cli, $log] = $this->runCli(RegisterCli::class,
            ['property' => (string) self::PROPERTY, 'key' => 'plan', 'scope' => 'event', 'defer' => true]);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertSame(['plan'], self::registeredKeys());
        $this->assertSame([], self::cubeColumns());
        $this->assertStringContainsString('Deferred: the column goes on at the next reporting update', $log);
    }

    public function testADryRunRegistersNothing(): void
    {

        $this->propertyWithACube();

        [$cli, $log] = $this->runCli(RegisterCli::class,
            ['property' => (string) self::PROPERTY, 'key' => 'plan', 'scope' => 'event', 'dry-run' => true]);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertSame([], self::registeredKeys());
        $this->assertSame([], self::cubeColumns());
        $this->assertStringContainsString('Would record ' . Dimensions::columnFor('plan'), $log);
    }

    public function testDeregisteringRemovesTheRegistrationAndTheColumn(): void
    {

        $this->propertyWithACube();
        $this->runCli(RegisterCli::class, ['property' => (string) self::PROPERTY, 'key' => 'plan,tier', 'scope' => 'event']);

        [$cli, $log] = $this->runCli(DeregisterCli::class, ['property' => (string) self::PROPERTY, 'key' => 'plan']);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertSame(['tier'], self::registeredKeys());
        $this->assertSame([Dimensions::columnFor('tier')], self::cubeColumns());
        $this->assertStringContainsString('plan de-registered.', $log);
    }

    public function testADeferredDeregistrationLeavesTheColumn(): void
    {

        $this->propertyWithACube();
        $this->runCli(RegisterCli::class, ['property' => (string) self::PROPERTY, 'key' => 'plan', 'scope' => 'event']);

        [$cli] = $this->runCli(DeregisterCli::class,
            ['property' => (string) self::PROPERTY, 'key' => 'plan', 'defer' => true]);

        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code, $cli->getCliOutcome()['message']);
        $this->assertSame([], self::registeredKeys());
        $this->assertSame([Dimensions::columnFor('plan')], self::cubeColumns(), 'dropped at the next reporting update');
    }

    public function testDeregisteringAnUnregisteredKeyFailsAndChangesNothing(): void
    {

        $this->propertyWithACube();
        $this->runCli(RegisterCli::class, ['property' => (string) self::PROPERTY, 'key' => 'plan', 'scope' => 'event']);

        [$cli] = $this->runCli(DeregisterCli::class, ['property' => (string) self::PROPERTY, 'key' => 'tier']);

        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_FAILED, \OWA\Core\Controller\Cli::$exit_code);
        $this->assertSame('tier is not registered against Property ' . self::PROPERTY . '.', $cli->getCliOutcome()['message']);
        $this->assertSame(['plan'], self::registeredKeys());
        $this->assertSame([Dimensions::columnFor('plan')], self::cubeColumns());
    }

    /**
     * A cube whose lock is held is counted as busy, not as matching its
     * registry, and the run exits 0: the build holding the lock reconciles
     * before it builds.
     */
    public function testABusyCubeIsCountedSeparately(): void
    {
        $table = 'owa_test_busy_cube_' . $this->tok;
        $build = new \OWA\Module\Base\Classes\JobLease('cube-build:' . $table);

        $this->assertTrue($build->acquire(600));

        $apply = new class([]) extends \OWA\Module\Base\Controller\CustomDimensionApplyCli {
            public static $table;
            protected function cubesToApply($only) { return ['1' => self::$table]; }
        };
        $apply::$table = $table;

        try {
            $log = $this->saidDuring(fn () => $apply->doAction());
        } finally {
            $build->release();
        }

        $this->assertStringContainsString($table . ' is busy; its next reporting update will apply these.', $log);
        $this->assertStringContainsString('1 cube busy: its next reporting update will apply the columns. 0 changed.', $log);
        $this->assertStringNotContainsString('already matches its registry', $log);
        $this->assertSame('ok', $apply->getCliOutcome()['outcome']);
        $this->assertSame(0, \OWA\Core\Controller\Cli::$exit_code);
    }
}
