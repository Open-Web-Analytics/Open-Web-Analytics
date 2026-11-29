<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A user name may not contain any of the user_id_illegal_chars setting, in any
 * position (Validation\UserName), and Sanitize::cleanUserId() removes every
 * one of them, wherever it is.
 *
 * No database: both read only the setting.
 */
final class UserNameValidationTest extends TestCase
{
    private function fails( $value ): bool
    {
        $v = new \OWA\Core\Validation\UserName();
        $v->setValues( $value );
        $v->validate();

        return (bool) $v->hasError;
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'first character, a quote'       => [ '\'owner' ],
            'first character, a space'       => [ ' owner' ],
            'first character, a parenthesis' => [ '(owner' ],
            'middle'                         => [ 'ow;ner' ],
            'last'                           => [ 'owner|' ],
            'only the character'             => [ '"' ],
        ];
    }

    /** @dataProvider refused */
    public function testAnIllegalCharacterAnywhereIsRefused( string $name ): void
    {
        $this->assertTrue( $this->fails( $name ) );
    }

    public function testAPlainNameIsAccepted(): void
    {
        $this->assertFalse( $this->fails( 'owner.example-1' ) );
        $this->assertFalse( $this->fails( 'owner@example.com' ) );
    }

    public function testNoNameIsLeftToRequired(): void
    {
        $this->assertFalse( $this->fails( null ) );
    }

    public function testANameThatIsNotAStringIsRefused(): void
    {
        $this->assertTrue( $this->fails( [ 'owner' ] ) );
    }

    public function testTheMessage(): void
    {
        $v = new \OWA\Core\Validation\UserName();
        $v->setValues( '(owner' );
        $v->validate();

        $this->assertSame( 'The user name contains characters that are not allowed.', $v->getErrorMsg() );
    }

    public function testCleaningRemovesACharacterInTheFirstPosition(): void
    {
        $this->assertSame( 'owner', \OWA\Module\Base\Classes\Sanitize::cleanUserId( '\'owner' ) );
        $this->assertSame( 'owner', \OWA\Module\Base\Classes\Sanitize::cleanUserId( '(ow)ner' ) );
        $this->assertSame( 'colleague', \OWA\Module\Base\Classes\Sanitize::cleanUserId( 'colleague' ) );
    }

    /**
     * The characters are the setting's, not a list of the code's own: with
     * only '#' illegal, '#' is refused and removed, and '(' is not.
     *
     * @covers-setting base.user_id_illegal_chars
     */
    public function testTheIllegalCharactersAreTheSettings(): void
    {

        $was = \OWA\Core\CoreAPI::getSetting( 'base', 'user_id_illegal_chars' );
        \OWA\Core\CoreAPI::setSetting( 'base', 'user_id_illegal_chars', [ '#' ] );

        try {
            $this->assertTrue( $this->fails( '#owner' ) );
            $this->assertFalse( $this->fails( '(owner' ) );
            $this->assertSame( 'owner', \OWA\Module\Base\Classes\Sanitize::cleanUserId( '#owner' ) );
            $this->assertSame( '(owner', \OWA\Module\Base\Classes\Sanitize::cleanUserId( '(owner' ) );
        } finally {
            \OWA\Core\CoreAPI::setSetting( 'base', 'user_id_illegal_chars', $was );
        }
    }
}
