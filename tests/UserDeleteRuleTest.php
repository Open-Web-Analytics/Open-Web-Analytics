<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/** A UserManager that reads its accounts from an array and records deletes. */
class UserDeleteRuleManager extends \OWA\Module\Base\Classes\UserManager
{
    /** @var array<string, string> user_id => role */
    public $roles = [];

    /** @var list<array{string, string}> user_id, new owner */
    public $deleted = [];

    public function __construct( array $roles )
    {
        $this->roles = $roles;
    }

    protected function roleOf( $user_id )
    {
        return $this->roles[ $user_id ] ?? '';
    }

    protected function adminCount()
    {
        return count( array_keys( $this->roles, 'admin', true ) );
    }

    /** @var bool what deleteUser() answers */
    public $deletes = true;

    public function userExists( $user_id )
    {
        return isset( $this->roles[ $user_id ] );
    }

    public function deleteUser( $user_id, $new_owner = '' )
    {
        $this->deleted[] = [ (string) $user_id, (string) $new_owner ];

        return $this->deletes;
    }
}

/** base.usersDelete on a UserDeleteRuleManager. */
class UserDeleteRuleDelete extends \OWA\Module\Base\Controller\UsersDelete
{
    /** @var UserDeleteRuleManager */
    public static $manager;

    protected function userManager()
    {
        return self::$manager;
    }
}

/** DELETE base/v2/users on a UserDeleteRuleManager. */
class UserDeleteRuleRest extends \OWA\Module\Base\Controller\DeleteUserRestV2
{
    protected function userManager()
    {
        return UserDeleteRuleDelete::$manager;
    }
}

/**
 * One rule, on the Users screen's Delete, REST DELETE base/v2/users and the
 * Edit screen's role: nobody deletes their own account, and the last account
 * with the admin role is neither deleted nor given another role.
 *
 * No database: the accounts are UserDeleteRuleManager's.
 */
final class UserDeleteRuleTest extends TestCase
{
    protected function setUp(): void
    {
        $this->signInAs( 'owner' );
    }

    protected function tearDown(): void
    {
        $this->signInAs( '' );
        \OWA\Core\Response::begin();
    }

    private function signInAs( string $user_id ): void
    {
        $u = new \OWA\Module\Base\Entity\User();
        $u->set( 'user_id', $user_id );
        $u->set( 'role', $user_id === '' ? 'everyone' : 'admin' );

        \OWA\Core\CoreAPI::getCurrentUser()->loadNewUserByObject( $u );
    }

    /** @return array<string, mixed> */
    private function delete( string $class, string $user_id, array $roles ): array
    {
        UserDeleteRuleDelete::$manager = new UserDeleteRuleManager( $roles );

        // The screen's name for the user, and v2's.
        $c = new $class( [ 'user_id' => $user_id, 'userId' => $user_id ] );

        return (array) ( $c->action() ?? $c->data );
    }

    public function testYouCannotDeleteYourOwnAccount(): void
    {
        $data = $this->delete( UserDeleteRuleDelete::class, 'owner', [ 'owner' => 'admin', 'colleague' => 'admin' ] );

        $this->assertSame( [], UserDeleteRuleDelete::$manager->deleted );
        $this->assertSame( 3015, $data['error_code'] ?? null );
        $this->assertSame( 'base.users', $data['do'] ?? null );
        $this->assertArrayNotHasKey( 'status_code', $data, 'not "User account deleted."' );
    }

    public function testTheOnlyAdminCannotBeDeleted(): void
    {
        $data = $this->delete( UserDeleteRuleDelete::class, 'colleague', [ 'owner' => 'viewer', 'colleague' => 'admin' ] );

        $this->assertSame( [], UserDeleteRuleDelete::$manager->deleted );
        $this->assertSame( 3016, $data['error_code'] ?? null );
    }

    public function testAnAdminIsDeletedWhileAnotherRemains(): void
    {
        $this->delete( UserDeleteRuleDelete::class, 'colleague', [ 'owner' => 'admin', 'colleague' => 'admin' ] );

        $this->assertSame( [ [ 'colleague', 'owner' ] ], UserDeleteRuleDelete::$manager->deleted,
            'deleted, and what they shared passes to the admin who deleted them' );
    }

