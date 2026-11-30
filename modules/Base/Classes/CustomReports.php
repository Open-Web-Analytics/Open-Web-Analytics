<?php
namespace OWA\Module\Base\Classes;

/**
 * Custom reports: storing them, listing them, and deciding what may be stored.
 *
 * WHY THIS CAN ACCEPT USER INPUT AT ALL
 *
 * A custom report is a report DEFINITION -- the same JSON a shipped report in
 * modules/Base/reports/ holds -- and it renders through the same
 * Core\ConfiguredReport. The format was narrowed over the conversion so that it
 * could one day come from a user, and each narrowing is load-bearing here:
 *
 *   - The renderer is FIXED (ConfiguredReport::SUBVIEW), not named by the
 *     definition. A definition that named its own view could point at any view
 *     in the tree.
 *   - Formatters are selected by NAME from a known list, never carried as code.
 *   - excludeColumns is a list of names, not a fragment of script.
 *
 * None of those may be relaxed while definitions are user-authored.
 *
 * WHAT THIS ADDS ON TOP
 *
 * getDefinitionError() already refuses an unknown top-level key and a missing
 * title. That is necessary and not sufficient for user input, because it says
 * nothing about whether the NAMES inside resolve. So validate() below also
 * requires that:
 *
 *   - there is at least one widget, and at most MAX_WIDGETS of them;
 *   - every widget names one of the types a person can actually build;
 *   - every widget names at least one metric, unless the report carries a
 *     metric set for it to inherit -- see validateQuery();
 *   - every metric, dimension and sort name resolves through the registry.
 *
 * That last one is the REST-to-SQL invariant: a name that reaches the query
 * builder without resolving through the registry is a name the reader chose
 * appearing in SQL. Refusing at SAVE time is the belt to the query layer's
 * braces -- ResultSetManager refuses an unknown constraint at query time too --
 * and it means the author is told at the moment they can still fix it, rather
 * than being handed a report that is broken every time it is opened.
 *
 *
 * A definition, and each widget in it, is decoded JSON: key => value of any
 * type, checked where it is read. A Report is a stored row with its
 * definition decoded (hydrate()); the roster adds is_favorite.
 *
 * @phpstan-type Definition array<string, mixed>
 * @phpstan-type Report array<string, mixed>
 * @phpstan-type SaveResult array{ok: bool, id: string, error: string}
 */
class CustomReports {

    /**
     * How many widgets one custom report may carry.
     *
     * A limit rather than an opinion about layout: every widget is at least one
     * query, so a report is a multiplier on database work and this bounds it.
     */
    const MAX_WIDGETS = 10;

    /**
     * How many metrics one query may ask for.
     *
     * A limit on READABILITY as much as on cost. A metric-boxes widget draws a
     * box per metric and a trend draws a box per metric with its chart; a row
     * of boxes wider than the screen scrolls sideways (owa.kpibox.js), so the
     * limit is where a row stops being one glance -- six, the most a shipped
     * report's trend draws -- not where it stops fitting. Every metric is also
     * another aggregate in the query.
     */
    const MAX_METRICS = 6;

    /**
     * How many dimensions one query may group by.
     *
     * Same number, different reason. Each dimension is another GROUP BY column
     * and another join, so rows multiply with every one added -- and a grid
     * grouped six ways is a list of near-unique rows, which answers nothing a
     * reader came for.
     */
    const MAX_DIMENSIONS = 4;

    /**
     * How many dimensions a full-width table may group by (FULL_WIDTH_TYPES).
     *
     * More than MAX_DIMENSIONS because a list is the one widget for which
     * near-unique rows are the point: Latest Visits groups by seven -- when,
     * from where, by what route -- to list visits one per row. A card or a
     * chart grouped that way answers nothing; a table of rows reads as rows.
     */
    const FULL_WIDTH_MAX_DIMENSIONS = 8;

    /**
     * The visualizations, and the controller each resolves to.
     *
     * A map rather than a switch so a second one needs no dispatcher change.
     * Only the funnel exists today, which is why the type is asked for at all
     * -- a single hardcoded kind would not need naming.
     */
    const VISUALIZATION_TYPES = [
        'funnel' => 'Funnel',
    ];

    /**
     * One line about each visualization, shown where the kind is chosen.
     *
     * The kind is picked before anything else, and it decides what the builder
     * asks for -- a funnel asks for a path, and the next one will ask for
     * something else entirely. So this sentence is not decoration: with one
     * choice it says what the choice IS, and with two it will be what separates
     * them. Kept beside VISUALIZATION_TYPES so the two cannot drift.
     */
    const VISUALIZATION_TYPE_HINTS = [
        'funnel' => 'How many people reached each step of a path, in order, and where they left.',
    ];

    /** A picture of each kind, in the Font Awesome 5 set the chrome loads. */
    const VISUALIZATION_TYPE_ICONS = [
        'funnel' => 'fas fa-filter',
    ];

    /**
     * The widget types the builder offers.
     *
     * A SUBSET of what the renderer can draw, and deliberately so. The others
     * exist to serve one shipped report each -- report-links needs a list of
     * report ids, heatmap-link needs a document, the badge widgets need a
     * particular dimension in a particular column -- so offering them would be
     * offering configurations that mostly cannot be made to work.
     *
     * Keys are what a definition says; values are what a person is shown.
     *
     * `pie` draws ranked share bars now (OWA.shareChart). The key stays, since
     * saved reports and shipped definitions name it.
     */
    const WIDGET_TYPES = [
        'grid'          => 'Table',
        'grid-card'     => 'Table card',
        'pie'           => 'Share chart',
        'trend'         => 'Trend chart',
        'trend-card'    => 'Trend card',
        'metric-boxes'  => 'Info boxes',
    ];

    /**
     * The keys a saved report's widget may use: what the builder writes and
     * report_widgets.php reads. A save with any other is refused
     * (widgetError()); a stored report is drawn without it (drawable()).
     */
    const WIDGET_KEYS = [
        'type', 'id', 'container', 'title', 'showTitle', 'query', 'colspan', 'rowspan',
        'chartMetric', 'metricSets', 'more', 'link', 'links', 'constraints', 'ownConstraints',
        'compare', 'valueLabels', 'formatters', 'rowActions', 'excludeColumns', 'boxWidth',
        'showMetricBoxes', 'showBreakdownGrid', 'breakdownRows', 'plotGridRows', 'pagePath',
    ];

    /**
     * A box width (boxWidth) as a CSS length: a positive number in one of
     * these units, at most the bound beside it.
     */
    const BOX_WIDTH_UNITS = [ 'px' => 2000, '%' => 100, 'em' => 100, 'rem' => 100, 'vw' => 100, 'vh' => 100 ];

    /**
     * One line about each type, shown where the type is chosen.
     *
     * The type is picked before anything else about a widget is, so this is
     * where an author decides what they are building -- and "Table" beside
     * "Table card" says nothing about which to reach for. Kept beside
     * WIDGET_TYPES rather than in the template so the two cannot drift.
     */
    const WIDGET_TYPE_HINTS = [
        'grid'          => 'A full-width table. Several metrics and dimensions, and the reader can regroup and filter it.',
        'grid-card'     => 'A narrow table of one metric by one dimension. No controls; its rows can link to the report that details them.',
        'pie'           => 'Each value of one dimension as its share of one metric, ranked, with the rest as Other.',
        'trend'         => 'One metric over time as a chart, with a box per metric under it. Always by date; a dimension added to it draws a line per value.',
        'trend-card'    => 'A half-width trend chart: its totals sit above the chart, it cannot be broken out by a dimension, and it names its own metrics.',
        'metric-boxes'  => 'Totals for the period, one box per metric.',
    ];

    /**
     * A picture of each type, for the screen where one is chosen.
     *
     * Font Awesome 5 names -- the icon set the reporting chrome already loads
     * (see Base\View\Report). A drawing of the thing says which is which
     * faster than either the name or the sentence does, which matters most on
     * the two that are nearly the same word: a full table and a card.
     */
    const WIDGET_TYPE_ICONS = [
        'grid'          => 'fas fa-table',
        'grid-card'     => 'fas fa-list-alt',
        'pie'           => 'fas fa-chart-bar',
        'trend'         => 'fas fa-chart-area',
        'trend-card'    => 'fas fa-chart-line',
        'metric-boxes'  => 'fas fa-th-large',
    ];

    /**
     * Types whose first dimension is not the author's to choose, and what it is.
     *
     * A trend is a metric OVER TIME -- that is what makes it a trend rather
     * than a chart of something else -- so it is always grouped by a date to
     * begin with. What a reader sees is day or month, chosen at the chart; the
     * definition stores the default.
     *
     * It may carry ONE more dimension, and that one IS the author's: its values
     * become the lines, so `visits` by `medium` is a line per medium over the
     * filled total. See timeDimensions() for what may not be that second one.
     *
     * metric-boxes is deliberately NOT here: its boxes are totals, so it needs
     * no grouping, but a hand-written one that has some is not wrong and is not
     * refused.
     */
    const FIXED_DIMENSIONS = [
        'trend'      => 'date',
        'trend-card' => 'date',
    ];

    /** How many dimensions a widget of this type may group by, in total. */
    const FIXED_DIMENSION_EXTRA = [
        // One breakdown beyond the date: its values are the lines.
        'trend' => 1,

        /*
         * NONE. A trend card is a headline figure with the shape behind it, at
         * half a row -- there is no room for a legend of six lines and no grid
         * under it to say what they are. A card that could be broken out would
         * be a trend that had been made too small to read.
         */
        'trend-card' => 0,
    ];

