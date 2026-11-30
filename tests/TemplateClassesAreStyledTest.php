<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Every class a settings template uses is one a stylesheet defines.
 *
 * Custom Dimensions was written with field, field_help and submit, which no
 * stylesheet has, and rendered as bare browser defaults. Listed templates
 * only: older ones carry JS hooks by class.
 */
final class TemplateClassesAreStyledTest extends TestCase
{
    public static function templates(): array
    {
        return [
            'custom dimensions' => ['custom_dimensions.php'],
            'custom dimension register' => ['custom_dimension_edit.php'],
            'reporting cubes'           => ['cube_status.php'],
            'reporting cube'            => ['cube_status_detail.php'],
            'cube status badge'         => ['cube_status_badge.php'],
            'system health'             => ['system_health.php'],
            'report not ready'          => ['report_not_ready.php'],
            'tracking tag'              => ['sites_invocation.php'],
        ];
    }

    /** @dataProvider templates */
    public function testEveryClassItUsesIsStyled(string $template): void
    {
        $markup = (string) file_get_contents(\OWA\Core\Env::root() . '/modules/Base/templates/' . $template);
        $css    = '';

        foreach ((array) glob(\OWA\Core\Env::root() . '/modules/Base/css/*.css') as $file) {
            $css .= file_get_contents($file);
        }

        preg_match_all('/class="([^"]+)"/', $markup, $m);

        $unstyled = [];

        foreach (array_unique(preg_split('/\s+/', implode(' ', $m[1]))) as $class) {
            if ($class !== '' && !preg_match('/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_-])/', $css)) {
                $unstyled[] = $class;
            }
        }

        $this->assertSame([], $unstyled, 'classes no stylesheet defines');
    }

    /** The goal edit form's help text classes. The rest of that template's classes are script hooks. */
    public function testTheGoalFormsHelpIsStyled(): void
    {
        $css = '';

        foreach ((array) glob(\OWA\Core\Env::root() . '/modules/Base/css/*.css') as $file) {
            $css .= file_get_contents($file);
        }

        $markup = (string) file_get_contents(\OWA\Core\Env::root() . '/modules/Base/templates/goal_event_definition_edit.php');

        foreach (['owa_goalTriggerHelp', 'owa_goalConditionHelp'] as $class) {
            $this->assertStringContainsString('class="' . $class . '"', $markup);
            $this->assertMatchesRegularExpression('/\.' . $class . '(?![A-Za-z0-9_-])[^{]*\{[^}]*font-size/', $css, $class);
        }
    }

    /** The code block's classes come from Template::codeBlock(), not a template file. */
    public function testTheCodeBlockIsStyled(): void
    {
        $css = '';

        foreach ((array) glob(\OWA\Core\Env::root() . '/modules/Base/css/*.css') as $file) {
            $css .= file_get_contents($file);
        }

        $markup = (new \OWA\Core\Template('base'))->codeBlock('<b>x</b>');
        preg_match_all('/class="([^"]+)"/', $markup, $m);

        foreach (array_unique(preg_split('/\s+/', implode(' ', $m[1]))) as $class) {
            if (strpos($class, 'fa') === 0) {
                continue; // Font Awesome's
            }
            $this->assertMatchesRegularExpression('/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_-])/', $css, $class);
        }
    }
}
