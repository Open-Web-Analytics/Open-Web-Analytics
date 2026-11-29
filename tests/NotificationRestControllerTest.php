<?php

require_once(__DIR__ . '/RestControllerTestCase.php');

/**
 * POST and DELETE v1/notifications/<id>: 404 unless the notification exists
 * and is addressed to the caller, and a refused id stores no state row.
 */
final class NotificationRestControllerTest extends RestControllerTestCase
{
    private const CONTROLLERS = [
        'POST'   => \OWA\Module\Base\Controller\NotificationMarkReadRest::class,
        'DELETE' => \OWA\Module\Base\Controller\NotificationDismissRest::class,
    ];

    /** @var list<string> notifications this test made */
    private array $made = [];

    protected function tearDown(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ($this->made as $id) {
            $db->query(sprintf('DELETE FROM %s WHERE notification_id = ?', $this->table('base.notification_state')), [$id]);
            $db->query(sprintf('DELETE FROM %s WHERE id = ?', $this->table('base.notification')), [$id]);
        }

        $this->made = [];

        parent::tearDown();
    }

    private function table(string $entity): string
    {
        return \OWA\Core\CoreAPI::entityFactory($entity)->getTableName();
    }

    /** A notification addressed to $user_id, or to everyone for ''. */
    private function notification(string $user_id): string
    {
        $n  = \OWA\Core\CoreAPI::entityFactory('base.notification');
        $id = (string) $n->generateId('owatest' . $this->tok . '|' . $user_id . '|' . count($this->made));

        $n->set('id', $id);
        $n->set('source', 'owatest');
        $n->set('source_key', $this->tok . count($this->made));
        $n->set('type', \OWA\Module\Base\Classes\NotificationManager::TYPE_GENERAL);
        $n->set('user_id', $user_id);
        $n->set('title', 'Owatest');
        $n->set('created_at', time());
        $this->assertNotFalse($n->create(), 'fixture insert failed');

        $this->made[] = $id;

        return $id;
    }

    private function stateRows(string $notification_id): int
    {
        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(sprintf('SELECT COUNT(*) AS n FROM %s WHERE notification_id = ?',
            $this->table('base.notification_state')), [$notification_id]);

        return (int) ($row['n'] ?? 0);
    }

    public function testAnUnknownOrAnotherUsersNotificationIs404(): void
    {
        $other  = $this->makeUser('viewer', 'other');
        $theirs = $this->notification($other['user_id']);
        $this->authenticateAs('viewer');

        foreach (self::CONTROLLERS as $method => $class) {

            foreach (['an unknown id' => '1', 'another user\'s' => $theirs] as $what => $id) {

                $resp = $this->callEndpoint($class, 'notificationsRestController.php', ['notificationId' => $id]);

                $this->assertSame(404, $resp['status'], "$method, $what");
                $this->assertSame('base.restApi', $resp['view']);
                $this->assertSame(0, $this->stateRows($id), "$method, $what: no state row");
            }
        }
    }

    public function testTheCallersOwnAndGlobalNotificationsAreAccepted(): void
    {
        $me     = $this->authenticateAs('viewer');
        $mine   = $this->notification($me['user_id']);
        $global = $this->notification('');

        foreach (self::CONTROLLERS as $method => $class) {

            foreach (['mine' => $mine, 'global' => $global] as $what => $id) {

                $resp = $this->callEndpoint($class, 'notificationsRestController.php', ['notificationId' => $id]);

                $this->assertSame(202, $resp['status'], "$method, $what");
            }
        }

        $this->assertSame(1, $this->stateRows($mine));
        $this->assertSame(1, $this->stateRows($global));
    }

    public function testAnIdThatIsNotANumberIs400(): void
    {
        $this->authenticateAs('viewer');

        foreach (self::CONTROLLERS as $method => $class) {

            $resp = $this->callEndpoint($class, 'notificationsRestController.php', ['notificationId' => 'abc']);

            $this->assertSame(400, $resp['status'], $method);
            $this->assertStringContainsString('A notification id is a whole number.', $resp['raw']);
        }
    }
}
