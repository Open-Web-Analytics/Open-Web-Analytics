<?php

use PHPUnit\Framework\TestCase;

/**
 * The modules screen's roster says Yes or No for "Schema Up to Date?".
 */
final class ModulesRosterTemplateTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {

        require_once __DIR__ . '/bootstrap_owa.php';
    }

    private function render( bool $current ): string
    {

        $template = new \OWA\Core\Template( 'base' );
        $template->setTemplateFile( 'base', 'options_modules.php' );

        $template->set( 'settings_page_title', 'Modules' );
        $template->set( 'modules', [ 'Probe' => [
            'name'                    => 'base',
            'display_name'            => 'Probe',
            'description'             => 'A module.',
            'current_schema_version'  => 2,
            'required_schema_version' => $current ? 2 : 3,
            'schema_uptodate'         => $current,
            'activated_by'            => '',
            'status'                  => 'active',
        ] ] );

        return (string) $template->fetch();
    }

    public function testAnUpToDateSchemaSaysYes(): void
    {

        $this->assertSame( [ '2', '2', 'Yes' ], $this->cells( $this->render( true ) ) );
    }

    public function testAnOutOfDateSchemaSaysNo(): void
    {

        $this->assertSame( [ '2', '3', 'No' ], $this->cells( $this->render( false ) ) );
    }

    /** @return list<string> the row's plain cells: current schema, required schema, up to date */
    private function cells( string $html ): array
    {

        $this->assertNotSame( '', $html, 'an empty render is a template error' );
        preg_match_all( '#<TD>([^<]*)</TD>#', $html, $m );

        return $m[1];
    }
}
