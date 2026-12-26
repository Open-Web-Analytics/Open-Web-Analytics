<?php

require_once( __DIR__ . '/AsAdministrator.php' );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The Property roster and its rename.
 *
 * The migration NAMES Properties for you -- from the domain, or from whichever
 * site it saw first. Without a screen those names are permanent, and they are
 * what the site selector groups by, so a bad one is visible on every report.
 * That is what this screen is for; the rest of a Property is not editable here
 * because nothing else about it was auto-generated.
 */
final class PropertyAdminScreensTest extends TestCase
{
    use AsAdministrator;

    private function data( $controller ): array
    {
        $property = new \ReflectionProperty( \OWA\Core\Controller::class, 'data' );

        return (array) $property->getValue( $controller );
    }

    /** The view a settings screen names once its action() has run. */
    private function viewAfterAction( string $class, array $params = [] ): string
    {
        $controller = new $class( $params );
        $controller->action();

        return (string) ( $this->data( $controller )['view'] ?? '' );
    }

    public function testBothActionsAreRegisteredWhereTheAdminPanelPointsThem(): void
    {
        $service = \OWA\Core\CoreAPI::serviceSingleton();
        $actions = (array) $service->getMap( 'actions' );

        foreach ( [ 'base.propertyProfile', 'base.propertyEdit',
                         'base.organizationProfile', 'base.organizationEdit' ] as $action ) {

            $this->assertArrayHasKey(
                $action, $actions,
                "$action is linked to but not registered, so the screen 404s." );
        }
    }

    /**
     * A refused save shows the form again as it was sent, not what is stored.
     *
     * A redirect carries only scalars, so redirecting would drop the settings
     * and their Override switches and reload the stored Property: one field to
     * correct would mean entering every other change again.
     */
    public function testARefusedSaveShowsTheFormAsItWasSent(): void
    {
        $config   = [ 'base' => [ 'example_setting' => 'typed value' ] ];
        $override = [ 'base' => [ 'example_setting' => '1' ] ];

        $controller = new \OWA\Module\Base\Controller\PropertyEdit( [
            'name' => 'Typed name', 'propertyType' => 'web', 'domain' => '',
            'description' => 'Typed description', 'config' => $config, 'override' => $override ] );

        $controller->errorAction();
        $data = $this->data( $controller );

        $this->assertNotSame( 'redirect', $data['view_method'] ?? null, 'rendered in place, not redirected' );
        $this->assertSame( 'base.propertyProfile', $data['subview'] ?? null );
        $this->assertSame( 'Typed name', $data['property']['name'] ?? null );
        $this->assertSame( 'Typed description', $data['property']['description'] ?? null );
        $this->assertSame( 'web', $data['property']['property_type'] ?? null );
        $this->assertSame( [ 'config' => $config, 'override' => $override ], $data['posted'] ?? null );
        $this->assertSame( 3002, $data['error_code'] ?? null );
    }

    /** Renaming is capability-gated and nonce-protected, like every other mutation. */
    public function testTheRenameIsGuardedLikeOtherMutations(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyEdit( [] );

        $this->assertSame( 'edit_sites', $controller->getRequiredCapability() );

        $nonce = new \ReflectionProperty( \OWA\Core\Controller::class, 'is_nonce_required' );

        $this->assertTrue(
            $nonce->getValue( $controller ),
            'A rename that any page could trigger cross-site is a mutation without a nonce.' );
    }

    /**
     * A blank name is refused. It is not cosmetic: the selector groups by this
     * name and falls back to the domain when it is empty, so a Property renamed
     * to nothing reads as though it had been deleted.
     */
    public function testABlankNameIsRefused(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyEdit(
            [ 'propertyId' => '123', 'name' => '   ' ] );

        $controller->validate();

        $v = new \ReflectionProperty( \OWA\Core\Controller::class, 'v' );
        $validator = $v->getValue( $controller );

        $this->assertNotEmpty( $validator, 'Nothing validates the rename at all.' );

        $property = new \ReflectionProperty( $validator, 'validations' );

        $names = [];

        foreach ( (array) $property->getValue( $validator ) as $validation ) {
            $names[] = $validation['name'];
        }

        $this->assertContains(
            'name', $names, 'The name is not validated, so a Property can be renamed to nothing.' );
    }


    /**
     * The names a validator was given, so a test can ask what is checked.
     *
     * @return string[]
     */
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

    /**
     * A web Property needs a domain.
     *
     * The domain is the ORIGIN a tracking request is accepted or refused on, so
     * a web Property without one has nothing to check against -- the field was
     * optional and quietly load-bearing. Asked on the ADD path, where the kind
     * comes from the request because there is no row to read it from.
     */
    public function testAWebPropertyMustHaveADomain(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyEdit(
            [ 'name' => 'Example', 'propertyType' => 'web', 'domain' => '  ' ] );

        $controller->validate();

        $this->assertContains( 'domain', $this->validatedNames( $controller ),
            'A website Property can be created with no domain, so there is no origin to check '
            . 'a tracking request against.' );
    }

    /**
     * And an app Property is not asked for one.
     *
     * An app is identified by its Profiles' bundle ids. Requiring a domain of
     * it would be asking for a value that names nothing.
     */
    public function testAnAppPropertyIsNotAskedForADomain(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyEdit(
            [ 'name' => 'Example', 'propertyType' => 'app', 'domain' => '' ] );

        $controller->validate();

        $this->assertNotContains( 'domain', $this->validatedNames( $controller ),
            'An app Property is required to have a domain, which names nothing about an app.' );
    }

    /**
     * An unknown kind is WEB, not "not web".
     *
     * The kind decides whether the domain is required, so anything that is not
     * a kind must not become a way to skip that check. Web is both the default
     * and the stricter of the two, which is why it is the fallback.
     */
    public function testAnUnknownPropertyKindIsTreatedAsWeb(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyEdit(
            [ 'name' => 'Example', 'propertyType' => 'nonsense', 'domain' => '' ] );

        $controller->validate();

        $this->assertContains( 'domain', $this->validatedNames( $controller ),
            'An unrecognised property type skips the domain requirement, so naming a bogus kind '
            . 'is a way to create a web Property with no origin.' );
    }

    /**
     * Falsy reads as web.
     *
     * The column arrives by migration and is NULL on every Property that
     * predates it -- and every one of those is a website, minted from sites
     * that had domains. Reading NULL as anything else would reclassify the
     * entire install at once.
     */
    public function testAPropertyWithNoStoredKindIsAWebsite(): void
    {
        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );

        $this->assertSame( \OWA\Module\Base\Entity\Property::TYPE_WEB,
            $property->getPropertyType(),
            'A Property with no stored type is not read as a website, so every Property that '
            . 'predates the column changes kind.' );

