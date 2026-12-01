<?php

use OWA\Module\Base\Classes\ResultSetManager;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Every way into a report query runs the one check of its parts
 * (ResultSetManager::QUERY_PARAMS through Core\Params; QueryShapeTest has the
 * cases): REST and Ajax declare those parameters, and each PHP setter refuses
 * what they refuse, in the same words.
 */
final class QueryShapeDelegationTest extends TestCase
{
    /** REST and Ajax take the query's parts as QUERY_PARAMS declares them; REST requires metrics. */
    public function testTheReportQueryDeclaresTheQueryParams(): void
    {
        foreach ( [ \OWA\Module\Base\Controller\ReportQueryAjax::class, \OWA\Module\Base\Controller\ReportQueryRestV2::class ] as $class ) {

            $params = $class::params();

            foreach ( ResultSetManager::QUERY_PARAMS as $name => $declaration ) {

                $expected = $name === 'metrics' ? $declaration + [ 'required' => true ] : $declaration;

                $this->assertSame( $expected, $params[ $name ] ?? null, "$class $name" );
            }
        }
    }

    /**
     * @return array<string, array{0: callable(ResultSetManager): void, 1: string}>
     */
    public static function setters(): array
    {
        return [
            'setMetrics'    => [ fn ( $rsm ) => $rsm->setMetrics( 'sessions,pageViews' ), 'metrics=sessions,pageViews: Not a list of metric names.' ],
            'setDimensions' => [ fn ( $rsm ) => $rsm->setDimensions( [ '' ] ), 'dimensions: Item 1 is not a dimension name.' ],
            'setSort'       => [ fn ( $rsm ) => $rsm->setSort( [ [ 'name' => 'sessions', 'descending' => 'yes' ] ] ), 'sort: Sort 1: descending is true or false.' ],
            'setSegment'    => [ fn ( $rsm ) => $rsm->setSegment( [ [ 'value' => 'mobile' ] ] ), 'segment: Filter 1 names no dimension.' ],
            'setFilters'    => [ fn ( $rsm ) => $rsm->setFilters( [ [ 'dimension' => 'pagePath' ] ] ), 'dimensionFilters: The filter on pagePath has no value.' ],
            'metric filters' => [ fn ( $rsm ) => $rsm->setFilters( [], [ [ 'metric' => 'pageViews', 'operator' => 'empty' ] ] ),
                'metricFilters: empty is not an operator a metric filter takes.' ],
            // Text, as a link carries it, is read into parts and checked as they are.
            'setConstraints' => [ fn ( $rsm ) => $rsm->setConstraints( $rsm->constraintsStringToArray( 'pagePath==' ) ),
                'dimensionFilters: The filter on pagePath has no value.' ],
        ];
    }

    /**
     * @dataProvider setters
     * @param callable(ResultSetManager): void $set
     */
    public function testEachSetterRefusesWithTheOneChecksWords( callable $set, string $message ): void
    {
        $rsm = new ResultSetManager;

        $set( $rsm );

        $this->assertSame( [ $message ], $rsm->request_errors );
    }

    /** What a setter takes, it keeps. */
    public function testWhatASetterTakesItKeeps(): void
    {
        $rsm = new ResultSetManager;

        $rsm->setMetrics( [ 'sessions', 'pageViews' ] );
        $rsm->setDimensions( [ 'pagePath' ] );
        $rsm->setSort( [ [ 'name' => 'sessions', 'descending' => true ], [ 'name' => 'pagePath' ] ] );
        $rsm->setFilters( [ [ 'dimension' => 'pagePath', 'operator' => 'notEmpty' ] ],
            [ [ 'metric' => 'pageViews', 'operator' => '>', 'value' => 2 ] ] );

        $this->assertSame( [], $rsm->request_errors );
        $this->assertSame( [ 'sessions', 'pageViews' ], $rsm->metrics );
        $this->assertSame( [ 'pagePath' ], $rsm->dimensions );
        $this->assertSame( [ [ 'sessions', 'DESC' ], [ 'pagePath', 'ASC' ] ], $rsm->params['orderby'] );
        $this->assertSame( [ 'operator' => '!=', 'value' => '(not set)', 'name' => 'pagePath' ], $rsm->getConstraint( 'pagePath' ) );
        $this->assertSame( [ 'operator' => '>', 'value' => '2', 'name' => 'pageViews' ], $rsm->getConstraint( 'pageViews' ) );
    }
}
