<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Update\Update115;

/**
 * Update115: no schema, only the storage-reporting-build follow-up, so rows built before
 * Meta's fb became a social source get their channel.
 */
final class Update115Test extends TestCase
{
    public function testTheModuleRequiresIt(): void
    {
        $update = new Update115();

        $this->assertSame(115, $update->schema_version);
        $this->assertFalse($update->is_cli_mode_required);
        $this->assertGreaterThanOrEqual(115,
            \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** The rebuild is the run's follow-up; up() and down() change nothing. */
    public function testItNamesTheCubeRebuildAndChangesNothingItself(): void
    {
        $update = new Update115();

        $this->assertSame(
            [\OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP
                => 'Sessions tagged fb are in Paid Other or Unassigned instead of Paid Social or Organic Social'],
            $update->follow_ups);
        $this->assertTrue($update->up());
        $this->assertTrue($update->down());
    }
}
