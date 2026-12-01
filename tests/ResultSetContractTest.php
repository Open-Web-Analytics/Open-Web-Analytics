<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Classes\PaginatedResultSet;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A result set's response is the fields PaginatedResultSet::FIELDS declares,
 * each once, and nothing else. The declaration is pinned to
 * tests/fixtures/result_set_contract.json, which OWA.resultSet's field list
 * is checked against too (tests/js/ResultSetContract.test.js): a field added,
 * dropped or renamed on one side fails here until the fixture is re-recorded
 * on purpose.
 */
final class ResultSetContractTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/result_set_contract.json';

    public function testTheDeclarationMatchesItsRecording(): void
    {
        $this->assertSame((array) json_decode((string) file_get_contents(self::FIXTURE), true), PaginatedResultSet::FIELDS,
            'The result set\'s fields changed. If that was intended, re-record the fixture from PaginatedResultSet::FIELDS '
            . 'and change OWA.resultSet.FIELDS with it.');
    }

    public function testEachFieldHasATypeAndADescription(): void
    {
        foreach (PaginatedResultSet::FIELDS as $name => $field) {
            $this->assertSame(['type', 'description'], array_keys($field), $name);
            $this->assertMatchesRegularExpression('/^[a-z]+(\|[a-z]+)*$/', $field['type'], $name);
            $this->assertNotSame('', trim($field['description']), $name);
        }
    }

    /** The response is exactly the declared fields, an empty result set's included. */
    public function testTheResponseIsTheDeclaredFields(): void
    {
        $rs = new PaginatedResultSet();
        $rs->generate([['pagePath' => ['value' => '/a']], ['pagePath' => ['value' => '/b']]],
            ['metrics' => ['pageViews'], 'dimensions' => ['pagePath']], ['resultsPerPage' => 1, 'page' => 1]);

        $json = json_decode((string) json_encode($rs), true);

        $this->assertSame(array_keys(PaginatedResultSet::FIELDS), array_keys($json));
        $this->assertSame(array_keys(PaginatedResultSet::FIELDS), array_keys(json_decode((string) json_encode(new PaginatedResultSet()), true)));
        $this->assertArrayNotHasKey('rowsRead', $json, 'what the query read is not in the response');
    }

    /** Page N is rows (N - 1) * resultsPerPage + 1 to N * resultsPerPage; `more` is a row past it, and query names the page. */
    public function testAPageIsItsRowsAndItsQuerySaysWhichPage(): void
    {
        $rows = array_map(static fn ($i) => ['n' => ['value' => $i]], range(1, 3));

        $rs = new PaginatedResultSet();
        $rs->generate($rows, ['metrics' => ['pageViews']], ['resultsPerPage' => 2, 'page' => 2]);

        $this->assertSame(2, $rs->page);
        $this->assertSame(2, $rs->resultsPerPage);
        $this->assertTrue($rs->more);
        $this->assertSame(2, $rs->getRowCount());
        $this->assertSame(['metrics' => ['pageViews'], 'page' => 2, 'resultsPerPage' => 2], $rs->query);
        $this->assertSame(2, $rs->calculateOffset());

        $last = new PaginatedResultSet();
        $last->generate(array_slice($rows, 0, 2), ['metrics' => ['pageViews']], ['resultsPerPage' => 2, 'page' => 3]);

        $this->assertNull($last->more);
    }
}
