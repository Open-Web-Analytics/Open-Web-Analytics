<?php

require_once( __DIR__ . '/AsAdministrator.php' );
require_once( __DIR__ . '/SettingsSingletonSnapshot.php' );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\Dimensions;

/**
 * The custom dimensions screen.
 *
 * The screen exists because the CLI is not where a site author lives, and the
 * mechanism behind it was built to be callable from one: registering writes a
 * row and returns, because the ALTER it implies is a full table rebuild and is
 * past every request timeout there is.
 *
 * So most of what is worth testing here is the SEAM -- that the screen asks the
 * registrar rather than restating its rules, that a refusal arrives with the
 * registrar's own words rather than as "could not save", and that what it shows
 * as room is the measured budget and not the constant.
 */
final class CustomDimensionScreenTest extends TestCase
{
    use AsAdministrator;
    use SettingsSingletonSnapshot;

    const PROPERTY = 7772000000000001;
    const PROPERTY_WITH_CUBE = 7772000000000002;

    private function validatedNames( $controller ): array
    {
        $v = new \ReflectionProperty( \OWA\Core\Controller::class, 'v' );
        $validator = $v->getValue( $controller );

        if ( ! $validator ) {
            return [];
        }

        $property = new \ReflectionProperty( $validator, 'validations' );

        $names = [];

        foreach ( (array) $property->getValue( $validator ) as $validation ) {
            $names[] = $validation['name'];
        }

        return $names;
    }

    /** The error messages the controller's validations produce when run. */
    private function validationMessages( $controller ): string
    {
        $v = new \ReflectionProperty( \OWA\Core\Controller::class, 'v' );
        $validator = $v->getValue( $controller );

        if ( ! $validator ) {
            return '';
        }

        $validator->doValidations();

        return implode( ' | ', (array) $validator->getErrorMsgs() );
    }

    public function testTheScreensAreRegisteredWhereTheNavPointsThem(): void
    {
        $actions = (array) \OWA\Core\CoreAPI::serviceSingleton()->getMap( 'actions' );

        foreach ( ['base.customDimensions', 'base.customDimensionEdit',
                   'base.customDimensionSave', 'base.customDimensionDelete'] as $action ) {

            $this->assertArrayHasKey( $action, $actions,
                "$action is linked to but not registered, so the screen 404s." );
        }
    }

