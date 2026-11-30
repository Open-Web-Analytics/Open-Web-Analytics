<?php

require_once(__DIR__ . '/RestControllerTestCase.php');
require_once(__DIR__ . '/AjaxRequestTrait.php');

/**
 * The bell's Ajax actions: the list, mark read and dismiss. A write is 404
 * unless the notification exists and is addressed to the caller, and a
 * refused id stores no state row.
 */
final class NotificationAjaxTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    private const CONTROLLERS = [
        'base.notificationMarkReadAjax' => \OWA\Module\Base\Controller\NotificationMarkReadAjax::class,
        'base.notificationDismissAjax'  => \OWA\Module\Base\Controller\NotificationDismissAjax::class,
    ];

    /** The action answered: status, json ({ data, error }). */
    private function post(string $action, string $class, array $params = []): array
    {
        $this->signedInBy('cookies');

        return $this->ajax(new $class($params + ['do' => $action, 'nonce' => self::nonceFor($action)]));
    }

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

        foreach (self::CONTROLLERS as $action => $class) {

            foreach (['an unknown id' => '1', 'another user\'s' => $theirs] as $what => $id) {

                $resp = $this->post($action, $class, ['notificationId' => $id]);

                $this->assertSame(404, $resp['status'], "$action, $what");
                $this->assertSame('There is no notification with that id for this user.', $resp['json']['error'] ?? null);
                $this->assertSame(0, $this->stateRows($id), "$action, $what: no state row");
            }
        }
    }

    public function testTheCallersOwnAndGlobalNotificationsAreAccepted(): void
    {
        $me     = $this->authenticateAs('viewer');
        $mine   = $this->notification($me['user_id']);
        $global = $this->notification('');

        foreach (self::CONTROLLERS as $action => $class) {

            foreach (['mine' => $mine, 'global' => $global] as $what => $id) {

                $resp = $this->post($action, $class, ['notificationId' => $id]);

                $this->assertSame(200, $resp['status'], "$action, $what");
                $this->assertSame(['notificationId' => $id], $resp['json']['data'] ?? null);
            }
        }

        $this->assertSame(1, $this->stateRows($mine));
        $this->assertSame(1, $this->stateRows($global));
    }

    public function testAnIdThatIsNotANumberIs400(): void
    {
        $this->authenticateAs('viewer');

        foreach (self::CONTROLLERS as $action => $class) {

            $resp = $this->post($action, $class, ['notificationId' => 'abc']);

            $this->assertSame(400, $resp['status'], $action);
            $this->assertStringContainsString('A notification id is a whole number.', (string) ($resp['json']['error'] ?? ''));
        }
    }

    /**
     * The list: the caller's and everyone's undismissed notifications, read
     * or not, and not another user's or a dismissed one.
     */
    public function testTheListIsTheCallersUndismissed(): void
    {
        $other  = $this->makeUser('viewer', 'other');
        $theirs = $this->notification($other['user_id']);
        $me     = $this->authenticateAs('viewer');
        $mine   = $this->notification($me['user_id']);
        $read   = $this->notification($me['user_id']);
        $gone   = $this->notification('');

        $this->post('base.notificationMarkReadAjax', \OWA\Module\Base\Controller\NotificationMarkReadAjax::class, ['notificationId' => $read]);
        $this->post('base.notificationDismissAjax', \OWA\Module\Base\Controller\NotificationDismissAjax::class, ['notificationId' => $gone]);

        $resp = $this->post('base.notificationsAjax', \OWA\Module\Base\Controller\NotificationsAjax::class);

        $this->assertSame(200, $resp['status']);

        $listed = array_column((array) ($resp['json']['data']['notifications'] ?? []), 'read', 'id');

        $this->assertSame([false, true], [$listed[$mine] ?? null, $listed[$read] ?? null]);
        $this->assertArrayNotHasKey($theirs, $listed);
        $this->assertArrayNotHasKey($gone, $listed);
        $this->assertSame(['id', 'read', 'type', 'severity', 'title', 'excerpt', 'url', 'published_at'],
            array_keys($resp['json']['data']['notifications'][0]));
    }
}
