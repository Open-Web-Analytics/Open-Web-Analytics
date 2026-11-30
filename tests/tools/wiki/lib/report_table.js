/**
 * Read the report table's filter conditions and limits out of its source:
 * the `OWA.dataGrid.<NAME> = <literal>;` assignments in
 * modules/Base/src/reporting/owa.resultSetExplorer.js.
 *
 * Only each assignment's literal is evaluated, never the file: the grid needs
 * jQuery and a document, and its constants are plain literals.
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { literalEnd, ROOT } = require( './tracker_api.js' );

const SOURCE = path.join( ROOT, 'modules/Base/src/reporting/owa.resultSetExplorer.js' );

/** The value of `OWA.dataGrid.<name> = <literal>;`, read from the source. */
function gridConstant( name, src = fs.readFileSync( SOURCE, 'utf8' ) ) {

    const m = new RegExp( '^OWA\\.dataGrid\\.' + name + '\\s*=\\s*', 'm' ).exec( src );

    if ( ! m ) {
        throw new Error( 'OWA.dataGrid.' + name + ' is not assigned in ' + path.relative( ROOT, SOURCE ) );
    }

    const start = m.index + m[0].length;

    // eslint-disable-next-line no-new-func
    return new Function( 'return ' + src.slice( start, literalEnd( src, start ) ) )();
}

/** "a, b or c" */
function either( words ) {

    return words.length > 1 ? words.slice( 0, -1 ).join( ', ' ) + ' or ' + words[ words.length - 1 ] : words.join( '' );
}

/** What each kind of value (OWA.dataGrid.valueKind()) is called in the table. */
const FIELDS = {
    text: 'A text dimension',
    number: 'A number dimension',
    date: 'A date dimension',
    boolean: 'A Yes/No dimension',
    metric: 'A metric',
};

/** Field | Conditions: what a filter form offers, by the kind of value the field takes. */
function renderConditions() {

    const conditions = gridConstant( 'CONDITIONS' );
    let out = '| Field | Conditions |\n|---|---|\n';

    for ( const kind of Object.keys( conditions ) ) {
        out += '| ' + ( FIELDS[ kind ] || kind ) + ' | ' + conditions[ kind ].map( ( c ) => '**' + c[1] + '**' ).join( ', ' ) + ' |\n';
    }

    return out;
}

/**
 * The page sizes the shipped reports' tables (`grid` widgets) open with that
 * PAGE_SIZES does not have, the most used first. The grid adds a table's own
 * size to Rows per page.
 */
function openingSizes( sizes = gridConstant( 'PAGE_SIZES' ) ) {

    const counts = new Map();
    const modules = path.join( ROOT, 'modules' );

    for ( const mod of fs.readdirSync( modules ).sort() ) {

        const dir = path.join( modules, mod, 'reports' );

        if ( ! fs.existsSync( dir ) ) {
            continue;
        }

        for ( const file of fs.readdirSync( dir ).filter( ( f ) => f.endsWith( '.json' ) ).sort() ) {

            const report = JSON.parse( fs.readFileSync( path.join( dir, file ), 'utf8' ) );

            for ( const widget of report.widgets || [] ) {

                const n = parseInt( ( widget.query || {} ).resultsPerPage, 10 );

                if ( widget.type === 'grid' && n > 0 && ! sizes.includes( n ) ) {
                    counts.set( n, ( counts.get( n ) || 0 ) + 1 );
                }
            }
        }
    }

    return [ ...counts.keys() ].sort( ( a, b ) => counts.get( b ) - counts.get( a ) || a - b );
}

/** Rows per page, and how many dimensions the headings let a reader choose. */
function renderLimits() {

    const sizes = gridConstant( 'PAGE_SIZES' );
    const own = openingSizes( sizes );

    return '| Control | Offers |\n|---|---|\n'
        + '| **Rows per page** | ' + either( sizes.map( String ) )
        + ( own.length ? '. A table that opens with another number of rows, such as ' + either( own.map( String ) ) + ', also offers that number' : '' )
        + ' |\n'
        + '| Dimension pickers in the headings | On a table grouped by up to ' + gridConstant( 'MAX_DIMENSIONS' ) + ' dimensions |\n';
}

module.exports = { gridConstant, openingSizes, renderConditions, renderLimits, SOURCE, FIELDS };
