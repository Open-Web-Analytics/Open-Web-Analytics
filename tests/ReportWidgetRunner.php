<?php

use OWA\Core\ConfiguredReport;
use OWA\Core\MetricSets;

/**
 * Runs a shipped report's OWN widget queries, read from
 * modules/Base/reports/<id>.json, against a fixture cube. A hand-copied query
 * could pass while the report itself asked for something else.
 *
 * The query is assembled as report_widgets.php assembles it: the widget's own
 * metrics, else the report's, else the metric set being viewed (Site Usage by
 * default); the report's constraint, with the widget's own added to it.
 *
 * Every query names the Profile (site id) it reads, which is how a test with
 * one Profile per report keeps them apart. The metric sets are its
 * Property's (Core\MetricSets::forProperty()).
 */
trait ReportWidgetRunner
{

    /** @return array the report definition, as shipped */
    private function report( string $reportId ): array
    {

        $definition = json_decode( (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/reports/' . $reportId . '.json' ), true );

        $this->assertIsArray( $definition, "reports/$reportId.json did not parse" );

        return $definition;
    }

    /**
     * The named widget's query, as the report page asks it.
     *
     * @param string $metricSet the tab being viewed; used only by a report that declares no metrics
     * @return array{metrics: string, dimensions: string, sort: string, constraints: string, resultsPerPage: int}
     */
    private function widgetQuery( string $reportId, string $widgetId, string $siteId,
            string $metricSet = MetricSets::DEFAULT_KEY ): array
    {

        $report = $this->report( $reportId );
        $widget = null;

        foreach ( $report['widgets'] as $w ) {
            if ( $w['id'] === $widgetId ) {
                $widget = $w;
            }
        }

        $this->assertNotNull( $widget, "reports/$reportId.json has no widget '$widgetId'" );

        $query = (array) ( $widget['query'] ?? [] );

        if ( empty( $query['metrics'] ) ) {

            if ( isset( $report['metrics'] ) ) {

                $query['metrics'] = $report['metrics'];

            } else {

                $sets = MetricSets::forProperty( $this->propertyOf( $siteId ) );

                $this->assertArrayHasKey( $metricSet, $sets,
                    "the Property does not offer the '$metricSet' metric set" );

                $query['metrics'] = $sets[ $metricSet ]['metrics'];
            }
        }

        $query['constraints'] = implode( ',', array_filter( [
            $this->constraintString( $report['settings']['constraints'] ?? '' ),
            $this->constraintString( $widget['constraints'] ?? '' ),
        ], static fn ( $part ) => $part !== '' ) );

        return $query + [ 'sort' => '', 'resultsPerPage' => 100 ];
    }

    /** A definition's constraint, string or array form, as the string the API takes. */
    private function constraintString( $constraints ): string
    {

        if ( ! is_array( $constraints ) ) {

            return (string) $constraints;
        }

        $out = [];

        foreach ( $constraints as $part ) {

            $this->assertArrayNotHasKey( 'fromParam', $part,
                'a constraint read from a request parameter needs a value this runner does not supply' );

            $operator = $part['operator'] ?? '==';

            $out[] = isset( ConfiguredReport::EMPTY_TESTS[ $operator ] )
                ? $part['dimension'] . ConfiguredReport::EMPTY_TESTS[ $operator ]
                : $part['dimension'] . $operator . ( $part['value'] ?? '' );
        }

        return implode( ',', $out );
    }

    /** The named widget's query, run with the report's own constraints, for today on one Profile. */
    private function runWidget( string $reportId, string $widgetId, string $siteId, string $metricSet = MetricSets::DEFAULT_KEY ): array
    {

        return $this->runQuery( $this->widgetQuery( $reportId, $widgetId, $siteId, $metricSet ), $siteId, "$reportId/$widgetId" );
    }

    /** The Property a Profile belongs to, by its site id. */
    private function propertyOf( string $siteId ): string
    {

        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' );
        $site->load( $siteId, 'site_id' );

        $propertyId = (string) $site->get( 'property_id' );

        $this->assertNotSame( '', $propertyId, "no Property for the Profile '$siteId'" );

        return $propertyId;
    }

    /**
     * A query as widgetQuery() returns it, run for today on one Profile.
     *
     * @param array<string, list<string>> $rowValues dimension => the values to keep, as a trend asks for a grid's top rows
     */
    private function runQuery( array $query, string $siteId, string $what, array $rowValues = [] ): array
    {

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->metrics = $rsm->metricsStringToArray( $query['metrics'] );
        $rsm->setDimensions( $rsm->dimensionsStringToArray( $query['dimensions'] ) );
        $rsm->setConstraints( $rsm->parseConstraintsString( $query['constraints'] ?? '' ) );
        $rsm->setTimePeriod( 'date_range', date( 'Ymd' ), date( 'Ymd' ) );
        $rsm->setSiteId( $siteId );
        $rsm->setLimit( (int) ( $query['resultsPerPage'] ?? 100 ) );

        foreach ( $rowValues as $dimension => $values ) {
            $rsm->setConstraint( $dimension, $values, 'in' );
        }

        if ( ! empty( $query['sort'] ) ) {
            $rsm->setSorts( $rsm->sortStringToArray( $query['sort'] ) );
        }

        $rs = $rsm->getResults();

        $this->assertSame( [], (array) $rs->errors, "the '$what' query did not resolve" );

        return (array) $rs->resultsRows;
    }

    /**
     * One metric of each row, keyed by the row's dimension values joined with
     * ' | ', in the order the query returned them. assertSame() on the result
     * checks that order too.
     *
     * @param string $dimensions comma separated, as a query names them
     * @return array<string, int>
     */
    private function metricByRow( array $rows, string $dimensions, string $metric ): array
    {

        $out = [];

        foreach ( $rows as $row ) {

            $key = [];

            foreach ( explode( ',', $dimensions ) as $dimension ) {
                $key[] = (string) $row[ trim( $dimension ) ]['value'];
            }

            $out[ implode( ' | ', $key ) ] = (int) $row[ $metric ]['value'];
        }

        return $out;
    }

    /** The sum of one metric over the rows, as a trend's total reads. */
    private function metricTotal( array $rows, string $metric ): int
    {

        $total = 0;

        foreach ( $rows as $row ) {
            $total += (int) $row[ $metric ]['value'];
        }

        return $total;
    }
}
