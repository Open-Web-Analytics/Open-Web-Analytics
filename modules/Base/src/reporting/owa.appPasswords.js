import $ from 'jquery';
import { OWA } from './owa.format.js';
import { dialog } from './owa.dialog.js';

/**
 * The Add dialog on the Application Passwords screen (my_app_passwords.php).
 *
 * Add opens it; Create sends its form's fields, nonce included, as a JSON
 * object with fetch() to base.myAppPasswordCreateAjax (Core\Controller\Ajax),
 * which reads a JSON body only. The answer carries
 * the token, which the dialog shows once, and the new password's row
 * is added to the roster behind it.
 *
 * Nothing is posted to the page itself, so reloading it repeats nothing.
 */

/** The error when the server gives none. */
function fallbackError() {

    return OWA.l( 'The application password could not be created.' );
}

/** A roster row for a password just made, from the page's own row template. */
function addRow( made ) {

    var template = document.getElementById( 'owa_appPasswordRowTemplate' );
    var $row = $( template.content.firstElementChild.cloneNode( true ) );

    $row.attr( 'data-lookup-id', made.lookup_id );
    $row.find( '[data-field="name"]' ).text( made.name );
    $row.find( '[data-field="scope"]' ).text( made.scope_label );
    $row.find( '[data-field="created"]' ).text( made.created_display );
    $row.find( '[data-field="lookup_id"]' ).val( made.lookup_id );
    $row.find( '.owa_appPasswordRevoke' ).attr( 'data-owa-confirm-body',
        OWA.util.sprintf( OWA.l( 'Anything using “%s” stops working immediately.' ), made.name ) );

    // Newest first, as the server draws them.
    $( 'table.owa_appPasswords tbody' ).prepend( $row );
    $( 'table.owa_appPasswords' ).prop( 'hidden', false );
    $( '.owa_appPasswordsNone' ).prop( 'hidden', true );
}

// Made the first time Add is used, and opened again each time after.
var addDialog = null;

function openAddDialog( opener ) {

    var $dialog = $( '#owa_appPasswordDialog' );
    var $form   = $dialog.find( '.owa_appPasswordForm' );
    var $result = $dialog.find( '.owa_appPasswordResult' );
    var $error  = $dialog.find( '.owa_appPasswordError' );
    var busy    = false;

    $form.prop( 'hidden', false ).get( 0 ).reset();
    $result.prop( 'hidden', true );
    $error.prop( 'hidden', true ).text( '' );
    $dialog.find( '.owa_appPasswordToken' ).val( '' );

    function showError( text ) {

        $error.text( text ).prop( 'hidden', false );
    }

    function create() {

        if ( busy ) { return; }

        var name = $.trim( $form.find( '[name="name"]' ).val() );

        if ( ! name ) {

            showError( OWA.l( 'Give the application password a name.' ) );
            $form.find( '[name="name"]' ).trigger( 'focus' );
            return;
        }

        if ( ! $form.find( '[name="password"]' ).val() ) {

            showError( OWA.l( 'Enter your password.' ) );
            $form.find( '[name="password"]' ).trigger( 'focus' );
            return;
        }

        busy = true;
        $error.prop( 'hidden', true );
        $( '.owa_appPasswordCreate' ).prop( 'disabled', true );

        var form = $form.get( 0 );

        fetch( form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify( Object.fromEntries( new FormData( form ) ) )
        } )
            .then( function ( r ) {

                return r.json().catch( function () { return {}; } ).then( function ( json ) {

                    return { ok: r.ok, json: json };
                } );
            } )
            .then( function ( res ) {

                if ( ! res.ok || ! res.json.data || ! res.json.data.token ) {

                    showError( res.json.error || fallbackError() );

                    if ( res.json.error && $form.find( '[name="password"]' ).val() ) {

                        $form.find( '[name="password"]' ).val( '' ).trigger( 'focus' );
                    }

                    return;
                }

                $form.find( '[name="password"]' ).val( '' );

                var made = res.json.data;

                addRow( made );

                $form.prop( 'hidden', true );
                $result.find( '.owa_appPasswordResultName' ).text( made.name );
                $result.prop( 'hidden', false );
                addDialog.setButtons( doneButtons );
                $result.find( '.owa_appPasswordToken' ).val( made.token ).trigger( 'focus' ).trigger( 'select' );
            } )
            .catch( function () {

                showError( fallbackError() );
            } )
            .then( function () {

                busy = false;
                $( '.owa_appPasswordCreate' ).prop( 'disabled', false );
            } );
    }

    var createButtons = [
        {
            text: OWA.l( 'Cancel' ),
            className: 'owa-button owa-button-quiet owa_appPasswordCancel',
            click: function ( d ) { d.close(); }
        },
        {
            text: OWA.l( 'Create' ),
            className: 'owa-button owa_appPasswordCreate',
            click: create
        }
    ];

    var doneButtons = [
        {
            text: OWA.l( 'Done' ),
            className: 'owa-button owa_appPasswordDone',
            click: function ( d ) { d.close(); }
        }
    ];

    // Enter in a field. With two fields and no submit button the browser
    // no longer submits the form itself (implicit submission), so Enter is
    // handled here; the submit handler stays for anything that submits it.
    $form.off( 'submit.owaAppPassword' ).on( 'submit.owaAppPassword', function ( event ) {

        event.preventDefault();
        create();
    } );

    $form.off( 'keydown.owaAppPassword' ).on( 'keydown.owaAppPassword', 'input', function ( event ) {

        if ( event.key === 'Enter' ) {

            event.preventDefault();
            create();
        }
    } );

    if ( ! addDialog ) {

        // Wide enough to show a whole token.
        addDialog = dialog( $dialog, {
            width: 560,
            className: 'owa_confirmDialogFrame owa_appPasswordDialogFrame',
            onClose: function () {

                // The token is gone from the page once the dialog is.
                $dialog.find( '.owa_appPasswordToken' ).val( '' );
            }
        } );
    }

    addDialog.setButtons( createButtons );
    addDialog.open( opener );

    $form.find( '[name="name"]' ).trigger( 'focus' );
}

$( function () {

    $( document ).on( 'click', '.owa_appPasswordAdd', function ( event ) {

        event.preventDefault();
        openAddDialog( this );
    } );
} );

export { OWA };