    /**
     * The nav points at it, under Property.
     *
     * Custom dimensions belong to the Property because the cube does. Filed
     * anywhere else, two Properties would appear to share a namespace they do
     * not share.
     */
    public function testTheNavOffersItUnderProperty(): void
    {
        // The Property group is listed for a Property the user may access: an administrator has every one.
        $nav = self::asAdministrator( fn () => ( new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' ) )
            ->invoke( new \OWA\Module\Base\Controller\CustomDimensions( [] ), '', self::PROPERTY ) );

        $groups = [];

        foreach ( $nav as $group => $entries ) {

            foreach ( (array) $entries as $entry ) {

                if ( ( $entry['do'] ?? '' ) === 'base.customDimensions' ) {

                    $groups[] = $group;
                    $this->assertSame( [ 'propertyId' => self::PROPERTY ], $entry['params'] );
                }
            }
        }

        $this->assertSame( [ 'Property' ], $groups,
            'the entry belongs in the Property group, beside goal events' );
    }

    /**
     * BOTH MUTATIONS ARE GATED AND NONCED.
     *
     * Registering issues DDL against the table every report reads, and removing
     * one drops a column. Neither should be reachable by a link somebody was
     * induced to follow.
     */
    public function testBothMutationsAreGuarded(): void
    {
        foreach ( [
            new \OWA\Module\Base\Controller\CustomDimensionSave( [] ),
            new \OWA\Module\Base\Controller\CustomDimensionDelete( [] ),
        ] as $controller ) {

            $this->assertSame( 'edit_settings', $controller->getRequiredCapability(),
                get_class( $controller ) . ' must be capability-gated' );

            $nonce = new \ReflectionProperty( \OWA\Core\Controller::class, 'is_nonce_required' );

            $this->assertTrue( $nonce->getValue( $controller ),
                get_class( $controller ) . ' must require a nonce' );
        }
    }

    /** A signed-in user of $role, granted one Profile of $property. In memory: nothing is read from the database. */
    private static function userWithProperty( string $role, string $property ): \OWA\Module\Base\Classes\ServiceUser
    {

        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' );
        $site->set( 'site_id', 'owatest-cd-site' );
        $site->set( 'property_id', $property );

        $user = new \OWA\Module\Base\Classes\ServiceUser();
        $user->setRole( $role );
        $user->setUserData( 'user_id', 'owatest-cd-user' );
        $user->setAuthStatus( true );
        $user->assignedSites = [ 'owatest-cd-site' => $site ];

        return $user;
    }

    /**
     * The list and the register screen need edit_settings as well as the
     * Property: a user who has the Property and every other capability is
     * refused, and one with only edit_settings is let in.
     */
    public function testTheScreensNeedEditSettingsOnAnAccessibleProperty(): void
    {

        $this->snapshotSettings();
        $previous = \OWA\Core\CoreAPI::serviceSingleton()->getCurrentUser();
        $property = 'owatest-cd-property';

        try {
            $all = (array) ( \OWA\Core\CoreAPI::getSetting( 'base', 'capabilities' )['admin'] ?? [] );

            $this->assertContains( 'edit_settings', $all );
            $this->settings()->addCapabilityToRole( 'owatest_all_but_edit_settings', array_values( array_diff( $all, [ 'edit_settings' ] ) ) );
            $this->settings()->addCapabilityToRole( 'owatest_edit_settings_only', [ 'edit_settings' ] );

            foreach ( [
                \OWA\Module\Base\Controller\CustomDimensions::class,
                \OWA\Module\Base\Controller\CustomDimensionEdit::class,
            ] as $class ) {

                $controller = new $class( [ 'propertyId' => $property ] );
                $capable    = new ReflectionMethod( $controller, 'isCurrentUserCapable' );

                $this->assertSame( 'edit_settings', $controller->getRequiredCapability(), $class );

                foreach ( [ 'owatest_all_but_edit_settings' => false, 'owatest_edit_settings_only' => true ] as $role => $allowed ) {

                    $user = self::userWithProperty( $role, $property );
                    \OWA\Core\CoreAPI::serviceSingleton()->current_user = $user;

                    $this->assertSame( $allowed, (bool) $capable->invoke( $controller, $user ), "$class, $role" );
                }
            }
        } finally {
            \OWA\Core\CoreAPI::serviceSingleton()->current_user = $previous;
            $this->restoreSettings();
        }
    }

    public function testANamelessRegistrationIsRefused(): void
    {
        $controller = new \OWA\Module\Base\Controller\CustomDimensionSave(
            ['propertyId' => (string) self::PROPERTY, 'dimensionKey' => '   '] );

        $controller->validate();

        $this->assertContains( 'dimensionKey', $this->validatedNames( $controller ) );
    }

    public function testARegistrationWithNoPropertyIsRefused(): void
    {
        $controller = new \OWA\Module\Base\Controller\CustomDimensionSave(
            ['dimensionKey' => 'plan'] );

        $controller->validate();

        $this->assertContains( 'propertyId', $this->validatedNames( $controller ) );
    }

    /** The capacities Dimensions has measured in this request: property id => count. */
    private function measured(): array
    {
        return (array) ( new \ReflectionProperty( Dimensions::class, 'capacity' ) )->getValue();
    }

    /** Constructing the save registers no validation, so nothing asks the registrar. */
    public function testConstructingTheSaveMeasuresNothing(): void
    {
        Dimensions::forgetCapacity();

        $controller = new \OWA\Module\Base\Controller\CustomDimensionSave( [
            'propertyId' => (string) self::PROPERTY_WITH_CUBE, 'dimensionKey' => 'plan', 'scope' => 'event',
        ] );

        $this->assertNull( ( new \ReflectionProperty( \OWA\Core\Controller::class, 'v' ) )->getValue( $controller ) );
        $this->assertSame( [], $this->measured() );
    }

    /** The pre-check's budget: a capacity already measured, else the outer cap. */
    public function testTheKnownCapacityIsTheMeasuredOneElseTheCap(): void
    {
        $capacity = new \ReflectionProperty( Dimensions::class, 'capacity' );
        $was      = $capacity->getValue();

        try {
            Dimensions::forgetCapacity();

            $this->assertSame( Dimensions::MAX_PER_PROPERTY, Dimensions::knownCapacityFor( self::PROPERTY ) );
            $this->assertSame( [], $this->measured(), 'knownCapacityFor() measured' );

            $capacity->setValue( null, [ (string) self::PROPERTY => 3 ] );

            $this->assertSame( 3, Dimensions::knownCapacityFor( self::PROPERTY ) );
        } finally {
            $capacity->setValue( null, $was );
        }
    }

    /** validate() runs the registrar's rules without measuring the cube. */
    public function testValidatingTheSaveMeasuresNothing(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the rules are asked of a cube that exists' );
        }

        $property = self::PROPERTY_WITH_CUBE;

        $this->assertTrue( Cubes::create( $property ), 'creating the fixture cube failed' );
        Cubes::forgetExistence();
        Dimensions::forgetCapacity();

        try {
            $controller = new \OWA\Module\Base\Controller\CustomDimensionSave(
                [ 'propertyId' => (string) $property, 'dimensionKey' => 'plan', 'scope' => 'event' ] );

            $controller->validate();

            $this->assertSame( '', $this->validationMessages( $controller ) );
            $this->assertSame( [], $this->measured(), 'validate() measured the cube' );
        } finally {
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP TABLE IF EXISTS %s', Cubes::tableFor( $property ) ) );
            Cubes::forgetExistence();
        }
    }

