/**
 * Result Set Object
 */

// OWA is defined by owa.format.js; this module augments it (OWA.resultSet = ... etc.). jQuery
// was supplied by webpack.ProvidePlugin before the ESM renovation -- now imported explicitly.
import * as jQuery from 'jquery';
import { OWA } from './owa.format.js';
import './owa.fieldchooser.js';
import { closeMetricInfo, describeMetric } from './owa.metricinfo.js';
import { describeChange } from './owa.periodpicker.js';

OWA.resultSet = function( attributes ) {

    for (var attribute in attributes) {

        this[attribute] = attributes[attribute];
    }

    // base.reportQueryAjax answers with its query; the widgets keep it as a URL (OWA.reportQuery).
    if ( this.query && ! this.self ) {

        this.self = OWA.reportQuery.url( this.query );

        if ( this.more ) {
            this.next = OWA.reportQuery.url( Object.assign( {}, this.query, { page: ( parseInt( this.query.page, 10 ) || 1 ) + 1 } ) );
        }

        if ( ( parseInt( this.query.page, 10 ) || 1 ) >= 2 ) {
            this.previous = OWA.reportQuery.url( Object.assign( {}, this.query, { page: parseInt( this.query.page, 10 ) - 1 } ) );
        }
    }
};

/**
 * A report query (base.reportQueryAjax) as the widgets hold it: a URL, the
 * query's parameters on the action's own (report_query_url), its filters
 * as the constraints string. That is the state the grid's controls change.
 * Fetched, the URL becomes the action's JSON body (body()): the constraints
 * string as dimensionFilters and metricFilters, rowValues as an object, and
 * the page's nonce (report_query_nonce).
 */
OWA.reportQuery = {

    /** The URL of a query: its parameters, its filters (parts) as the constraints string. */
    url : function ( query ) {

        var url     = OWA.reportQuery.action();
        var clauses = [];

        Object.keys( query || {} ).forEach( function ( key ) {

            var value = query[ key ];

            if ( key === 'dimensionFilters' || key === 'metricFilters' ) {

                ( Array.isArray( value ) ? value : [] ).forEach( function ( part ) {
                    clauses.push( OWA.reportQuery.clause( part, key === 'metricFilters' ? 'metric' : 'dimension' ) );
                } );

                return;
            }

            if ( value === null || value === undefined || value === '' ) {
                return;
            }

            if ( OWA.reportQuery.LISTS.indexOf( key ) !== -1 && Array.isArray( value ) ) {
                value = OWA.reportQuery.listText( key, value );
            }

            url.searchParams.set( key, typeof value === 'object' ? JSON.stringify( value ) : String( value ) );
        } );

        if ( clauses.length && ! url.searchParams.get( 'constraints' ) ) {
            url.searchParams.set( 'constraints', OWA.dataGrid.formatConstraints( clauses ) );
        }

        return url.href;
    },

    /** A filter part as a constraint {name, operator, value}: an empty test as its clause tail. */
    clause : function ( part, kind ) {

        var tests = OWA.getSetting( 'constraint_empty_tests' ) || {};
        var op    = String( part.operator || '==' );

        if ( tests.hasOwnProperty( op ) ) {
            return { name: String( part[ kind ] || '' ), operator: tests[ op ], value: '' };
        }

        return { name: String( part[ kind ] || '' ), operator: op, value: String( part.value === undefined ? '' : part.value ) };
    },

    /** A constraint {name, operator, value} as a part of its kind: `==` left out, an empty test by its name. */
    part : function ( c, kind ) {

        var tests = OWA.getSetting( 'constraint_empty_tests' ) || {};
        var part  = {};

        part[ kind ] = c.name;

        for ( var name in tests ) {

            if ( tests.hasOwnProperty( name ) && tests[ name ] === c.operator ) {
                part.operator = name;
                return part;
            }
        }

        if ( c.operator !== '==' ) {
            part.operator = c.operator;
        }

        part.value = c.value;

        return part;
    },

    /** The query fields that are lists (ResultSetManager::QUERY_PARAMS), and text on a URL. */
    LISTS : [ 'metrics', 'dimensions', 'sort', 'segment' ],

    /** A list field as a URL carries it (QueryParts::toText()). */
    listText : function ( key, list ) {

        if ( key === 'sort' ) {
            return list.map( function ( s ) {
                return typeof s === 'string' ? s : s.name + ( s.descending ? '-' : '' );
            } ).join( ',' );
        }

        if ( key === 'segment' ) {
            return OWA.dataGrid.formatConstraints( list.map( function ( part ) {
                return OWA.reportQuery.clause( part, 'dimension' );
            } ) );
        }

        return list.join( ',' );
    },

    /** A list field from a URL's text, as the action takes it (QueryParts::fromText()). */
    listFrom : function ( key, text ) {

        if ( key === 'segment' ) {
            return OWA.dataGrid.parseConstraints( String( text ).replace( /^dynamic::/, '' ) ).map( function ( c ) {
                return OWA.reportQuery.part( c, 'dimension' );
            } );
        }

        var items = String( text ).split( ',' ).map( function ( i ) {
            return i.trim();
        } ).filter( function ( i ) {
            return i !== '';
        } );

        if ( key !== 'sort' ) {
            return items;
        }

        return items.map( function ( item ) {
            return item.length > 1 && item.slice( -1 ) === '-'
                ? { name: item.slice( 0, -1 ), descending: true }
                : { name: item };
        } );
    },

    /** The action's URL (report_query_url). */
    action : function () {

        return new URL( OWA.getSetting( 'report_query_url' ) || '', window.location.href );
    },

    /**
     * The JSON body of a query's URL: every parameter but the action's own
     * and a nonce; the constraints string split into dimensionFilters and
     * metricFilters, by whether the name is a metric's (metric_names);
     * rowValues parsed.
     */
    body : function ( href ) {

        var params  = new URL( href, window.location.href ).searchParams;
        var own     = OWA.reportQuery.action().searchParams;
        var metrics = OWA.getSetting( 'metric_names' ) || [];
        var body    = {};

        params.forEach( function ( value, key ) {

            if ( own.has( key ) || key === 'nonce' || value === '' ) {
                return;
            }

            if ( key === 'constraints' ) {

                OWA.dataGrid.parseConstraints( value ).forEach( function ( c ) {

                    var kind  = metrics.indexOf( c.name ) !== -1 ? 'metric' : 'dimension';
                    var field = kind + 'Filters';

                    ( body[ field ] = body[ field ] || [] ).push( OWA.reportQuery.part( c, kind ) );
                } );

                return;
            }

            if ( key === 'rowValues' ) {

                try {
                    body[ key ] = JSON.parse( value );
                } catch ( e ) {
                    body[ key ] = value;
                }

                return;
            }

            if ( OWA.reportQuery.LISTS.indexOf( key ) !== -1 ) {
                body[ key ] = OWA.reportQuery.listFrom( key, value );
                return;
            }

            body[ key ] = value;
        } );

        body.nonce = OWA.getSetting( 'report_query_nonce' ) || '';

        return body;
    },

    /**
     * POSTs a query's URL to its action as JSON (body()). As jQuery.getJSON():
     * done gets the answer, and the request's .fail() runs on any other status.
     */
    getJSON : function ( href, data, done ) {

        return jQuery.ajax( {
            url:         OWA.reportQuery.action().href,
            method:      'POST',
            contentType: 'application/json',
            dataType:    'json',
            data:        JSON.stringify( OWA.reportQuery.body( href ) ),
            success:     done
        } );
    }
};

OWA.resultSet.prototype = {

    getMetricLabel : function(name) {
        if (this.aggregates[name].label.length > 0) {
            return this.aggregates[name].label;
        } else {
            return 'unknown';
        }
    },

    getSeries : function(value_name, value_name2, filter) {

        if (this.resultsRows.length > 0) {

            var series = [];
            //create data array
            for(var i=0;i<=this.resultsRows.length -1;i++) {

                if (filter) {
                    var check = filter(this.resultsRows[i]);
                    if (!check) {
                        continue;
                    }
                }

                var item = '';
                if (value_name2) {
                    item =[this.resultsRows[i][value_name].value, this.resultsRows[i][value_name2].value];
                } else {
                    item = this.resultsRows[i][value_name].value;

                }

                series.push(item);
            }

            return series;
        }
    }
};


/**
 * Result Set Explorer Library
 */
 
OWA.resultSetExplorer = function(dom_id, options) {

    this.dom_id = dom_id || '';
    this.gridInit = false;
    this.init = {
        grid: false,
        areaChart: false
    };

    this.columnLinks = '';
    this._columnLinksCount = 0;
    this.resultSet = [];
    this.currentView = '';
    this.currentContainerWidth = '';
    this.currentWindowWidth = '';
    this.view = '';
    this.asyncQueue = [];
    this.subscriber_dom_ids = [];

    this.domSelectors = {
        areaChart: '',
        grid: ''
    };

    this.options = {
        defaultView: 'grid',
        areaChart: {
            series:[],
            showDots: false,
            showLegend: true,
            lineWidth: 2.5,
            // Off where the widget shows a heading of its own.
            showTitle: true,
            // The total as a filled area; a card draws a plain line.
            fill: true
        },
        // A `pie` widget's options; see OWA.shareChart.
        shareChart: {
            metric: '',
            dimension: '',
            // Raw dimension value -> row label, set by a report definition.
            valueLabels: null,
            numSlices: 5,
            // The widget's own constraints; see OWA.dataGrid.emptyText.
            ownConstraints: ''
        },
        sparkline: {
            metric: ''
        },
        grid: {
            /*
             * Each row's place in the whole list, so the first row of page
             * two is 11 at ten a page.
             */
            showRowNumbers: true,
            /*
             * A card: one metric against one dimension at a quarter of the
             * row (report_widgets.php), drawn as a ranked list -- each row's
             * value with a bar under it against the largest. No row numbers,
             * no Total row and no shares.
             */
            compact: false,
            excludeColumns: [],
            columnFormatters: {},
            /*
             * The Filter control, the dimension pickers in the headings, and
             * Rows per page and Go to.
             *
             * On by default -- that is what an EXPLORER is. Off for a grid whose
             * rows were computed rather than queried: the goal funnel's steps
             * come from one ordered query the report ran itself, so there is no
             * result-set URL behind them to re-query with a different dimension
             * or a new constraint. Drawing the controls anyway offers the reader
             * choices that cannot do anything.
             */
            showExplorerControls: true
        },
        metricBoxes: {
            width: '',

            /*
             * How narrow a box may get before the row wraps.
             *
             * Separate from `width`, which pins a box AT a size and takes it
             * out of the sharing entirely. This one says "share the row, but
             * wrap rather than go under this" -- which is what a card wants,
             * where the number of metrics is the author's and the width is not.
             *
             * Empty leaves kpiBox's own default.
             */
            minWidth: '',

            // null: decide from whether there is a chart above them. See
            // makeMetricBoxes().
            sparklines: null
        },
        chart: {showGrid: true},
        chartHeight: 125,
        chartWidth:700,
        autoResizeCharts: true,
        views:['grid', 'areaChart','pie']
    };

    this.viewObjects = {};
    this.loadUrl = '';
    this.dataExportApiParams = {};
    this.isLoaded = false;
};

