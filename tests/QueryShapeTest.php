<?php

use OWA\Core\Params;
use OWA\Module\Base\Classes\ConstraintParts;
use OWA\Module\Base\Classes\ResultSetManager;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A report query's parts as data -- metrics, dimensions, sort, segment,
 * dimensionFilters, metricFilters -- and why each is refused: the one check
 * (Core\Params with ResultSetManager::QUERY_PARAMS), which REST, Ajax, the PHP
 * API and every definition run. The cases live here; elsewhere a test only
 * shows that its path runs this check.
 */
final class QueryShapeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: mixed, 2: string|null}> field, value, the message (null: taken)
     */
    public static function cases(): array
    {
        $a = [ 'dimension' => 'pagePath', 'value' => '/a' ];

        return [
            // Filters.
            'a dimension filter'           => [ 'dimensionFilters', [ $a ], null ],
            'every part a filter takes'    => [ 'dimensionFilters', [ [ 'dimension' => 'pageTitle', 'operator' => '=@', 'value' => 'tent' ] ], null ],
            'an empty test'                => [ 'dimensionFilters', [ [ 'dimension' => 'attributedAd', 'operator' => 'notEmpty' ] ], null ],
            'a number value'               => [ 'dimensionFilters', [ [ 'dimension' => 'priorSessionCount', 'value' => 0 ] ], null ],
            'the value zero'               => [ 'dimensionFilters', [ [ 'dimension' => 'isGoalEvent', 'value' => '0' ] ], null ],
            'no filters'                   => [ 'dimensionFilters', [], null ],
            'a metric filter'              => [ 'metricFilters', [ [ 'metric' => 'pageViews', 'operator' => '>=', 'value' => 10 ] ], null ],
            'filters as text'              => [ 'dimensionFilters', 'pagePath==/a', 'dimensionFilters=pagePath==/a: Not a list of filters.' ],
            'one filter, not a list'       => [ 'dimensionFilters', $a, 'dimensionFilters: Not a list of filters.' ],
            'a filter that is not one'     => [ 'dimensionFilters', [ 'pagePath==/a' ], 'dimensionFilters: Filter 1 is not an object.' ],
            'a key it does not take'       => [ 'dimensionFilters', [ $a + [ 'field' => 'x' ] ],
                'dimensionFilters: Filter 1 has field, which a dimension filter does not take. It takes dimension, operator, value.' ],
            'a parameter, in a query'      => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath', 'fromParam' => 'pagePath' ] ],
                'dimensionFilters: Filter 1 has fromParam, which a dimension filter does not take. It takes dimension, operator, value.' ],
            'the other kind\'s key'        => [ 'metricFilters', [ [ 'dimension' => 'pageViews', 'value' => 10 ] ],
                'metricFilters: Filter 1 has dimension, which a metric filter does not take. It takes metric, operator, value.' ],
            'no name'                      => [ 'dimensionFilters', [ [ 'value' => '/a' ] ], 'dimensionFilters: Filter 1 names no dimension.' ],
            'a blank name'                 => [ 'metricFilters', [ [ 'metric' => ' ', 'value' => 1 ] ], 'metricFilters: Filter 1 names no metric.' ],
            'an operator that is not one'  => [ 'dimensionFilters', [ $a + [ 'operator' => '~~' ] ],
                'dimensionFilters: ~~ is not an operator a dimension filter takes.' ],
            'an empty test of a metric'    => [ 'metricFilters', [ [ 'metric' => 'pageViews', 'operator' => 'empty' ] ],
                'metricFilters: empty is not an operator a metric filter takes.' ],
            'an empty test with a value'   => [ 'dimensionFilters', [ [ 'dimension' => 'attributedAd', 'operator' => 'empty', 'value' => 'x' ] ],
                'dimensionFilters: The filter on attributedAd is empty, which takes no value.' ],
            'no value'                     => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath' ] ], 'dimensionFilters: The filter on pagePath has no value.' ],
            'a blank value'                => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath', 'value' => ' ' ] ], 'dimensionFilters: The filter on pagePath has no value.' ],
            'a list value'                 => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath', 'value' => [ '/a' ] ] ], 'dimensionFilters: The filter on pagePath has no value.' ],
            'a Yes/No value'               => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath', 'value' => true ] ], 'dimensionFilters: The filter on pagePath has no value.' ],
            'each refused part'            => [ 'dimensionFilters', [ [ 'dimension' => 'pagePath' ], $a, [ 'value' => 1 ] ],
                'dimensionFilters: The filter on pagePath has no value. Filter 3 names no dimension.' ],

            // The segment: dimension filters.
            'a segment'                    => [ 'segment', [ [ 'dimension' => 'deviceType', 'value' => 'mobile' ] ], null ],
            'a segment as text'            => [ 'segment', 'dynamic::deviceType==mobile', 'segment=dynamic::deviceType==mobile: Not a list of filters.' ],
            'a segment on a metric key'    => [ 'segment', [ [ 'metric' => 'pageViews', 'value' => 1 ] ],
                'segment: Filter 1 has metric, which a dimension filter does not take. It takes dimension, operator, value.' ],

            // Names.
            'metrics'                      => [ 'metrics', [ 'sessions', 'pageViews' ], null ],
            'dimensions'                   => [ 'dimensions', [ 'pagePath' ], null ],
            'names as text'                => [ 'metrics', 'sessions,pageViews', 'metrics=sessions,pageViews: Not a list of metric names.' ],
            'names keyed'                  => [ 'dimensions', [ 'a' => 'pagePath' ], 'dimensions: Not a list of dimension names.' ],
            'a blank name in a list'       => [ 'dimensions', [ 'pagePath', '' ], 'dimensions: Item 2 is not a dimension name.' ],
            'names in one item'            => [ 'metrics', [ 'sessions,pageViews' ], 'metrics: Item 1 is not a metric name.' ],
            'a name that is not text'      => [ 'metrics', [ 1 ], 'metrics: Item 1 is not a metric name.' ],

            // Sort.
            'a sort'                       => [ 'sort', [ [ 'name' => 'sessions', 'descending' => true ], [ 'name' => 'pagePath' ] ], null ],
            'a sort as text'               => [ 'sort', 'sessions-', 'sort=sessions-: Not a list of sorts.' ],
            'a sort item that is not one'  => [ 'sort', [ 'sessions' ], 'sort: Sort 1 is not an object.' ],
            'a sort key it does not take'  => [ 'sort', [ [ 'name' => 'sessions', 'order' => 'desc' ] ],
                'sort: Sort 1 has order, which a sort does not take. It takes name, descending.' ],
            'a sort on nothing'            => [ 'sort', [ [ 'descending' => true ] ], 'sort: Sort 1 names nothing to sort by.' ],
            'descending as a body sends it' => [ 'sort', [ [ 'name' => 'sessions', 'descending' => '1' ] ], null ],
            'descending as text'           => [ 'sort', [ [ 'name' => 'sessions', 'descending' => 'yes' ] ], 'sort: Sort 1: descending is true or false.' ],
        ];
    }

    /**
     * @dataProvider cases
     * @param mixed $value
     */
    public function testEachPartIsCheckedOnce( string $field, $value, ?string $message ): void
    {
        $problems = Params::problems( [ $field => ResultSetManager::QUERY_PARAMS[ $field ] ], [ $field => $value ] );

        $this->assertSame( $message === null ? [] : [ $field => $message ], $problems );
    }

    /** What a query takes, declared once: six parts, of these types. */
    public function testTheDeclarations(): void
    {
        $types = array_map( static fn ( $d ) => $d['type'] . ( isset( $d['kind'] ) ? ':' . $d['kind'] : '' ), ResultSetManager::QUERY_PARAMS );

        $this->assertSame( [
            'metrics'          => 'names:metric',
            'dimensions'       => 'names:dimension',
            'sort'             => 'sorts',
            'segment'          => 'filters:dimension',
            'dimensionFilters' => 'filters:dimension',
            'metricFilters'    => 'filters:metric',
        ], $types );
    }

    /** A required list is not empty: REST's metrics. */
    public function testARequiredListIsNotEmpty(): void
    {
        $d = [ 'metrics' => ResultSetManager::QUERY_PARAMS['metrics'] + [ 'required' => true ] ];

        $this->assertSame( [ 'metrics' => 'metrics: metrics needs a value.' ], Params::problems( $d, [ 'metrics' => [] ] ) );
        $this->assertSame( [], Params::problems( $d, [ 'metrics' => [ 'sessions' ] ] ) );
    }

    /** A definition's filter may read its value from a parameter it declares; nothing else may. */
    public function testOnlyADefinitionReadsAParameter(): void
    {
        $part = [ [ 'dimension' => 'pagePath', 'fromParam' => 'pagePath' ] ];

        $this->assertSame( [], ConstraintParts::problems( $part, 'dimension', true ) );
        $this->assertSame( [ 'The filter on pagePath has a value and a parameter; give one.' ],
            ConstraintParts::problems( [ $part[0] + [ 'value' => '/a' ] ], 'dimension', true ) );
        $this->assertSame( [ 'The filter on pagePath has no value.' ],
            ConstraintParts::problems( [ [ 'dimension' => 'pagePath', 'fromParam' => '' ] ], 'dimension', true ) );
    }

    /** A declaration of a list of filters or names says which kind. */
    public function testAFiltersDeclarationNamesItsKind(): void
    {
        $this->expectException( \LogicException::class );

        Params::problems( [ 'f' => [ 'type' => 'filters' ] ], [ 'f' => [] ] );
    }
}