    /**
     * A refusal from the measured budget, found by register() in action(),
     * comes back on the register screen with its reason and nothing written.
     */
    public function testARefusalFromTheMeasuredBudgetComesBackOnTheForm(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'register() reads the cube and the registry' );
        }

        $property = self::PROPERTY_WITH_CUBE;
        $capacity = new \ReflectionProperty( Dimensions::class, 'capacity' );
        $was      = $capacity->getValue();

        $this->assertTrue( Cubes::create( $property ), 'creating the fixture cube failed' );
        Cubes::forgetExistence();

        try {
            // What this server takes, as capacityFor() measured it: none.
            $capacity->setValue( null, [ (string) $property => 0 ] );

            $controller = new \OWA\Module\Base\Controller\CustomDimensionSave( [
                'propertyId' => (string) $property, 'dimensionKey' => 'plan',
                'scope' => 'event', 'dataType' => 'string', 'label' => 'Plan',
            ] );

            $data = (array) $controller->action();

            $this->assertSame( 'base.customDimensionEdit', $data['subview'] ?? null );
            $this->assertStringContainsString( 'room for 0', (string) ( $data['validation_errors']['dimensionKey'] ?? '' ) );
            $this->assertNotSame( 'redirect', $data['view_method'] ?? null );
            $this->assertSame( 'plan', $data['submitted']['dimensionKey'] ?? null );
            $this->assertSame( [], Dimensions::forProperty( $property ), 'a refused registration was written' );
        } finally {
            $capacity->setValue( null, $was );
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP TABLE IF EXISTS %s', Cubes::tableFor( $property ) ) );
            Cubes::forgetExistence();
        }
    }

    /**
     * A registration the cube has room for is written as one pending row for
     * the Property, and the save goes back to the list with its status.
     */
    public function testAnAcceptedRegistrationIsWrittenAndGoesBackToTheList(): void
    {

        if ( ! owa_test_db_available() ) {

            $this->markTestSkipped( 'register() reads the cube and writes the registry' );
        }

        $property = self::PROPERTY_WITH_CUBE;
        $capacity = new \ReflectionProperty( Dimensions::class, 'capacity' );
        $was      = $capacity->getValue();
        $registry = \OWA\Core\CoreAPI::entityFactory( 'base.custom_dimension' )->getTableName();
        $db       = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertTrue( Cubes::create( $property ), 'creating the fixture cube failed' );
        Cubes::forgetExistence();

        try {
            $capacity->setValue( null, [ (string) $property => 20 ] );

            $controller = new \OWA\Module\Base\Controller\CustomDimensionSave( [
                'propertyId' => (string) $property, 'dimensionKey' => ' plan ',
                'scope' => 'event', 'dataType' => 'string', 'label' => ' Plan ',
            ] );

            $controller->action();

            $rows = Dimensions::forProperty( $property );

            $this->assertCount( 1, $rows );
            $this->assertSame( 'plan', $rows[0]['dimension_key'] );
            $this->assertSame( Dimensions::columnFor( 'plan' ), $rows[0]['column_name'] );
            $this->assertSame( 'event', $rows[0]['scope'] );
            $this->assertSame( 'Plan', $rows[0]['label'] );
            $this->assertSame( \OWA\Module\Base\Entity\CustomDimension::STATE_PENDING, $rows[0]['state'] );

            $this->assertSame( 'redirect', $controller->data['view_method'] ?? null );
            $this->assertSame( 'base.customDimensions', $controller->data['do'] ?? null );
            $this->assertSame( 3210, $controller->data['status_code'] ?? null );
            $this->assertSame( (string) $property, $controller->data['propertyId'] ?? null );
        } finally {
            $capacity->setValue( null, $was );
            $db->query( sprintf( 'DELETE FROM %s WHERE property_id = ?', $registry ), [ (string) $property ] );
            $db->query( sprintf( 'DROP TABLE IF EXISTS %s', Cubes::tableFor( $property ) ) );
            Cubes::forgetExistence();
        }
    }

    /**
     * A REFUSAL ARRIVES IN THE REGISTRAR'S OWN WORDS.
     *
     * Every refusal it produces explains itself -- the name pattern, the
     * duplicate, the budget, the Property with no cube. A screen that replaced
     * them with "could not save" would throw all of that away at the one moment
     * somebody needs it, and would leave the CLI and the screen telling
     * different stories about the same rule.
     */
    public function testABadNameComesBackWithTheReasonRatherThanAGenericFailure(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the refusal is asked of the registrar, which reads tables' );
        }

        $controller = new \OWA\Module\Base\Controller\CustomDimensionSave(
            ['propertyId' => (string) self::PROPERTY, 'dimensionKey' => 'my.key',
             'scope' => 'event'] );

        $controller->validate();

        $messages = $this->validationMessages( $controller );
        $refusal  = \OWA\Module\Base\Classes\Cube\Dimensions::refusalFor(
            (string) self::PROPERTY, ['key' => 'my.key', 'scope' => 'event', 'type' => ''] );

        $this->assertNotSame( '', $refusal, 'my.key must be refused, or this test shows nothing' );
        $this->assertStringContainsString( $refusal, $messages );
        $this->assertStringNotContainsStringIgnoringCase( 'could not save', $messages );
    }

    /**
     * The screen asks the registrar rather than restating its rules.
     *
     * Two copies of "what is a usable dimension" would drift, and the CLI and
     * the screen would refuse different things.
     */
    public function testTheScreenDelegatesTheRulesRatherThanRepeatingThem(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the rules are asked of a cube that exists' );
        }

        $property = self::PROPERTY_WITH_CUBE;
        $db       = \OWA\Core\CoreAPI::dbSingleton();

        $this->assertTrue( Cubes::create( $property ), 'creating the fixture cube failed' );
        Cubes::forgetExistence();

        try {
            foreach ( [
                [ 'dimensionKey' => 'my.key', 'scope' => 'event' ],
                [ 'dimensionKey' => '1plan', 'scope' => 'event' ],
                [ 'dimensionKey' => str_repeat( 'a', 41 ), 'scope' => 'event' ],
                [ 'dimensionKey' => 'plan', 'scope' => 'nowhere' ],
                [ 'dimensionKey' => 'plan', 'scope' => 'event', 'dataType' => 'colour' ],
                [ 'dimensionKey' => 'plan', 'scope' => 'event' ],
            ] as $params ) {

                $refusal = Dimensions::refusalFor( (string) $property, [
                    'key'   => $params['dimensionKey'],
                    'scope' => $params['scope'],
                    'type'  => $params['dataType'] ?? '',
                ] );

                $controller = new \OWA\Module\Base\Controller\CustomDimensionSave(
                    [ 'propertyId' => (string) $property ] + $params );

                $controller->validate();

                $v = ( new \ReflectionProperty( \OWA\Core\Controller::class, 'v' ) )->getValue( $controller );
                $v->doValidations();

                $this->assertSame( $refusal === '' ? [] : [ 'dimensionKey' => $refusal ],
                    (array) $v->getErrorMsgs(),
                    'the screen refuses ' . var_export( $params, true ) . ' differently from the registrar' );
            }
        } finally {
            $db->query( sprintf( 'DROP TABLE IF EXISTS %s', Cubes::tableFor( $property ) ) );
            Cubes::forgetExistence();
        }
    }

    /**
     * refusalFor() and register() agree, because they are the same rules.
     *
     * The pre-check is advisory -- the answer can change between it and the
     * write -- but the two must not disagree about a request that has not
     * changed, or the form would accept what the registrar then refuses.
     */
    public function testThePreCheckAgreesWithTheRegistrar(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'both read tables' );
        }

        foreach ( ['my.key', '1plan', '', str_repeat( 'a', 41 )] as $bad ) {

            $request = ['key' => $bad, 'scope' => 'event'];

            $this->assertNotSame( '',
                Dimensions::refusalFor( self::PROPERTY, $request ),
                var_export( $bad, true ) . ' should be refused by the pre-check' );

            $result = Dimensions::register( self::PROPERTY, [$request] );

            $this->assertFalse( $result['ok'],
                var_export( $bad, true ) . ' should be refused by the registrar too' );
        }
    }

    /**
     * A PROPERTY WITH NO CUBE IS AN ORDINARY STATE, not an error.
     *
     * A cube is created by a build on the Property's first data, so every
     * Property that has not collected anything is in this state. The screen
     * says so rather than offering a form that cannot work.
     */
    public function testAPropertyWithNoCubeIsToldSoRatherThanOfferedAForm(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'this asks whether a table exists' );
        }

        $state = \OWA\Module\Base\Controller\CustomDimensions::cubeState( self::PROPERTY );

        $this->assertFalse( $state['exists'] );
        $this->assertSame( Cubes::tableFor( self::PROPERTY ), $state['table'] );

        $refusal = Dimensions::refusalFor( self::PROPERTY, ['key' => 'plan', 'scope' => 'event'] );

        $this->assertStringContainsString( 'no reporting cube yet', $refusal );
    }

    /**
     * WHAT THE SCREEN SHOWS AS ROOM IS MEASURED, NOT THE CONSTANT.
     *
     * Twenty is an outer cap; how many a server actually takes depends on which
     * row limit binds there, and that differs by MySQL version. Showing the cap
     * where the server allows fewer would promise room the next registration
     * refuses.
     */
    public function testTheRoomShownIsTheMeasuredBudget(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the room is measured on a cube that exists' );
        }

        $property = self::PROPERTY_WITH_CUBE;
        $measured = new \ReflectionProperty( Dimensions::class, 'capacity' );
        $was      = $measured->getValue();

        $this->assertTrue( Cubes::create( $property ), 'creating the fixture cube failed' );
        Cubes::forgetExistence();

        try {
            // What this server takes, as capacityFor() measured it: fewer than the cap.
            $measured->setValue( null, [ (string) $property => 7 ] + (array) $was );

            $state = \OWA\Module\Base\Controller\CustomDimensions::cubeState( (string) $property );

            $this->assertSame( 7, $state['capacity'], 'the screen must ask what fits rather than print the cap' );
            $this->assertSame( Dimensions::MAX_PER_PROPERTY, $state['cap'] );
        } finally {
            $measured->setValue( null, $was );
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP TABLE IF EXISTS %s', Cubes::tableFor( $property ) ) );
            Cubes::forgetExistence();
        }

        $template = file_get_contents(
            __DIR__ . '/../modules/Base/templates/custom_dimensions.php' );

        $this->assertStringContainsString( "cube['capacity']", $template );
        $this->assertStringContainsString( "cube['cap']", $template,
            'and say so when the two differ, rather than leaving a smaller number unexplained' );
    }

    /**
     * The screens say the column is not there yet.
     *
     * The gap between registering and reporting is the one thing about this
     * design a person would otherwise read as a fault: the list says a
     * registration is being added, and the register screen says past events
     * are not filled in.
     */
    public function testTheScreensExplainThatTheColumnArrivesLater(): void
    {
        $list = file_get_contents(
            __DIR__ . '/../modules/Base/templates/custom_dimensions.php' );

        $this->assertStringContainsString( 'Being added', $list );

        $edit = file_get_contents(
            __DIR__ . '/../modules/Base/templates/custom_dimension_edit.php' );

        $this->assertStringContainsString( 'rebuild the cube', $edit,
            'and that nothing already collected is filled in automatically' );
    }

    /** Each template beside the View that renders it. */
    public static function screens(): array
    {
        return [
            'list'     => ['custom_dimensions.php', \OWA\Module\Base\Controller\CustomDimensions::class],
            'register' => ['custom_dimension_edit.php', \OWA\Module\Base\Controller\CustomDimensionEdit::class],
        ];
    }

    /**
     * EVERY VARIABLE THE TEMPLATE READS IS ONE THE SCREEN SETS: one its
     * controller declares for the template, or one Core\View sets on every
     * screen.
     *
     * ViewScope throws on an unset variable rather than rendering an empty
     * string, so a template reading something nobody set is a blank screen,
     * not a blank field -- and the two halves are in different files.
     *
     * @dataProvider screens
     */
    public function testTheTemplateReadsNothingTheScreenDoesNotSet( string $template, string $controllerClass ): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'the screen resolves its Property' );
        }

        $markup = file_get_contents( __DIR__ . '/../modules/Base/templates/' . $template );

        $controller = new $controllerClass( [ 'propertyId' => (string) self::PROPERTY ] );
        $controller->action();

        $data = (array) $controller->data;
        $set  = [ 'params', 'do', 'validation_errors', 'settings_page_title' ];

        foreach ( (array) ( $data['templates'][ $data['subview'] ]['vars'] ?? [] ) as $key => $var ) {
            $set[] = is_int( $key ) ? $var : $key;
        }

        // $view->name, but not $view->method(...)
        preg_match_all( '/\$view->([A-Za-z_][A-Za-z0-9_]*)\b(?!\s*\()/', $markup, $matches );

        $this->assertNotEmpty( $matches[1], 'the scan found nothing, so it proves nothing' );

        foreach ( array_unique( $matches[1] ) as $name ) {

            $this->assertContains( $name, $set,
                "$template reads \$view->$name and the screen never sets it, so it renders as nothing" );
        }
    }

    /**
     * Every form on either screen carries a nonce field.
     *
     * @dataProvider screens
     */
    public function testEveryFormIsNonced( string $template ): void
    {
        $markup = file_get_contents( __DIR__ . '/../modules/Base/templates/' . $template );

        $this->assertSame(
            substr_count( $markup, '<form method="post"' ),
            substr_count( $markup, 'createNonceFormField' ),
            'a form without a nonce is a mutation any page could trigger' );
    }

    /** A template as it renders, given only what its View sets. */
    private function render( string $template, array $vars ): string
    {
        $t = new \OWA\Core\Template( 'base' );

        foreach ( $vars as $k => $v ) {
            $t->set( $k, $v );
        }

        $this->assertTrue( $t->set_template( $template ) );

        return $t->fetch();
    }

    private function cube( bool $exists = true, int $capacity = 20 ): array
    {
        return ['table' => 'owa_event_x', 'exists' => $exists, 'capacity' => $capacity, 'cap' => 20];
    }

    private function renderList( array $overrides = [] ): string
    {
        return $this->render( 'custom_dimensions.php', array_merge( [
            'propertyId' => (string) self::PROPERTY,
            'dimensions' => [],
            'cube'       => $this->cube(),
        ], $overrides ) );
    }

    private function renderRegister( array $overrides = [] ): string
    {
        return $this->render( 'custom_dimension_edit.php', array_merge( [
            'propertyId'        => (string) self::PROPERTY,
            'cube'              => $this->cube(),
            'used'              => 0,
            'scopes'            => ['event', 'user'],
            'types'             => ['string', 'integer'],
            'submitted'         => ['dimensionKey' => '', 'scope' => '', 'dataType' => '', 'label' => ''],
            'validation_errors' => [],
        ], $overrides ) );
    }

    private function registered( int $count ): array
    {
        $rows = [];

        for ( $i = 1; $i <= $count; $i++ ) {
            $rows[] = ['dimension_key' => "plan$i", 'label' => "Plan $i", 'scope' => 'event',
                       'data_type' => 'string', 'state' => 'applied', 'state_message' => ''];
        }

        return $rows;
    }

    /**
     * REGISTERING IS ITS OWN SCREEN, reached from the list.
     *
     * The list links to base.customDimensionEdit the way Goal Events links to
     * its editor, and carries no registration form of its own.
     */
    public function testTheListLinksToTheRegisterScreenAndHoldsNoForm(): void
    {
        $html = $this->renderList();

        $this->assertStringContainsString( 'base.customDimensionEdit', $html,
            'the list offers no way to register one' );
        $this->assertStringNotContainsString( 'base.customDimensionSave', $html,
            'the registration form belongs on its own screen' );
    }

    /** With no room, or no cube, the list offers nothing to register. */
    public function testTheListOffersNoRegisterLinkWhenNothingCanBeRegistered(): void
    {
        $full = $this->renderList( [
            'dimensions' => $this->registered( 2 ),
            'cube'       => $this->cube( true, 2 ),
        ] );

        $this->assertStringNotContainsString( 'base.customDimensionEdit', $full );
        $this->assertStringContainsString( '2 of 2 used.', $full );

        $noCube = $this->renderList( ['cube' => $this->cube( false )] );

        $this->assertStringNotContainsString( 'base.customDimensionEdit', $noCube );
        $this->assertStringContainsString( 'has not collected anything yet', $noCube );
    }

    /** The register screen carries the whole form, posting to the save action. */
    public function testTheRegisterScreenCarriesTheForm(): void
    {
        $html = $this->renderRegister();

        foreach ( ['dimensionKey', 'label', 'scope', 'dataType', 'base.customDimensionSave',
                   'propertyId'] as $needle ) {

            $this->assertStringContainsString( $needle, $html, "$needle is missing from the form" );
        }

        // Addressed by its Property alone.
        $this->assertStringNotContainsString( 'siteId', $html );
    }

    /**
     * A REFUSED FORM COMES BACK WITH THE REASON BESIDE THE NAME and what was
     * typed still in the fields.
     */
    public function testARefusalShowsTheReasonAndWhatWasTyped(): void
    {
        $html = $this->renderRegister( [
            'validation_errors' => ['dimensionKey' => 'Customer is not a usable name.'],
            'submitted'         => ['dimensionKey' => 'customer.plan', 'scope' => 'user',
                                    'dataType' => 'integer', 'label' => 'Customer plan'],
        ] );

        $this->assertMatchesRegularExpression(
            '/class="validation_error">Customer is not a usable name\.</', $html );
        $this->assertStringContainsString( 'value="customer.plan"', $html );
        $this->assertStringContainsString( 'value="Customer plan"', $html );
        $this->assertMatchesRegularExpression( '/value="user"\s+selected/', $html );
        $this->assertMatchesRegularExpression( '/value="integer"\s+selected/', $html );
    }

    /**
     * Reached by URL with nothing to register against, the screen says why
     * instead of offering a form the registrar would refuse.
     */
    public function testTheRegisterScreenOffersNoFormWhenNothingCanBeRegistered(): void
    {
        $noCube = $this->renderRegister( ['cube' => $this->cube( false )] );

        $this->assertStringContainsString( 'has not collected anything yet', $noCube );
        $this->assertStringNotContainsString( 'base.customDimensionSave', $noCube );

        $full = $this->renderRegister( ['cube' => $this->cube( true, 2 ), 'used' => 2] );

        $this->assertStringContainsString( 'no room for another', $full );
        $this->assertStringNotContainsString( 'base.customDimensionSave', $full );
    }

    /**
     * A refusal renders the REGISTER screen, not the list, carrying what was
     * typed.
     */
    public function testARefusalRendersTheRegisterScreen(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'errorAction() resolves the site and its Property' );
        }

        $controller = new \OWA\Module\Base\Controller\CustomDimensionSave( [
            'propertyId' => (string) self::PROPERTY, 'dimensionKey' => ' customer.plan ',
            'scope' => 'user', 'dataType' => 'integer', 'label' => 'Customer plan',
        ] );

        $controller->errorAction();

        $this->assertSame( 'base.customDimensionEdit', $controller->data['subview'] );
        $this->assertSame( [
            'dimensionKey' => 'customer.plan', 'scope' => 'user',
            'dataType' => 'integer', 'label' => 'Customer plan',
        ], $controller->data['submitted'] );
    }

}