OWA.resultSetExplorer.prototype = {

    /*
     * A view name -> the method that draws it.
     */
    viewMethods: {
        grid: 'refreshGrid',
        areaChart: 'makeAreaChart',
        pie: 'makeShareChart'
    },

    setDataLoadUrl : function(url) {

        this.loadUrl = url;
    },

    changeSort : function(column, order) {

        var url = new URL( this.resultSet.self, window.location.href );
        var sortorder = '';
        if (order === 'desc') {
            sortorder = '-';
        }

        // set sort order
        url.searchParams.set('sort', column + sortorder);
        // remove page param
        url.searchParams.delete('page');
        // fetch new results
        this.getNewResultSet( url.href );

    },

    /**
     * Add/Changes a dimension
     * handler for secondary_dimension_change events
     */
    changeDimension : function(oldname, newname) {

        // get current list of dimensions from url
        var url = new URL( this.resultSet.self, window.location.href );
        // get() has already decoded the value once, which is all the server encoded.
        var dims = url.searchParams.get('dimensions') || '';

        var new_dims = [];

        if (dims) {

            dims = dims.split(',');

            if ( dims.includes( oldname ) ) {

                // loop through dims looking for the current sec. dim
                for (var i=0; i < dims.length; i++) {
                    // if you find it replace with new one
                    var new_dim;
                    if ( dims[i] === oldname ) {
                        new_dim = newname;
                    } else {
                        new_dim = dims[i]
                    }

                    new_dims.push(new_dim);
                }
            } else {
                // just add to the existng dim set
                new_dims = dims;
                new_dims.push( newname );
            }

            new_dims = new_dims.join(',');

            url.searchParams.set('dimensions', new_dims);
            // A new grouping starts on the first page.
            url.searchParams.delete('page');
            this.getNewResultSet( url.href );
        }
    },

    /**
     * Group the grid by exactly these dimensions.
     *
     * The list-based sibling of changeDimension(), which swaps ONE name for
     * another: changeDimension reads `dimensions` off the result set's own URL,
     * replaces an entry if it finds the old name and APPENDS if it does not.
     *
     * changeDimension stays, because secondary_dimension_change is a public
     * event and something outside this file may still fire it.
     *
     * @param array dims dimension names, in the order the grid should group by
     */
    setDimensionList : function ( dims ) {

        var url = new URL( this.resultSet.self, window.location.href );

        url.searchParams.set( 'dimensions', dims.join( ',' ) );
        // A new grouping starts on the first page.
        url.searchParams.delete( 'page' );

        this.getNewResultSet( url.href );
    },

    changeConstraints : function (constraints) {

        var url = new URL( this.resultSet.self, window.location.href );

        // set constraints
        url.searchParams.set('constraints', constraints);
        // A new filter starts on the first page.
        url.searchParams.delete('page');

        // fetch new results
        this.getNewResultSet( url.href );

    },

    /**
     * Show this page, at this many rows a page.
     *
     * @param int page           1 is the first
     * @param int resultsPerPage
     */
    changePage : function ( page, resultsPerPage ) {

        var url = new URL( this.resultSet.self, window.location.href );

        url.searchParams.set( 'page', page );

        if ( resultsPerPage ) {
            url.searchParams.set( 'resultsPerPage', resultsPerPage );
        }

        this.getNewResultSet( url.href );
    },

    getOption : function(name) {

        return this.options[name];
    },

    loadFromArray : function(json, view) {

        if (view) {
            this.view = view;
        }

        this.loader(json);

    },

    load : function(url) {
        this.showLoader();
        url = url || this.loadUrl;
        this.getResultSet(url);
    },

    /**
     * Creates a data grid from the result set
     *
     * @param    dom_id    string    the target dom ID for the grid
     * @param    options    obj        grid options
     */
    createGrid : function (dom_id, options) {

        // set defaults for backwards compatability
        dom_id = dom_id || this.dom_id;
        options = options || this.options.grid;

        // make new grid object
        var grid = new OWA.dataGrid( dom_id, options );

        // show grid
        grid.generate(this.resultSet);

        //register dom_id as a listener for data change events
        this.registerDataChangeSubscriber( dom_id );

        // closure
        var that = this;

        // subscribe to grid page events
        jQuery( "#" + dom_id ).on( 'page_forward', function(event) {
            that.getNewResultSet(that.resultSet.next);
        });

        jQuery( "#" + dom_id ).on( 'page_back', function(event) {
            that.getNewResultSet(that.resultSet.previous);
        });

        // subscribe to grid secondary dimension change event
        jQuery( "#" + dom_id ).on( 'secondary_dimension_change', function(event, oldname, newname) {
            that.changeDimension(oldname, newname);
        });

        // The pills speak in whole lists; the event above stays for anything
        // outside this file still firing the one-at-a-time version.
        jQuery( "#" + dom_id ).on( 'dimension_list_change', function(event, dims) {
            that.setDimensionList(dims);
        });

        // subscribe to grid sort column change event
        jQuery( "#" + dom_id ).on( 'sort_column_change', function(event, column, direction) {
            that.changeSort(column, direction);
        });

        // subscribe to constraint_change event
        jQuery( "#" + dom_id ).on( 'constraint_change', function(event, constraints) {
            that.changeConstraints(constraints);
        });

        // Rows per page and Go to.
        jQuery( "#" + dom_id ).on( 'page_change', function(event, page, resultsPerPage) {
            that.changePage(page, resultsPerPage);
        });

        // A card's Show more: the same rows from the first, more of them.
        jQuery( "#" + dom_id ).on( 'show_more', function(event, resultsPerPage) {
            that.changePage(1, resultsPerPage);
        });
    },

    /**
     * Registers a dom_id to publish new result sets to
     */
    registerDataChangeSubscriber : function( dom_id ) {

        this.subscriber_dom_ids.push( dom_id );
    },

    /**
     * Depricated
     */
    refreshGrid : function() {

        return this.createGrid();
    },

    loader : function(data) {

        if (data) {

            this.setResultSet(data);
            this.isLoaded = true;

            if (this.view) {
                var method_name = this.viewMethods[this.view];

                // An unknown view draws nothing rather than throwing: the data
                // is loaded either way, and the queue below still runs.
                if ( method_name && typeof this[ method_name ] === 'function' ) {
                    this[method_name]();
                } else {
                    OWA.debug( 'resultSetExplorer: no view called %s', this.view );
                }
            }

            if (this.asyncQueue.length > 0) {

                for(var i=0;i< this.asyncQueue.length;i++) {

                    this.dynamicFunc(this.asyncQueue[i]);
                }
            }
        }
    },

    dynamicFunc : function (func){
        var args = Array.prototype.slice.call(func, 1);
        this[func[0]].apply(this, args);
    },

    // The spinner is decoration; the status says it in words.
    showLoader: function() {
        jQuery('#'+this.dom_id).append( jQuery( '<div class="loader" role="status"></div>' )
            .append( jQuery( '<img class="loading" alt="">' ).attr( 'src', ( OWA.getSetting('images_url') || OWA.getSetting('baseUrl') + 'public/' ) + 'base/i/loader.gif' ) )
            .append( jQuery( '<span class="owa_srOnly"></span>' ).text( OWA.l( 'Loading' ) ) ) );
    },

    hideLoader: function() {
        jQuery('#'+this.dom_id).find('.loader').remove();
    },

    // fetch the result set from the server
    getResultSet : function(url) {

        var that = this;
        OWA.reportQuery.getJSON(url, '', function (data) {that.hideLoader(); that.loader(data); })
            .fail( function () { that.hideLoader(); that.showLoadError(); } );
    },

    getNewResultSet : function( url ) {

        url = url || this.resultSet.self;

        var that = this;
        OWA.reportQuery.getJSON(url, '', function (data) {that.clearLoadError(); that.setResultSet(data);})
            .fail( function () {

                that.showLoadError();

                // The rows drawn are still the last ones; a control waiting
                // for new ones stops waiting.
                for ( var i = 0; i < that.subscriber_dom_ids.length; i++ ) {
                    jQuery( '#' + that.subscriber_dom_ids[ i ] ).trigger( 'result_set_error' );
                }
            } );
    },

    /**
     * Say the request failed, in place of the spinner that would otherwise
     * stay: a timeout, an error status or a body that is not JSON. Once, and
     * gone again when a later request answers.
     */
    showLoadError : function() {

        var $box = jQuery( '#' + this.dom_id );

        if ( $box.find( '.owa_loadError' ).length ) {

            return;
        }

        $box.append( jQuery( '<div class="owa_loadError" role="alert"></div>' )
            .text( OWA.l( 'This report could not be loaded. Try again in a moment.' ) ) );
    },

    clearLoadError : function() {

        jQuery( '#' + this.dom_id ).find( '.owa_loadError' ).remove();
    },

    setResultSet : function(rs) {

        /*
         * When the numbers were built, for the header's "Data as of" line
         * (OWA.report.showAsOf). Announced rather than handed to a report
         * object, because a widget does not know which page it is on.
         */
        // The REST response wraps the result set in 'data', as unwrapped below.
        var asOf = OWA.util.is_object( rs )
            ? ( rs.hasOwnProperty( 'data' ) && rs.data ? rs.data.asOf : rs.asOf ) : null;

        if ( asOf ) {

            jQuery( document ).trigger( 'owa:resultSetAsOf', [ asOf ] );
        }

        // check to see if resultSet is new
        if ( OWA.util.is_object(rs) && OWA.util.is_object( this.resultSet ) ) {
            // if not new then return. nothing to do.
            if (rs.guid === this.resultSet.guid) {
                OWA.debug('result set has same GUID. no change needed.');
                return;
            } else {
                OWA.debug('result set has new GUID. change needed.');
            }

        }

        // this applies data to a special resultSet object that
        // has some helper methods.
		
		//check needed to handle new REST API response object which puts the resultSet in it's 'data' prop.
        if (rs.hasOwnProperty('data')) {
	    	
	    	this.resultSet = new OWA.resultSet(rs.data);    
	        
        } else {
			
			this.resultSet = new OWA.resultSet(rs);	        
        }
		
        this.applyLinks();

        // notify listeners of new data
        var that = this;

        for (var i = 0; i < that.subscriber_dom_ids.length; i++) {
            OWA.debug('about to trigger data updates.');
            jQuery('#' + that.subscriber_dom_ids[i]).trigger('new_result_set', [that.resultSet]);
        }

        /*
         * ...and once they have all rebuilt, say again which metric is charted.
         *
         * The chart and the metric boxes are separate subscribers that each
         * rebuild themselves from this event, so whichever of them goes second
         * would otherwise wipe out what the first marked. Doing it after the
         * loop means it does not depend on the order they were registered in.
         */
        this.markChartedMetric();
    },

    /**
     * Adds a link template to a column
     *
     * `except` lists values that are not linked: a Next Page Path of (exit) is
     * not a page, so there is no Page Detail for it to open.
     *
     * @public
     */
    addLinkToColumn : function(col_name, link_template, sub_params, except) {

        this.columnLinks = {};
        if (col_name) {
            var item = {};
            item.name = col_name;
            item.template = link_template;
            item.params = sub_params;
            item.except = Array.isArray( except ) ? except : [];

            this.columnLinks[col_name] = item;
            item = '';
        }

        this._columnLinksCount++;
    },

    /**
     * Applies links to result set dimensions where necessary
     * @private
     */
    applyLinks : function() {

        var p = '';

        if (this.resultSet.resultsRows.length > 0) {

            if (this._columnLinksCount > 0) {

                for(var i=0;i<=this.resultSet.resultsRows.length - 1;i++) {

                    for (var y in this.columnLinks) {
                        if (this.columnLinks.hasOwnProperty(y)) {
                            var template = this.columnLinks[y].template;

                            /*
                             * The linked column may not be in this result set.
                             *
                             * A link template is registered once, for a column the report was built
                             * with -- but the reader can change WHICH dimensions the grid groups by,
                             * and swapping one out takes its column with it. A template for a column
                             * that is not there has nothing to apply to.
                             */
                            if ( ! this.resultSet.resultsRows[i][y] ) {
                                continue;
                            }

                            if ( this.columnLinks[y].except.indexOf( this.resultSet.resultsRows[i][y].value ) !== -1 ) {
                                continue;
                            }

                            if (this.resultSet.resultsRows[i][y].name.length > 0) {

                                // A row whose value is null or empty (not set) gets no link,
                                // as row actions do: there is nothing for the link to name.
                                var empty = false;

                                for (var z in this.columnLinks[y].params) {

                                    if (this.columnLinks[y].params.hasOwnProperty(z)) {

                                        var cell  = this.resultSet.resultsRows[i][this.columnLinks[y].params[z]];
                                        var value = cell ? cell.value : null;

                                        if ( value === null || value === undefined || value === '' ) {

                                            empty = true;
                                            break;
                                        }

                                        template = template.replace('%s', OWA.util.urlEncode(value));
                                    }
                                }

                                if ( ! empty ) {

                                    this.resultSet.resultsRows[i][this.columnLinks[y].name].link = template;
                                }
                            }
                        }
                    }
                }
            }
        }
    },

    /**
     * Main method for displaying an area chart
     */
    makeAreaChart : function(series, dom_id) {

        // setup area chart options
        var options = {

        };

        var ac = new OWA.areaChart();
        ac.options.showTitle = this.options.areaChart.showTitle !== false;
        ac.options.fill      = this.options.areaChart.fill !== false;
        dom_id = dom_id || this.dom_id;
        // set the target dom_id chart should appear in
        ac.setDomId( dom_id );
        // generate area chart
        ac.generate(this.resultSet, series, dom_id);

        /*
         * Kept, not discarded.
         *
         * The chart owns state now -- which series the reader has brought
         * forward from the legend -- and a chart that state cannot be read from
         * can only be checked by looking at it. It is also what a later caller
         * would need to redraw one without rebuilding it.
         */
        this.areaChart = ac;

        /*
         * ...and the chart knows who to ask for data.
         *
         * The granularity control rewrites the result-set URL and refetches,
         * and fetching belongs to the explorer. Without this the chart would
         * have to own a second copy of that, or the control could not exist.
         */
        ac.explorer = this;

        // Now that it can, draw it -- generate() ran before this was set.
        ac.drawGranularityControl( dom_id );
        ac.drawTitle( dom_id );

        // Rows a linked grid handed over before the chart existed.
        if ( this.plotGridRows ) {

            ac.plotRows( this.plotGridRows.dims, this.plotGridRows.rows, this.plotGridRows.label );
        }

        //register dom_id as a listener for data change events
        this.registerDataChangeSubscriber( dom_id );
    },

    makeShareChart : function ( resultSet, dom_id, options ) {

        var chart = new OWA.shareChart();

        dom_id = dom_id || this.dom_id;

        chart.generate( resultSet || this.resultSet, dom_id, options || this.options.shareChart );

        this.registerDataChangeSubscriber( dom_id );
    },
    

    // moved to resultSet
    getSeries : function(value_name, value_name2, filter) {

        if (this.resultSet.resultsRows.length > 0) {

            var series = [];
            //create data array
            for(var i=0;i<=this.resultSet.resultsRows.length -1;i++) {

                if (filter) {
                    var check = filter(this.resultSet.resultsRows[i]);
                    if (!check) {
                        continue;
                    }
                }

                var item = '';
                if (value_name2) {
                    item =[this.resultSet.resultsRows[i][value_name].value, this.resultSet.resultsRows[i][value_name2].value];
                } else {
                    item = this.resultSet.resultsRows[i][value_name].value;

                }

                series.push(item);
            }

            return series;
        }
    },
    
    makeMetricBoxes : function(dom_id, label, metrics, filter) {

        var kpi = new OWA.kpiBox();

        if ( ! dom_id ) {
            dom_id = this.dom_id;
        }

        var options = {};

        if ( label ) {
            options.label = label;
        }

        if ( metrics ) {

            options.metrics = metrics;
        }

        if ( filter ) {
            options.filter = filter;
        }

        if ( this.options.metricBoxes.width ) {
            options.width = this.options.metricBoxes.width;
        }

        if ( this.options.metricBoxes.minWidth ) {
            options.minWidth = this.options.metricBoxes.minWidth;
        }

        /*
         * No sparkline in a box that sits under a chart.
         *
         * The chart above already draws the shape over time, so a thumbnail of
         * it inside every box says the same thing again -- and these boxes are
         * the control for choosing which metric that chart draws, which reads
         * better as a row of numbers than as a row of small graphs.
         *
         * INFERRED from whether this explorer has a chart, rather than declared
         * by each caller: makeAreaChart is queued before makeMetricBoxes in all
         * five places that draw both, so by now the answer is knowable and no
         * template has to repeat it. `sparklines` overrides, either way.
         */
        options.showSparklines = ( this.options.metricBoxes.sparklines === null
            || this.options.metricBoxes.sparklines === undefined )
            ? ! this.areaChart
            : !! this.options.metricBoxes.sparklines;

        kpi.generate(this.resultSet, dom_id, options);

        //register dom_id as a listener for data change events
        this.registerDataChangeSubscriber( dom_id );

        // The boxes are a way to choose what the chart above them draws.
        this.bindMetricBoxes( dom_id );
    },

    /**
     * Clicking a metric box charts that metric.
     *
     * The boxes under a trend ARE the metrics the widget measures, and the
     * chart draws one of them -- so they are already the list of what it could
     * draw instead, and a separate picker beside them would be a second copy of
     * the same list.
     *
     * DELEGATED, and bound once. Both the boxes and the chart rebuild
     * themselves whenever a new result set arrives -- a granularity change is
     * one -- so a handler on the boxes would be thrown away with them.
     *
     * @param string dom_id the element the boxes were rendered into
     */
    bindMetricBoxes : function ( dom_id ) {

        var that = this;

        this.metricBoxesDomId = dom_id;

        jQuery( '#' + dom_id )
            .off( 'click.owaChartMetric' )
            .on( 'click.owaChartMetric', '.owa_metricInfobox', function ( e ) {

                // A box's name opens its description, nothing more.
                if ( ! that.areaChart || jQuery( e.target ).closest( '.owa_metricDescribed, .owa_metricInfoPop' ).length ) {

                    return;
                }

                var metric = jQuery( this ).attr( 'data-metric' );

                if ( that.areaChart.changeMetric( metric ) ) {

                    that.markChartedMetric();

                    // A grid whose rows the chart draws sorts by it too (linkTrendToGrid).
                    if ( that.onChartMetric ) {

                        that.onChartMetric( metric );
                    }
                }
            } );

        this.markChartedMetric();
    },

    /**
     * Say on the boxes which metric the chart is drawing.
     *
     * Interactive only when there is more than one to choose between: one box
     * that can only re-select itself is a control that does nothing, and
     * styling it as clickable would promise otherwise.
     */
    markChartedMetric : function () {

        if ( ! this.metricBoxesDomId || ! this.areaChart ) {

            return;
        }

        var $boxes = jQuery( '#' + this.metricBoxesDomId + ' .owa_metricInfobox' );
        var charted = this.areaChart.chartedMetric();

        $boxes.each( function () {

            jQuery( this ).toggleClass( 'owa_metricInfoboxCharted',
                jQuery( this ).attr( 'data-metric' ) === charted );
        } );

        jQuery( '#' + this.metricBoxesDomId )
            .toggleClass( 'owa_metricBoxesSelectable', $boxes.length > 1 );
    }
    
};