        $this->assertTrue( $property->isWebProperty() );
    }

    /**
     * The kind is chosen once and is not editable.
     *
     * It decides which identifier the Property is known by, and every Profile
     * beneath it is set up against that identifier -- so an edit that changed
     * it would invalidate all of them at once. The form states it on the edit
     * path; this is the half that makes it true of the row.
     */
    public function testAnEditDoesNotWriteThePropertyKind(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'saves a Property' );
        }

        $add = new \OWA\Module\Base\Controller\PropertyEdit( [
            'name' => 'Kind probe ' . uniqid(), 'propertyType' => 'app', 'domain' => '' ] );
        $add->action();

        $id = (string) ( $this->data( $add )['propertyId'] ?? '' );

        try {
            $this->assertSame( \OWA\Module\Base\Entity\Property::TYPE_APP, $this->storedKind( $id ),
                'Nothing writes property_type on an add, so every new Property is created without a kind.' );

            ( new \OWA\Module\Base\Controller\PropertyEdit( [
                'propertyId' => $id, 'name' => 'Kind probe renamed', 'propertyType' => 'web',
                'domain' => 'kind-probe.example.test' ] ) )->action();

            $this->assertSame( \OWA\Module\Base\Entity\Property::TYPE_APP, $this->storedKind( $id ),
                'The edit writes property_type, so renaming an app Property can turn it into a web one.' );
        } finally {
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DELETE FROM %s WHERE id = ?',
                \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ), [ $id ] );
        }
    }

    private function storedKind( string $propertyId ): ?string
    {
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf( 'SELECT property_type FROM %s WHERE id = ?',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ), [ $propertyId ] );

        return $row['property_type'] ?? null;
    }

    /**
     * The kind is offered only where it can be answered.
     *
     * A select on the edit path would offer a choice the save ignores, which is
     * worse than not offering it: the screen would accept the change and the
     * row would not.
     */
    public function testTheKindIsAskedOnAddAndStatedOnEdit(): void
    {
        $body = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/property_profile.php' );

        $this->assertStringContainsString( '$owa_isNew', $body,
            'The Property form does not distinguish the add path from the edit path, so the '
            . 'kind is either asked twice or never.' );

        $this->assertStringContainsString( 'owa_statedValue', $body,
            'The edit path does not STATE the kind, so a Property does not say what it is.' );

        /*
         * Posted either way. A form that shows the kind but does not send it
         * would have the save fall back to the default -- belt to the edit
         * branch's braces above.
         */
        $this->assertStringContainsString( 'propertyType', $body );
    }


    /**
     * The Organization is the one tier a user could not name.
     *
     * There is exactly one, created as "My Organization" by the installer or by
     * Update021 -- a name nobody chose -- and it heads the roster, so leaving it
     * uneditable meant the tier describing the user was the only one they could
     * not touch.
     */
    public function testTheOrganizationCanBeRenamedAndIsGuardedTheSameWay(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationEdit( [] );

        $this->assertSame( 'edit_settings', $controller->getRequiredCapability() );

        $nonce = new \ReflectionProperty( \OWA\Core\Controller::class, 'is_nonce_required' );

        $this->assertTrue( $nonce->getValue( $controller ) );

        $controller->validate();

        $v = new \ReflectionProperty( \OWA\Core\Controller::class, 'v' );

        $this->assertNotEmpty(
            $v->getValue( $controller ),
            'A blank Organization name would leave the roster headed by nothing.' );
    }


    /** Changing who has a Property is a mutation: nonce-protected. */
    public function testTheAccessSaveNeedsANonce(): void
    {

        $nonce = new \ReflectionProperty( \OWA\Core\Controller::class, 'is_nonce_required' );

        $this->assertTrue( $nonce->getValue( new \OWA\Module\Base\Controller\PropertyAccessUpdate( [] ) ) );
    }

    /** The Organization's stored name, past the entity cache. */
    private static function organizationName( $id ): string
    {

        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf( 'SELECT name FROM %s WHERE id = ?',
            \OWA\Core\CoreAPI::entityFactory( 'base.organization' )->getTableName() ), [ (string) $id ] );

        return (string) ( (array) $row )['name'];
    }

    /**
     * A rename stores the trimmed name on the one Organization and returns to
     * its screen with its message; a blank one, through the dispatcher's
     * checks, changes nothing and is drawn again with its reason.
     */
    public function testARenameIsStoredTrimmedAndABlankOneIsNot(): void
    {

        if ( ! owa_test_db_available() ) {

            $this->markTestSkipped( 'renames the Organization' );
        }

        $id  = ( new \OWA\Module\Base\Classes\SiteManager() )->ensureOrganization();
        $was = self::organizationName( $id );

        try {
            $rename = new \OWA\Module\Base\Controller\OrganizationEdit( [ 'name' => '  Renamed Organization  ' ] );
            $rename->action();
            $data = $this->data( $rename );

            $this->assertSame( 'Renamed Organization', self::organizationName( $id ) );
            $this->assertSame( 'redirect', $data['view_method'] ?? null );
            $this->assertSame( 'base.organizationProfile', $data['do'] ?? null );
            $this->assertSame( 3201, $data['status_code'] ?? null );

            $refused = self::asAdministrator( function () {

                $user = \OWA\Core\CoreAPI::getCurrentUser();
                $auth = $user->isAuthenticated();
                $user->setAuthStatus( true );

                // A screen, signed in by this process: an earlier test may have left the REST API's request type or sign-in.
                $mode   = \OWA\Core\CoreAPI::getSetting( 'base', 'request_type' );
                $method = new \ReflectionProperty( \OWA\Core\Auth::get_instance(), 'auth_method' );
                $was    = $method->getValue( \OWA\Core\Auth::get_instance() );
                \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', \OWA\Core\RequestType::UI );
                $method->setValue( \OWA\Core\Auth::get_instance(), null );

                try {
                    return (array) ( new \OWA\Module\Base\Controller\OrganizationEdit( [ 'do' => 'base.organizationEdit',
                        'nonce' => \OWA\Core\CoreAPI::createNonce( 'base.organizationEdit' ), 'name' => '   ' ] ) )->doAction();
                } finally {
                    $user->setAuthStatus( $auth );
                    \OWA\Core\CoreAPI::setSetting( 'base', 'request_type', $mode );
                    $method->setValue( \OWA\Core\Auth::get_instance(), $was );
                }
            } );

            // Refused by its validation, past the capability and nonce checks, and
            // the Organization screen drawn again with the reason (SettingsForm::redrawRefused()).
            $this->assertSame( 'base.organizationProfile', $refused['subview'] ?? null );
            $this->assertStringContainsString( 'Name is required.', (string) json_encode( $refused['validation_errors'] ?? [] ) );
            $this->assertArrayNotHasKey( 'status_code', $refused, 'not "renamed"' );
            $this->assertSame( 'Renamed Organization', self::organizationName( $id ), 'a blank name is refused' );
        } finally {
            $restore = \OWA\Core\CoreAPI::entityFactory( 'base.organization' );
            $restore->load( $id );
            $restore->set( 'name', $was );
            $restore->update();
        }
    }

    /**
     * The selector is enhanced with chosen, as the dimension pickers are.
     *
     * A native select renders an OPTGROUP heading as a greyed, unselectable
     * line, which on a long list is easy to miss and impossible to search --
     * so the grouping is there but does not read as grouping.
     */
    public function testTheSiteControlReplacesTheOldSelect(): void
    {
        $js = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/src/reporting/owa.report.js' );

        $this->assertStringContainsString( '#owa_siteControl', $js );

        /*
         * The CALL, not the name. The name still appears in a comment
         * explaining why the lookup went -- asserting on the bare name made
         * this test trip over its own documentation.
         */
        $this->assertStringNotContainsString(
            'jQuery("#owa_reportSiteFilterSelect', $js,
            'reload() still reads the select the site control replaced. That lookup returns '
            . 'undefined and the guard around it skips silently, so the report would keep '
            . 'loading while ignoring the site.' );

        $template = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/site_control.php' );

        foreach ( [ 'owa_siteControlOrgs', 'owa_siteControlProperties' ] as $column ) {

            $this->assertStringContainsString(
                $column, $template, "The control is missing its $column column." );
        }

        /*
         * It stops at the Property. A report is of a Property, so choosing a
         * Profile there would choose nothing a report reads.
         */
        $this->assertStringNotContainsString(
            'owa_siteControlProfiles', $template,
            'The control still offers Profiles to report on.' );

        $this->assertStringContainsString(
            "'propertyId' => \$owa_p['id'],", $template,
            'Choosing a Property does not open a report of it.' );

        $this->assertStringContainsString(
            "'do' => 'base.propertyProfile'", $template,
            'The Properties column offers no way to edit a Property.' );

        /*
         * The tracker id is listed beside each Profile on the roster, because
         * it is the value that goes in a tag.
         */
        $roster = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/property_profiles.php' );

        $this->assertStringContainsString(
            "\$owa_prof['site_id']", $roster,
            'A Profile is listed without its tracking id.' );
    }
    /**
     * A settings screen is named ONCE, where it is registered.
     *
     * registerSettingsPage() takes one title, and the nav label and the page
     * heading both read it. This test
     * enforces the mechanism, not a list of matching strings: a screen that
     * names itself a second time is the thing that could drift, so that is what
     * fails here -- even when the two names happen to agree today.
     */
    public function testASettingsScreenIsNamedOnlyWhereItIsRegistered(): void
    {
        $panels = (array) \OWA\Core\CoreAPI::getAdminPanels();

        $checked   = 0;
        $untitled  = [];
        $duplicate = [];

        foreach ( $panels as $items ) {

            foreach ( (array) $items as $item ) {

                $action = (string) ( $item['do'] ?? '' );

                if ( $action === '' ) {
                    continue;
                }

                $checked++;

                // The registration is the one place a title may be stated.
                if ( \OWA\Core\CoreAPI::settingsPageTitle( $action ) === '' ) {

                    $untitled[] = $action;
                    continue;
                }

                list( $module, $name ) = array_pad( explode( '.', $action, 2 ), 2, '' );

                $dir = \OWA\Core\Env::root() . '/modules/' . \OWA\Core\Lib::moduleDirName( $module ) . '/';

                // The screen's View class, if it has one, or the template its
                // controller declares (Controller::setSubview()).
                foreach ( [ $dir . 'View/' . ucfirst( $name ) . '.php',
                                 $dir . 'Controller/' . ucfirst( $name ) . '.php' ] as $file ) {

                    if ( ! file_exists( $file ) ) {
                        continue;
                    }

                    if ( preg_match( "#set\(\s*'headline'|'headline'\s*=>#", (string) file_get_contents( $file ) ) ) {

                        $duplicate[] = $action . ' (' . basename( dirname( $file ) ) . '/' . basename( $file ) . ' sets its own headline)';
                    }
                }
            }
        }

        // Never vacuous: a registry that resolved nothing would otherwise pass.
        $this->assertGreaterThan( 0, $checked,
            'no settings panel was found, so this checked nothing.' );

        $this->assertSame( [], $untitled,
            "These settings screens are registered without a title, so the nav has "
          . "nothing to label them with and the page has nothing to head itself with:\n"
          . implode( "\n", $untitled ) );

        $this->assertSame( [], $duplicate,
            "A settings screen is titled by registerSettingsPage() and nowhere else. "
          . "These state a second name, which is how the two drifted apart before:\n"
          . implode( "\n", $duplicate ) );
    }

    /**
     * The settings nav is for install-wide configuration only.
     *
     * Everything else hangs off the hierarchy and is reached from the site
     * control. A "Goal Settings" entry in a global menu could not say WHICH
     * site's goals it meant, and "User Management" put the people who belong to
     * an Organization somewhere that never mentioned one.
     *
     * Timezone is the one that must NOT move down: yyyymmdd and nine other date
     * parts are baked into every fact row at collection in the configured zone,
     * so it is not retroactive, and two Profiles disagreeing would put rows of
     * different meanings in one table with nothing recording which.
     */
    public function testTheSettingsNavHoldsOnlyInstallWideOptions(): void
    {
        $panels = (array) \OWA\Core\CoreAPI::getAdminPanels();

        $actions = [];

        foreach ( $panels as $items ) {
            foreach ( (array) $items as $item ) {
                $actions[] = $item['do'];
            }
        }

        foreach ( [ 'base.users'        => 'the Organization',
                         'base.sites'        => 'the site control',
                         'base.goalEventDefinitions' => 'a Profile' ] as $gone => $where ) {

            $this->assertNotContains(
                $gone, $actions,
                "$gone is still in the settings nav -- it belongs to $where now." );
        }

        /*
         * SUPERSEDED. The install-wide options are back in the same nav, at the
         * top, as an Installation group -- possible only because every session
         * now lands on a Profile, so the tile is always populated and one nav
         * can carry both halves without either looking broken.
         *
         * The panels stay registered because that map is what the Installation
         * group is BUILT from: a module registering one still appears.
         */
        $this->assertContains(
            'base.optionsModules', $actions,
            'The Installation group is built from the admin panel map, so a panel removed '
            . 'from it disappears from the nav entirely.' );
    }

    /** Each tier is reachable from the control, which is the only way in now. */
    public function testEveryTierIsReachableFromTheControl(): void
    {
        $template = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/site_control.php' );

        /*
         * base.goalEventDefinitions is NOT in this list. getHierarchyNav() files
         * Goal Event Definitions under Property, so the "edit" link on any row
         * reaches the settings screen whose left-hand nav carries it -- and goals
         * are per Property, not per Profile: owa_goal_event_definition is keyed on
         * property_id.
         *
         * What this guards is that each TIER is reachable, which is what the
         * control is for.
         */
        foreach ( [ 'base.organizationProfile' => 'the Organization',
                         'base.propertyProfile'     => 'a Property' ] as $action => $what ) {

            $this->assertStringContainsString(
                $action, $template,
                "The control offers no way to reach $what, and the settings nav no longer does." );
        }

        /*
         * A Profile is reached through its Property: the control stops there,
         * the settings column lists the Property's Profiles under it, with the
         * way to add one, and the roster's rows lead to each Profile's own
         * screens.
         */
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        $profiles = (array) ( self::asAdministrator( fn () => $method->invoke( $controller, '', 'p' ) )['Profiles'] ?? [] );

        $this->assertSame( 'base.sitesProfile', end( $profiles )['do'] ?? null,
            'No way from a Property to a new Profile.' );
        $this->assertSame( [ 'propertyId' => 'p' ], end( $profiles )['params'] ?? null );

        $roster = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/property_profiles.php' );

        foreach ( [ 'base.sitesProfile', 'base.profileSettings', 'base.sitesInvocation' ] as $action ) {

            $this->assertStringContainsString( "'do' => '$action'", $roster,
                "The roster does not lead to $action." );
        }
    }

    /**
     * The hierarchy screens carry the control, not the settings nav.
     *
     * They are reached FROM the control and describe a tier of the tree;
     * showing the install's settings menu beside them would offer a way out
     * that has nothing to do with where you are.
     */
    public function testTheHierarchyScreensUseTheControlNotTheSettingsNav(): void
    {
        $wrapper = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/options_hierarchy.php' );

        // The control is drawn in the header; the wrapper keeps the slot it
        // moves into on a narrow screen.
        $this->assertStringContainsString( 'owa_railSiteControl', $wrapper );
        $this->assertStringContainsString( "include( 'site_control.php' )",
            (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/header.php' ) );
        $this->assertStringNotContainsString(
            'view->panels', $wrapper,
            'The hierarchy wrapper renders the settings panels.' );

    }

    /** Each hierarchy screen ends on the hierarchy wrapper, not the settings nav. */
    public function testTheHierarchyScreensRenderInTheHierarchyWrapper(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'The screens load the Organization from the database.' );
        }

        foreach ( [ 'OrganizationProfile', 'PropertyProfile', 'SitesProfile' ] as $screen ) {

            $this->assertSame( 'base.optionsHierarchy',
                $this->viewAfterAction( "\\OWA\\Module\\Base\\Controller\\{$screen}" ),
                "$screen still renders inside the install settings nav." );
        }
    }
    /**
     * The fan-out is closed until asked for.
     *
     * It shipped open on every page load: a class rule setting display:flex
     * outranks the UA stylesheet's [hidden]{display:none}, so the markup said
     * hidden and the panel rendered anyway. The attribute is for assistive
     * technology; the class is what actually shows it, and both have to agree.
     */
    public function testTheFanOutIsHiddenUntilOpened(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        /*
         * Anchored to the start of a line. Unanchored, this matched
         * '.owa_siteControl.is-open .owa_siteControlPanel {' -- which contains
         * the same substring and sets display:flex -- so the assertion below
         * was reading the wrong rule entirely.
         */
        $panel = substr( $css, strpos( $css, "\n.owa_siteControlPanel {" ) );
        /*
         * Terminated on a brace at the START of a line. The first bare '}' is
         * inside this rule's own comment -- it quotes [hidden]{display:none} --
         * so cutting there truncated the block before the declaration being
         * asserted on.
         */
        $panel = substr( $panel, 0, strpos( $panel, "\n}" ) );

        $this->assertStringContainsString(
            'display: none', $panel,
            'The panel does not hide itself, so it renders open on every page load -- the '
            . 'hidden attribute alone loses to a class rule setting display.' );

        $this->assertStringContainsString(
            '.owa_siteControl.is-open .owa_siteControlPanel', $css,
            'Nothing shows the panel when the tile is clicked.' );

        $js = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/src/reporting/owa.report.js' );

        /*
         * SINGLE quoted. $panel is a real variable in this test, so in double
         * quotes the needle became the CSS text plus ".on('click', 'a'" -- and
         * unlike an undefined variable, that interpolates silently.
         */
        $this->assertStringContainsString(
            '$panel.on(\'click\', \'a\'', $js,
            'A link inside the panel leaves it open under a pending navigation, which reads '
            . 'as though the click missed.' );
    }
    /**
     * The tiers get a nested nav, not one page carrying several forms.
     *
     * A Property's name and a Profile's goals are different screens under
     * different headings. Stacking them on one page would mean a page that
     * saves in pieces and a heading structure that says nothing about which
     * tier each section belongs to.
     */
    public function testTheHierarchyHasItsOwnNestedNav(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        /* With no context at all, only the Organization can be offered: there
           is no Property or Profile to name. */
        $bare = (array) self::asAdministrator( fn () => $method->invoke( $controller, '', '' ) );

        /* Installation is always present -- it is install-wide and needs no
           context. What must NOT appear without a site is Property or Profile. */
        /* My Preferences needs no context either -- it is about the person, not
           about anything in the tree -- so it is present here too, at the head. */
        $this->assertSame(
            [ 'My Preferences', 'Instance', 'Organization' ], array_keys( $bare ),
            'A screen with no site in context still offered Property or Profile links, '
            . 'which would point at nothing.' );

        $labels = array_column( $bare['Organization'], 'label' );

        $this->assertContains(
            'Users', $labels,
            'User accounts live in the Organization, so Users belongs under it.' );

        /* Given a Property, its group appears -- still without a Profile. */
        $withProperty = (array) self::asAdministrator( fn () => $method->invoke( $controller, '', 'some-property-id' ) );

        $this->assertSame(
            [ 'My Preferences', 'Instance', 'Organization', 'Property', 'Profiles' ],
            array_keys( $withProperty ) );
    }

    /** Every item declares the capability that gates it. */
    public function testEveryNavItemIsGated(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        foreach ( (array) self::asAdministrator( fn () => $method->invoke( $controller, '', 'p' ) ) as $group => $items ) {

            foreach ( $items as $item ) {

                $this->assertNotEmpty(
                    $item['capability'],
                    "$group / {$item['label']} names no capability, so it is offered to "
                    . 'anyone who can see the page.' );
            }
        }
    }

    public function testTheNavIsRenderedUnderTheControl(): void
    {
        $wrapper = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/options_hierarchy.php' );

        // In the slide-out menu the control sits above the nav: the tile says
        // which thing the nav is about.
        $this->assertStringContainsString( 'owa_railSiteControl', $wrapper );
        $this->assertStringContainsString( "include( 'nav_shell.php' )", $wrapper );

        $this->assertLessThan(
            strpos( $wrapper, 'nav_shell.php' ),
            strpos( $wrapper, 'owa_railSiteControl' ),
            'The nav is above the tile; the tile is what says which thing the nav is about.' );

        // On a desktop it is in the header, right of the logo and left of the nav.
        $header = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/header.php' );

        $this->assertLessThan( strpos( $header, 'site_control.php' ), strpos( $header, 'owa_logo' ) );
        $this->assertLessThan( strpos( $header, 'owa_navigation' ), strpos( $header, 'site_control.php' ) );
    }
    /**
     * Each tier's screens are separate pages, not sections of one: details,
     * observation settings and allowed users each save on their own and belong
     * to their own tier. Access is not a Profile concern.
     */
    public function testTheProfileFormsAreSeparateScreens(): void
    {
        $controller = new \OWA\Module\Base\Controller\OrganizationProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        $nav = (array) self::asAdministrator( fn () => $method->invoke( $controller, 'a-site', 'a-property' ) );

        // The tabs of the Profile's page, in this order.
        $this->assertSame(
            [ 'base.sitesInvocation' => 'Tracking tag', 'base.profileSettings' => 'Observation settings',
                   'base.sitesProfile' => 'Details' ],
            array_column( $nav['Observation Profile'], 'label', 'do' ) );

        $profile = array_column( $nav['Observation Profile'], 'label', 'do' );

        $property = array_column( $nav['Property'], 'label', 'do' );

        $this->assertSame( 'Details', $property['base.propertyProfile'] ?? null );
        /*
         * Goal event definitions sit under the PROPERTY, not the Profile.
         *
         * A behaviour worth counting is a fact about the website: two Profiles
         * of one Property both want the same signup counted, and defining it
         * twice is how the two drift.
         */
        $this->assertSame( 'Goal event definitions', $property['base.goalEventDefinitions'] ?? null );
        $this->assertArrayNotHasKey( 'base.goalEventDefinitions', $profile,
            'Goal event definitions are listed under the Observation Profile as well, so the same '
            . 'list appears twice and it is unclear which tier owns it.' );
        $this->assertSame(
            'Access', $property['base.propertyAccess'] ?? null,
            'Access is granted to a website, so it belongs under the Property.' );

        $this->assertSame(
            'Details', array_column( $nav['Organization'], 'label', 'do' )['base.organizationProfile'] ?? null );
    }

    /**
     * The tile shows all three tiers even on a screen about a higher one.
     *
     * Editing the Organization carries no siteId, so the tile drew the
     * Organization over two blank lines -- which reads as nothing selected
     * rather than as a screen about a higher tier.
     */
    public function testAHigherTierScreenStillHasACurrentProfile(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable.' );
        }

        $controller = new \OWA\Module\Base\Controller\OrganizationProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'resolveCurrentSiteId' );

        $this->assertNotEmpty(
            $method->invoke( $controller, '' ),
            'No Profile is resolved, so the tile renders two of its three tiers blank.' );

        $this->assertSame(
            'given-one', $method->invoke( $controller, 'given-one' ),
            'A siteId already in context must win over the fallback.' );
    }
    /**
     * Arriving from the control's edit link on another Property must move the
     * whole nav, not just the Property group.
     *
     * That link carries a propertyId and no siteId, so resolving "the current
     * Profile" fell through to the first site the user could see -- and the
     * tile and Profile group then described a different Property from the one
     * whose screen was open.
     */
    public function testAPropertyInContextPicksAProfileOfThatProperty(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable.' );
        }

        $controller = new \OWA\Module\Base\Controller\PropertyProfile( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'resolveCurrentSiteId' );

        $allowed = new \ReflectionMethod( \OWA\Core\Controller::class, 'getSitesAllowedForCurrentUser' );

        /* Every Profile of each Property -- the requirement is MEMBERSHIP, not
           a particular one, so recording only one per Property would assert
           something stricter than the code promises. */
        $byProperty = [];

        foreach ( (array) $allowed->invoke( $controller ) as $site ) {

            $parent = $site->get( 'property_id' );

            if ( $parent ) {
                $byProperty[ $parent ][] = $site->get( 'site_id' );
            }
        }

        if ( count( $byProperty ) < 2 ) {
            $this->markTestSkipped( 'Needs at least two parented Properties.' );
        }

        foreach ( $byProperty as $propertyId => $profiles ) {

            /* (string) because a numeric array key comes back as an int -- the
               same coercion that made the resolver's strict comparison miss. */
            $propertyId = (string) $propertyId;

            $this->assertContains(
                $method->invoke( $controller, '', $propertyId ), $profiles,
                'The Profile resolved does not belong to the Property in context, so the '
                . 'tile and the nav would describe a different website.' );
        }

        /* A siteId already in hand still wins -- the Property is only a
           fallback for arriving without one. */
        $this->assertSame(
            'explicit', $method->invoke( $controller, 'explicit', array_key_first( $byProperty ) ) );
    }

    /**
     * The Settings gear and the install-wide entries name a Property and no
     * Profile. Screens that did not read it showed the first Property the
     * user may see, whichever one they had switched to.
     */
    public function testASettingsScreenKeepsThePropertyBeingLookedAt(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable.' );
        }

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'resolveCurrentSiteId' );

        $allowed = new \ReflectionMethod( \OWA\Core\Controller::class, 'getSitesAllowedForCurrentUser' );

        $byProperty = [];

        foreach ( (array) $allowed->invoke( new \OWA\Module\Base\Controller\OptionsGeneral( [] ) ) as $site ) {

            if ( $site->get( 'property_id' ) ) {
                $byProperty[ (string) $site->get( 'property_id' ) ][] = $site->get( 'site_id' );
            }
        }

        if ( count( $byProperty ) < 2 ) {
            $this->markTestSkipped( 'Needs at least two parented Properties.' );
        }

        // Not the first: a fallback to the first would pass too.
        $propertyId = (string) array_keys( $byProperty )[ count( $byProperty ) - 1 ];
        $profiles   = $byProperty[ $propertyId ];

        $this->assertContains(
            $method->invoke( new \OWA\Module\Base\Controller\OptionsGeneral( [ 'propertyId' => $propertyId ] ) ),
            $profiles, 'The propertyId on the request was ignored.' );
    }

    /**
     * A screen opened with a Profile's siteId is of that Profile's Property.
     * Users, the install-wide settings screens and System health ignored it
     * and showed the first Property the user may see.
     */
    public function testASettingsScreenKeepsTheProfileOnTheRequest(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable.' );
        }

        // Two Properties of one Profile each, so one is not the fallback.
        $properties = [ '7789000000000201', '7789000000000202' ];

        foreach ( $properties as $i => $id ) {

            owa_test_remove_property( $id );

            $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
            $property->setProperties( [ 'id' => $id, 'name' => 'Keeps the Profile ' . $i,
                'domain' => owa_test_property_domain( $id ),
                'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB, 'creation_date' => time() ] );
            $this->assertTrue( $property->create(), 'seeding owa_property' );

            $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' );
            $site->setProperties( [ 'id' => (int) $id * 10, 'site_id' => 'keeps-profile-' . $i,
                'property_id' => $id, 'name' => 'Keeps the Profile ' . $i, 'domain' => 'example.test' ] );
            $this->assertTrue( $site->create(), 'seeding owa_site' );
        }

        \OWA\Core\CoreAPI::forgetRegisteredSites();

        try {
            $this->assertEachScreenKeeps( 'keeps-profile-0', 'keeps-profile-1' );
        } finally {
            foreach ( $properties as $id ) {
                owa_test_remove_property( $id );
            }
        }
    }

    private function assertEachScreenKeeps( string $a, string $b ): void
    {
        $resolve  = new \ReflectionMethod( \OWA\Core\Controller::class, 'resolveCurrentSiteId' );
        $fallback = (string) self::asAdministrator( fn () => $resolve->invoke( new \OWA\Module\Base\Controller\Users( [] ), '' ) );

        // Not the fallback, which a screen that ignores the siteId shows.
        $siteId = $fallback === $a ? $b : $a;

        $screens = [
            'Users'            => fn ( $c ) => $c->success(),
            'OptionsGeneral'   => fn ( $c ) => $c->action(),
            'OptionsModules'   => fn ( $c ) => $c->action(),
            'OptionsRetention' => fn ( $c ) => $c->action(),
            'OptionsUpdates'   => fn ( $c ) => $c->action(),
            'CubeStatusDetail' => fn ( $c ) => \OWA\Module\Base\Controller\CubeStatus::hierarchy( $c ),
        ];

        foreach ( $screens as $class => $run ) {

            $fqcn       = '\\OWA\\Module\\Base\\Controller\\' . $class;
            $controller = new $fqcn( [ 'siteId' => $siteId ] );

            self::asAdministrator( fn () => $run( $controller ) );

            $this->assertSame( $siteId, (string) ( $this->data( $controller )['params']['siteId'] ?? '' ),
                "$class ignored the siteId on the request." );
        }
    }

    /** Each screen says what it is for, in the hierarchy's words. */
    public function testEveryHierarchyScreenExplainsItself(): void
    {
        $screens = [
            'organization_profile.php'   => 'Organization',
            'property_profile.php'       => 'Property',
            'property_access.php'        => 'Property',
            'profile_settings.php'       => 'Observation Profile',
            'sites_addoredit.php'        => 'Observation Profile',
            'goal_event_definitions.php' => 'Observation Profile',
        ];

        foreach ( $screens as $template => $term ) {

            $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/' . $template );

            $this->assertStringContainsString(
                'owa_panelIntro', $body, "$template does not say what the screen is for." );

            $this->assertStringContainsString(
                $term, $body,
                "$template does not name the tier it belongs to, so its wording predates "
                . 'the hierarchy.' );

            /*
             * One headline. profile_settings carried the panel headline AND the
             * old "Site Settings" legend, so the screen showed two titles.
             */
            $this->assertLessThanOrEqual(
                1, substr_count( $body, '<legend>' ),
                "$template still has a legend competing with its headline." );
        }
    }
    /**
     * The screens speak the hierarchy's language, not the flat one.
     *
     * These pages describe Organizations, Properties and Observation Profiles.
     * Saying "website" or "site" in the prose leaves the flat model showing
     * through in the one place it is most confusing -- the screens that exist
     * to teach the hierarchy.
     *
     * Only visible prose. Identifiers -- siteId, base.site, owa_siteControl --
     * are the wire and the code, and renaming those is a different change.
     */
    public function testTheScreensDoNotSpeakOfSitesOrWebsites(): void
    {
        $templates = [ 'organization_profile.php', 'property_profile.php',
                            'property_access.php', 'profile_settings.php',
                            'sites_addoredit.php' ];

        foreach ( $templates as $template ) {

            $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/' . $template );

            /*
             * Visible text only: the HTML without PHP, tags and comments, and
             * the English the template passes to t() and tn().
             */
            $prose = preg_replace( '/<\?php.*?\?>/s', ' ', $body );
            $prose = preg_replace( '/<!--.*?-->/s', ' ', $prose );
            $prose = strip_tags( $prose );

            foreach ( \OWA\Core\Strings::callsIn( $body ) as $call ) {

                $prose .= ' ' . strip_tags( $call['text'] . ' ' . $call['plural'] );
            }

            /*
             * Approved exceptions, all of one kind: naming the real-world thing
             * being observed, rather than using "site" as a stand-in for a
             * Property or an Observation Profile.
             *
             * "Access is granted to the website" was the mistake -- it named a
             * thing the UI does not have. "A website" as the ANSWER to what a
             * Profile observes is not: a Profile is typed web or app, that type
             * decides which identifier it needs, and there is no other word for
             * the web one. Same for naming what a domain points at.
             */
            foreach ( [
                'website or application being observed',
                'domain of the website being observed',
                'website or product is called',
                'A website',
            ] as $approved ) {

                $prose = str_replace( $approved, '', $prose );
            }

            $this->assertDoesNotMatchRegularExpression(
                '/\bweb ?sites?\b/i', $prose,
                "$template still says site or website in text a user reads. These screens "
                . 'describe Properties and Observation Profiles.' );
        }
    }
    /**
     * Nothing sits after a screen's save button.
     *
     * The Organization screen carried a "Manage users" link below its submit,
     * left over from before Users had a place in the nav. Anything after the
     * button reads as part of the form you just chose not to fill in.
     */
    public function testNothingFollowsTheSaveButton(): void
    {
        $templates = [ 'organization_profile.php', 'property_profile.php' ];

        foreach ( $templates as $template ) {

            $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/' . $template );

            $after = substr( $body, strrpos( $body, 'type="submit"' ) );
            $after = preg_replace( '/<\?php.*?\?>/s', ' ', $after );

            $this->assertStringNotContainsString(
                '<a ', $after,
                "$template has a link after its save button. Navigation belongs in the "
                . 'hierarchy nav, not trailing the form.' );
        }
    }

    /**
     * The tile sits at the same height on a report and on a settings screen.
     *
     * Its spacing was stated twice -- a 20px margin scoped to the report
     * container, and a 24px cell padding on the settings page -- so it rendered
     * at two different heights on screens a person moves between constantly.
     * One rule owns it now, and the settings page pads only its content column.
     */
    public function testTheTileSitsAtTheSameHeightEverywhere(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        $this->assertSame(
            0, substr_count( $css, '.owa_reportContainer .owa_siteControl' ),
            'The report page states the tile spacing separately, so the two can drift.' );

        $rule = substr( $css, strpos( $css, "\n.owa_siteControl {" ) );
        $rule = substr( $rule, 0, strpos( $rule, "\n}" ) );

        $this->assertMatchesRegularExpression(
            '/margin:\s*\d+px 0/', $rule,
            'The tile has no vertical margin of its own, so each context supplies one.' );

        $this->assertStringContainsString(
            'td.owa_hierarchyContent {', $css,
            'The settings page pads both cells, stacking with the tile margin and putting '
            . 'the tile lower there than on a report.' );
    }

    /**
     * One measure per screen.
     *
     * #panel is a plain div in a table cell, so with no width it collapsed to
     * whatever the widest field happened to be, and the intro wrapped at a
     * column that changed from screen to screen. Inner width:550px wrappers
     * then made the form narrower than the paragraph above it.
     */
    public function testThePaneSetsTheMeasureNotTheContent(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        $panel = substr( $css, strpos( $css, "\n.owa_hierarchyContent #panel {" ) );
        $panel = substr( $panel, 0, strpos( $panel, "\n}" ) );

        $this->assertStringContainsString(
            'max-width', $panel,
            'The pane shrink-wraps its content, so every screen wraps at a different column.' );

        foreach ( [ 'organization_profile.php', 'property_profile.php' ] as $template ) {

            $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/' . $template );

            $this->assertStringNotContainsString(
                'width:550px', $body,
                "$template sets its own width inside the pane, making the form narrower "
                . 'than the text above it.' );
        }
    }
    /**
     * Settings screens draw no breadcrumb: the column and the Property chooser
     * say where you are. The params fallback stays, because the column reads
     * the current Property and Profile from them.
     */
    public function testSettingsScreensHaveNoBreadcrumb(): void
    {
        $this->assertFileDoesNotExist( \OWA\Core\Env::root() . '/modules/Base/templates/hierarchy_breadcrumb.php' );

        $wrapper = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/options_hierarchy.php' );

        $this->assertStringNotContainsString( 'breadcrumb', $wrapper );

        // A screen that sets only siteId and propertyId still hands the column both.
        $data = [ 'siteId' => 'owatest-site', 'propertyId' => '7000000000000001' ];
        $view = \OWA\Core\CoreAPI::viewFactory( 'base.optionsHierarchy' );
        $view->setData( $data );
        $view->render( $data );

        $params = (array) $view->body->get( 'params' );

        foreach ( $data as $key => $value ) {
            $this->assertSame( $value, $params[ $key ] ?? null,
                'A screen that sets only siteId or propertyId would leave the column without its Property.' );
        }

        $this->assertFalse( $view->body->get( 'hierarchy_tier' ) );

        // And params a screen sets win.
        $data += [ 'params' => [ 'siteId' => 'owatest-other', 'propertyId' => '7000000000000002' ] ];
        $view = \OWA\Core\CoreAPI::viewFactory( 'base.optionsHierarchy' );
        $view->setData( $data );
        $view->render( $data );

        $this->assertSame( $data['params'], (array) $view->body->get( 'params' ) );
    }

    /** One description per screen. */
    public function testNoScreenDescribesItselfTwice(): void
    {
        foreach ( [ 'organization_profile.php', 'property_profile.php',
                         'property_access.php', 'profile_settings.php' ] as $template ) {

            $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/' . $template );

            $this->assertSame(
                1, substr_count( $body, 'owa_panelIntro' ),
                "$template has more than one intro." );

            /*
             * Counted only ABOVE the first form. A .description lower down can
             * be a field's help text or an alternative branch, neither of which
             * competes with the intro -- Property Access had exactly that in an
             * else, and counting the whole file called it a duplicate.
             */
            $head = substr( $body, 0, strpos( $body, '<form' ) ?: strlen( $body ) );

            $this->assertSame(
                0, substr_count( $head, 'class="description"' ),
                "$template describes itself twice before its first form -- Property Access "
                . 'carried both the intro and the old inline description.' );
        }
    }
    /**
     * A grid inside the pane must not out-weigh the page it sits on.
     *
     * owa.admin.css gives .management a 1px #9f9f9f box, 14px cells and
     * UNSIZED headers, so the column labels rendered larger than the heading
     * above them and the grid read as heavier than its own screen.
     */
    public function testGridsAreQuieterThanTheHeadingAboveThem(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        $this->assertStringContainsString(
            '.owa_hierarchyContent #panel table.management th', $css,
            'Grid headers are unsized inside the pane, so they inherit larger than the '
            . 'page heading.' );

        // Sizes are the type scale's variables, declared on :root in rem.
        preg_match_all( '/(--owa-text-[a-z]+):\s*([\d.]+)rem/', $css, $tokens, PREG_SET_ORDER );
        $scale = [];
        foreach ( $tokens as $token ) {
            $scale[ $token[1] ] = (float) $token[2];
        }

        $sizeOf = function ( string $selector ) use ( $css, $scale ) {
            $block = substr( $css, strpos( $css, $selector ) );
            $block = substr( $block, 0, strpos( $block, "\n}" ) );
            if ( preg_match( '/font-size:\s*([\d.]+)rem/', $block, $m ) ) {
                return (float) $m[1];
            }
            if ( preg_match( '/font-size:\s*var\((--owa-text-[a-z]+)\)/', $block, $m ) ) {
                return $scale[ $m[1] ] ?? null;
            }
            return null;
        };

        $h = $sizeOf( '.owa_hierarchyContent .panel_headline {' );
        $t = $sizeOf( '.owa_hierarchyContent #panel table.management th' );

        $this->assertNotNull( $h, 'the heading has no size to compare against' );
        $this->assertNotNull( $t, 'the grid header has no size of its own' );

        $this->assertLessThan( $h, $t,
            'A column label is larger than the page heading it sits under.' );
    }

    /** Goal Event Definitions renders in the pane like every other hierarchy screen. */
    public function testGoalEventDefinitionsUsesThePaneConvention(): void
    {
        $body = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/goal_event_definitions.php' );

        $this->assertStringContainsString(
            '<div id="panel">', $body,
            'Goal Event Definitions uses subview_content, so none of the pane styling reaches it and it '
            . 'looks like a different application.' );

        $this->assertStringNotContainsString( 'subview_content', $body );
    }
    /**
     * A Property is added from the fan-out, and a Profile from its Property's
     * roster.
     *
     * The fan-out replaced the Tracked Sites roster, which had an "Add New"
     * link. With that roster gone and no link here, adding a Property was not
     * possible at all: PropertyProfile always loaded an existing row.
     */
    public function testAPropertyAndAProfileCanBeAdded(): void
    {
        $template = (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/templates/site_control.php' );

        $this->assertSame(
            1, substr_count( $template, 'class="owa_siteControlAdd' ),
            'The Properties column needs a way to add one.' );

        /* Add is a different route from edit: no id. */
        $this->assertStringContainsString(
            "[ 'do' => 'base.propertyProfile' ]", $template,
            'The Properties column has no add link, only per-row edit links.' );

        /* The Profile is added to the Property whose roster it is. */
        $roster = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/templates/property_profiles.php' );

        $this->assertStringContainsString(
            "'do' => 'base.sitesProfile', 'propertyId' => \$view->propertyId", $roster,
            'The roster adds a Profile without saying which Property it is for.' );
    }

    /**
     * One form serves add and edit, so the two cannot drift.
     *
     * PropertyEdit must not require the row to exist when creating -- an
     * entityExists check on an absent id makes adding impossible, which is the
     * shape the screen shipped in.
     */
    public function testAPropertyCanBeAddedNotOnlyEdited(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyProfile( [] );
        $controller->action();

        $data = new \ReflectionProperty( \OWA\Core\Controller::class, 'data' );

        $this->assertEmpty(
            ( (array) $data->getValue( $controller ) )['propertyId'] ?? null,
            'The add form arrived carrying an id, so it would edit something.' );

        $add = new \OWA\Module\Base\Controller\PropertyEdit( [ 'name' => 'New', 'propertyType' => 'web',
            'domain' => 'new.example.test' ] );
        $add->validate();

        $this->assertNotContains( 'propertyId', $this->validatedNames( $add ),
            'entityExists runs unconditionally, so a create can never validate.' );

        $edit = new \OWA\Module\Base\Controller\PropertyEdit( [ 'propertyId' => '7000000000000001', 'name' => 'Old',
            'propertyType' => 'web', 'domain' => 'old.example.test' ] );
        $edit->validate();

        $this->assertContains( 'propertyId', $this->validatedNames( $edit ), 'an edit names a Property that exists' );

        if ( ! owa_test_db_available() ) {
            return;
        }

        $add->action();

        $id  = (string) ( $this->data( $add )['propertyId'] ?? '' );
        $row = (array) \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf( 'SELECT organization_id FROM %s WHERE id = ?',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ), [ $id ] );

        \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DELETE FROM %s WHERE id = ?',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ), [ $id ] );

        $this->assertSame( (string) ( new \OWA\Module\Base\Classes\SiteManager() )->ensureOrganization(),
            (string) ( $row['organization_id'] ?? '' ),
            'A new Property with no Organization would sit outside the hierarchy.' );
    }
    /**
     * Help text lines up with the field it describes.
     *
     * owa.css positions .form-instructions at left:150px -- an offset for a
     * layout with labels in a left column. These forms stack label, field, help
     * text, so that offset pushed the help text out past the field.
     *
     * Reset rather than nudged: overriding only `left` leaves the element
     * positioned, which is the half-fix that looks right until something moves.
     */
    public function testHelpTextIsNotOffsetFromItsField(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        $rule = substr( $css, strpos( $css, '.owa_hierarchyContent #panel .form-instructions {' ) );
        $rule = substr( $rule, 0, strpos( $rule, "\n}" ) );

        $this->assertStringContainsString( 'position: static', $rule,
            'The help text is still positioned, so its inherited left offset applies.' );
        $this->assertStringContainsString( 'left: auto', $rule );
    }
    /**
     * One settings nav, install-wide options at the top.
     *
     * The Installation group is built from the registered admin panels, not
     * listed by hand -- MaxmindGeoip and Sqs both register one, and a list
     * of Base's two would leave theirs unreachable.
     */
    public function testInstallWideOptionsHeadTheSameNav(): void
    {
        $controller = new \OWA\Module\Base\Controller\OptionsModules( [] );

        $method = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        $nav = (array) self::asAdministrator( fn () => $method->invoke( $controller, '', '' ) );

        /*
         * Install-wide options head the SCOPE CHAIN -- install, Organization,
         * Property, Profile -- which is the ordering this is about.
         *
         * They are not literally first: My Preferences sits above them,
         * and it is not a step in that chain. It is the group about the person
         * rather than about the tree, so it is neither wider nor narrower than
         * the rest and does not belong anywhere inside their order.
         */
        $groups = array_keys( $nav );

        $this->assertSame( 'My Preferences', $groups[0],
            'Your own settings head the nav; they belong to no scope in the tree.' );

        $this->assertSame(
            [ 'Instance', 'Organization' ],
            array_values( array_diff( $groups, [ 'My Preferences' ] ) ),
            'Install-wide options are the widest scope in the tree, so they head it -- the '
            . 'order reads install, Organization, Property, Profile.' );

        $actions = array_column( $nav['Instance'], 'do' );

        foreach ( [ 'base.optionsGeneral', 'base.optionsModules' ] as $expected ) {
            $this->assertContains( $expected, $actions );
        }

        $this->assertGreaterThan(
            2, count( $actions ),
            'Only Base\'s panels appear, so the group is hardcoded rather than built from '
            . 'the registry -- a module adding one would be unreachable.' );

        /* Those screens render in the hierarchy wrapper, or the nav would
           vanish the moment you used it. */
        foreach ( [ 'OptionsGeneral', 'OptionsModules' ] as $screen ) {

            $this->assertSame( 'base.optionsHierarchy',
                $this->viewAfterAction( "\\OWA\\Module\\Base\\Controller\\{$screen}" ), $screen );
        }
    }

    /**
     * There is one settings nav, and no base.options menu beside it for the
     * module screens: two menus would make a settings surface that looks like a
     * different application depending on which link you followed.
     */
    public function testTheOldSettingsMenuIsGone(): void
    {
        $this->assertFileDoesNotExist( \OWA\Core\Env::root() . '/modules/Base/View/Options.php' );
        $this->assertFileDoesNotExist( \OWA\Core\Env::root() . '/modules/Base/templates/options.php' );

        /* Including the module screens -- they are settings like any other. */
        // The screen reads its module's settings, which a module that is not active has not loaded.
        $c = \OWA\Core\CoreAPI::configSingleton();
        $c->set( 'maxmind_geoip', 'db_edition', $c->get( 'maxmind_geoip', 'db_edition' ) );

        foreach ( [ \OWA\Module\MaxmindGeoip\Controller\OptionsGeoip::class,
                         \OWA\Module\Sqs\Controller\OptionsSqs::class ] as $module ) {

            $this->assertSame( 'base.optionsHierarchy', $this->viewAfterAction( $module ),
                "$module still renders in the retired settings menu." );
        }
    }
}
