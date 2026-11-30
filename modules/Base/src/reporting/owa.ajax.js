/**
 * A POST to an Ajax action (Core\Controller\Ajax): the body as a JSON object
 * with the action's nonce, sent with the session's cookies. Resolves to
 * { ok, status, json }: the answer's { data, error }, {} for a body that is
 * not JSON.
 *
 * @param  {string} url    the action's URL (Template::makeAjaxLink())
 * @param  {string} nonce  its nonce (Template::ajaxNonce())
 * @param  {Object} [body] its parameters
 * @return {Promise<{ok: boolean, status: number, json: Object}>}
 */
export function postAjax( url, nonce, body ) {

    return fetch( url, {
        method:      'POST',
        credentials: 'same-origin',
        headers:     { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body:        JSON.stringify( Object.assign( {}, body || {}, { nonce: nonce || '' } ) )
    } ).then( function ( r ) {

        var read = typeof r.json === 'function' ? Promise.resolve().then( function () { return r.json(); } ) : Promise.resolve( {} );

        return read.catch( function () { return {}; } ).then( function ( json ) {

            return { ok: r.ok, status: r.status, json: json || {} };
        } );
    } );
}
