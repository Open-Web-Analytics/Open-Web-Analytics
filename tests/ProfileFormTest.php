<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The add-a-Profile form offers a website only, as the new-Property form
 * does, and the labels it shares with the Property screens are translated.
 */
final class ProfileFormTest extends TestCase
{
    protected function tearDown(): void
    {
        \OWA\Core\Strings::useTranslations( null );
    }

    private function template(): \OWA\Core\Template
    {
        return new class('base') extends \OWA\Core\Template {

            function createNonceFormField($action) { return "<!--nonce:$action-->"; }

            function makeLink($params = [], $add_state = false, $url = '', $xml = false, $add_nonce = false) {

                return 'LINK';
            }
        };
    }

    /** Under an app Property too: the form still offers only a website. */
    public function testANewProfileObservesAWebsiteOnly(): void
    {
        $t = $this->template();

        foreach ( [ 'headline' => 'Profile', 'action' => 'base.sitesAdd', 'edit' => false,
                    'site' => [ 'stream_type' => 'app' ], 'config' => [], 'validation_errors' => [],
                    'properties' => [] ] as $k => $v ) {
            $t->set( $k, $v );
        }

        $this->assertTrue( $t->set_template( 'sites_addoredit.php' ) );

        $doc = new DOMDocument();
        libxml_use_internal_errors( true );
        $doc->loadHTML( '<?xml encoding="UTF-8"><body>' . $t->fetch() . '</body>' );
        libxml_clear_errors();

        $xp = new DOMXPath( $doc );

        $options = [];

        foreach ( $xp->query( '//select[@name="streamType"]/option' ) as $option ) {
            /** @var DOMElement $option */
            $options[] = $option->getAttribute( 'value' );
        }

        $this->assertSame( [ 'web' ], $options );
        $this->assertSame( 0, $xp->query( '//input[@name="appId"]' )->length, 'The form still asks for an App ID.' );
        $this->assertSame( 1, $xp->query( '//input[@name="domain"]' )->length );
    }

    public function testThePropertyKindsAreTranslated(): void
    {
        \OWA\Core\Strings::useTranslations( [ 'A website' => 'Un site web', 'An app' => 'Une application' ] );

        $this->assertSame(
            [ \OWA\Module\Base\Entity\Property::TYPE_WEB => 'Un site web',
              \OWA\Module\Base\Entity\Property::TYPE_APP => 'Une application' ],
            \OWA\Module\Base\Entity\Property::types() );
    }

    public function testTheProfilesHeadingIsTranslated(): void
    {
        \OWA\Core\Strings::useTranslations( [ 'Profiles' => 'Profils' ] );

        $groups = $this->template()->settingsColumn(
            [ 'Profiles' => [ [ 'do' => 'base.sitesInvocation', 'label' => 'Main', 'params' => [ 'siteId' => 'x' ] ] ] ],
            [ 'do' => 'base.optionsGeneral' ] );

        $this->assertSame( 'Profils', $groups[0]['heading'] ?? null );
    }
}
