<?php

require_once( __DIR__ . '/AsAdministrator.php' );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The two Data Retention pages: the install's and each Property's.
 *
 * Both are install-administrator screens (edit_settings), both save behind a
 * nonce, and both forms carry what owa.retention.js needs to ask before a
 * save: which form it is, and where the preview route is.
 */
final class RetentionPagesTest extends TestCase
{
    use AsAdministrator;

    const ACTIONS = [
        'base.optionsRetention'        => \OWA\Module\Base\Controller\OptionsRetention::class,
        'base.optionsRetentionUpdate'  => \OWA\Module\Base\Controller\OptionsRetentionUpdate::class,
        'base.propertyRetention'       => \OWA\Module\Base\Controller\PropertyRetention::class,
        'base.propertyRetentionUpdate' => \OWA\Module\Base\Controller\PropertyRetentionUpdate::class,
    ];

    /** What the confirmation asks (base.retentionPreviewAjax). */
    const PREVIEW = \OWA\Module\Base\Controller\RetentionPreviewAjax::class;

    public function testEveryActionAndTheRouteAreRegistered(): void
    {
        $actions = (array) \OWA\Core\CoreAPI::serviceSingleton()->getMap( 'actions' );

        foreach ( array_keys( self::ACTIONS ) as $action ) {
            $this->assertArrayHasKey( $action, $actions, "$action is linked to but not registered" );
        }

        $this->assertSame( self::PREVIEW, $actions['base.retentionPreviewAjax']['class_name'] ?? null,
            'base.retentionPreviewAjax is what the confirmation asks' );
        $this->assertNull( \OWA\Core\CoreAPI::serviceSingleton()->getRestApiRoute( 'base', 'v1', 'retentionPreview', 'GET' ),
            'the preview is not a REST route' );
    }

    /** Retention is an install administrator's, even where it is set per Property. */
    public function testEveryScreenNeedsEditSettings(): void
    {
        foreach ( self::ACTIONS + [ 'base.retentionPreviewAjax' => self::PREVIEW ] as $action => $class ) {
            $this->assertSame( 'edit_settings', ( new $class( [] ) )->getRequiredCapability(), $action );
        }

        $nonce = new \ReflectionProperty( \OWA\Core\Controller::class, 'is_nonce_required' );

        foreach ( [ 'base.optionsRetentionUpdate', 'base.propertyRetentionUpdate' ] as $action ) {
            $class = self::ACTIONS[ $action ];
            $this->assertTrue( $nonce->getValue( new $class( [] ) ), "$action saves, so it needs a nonce" );
        }
    }

    public function testTheInstallSaveReturnsToItsOwnPage(): void
    {
        $m = new \ReflectionMethod( \OWA\Module\Base\Controller\OptionsRetentionUpdate::class, 'returnAction' );

        $this->assertSame( 'base.optionsRetention', $m->invoke( new \OWA\Module\Base\Controller\OptionsRetentionUpdate( [] ) ) );
    }

    /** Both windows on the install page, in a form the confirmation binds to. */
    public function testTheInstallPageRendersBothWindows(): void
    {
        $template = new \OWA\Core\Template( 'base' );
        $template->set_template( 'options_retention.php' );
        $template->set( 'settings_fieldsets', owa_test_page_fieldsets( 'base.optionsRetention', \OWA\Module\Base\Module::class ) );
        $template->set( 'settings_page_title', 'Data Retention' );

        $html = (string) $template->fetch();

        $this->assertNotSame( '', trim( $html ), 'an empty render is a template error' );
        $this->assertStringContainsString( 'config[base.raw_retention_months]', $html );
        $this->assertStringContainsString( 'config[base.cube_retention_months]', $html );
        $this->assertStringContainsString( 'data-owa-retention-form="install"', $html );
        $this->assertStringContainsString( 'data-owa-retention-preview=', $html );
        $this->assertStringContainsString( 'base.retentionPreviewAjax', $html );
        $this->assertStringContainsString( 'data-owa-retention-preview-nonce=', $html );
        $this->assertStringContainsString( 'value="base.optionsRetentionUpdate"', $html );
    }

    private function renderPropertyPage(): string
    {
        $template = new \OWA\Core\Template( 'base' );
        $template->set_template( 'property_retention.php' );
        $template->set( 'headline', 'Data Retention' );
        $template->set( 'property', [ 'id' => '7781000000000009', 'name' => 'Owner\'s shop' ] );

        return (string) $template->fetch();
    }