    /**
     * The two table widgets, and why there are two of them.
     *
     * A table and its controls are one decision, not two. A full-width `grid`
     * is an EXPLORER: it can carry several metrics and dimensions, and it draws
     * the bar that lets a reader regroup and filter it -- which needs room,
     * because every control adds a column. A `grid-card` is a READING: one
     * metric against one dimension, a quarter of the row wide, no controls.
     *
     * They were one type with a colspan, and that is what went wrong. An
     * explorer narrowed to a quarter of the page still drew its full bar, so
     * the controls overflowed the widget and it grew a horizontal scrollbar.
     * The size and the controls have to be decided together, so the type
     * decides both: a grid cannot be narrowed and a card cannot be widened.
     */
    const FULL_WIDTH_TYPES = [ 'grid' ];

    /**
     * The width the editor adds a new widget of each type at, out of
     * ReportGrid::COLUMNS. Half a row for the narrow kinds, so two sit side
     * by side; the rest are full width.
     *
     * Only for a NEW widget. A widget with no colspan stored renders at
     * ReportGrid::defaultColspan(), which shipped definitions rely on.
     */
    const NEW_WIDGET_COLSPANS = [
        'grid-card'  => 6,
        'pie'        => 6,
        'trend-card' => 6,
    ];

    /** The widths the editor offers, out of ReportGrid::COLUMNS, and their names. */
    const WIDTHS = [ 4 => 'Third', 6 => 'Half', 8 => 'Two thirds', 12 => 'Full' ];

    /** The heights the editor offers, in rows, and their names. */
    const HEIGHTS = [ 1 => 'Short', 2 => 'Tall' ];

    /**
     * Types that show totals rather than a breakdown, so the editor asks for no
     * dimensions. Unlike FIXED_DIMENSIONS this is only about the form: a
     * hand-written metric-boxes widget with dimensions is not refused.
     */
    const UNGROUPED_TYPES = [ 'metric-boxes' ];

    /**
     * Widget types that take exactly one metric and exactly one dimension.
     *
     * EXACTLY, not at most, and the "at least" half is the part that matters.
     * A report METRIC SET is several metrics, and a widget that draws one of
     * them has no way to pick which -- a card ranks its rows by one metric, a
     * pie is a share of one metric. Left to inherit the set, a pie got an empty
     * chartMetric and drew nothing at all. So these have to say which one
     * themselves, and the report metric set is not an answer for them.
     *
     * The "at most" half is the same sentence read the other way: a second
     * metric on a pie is drawn by nothing, and a second dimension makes its
     * slices a pair of values.
     *
     * Every other type either draws all the metrics it is given (info boxes, a
     * trend's boxes) or ranks by whatever it has, so a set works for them.
     */
    const SINGLE_FIELD_TYPES = [ 'grid-card', 'pie' ];

    /**
     * Widget types that draw exactly one metric AND may not inherit a set.
     *
     * A trend is deliberately NOT here, and the distinction is the point: its
     * CHART draws one metric, but the widget also draws a box per metric under
     * that chart, and those boxes are exactly what a report metric set is for.
     * So a trend carries the set and names which one of it to plot --
     * chartMetric -- while a card or a pie has nowhere to put a second metric
     * and no way to choose between them.
     */
    const SINGLE_METRIC_TYPES = [ 'grid-card', 'pie' ];

    /**
     * Types that must name their own metrics, because a set is not an answer.
     *
     * A report METRIC SET is a property of the SITE -- site usage, e-commerce
     * -- and a widget that inherits one is saying "however
     * this report is being measured". That is right for a trend, whose boxes
     * are the set made visible.
     *
     * It is wrong for a trend CARD. A card is a chosen figure at half a row:
     * its author picked what it shows, and a set would silently replace that
     * with three to six metrics whose boxes do not fit the width the type
     * exists to be. So it declares, and a card with nothing declared is
     * refused rather than quietly filled in.
     *
     * The other two are here because they already say the same thing a
     * stronger way: a card and a pie draw EXACTLY one metric, which no set can
     * supply. Named together so the reason is in one place.
     */
    const OWN_METRIC_TYPES = [ 'grid-card', 'pie', 'trend-card' ];

    /**
     * Types that draw one metric as a chart and must be told which.
     *
     * Read by the builder, so the form asks for a chart metric on exactly the
     * types that plot one. It was a list written into the builder's own
     * JavaScript, which is the copy that does not get updated when a type is
     * added -- and the symptom is a chart with no line rather than an error.
     */
    const CHART_TYPES = [ 'trend', 'trend-card', 'pie' ];

    /**
     * The link template a widget's rows may carry, in full.
     *
     * A `link` becomes makeLink() output in the rendered page, so an author who
     * could write arbitrary parameters into it would be choosing URLs the
     * report shows. The builder only ever produces this shape -- another
     * report, addressed the way every report is addressed -- so this is what a
     * stored definition may say.
     */
    const LINK_ACTION = 'base.report';

    /**
     * What a "View Full Report" link says when nobody names it.
     *
     * The words the shipped summary widgets use, so a report built here reads
     * like the ones that came with the install.
     */
    const MORE_LABEL = 'View Full Report »';

    /**
     * A widget's "more" link label as shown: MORE_LABEL, which a saved widget
     * holds when its author kept the default, in the locale in use; any
     * other label as its author wrote it.
     *
     * @param  string $label
     * @return string
     */
    public static function shownMoreLabel( $label ) {

        return (string) $label === self::MORE_LABEL ? \OWA\Core\Strings::translate( self::MORE_LABEL ) : (string) $label;
    }

    /**
     * A VALUE_TABLES constant's values in the locale in use (Strings::VALUE_TABLES).
     *
     * @param  array<int|string, string> $table  e.g. self::WIDGET_TYPES
     * @return array<int|string, string>
     */
    public static function translatedTable( array $table ) {

        return array_map( static function ( $value ) { return \OWA\Core\Strings::translate( $value ); }, $table );
    }

