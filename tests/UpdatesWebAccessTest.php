<?php

require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Probe subclass: inherits UpdatesApply's constructor (and therefore its
 * setRequiredCapability + setNonceRequired declarations) but replaces action()
 * so a passing gate never actually runs a schema migration against the test
 * database. We are testing the gates, not the migrations.
 */
final class UpdatesApplyGateProbe extends \OWA\Module\Base\Controller\UpdatesApply
{
    public static bool $reached = false;

    public static function reset(): void
    {
        self::$reached = false;
    }

    function action()
    {
        self::$reached = true;

        return ['view' => 'base.blank'];
    }
}

/** A module carrying out a follow-up, built without the module constructor. */
final class UpdatesWebFollowUpModule extends \OWA\Core\Module
{
}

/**
 * Probe for the lock: the real action(), which takes the lease, with the
 * updates themselves replaced.
 */
final class UpdatesApplyLockProbe extends \OWA\Module\Base\Controller\UpdatesApply
{
    public static int $applied = 0;

    /** @var callable|null run in place of the updates */
    public static $on_apply = null;

    protected function applyUpdates()
    {
        self::$applied++;

        if ( self::$on_apply ) {
            ( self::$on_apply )();
        }
    }

    public function data(): array
    {
        return $this->data;
    }
}

/**
 * The web update flow is reachable without signing in, deliberately.
 *
 * base.updatesApply declares no capability and no nonce. The schema has to be
 * brought forward before the rest of the application can be relied on, and the
 * authentication path is part of what may be waiting on it.
 *
 * base.updates renders anonymously, so its Apply link would carry a nonce
 * minted with no user_id; createNonce() binds to user_id, so the nonce could
 * never verify once the admin signed in, and correct credentials would appear
 * to be rejected.
 *
 * WordPress takes the same position for the equivalent step: wp-admin/upgrade.php
 * loads wp-load.php rather than admin.php and calls wp_upgrade() with no
 * capability check and no nonce. The control is that the work is idempotent and
 * does nothing unless the schema is actually behind.
 *
 * These assert the action is REACHED.
 * The probe replaces action() so nothing migrates the test database.
 */
final class UpdatesWebAccessTest extends RestControllerTestCase
{
    private const APPLY_CLASS = \OWA\Module\Base\Controller\UpdatesApply::class;

    protected function setUp(): void
    {
        parent::setUp();

        // The nonce check only engages for the web app; the REST base sets
        // 'rest', which takes a different branch entirely.
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');

        UpdatesApplyGateProbe::reset();
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'rest');