/**
 * The grid of a result set's rows, drawn as a table.
 *
 *   - a bar above it: the Filter button and a chip per filter, then rows per
 *     page, Go to, and the pager
 *   - the dimension columns' headings are pickers: choose another dimension in
 *     its place, remove it (not the first), or add one beside it
 *   - the metric columns' headings sort; a metric with a description shows it
 *     as the heading's tooltip
 *   - a Total row first, from the result set's aggregates, and on each row a
 *     count's share of that total
 *
 * A card (`compact`) has no pager: a Show more bar under its rows asks for
 * the same rows again with more of them (showMore()).
 *
 * Every change is published as an event on the grid's element, and the
 * explorer that owns the grid refetches (createGrid() binds them):
 *
 *   page_forward, page_back
 *   page_change           (page, resultsPerPage)
 *   show_more             (resultsPerPage)
 *   dimension_list_change (dims)
 *   sort_column_change    (column, 'asc'|'desc')
 *   constraint_change     (the constraints string)
 *
 * The rows are built from the result set and nothing else, so a refetch
 * redraws the whole grid rather than patching it.
 *
 * @param    target_dom_id    string    dom id where the control should be created.
 * @param     options            obj        config object
 */

OWA.dataGrid = function(target_dom_id, options) {

    this.dom_id = target_dom_id;
    this.options = jQuery.extend( {
        showRowNumbers: true,
        compact: false,
        excludeColumns: [],
        columnFormatters: {},
        showExplorerControls: true,
        ownConstraints: ''
    }, options || {} );
    this.init = false;
    this.resultSet = null;
    this.popover = null;

    // A card's Show more: how many rows each press adds (its first page
    // size), and whether a press is waiting for its rows.
    this.moreStep = 0;
    this.moreWaiting = false;
    this.moreExpanded = false;
};

/** What Rows per page offers. A result set's own size is added when it is not one of them. */
OWA.dataGrid.PAGE_SIZES = [ 10, 25, 50, 100 ];

/**
 * The most rows one request returns: ReportQueryRunner::MAX_RESULTS_PER_PAGE, which
 * config_dom.php puts in OWA.config. A card's Show more stops there.
 */
OWA.dataGrid.maxRows = function () {

    return parseInt( OWA.getSetting( 'max_results_per_page' ), 10 ) || 1000;
};

/*
 * How many dimensions the headings let you choose between.
 *
 * Not a data limit -- the grid will group by more, and some shipped widgets
 * do. A grid already grouped by more (Latest Visits groups by seven) is
 * something the report author did on purpose, and a two-slot control over it
 * could only take dimensions away, so its headings are plain.
 */
OWA.dataGrid.MAX_DIMENSIONS = 2;

/*
 * The metric kinds whose rows are each a share of the total. A ratio or an
 * average is not: two rows' bounce rates do not add up to the site's.
 */
OWA.dataGrid.SHARE_TYPES = [ 'count', 'distinct_count', 'sum' ];

/**
 * Mark a grid's scroll frame with the sides its table runs past: has-more-left
 * and has-more-right, which owa.grid.css draws as a shadow on that edge. The
 * left shadow starts where the sticky first column ends, read into
 * --owa-grid-lead.
 */
OWA.dataGrid.scrollCue = function ( frame ) {

    var box = frame && frame.querySelector( '.owa_gridScroll' );

    if ( ! box ) {
        return;
    }

    var over = box.scrollWidth - box.clientWidth;
    var at   = Math.abs( box.scrollLeft );
    var lead = box.querySelector( 'thead .owa_gridLead' );
    var stuck = lead && window.getComputedStyle( lead ).position === 'sticky' ? lead.offsetWidth : 0;

    frame.classList.toggle( 'has-more-left', over > 1 && at > 1 );
    frame.classList.toggle( 'has-more-right', over > 1 && at < over - 1 );
    frame.style.setProperty( '--owa-grid-lead', stuck + 'px' );
};

/*
 * The filter conditions, as the server parses them: the keys of
 * ResultSetManager::CONSTRAINT_OPERATORS, which config_dom.php puts in
 * OWA.config. The first operator in this order found in a clause is the one it
 * means, so a value may contain any operator that comes later.
 *
 * Read when a clause is parsed, not when this file loads: the bundle is on the
 * page before OWA.config is filled in.
 */
OWA.dataGrid.operators = function () {

    return OWA.getSetting( 'constraint_operators' ) || [];
};

/*
 * "(not set)" is the label for an empty value, and the server reads
 * `==(not set)` and `!=(not set)` as "is empty" and "has a value". Each key is
 * the whole tail of a clause.
 *
 * The labels in this table, OPERATOR_PHRASES and CONDITIONS are catalogued
 * from here (Strings::LABEL_TABLES) and shown through OWA.translate().
 */
OWA.dataGrid.EMPTY_TESTS = { '!=(not set)': 'has a value', '==(not set)': 'is not set' };

/*
 * How a filter reads on its chip: shorter than the server's meanings ("at
 * least", not "is at least"), so kept here. One per server operator; a chip for
 * an operator with none shows the operator itself.
 */
OWA.dataGrid.OPERATOR_PHRASES = {
    '==': 'is',
    '!=': 'is not',
    '>=': 'at least',
    '<=': 'at most',
    '>':  'greater than',
    '<':  'less than',
    '=~': 'matches',
    '!~': 'does not match',
    '=@': 'contains',
    '!@': 'does not contain'
};

/**
 * A filter in words, as its chip reads: "Medium is referral", "Visit Start
 * has a value". labelOf, when given, names the dimension; fieldOf, when given,
 * finds its chooser field, for words that depend on its type ("Date before
 * 20261101", "Outbound Click is Yes"). The report editor's pills read the same
 * (OWA.filterPills.words()).
 */
OWA.dataGrid.filterWords = function ( c, labelOf, fieldOf ) {

    return OWA.dataGrid.filterSentence( c, labelOf, fieldOf )
        .join( OWA.dataGrid.shownValue( c.value, fieldOf ? fieldOf( c.name ) : null ) );
};

/**
 * filterWords() as the parts either side of the value, for a caller that sets
 * the value apart: "%1$s %2$s %3$s" (field, condition, value), or "%1$s %2$s"
 * for an empty test or no value, in one part.
 */
OWA.dataGrid.filterSentence = function ( c, labelOf, fieldOf ) {

    var field = fieldOf ? fieldOf( c.name ) : null;
    var value = c.value === undefined || c.value === null ? '' : String( c.value );

    var form = value !== '' && ! OWA.dataGrid.EMPTY_TESTS.hasOwnProperty( c.operator )
        ? OWA.l( '%1$s %2$s %3$s', 'filter chip: field, condition, value' )
        : OWA.l( '%1$s %2$s', 'filter chip: field, condition' );

    var label  = labelOf ? labelOf( c.name ) : c.name;
    var phrase = OWA.dataGrid.phrase( c.operator, field );

    // The value goes where the sentence puts %3$s, after the rest is filled.
    return form.split( '%3$s' ).map( function ( part ) {
        return OWA.util.sprintf( part, label, phrase );
    } );
};

/**
 * A <label> holding a control where its sentence puts %s, so a translation
 * can put the words before the control, after it, or both.
 *
 * @param  string text     e.g. "Rows per page %s"
 * @param  jQuery $control
 * @return jQuery
 */
OWA.dataGrid.labelled = function ( text, $control ) {

    var parts  = String( text ).split( '%s' );
    var before = parts.shift();
    var after  = parts.join( '%s' );
    var $label = jQuery( '<label></label>' );

    if ( before !== '' ) {
        $label.append( document.createTextNode( before ) );
    }

    $label.append( $control );

    if ( after !== '' ) {
        $label.append( document.createTextNode( after ) );
    }

    return $label;
};

/**
 * A menu's arrow keys: Down and Up move focus to the next and previous item,
 * wrapping at the ends; Home and End to the first and last. Escape is the
 * popover's (openPopover()). Answers whether the key was one of these.
 *
 * @param  jQuery $items the menu's items, in order
 * @param  Event  e      the keydown
 * @return bool
 */
OWA.dataGrid.menuKey = function ( $items, e ) {

    var n = $items.length;

    if ( ! n ) {
        return false;
    }

    var at = $items.index( document.activeElement );
    var next;

    switch ( e.key ) {
        case 'ArrowDown': next = at < 0 ? 0 : ( at + 1 ) % n; break;
        case 'ArrowUp':   next = at < 0 ? n - 1 : ( at - 1 + n ) % n; break;
        case 'Home':      next = 0; break;
        case 'End':       next = n - 1; break;
        default:          return false;
    }

    e.preventDefault();
    $items.eq( next ).trigger( 'focus' );

    return true;
};

/**
 * What a filter form offers (the grid's Filter, the filter pills), by the kind
 * of value the field takes (valueKind()). A Yes/No column is never empty, so
 * it has no empty tests.
 */
OWA.dataGrid.CONDITIONS = {
    text: [
        [ '=@', 'Contains' ],
        [ '==', 'Is' ],
        [ '!=', 'Is not' ],
        [ '!=(not set)', 'Has a value' ],
        [ '==(not set)', 'Is not set' ]
    ],
    number: [
        [ '==', 'Is' ],
        [ '!=', 'Is not' ],
        [ '>', 'Greater than' ],
        [ '<', 'Less than' ]
    ],
    date: [
        [ '==', 'Is' ],
        [ '<', 'Before' ],
        [ '>', 'After' ]
    ],
    boolean: [
        [ '==', 'Is' ]
    ],
    metric: [
        [ '>', 'Greater than' ],
        [ '<', 'Less than' ],
        [ '==', 'Equals' ]
    ]
};

