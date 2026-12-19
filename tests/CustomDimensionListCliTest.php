<?php

require_once __DIR__ . '/CliControllerTestCase.php';
require_once __DIR__ . '/CapturesLog.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Core\Controller\Cli;
use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Dimensions;
use OWA\Module\Base\Controller\CustomDimensionListCli;

/**
 * cmd=custom-dimension-list property=<id>: the cube's registrations, the room
 * left on it, and the total; a Property with no cube is told so.
 *
 * The cube's room is set rather than measured, so no scratch table is altered.
 */
final class CustomDimensionListCliTest extends CliControllerTestCase
{

    use CapturesLog;

    const WITH_CUBE = 7776100000000001;
    const NO_CUBE   = 7776100000000002;

    /** @var mixed */
    private $capacityWas = null;

    private bool $fixture = false;

    protected function setUp(): void
    {

        parent::setUp();

        $this->removeFixture();
        $this->fixture = true;

        foreach ([self::WITH_CUBE, self::NO_CUBE] as $id) {

            $property = \OWA\Core\CoreAPI::entityFactory('base.property');
            $property->setProperties(['id' => $id, 'name' => 'Dimension list ' . $id,
                'domain' => owa_test_property_domain($id),
                'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time()]);
            $this->assertTrue((bool) $property->create(), "creating Property $id failed");
        }

        $this->assertTrue(Cubes::create(self::WITH_CUBE), 'creating the fixture cube failed');
        Cubes::forgetExistence();

        $capacity = new ReflectionProperty(Dimensions::class, 'capacity');
        $this->capacityWas = $capacity->getValue();
        $capacity->setValue(null, [(string) self::WITH_CUBE => 20, (string) self::NO_CUBE => 20]);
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

    private function removeFixture(): void
    {

        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DELETE FROM %s WHERE property_id IN (?, ?)',
            \OWA\Core\CoreAPI::entityFactory('base.custom_dimension')->getTableName()),
            [(string) self::WITH_CUBE, (string) self::NO_CUBE]);

        foreach ([self::WITH_CUBE, self::NO_CUBE] as $id) {

            owa_test_remove_property($id);
        }

        Cubes::forgetExistence();
    }

    /** @return string what the command logged */
    private function list(string $property): string
    {

        Cli::$exit_code = 0;

        $cli = new CustomDimensionListCli(['property' => $property]);
        $out = $this->outputDuring(fn () => $cli->doAction());

        $this->assertSame(0, Cli::$exit_code, $cli->getCliOutcome()['message']);

        return $out;
    }

    public function testAPropertysRegistrationsAndRoomAreListed(): void
    {

        $registered = Dimensions::register((string) self::WITH_CUBE,
            [['key' => 'plan', 'scope' => 'event', 'type' => 'string', 'label' => 'Plan']]);
        $this->assertTrue($registered['ok'], (string) $registered['error']);

        $log = $this->list((string) self::WITH_CUBE);

        $this->assertStringContainsString(Cubes::tableFor(self::WITH_CUBE) . ': 1 registered.', $log);
        $this->assertStringNotContainsString('The cube does not exist.', $log);
        $this->assertMatchesRegularExpression('/  plan +event +str\(\d+\) +pending +-> ' . Dimensions::columnFor('plan') . '/', $log);
        $this->assertStringContainsString('  1 of 20 used, 19 left.', $log);
        $this->assertStringContainsString('1 dimension across 1 cube.', $log);
    }

    public function testAPropertyWithNoCubeIsToldSo(): void
    {

        $log = $this->list((string) self::NO_CUBE);

        $this->assertStringContainsString(Cubes::tableFor(self::NO_CUBE) . ': 0 registered. The cube does not exist.', $log);
        $this->assertStringContainsString('0 dimensions across 1 cube.', $log);
    }
}