        parent::tearDown();
    }

    /**
     * Authenticate as a user with a caller-chosen label. The base
     * authenticateAs() hardcodes 'auth', so it cannot produce two distinct
     * accounts within one test -- which matters for the user-bound nonce.
     *
     * @return array{id:mixed, user_id:string}
     */
    private function authenticateAsDistinct(string $role, string $label): array
    {
        $fixture = $this->makeUser($role, $label);

        $entity = \OWA\Core\CoreAPI::entityFactory('base.user');
        $entity->load($fixture['id'], 'id');

        $cu = \OWA\Core\CoreAPI::getCurrentUser();
        $cu->loadNewUserByObject($entity);
        $cu->setAuthStatus(true);

        return $fixture;
    }

    /** Run the probe through the real doAction() pipeline. */
    private function runProbe(array $params): bool
    {
        $ctrl = new UpdatesApplyGateProbe($params);
        $ctrl->doAction();

        return UpdatesApplyGateProbe::$reached;
    }

    /**
     * A signed-out admin follows the documented upgrade and the update runs.
     */
    public function testAnAnonymousRequestReachesTheUpdateAction(): void
    {
        $this->resetCurrentUser();

        $this->assertTrue(
            $this->runProbe(['do' => 'base.updatesApply']),
            'An anonymous request did not reach the update action. base.updatesApply '
            . 'is public deliberately -- see #979; gating it makes the documented '
            . 'upgrade impossible to complete for a signed-out admin.'
        );
    }

    /** No nonce is required, so the absence of one must not stop it either. */
    public function testNoNonceIsRequired(): void
    {
        $this->resetCurrentUser();

        $this->assertTrue(
            $this->runProbe(['do' => 'base.updatesApply']),
            'A request without a nonce was refused. The Apply link is rendered on a '
            . 'page that serves anonymous visitors, so a nonce minted there carries no '
            . 'user_id and cannot verify once the admin signs in.'
        );
    }

    /** Signing in first must not change the outcome. */
    public function testAnAuthenticatedRequestAlsoReachesTheUpdateAction(): void
    {
        $this->authenticateAsDistinct('admin', 'ungated');

        $this->assertTrue(
            $this->runProbe(['do' => 'base.updatesApply']),
            'An authenticated request did not reach the update action.'
        );
    }


    /**
     * The update screen carries out the follow-ups the updates it applied
     * named, once, when it is done (Core\UpdateFollowUps).
     */
    public function testTheScreenCarriesOutTheFollowUpsAtTheEnd(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable; the lease is a row.' );
        }

        $this->resetCurrentUser();

        $seen    = [];
        $s       = \OWA\Core\CoreAPI::serviceSingleton();
        $handler = ( new ReflectionClass( UpdatesWebFollowUpModule::class ) )->newInstanceWithoutConstructor();
        $handler->registerUpdateFollowUp( 'owatest-follow-up', static function ( array $reasons ) use ( &$seen ) {
            $seen[] = $reasons;
        } );
        $s->modules['owatestfollowup'] = $handler;

        UpdatesApplyLockProbe::$on_apply = static function () {
            $update = new \OWA\Core\Update();
            $update->follow_ups = [ 'owatest-follow-up' => 'Probe rows are stale' ];
            \OWA\Core\UpdateFollowUps::add( $update );
            \OWA\Core\UpdateFollowUps::add( $update );
        };

        try {

            ( new UpdatesApplyLockProbe( [ 'do' => 'base.updatesApply' ] ) )->action();

        } finally {

            UpdatesApplyLockProbe::$on_apply = null;
            unset( $s->modules['owatestfollowup'] );
            ( new ReflectionProperty( \OWA\Core\UpdateFollowUps::class, 'pending' ) )->setValue( null, [] );
        }

        $this->assertSame( [ [ 'Probe rows are stale' ] ], $seen );
    }

    /**
     * One request at a time applies updates. Anyone can request this, and two
     * requests -- a reload during a slow update -- applied the same updates
     * at once. While another holds the lease, a request applies nothing and
     * says the updates are under way.
     */
    public function testOnlyOneRequestAppliesUpdatesAtATime(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable; the lease is a row.' );
        }

        $this->resetCurrentUser();
        UpdatesApplyLockProbe::$applied = 0;

        $held = new \OWA\Module\Base\Classes\JobLease( \OWA\Module\Base\Controller\UpdatesApply::LOCK );
        $this->assertTrue( $held->acquire( 60 ), 'the test could not take the lease first' );

        try {

            $busy = new UpdatesApplyLockProbe( [ 'do' => 'base.updatesApply' ] );
            $busy->action();

            $this->assertSame( 0, UpdatesApplyLockProbe::$applied );
            $this->assertSame( 'base.error', $busy->data()['view'] ?? null );

        } finally {

            $held->release();
        }

        $free = new UpdatesApplyLockProbe( [ 'do' => 'base.updatesApply' ] );
        $free->action();

        $this->assertSame( 1, UpdatesApplyLockProbe::$applied );

        // And it let go: the next request applies them too.
        ( new UpdatesApplyLockProbe( [ 'do' => 'base.updatesApply' ] ) )->action();

        $this->assertSame( 2, UpdatesApplyLockProbe::$applied );
    }
}