    /**
     * The dimensions that measure TIME: every registered dimension in the
     * `time` family.
     *
     * A trend's x axis is one of these, so none of them can also be the thing
     * it is broken down by -- a trend of visits by month, over months, is not a
     * chart anybody meant to ask for.
     *
     * Read from the registry rather than kept as a list here, so a time
     * dimension added there is refused here too.
     *
     * The modules' dimensions alone (no Property): a custom dimension is in
     * the `custom` family, never `time`.
     *
     * @return string[]
     */
    public static function timeDimensions() {

        $names = [];

        foreach ( DimensionRegistry::forProperty( null )->all() as $name => $dimension ) {

            if ( isset( $dimension['family'] ) && $dimension['family'] === 'time' ) {

                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * How many metrics a widget of this type may ask for.
     *
     * @param  string $type
     * @return int
     */
    public static function maxMetricsFor( $type ) {

        return in_array( (string) $type, self::SINGLE_METRIC_TYPES, true )
            ? 1
            : self::MAX_METRICS;
    }

    /**
     * How many dimensions of its OWN a widget of this type may choose.
     *
     * A fixed-dimension type does not choose its first one, so this answers
     * what it may add beyond it -- a trend chooses the one whose values become
     * its lines, and nothing else.
     *
     * @param  string $type
     * @return int
     */
    public static function maxDimensionsFor( $type ) {

        $type = (string) $type;

        if ( array_key_exists( $type, self::FIXED_DIMENSIONS ) ) {

            return self::FIXED_DIMENSION_EXTRA[ $type ];
        }

        if ( in_array( $type, self::FULL_WIDTH_TYPES, true ) ) {

            return self::FULL_WIDTH_MAX_DIMENSIONS;
        }

        return in_array( $type, self::SINGLE_FIELD_TYPES, true )
            ? 1
            : self::MAX_DIMENSIONS;
    }

    /** Roster ordering: most recently changed first. */
    const ROSTER_LIMIT = 500;

    /**
     * What the roster may be ordered by, and the column each one means.
     *
     * An ALLOWLIST, because the sort arrives from a URL and reaches an ORDER BY
     * -- which cannot be a bound parameter. Mapping a known key to a known
     * column is what keeps a reader's choice from being SQL, the same rule the
     * reporting stack applies to every dimension and metric name.
     */
    const ROSTER_SORTS = [
        'name'    => 'name',
        'type'    => 'report_type',
        'author'  => 'user_id',
        'updated' => 'last_updated_timestamp',
    ];

    /** Ordered by when it changed, newest first: the useful default for a list. */
    const ROSTER_DEFAULT_SORT = 'updated';

    /**
     * Why this definition may not be stored, or '' if it may.
     *
     * Static, and returning a string rather than throwing, so the builder can
     * put the reason next to the field that caused it and a test can ask the
     * same question without a request.
     *
     * Against one Property's dimensions (Classes\DimensionRegistry): a report
     * grouped by a custom dimension can be drawn only for a Property that has
     * it applied. Without a Property, the modules' dimensions alone.
     *
     * @param mixed           $definition  a decoded definition
     * @param string|null     $property_id the Property it is saved or drawn for
     * @return string
     */
    public static function validate( $definition, $property_id = null ) {

        // Everything the renderer already refuses: a missing title, an unknown
        // top-level key, a malformed widget list, an unknown formatter.
        $error = \OWA\Core\ConfiguredReport::getDefinitionError( $definition );

        if ( $error !== '' ) {

            return $error;
        }

        // Who may open a saved report is decided by mayView(), not by its definition.
        if ( isset( $definition['capability'] ) ) {

            return \OWA\Core\CoreAPI::t( 'A saved report cannot declare a capability.' );
        }

        $error = self::validateSettings( $definition, $property_id );

        if ( $error !== '' ) {

            return $error;
        }

        $widgets = isset( $definition['widgets'] ) ? (array) $definition['widgets'] : [];

        if ( ! $widgets ) {

            return \OWA\Core\CoreAPI::t( 'A report needs at least one widget.' );
        }

        if ( count( $widgets ) > self::MAX_WIDGETS ) {

            return sprintf( \OWA\Core\CoreAPI::t( 'A report has at most %d widgets; this one has %d.' ),
                self::MAX_WIDGETS, count( $widgets ) );
        }

        /*
         * Whether there is a set for a widget to inherit, read once for the
         * whole loop. Only a report saved before the builder withdrew the
         * control has one -- see validateQuery(), which is the only thing that
         * asks.
         */
        $has_report_metrics = (bool) self::asNames(
            isset( $definition['metrics'] ) ? $definition['metrics'] : '' );

        foreach ( $widgets as $i => $widget ) {

            $where = sprintf( \OWA\Core\CoreAPI::t( 'Widget %d' ), $i + 1 );

            if ( ! is_array( $widget ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s is not an object.' ), $where );
            }

            $type = isset( $widget['type'] ) ? (string) $widget['type'] : '';

            if ( ! isset( self::WIDGET_TYPES[ $type ] ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s has an unknown widget type "%s". Types: %s.' ),
                    $where, $type, implode( ', ', array_keys( self::WIDGET_TYPES ) ) );
            }

            $error = self::validateQuery( $widget, $where, $has_report_metrics, $property_id );

            if ( $error !== '' ) {

                return $error;
            }
        }

        /*
         * The report-level metric set: the metrics the report offers as its own
         * tab group, independent of any one widget. Same registry check -- an
         * unresolvable name here takes down every widget rather than one.
         */
        $error = self::validateNames( $definition, 'metrics', 'metric', \OWA\Core\CoreAPI::t( 'The report metric set' ), $property_id );

        if ( $error !== '' ) {

            return $error;
        }

        $error = self::validateFieldCount(
            isset( $definition['metrics'] ) ? $definition['metrics'] : '',
            self::MAX_METRICS, 'metrics', \OWA\Core\CoreAPI::t( 'The report metric set' ) );

        if ( $error !== '' ) {

            return $error;
        }

        return '';
    }

    /**
     * Why a definition's widgets may not be saved: a key outside WIDGET_KEYS,
     * or a boxWidth that is not a box width (isBoxWidth()); '' when they may.
     * Asked on save only: a stored report is drawn without them (drawable()).
     *
     * @param  mixed $definition a decoded definition
     * @return string
     */
    public static function widgetError( $definition ) {

        foreach ( array_values( (array) ( is_array( $definition ) ? ( $definition['widgets'] ?? [] ) : [] ) ) as $i => $widget ) {

            if ( ! is_array( $widget ) ) {

                continue;
            }

            $where   = sprintf( \OWA\Core\CoreAPI::t( 'Widget %d' ), $i + 1 );
            $unknown = array_values( array_diff( array_map( 'strval', array_keys( $widget ) ), self::WIDGET_KEYS ) );

            if ( $unknown ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%1$s has unknown keys: %2$s. A widget may use %3$s.' ),
                    $where, implode( ', ', $unknown ), implode( ', ', self::WIDGET_KEYS ) );
            }

            if ( isset( $widget['boxWidth'] ) && ! self::isBoxWidth( $widget['boxWidth'] ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s has a box width that is not a CSS length such as 150px or 20%%.' ), $where );
            }
        }

        return '';
    }

    /**
     * A stored definition as it is drawn: each widget without a key outside
     * WIDGET_KEYS or a boxWidth that is not a box width, so the default
     * applies. A report saved before these were refused still draws; one
     * debug line says what was dropped.
     *
     * A widget's constraints are given as a string. A shipped definition may
     * give them in the array form, which the report editor cannot read.
     *
     * @param  array<mixed> $definition
     * @return array<mixed>
     */
    public static function drawable( array $definition ) {

        if ( ! isset( $definition['widgets'] ) || ! is_array( $definition['widgets'] ) ) {

            return $definition;
        }

        $dropped = [];

        foreach ( $definition['widgets'] as $i => $widget ) {

            if ( ! is_array( $widget ) ) {

                continue;
            }

            if ( isset( $widget['constraints'] ) && is_array( $widget['constraints'] ) ) {

                $definition['widgets'][ $i ]['constraints'] = \OWA\Core\ConfiguredReport::constraintsString( $widget['constraints'] );
            }

            foreach ( array_keys( $widget ) as $key ) {

                $bad = ! in_array( (string) $key, self::WIDGET_KEYS, true )
                    || ( $key === 'boxWidth' && ! self::isBoxWidth( $widget[ $key ] ) );

                if ( $bad ) {

                    $dropped[] = sprintf( '%s.%s', is_int( $i ) ? $i + 1 : $i, $key );
                    unset( $definition['widgets'][ $i ][ $key ] );
                }
            }
        }

        if ( $dropped ) {

            \OWA\Core\CoreAPI::debug( sprintf( 'Custom report "%s": drawn without widget values it may not carry: %s',
                (string) ( $definition['title'] ?? '' ), implode( ', ', $dropped ) ) );
        }

        return $definition;
    }

    /**
     * Whether a value is a box width: a number and a unit of BOX_WIDTH_UNITS,
     * above zero and at most the unit's bound. It is written into a style
     * attribute, so nothing else is.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isBoxWidth( $value ) {

        if ( ! is_string( $value ) || ! preg_match( '/^(\d{1,4}(?:\.\d{1,2})?)(px|%|em|rem|vw|vh)$/D', $value, $m ) ) {

            return false;
        }

        return (float) $m[1] > 0 && (float) $m[1] <= self::BOX_WIDTH_UNITS[ $m[2] ];
    }

    /** The settings a saved report may carry: the filter its every widget applies, as a shipped report's. */
    const SETTINGS_KEYS = [ 'constraints' ];

    /**
     * A saved report's settings: only SETTINGS_KEYS, and its constraints by
     * names that resolve.
     *
     * The renderer copies every settings key onto the report's view
     * (ConfiguredReport::action()), which is right for a shipped definition
     * and not for one a person posted: a key the view reads for something
     * else -- its title actions, its header -- would be theirs to set, on a
     * report others open.
     *
     * A constraint reads no parameter: a saved report declares none.
     *
     * @param Definition  $definition
     * @param string|null $property_id whose dimensions; see validate()
     * @return string
     */
    private static function validateSettings( array $definition, $property_id ) {

        if ( ! isset( $definition['settings'] ) ) {

            return '';
        }

        $unknown = array_diff( array_map( 'strval', array_keys( (array) $definition['settings'] ) ), self::SETTINGS_KEYS );

        if ( $unknown ) {

            return sprintf( \OWA\Core\CoreAPI::t( 'A saved report\'s settings take only %s; this one has %s.' ),
                implode( ', ', self::SETTINGS_KEYS ), implode( ', ', $unknown ) );
        }

        $constraints = $definition['settings']['constraints'] ?? '';
        $where       = \OWA\Core\CoreAPI::t( 'The report filter' );

        if ( is_string( $constraints ) ) {

            return self::constraintsProblem( $constraints, $where, $property_id );
        }

        foreach ( (array) $constraints as $part ) {

            $name = is_array( $part ) ? (string) ( $part['dimension'] ?? '' ) : '';

            if ( $name === '' || ! self::isDimension( $name, $property_id ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s names "%s", which is not a dimension.' ), $where, $name );
            }

            if ( array_key_exists( 'fromParam', $part ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s reads a parameter, which a saved report does not take.' ), $where );
            }
        }

        return '';
    }

    /**
     * The names inside one widget's query.
     *
     * @param Definition $widget
     * @param string $where human-readable position, for the message
     * @param bool   $has_report_metrics whether the REPORT declares a metric
     *               set. Only a report that has one may carry a widget naming
     *               no metrics of its own; see the rule below.
     * @param string|null $property_id whose dimensions; see validate()
     * @return string
     */
    private static function validateQuery( array $widget, $where, $has_report_metrics, $property_id ) {

        $query = isset( $widget['query'] ) ? (array) $widget['query'] : [];

        $type = isset( $widget['type'] ) ? (string) $widget['type'] : '';

        foreach ( [
            [ 'metrics',    'metric' ],
            [ 'dimensions', 'dimension' ],
        ] as $pair ) {

            list( $key, $kind ) = $pair;

            $error = self::validateNames( $query, $key, $kind, $where, $property_id );

            if ( $error !== '' ) {

                return $error;
            }
        }

        /*
         * A type whose dimension is fixed has to be grouped by it. Checked
         * first, because every other message about dimensions would be
         * describing a choice this type does not have.
         */
        if ( array_key_exists( $type, self::FIXED_DIMENSIONS ) ) {

            $fixed  = self::FIXED_DIMENSIONS[ $type ];
            $listed = self::asNames( $query['dimensions'] ?? '' );
            $label  = \OWA\Core\Strings::translate( self::WIDGET_TYPES[ $type ] );

            /*
             * The FIRST one, because it is the x axis. Order is not
             * decoration here: the chart reads the first as what it plots
             * against and the second as what it breaks out into lines.
             */
            if ( ( $listed[0] ?? '' ) !== $fixed ) {

                return $listed
                    ? sprintf( \OWA\Core\CoreAPI::t( '%s is a %s, which is always over %s; this one starts with "%s".' ),
                        $where, $label, $fixed, $listed[0] )
                    : sprintf( \OWA\Core\CoreAPI::t( '%s is a %s, which is always over %s; this one names no dimension.' ),
                        $where, $label, $fixed );
            }

            $extra = array_slice( $listed, 1 );

            if ( count( $extra ) > self::FIXED_DIMENSION_EXTRA[ $type ] ) {

                return self::FIXED_DIMENSION_EXTRA[ $type ] === 0
                    ? sprintf(
                        \OWA\Core\CoreAPI::t( '%s is a %s: one metric over %s and no other dimension. This one names %d more.' ),
                        $where, $label, $fixed, count( $extra ) )
                    : sprintf(
                        \OWA\Core\CoreAPI::t( '%s is a %s: one metric over %s and at most one more dimension. This one names %d more.' ),
                        $where, $label, $fixed, count( $extra ) );
            }

            /*
             * ...and the breakdown cannot itself be time. A trend of visits by
             * month, over months, is not a chart anybody meant to ask for.
             */
            foreach ( $extra as $name ) {

                if ( in_array( $name, self::timeDimensions(), true ) ) {

                    return sprintf(
                        \OWA\Core\CoreAPI::t( '%s cannot be broken out by "%s": time is already its axis.' ),
                        $where, $name );
                }
            }
        }

        /*
         * A single-field type is checked for EXACTLY one of each before the
         * ordinary caps, so a card with none reports the thing that is actually
         * wrong. The cap message ("asks for 2; 1 is the most") would be right
         * about too many and silent about too few.
         */
        if ( in_array( $type, self::SINGLE_METRIC_TYPES, true ) ) {

            $error = self::validateSingleField( $query, $type, 'metrics', $where );

            if ( $error !== '' ) {

                return $error;
            }
        }

        if ( in_array( $type, self::SINGLE_FIELD_TYPES, true ) ) {

            $error = self::validateSingleField( $query, $type, 'dimensions', $where );

            if ( $error !== '' ) {

                return $error;
            }
        }

        /*
         * EVERY WIDGET NAMES ITS OWN METRICS: the builder asks for no report metric
         * set, so a widget naming none has nothing to inherit and would draw an empty
         * panel.
         *
         * A report that already HAS a set is exempt. validate() runs at render time as
         * well as at save time, so refusing those would break reports that work, and
         * their authors have no field to fix them with.
         *
         * AFTER the single-field check, which says the same thing more precisely for a
         * card or a pie: "draws one metric, this one names 0" names the count as well
         * as the rule.
         */
        if ( ! self::asNames( $query['metrics'] ?? '' ) ) {

            /*
             * The metric-set wording only where there IS a set. The builder no
             * longer offers one, so telling an author of a report that has none
             * that this type "does not take the report metric set" names
             * something they cannot see.
             */
            if ( $has_report_metrics && in_array( $type, self::OWN_METRIC_TYPES, true ) ) {

                return sprintf(
                    \OWA\Core\CoreAPI::t( '%s is a %s, which names its own metrics. This one names none.' ),
                    $where, \OWA\Core\Strings::translate( self::WIDGET_TYPES[ $type ] ) );
            }

            if ( ! $has_report_metrics ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s names no metrics.' ), $where );
            }
        }

        $error = self::validateFieldCount(
            isset( $query['metrics'] ) ? $query['metrics'] : '',
            self::maxMetricsFor( $type ), 'metrics', $where );

        if ( $error !== '' ) {

            return $error;
        }

        /*
         * Counted only where the whole list is the author's. A fixed-dimension
         * type does not choose its first one, and its own rule above has
         * already counted what it added beyond it -- running a cap check over
         * the full list here would refuse a trend for being grouped by the one
         * thing it must be grouped by.
         */
        if ( ! array_key_exists( $type, self::FIXED_DIMENSIONS ) ) {

            $error = self::validateFieldCount(
                isset( $query['dimensions'] ) ? $query['dimensions'] : '',
                self::maxDimensionsFor( $type ), 'dimensions', $where );

            if ( $error !== '' ) {

                return $error;
            }
        }

        // Each constraint, clause by clause.
        $error = self::validateConstraints( $widget, $where, $property_id );

        if ( $error !== '' ) {

            return $error;
        }

        $error = self::validateChartMetrics( $widget, $where );

        if ( $error !== '' ) {

            return $error;
        }

        $error = self::validateLink( $widget, $where );

        if ( $error !== '' ) {

            return $error;
        }

        $error = self::validateMore( $widget, $where );

        if ( $error !== '' ) {

            return $error;
        }

        /*
         * Sorts carry a direction as a trailing '-', which is not part of the
         * name. Stripping it here rather than validating the whole token is
         * what lets `visits-` resolve as `visits`; the direction itself never
         * reaches SQL as text -- sortStringToArray turns it into the literal
         * ASC or DESC.
         */
        if ( ! empty( $query['sort'] ) ) {

            foreach ( explode( ',', (string) $query['sort'] ) as $sort ) {

                $name = rtrim( trim( $sort ), '-' );

                if ( $name === '' ) {

                    continue;
                }

                if ( ! self::isKnownName( $name, $property_id ) ) {

                    return sprintf( \OWA\Core\CoreAPI::t( '%s sorts on "%s", which is not a metric or a dimension.' ), $where, $name );
                }
            }
        }

        return '';
    }

    /**
     * Every comma-separated name under $key must resolve as $kind.
     *
     * @param Definition $bag
     * @param string $key
     * @param string $kind metric|dimension
     * @param string $where
     * @param string|null $property_id whose dimensions; see validate()
     * @return string
     */
    private static function validateNames( array $bag, $key, $kind, $where, $property_id ) {

        if ( empty( $bag[ $key ] ) ) {

            return '';
        }

        $names = is_array( $bag[ $key ] ) ? $bag[ $key ] : explode( ',', (string) $bag[ $key ] );

        foreach ( $names as $name ) {

            $name = trim( (string) $name );

            if ( $name === '' ) {

                continue;
            }

            $known = $kind === 'metric' ? self::isMetric( $name ) : self::isDimension( $name, $property_id );

            if ( ! $known ) {

                return sprintf( $kind === 'metric'
                    ? \OWA\Core\CoreAPI::t( '%s names "%s", which is not a known metric.' )
                    : \OWA\Core\CoreAPI::t( '%s names "%s", which is not a known dimension.' ), $where, $name );
            }
        }

        return '';
    }

    /**
     * At most $max of one kind of field in one query.
     *
     * @param string|string[] $fields a comma string or a list
     * @param int    $max
     * @param string $kind   metrics|dimensions, for the message
     * @param string $where
     * @return string
     */
    private static function validateFieldCount( $fields, $max, $kind, $where ) {

        $names = self::asNames( $fields );

        if ( count( $names ) <= $max ) {

            return '';
        }

        return sprintf( $kind === 'metrics'
            ? \OWA\Core\CoreAPI::t( '%s names %d metrics; the most is %d.' )
            : \OWA\Core\CoreAPI::t( '%s names %d dimensions; the most is %d.' ), $where, count( $names ), $max );
    }

    /**
     * A single-field widget has one metric and one dimension. Both, and one of
     * each.
     *
     * @param Definition $query
     * @param string $type
     * @param string $key    metrics or dimensions
     * @param string $where human-readable position, for the message
     * @return string
     */
    private static function validateSingleField( array $query, $type, $key, $where ) {

        $label = \OWA\Core\Strings::translate( self::WIDGET_TYPES[ $type ] ?? $type );

        $count = count( self::asNames( isset( $query[ $key ] ) ? $query[ $key ] : '' ) );

        if ( $count === 1 ) {

            return '';
        }

        return $key === 'metrics'
            ? sprintf( \OWA\Core\CoreAPI::t( '%s is a %s, which draws one metric. This one names %d metrics.' ), $where, $label, $count )
            : sprintf( \OWA\Core\CoreAPI::t( '%s is a %s, which draws one dimension. This one names %d dimensions. Use a %s for more than one.' ),
                $where, $label, $count, \OWA\Core\Strings::translate( self::WIDGET_TYPES['grid'] ) );
    }

    // ------------------------------------------------------------------
    // Linking a card's rows to the report that details them
    // ------------------------------------------------------------------

    /**
     * The reports a row of this dimension can lead to, keyed by dimension.
     *
     * DERIVED, not listed. A detail report declares the constraint it is read
     * under -- browser-detail says `{dimension: browserType, fromParam:
     * browserType}` -- so the report itself already knows which dimension a
     * link into it has to supply. Reading that means the builder offers a card
     * grouped by browserType exactly one destination, and cannot offer it
     * "Product Detail", which would render a link to a report that refuses the
     * request for a parameter it never gets.
     *
     * ONE parameter, distinct. A report wanting two cannot be reached from a
     * single column, and one wanting none is not a detail of anything.
     * document.json names three constraints and one parameter, which is why
     * the count is of distinct parameters rather than of constraints.
     *
     * @return array<string, list<array{id: string, label: string, param: string}>> dimension => targets
     */
    public static function linkTargetsByDimension() {

        $targets = [];

        foreach ( \OWA\Core\CoreAPI::getReportRegistry() as $id => $registration ) {

            $path = isset( $registration['json'] ) ? (string) $registration['json'] : '';

            /*
             * JSON-defined reports only. A report that resolves to a controller
             * declares its constraints in code, where this cannot read them --
             * so it is not offered rather than offered on a guess.
             */
            if ( $path === '' || ! is_readable( $path ) ) {

                continue;
            }

            $definition = json_decode( (string) file_get_contents( $path ), true );

            if ( ! is_array( $definition ) ) {

                continue;
            }

            $params = array_values( array_unique(
                \OWA\Core\ConfiguredReport::constraintParams( $definition ) ) );

            if ( count( $params ) !== 1 ) {

                continue;
            }

            $dimension = self::constrainedDimension( $definition, $params[0] );

            if ( $dimension === '' ) {

                continue;
            }

            $targets[ $dimension ][] = [
                'id'    => (string) $id,
                'label' => self::reportLabel( $definition, $id ),
                'param' => $params[0],
            ];
        }

        foreach ( $targets as $dimension => $list ) {

            usort( $list, static function ( $a, $b ) {

                return strnatcasecmp( $a['label'], $b['label'] );
            } );

            $targets[ $dimension ] = $list;
        }

        ksort( $targets );

        return $targets;
    }

    /**
     * The reports a widget can offer a "View Full Report" link to, per dimension.
     *
     * SCOPED TO THE DIMENSION, like the row link, and for the same reason: a
     * card of top pages leads to the full Top Pages report, not to a list of
     * every report on the install. What makes a report "the full one" is that
     * it shows the same thing -- so a report qualifies for a dimension when one
     * of its own widgets queries that dimension.
     *
     * Two conditions, and the second is what separates this list from
     * linkTargetsByDimension(): the destination must read NO parameter. This
     * link carries no value from the widget, so a detail report followed from
     * here would answer 400. The row link is the one that can reach those.
     *
     * Derived rather than listed, and it reproduces all twelve of the shipped
     * summary widgets' links exactly -- top products to Products, top page
     * types to Page Types, latest visits to Latest Visits.
     *
     * @return array<string, list<array{id: string, label: string}>> dimension => targets
     */
    public static function moreTargetsByDimension() {

        $targets = [];

        foreach ( \OWA\Core\CoreAPI::getReportRegistry() as $id => $registration ) {

            $path = isset( $registration['json'] ) ? (string) $registration['json'] : '';

            /*
             * JSON-defined reports only. A controller-backed report declares
             * neither its parameters nor its dimensions anywhere this can read,
             * so there is no way to tell what it is the full report OF.
             */
            if ( $path === '' || ! is_readable( $path ) ) {

                continue;
            }

            $definition = json_decode( (string) file_get_contents( $path ), true );

            if ( ! is_array( $definition ) ) {

                continue;
            }

            if ( \OWA\Core\ConfiguredReport::constraintParams( $definition ) ) {

                continue;
            }

            $label = self::reportLabel( $definition, $id );

            foreach ( self::definitionDimensions( $definition ) as $dimension ) {

                $targets[ $dimension ][] = [ 'id' => (string) $id, 'label' => $label ];
            }
        }

        foreach ( $targets as $dimension => $list ) {

            usort( $list, static function ( $a, $b ) {

                return strnatcasecmp( $a['label'], $b['label'] );
            } );

            $targets[ $dimension ] = $list;
        }

        ksort( $targets );

        return $targets;
    }

    /**
     * Every dimension a definition's widgets group by.
     *
     * What the report is ABOUT, as far as anything readable can tell.
     *
     * @param Definition $definition
     * @return list<string>
     */
    private static function definitionDimensions( array $definition ) {

        $dimensions = [];

        foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

            $query = (array) ( ( (array) $widget )['query'] ?? [] );

            $dimensions = array_merge( $dimensions,
                self::asNames( $query['dimensions'] ?? '' ) );
        }

        return array_values( array_unique( $dimensions ) );
    }

    /**
     * What a chart plots has to be something the widget asked the database for.
     *
     * chartMetric names the metric -- or, for a trend, the metrics -- drawn as
     * lines. A name that is not in the query resolves to nothing in the result
     * set, and flot plots an empty series: a chart with a legend entry and no
     * line, which reads as "no data for this metric" rather than as a mistake.
     *
     * Checked against the widget's OWN metrics only when it has some. A widget
     * that declares none inherits the report metric set, and this is the wrong
     * place to re-derive that -- the names still have to resolve through the
     * registry, which validateNames() has already established.
     *
     * @param Definition $widget
     * @param string $where human-readable position, for the message
     * @return string
     */
    private static function validateChartMetrics( array $widget, $where ) {

        if ( empty( $widget['chartMetric'] ) ) {

            return '';
        }

        $charted = self::asNames( $widget['chartMetric'] );

        /*
         * ONE. A chart plots a single metric over time; what varies is the
         * dimension it is broken out by, not the measure. A list here would
         * reach the chart as one unresolvable name.
         */
        if ( count( $charted ) !== 1 ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s charts %d metrics; a chart draws one.' ), $where, count( $charted ) );
        }

        $error = self::validateNames(
            [ 'metrics' => $charted ], 'metrics', 'metric', $where, null );

        if ( $error !== '' ) {

            return $error;
        }

        $query = (array) ( $widget['query'] ?? [] );
        $own   = self::asNames( $query['metrics'] ?? '' );

        if ( ! $own ) {

            return '';
        }

        $missing = array_values( array_diff( $charted, $own ) );

        if ( $missing ) {

            return sprintf(
                \OWA\Core\CoreAPI::t( '%s charts %s, which it does not measure. Its metrics: %s.' ),
                $where, implode( ', ', $missing ), implode( ', ', $own ) );
        }

        return '';
    }

    /**
     * A widget's "View Full Report" link.
     *
     * The same shape the shipped summary widgets use -- a report id and the
     * words to show. The same rule as the in-row link, minus the constraint:
     * the destination has to be about a dimension this widget shows, and has to
     * need no value -- moreTargetsByDimension() offers only those, and this
     * refuses the rest rather than letting the builder be the only check.
     *
     * @param Definition $widget
     * @param string $where human-readable position, for the message
     * @return string
     */
    private static function validateMore( array $widget, $where ) {

        if ( empty( $widget['more'] ) ) {

            return '';
        }

        if ( ! is_array( $widget['more'] ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link that is not an object.' ), $where );
        }

        $reportId = (string) ( $widget['more']['reportId'] ?? '' );

        $definition = $reportId === ''
            ? false
            : \OWA\Core\CoreAPI::getReportDefinition( $reportId );

        if ( ! $definition ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link to "%s", which is not a registered report.' ),
                $where, $reportId );
        }

        $unknown = array_diff( array_keys( $widget['more'] ), [ 'reportId', 'label' ] );

        if ( $unknown ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link with unknown keys: %s.' ),
                $where, implode( ', ', $unknown ) );
        }

        if ( isset( $widget['more']['label'] ) && ! is_string( $widget['more']['label'] ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link whose label is not text.' ), $where );
        }

        /*
         * ...and the destination has to be one this widget can actually lead
         * to. Two ways it might not be:
         *
         * It reads a parameter. This link carries no value, so a detail report
         * followed from here answers 400 -- the row link is what reaches those.
         *
         * It is about something else. "View Full Report" under a table of top
         * pages means the full Top Pages report; a link to an unrelated one is
         * not a fuller version of anything, and there is no reading of the
         * words under which it is right.
         */
        $path = isset( $definition['json'] ) ? (string) $definition['json'] : '';

        $decoded = ( $path !== '' && is_readable( $path ) )
            ? json_decode( (string) file_get_contents( $path ), true )
            : null;

        if ( ! is_array( $decoded ) ) {

            return '';   // nothing readable to check it against
        }

        $needs = \OWA\Core\ConfiguredReport::constraintParams( $decoded );

        if ( $needs ) {

            return sprintf(
                \OWA\Core\CoreAPI::t( '%s has a full-report link to "%s", which needs %s. Link the rows instead.' ),
                $where, $reportId, implode( ', ', array_unique( $needs ) ) );
        }

        $mine  = self::asNames( ( (array) ( $widget['query'] ?? [] ) )['dimensions'] ?? '' );
        $shown = self::definitionDimensions( $decoded );

        if ( ! array_intersect( $mine, $shown ) ) {

            return $mine
                ? sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link to "%s", which does not show %s.' ),
                    $where, $reportId, implode( ', ', $mine ) )
                : sprintf( \OWA\Core\CoreAPI::t( '%s has a full-report link to "%s", which shows nothing this widget shows.' ),
                    $where, $reportId );
        }

        return '';
    }

    /**
     * The dimension a report is constrained on, for the parameter it takes.
     *
     * Usually the same name as the parameter, and that is preferred when the
     * report constrains several dimensions from one value: a report
     * constraining pagePath AND pageReferrer from `pagePath` is a link target
     * from a pagePath column.
     *
     * @param Definition $definition
     * @param string $param
     * @return string '' when it cannot be told
     */
    private static function constrainedDimension( array $definition, $param ) {

        $dimensions = [];

        $collect = static function ( $constraints ) use ( &$dimensions, $param ) {

            if ( ! is_array( $constraints ) ) {

                return;
            }

            foreach ( $constraints as $part ) {

                $part = (array) $part;

                if ( ( $part['fromParam'] ?? '' ) === $param && ! empty( $part['dimension'] ) ) {

                    $dimensions[] = (string) $part['dimension'];
                }
            }
        };

        $collect( $definition['settings']['constraints'] ?? null );

        foreach ( (array) ( $definition['widgets'] ?? [] ) as $widget ) {

            $collect( ( (array) $widget )['constraints'] ?? null );
        }

        $dimensions = array_values( array_unique( $dimensions ) );

        if ( in_array( $param, $dimensions, true ) ) {

            return $param;
        }

        return count( $dimensions ) === 1 ? $dimensions[0] : '';
    }

    /**
     * A report's name, without the value it is about.
     *
     * A detail report's title is "Browser Detail: {browserType}" -- the
     * placeholder is filled per request, so in a list of destinations it is the
     * part that is not the name. Falls back to the id, which is at least
     * addressable.
     *
     * @param Definition $definition
     * @param string $id
     * @return string
     */
    private static function reportLabel( array $definition, $id ) {

        $title = trim( (string) ( \OWA\Core\ConfiguredReport::translated( $definition )['title'] ?? '' ) );

        $title = trim( (string) preg_replace( '/\{[^}]*\}/', '', $title ) );

        // "Browser Detail:" once the placeholder is gone.
        $title = trim( $title, " \t:-\xE2\x80\x93\xE2\x80\x94" );

        return $title !== '' ? $title : (string) $id;
    }

    /**
     * A widget's row link: where it goes, and what it carries.
     *
     * A link becomes makeLink() output on the rendered page, so the whole shape
     * is pinned rather than the report id alone -- otherwise a stored
     * definition could address any action with any parameters, and the builder
     * would be the only thing stopping it.
     *
     * @param Definition $widget
     * @param string $where human-readable position, for the message
     * @return string
     */
    private static function validateLink( array $widget, $where ) {

        if ( empty( $widget['link'] ) ) {

            return '';
        }

        if ( ! is_array( $widget['link'] ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a link that is not an object.' ), $where );
        }

        $link       = $widget['link'];
        $dimensions = self::asNames( ( (array) ( $widget['query'] ?? [] ) )['dimensions'] ?? '' );

        foreach ( [ 'linkColumn', 'valueColumns' ] as $key ) {

            $column = (string) ( $link[ $key ] ?? '' );

            if ( $column === '' ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s has a link with no %s.' ), $where, $key );
            }

            if ( ! in_array( $column, $dimensions, true ) ) {

                return $dimensions
                    ? sprintf( \OWA\Core\CoreAPI::t( '%s links from "%s", which it does not show. Its dimensions: %s.' ),
                        $where, $column, implode( ', ', $dimensions ) )
                    : sprintf( \OWA\Core\CoreAPI::t( '%s links from "%s" but shows no dimensions.' ), $where, $column );
            }
        }

        $template = (array) ( $link['template'] ?? [] );

        if ( ( $template['do'] ?? '' ) !== self::LINK_ACTION ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s has a link to something other than a report.' ), $where );
        }

        $reportId = (string) ( $template['reportId'] ?? '' );

        if ( $reportId === '' || ! \OWA\Core\CoreAPI::getReportDefinition( $reportId ) ) {

            return sprintf( \OWA\Core\CoreAPI::t( '%s links to report "%s", which is not registered.' ),
                $where, $reportId );
        }

        /*
         * `do`, `reportId` and the one parameter the destination reads. Any
         * other key would be a parameter this report chose to put in a URL, and
         * nothing the builder can produce needs one.
         */
        $extra = array_diff( array_keys( $template ), [ 'do', 'reportId' ] );

        if ( count( $extra ) !== 1 ) {

            return sprintf(
                \OWA\Core\CoreAPI::t( '%s has a link with %d parameters; it takes exactly one.' ),
                $where, count( $extra ) );
        }

        $value = (string) $template[ reset( $extra ) ];

        if ( $value !== '%s' ) {

            return sprintf(
                \OWA\Core\CoreAPI::t( '%s has a link parameter "%s"; it must be %%s.' ), $where, $value );
        }

        // The values not linked: a list of strings, or absent.
        if ( array_key_exists( 'except', $link ) ) {

            $except = $link['except'];

            if ( ! is_array( $except ) || $except !== array_values( $except )
                 || array_filter( $except, function ( $v ) { return ! is_string( $v ); } ) ) {

                return sprintf( \OWA\Core\CoreAPI::t( '%s has a link whose except is not a list of values.' ), $where );
            }
        }

        return '';
    }

    /**
     * A comma string or list, as trimmed non-empty names.
     *
     * @param  string|string[] $value
     * @return list<string>
     */
    private static function asNames( $value ) {

        $names = is_array( $value ) ? $value : explode( ',', (string) $value );

        return array_values( array_filter( array_map( 'trim', $names ) ) );
    }

    /**
     * The operators a constraint may use.
     *
     * Read from ResultSetManager, which parses these strings. A copy here
     * would drift and start accepting clauses the engine drops.
     *
     * The full set, not the five the builder's picker offers: a definition
     * written by hand or carried over from an older report may use any operator
     * the engine can run.
     *
     * @return list<string> longest first
     */
    private static function constraintOperators() {

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $operators = (array) $rsm->constraint_operators;

        /*
         * LONGEST FIRST. '>=' contains '>' and '=@' contains '=', so testing in
         * any other order splits `medium=@news` at the wrong character and
         * reports a name of `medium=`. ResultSetManager::CONSTRAINT_OPERATORS is
         * ordered for the same reason.
         */
        usort( $operators, static function ( $a, $b ) {

            return strlen( $b ) - strlen( $a );
        } );

        return $operators;
    }

    /**
     * Every clause of a widget's constraints, checked the way every other name
     * in a definition is checked.
     *
     * Constraints were not checked at save time, unlike metrics, dimensions,
     * sorts, chart metrics and link targets. Two different failures followed.
     *
     * `notADimension==direct` and `medium==` parse, but do not resolve.
     * ResultSetManager refuses them at query time, so the report fails for
     * every reader every time it is opened, rather than for the author once.
     *
     * `medium`, `==direct` and `medium~~x` do not parse at all.
     * parseConstraintsString() finds no operator and contributes no constraint,
     * so the query runs unfiltered and raises nothing.
     *
     * @param Definition $widget
     * @param string $where human-readable position, for the message
     * @param string|null $property_id whose dimensions; see validate()
     * @return string
     */
    private static function validateConstraints( array $widget, $where, $property_id ) {

        return self::constraintsProblem(
            isset( $widget['constraints'] ) ? $widget['constraints'] : '', $where, $property_id );
    }

    /**
     * How a filter's condition reads, by its operator: as its pill words it
     * (OWA.dataGrid.EMPTY_TESTS and OPERATOR_PHRASES in owa.resultSetExplorer.js),
     * for every operator ResultSetManager parses. Translated where shown
     * (Strings::VALUE_TABLES).
     */
    const CONSTRAINT_WORDS = [
        '!=(not set)' => 'has a value',
        '==(not set)' => 'is not set',
        '=='          => 'is',
        '!='          => 'is not',
        '>='          => 'at least',
        '<='          => 'at most',
        '>'           => 'greater than',
        '<'           => 'less than',
        '=~'          => 'matches',
        '!~'          => 'does not match',
        '=@'          => 'contains',
        '!@'          => 'does not contain',
    ];

    /**
     * A constraints string in words, a clause each: "Page Path contains /blog/".
     * A clause that does not parse is given as written.
     *
     * @param  string      $constraints
     * @param  string|null $property_id whose dimensions' labels, a custom one's among them
     * @return list<string>
     */
    public static function constraintsInWords( $constraints, $property_id = null ) {

        $labels = array_column(
            \OWA\Module\Base\Controller\CustomReportEdit::dimensionChoices( $property_id ), 'label', 'name' );

        $out = [];

        foreach ( self::asNames( $constraints ) as $clause ) {

            $words = $clause;

            foreach ( self::constraintOperators() as $operator ) {

                $at = strpos( $clause, $operator );

                if ( $at > 0 ) {

                    $name  = trim( substr( $clause, 0, $at ) );
                    // As the parser reads it: a comma in a value travels as %2C.
                    $value = ResultSetManager::readConstraintValue( trim( substr( $clause, $at + strlen( $operator ) ) ) );
                    $label = $labels[ $name ] ?? $name;

                    if ( isset( self::CONSTRAINT_WORDS[ $operator . $value ] ) ) {

                        $words = $label . ' ' . \OWA\Core\Strings::translate( self::CONSTRAINT_WORDS[ $operator . $value ] );

                    } else {

                        $words = $label . ' ' . \OWA\Core\Strings::translate( self::CONSTRAINT_WORDS[ $operator ] ?? $operator ) . ' ' . $value;
                    }

                    break;
                }
            }

            $out[] = $words;
        }

        return $out;
    }

    /**
     * What is wrong with a constraints string, or ''. The check a widget's
     * constraints get, for anything else that stores them -- a funnel's filter.
     *
     * @param mixed  $constraints
     * @param string $where human-readable position, for the message
     * @param string|null $property_id whose dimensions it may name; see validate()
     * @return string
     */
    public static function constraintsProblem( $constraints, $where, $property_id = null ) {

        if ( ! is_string( $constraints ) || trim( $constraints ) === '' ) {

            return '';
        }

        $operators = self::constraintOperators();

        foreach ( explode( ',', $constraints ) as $clause ) {

            $clause = trim( $clause );

            if ( $clause === '' ) {

                continue;
            }

            $name     = '';
            $value    = '';
            $operator = '';

            foreach ( $operators as $candidate ) {

                $at = strpos( $clause, $candidate );

                /*
                 * `> 0`, not `!== false`: an operator at position 0 leaves no
                 * name in front of it. parseConstraintsString() uses a truthy
                 * strpos and skips such a clause, so it is caught below as
                 * naming nothing rather than accepted here.
                 */
                if ( $at > 0 ) {

                    $name     = trim( substr( $clause, 0, $at ) );
                    $operator = $candidate;
                    $value    = trim( substr( $clause, $at + strlen( $candidate ) ) );
                    break;
                }
            }

            if ( $operator === '' ) {

                /*
                 * "==direct" has an operator and no name; "medium" has
                 * neither. The engine drops both, but they need different
                 * messages: telling someone to add an operator to a clause
                 * that has one points at the wrong half.
                 */
                foreach ( $operators as $candidate ) {

                    if ( strpos( $clause, $candidate ) === 0 ) {

                        return sprintf(
                            \OWA\Core\CoreAPI::t( '%s has the constraint "%s", which names nothing to constrain on.' ),
                            $where, $clause );
                    }
                }

                return sprintf(
                    \OWA\Core\CoreAPI::t( '%s has the constraint "%s", which names no operator. Operators: %s.' ),
                    $where, $clause, implode( ' ', $operators ) );
            }

            if ( ! self::isKnownName( $name, $property_id ) ) {

                return sprintf(
                    \OWA\Core\CoreAPI::t( '%s constrains on "%s", which is not a dimension or a metric.' ),
                    $where, $name );
            }

            if ( $value === '' ) {

                // ResultSetManager refuses this at query time; checked here so
                // a half-filled row is caught before it is stored.
                return sprintf(
                    \OWA\Core\CoreAPI::t( '%s constrains on "%s" but gives no value.' ), $where, $name );
            }
        }

        return '';
    }

    /**
     * Whether the name resolves as either kind -- what a sort may be.
     *
     * @param  string      $name
     * @param  string|null $property_id
     * @return bool
     */
    private static function isKnownName( $name, $property_id ) {

        return self::isMetric( $name ) || self::isDimension( $name, $property_id );
    }

    /**
     * @param  string $name
     * @return bool
     */
    public static function isMetric( $name ) {

        $metrics = (array) \OWA\Core\CoreAPI::getAllMetrics();

        return array_key_exists( $name, $metrics );
    }

    /**
     * Whether the name is a dimension of this Property (Classes\DimensionRegistry),
     * or with no Property one of the modules'.
     *
     * @param string      $name
     * @param string|null $property_id
     * @return bool
     */
    public static function isDimension( $name, $property_id = null ) {

        return DimensionRegistry::forProperty( $property_id )->has( $name );
    }

    /**
     * One stored report, or null.
     *
     * Returns the ROW, decoded, rather than an entity: every caller wants the
     * definition as an array and the name as a string, and handing back an
     * entity would make each of them remember to decode.
     *
     * @param string $id
     * @return Report|null {id, name, user_id, definition, ...}
     */
    public static function load( $id ) {

        if ( (string) $id === '' ) {

            return null;
        }

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' );
        $entity->load( $id );

        if ( ! $entity->wasPersisted() ) {

            return null;
        }

        return self::hydrate( $entity->_getProperties() );
    }

    /**
     * One stored report of one Property, or null.
     *
     * A report of another Property is answered as one that does not exist, so
     * a request naming the wrong Property cannot tell a report there from no
     * report at all. Every screen and write that takes a report by id reads it
     * through this, with the Property the request is on.
     *
     * @param  string     $id
     * @param  string|int|null $property_id
     * @return Report|null
     */
    public static function loadOf( $id, $property_id ) {

        $report = self::load( $id );

        return $report && self::isOfProperty( $report, $property_id ) ? $report : null;
    }

    /**
     * The Property a stored report belongs to, or '' for a row that has none.
     *
     * @param  Report|null $report
     * @return string
     */
    public static function propertyOf( $report ) {

        $property_id = (string) ( ( (array) $report )['property_id'] ?? '' );

        return $property_id === '0' ? '' : $property_id;
    }

    /**
     * Whether a stored report belongs to this Property. A row with no Property
     * belongs to none.
     *
     * @param  Report|null $report
     * @param  string|int|null $property_id
     * @return bool
     */
    public static function isOfProperty( $report, $property_id ) {

        $own = self::propertyOf( $report );

        return $own !== '' && $own === (string) $property_id;
    }

    /**
     * Whether the signed-in user may report on this Property: view_reports,
     * and the Property on their access list.
     *
     * Asked by the saves on top of edit_reports: a report or funnel is saved
     * only to a Property its author can open it on.
     *
     * @param  string|int $property_id
     * @return bool
     */
    public static function mayReportOn( $property_id ) {

        if ( (string) $property_id === '' ) {

            return false;
        }

        return (bool) \OWA\Core\CoreAPI::getCurrentUser()->isCapableOnProperty( 'view_reports', (string) $property_id );
    }

    /**
     * The Property a request about one stored report is on: the one it names
     * (propertyId, else its siteId's), else the report's own.
     *
     * A link that names no Property opens the report on its own, so a link
     * made before reports had one, or cut down to its reportId, still works.
     * Access is then checked against that Property, as for any report. A link
     * naming another Property finds nothing (loadOf()).
     *
     * Asked by each controller's constructor, which sets it as the request's
     * propertyId before the capability check and pre() read it. With no id,
     * the request's propertyId as it is, and nothing is read: pre() resolves
     * the Property of a screen about no report.
     *
     * @param  string      $id          the report's id, or '' for a new one
     * @param  string|null $property_id the request's propertyId
     * @param  string|null $site_id     the request's siteId
     * @return string                   '' when the request names none and there is no such report
     */
    public static function requestProperty( $id, $property_id, $site_id ) {

        if ( (string) $property_id !== '' || (string) $id === '' ) {

            return (string) $property_id;
        }

        if ( (string) $site_id !== '' ) {

            $named = (string) \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( $site_id );

            if ( $named !== '' ) {

                return $named;
            }
        }

        return self::propertyOf( self::load( $id ) );
    }

    /**
     * The reports a user may see listed.
     *
     * The same set as may open one (mayView()): an admin sees every report, a
     * non-admin the ones they created PLUS any their author has shared.
     * Un-sharing a report closes it to everyone else, links already sent
     * included.
     *
     * @param string $user_id
     * @param bool   $all       true for a user who may see everyone's
     * @param string $sort      a key of ROSTER_SORTS; another reads as the default
     * @param bool|null $descending null for the sort's own direction
     * @param int|null  $limit  null for ROSTER_LIMIT
     * @param string|null $type CustomReport::TYPE_REPORT or TYPE_VISUALIZATION; null for both
     * @param bool   $mine_only true to list only this user's own, whatever
     *                          else they would be shown. A reader's choice,
     *                          not a permission -- it can only narrow.
     * @param bool   $favorites_only true to list only what this user starred.
     *                          The same kind of thing as $mine_only, and it
     *                          narrows the same way.
     * @param string|null $property_id the Property whose reports are listed;
     *                          '' lists nothing, and null every Property's,
     *                          which no screen asks for
     * @return list<Report>
     */
    public static function roster( $user_id, $all = false, $sort = '', $descending = null, $limit = null, $type = null, $mine_only = false, $favorites_only = false, $property_id = null ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $sql    = 'SELECT * FROM ' . \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' )->getTableName();
        $params = [];
        $where  = [];

        /*
         * A report is of one Property, and is listed on that Property alone.
         * No Property, which a reader who may see none has, lists none.
         */
        if ( $property_id !== null ) {

            if ( (string) $property_id === '' ) {

                return [];
            }

            $where[]  = 'property_id = ?';
            $params[] = (string) $property_id;
        }

        /*
         * A user's version of a shipped report is not a custom report on the
         * roster: it is drawn in the shipped report's place (ReportOverrides).
         */
        $where[] = "( replaces IS NULL OR replaces = '' )";

        $starred = \OWA\Module\Base\Classes\CustomReportFavorites::idsFor( $user_id );

        /*
         * Favorites are narrowed in the query, before the LIMIT, so a favorite
         * older than the newest ten is still one of the reader's ten favorites.
         */
        if ( $favorites_only ) {

            if ( ! $starred ) {

                return [];
            }

            $where[] = 'id IN (' . implode( ', ', array_fill( 0, count( $starred ), '?' ) ) . ')';
            $params  = array_merge( $params, array_map( 'strval', array_keys( $starred ) ) );
        }

        if ( $mine_only ) {

            /*
             * Asked for FIRST, and on its own, so it means the same thing to
             * everybody: an admin narrowing to "mine" gets their own, not their
             * own plus everyone's. It can only ever narrow -- a reader cannot
             * widen past what they would have been shown anyway.
             */
            $where[]  = 'user_id = ?';
            $params[] = (string) $user_id;

        } elseif ( ! $all ) {

            /*
             * Matched as = 1 rather than as truthy, so a NULL -- which is every
             * row written before the column existed -- stays private. The same
             * reasoning as the report_type filter below.
             */
            $where[]  = '( user_id = ? OR is_shared = 1 )';
            $params[] = (string) $user_id;
        }

        /*
         * Reports and visualizations share this table and are listed
         * separately, so a roster asks for one or the other.
         *
         * A REPORT is any row whose report_type is not 'visualization',
         * including every row written before the column existed -- matched that
         * way rather than on = 'report', which would exclude all of them.
         */
        if ( $type === \OWA\Module\Base\Entity\CustomReport::TYPE_VISUALIZATION ) {

            $where[]  = 'report_type = ?';
            $params[] = \OWA\Module\Base\Entity\CustomReport::TYPE_VISUALIZATION;

        } elseif ( $type === \OWA\Module\Base\Entity\CustomReport::TYPE_REPORT ) {

            $where[]  = '( report_type IS NULL OR report_type <> ? )';
            $params[] = \OWA\Module\Base\Entity\CustomReport::TYPE_VISUALIZATION;
        }

        // Never empty: an override is always left out.
        $sql .= ' WHERE ' . implode( ' AND ', $where );

        /*
         * The column comes from the allowlist, never from the request. An
         * unknown key falls back to the default rather than erroring: a sort is
         * a way of looking at a list, and a bad one should not take the list
         * away.
         */
        $key = isset( self::ROSTER_SORTS[ $sort ] ) ? $sort : self::ROSTER_DEFAULT_SORT;

        /*
         * Direction defaults to what each column is usually wanted in: a date
         * newest-first, a name A-to-Z. Asking for "updated" and getting the
         * oldest first is right once and wrong every other time.
         */
        if ( $descending === null ) {

            $descending = ( $key === 'updated' );
        }

        // A literal, not a parameter: ASC and DESC are the only two values this
        // can ever be, chosen here rather than passed through.
        $rows_wanted = ( $limit === null ) ? self::ROSTER_LIMIT : max( 0, (int) $limit );

        $sql .= ' ORDER BY ' . self::ROSTER_SORTS[ $key ]
              . ( $descending ? ' DESC' : ' ASC' )
              . ' LIMIT ' . (int) $rows_wanted;

        // get_results(), not query()->fetchAll(): query() returns the DRIVER's
        // own result and only PDO's has fetchAll(). Null for both no rows and a
        // failed query.
        $rows = $db->get_results( $sql, $params );

        if ( ! $rows ) {

            return [];
        }

        /*
         * Starred first, then whatever the reader sorted by.
         *
         * Done here rather than in the ORDER BY because a favourite is not a
         * column on this table -- it is a row in another one, belonging to the
         * reader. Joining it in would mean carrying the user into a query that
         * is otherwise about the reports themselves, for an ordering a person
         * has tens of entries in.
         *
         * usort is STABLE as of PHP 8.0, so reports that are equally starred
         * keep the order the database returned -- which is the sort the reader
         * actually asked for.
         */
        $out = [];

        foreach ( $rows as $row ) {

            $row = (array) $row;
            $row['is_favorite'] = isset( $starred[ (string) $row['id'] ] );

            if ( $favorites_only && ! $row['is_favorite'] ) {

                continue;
            }

            $out[] = $row;
        }

        usort( $out, function ( $a, $b ) {

            return ( $b['is_favorite'] ? 1 : 0 ) <=> ( $a['is_favorite'] ? 1 : 0 );
        } );

        return array_map( [ __CLASS__, 'hydrate' ], $out );
    }

    /**
     * A stored row, with its definition decoded.
     *
     * @param  array<string, mixed> $row column => value
     * @return Report
     */
    private static function hydrate( $row ) {

        $row = (array) $row;

        $raw = isset( $row['definition'] ) ? (string) $row['definition'] : '';

        /*
         * Stored strings are entity-encoded on write, so a definition comes
         * back with its quotes as &quot; and does not parse until they are
         * turned back. Decoding here means no caller has to know that.
         */
        $decoded = json_decode( html_entity_decode( $raw, ENT_QUOTES ), true );

        $row['definition'] = is_array( $decoded ) ? $decoded : [];

        return $row;
    }

    /**
     * Store a report, creating or replacing.
     *
     * Returns the id on success, or a string error. The caller decides how to
     * show the error; this decides whether there is one.
     *
     * The Property is the one the report belongs to. A new report is stored
     * on it, and an edit is refused unless the report is already of it, as
     * one that does not exist is: a report never moves between Properties.
     *
     * @param array<string, mixed> $fields {id, name, definition, is_shared}, as posted; and, from
     *                            ReportOverrides only, replaces and replaces_hash
     * @param string $user_id the author, for a new report
     * @param string|null $property_id the Property it is built on, whose dimensions it may name
     * @return SaveResult
     */
    public static function save( array $fields, $user_id, $property_id = null ) {

        $id = (string) ( $fields['id'] ?? '' );

        if ( $id !== '' && ! self::loadOf( $id, $property_id ) ) {

            return self::failure( \OWA\Core\CoreAPI::t( 'That report does not exist.' ) );
        }

        if ( $id === '' && (string) $property_id === '' ) {

            return self::failure( \OWA\Core\CoreAPI::t( 'No Property was named to save this to.' ) );
        }

        $name = trim( (string) ( $fields['name'] ?? '' ) );

        if ( $name === '' ) {

            return self::failure( \OWA\Core\CoreAPI::t( 'Name is required.' ) );
        }

        $definition = $fields['definition'] ?? [];

        if ( is_string( $definition ) ) {

            $decoded = json_decode( $definition, true );

            if ( ! is_array( $decoded ) ) {

                return self::failure( sprintf( \OWA\Core\CoreAPI::t( 'The report definition is not valid JSON: %s' ), json_last_error_msg() ) );
            }

            $definition = $decoded;
        }

        /*
         * The name the author typed is the title the report renders. Set here
         * rather than asked for twice: two fields that must agree is a way for
         * the roster and the report heading to disagree.
         */
        $definition['title'] = $name;

        $definition = self::normalize( $definition );

        $error = self::widgetError( $definition );

        if ( $error === '' ) {

            $error = self::validate( $definition, $property_id );
        }

        if ( $error !== '' ) {

            return self::failure( $error );
        }

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' );

        $now = time();

        if ( $id !== '' ) {

            $entity->load( $id );

            if ( ! $entity->wasPersisted() ) {

                return self::failure( \OWA\Core\CoreAPI::t( 'That report does not exist.' ) );
            }
        }

        $entity->set( 'name', $name );
        $entity->set( 'definition', json_encode( $definition ) );
        $entity->set( 'last_updated_timestamp', $now );

        /*
         * Only when the caller said something about it. A save that does not
         * mention sharing leaves it as it was, which is what lets a screen that
         * has no such control edit a shared report without quietly un-sharing
         * it.
         */
        if ( array_key_exists( 'is_shared', $fields ) ) {

            $entity->set( 'is_shared', $fields['is_shared'] ? 1 : 0 );
        }

        // A user's version of a shipped report (ReportOverrides): what it
        // replaces is set once, the shipped definition's hash on every save.
        if ( isset( $fields['replaces_hash'] ) ) {

            $entity->set( 'replaces_hash', (string) $fields['replaces_hash'] );
        }

        if ( $id === '' ) {

            $id = \OWA\Core\Lib::randomId();

            $entity->set( 'id', $id );
            $entity->set( 'user_id', (string) $user_id );
            $entity->set( 'property_id', (string) $property_id );
            $entity->set( 'replaces', (string) ( $fields['replaces'] ?? '' ) );
            $entity->set( 'creation_timestamp', $now );
            $entity->create();

        } else {

            // user_id is NOT reassigned on edit. The creator is a fact about
            // the report, and an admin editing someone's report must not
            // silently become its author on the roster. Nor is property_id:
            // the edit was refused above unless it is already this one.
            $entity->update();
        }

        return [ 'ok' => true, 'id' => $id, 'error' => '' ];
    }

    /**
     * Settle the things the TYPE decides, before the definition is stored.
     *
     * A full-width type carries no colspan. Dropping the key rather than writing
     * 12 keeps the rule true if what full width means changes -- ReportGrid
     * answers that question.
     *
     * Here rather than in validate(), because this is not a reason to refuse a
     * report: the width is not the author's to choose, so a colspan on a grid is
     * taken off.
     *
     * @param Definition $definition
     * @return Definition
     */
    public static function normalize( array $definition ) {

        if ( empty( $definition['widgets'] ) || ! is_array( $definition['widgets'] ) ) {

            return $definition;
        }

        foreach ( $definition['widgets'] as $i => $widget ) {

            if ( ! is_array( $widget ) ) {

                continue;
            }

            $type = isset( $widget['type'] ) ? (string) $widget['type'] : '';

            if ( in_array( $type, self::FULL_WIDTH_TYPES, true ) ) {

                unset( $definition['widgets'][ $i ]['colspan'] );
            }
        }

        return $definition;
    }

    /**
     * How many favorites the Custom Reports column lists. The roster is the
     * index; the column is a way in.
     */
    const NAV_LIMIT = 10;

    /**
     * The reader's favorites of either kind on one Property, for the nav: the
     * ones they may still see, by name.
     *
     * @param string $user_id
     * @param bool   $all
     * @param string $property_id the Property the nav is of; '' lists none
     * @return list<Report>
     */
    public static function favorites( $user_id, $all = false, $property_id = '' ) {

        return self::roster( $user_id, $all, 'name', false, self::NAV_LIMIT, null, false, true, (string) $property_id );
    }

    /**
     * @param string $id
     * @return bool
     */
    public static function delete( $id ) {

        if ( (string) $id === '' ) {

            return false;
        }

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' );
        $entity->load( $id );

        if ( ! $entity->wasPersisted() ) {

            return false;
        }

        $entity->delete( $id );

        /*
         * The stars go with it. They are rows about a report that no longer
         * exists, and a favourite pointing at nothing would sort a gap to the
         * top of somebody's list.
         */
        CustomReportFavorites::forget( $id );

        return true;
    }

    /**
     * One stored report of one Property that the signed-in user may view, or
     * null. A report they may not view is answered as one that does not exist,
     * as a report of another Property is (loadOf()).
     *
     * @param  string     $id
     * @param  string|int|null $property_id
     * @return Report|null
     */
    public static function viewableOf( $id, $property_id ) {

        $report = self::loadOf( $id, $property_id );

        return $report && self::mayView(
            $report,
            (string) \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' ),
            (bool) \OWA\Core\CoreAPI::isCurrentUserCapable( 'edit_users' )
        ) ? $report : null;
    }

    /**
     * Whether this user may view this report: its creator, anyone when its
     * author has shared it (is_shared = 1; NULL, every row written before the
     * column, is private), or anyone who may see every report. The roster
     * lists the same set.
     *
     * @param Report|null $report
     * @param string     $user_id
     * @param bool       $all
     * @return bool
     */
    public static function mayView( $report, $user_id, $all = false ) {

        if ( ! $report ) {

            return false;
        }

        return $all || (string) ( $report['is_shared'] ?? '' ) === '1' || self::mayEdit( $report, $user_id );
    }

    /**
     * Whether this user may edit this report.
     *
     * Editing is narrower than viewing: the creator, or anyone who may see
     * every report; a shared report is not editable by those it is shared
     * with. Checked against the ROW rather than re-read, so a caller
     * cannot check one report and act on another.
     *
     * @param Report|null $report
     * @param string     $user_id
     * @param bool       $all
     * @return bool
     */
    public static function mayEdit( $report, $user_id, $all = false ) {

        if ( ! $report ) {

            return false;
        }

        if ( $all ) {

            return true;
        }

        return (string) ( $report['user_id'] ?? '' ) === (string) $user_id
            && (string) $user_id !== '';
    }

    /**
     * @param  string $message
     * @return SaveResult
     */
    private static function failure( $message ) {

        return [ 'ok' => false, 'id' => '', 'error' => $message ];
    }
}