/** How a chip words a comparison of dates. */
OWA.dataGrid.DATE_PHRASES = { '<': 'before', '>': 'after' };

/**
 * The kind of value a field takes, which decides its conditions and its value
 * box: 'metric', 'boolean', 'number', 'date' or 'text'. field is a chooser
 * field ({kind, type}); none is text.
 */
OWA.dataGrid.valueKind = function ( field ) {

    if ( ! field ) {
        return 'text';
    }

    if ( field.kind === 'metric' ) {
        return 'metric';
    }

    switch ( field.type ) {
        case 'boolean':
            return 'boolean';
        case 'integer':
        case 'decimal':
            return 'number';
        case 'yyyymmdd':
        case 'yyyymm':
        case 'yyyymmddhh':
        case 'datetime':
            return 'date';
    }

    return 'text';
};

/** The [operator, label] pairs a form offers for field. */
OWA.dataGrid.conditionsFor = function ( field ) {

    return OWA.dataGrid.CONDITIONS[ OWA.dataGrid.valueKind( field ) ];
};

/** An operator in words, translated, as a chip reads it for field. */
OWA.dataGrid.phrase = function ( operator, field ) {

    var phrase = OWA.dataGrid.EMPTY_TESTS[ operator ]
              || ( OWA.dataGrid.valueKind( field ) === 'date' && OWA.dataGrid.DATE_PHRASES[ operator ] )
              || OWA.dataGrid.OPERATOR_PHRASES[ operator ];

    return phrase ? OWA.translate( phrase ) : operator;
};

/** A stored value as a chip shows it: a Yes/No field's in words. */
OWA.dataGrid.shownValue = function ( value, field ) {

    if ( OWA.dataGrid.valueKind( field ) === 'boolean' ) {

        if ( /^(1|true|yes)$/i.test( value ) ) {
            return OWA.l( 'Yes' );
        }

        if ( /^(0|false|no)$/i.test( value ) ) {
            return OWA.l( 'No' );
        }
    }

    return value;
};

/**
 * The value box for field, as {$el, get, set, on}: Yes and No for a Yes/No
 * field, a date or month picker for a date or month, a number box for a number
 * or a metric, else text. get() returns the value as it is stored (a date as
 * yyyymmdd, Yes or No), set() takes it so.
 */
OWA.dataGrid.valueInput = function ( field, id ) {

    var type = field ? field.type : '';
    var kind = OWA.dataGrid.valueKind( field );

    if ( kind === 'boolean' ) {

        var $group = jQuery( '<span class="owa_filterYesNo" role="radiogroup"></span>' )
            .attr( { id: id, 'aria-label': OWA.l( 'Value' ) } );

        [ [ 'Yes', OWA.l( 'Yes' ) ], [ 'No', OWA.l( 'No' ) ] ].forEach( function ( v, i ) {
            $group.append( jQuery( '<label class="owa_filterYesNoOption"></label>' )
                .append( jQuery( '<input type="radio">' ).attr( { name: id + '-yesno', value: v[0] } ).prop( 'checked', i === 0 ) )
                .append( jQuery( '<span></span>' ).text( v[1] ) ) );
        } );

        return {
            $el: $group,
            get: function () { return $group.find( 'input:checked' ).val() || 'Yes'; },
            set: function ( v ) { $group.find( 'input[value="' + ( /^(0|false|no)$/i.test( v || '' ) ? 'No' : 'Yes' ) + '"]' ).prop( 'checked', true ); },
            on: function ( fn ) { $group.on( 'change', fn ); }
        };
    }

    var html = kind === 'number' || kind === 'metric' ? 'number'
        : type === 'yyyymmdd' ? 'date'
        : type === 'yyyymm' ? 'month'
        : 'text';

    var $input = jQuery( '<input autocomplete="off">' ).attr( { type: html, id: id } );

    if ( html === 'number' ) {
        $input.attr( 'step', 'any' );
    }

    return {
        $el: $input,
        get: function () {
            var v = jQuery.trim( String( $input.val() || '' ) );
            return html === 'date' || html === 'month' ? v.replace( /-/g, '' ) : v;
        },
        set: function ( v ) {
            v = String( v || '' );
            if ( html === 'date' && /^\d{8}$/.test( v ) ) {
                v = v.slice( 0, 4 ) + '-' + v.slice( 4, 6 ) + '-' + v.slice( 6 );
            } else if ( html === 'month' && /^\d{6}$/.test( v ) ) {
                v = v.slice( 0, 4 ) + '-' + v.slice( 4 );
            }
            $input.val( v );
        },
        on: function ( fn ) { $input.on( 'input change', fn ); }
    };
};

/**
 * One clause of a constraints string as {name, operator, value}, or null when
 * it has no operator after its first character.
 *
 * Split where the server splits it: at the first operator, in the server's
 * order, found in the clause. An empty test keeps "(not set)" in its
 * operator, so writing the clause back gives the same string. The report
 * grid's chips and the filter pills both read clauses with this.
 *
 * @param  string clause e.g. "pagePath=@/blog/"
 * @return object|null
 */
OWA.dataGrid.parseClause = function ( clause ) {

    var operators = OWA.dataGrid.operators();

    clause = String( clause );

    for ( var i = 0; i < operators.length; i++ ) {

        var op = operators[ i ];
        var at = clause.indexOf( op );

        if ( at > 0 ) {

            var value = clause.slice( at + op.length );

            if ( OWA.dataGrid.EMPTY_TESTS.hasOwnProperty( op + value ) ) {
                op    = op + value;
                value = '';
            }

            return { name: clause.slice( 0, at ), operator: op, value: OWA.dataGrid.readConstraintValue( value ) };
        }
    }

    return null;
};

/**
 * A constraints string as a list of {name, operator, value}, a clause each
 * (parseClause()); a clause with no operator is left out.
 *
 * @param  string str  e.g. "pagePath=@/blog/,pageViews>50"
 * @return array
 */
OWA.dataGrid.parseConstraints = function ( str ) {

    return String( str || '' ).split( ',' )
        .map( function ( clause ) { return OWA.dataGrid.parseClause( clause ); } )
        .filter( Boolean );
};

/**
 * What an empty widget says.
 *
 * "No data matches these filters" only when the READER filtered: a filter
 * of the report's, or one added from the grid. A widget's own constraints
 * are part of what it measures -- Top Referrers is sessions whose medium is
 * referral -- and a reader who set no filter was told one had emptied it.
 *
 * @param rs  the result set, whose `self` URL carries every constraint
 * @param own the widget's own constraints string, as its definition gave them
 */
OWA.dataGrid.emptyText = function ( rs, own ) {

    var mine = {};

    OWA.dataGrid.parseConstraints( own ).forEach( function ( c ) {
        mine[ OWA.dataGrid.formatConstraints( [ c ] ) ] = true;
    } );

    var asked = rs && rs.self
        ? OWA.dataGrid.parseConstraints( new URL( rs.self, window.location.href ).searchParams.get( 'constraints' ) )
        : [];

    var readers = asked.filter( function ( c ) {
        return ! mine[ OWA.dataGrid.formatConstraints( [ c ] ) ];
    } );

    return readers.length
        ? OWA.l( 'No data matches these filters.' )
        : OWA.l( 'No data for this period.' );
};

/** The list parseConstraints() returns, as a constraints string. */
OWA.dataGrid.formatConstraints = function ( list ) {

    return ( list || [] ).map( function ( c ) {
        return c.name + c.operator + OWA.dataGrid.constraintValue( c.value || '' );
    } ).join( ',' );
};

/**
 * A value as a constraints string holds it: each % as %25 and each comma as
 * %2C, so a comma in a value does not end its clause
 * (ResultSetManager::constraintValue()).
 */
OWA.dataGrid.constraintValue = function ( value ) {

    return String( value ).replace( /%/g, '%25' ).replace( /,/g, '%2C' );
};

/** A constraint's value with constraintValue()'s escapes read back; any other % is its own. */
OWA.dataGrid.readConstraintValue = function ( value ) {

    return String( value ).replace( /%(25|2C)/gi, function ( m, hex ) {
        return hex === '25' ? '%' : ',';
    } );
};

/**
 * Which rows a page shows, and of how many.
 *
 * The server counts the rows apart from the page, up to ten pages past it
 * (totalRows, ResultSetManager::countPages()); totalCapped says the count
 * stopped there, and the total is a lower bound. A result set without a count
 * -- one not paged -- is as many as it holds.
 *
 * @return object {start, end, total, more}
 */
OWA.dataGrid.range = function ( rs ) {

    var per      = parseInt( rs.resultsPerPage, 10 ) || 0;
    var page     = parseInt( rs.page, 10 ) || 1;
    var returned = parseInt( rs.resultsReturned, 10 ) || 0;
    var offset   = per * ( page - 1 );
    var counted  = rs.totalRows !== undefined && rs.totalRows !== null;

    return {
        start: returned ? offset + 1 : 0,
        end:   offset + returned,
        total: counted ? parseInt( rs.totalRows, 10 ) || 0 : offset + returned,
        more:  counted && !! rs.totalCapped
    };
};

/**
 * A compared cell's change, on a line of its own under the value: up or down
 * and by how much, with the comparison's own value and dates as its title.
 */
OWA.dataGrid.changeEl = function ( cell, compare ) {

    var d = describeChange( cell, compare );

    return jQuery( '<span class="owa_gridChange" data-ui="grid-change"></span>' ).addClass( d.cls ).attr( 'title', d.title ).text( d.text );
};

/**
 * A row's share of the total, "16.5%", or '' when there is none to give.
 */
OWA.dataGrid.share = function ( value, total ) {

    var v = parseFloat( value );
    var t = parseFloat( total );

    if ( isNaN( v ) || isNaN( t ) || t <= 0 ) {
        return '';
    }

    return OWA.util.formatPercent( Math.round( v / t * 1000 ) / 1000, 1 );
};

/*
 * The formatters a report can name for a column (a definition's `formatters`).
 *
 * Named, not supplied: the definition never carries a function, which is the
 * gate on it ever being user-authored. Each is given the cell
 * ({value, formatted_value, ...}), {colModel: {realColName}} and the row, and
 * returns the cell's HTML.
 *
 * The cell's HTML is markup, so anything interpolated into it is escaped. The
 * last two keep a local esc(): their tests pull the formatter's source out and
 * eval() it on its own, where the global OWA does not exist.
 */
OWA.dataGrid.formatters = {

    // A dimension with a link.
    urlFormatter : function(cellvalue, options, rowdata) {
        var name = options.colModel.realColName;

        if ( rowdata[name].link && rowdata[name].link.length > 0 ) {
            return '<a href="' + OWA.util.escapeHtml( rowdata[name].link ) + '">'
                 + OWA.util.escapeHtml( cellvalue.formatted_value )
                 + '</a>';
        }

        // A row its link's except left out: the value, unlinked.
        return OWA.util.escapeHtml( cellvalue.formatted_value );
    },

    useServerFormatter : function(cellvalue, options, rowdata) {
        var name = options.colModel.realColName;
        return OWA.util.escapeHtml( rowdata[name].formatted_value );
    },

    /*
     * The attribution history stored on a session: a JSON array of
     * {md, sr, cn, ad, at, st}, oldest first. Every one of these six values
     * arrives from a URL parameter on a tracked page.
     */
    attributionList : function(cellvalue) {

        // Cells arrive as {value, formatted_value}; the JSON is in .value.
        var raw = ( cellvalue && typeof cellvalue === 'object' && ! Array.isArray( cellvalue ) )
                ? cellvalue.value
                : cellvalue;

        if ( ! raw ) {
            return OWA.util.escapeHtml( OWA.l( '(none)' ) );
        }

        var list = raw;

        if ( typeof list === 'string' ) {
            try {
                list = JSON.parse( list );
            } catch ( e ) {
                return OWA.util.escapeHtml( OWA.l( '(none)' ) );
            }
        }

        if ( ! Array.isArray( list ) || ! list.length ) {
            return OWA.util.escapeHtml( OWA.l( '(none)' ) );
        }

        var esc = OWA.util.escapeHtml;

        var fields = [
            [ 'md', OWA.l( 'Medium' ) ], [ 'sr', OWA.l( 'Source' ) ], [ 'cn', OWA.l( 'Campaign' ) ],
            [ 'ad', OWA.l( 'Ad' ) ], [ 'at', OWA.l( 'Ad Type' ) ], [ 'st', OWA.l( 'Search Terms' ) ]
        ];

        return list.map( function( item, i ) {

            var parts = fields
                .filter( function( f ) { return item && item[ f[0] ]; } )
                .map( function( f ) {
                    return '<i>' + esc( OWA.util.sprintf( OWA.l( '%s:', 'a label before its value' ), f[1] ) ) + '</i> ' + esc( item[ f[0] ] );
                } );

            return '<b>' + esc( OWA.util.sprintf( OWA.l( 'Attribution %d:' ), i + 1 ) ) + '</b><br>'
                 + parts.join( ' -&gt; ' ) + '<br>';
        } ).join( '' );
    },

    /*
     * A link that opens a page in an overlay session. The cell carries only
     * DATA -- {url, overlay or launch, width, height, label} -- and this
     * builds the anchor, with the viewport it was recorded in as data
     * attributes. With `launch`, the link is that launcher on OWA's own
     * origin, which mints the overlay's token when the link is followed and
     * opens `url`; with `overlay`, the link is `url` with the overlay's
     * parameters on the fragment. No `url`, no link.
     */
    overlayLink : function( cellvalue ) {

        var data = ( cellvalue && typeof cellvalue === 'object' && ! Array.isArray( cellvalue ) )
                 ? cellvalue.value
                 : cellvalue;

        if ( typeof data === 'string' ) {
            try {
                data = JSON.parse( data );
            } catch ( e ) {
                return '';
            }
        }

        // A web page only: the URL is what a beacon claimed. One with a
        // backslash or a control character opens a host other than the one
        // the server checked (ProfileDomains::originOf()).
        var webPage = function ( url ) {
            return /^https?:\/\//i.test( String( url ) ) && ! /[\\\u0000-\u001f\u007f]/.test( String( url ) );
        };

        if ( ! data || ! data.url || ! webPage( data.url )
             || ( data.launch ? ! webPage( data.launch ) : ! data.overlay ) ) {
            return '';
        }

        var esc = OWA.util.escapeHtml;
        var href = data.launch ? String( data.launch ) : data.url + '#owa_overlay.' + data.overlay;

        return '<a class="owa_overlayLink" href="' + esc( href )
             + '" data-width="' + esc( parseInt( data.width, 10 ) || 0 )
             + '" data-height="' + esc( parseInt( data.height, 10 ) || 0 )
             + '">' + esc( data.label || OWA.l( 'Open' ) ) + '</a>';
    }
};