    /**
     * The Property's window in a form that names the Property. With nothing set
     * for the install it is a plain field whose blank says "Same as event
     * data"; with an install window, it inherits that until overridden.
     */
    public function testThePropertyPageRendersItsWindow(): void
    {
        $was = \OWA\Core\CoreAPI::getSetting( 'base', 'cube_retention_months' );

        try {
            \OWA\Core\CoreAPI::setSetting( 'base', 'cube_retention_months', null );
            $html = $this->renderPropertyPage();

            $this->assertStringContainsString( 'config[base.cube_retention_months]', $html );
            $this->assertStringContainsString( 'placeholder="Same as event data"', $html );
            $this->assertStringNotContainsString( 'data-owa-override=', $html, 'nothing set above, nothing to override' );
            $this->assertStringContainsString( 'data-owa-retention-form="property"', $html );
            $this->assertStringContainsString( 'data-owa-retention-property="7781000000000009"', $html );
            $this->assertStringContainsString( 'Owner&#039;s shop', $html, 'named, and escaped' );

            \OWA\Core\CoreAPI::setSetting( 'base', 'cube_retention_months', 12 );
            $this->assertStringContainsString( 'data-owa-override=', $this->renderPropertyPage(),
                'it inherits the install\'s window until overridden' );
        } finally {
            \OWA\Core\CoreAPI::setSetting( 'base', 'cube_retention_months', $was );
        }
    }

    /**
     * A number field that says what blank means is wide enough to say it. At
     * the browser's default width "Same as event data" would read "Same".
     * Roughly 0.55em a character, and 3em for the
     * padding and the spinner.
     */
    public function testANumberFieldIsWideEnoughForWhatBlankMeans(): void
    {
        $css = (string) file_get_contents( \OWA\Core\Env::root() . '/modules/Base/css/owa.report.css' );

        $this->assertMatchesRegularExpression(
            '/#panel input\[type="number"\]\[placeholder\] \{\s*width: (\d+)em;/', $css );

        preg_match( '/#panel input\[type="number"\]\[placeholder\] \{\s*width: (\d+)em;/', $css, $width );

        $blanks = [];

        foreach ( (array) glob( \OWA\Core\Env::root() . '/modules/*/settings.php' ) as $file ) {

            preg_match_all( "/'blank'\s*=>\s*'([^']*)'/", (string) file_get_contents( $file ), $found );
            $blanks = array_merge( $blanks, $found[1] );
        }

        $this->assertContains( 'Same as event data', $blanks, 'the declarations this reads have moved' );

        foreach ( $blanks as $blank ) {
            $this->assertLessThanOrEqual( (int) $width[1], strlen( $blank ) * 0.55 + 3,
                sprintf( '"%s" does not fit a %sem field', $blank, $width[1] ) );
        }
    }

    /** The Property tier of the settings nav links its Data Retention page, for administrators only. */
    public function testThePropertyNavLinksThePage(): void
    {
        $controller = new \OWA\Module\Base\Controller\PropertyRetention( [] );
        $nav = new \ReflectionMethod( \OWA\Core\Controller::class, 'getHierarchyNav' );

        $entries = array_filter( (array) ( self::asAdministrator( fn () => $nav->invoke( $controller, '', '7781000000000009' ) )['Property'] ?? [] ),
            fn ( $e ) => $e['do'] === 'base.propertyRetention' );

        $this->assertCount( 1, $entries );
        $entry = reset( $entries );
        $this->assertSame( 'Data retention', $entry['label'] );
        $this->assertSame( 'edit_settings', $entry['capability'] );
        $this->assertSame( [ 'propertyId' => '7781000000000009' ], $entry['params'] );
    }

    /** A save names a Property that exists, and a window the declaration accepts. */
    public function testThePropertySaveIsValidated(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'loads a Property' );
        }

        foreach ( [
            [ 'propertyId' => '999999999999' ],
            [],
        ] as $params ) {
            $this->assertContains( 'propertyId', $this->validatedNames( $params ), json_encode( $params ) );
        }
    }

    /** @return string[] the names the controller's validator was given */
    private function validatedNames( array $params ): array
    {
        $controller = new \OWA\Module\Base\Controller\PropertyRetentionUpdate( $params );
        $controller->validate();

        $v = new \ReflectionProperty( \OWA\Core\Controller::class, 'v' );
        $validator = $v->getValue( $controller );

        if ( ! $validator ) {
            return [];
        }

        $list = new \ReflectionProperty( $validator, 'validations' );

        return array_column( (array) $list->getValue( $validator ), 'name' );
    }
}
