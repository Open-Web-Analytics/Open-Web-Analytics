<?php

/**
 * Runs a shipped report's own widget queries, read from
 * modules/Base/reports/<id>.json, against the using test's fixture cube: a
 * hand-copied query could pass while the report itself asked for something
 * else.
 *
 * The using class declares `const SITE`, the site whose Property's cube the
 * queries read, and extends TestCase.
 */
trait ReportWidgetRunner
{

    /** @return array the report definition, as shipped */
    private function report( string $id ): array
    {

        $definition = json_decode( (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/reports/' . $id . '.json' ), true );

        $this->assertIsArray( $definition, "reports/$id.json did not parse" );

        return $definition;
    }

    /** The named widget's query, run with the report's own constraints, over today. */
    private function runWidget( string $reportId, string $widgetId ): array
    {

        $report = $this->report( $reportId );
        $query  = null;

        foreach ( $report['widgets'] as $widget ) {
            if ( $widget['id'] === $widgetId ) {
                $query = $widget['query'];
            }
        }

        $this->assertNotNull( $query, "the $reportId report has no widget '$widgetId'" );

        $constraints = [];

        foreach ( (array) ( $report['settings']['constraints'] ?? [] ) as $c ) {
            if ( isset( $c['value'] ) ) {
                $constraints[] = $c['dimension'] . '==' . $c['value'];
            }
        }

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->metrics = $rsm->metricsStringToArray( $query['metrics'] ?? $report['metrics'] );
        $rsm->setDimensions( $rsm->dimensionsStringToArray( $query['dimensions'] ) );
        $rsm->setConstraints( $rsm->parseConstraintsString( implode( ',', $constraints ) ) );
        $rsm->setTimePeriod( 'date_range', date( 'Ymd' ), date( 'Ymd' ) );
        $rsm->setSiteId( static::SITE );
        $rsm->setLimit( 100 );

        if ( ! empty( $query['sort'] ) ) {
            $rsm->setSorts( $rsm->sortStringToArray( $query['sort'] ) );
        }

        $rs = $rsm->getResults();

        $this->assertSame( [], (array) $rs->errors, "the $reportId '$widgetId' query did not resolve" );

        return (array) $rs->resultsRows;
    }
}