/**
 * A row's value for a dimension, as a row action passes it on.
 *
 * pagePath is read off pagePathPlusQuery when that is what the row has: the
 * path is the part before its first '?'. Everything else is the row's own.
 */
OWA.dataGrid.rowValue = function ( row, name ) {

    var cell = row[ name ];

    if ( cell && cell.value !== null && cell.value !== undefined && cell.value !== '' ) {
        return String( cell.value );
    }

    if ( name === 'pagePath' && row.pagePathPlusQuery && row.pagePathPlusQuery.value ) {
        return String( row.pagePathPlusQuery.value ).split( '?' )[ 0 ];
    }

    return '';
};

OWA.dataGrid.prototype = {

    generate : function( resultSet ) {

        if ( this.init !== true ) {

            this.subscribeToDataUpdates();
            this.init = true;
        }

        this.resultSet = resultSet;
        this.render( resultSet );
    },

    // listens for changes to parent resultSet object
    subscribeToDataUpdates : function() {

        var that = this;

        jQuery( '#' + that.dom_id ).on( 'new_result_set', function( event, resultSet ) {
            that.generate( resultSet );
        } );

        // A requery that failed leaves these rows; Show more can be pressed again.
        jQuery( '#' + that.dom_id ).on( 'result_set_error', function () {
            that.moreDone();
        } );
    },

    /** Publish a change for the explorer to refetch with. */
    emit : function ( name, args ) {

        this.closePopover();
        jQuery( '#' + this.dom_id ).trigger( name, args || [] );
    },

    render : function ( rs ) {

        var $root = jQuery( '#' + this.dom_id );
        var $grid = $root.children( '.owa_grid' );

        if ( ! $grid.length ) {
            $grid = jQuery( '<div class="owa_grid" data-ui="grid"></div>' ).appendTo( $root );
        }

        this.closePopover();
        $grid.empty();

        var rows = rs.resultsRows || [];
        var $bar = this.controls( rs );

        if ( $bar ) {
            $grid.append( $bar );
        }

        if ( this.options.compact ) {
            $grid.append( this.cardSummary( rs ) );
        }

        if ( ! rows.length ) {

            $grid.append( jQuery( '<p class="owa_gridEmpty" data-ui="grid-empty"></p>' )
                .text( OWA.dataGrid.emptyText( rs, this.options.ownConstraints ) ) );

            return;
        }

        var $table = jQuery( '<table class="owa_gridTable"></table>' )
            .toggleClass( 'is-compact', !! this.options.compact )
            .append( this.head( rs ) )
            .append( this.body( rs ) );

        var $frame = jQuery( '<div class="owa_gridScrollFrame" data-ui="grid-scroll"></div>' )
            .append( jQuery( '<div class="owa_gridScroll"></div>' ).append( $table ) );

        $grid.append( $frame );
        this.watchScroll( $frame );

        if ( this.options.compact ) {

            $grid.addClass( 'is-card' );
            this.showMore( rs, $grid );
        }
    },

    /**
     * A card's summary, above its rows: what it counts, and the total.
     *
     * "Sessions by Session Source, where Session Medium is referral": the
     * card's metric, what its rows are, and its own filters (the report's
     * are on the report). A metric's own condition is not one of them: the
     * server adds it to the query (ResultSetManager::sharedMetricCondition()),
     * nobody asked for it, so it is not said. Then the metric's total over every row, not only
     * the ones shown, with its change when the report is compared.
     *
     * Empty when the result set has no total for the metric.
     */
    cardSummary : function ( rs ) {

        var query   = rs.self ? new URL( rs.self, window.location.href ).searchParams : null;
        var param   = function ( name ) {
            return query ? String( query.get( name ) || '' ) : '';
        };
        var metric  = jQuery.trim( param( 'metrics' ).split( ',' )[0] || '' );
        var dims    = param( 'dimensions' ).split( ',' ).map( jQuery.trim ).filter( Boolean );
        var agg     = metric && rs.aggregates ? rs.aggregates[ metric ] : null;
        var that    = this;
        var labelOf = function ( name ) { return that.labelOf( rs, name ); };

        if ( ! agg ) {
            return jQuery();
        }

        var what = dims.length
            ? OWA.util.sprintf( OWA.l( '%1$s by %2$s', 'a card: its metric by its dimension' ),
                labelOf( metric ), labelOf( dims[0] ) )
            : labelOf( metric );

        var filters = OWA.dataGrid.parseConstraints( this.options.ownConstraints || '' ).map( function ( c ) {
            return OWA.dataGrid.filterWords( c, labelOf, function ( name ) { return that.fieldOf( rs, name ); } );
        } );

        if ( filters.length ) {

            what = OWA.util.sprintf( OWA.l( '%1$s, where %2$s', 'a card: what it counts, then its filters' ),
                what, filters.join( OWA.l( ' and ', 'between two filters' ) ) );
        }

        var $total = jQuery( '<p class="owa_cardTotal" data-ui="card-total"></p>' )
            .append( jQuery( '<span class="owa_cardTotalNumber"></span>' ).text( OWA.util.metricText( agg ) ) );

        if ( rs.compare && agg.hasOwnProperty( 'compare_value' ) ) {
            $total.append( OWA.dataGrid.changeEl( agg, rs.compare ) );
        }

        return jQuery( '<div class="owa_cardSummary" data-ui="card-summary"></div>' )
            .append( jQuery( '<p class="owa_cardExplain" data-ui="card-explain"></p>' ).text( what ) )
            .append( $total );
    },

    /**
     * The columns, from the first row: dimensions first, then metrics, each in
     * the order the result set has them, without the excluded ones.
     */
    columns : function ( rs ) {

        var rows     = rs.resultsRows || [];
        var first    = rows[ 0 ] || {};
        var excluded = this.options.excludeColumns || [];
        var dims     = [];
        var metrics  = [];

        for ( var name in first ) {

            if ( ! first.hasOwnProperty( name ) || excluded.indexOf( name ) !== -1 ) {
                continue;
            }

            var cell = first[ name ] || {};
            var col  = {
                name:  name,
                label: cell.label || name,
                kind:  cell.result_type === 'dimension' ? 'dimension' : 'metric',

                // Linked if ANY row is: a link's except leaves some rows without
                // one, and the first may be among them -- (exit) leads Next Pages.
                link:  rows.some( function ( r ) { return !! ( r[ name ] && r[ name ].link ); } )
            };

            ( col.kind === 'dimension' ? dims : metrics ).push( col );
        }

        return dims.concat( metrics );
    },

    /** What the grid is grouped by, from its own URL, split into the shown and the excluded. */
    dimensionLists : function ( rs ) {

        var all      = this.getDimensions( rs ).filter( Boolean );
        var excluded = this.options.excludeColumns || [];

        return {
            shown:  all.filter( function ( n ) { return excluded.indexOf( n ) === -1; } ),
            hidden: all.filter( function ( n ) { return excluded.indexOf( n ) !== -1; } )
        };
    },

    rowNumbers : function () {

        return !! this.options.showRowNumbers && ! this.options.compact;
    },

    /** Whether the dimension headings are pickers. */
    dimensionsEditable : function ( rs ) {

        return this.options.showExplorerControls !== false
            && !! rs.self
            && this.dimensionLists( rs ).shown.length <= OWA.dataGrid.MAX_DIMENSIONS;
    },

    constraints : function ( rs ) {

        if ( ! rs.self ) {
            return [];
        }

        return OWA.dataGrid.parseConstraints(
            new URL( rs.self, window.location.href ).searchParams.get( 'constraints' ) );
    },

    /** {name: {label, description, metric_type}} for every metric the result set relates. */
    metricInfo : function ( rs ) {

        var info = {};

        jQuery.each( rs.relatedMetrics || {}, function ( group, list ) {
            jQuery.each( list || [], function ( i, m ) {
                if ( m && m.name ) {
                    info[ m.name ] = m;
                }
            } );
        } );

        return info;
    },

    /** The fields a result set can be filtered or grouped on, as the chooser takes them. */
    fields : function ( rs ) {

        return OWA.fieldChooser.fromGroups( 'dimension', rs.relatedDimensions )
            .concat( OWA.fieldChooser.fromGroups( 'metric', rs.relatedMetrics ) );
    },

    /** The chooser field called name, or null. */
    fieldOf : function ( rs, name ) {

        return OWA.fieldChooser ? OWA.fieldChooser.find( this.fields( rs ), name ) : null;
    },

    /** A dimension's or metric's label, for a chip or a heading. */
    labelOf : function ( rs, name ) {

        var label = '';

        jQuery.each( [ rs.relatedDimensions || {}, rs.relatedMetrics || {} ], function ( i, families ) {
            jQuery.each( families, function ( family, list ) {
                jQuery.each( list || [], function ( j, d ) {
                    if ( d && d.name === name && ! label ) {
                        label = d.label || d.name;
                    }
                } );
            } );
        } );

        return label || ( rs.labels && rs.labels[ name ] ) || name;
    },

    // ---- the bar ---------------------------------------------------------

    controls : function ( rs ) {

        var that     = this;
        var explore  = this.options.showExplorerControls !== false && !! rs.self;
        var pages    = parseInt( rs.total_pages, 10 ) || 1;
        var page     = parseInt( rs.page, 10 ) || 1;

        // A card shows more rows with the bar under them, not pages.
        var paged    = ! this.options.compact && ( pages > 1 || page > 1 );

        if ( ! explore && ! paged ) {
            return null;
        }

        var $bar = jQuery( '<div class="owa_gridControls"></div>' );

        if ( explore ) {

            var $filters = jQuery( '<div class="owa_gridFilters"></div>' ).appendTo( $bar );

            var $add = jQuery( '<button type="button" class="owa_gridButton owa_gridFilterButton"'
                + ' aria-haspopup="dialog" aria-expanded="false">'
                + '<i class="fas fa-filter" aria-hidden="true"></i></button>' )
                .append( document.createTextNode( OWA.l( 'Filter' ) ) )
                .on( 'click', function () { that.openFilter( jQuery( this ) ); } );

            $filters.append( $add );

            this.constraints( rs ).forEach( function ( c, index ) {
                $filters.append( that.chip( rs, c, index ) );
            } );
        }

        // A page with no rows has nothing to page through: the filters are
        // what there is to change.
        if ( ! ( rs.resultsRows || [] ).length || this.options.compact ) {
            return $bar;
        }

        var $paging = jQuery( '<div class="owa_gridPaging"></div>' ).appendTo( $bar );
        var per     = parseInt( rs.resultsPerPage, 10 ) || 0;

        if ( explore && per ) {

            var sizes = OWA.dataGrid.PAGE_SIZES.slice();

            if ( sizes.indexOf( per ) === -1 ) {
                sizes.push( per );
                sizes.sort( function ( a, b ) { return a - b; } );
            }

            var $size = jQuery( '<select class="owa_gridPageSize"></select>' );

            sizes.forEach( function ( n ) {
                $size.append( jQuery( '<option>' ).val( n ).text( n ).prop( 'selected', n === per ) );
            } );

            $size.on( 'change', function () {
                that.emit( 'page_change', [ 1, parseInt( jQuery( this ).val(), 10 ) ] );
            } );

            $paging.append( OWA.dataGrid.labelled( OWA.l( 'Rows per page %s', 'grid label: %s is the page size menu' ), $size )
                .addClass( 'owa_gridPagingItem' ) );
        }

        if ( explore && pages > 1 ) {

            var $goto = jQuery( '<input type="number" class="owa_gridGoTo" min="1" inputmode="numeric">' )
                .attr( 'max', pages ).val( page );

            var go = function () {

                var n = Math.min( pages, Math.max( 1, parseInt( $goto.val(), 10 ) || 1 ) );

                if ( n !== page ) {
                    that.emit( 'page_change', [ n, per ] );
                } else {
                    $goto.val( page );
                }
            };

            $goto.on( 'change', go ).on( 'keydown', function ( e ) {
                if ( e.key === 'Enter' ) { e.preventDefault(); go(); }
            } );

            $paging.append( OWA.dataGrid.labelled( OWA.l( 'Go to %s', 'grid label: %s is the page number field' ), $goto )
                .addClass( 'owa_gridPagingItem' ) );
        }

        var r = OWA.dataGrid.range( rs );

        var $pager = jQuery( '<span class="owa_gridPager"></span>' );

        var $prev = jQuery( '<button type="button" class="owa_gridIconButton owa_gridPrev">'
            + '<i class="fas fa-chevron-left" aria-hidden="true"></i></button>' )
            .attr( 'aria-label', OWA.l( 'Previous page' ) )
            .prop( 'disabled', ! rs.previous )
            .on( 'click', function () { that.emit( 'page_back' ); } );

        var $next = jQuery( '<button type="button" class="owa_gridIconButton owa_gridNext">'
            + '<i class="fas fa-chevron-right" aria-hidden="true"></i></button>' )
            .attr( 'aria-label', OWA.l( 'Next page' ) )
            .prop( 'disabled', ! rs.next )
            .on( 'click', function () { that.emit( 'page_forward' ); } );

        var num  = OWA.util.formatNumber;
        var text = OWA.util.sprintf( r.more ? OWA.l( '%1$s–%2$s of %3$s+' ) : OWA.l( '%1$s–%2$s of %3$s' ), num( r.start ), num( r.end ), num( r.total ) );

        $pager.append( $prev )
              .append( jQuery( '<span class="owa_gridRange" aria-live="polite"></span>' ).text( text ) )
              .append( $next );

        $paging.append( $pager );

        return $bar;
    },

    chip : function ( rs, c, index ) {

        var that   = this;
        var field  = this.fieldOf( rs, c.name );
        var phrase = OWA.dataGrid.phrase( c.operator, field );

        // The value is drawn in bold where the sentence puts %3$s.
        var parts = ( c.value !== ''
            ? OWA.l( '%1$s %2$s %3$s', 'filter chip: field, condition, value' )
            : OWA.l( '%1$s %2$s', 'filter chip: field, condition' ) ).split( '%3$s' );
        var label = this.labelOf( rs, c.name );
        var $text = jQuery( '<span class="owa_gridChipText"></span>' );

        parts.forEach( function ( part, i ) {

            if ( i > 0 ) {
                $text.append( jQuery( '<strong></strong>' ).text( OWA.dataGrid.shownValue( c.value, field ) ) );
            }

            $text.append( document.createTextNode( OWA.util.sprintf( part, label, phrase ) ) );
        } );

        var $remove = jQuery( '<button type="button" class="owa_gridChipRemove">'
            + '<i class="fas fa-times" aria-hidden="true"></i></button>' )
            .attr( 'aria-label', OWA.l( 'Remove this filter' ) )
            .on( 'click', function () {

                var list = that.constraints( rs );

                list.splice( index, 1 );
                that.emit( 'constraint_change', [ OWA.dataGrid.formatConstraints( list ) ] );
            } );

        return jQuery( '<span class="owa_gridChip"></span>' ).append( $text ).append( $remove );
    },

    // ---- a card's Show more ----------------------------------------------

    /**
     * The rows a card shows, of how many, and how many a press of Show more
     * adds: as many again as the card first showed, fewer when fewer are left,
     * and none past maxRows().
     *
     * @return object {shown, total, more (the total is a lower bound), next}
     */
    moreRows : function ( rs ) {

        var r     = OWA.dataGrid.range( rs );
        var left  = r.more ? Infinity : Math.max( 0, r.total - r.end );
        var room  = Math.max( 0, OWA.dataGrid.maxRows() - r.end );

        return {
            shown: r.end,
            total: r.total,
            more:  r.more,
            next:  Math.min( this.moreStep, left, room )
        };
    },

    /**
     * A full-width bar under a card's rows, a chevron in its middle, while
     * there are rows it does not show. A press asks for the same query from
     * the first row with that many more (show_more), so the sort, the filters
     * and the period stay as they are.
     *
     * While the rows load the bar is busy and ignores presses. aria-disabled
     * rather than disabled, which would drop the focus the bar has.
     *
     * When the rows arrive the new bar takes the focus, without scrolling, so
     * a keyboard reader can press again from where they were: most cards have
     * nothing focusable in their rows to go to instead. The polite status says
     * how many are shown. Once a card has grown to its last row the bar
     * becomes a line saying so, which takes the focus in its place.
     */
    showMore : function ( rs, $grid ) {

        var that   = this;
        var waited = this.moreWaiting;

        if ( ! this.moreStep ) {
            this.moreStep = parseInt( rs.resultsPerPage, 10 ) || ( rs.resultsRows || [] ).length;
        }

        this.moreWaiting = false;
        this.liveRegion();

        var m = this.moreRows( rs );

        if ( m.next > 0 ) {

            var name = OWA.util.sprintf( OWA.ln( 'Show %s more row', 'Show %s more rows', m.next ), OWA.util.formatNumber( m.next ) );

            var $button = jQuery( '<button type="button" class="owa_gridShowMore" data-ui="grid-show-more">'
                + '<i class="fas fa-chevron-down" aria-hidden="true"></i></button>' )
                .attr( { 'aria-label': name, title: name } )
                .on( 'click', function () {

                    if ( that.moreWaiting ) {
                        return;
                    }

                    that.moreWaiting  = true;
                    that.moreExpanded = true;

                    $button.attr( { 'aria-busy': 'true', 'aria-disabled': 'true' } );
                    that.emit( 'show_more', [ m.shown + m.next ] );
                } );

            $grid.append( $button );

            if ( waited ) {
                $button[ 0 ].focus( { preventScroll: true } );
                this.announce( this.showingText( m ) );
            }

            return;
        }

        // Every row is showing: the bar goes. The focus it held moves to the
        // card's full-report link, the next thing to do, else to the grid.
        if ( ! this.moreExpanded || ! waited ) {
            return;
        }

        this.announce( this.showingText( m ) );

        var $link = $grid.parents().filter( function () {
            return jQuery( this ).find( '[data-ui="card-full-report"]' ).length > 0;
        } ).first().find( '[data-ui="card-full-report"]' ).first();

        var target = $link.length ? $link[ 0 ] : $grid.attr( 'tabindex', '-1' )[ 0 ];

        target.focus( { preventScroll: true } );
    },

    /** "Showing 20 of 46 rows", or "of 100+" when the total is a lower bound. */
    showingText : function ( m ) {

        var num = OWA.util.formatNumber;

        return m.more
            ? OWA.util.sprintf( OWA.l( 'Showing %1$s of %2$s+ rows' ), num( m.shown ), num( m.total ) )
            : OWA.util.sprintf( OWA.ln( 'Showing %1$s of %2$s row', 'Showing %1$s of %2$s rows', m.total ), num( m.shown ), num( m.total ) );
    },

    /** A press of Show more that came to nothing: the bar can be pressed again. */
    moreDone : function () {

        this.moreWaiting = false;

        jQuery( '#' + this.dom_id ).find( '.owa_gridShowMore' ).removeAttr( 'aria-busy aria-disabled' );
    },

    /**
     * The grid's polite status, beside the grid rather than in it so a redraw
     * keeps it, and there before anything is said in it.
     */
    liveRegion : function () {

        var $root = jQuery( '#' + this.dom_id );
        var $live = $root.children( '.owa_gridStatus' );

        if ( ! $live.length ) {
            $live = jQuery( '<p class="owa_gridStatus owa_srOnly" role="status" aria-live="polite" data-ui="grid-status"></p>' )
                .appendTo( $root );
        }

        return $live;
    },

    /**
     * Keep the scroll cue (OWA.dataGrid.scrollCue) in step with the table:
     * on scroll, and when the box changes width. One observer per grid; a
     * redraw replaces the frame, so the last one is let go first.
     */
    watchScroll : function ( $frame ) {

        var frame = $frame[ 0 ];
        var box   = $frame.children( '.owa_gridScroll' )[ 0 ];
        var cue   = function () { OWA.dataGrid.scrollCue( frame ); };

        if ( this.scrollObserver ) {
            this.scrollObserver.disconnect();
            this.scrollObserver = null;
        }

        jQuery( box ).on( 'scroll', cue );

        if ( typeof ResizeObserver !== 'undefined' ) {
            this.scrollObserver = new ResizeObserver( cue );
            this.scrollObserver.observe( box );
        }

        cue();
    },

    announce : function ( text ) {

        this.liveRegion().text( text );
    },

    // ---- the table -------------------------------------------------------

    head : function ( rs ) {

        var that     = this;
        var columns  = this.columns( rs );
        var info     = this.metricInfo( rs );
        var editable = this.dimensionsEditable( rs );
        var lists    = this.dimensionLists( rs );
        var dims     = columns.filter( function ( c ) { return c.kind === 'dimension'; } );
        var $tr      = jQuery( '<tr></tr>' );

        if ( this.rowNumbers() ) {
            $tr.append( jQuery( '<th scope="col" class="owa_gridRowNum"></th>' ).attr( 'aria-label', OWA.l( 'Row' ) ) );
        }

        columns.forEach( function ( col ) {

            var $th = jQuery( '<th scope="col"></th>' ).attr( 'data-column', col.name );
            var sorted = rs.sortColumn === col.name;

            $th.addClass( col.kind === 'dimension' ? 'owa_gridDim' : 'owa_gridMetric' );

            if ( col.kind === 'dimension' && col === dims[ dims.length - 1 ] ) {
                $th.addClass( 'owa_gridDimEnd' );
            }

            if ( col === dims[ 0 ] ) {
                $th.addClass( 'owa_gridLead' );
            }

            if ( sorted ) {
                $th.addClass( 'is-sorted' );
            }

            $th.attr( 'aria-sort', sorted ? ( rs.sortOrder === 'desc' ? 'descending' : 'ascending' ) : 'none' );

            var slot = lists.shown.indexOf( col.name );

            if ( col.kind === 'dimension' && editable && slot !== -1 ) {

                $th.append( that.dimensionHeading( rs, col, slot, lists, col === dims[ dims.length - 1 ] ) );

            } else {

                $th.append( that.sortHeading( rs, col, info[ col.name ] ) );
            }

            $tr.append( $th );
        } );

        return jQuery( '<thead></thead>' ).append( $tr );
    },

    sortHeading : function ( rs, col, meta ) {

        var that   = this;
        var sorted = rs.sortColumn === col.name;
        var desc   = sorted && rs.sortOrder === 'desc';

        /*
         * A metric sorts largest first, a dimension A to Z; a second click on
         * the sorted column turns it round.
         */
        var order = sorted
            ? ( desc ? 'asc' : 'desc' )
            : ( col.kind === 'metric' ? 'desc' : 'asc' );

        var sort = function () {

            closeMetricInfo();
            that.emit( 'sort_column_change', [ col.name, order ] );
        };

        if ( ! meta || ! meta.description ) {

            var $label  = jQuery( '<span class="owa_gridSortLabel"></span>' ).text( col.label );
            var $button = jQuery( '<button type="button" class="owa_gridSort"></button>' );

            if ( sorted ) {
                $button.append( '<i class="fas ' + ( desc ? 'fa-arrow-down' : 'fa-arrow-up' ) + '" aria-hidden="true"></i>' );
            }

            return $button.append( $label ).on( 'click', sort );
        }

        /*
         * A metric with a description: the name opens the description
         * (owa.metricinfo.js) and the arrow after it sorts. The arrow is
         * always there on the sorted column, in the sort's direction; on the
         * others it shows while the heading is hovered, has focus, or has its
         * description open -- which is how a touch screen reaches it. Unsorted,
         * it points down: a metric sorts largest first.
         */
        var $th = function () { return $name.closest( 'th' ); };

        var $name = jQuery( '<button type="button" class="owa_gridHeadLabel"></button>' ).text( col.label );

        describeMetric( $name[0], meta.description, {
            within: function () { return $th()[0]; },
            onOpen: function () { $th().addClass( 'is-describing' ); },
            onClose: function () { $th().removeClass( 'is-describing' ); }
        } );

        var $arrow = jQuery( '<button type="button" class="owa_gridSortArrow" data-ui="grid-sort"></button>' )
            .attr( 'aria-label', OWA.util.sprintf( OWA.l( 'Sort by %s' ), col.label ) )
            .append( '<i class="fas ' + ( sorted && ! desc ? 'fa-arrow-up' : 'fa-arrow-down' ) + '" aria-hidden="true"></i>' )
            .on( 'click', sort );

        return jQuery( '<span class="owa_gridHeadDescribed"></span>' ).append( $name, $arrow );
    },

    dimensionHeading : function ( rs, col, slot, lists, last ) {

        var that  = this;
        var $head = jQuery( '<span class="owa_gridDimHead"></span>' );

        var $pick = jQuery( '<button type="button" class="owa_gridButton owa_gridDimButton"'
            + ' aria-haspopup="dialog" aria-expanded="false"></button>' )
            .text( col.label )
            .append( ' <i class="fas fa-chevron-down" aria-hidden="true"></i>' )
            .on( 'click', function () { that.openDimensions( jQuery( this ), rs, slot ); } );

        $head.append( $pick );

        // The first is what the report is about, and stays.
        if ( slot > 0 ) {

            $head.append( jQuery( '<button type="button" class="owa_gridIconButton owa_gridDimRemove">'
                + '<i class="fas fa-times" aria-hidden="true"></i></button>' )
                .attr( 'aria-label', OWA.util.sprintf( OWA.l( 'Remove %s' ), col.label ) )
                .on( 'click', function () {

                    var shown = lists.shown.slice();

                    shown.splice( slot, 1 );
                    that.emit( 'dimension_list_change', [ shown.concat( lists.hidden ) ] );
                } ) );
        }

        if ( last && lists.shown.length < OWA.dataGrid.MAX_DIMENSIONS ) {

            $head.append( jQuery( '<button type="button" class="owa_gridIconButton owa_gridDimAdd"'
                + ' aria-haspopup="dialog" aria-expanded="false">'
                + '<i class="fas fa-plus" aria-hidden="true"></i></button>' )
                .attr( 'aria-label', OWA.l( 'Add a dimension' ) )
                .on( 'click', function () { that.openDimensions( jQuery( this ), rs, lists.shown.length ); } ) );
        }

        return $head;
    },

    body : function ( rs ) {

        var that      = this;
        var columns   = this.columns( rs );
        var info      = this.metricInfo( rs );
        var aggs      = rs.aggregates || {};
        var dimCount  = columns.filter( function ( c ) { return c.kind === 'dimension'; } ).length;
        var offset    = OWA.dataGrid.range( rs ).start - 1;
        var $tbody    = jQuery( '<tbody></tbody>' );
        var formatters = this.options.columnFormatters || {};

        var totals = ! this.options.compact && columns.some( function ( c ) {
            return c.kind === 'metric' && aggs[ c.name ];
        } );

        if ( totals ) {

            var $total = jQuery( '<tr class="owa_gridTotal" data-ui="grid-total"></tr>' );

            // A cell of its own under the row numbers, so hiding that column
            // on a phone hides one whole column.
            if ( this.rowNumbers() ) {
                $total.append( '<td class="owa_gridRowNum"></td>' );
            }

            if ( dimCount ) {
                $total.append( jQuery( '<td class="owa_gridDim owa_gridDimEnd owa_gridLead"></td>' )
                    .attr( 'colspan', dimCount ).text( OWA.l( 'Total' ) ) );
            }

            columns.forEach( function ( c ) {

                if ( c.kind !== 'metric' ) {
                    return;
                }

                var agg = aggs[ c.name ];

                var $agg = jQuery( '<td class="owa_gridMetric"></td>' ).attr( 'data-column', c.name )
                    .text( OWA.util.metricText( agg ) );

                if ( rs.compare && agg && agg.hasOwnProperty( 'compare_value' ) ) {

                    $agg.append( OWA.dataGrid.changeEl( agg, rs.compare ) );
                }

                $total.append( $agg );
            } );

            $tbody.append( $total );
        }

        /*
         * A card's bars: each row's first metric against the largest on the
         * page, in a row of its own under it so the bar can run the width of
         * the card.
         */
        var barMetric = null;
        var barMax    = 0;

        if ( this.options.compact ) {

            barMetric = columns.filter( function ( c ) { return c.kind === 'metric'; } )[ 0 ] || null;

            ( rs.resultsRows || [] ).forEach( function ( row ) {
                var v = barMetric && row[ barMetric.name ] ? parseFloat( row[ barMetric.name ].value ) : NaN;
                if ( ! isNaN( v ) && v > barMax ) {
                    barMax = v;
                }
            } );
        }

        ( rs.resultsRows || [] ).forEach( function ( row, i ) {

            var $tr = jQuery( '<tr class="owa_gridRow" data-ui="grid-row"></tr>' );

            if ( i % 2 === 1 && ! that.options.compact ) {
                $tr.addClass( 'is-alt' );
            }

            if ( that.rowNumbers() ) {
                $tr.append( jQuery( '<td class="owa_gridRowNum"></td>' ).text( offset + i + 1 ) );
            }

            columns.forEach( function ( c, ci ) {

                var cell = row[ c.name ] || { value: '', formatted_value: '' };
                var $td  = jQuery( '<td></td>' ).attr( 'data-column', c.name );

                if ( c.kind === 'dimension' ) {

                    $td.addClass( 'owa_gridDim' );

                    if ( ci === dimCount - 1 ) {
                        $td.addClass( 'owa_gridDimEnd' );
                    }

                    if ( ci === 0 ) {
                        $td.addClass( 'owa_gridLead' );
                    }

                } else {

                    $td.addClass( 'owa_gridMetric' ).attr( 'data-ui', 'grid-metric' );
                }

                $td.html( that.cellHtml( c, cell, row, i, formatters ) );

                // The row's actions, behind "Actions" and a chevron beside its first value.
                if ( c.kind === 'dimension' && ci === 0 ) {

                    var actions = that.rowActionsFor( rs, row );

                    if ( actions.length ) {

                        $td.append( jQuery( '<button type="button" class="owa_gridRowActions" data-ui="grid-row-actions" aria-haspopup="menu" aria-expanded="false"></button>' )
                            .attr( 'aria-label', OWA.util.sprintf( OWA.l( 'Actions for %s' ), cell.formatted_value || cell.value || '' ) )
                            .append( jQuery( '<span class="owa_gridRowActionsLabel"></span>' ).text( OWA.l( 'Actions' ) ) )
                            .append( '<i class="fas fa-chevron-down" aria-hidden="true"></i>' )
                            .on( 'click', function () {
                                that.openRowActions( jQuery( this ), actions );
                            } ) );
                    }
                }

                var meta = info[ c.name ];
                var agg  = aggs[ c.name ];

                if ( c.kind === 'metric' && meta && agg && ! that.options.compact
                     && OWA.dataGrid.SHARE_TYPES.indexOf( meta.metric_type ) !== -1 ) {

                    var share = OWA.dataGrid.share( cell.value, agg.value );

                    if ( share ) {
                        $td.append( ' ' ).append( jQuery( '<span class="owa_gridShare"></span>' ).text( '(' + share + ')' ) );
                    }
                }

                if ( c.kind === 'metric' && rs.compare && cell && cell.hasOwnProperty( 'compare_value' ) ) {

                    $td.append( OWA.dataGrid.changeEl( cell, rs.compare ) );
                }

                $tr.append( $td );
            } );

            $tbody.append( $tr );

            if ( barMetric && barMax > 0 ) {

                var v = row[ barMetric.name ] ? parseFloat( row[ barMetric.name ].value ) : 0;
                var w = Math.max( 0, Math.min( 100, ( v || 0 ) / barMax * 100 ) );

                $tbody.append( jQuery( '<tr class="owa_gridBarRow" aria-hidden="true"></tr>' )
                    .append( jQuery( '<td></td>' ).attr( 'colspan', columns.length )
                        .append( jQuery( '<span class="owa_gridBar"></span>' )
                            .append( jQuery( '<span class="owa_gridBarFill"></span>' ).css( 'width', w.toFixed( 1 ) + '%' ) ) ) ) );
            }
        } );

        return $tbody;
    },

    /**
     * The actions a row offers, as links -- options.rowActions, built by the
     * report from ConfiguredReport::ROW_ACTIONS, each a link with a
     * placeholder per parameter.
     *
     * An action is left off a row it cannot be about: one whose `first` names
     * a dimension the grid is not grouped by first -- a heatmap is of one page,
     * and only a row of pagePathPlusQuery is one -- or one a parameter of which
     * the row has no value for.
     */
    rowActionsFor : function ( rs, row ) {

        var that    = this;
        var actions = this.options.rowActions || [];

        if ( ! actions.length ) {
            return [];
        }

        var first = ( this.columns( rs ).filter( function ( c ) { return c.kind === 'dimension'; } )[ 0 ] || {} ).name;
        var out   = [];

        actions.forEach( function ( a ) {

            if ( a.first && a.first !== first ) {
                return;
            }

            var href = String( a.href || '' );
            var ok   = true;

            Object.keys( a.params || {} ).forEach( function ( param ) {

                var value = OWA.dataGrid.rowValue( row, a.params[ param ] );

                if ( value === '' ) {
                    ok = false;
                    return;
                }

                href = href.split( '__OWA_ROW_' + param + '__' ).join( encodeURIComponent( value ) );
            } );

            if ( ok ) {
                out.push( { id: a.id, label: a.label, href: href, newWindow: !! a.newWindow } );
            }
        } );

        return out;
    },

    /** The row's actions, in the grid's popover, under its chevron. */
    openRowActions : function ( $trigger, actions ) {

        var $menu = jQuery( '<div class="owa_gridRowActionsMenu" role="menu"></div>' );

        actions.forEach( function ( a ) {

            var $a = jQuery( '<a class="owa_gridPopOption" role="menuitem"></a>' )
                .attr( 'href', a.href ).attr( 'data-action', a.id ).text( OWA.translate( a.label ) );

            if ( a.newWindow ) {
                $a.attr( { target: '_blank', rel: 'noopener' } );
            }

            $menu.append( $a );
        } );

        $menu.on( 'keydown', function ( e ) {

            OWA.dataGrid.menuKey( $menu.find( '[role="menuitem"]' ), e );
        } );

        var $pop = this.openPopover( $trigger, OWA.l( 'Actions' ), $menu );

        if ( $pop ) {
            $pop.addClass( 'is-menu' ).find( 'a' ).first().trigger( 'focus' );
        }
    },

    /** A cell's HTML, through the formatter its column names or its kind implies. */
    cellHtml : function ( col, cell, row, i, formatters ) {

        var name = formatters.hasOwnProperty( col.name ) ? formatters[ col.name ]
                 : ( col.link ? 'urlFormatter' : 'useServerFormatter' );

        if ( col.kind === 'metric' && name === 'useServerFormatter' ) {
            return OWA.util.escapeHtml( OWA.util.metricText( cell ) );
        }

        var fn   = OWA.dataGrid.formatters[ name ] || OWA.dataGrid.formatters.useServerFormatter;
        var html = fn( cell, { colModel: { realColName: col.name }, rowId: i + 1 }, row );

        if ( html === undefined || html === null ) {
            html = OWA.util.escapeHtml( cell.formatted_value );
        }

        return html;
    },

    // ---- popovers --------------------------------------------------------

    /**
     * One popover at a time, anchored under the control that opened it.
     *
     * Fixed rather than absolute: a grid sits inside a widget that scrolls
     * sideways when its table is wide, and an absolutely placed popover is
     * cut off by that box. A fixed one is placed against the window and kept
     * under its control as the page scrolls.
     */
    openPopover : function ( $trigger, label, $content ) {

        var that = this;

        if ( this.popover && this.popover.trigger[0] === $trigger[0] ) {
            this.closePopover();
            return null;
        }

        this.closePopover();

        var $pop = jQuery( '<div class="owa_gridPop" role="dialog"></div>' )
            .attr( 'aria-label', label )
            .append( $content );

        $trigger.closest( '.owa_grid' ).append( $pop );
        $trigger.attr( 'aria-expanded', 'true' );

        /*
         * Under the control, as tall as the room below it allows; above it
         * when there is more room there, which is the case for a heading
         * near the foot of the window.
         */
        var place = function () {

            var r     = $trigger[0].getBoundingClientRect();
            var width = $pop.outerWidth();
            var left  = Math.max( 8, Math.min( r.left, window.innerWidth - width - 8 ) );
            var below = window.innerHeight - r.bottom - 14;
            var above = r.top - 14;
            var up    = below < 320 && above > below;

            $pop.css( {
                left: Math.round( left ) + 'px',
                top: up ? 'auto' : Math.round( r.bottom + 6 ) + 'px',
                bottom: up ? Math.round( window.innerHeight - r.top + 6 ) + 'px' : 'auto',
                maxHeight: Math.round( Math.min( 520, Math.max( 160, up ? above : below ) ) ) + 'px'
            } );
        };

        var outside = function ( e ) {

            // A field chooser opened from it sits outside it, on the page.
            if ( ! $pop[0].contains( e.target ) && ! $trigger[0].contains( e.target )
              && ! jQuery( e.target ).closest( '.owa_fieldChooser, .owa_fieldScrim' ).length ) {
                that.closePopover();
            }
        };

        var keys = function ( e ) {

            if ( e.key === 'Escape' ) {
                e.preventDefault();
                that.closePopover( true );
            }
        };

        place();

        window.addEventListener( 'scroll', place, true );
        window.addEventListener( 'resize', place );
        document.addEventListener( 'mousedown', outside, true );
        $pop[0].addEventListener( 'keydown', keys );

        this.popover = {
            el: $pop,
            trigger: $trigger,
            off: function () {
                window.removeEventListener( 'scroll', place, true );
                window.removeEventListener( 'resize', place );
                document.removeEventListener( 'mousedown', outside, true );
            }
        };

        return $pop;
    },

    closePopover : function ( refocus ) {

        if ( ! this.popover ) {
            return;
        }

        var p = this.popover;

        this.popover = null;
        p.off();
        p.el.remove();
        p.trigger.attr( 'aria-expanded', 'false' );

        if ( refocus ) {
            p.trigger.trigger( 'focus' );
        }
    },

    /**
     * The dimensions to choose from for one heading: slot is the index of the
     * dimension it replaces, or the count of them to add one.
     *
     * Adding one opens the field chooser (OWA.fieldChooser) on the heading's
     * plus. A heading's own dimension opens a popover of its sorts and a field
     * button that opens the chooser to change it. The dimensions other
     * headings show are not offered.
     */
    openDimensions : function ( $trigger, rs, slot ) {

        var that   = this;
        var lists  = this.dimensionLists( rs );
        var mine   = lists.shown[ slot ];
        var fields = OWA.fieldChooser.fromGroups( 'dimension', rs.relatedDimensions ).filter( function ( f ) {
            return f.name === mine || lists.shown.indexOf( f.name ) === -1;
        } );

        var change = function ( name ) {

            if ( name === mine ) {
                return;
            }

            var shown = lists.shown.slice();

            shown[ slot ] = name;
            that.emit( 'dimension_list_change', [ shown.concat( lists.hidden ) ] );
        };

        if ( ! mine ) {

            this.closePopover();

            // The plus again closes it.
            if ( this.adding && this.adding.isOpen() ) {
                this.adding.close();
                return;
            }

            this.adding = new OWA.fieldChooser( fields, { title: OWA.l( 'Add a dimension' ), onPick: change } );
            this.adding.open( $trigger[0] );

            return;
        }

        var $box   = jQuery( '<div class="owa_gridDimPop"></div>' );
        var $sorts = jQuery( '<div class="owa_gridPopSorts"></div>' );

        [ [ 'asc', OWA.l( 'Sort A to Z' ) ], [ 'desc', OWA.l( 'Sort Z to A' ) ] ].forEach( function ( s ) {

            var on = rs.sortColumn === mine && ( rs.sortOrder === 'desc' ) === ( s[0] === 'desc' );

            $sorts.append( jQuery( '<button type="button" class="owa_gridPopOption"></button>' )
                .toggleClass( 'is-current', on )
                .attr( 'aria-pressed', on ? 'true' : 'false' )
                .text( s[1] )
                .on( 'click', function () { that.emit( 'sort_column_change', [ mine, s[0] ] ); } ) );
        } );

        var id     = 'owa_gridDim-' + this.dom_id;
        var $field = jQuery( '<button type="button" class="owa_gridFilterField"></button>' )
            .attr( { id: id + '-field', 'aria-labelledby': id + '-label ' + id + '-field' } );

        $box.append( $sorts )
            .append( jQuery( '<span class="owa_gridFieldLabel"></span>' ).attr( 'id', id + '-label' ).text( OWA.l( 'Dimension' ) ) )
            .append( $field );

        OWA.fieldChooser.attach( $field, {
            fields: fields,
            value: mine,
            title: OWA.l( 'Change dimension' ),
            onPick: change
        } );

        var $pop = this.openPopover( $trigger, OWA.l( 'Change dimension' ), $box );

        if ( $pop ) {
            $field.trigger( 'focus' );
        }
    },

    /**
     * Add a filter: a field (OWA.fieldChooser, dimensions and metrics), a
     * condition and a value, both by the kind of value the field takes.
     */
    openFilter : function ( $trigger ) {

        var that   = this;
        var rs     = this.resultSet;
        var $box   = jQuery( '<form class="owa_gridFilterPop" novalidate></form>' );
        var id     = 'owa_gridFilter-' + this.dom_id;
        var fields = this.fields( rs );

        $box.append( jQuery( '<div class="owa_gridPopTitle"></div>' ).text( OWA.l( 'Add a filter' ) ) );

        // The grid's own first dimension, which is what a filter is usually of.
        var first  = this.dimensionLists( rs ).shown[ 0 ];
        var $field = jQuery( '<button type="button" class="owa_gridFilterField"></button>' )
            .attr( { id: id + '-field', 'aria-labelledby': id + '-fieldLabel ' + id + '-field' } );

        $box.append( jQuery( '<span class="owa_gridFieldLabel"></span>' ).attr( 'id', id + '-fieldLabel' ).text( OWA.l( 'Field' ) ) )
            .append( $field );

        var $ops = jQuery( '<fieldset class="owa_gridFilterOps"></fieldset>' )
            .append( jQuery( '<legend class="owa_gridFieldLabel"></legend>' ).text( OWA.l( 'Condition' ) ) );

        var $valueLabel = jQuery( '<label class="owa_gridFieldLabel"></label>' ).attr( 'for', id + '-value' ).text( OWA.l( 'Value' ) );
        var $valueHolder = jQuery( '<div class="owa_gridFilterValue"></div>' );
        var $hint       = jQuery( '<p class="owa_gridPopHint"></p>' );
        var $apply      = jQuery( '<button type="submit" class="owa_gridButton owa_gridPrimary"></button>' ).text( OWA.l( 'Add filter' ) );
        var value       = null;

        var operator = function () {
            return $ops.find( 'input:checked' ).val();
        };

        var sync = function () {

            var empty = OWA.dataGrid.EMPTY_TESTS.hasOwnProperty( operator() );
            var v     = value ? value.get() : '';
            var comma = v.indexOf( ',' ) !== -1;

            $valueLabel.toggle( ! empty );
            $valueHolder.toggle( ! empty );

            $hint.text( comma
                ? OWA.l( 'A value cannot contain a comma.' )
                : OWA.l( 'Rows must match every filter.' ) );

            $apply.prop( 'disabled', ! chooser.get() || ( ! empty && ( v === '' || comma ) ) );
        };

        var conditions = function () {

            var field = chooser.field();

            $ops.children( '.owa_gridFilterOp' ).remove();

            OWA.dataGrid.conditionsFor( field ).forEach( function ( c, i ) {

                $ops.append( jQuery( '<label class="owa_gridFilterOp"></label>' )
                    .append( jQuery( '<input type="radio">' ).attr( 'name', id + '-op' ).val( c[0] ).prop( 'checked', i === 0 ) )
                    .append( jQuery( '<span></span>' ).text( OWA.translate( c[1] ) ) ) );
            } );

            value = OWA.dataGrid.valueInput( field, id + '-value' );
            value.$el.addClass( 'owa_gridFilterInput' );
            value.on( sync );
            $valueHolder.empty().append( value.$el );

            sync();
        };

        var chooser = OWA.fieldChooser.attach( $field, {
            fields: fields,
            value: first && OWA.fieldChooser.find( fields, first ) ? first : '',
            placeholder: OWA.l( 'Choose a field' ),
            title: OWA.l( 'Filter on' ),
            filtering: true,
            onPick: conditions
        } );

        $ops.on( 'change', sync );

        $box.append( $ops ).append( $valueLabel ).append( $valueHolder ).append( $hint );

        $box.append( jQuery( '<div class="owa_gridPopActions"></div>' )
            .append( jQuery( '<button type="button" class="owa_gridButton owa_gridQuiet"></button>' )
                .text( OWA.l( 'Cancel' ) )
                .on( 'click', function () { that.closePopover( true ); } ) )
            .append( $apply ) );

        $box.on( 'submit', function ( e ) {

            e.preventDefault();

            if ( $apply.prop( 'disabled' ) ) {
                return;
            }

            var op   = operator();
            var list = that.constraints( rs );

            list.push( {
                name: chooser.get(),
                operator: op,
                value: OWA.dataGrid.EMPTY_TESTS.hasOwnProperty( op ) ? '' : value.get()
            } );

            that.emit( 'constraint_change', [ OWA.dataGrid.formatConstraints( list ) ] );
        } );

        conditions();

        var $pop = this.openPopover( $trigger, OWA.l( 'Add a filter' ), $box );

        if ( $pop ) {
            $field.trigger( 'focus' );
        }
    },

    getDimensions : function ( resultSet ) {

        // A grid of computed rows (the goal funnel's steps) has no URL.
        if ( ! resultSet.self ) {
            return [];
        }

        var self = new URL( resultSet.self, window.location.href );

        return String( self.searchParams.get('dimensions') || '' ).split(',');
    }

};