    public function testAnotherRoleIsDeleted(): void
    {
        $this->delete( UserDeleteRuleDelete::class, 'colleague', [ 'owner' => 'admin', 'colleague' => 'viewer' ] );

        $this->assertSame( [ [ 'colleague', 'owner' ] ], UserDeleteRuleDelete::$manager->deleted );
    }

    /** @return array<string, array{string, array<string, string>, int}> */
    public static function restRefusals(): array
    {
        return [
            'your own account' => [ 'owner', [ 'owner' => 'admin', 'colleague' => 'admin' ], 3015 ],
            'the only admin'   => [ 'colleague', [ 'owner' => 'analyst', 'colleague' => 'admin' ], 3016 ],
        ];
    }

    /** @dataProvider restRefusals */
    public function testTheRestRouteRefusesTheSame( string $user_id, array $roles, int $code ): void
    {
        $data = $this->delete( UserDeleteRuleRest::class, $user_id, $roles );

        $this->assertSame( [], UserDeleteRuleDelete::$manager->deleted );
        $this->assertSame( 422, \OWA\Core\Response::current()->status() );
        $this->assertSame( ( new \OWA\Core\Base() )->getMsg( $code )['message'], $data['ajax_error'] ?? null );
    }

    /** A user name no account has deletes nothing: the screen says so, the REST route answers 404. */
    public function testThereIsNoSuchUser(): void
    {
        $data = $this->delete( UserDeleteRuleDelete::class, 'nobody', [ 'owner' => 'admin', 'colleague' => 'admin' ] );

        $this->assertSame( [], UserDeleteRuleDelete::$manager->deleted );
        $this->assertSame( 3018, $data['error_code'] ?? null );
        $this->assertArrayNotHasKey( 'status_code', $data, 'not "User account deleted."' );

        $data = $this->delete( UserDeleteRuleRest::class, 'nobody', [ 'owner' => 'admin', 'colleague' => 'admin' ] );

        $this->assertSame( 404, \OWA\Core\Response::current()->status() );
        $this->assertSame( 'There is no user with that user name.', $data['ajax_error'] ?? null );
    }

    /** A delete the database refused is not reported as done: the REST route answers 500. */
    public function testAFailedDeleteIsNotADelete(): void
    {
        UserDeleteRuleDelete::$manager = new UserDeleteRuleManager( [ 'owner' => 'admin', 'colleague' => 'viewer' ] );
        UserDeleteRuleDelete::$manager->deletes = false;

        $c    = new UserDeleteRuleDelete( [ 'user_id' => 'colleague' ] );
        $data = (array) ( $c->action() ?? $c->data );

        $this->assertSame( 3019, $data['error_code'] ?? null );

        $c    = new UserDeleteRuleRest( [ 'userId' => 'colleague' ] );
        $data = (array) ( $c->action() ?? $c->data );

        $this->assertSame( 500, \OWA\Core\Response::current()->status() );
        $this->assertSame( 'The user was not deleted. The error log says why.', $data['ajax_error'] ?? null );
    }

    public function testTheMessages(): void
    {
        $base = new \OWA\Core\Base();

        $this->assertSame( 'You cannot delete your own account.', $base->getMsg( 3015 )['message'] );
        $this->assertSame( 'The only admin account cannot be deleted. Give another user the admin role first.', $base->getMsg( 3016 )['message'] );
        $this->assertSame( 'The only admin account keeps the admin role. Give another user the admin role first.', $base->getMsg( 3017 )['message'] );
    }

    /** @return array<string, array{string, string, int, int}> */
    public static function roleChanges(): array
    {
        return [
            'the only admin, demoted'      => [ 'admin', 'viewer', 1, 3017 ],
            'the only admin, kept admin'   => [ 'admin', 'admin', 1, 0 ],
            'one of two admins, demoted'   => [ 'admin', 'analyst', 2, 0 ],
            'a viewer, made admin'         => [ 'viewer', 'admin', 1, 0 ],
            'a viewer, made analyst'       => [ 'viewer', 'analyst', 1, 0 ],
        ];
    }

