<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';

use OWA\Core\UpdateFollowUps;

/** An update that names follow-ups and changes nothing. */
final class UpdateFollowUpsProbe extends \OWA\Core\Update
{
    public bool $succeeds = true;

    public function __construct(array $follow_ups = [])
    {
        parent::__construct();

        $this->follow_ups = $follow_ups;
    }

    public function up($force = false)
    {
        return $this->succeeds;
    }
}

/** Settings that record the version apply() persists, so the install's schema version is never touched. */
final class UpdateFollowUpsSettings
{
    public array $persisted = [];

    public function get($module, $key)
    {
        return 1;
    }

    public function persistSetting($module, $key, $value)
    {
        $this->persisted[] = [$module, $key, $value];
    }

    public function save()
    {
    }
}

/** A module carrying out follow-ups, built without the module constructor. */
final class UpdateFollowUpsModule extends \OWA\Core\Module
{
    public static function with(array $follow_ups): self
    {
        $m = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $m->name = 'owatestfollowups';

        foreach ($follow_ups as $name => $run) {
            $m->registerUpdateFollowUp($name, $run);
        }

        return $m;
    }
}

/**
 * UpdateFollowUps: what the updates of a run name in Update::$follow_ups,
 * carried out once each when the run ends.
 */
final class UpdateFollowUpsTest extends TestCase
{
    use CapturesLog;

    const MODULE = 'owatestfollowups';

    protected function setUp(): void
    {
        self::forgetPending();
    }

    protected function tearDown(): void
    {
        unset(\OWA\Core\CoreAPI::serviceSingleton()->modules[self::MODULE]);
        self::forgetPending();
    }

    /** Drop what is pending without carrying it out: run() would queue rebuilds of the suite database's cubes. */
    public static function forgetPending(): void
    {
        (new ReflectionProperty(UpdateFollowUps::class, 'pending'))->setValue(null, []);
    }

    /** @param array<string, callable> $follow_ups */
    private function module(array $follow_ups): void
    {
        \OWA\Core\CoreAPI::serviceSingleton()->modules[self::MODULE] = UpdateFollowUpsModule::with($follow_ups);
    }

    /** An update that names nothing asks for nothing. */
    public function testAnUpdateNamesNoneByDefault(): void
    {
        $this->assertSame([], (new \OWA\Core\Update())->follow_ups);

        UpdateFollowUps::add(new \OWA\Core\Update());

        $this->assertSame([], UpdateFollowUps::pending());
    }

    /**
     * Two updates naming one follow-up: it runs once, with both reasons in
     * the order the updates applied; a reason given twice is passed once.
     */
    public function testEachFollowUpRunsOnceWithEveryReason(): void
    {
        $calls = [];
        $this->module(['owatest-a' => static function (array $reasons) use (&$calls) {
            $calls[] = $reasons;
        }]);

        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-a' => 'First is stale']));
        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-a' => 'Second is stale']));
        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-a' => 'First is stale']));

        $this->assertSame(['owatest-a' => true], UpdateFollowUps::run());
        $this->assertSame([['First is stale', 'Second is stale']], $calls);

        $this->assertSame([], UpdateFollowUps::pending(), 'carried out, so not owed again');
        $this->assertSame([], UpdateFollowUps::run());
        $this->assertCount(1, $calls);
    }

    /** A name no module registers is reported with its reasons, and the rest still run. */
    public function testANameNoModuleCarriesOutIsReported(): void
    {
        $ran = false;
        $this->module(['owatest-b' => static function () use (&$ran) {
            $ran = true;
        }]);

        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-nobody' => 'Something is stale']));
        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-b' => 'Other is stale']));

        $out = null;
        $log = $this->logDuring(static function () use (&$out) {
            $out = UpdateFollowUps::run();
        });

        $this->assertSame(['owatest-nobody' => false, 'owatest-b' => true], $out);
        $this->assertTrue($ran);
        $this->assertStringContainsString('No module carries out the update follow-up owatest-nobody: Something is stale.', $log);
    }

    /** A follow-up that throws is reported with what is still to do, and the next one runs. */
    public function testAFollowUpThatThrowsDoesNotStopTheNext(): void
    {
        $ran = false;
        $this->module([
            'owatest-throws' => static function () {
                throw new \RuntimeException('queue unreachable');
            },
            'owatest-c' => static function () use (&$ran) {
                $ran = true;
            },
        ]);

        UpdateFollowUps::add(new UpdateFollowUpsProbe(['owatest-throws' => 'Cubes are stale', 'owatest-c' => 'C is stale']));

        $out = null;
        $log = $this->logDuring(static function () use (&$out) {
            $out = UpdateFollowUps::run();
        });

        $this->assertSame(['owatest-throws' => false, 'owatest-c' => true], $out);
        $this->assertTrue($ran);
        $this->assertStringContainsString(
            'The update follow-up owatest-throws failed: queue unreachable. Still to do: Cubes are stale.', $log);
    }

    /** apply() adds an update's follow-ups when it records it as applied, and not when it fails. */
    public function testApplyAddsThemOnlyWhenTheUpdateApplies(): void
    {
        $failed = new UpdateFollowUpsProbe(['owatest-d' => 'Failed update']);
        $failed->succeeds    = false;
        $failed->module_name = self::MODULE;
        $failed->schema_version = 2;
        $failed->c = new UpdateFollowUpsSettings();

        $this->logDuring(static function () use ($failed) {
            $failed->apply();
        });

        $this->assertSame([], UpdateFollowUps::pending());

        $applied = new UpdateFollowUpsProbe(['owatest-d' => 'Applied update']);
        $applied->module_name    = self::MODULE;
        $applied->schema_version = 2;
        $applied->c = $settings = new UpdateFollowUpsSettings();

        $this->logDuring(static function () use ($applied) {
            $applied->apply();
        });

        $this->assertSame([[self::MODULE, 'schema_version', 2]], $settings->persisted);
        $this->assertSame(['owatest-d' => ['Applied update']], UpdateFollowUps::pending());
    }

    /** Base carries out storage-reporting-build, the follow-up Update112 to Update115 name. */
    public function testBaseCarriesOutTheCubeRebuild(): void
    {
        $base = \OWA\Core\CoreAPI::serviceSingleton()->getModule('base');

        $this->assertSame(
            [\OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::class, 'queue'],
            $base->update_follow_ups[\OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP] ?? null);

        foreach ([new \OWA\Module\Base\Update\Update112(), new \OWA\Module\Base\Update\Update113(),
                  new \OWA\Module\Base\Update\Update114(),
                  new \OWA\Module\Base\Update\Update115()] as $update) {
            $this->assertArrayHasKey(\OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP,
                $update->follow_ups, get_class($update));
        }
    }
}