/**
 * A trend, and the grid of the rows behind it.
 *
 * A trend broken out by a dimension already draws a line per value, and the
 * question a reader asks next is always the same one -- which values, and how
 * much each. That is a grid, so a broken-out trend grows one under its boxes
 * and the two are the same question at two levels of detail.
 *
 * They are two result-set explorers rather than one, because they ask for
 * different rows: the trend needs one row per (date, value) to have a shape
 * over time, and the grid needs one row per value to be a ranking. Sharing a
 * result set would mean one of them summing the other's rows in the browser,
 * which is the thing that is wrong the moment a page boundary is involved.
 *
 * WHICH CONTROL DRIVES WHAT is the whole design, and it follows from what each
 * control means:
 *
 *   - the grid's FIRST dimension is what the report is about, so changing it
 *     changes the trend too -- the chart is that dimension over time.
 *   - a SECOND dimension refines the ROWS. It is a way of reading the table,
 *     not a different subject, and a trend cannot draw it anyway: a line per
 *     (medium, browser) pair is not a trend of anything.
 *   - a FILTER narrows the POPULATION, which is a statement about who is being
 *     counted. A chart and a table disagreeing about that would be two answers
 *     to one question, so the filter travels to both.
 *
 * Bound on the grid's own element, which is where its controls publish. The
 * grid's explorer is already listening there and keeps handling its own
 * refetch -- this adds a second listener rather than intercepting the first,
 * so the grid behaves identically whether or not it has a trend above it.
 *
 * @param object trend the trend's result-set explorer
 * @param object grid  the companion grid's result-set explorer
 */
