/**
 * The Override switch on a setting rendered below the install.
 *
 * SettingsForm::scopedField() renders an inheriting setting as text showing the
 * value in force, with its control hidden and disabled and a switch beside it.
 * Switching it on hides the text and shows the control, enabled; switching it
 * off puts the inherited value back in the control and hides and disables it
 * again, so what the screen shows is what saving would leave in force. A
 * disabled control is not submitted, and the server reads the switch, not the
 * value, to decide whether this level holds one.
 *
 *   <select id="owa-setting-base-x" data-owa-inherited="1" disabled hidden>...</select>
 *   <output id="owa-setting-base-x-inherited">On</output>
 *   <span id="owa-setting-base-x-note-inherit" data-owa-note-inherit="owa-setting-base-x">Set at the install level.</span>
 *   <input type="checkbox" role="switch" data-owa-override="owa-setting-base-x"
 *          aria-describedby="owa-setting-base-x-inherited owa-setting-base-x-note-inherit">
 *   <div id="owa-setting-base-x-note-override" data-owa-note-override="owa-setting-base-x" hidden>
 *       Overrides the install level value of <code>On</code>.</div>
 *
 * The switch is described by whichever of the two states is showing.
 *
 * Delegated from the document, so a screen rendered after load is covered.
 */

/**
 * Apply one switch's state to its control, text and notes.
 *
 * @param {HTMLInputElement} sw
 */
export function applyOverride( sw ) {

    var id = sw.getAttribute( 'data-owa-override' );
    var control = id ? document.getElementById( id ) : null;

    if ( ! control ) {
        return;
    }

    var on = sw.checked;

    control.disabled = ! on;
    control.hidden = ! on;

    if ( ! on ) {
        control.value = control.getAttribute( 'data-owa-inherited' ) || '';
    }

    var text = document.getElementById( id + '-inherited' );
    var inherit = document.querySelector( '[data-owa-note-inherit="' + id + '"]' );
    var override = document.querySelector( '[data-owa-note-override="' + id + '"]' );

    if ( text ) {
        text.hidden = on;
    }

    if ( inherit ) {
        inherit.hidden = on;
    }

    if ( override ) {
        override.hidden = ! on;
    }

    var described = ( on ? [ override ] : [ text, inherit ] )
        .filter( function ( el ) { return el && el.id; } )
        .map( function ( el ) { return el.id; } )
        .join( ' ' );

    if ( described ) {
        sw.setAttribute( 'aria-describedby', described );
    }

    if ( on ) {
        control.focus();
    }
}

/**
 * Rows that inherit from a control on the same screen, such as a list of
 * Properties under the install's own value of the same setting
 * (SettingsForm::scopedCell()):
 *
 *   <td data-owa-inherits-from="owa-setting-redshift-cube_active">...a cell...</td>
 *
 * When that control changes, each such cell shows its new value as the one it
 * inherits: the inherited text, the value its control returns to, and the
 * value its override note names. A cell that overrides it keeps its own.
 *
 * @param {HTMLSelectElement|HTMLInputElement} source
 */
export function applyInherited( source ) {

    if ( ! source.id ) {
        return;
    }

    var shown = source.options && source.selectedIndex >= 0
        ? source.options[ source.selectedIndex ].text
        : source.value;

    document.querySelectorAll( '[data-owa-inherits-from="' + source.id + '"]' ).forEach( function ( cell ) {

        var control = cell.querySelector( '[data-owa-inherited]' );
        var text = cell.querySelector( '[data-ui="setting-inherited"]' );
        var code = cell.querySelector( '[data-owa-note-override] code' );
        var sw = cell.querySelector( 'input[data-owa-override]' );

        if ( control ) {
            control.setAttribute( 'data-owa-inherited', source.value );

            if ( sw && ! sw.checked ) {
                control.value = source.value;
            }
        }

        if ( text ) {
            text.textContent = shown;
        }

        if ( code ) {
            code.textContent = shown;
        }
    } );
}

/**
 * A control usable only while another has a value:
 *
 *   <select data-owa-enabled-when="owa-setting-redshift-cube_active=1">...</select>
 *
 * Disabled otherwise, and set back to its first option, so what the screen
 * shows is what saving would leave in force.
 *
 * @param {HTMLSelectElement|HTMLInputElement} source
 */
export function applyEnabledWhen( source ) {

    if ( ! source.id ) {
        return;
    }

    document.querySelectorAll( '[data-owa-enabled-when^="' + source.id + '="]' ).forEach( function ( dependent ) {

        var wanted = dependent.getAttribute( 'data-owa-enabled-when' ).slice( source.id.length + 1 );
        var on = source.value === wanted;

        dependent.disabled = ! on;

        if ( ! on && dependent.options ) {
            dependent.selectedIndex = 0;
        }
    } );
}

/**
 * Part of a form shown only while a control has a value:
 *
 *   <div data-owa-shown-when="owa_redshift_type=cluster">...</div>
 *
 * Hidden otherwise. What it holds still posts; the save decides what a hidden
 * part's values mean.
 *
 * @param {HTMLSelectElement|HTMLInputElement} source
 */
export function applyShownWhen( source ) {

    if ( ! source.id ) {
        return;
    }

    document.querySelectorAll( '[data-owa-shown-when^="' + source.id + '="]' ).forEach( function ( part ) {

        part.hidden = source.value !== part.getAttribute( 'data-owa-shown-when' ).slice( source.id.length + 1 );
    } );
}

if ( typeof document !== 'undefined' ) {

    document.addEventListener( 'change', function ( e ) {

        var t = e.target;

        if ( ! t || ! t.matches ) {
            return;
        }

        if ( t.matches( 'input[data-owa-override]' ) ) {
            applyOverride( t );
            return;
        }

        if ( t.id ) {
            applyInherited( t );
            applyEnabledWhen( t );
            applyShownWhen( t );
        }
    } );
}
