<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * The goal event definitions list names a condition's property by the label
 * the edit form's field chooser shows, not by its column.
 */
final class GoalEventDefinitionListTest extends TestCase
{
    public function testAConditionShowsItsPropertysLabel(): void
    {
        $out = $this->render([
            'id' => '7000000000000003', 'name' => 'Pricing', 'trigger_event_type' => 'page_view',
            'conditions' => [['property' => 'page_path', 'operator' => 'exact', 'value' => '/pricing']],
            'condition_match' => 'all', 'value' => 0, 'is_active' => 1, 'count_mode' => 'once_per_event',
        ]);

        $label = \OWA\Module\Base\Classes\GoalVocabulary::label('page_path');

        $this->assertSame('Page path', $label);
        $this->assertStringContainsString('<span class="owa_goalEventProperty">Page path</span>', $out);
        $this->assertStringNotContainsString('>page_path<', $out);
    }

    /** The edit form's chooser offers the same label for the same column. */
    public function testTheLabelIsTheChoosers(): void
    {
        $chooser = array_column(
            \OWA\Module\Base\Controller\GoalEventDefinitionEdit::conditionProperties('page_view'), 'label', 'name');

        $this->assertSame(\OWA\Module\Base\Classes\GoalVocabulary::label('page_path'), $chooser['page_path'] ?? null);
    }

    private function render(array $row): string
    {
        $t = new class('base') extends \OWA\Core\Template {

            function createNonceFormField($action) { return "<!--nonce:$action-->"; }

            function makeLink($params = [], $add_state = false, $url = '', $xml = false, $add_nonce = false) {

                return 'LINK';
            }
        };

        $t->set('headline', 'Goal Event Definitions');
        $t->set('propertyId', '7000000000000001');
        $t->set('goalEventDefinitions', [$row]);

        $this->assertTrue($t->set_template('goal_event_definitions.php'));

        return $t->fetch();
    }
}