OWA.linkTrendToBreakdownGrid = function ( trend, grid ) {

    var selector = '#' + grid.dom_id;

    jQuery( selector ).on( 'dimension_list_change', function ( event, dims ) {

        /*
         * The chart is built by the trend's FIRST load, so it does not exist
         * while that is still in flight. Nothing is lost by ignoring the event
         * then: the trend is about to draw itself from its own query.
         */
        if ( ! trend.areaChart ) {

            return;
        }

        // Only the primary. changeBreakdown() answers false when it is the
        // dimension already charted, which is what makes adding a SECOND
        // dimension leave the trend alone.
        trend.areaChart.changeBreakdown( ( dims && dims[0] ) || '' );
    } );

    jQuery( selector ).on( 'constraint_change', function ( event, constraints ) {

        trend.changeConstraints( constraints );
    } );
};

/** How many of a grid's rows its trend draws as lines. */
OWA.GRID_ROWS_CHARTED = 5;

/**
 * The trend draws a line for each of the top rows of the grid under it.
 *
 * The grid's rows as it shows them: its sort, its filter, its page. Each time
 * the grid has a new result set, the trend is handed the first rows of it --
 * their dimension values, and a label from their formatted values. A row with
 * an empty value is left out: it cannot be asked for by value.
 *
 * The grid's first load may arrive before the trend has drawn its chart, so
 * the rows wait on the trend (plotGridRows) and makeAreaChart hands them over.
 *
 * The chart's metric and the grid's sort are one choice: the lines are the
 * top rows by the metric they draw. Sorting the grid by a metric the trend
 * carries charts it; clicking a metric box sorts the grid by it, largest
 * first. Sorting by a dimension leaves the chart's metric as it is.
 */