    /** @dataProvider roleChanges */
    public function testTheOnlyAdminKeepsTheRole( string $current, string $role, int $admins, int $code ): void
    {
        $this->assertSame( $code, \OWA\Module\Base\Classes\UserManager::roleChangeRefusalOf( $current, $role, $admins ) );
    }

    public function testRoleChangeRefusalReadsTheAccount(): void
    {
        $um = new UserDeleteRuleManager( [ 'owner' => 'admin', 'colleague' => 'viewer' ] );

        $this->assertSame( 3017, $um->roleChangeRefusal( 'owner', 'viewer' ) );
        $this->assertSame( 0, $um->roleChangeRefusal( 'colleague', 'analyst' ) );

        $um->roles['newcomer'] = 'admin';

        $this->assertSame( 0, $um->roleChangeRefusal( 'owner', 'viewer' ) );
    }

    /** The list offers Delete on every account but your own, the first one included. */
    public function testTheListOffersNoDeleteForYourOwnAccount(): void
    {
        $t = new \OWA\Core\Template( 'base' );
        $t->set( 'headline', 'User Roster' );
        $t->set( 'current_user_id', 'colleague' );
        $t->set( 'users', [
            [ 'id' => 1, 'user_id' => 'owner', 'real_name' => 'Owner', 'role' => 'admin' ],
            [ 'id' => 2, 'user_id' => 'colleague', 'real_name' => 'Colleague', 'role' => 'admin' ],
        ] );
        $this->assertTrue( $t->set_template( 'users.php' ) );

        $html = $t->fetch();

        $links = $this->deleteLinks( $html );

        $this->assertStringContainsString( 'user_id=owner', $links, 'row id 1 has one' );
        $this->assertStringNotContainsString( 'user_id=colleague', $links );
    }

    /** The Delete links' hrefs, decoded, one per line. */
    private function deleteLinks( string $html ): string
    {
        preg_match_all( '/href="([^"]*usersDelete[^"]*)"/', $html, $m );

        return implode( "\n", array_map( fn ( $href ) => urldecode( html_entity_decode( $href ) ), $m[1] ) );
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function reportRows(): array
    {
        return [
            'a shared report or funnel'  => [ [ 'id' => '1', 'is_shared' => '1', 'replaces' => '' ], true ],
            'a private one'              => [ [ 'id' => '2', 'is_shared' => '0', 'replaces' => '' ], false ],
            'stored before is_shared'    => [ [ 'id' => '3', 'is_shared' => null, 'replaces' => null ], false ],
            'a version of a shipped one' => [ [ 'id' => '4', 'is_shared' => '1', 'replaces' => 'base.dashboard' ], false ],
        ];
    }

    /**
     * Of a deleted user's custom_report rows, only what they shared stays.
     *
     * @dataProvider reportRows
     */
    public function testOnlyASharedReportOutlivesItsAuthor( array $row, bool $kept ): void
    {
        $this->assertSame( $kept, \OWA\Module\Base\Classes\UserManager::keepsReport( $row ) );
    }

    /** An empty name would match the rows that belong to nobody. */
    public function testDeletingNoUserNameDeletesNothing(): void
    {
        $this->assertFalse( ( new \OWA\Module\Base\Classes\UserManager() )->deleteUser( '' ) );
    }

    /** Neither the installer's real name nor row id 1 is a special case any more. */
    public function testNoAccountIsProtectedByNameOrId(): void
    {
        $edit = (string) file_get_contents( dirname( __DIR__ ) . '/modules/Base/Controller/UsersEdit.php' );
        $view = (string) file_get_contents( dirname( __DIR__ ) . '/modules/Base/View/UsersProfile.php' );
        $list = (string) file_get_contents( dirname( __DIR__ ) . '/modules/Base/templates/users.php' );

        $this->assertStringNotContainsString( 'isOWAAdmin', $edit );
        $this->assertStringNotContainsString( 'isOWAAdmin', $view );
        $this->assertStringNotContainsString( '$value[\'id\'] != 1', $list );
    }
}