OWA.linkTrendToGrid = function ( trend, grid, count ) {

    count = count || OWA.GRID_ROWS_CHARTED;

    var sortedBy = grid.resultSet ? grid.resultSet.sortColumn : undefined;

    var isMetric = function ( rs, name ) {

        var row  = rs && rs.resultsRows && rs.resultsRows[0];
        var cell = row && row[ name ];

        return !! cell && cell.result_type === 'metric';
    };

    trend.onChartMetric = function ( metric ) {

        var rs = grid.resultSet;

        if ( rs && isMetric( rs, metric ) && ! ( rs.sortColumn === metric && rs.sortOrder === 'desc' ) ) {

            grid.changeSort( metric, 'desc' );
        }
    };

    var send = function () {

        var rs = grid.resultSet;

        if ( ! rs || ! rs.self ) {

            return;
        }

        // A new sort by a metric: chart it. Not the first load -- the report
        // names what its chart draws.
        var resorted = rs.sortColumn !== sortedBy;

        sortedBy = rs.sortColumn;

        var dims = ( new URL( rs.self, window.location.href ).searchParams.get( 'dimensions' ) || '' )
            .split( ',' )
            .map( function ( d ) { return d.trim(); } )
            .filter( Boolean );

        var rows = [];

        ( rs.resultsRows || [] ).forEach( function ( row ) {

            if ( rows.length >= count || ! dims.length ) {

                return;
            }

            var values = {};
            var labels = [];

            for ( var i = 0; i < dims.length; i++ ) {

                var cell = row[ dims[i] ];

                if ( ! cell || cell.value === null || cell.value === undefined || cell.value === '' ) {

                    return;
                }

                values[ dims[i] ] = String( cell.value );
                labels.push( cell.formatted_value === null || cell.formatted_value === undefined || cell.formatted_value === ''
                    ? String( cell.value ) : String( cell.formatted_value ) );
            }

            rows.push( { values: values, label: labels.join( ' / ' ) } );
        } );

        var label = dims.map( function ( d ) { return OWA.dataGrid.prototype.labelOf( rs, d ); } ).join( ' / ' );

        trend.plotGridRows = { dims: dims, rows: rows, label: label };

        if ( trend.areaChart ) {

            trend.areaChart.plotRows( dims, rows, label );

            if ( resorted && isMetric( rs, rs.sortColumn ) && trend.areaChart.changeMetric( rs.sortColumn ) ) {

                trend.markChartedMetric();
            }
        }
    };

    var setResultSet = grid.setResultSet;

    grid.setResultSet = function () {

        setResultSet.apply( this, arguments );

        send();
    };

    send();
};
