import '../../modules/Base/src/reporting/owa.settingsoverride.js';

/**
 * The Override switch beside a setting rendered below the install
 * (SettingsForm::scopedField): on hides the inherited text and shows the
 * control, editable and focused; off puts the inherited value back, hides and
 * disables the control and shows the text again. The notes and the switch's
 * description follow.
 */

const ID = 'owa-setting-base-flag';

function render(checked) {
    document.body.innerHTML = `
        <label class="title" id="${ID}-title" for="${ID}">Flag</label>
        <div class="field owa-overridable">
            <div class="owa-overridable__value">
                <select name="config[base.flag]" id="${ID}" data-owa-inherited="1"${checked ? '' : ' disabled hidden'}>
                    <option value="0"${checked ? ' selected' : ''}>Off</option>
                    <option value="1"${checked ? '' : ' selected'}>On</option>
                </select>
                <output id="${ID}-inherited" aria-labelledby="${ID}-title" data-ui="setting-inherited"${checked ? ' hidden' : ''}>On</output>
                <span id="${ID}-note-inherit" data-owa-note-inherit="${ID}"${checked ? ' hidden' : ''}>Set at the install level.</span>
            </div>
            <label><input type="checkbox" role="switch" data-owa-override="${ID}" data-ui="setting-override" aria-label="Override Flag"
                aria-describedby="${checked ? `${ID}-note-override` : `${ID}-inherited ${ID}-note-inherit`}"${checked ? ' checked' : ''}> Override</label>
        </div>
        <div id="${ID}-note-override" data-owa-note-override="${ID}"${checked ? '' : ' hidden'}>Overrides the install level value of <code>On</code>.</div>`;

    return {
        control: document.getElementById(ID),
        sw: document.querySelector('[data-owa-override]'),
        text: document.querySelector('[data-ui="setting-inherited"]'),
        inherit: document.querySelector('[data-owa-note-inherit]'),
        override: document.querySelector('[data-owa-note-override]'),
    };
}

function flip(sw) {
    sw.checked = !sw.checked;
    sw.dispatchEvent(new Event('change', { bubbles: true }));
}

test('switching on hides the text and shows the control, editable and focused', () => {
    const el = render(false);

    flip(el.sw);

    expect(el.text.hidden).toBe(true);
    expect(el.control.hidden).toBe(false);
    expect(el.control.disabled).toBe(false);
    expect(el.control.value).toBe('1');
    expect(document.activeElement).toBe(el.control);
    expect(el.inherit.hidden).toBe(true);
    expect(el.override.hidden).toBe(false);
    expect(el.sw.getAttribute('aria-describedby')).toBe(`${ID}-note-override`);
});

test('switching off restores the inherited value, hides and disables the control, and shows the text', () => {
    const el = render(true);
    expect(el.control.value).toBe('0');

    flip(el.sw);

    expect(el.control.disabled).toBe(true);
    expect(el.control.hidden).toBe(true);
    expect(el.control.value).toBe('1');
    expect(el.text.hidden).toBe(false);
    expect(el.inherit.hidden).toBe(false);
    expect(el.override.hidden).toBe(true);
    expect(el.sw.getAttribute('aria-describedby')).toBe(`${ID}-inherited ${ID}-note-inherit`);
});

test('a value chosen while on is replaced by the inherited one when switched off', () => {
    const el = render(false);

    flip(el.sw);
    el.control.value = '0';
    flip(el.sw);

    expect(el.control.value).toBe('1');
    expect(el.text.textContent).toBe('On');
});

test('a refused post redrawn with the switch on shows the control until switched off', () => {
    const el = render(true);

    expect(el.control.hidden).toBe(false);
    expect(el.control.disabled).toBe(false);
    expect(el.text.hidden).toBe(true);

    flip(el.sw);

    expect(el.control.hidden).toBe(true);
    expect(el.text.hidden).toBe(false);
});

test('a switch naming no control is ignored', () => {
    document.body.innerHTML = '<input type="checkbox" data-owa-override="missing">';
    const sw = document.querySelector('input');

    expect(() => flip(sw)).not.toThrow();
});

/**
 * Rows under a control on the same screen (SettingsForm::scopedCell() cells
 * in a data-owa-inherits-from container) follow it; a row that overrides it
 * keeps its own value. A data-owa-enabled-when control is usable only while
 * the other has the value it names.
 */
function renderRows() {
    const cell = (id, overriding) => `
        <td data-owa-inherits-from="owa-setting-x-every">
            <div class="field owa-overridable">
                <select id="${id}" data-owa-inherited="0"${overriding ? '' : ' disabled hidden'}>
                    <option value="0"${overriding ? '' : ' selected'}>Off</option><option value="1"${overriding ? ' selected' : ''}>On</option>
                </select>
                <output id="${id}-inherited" data-ui="setting-inherited"${overriding ? ' hidden' : ''}>Off</output>
                <input type="checkbox" role="switch" data-owa-override="${id}"${overriding ? ' checked' : ''}>
            </div>
            <div data-owa-note-override="${id}"${overriding ? '' : ' hidden'}>Overrides the install level value of <code>Off</code>.</div>
        </td>`;

    document.body.innerHTML = `
        <select id="owa-setting-x-every"><option value="0" selected>Off</option><option value="1">On</option></select>
        <select id="owa-read-every" data-owa-enabled-when="owa-setting-x-every=1" disabled><option value="0" selected>Off</option><option value="1">On</option></select>
        <table><tr>${cell('row-a', false)}</tr><tr>${cell('row-b', true)}</tr></table>`;
}

function choose(select, value) {
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

test('rows that inherit show the new value at once; a row that overrides keeps its own', () => {
    renderRows();

    choose(document.getElementById('owa-setting-x-every'), '1');

    expect(document.getElementById('row-a-inherited').textContent).toBe('On');
    expect(document.getElementById('row-a').value).toBe('1');
    expect(document.getElementById('row-a').getAttribute('data-owa-inherited')).toBe('1');
    expect(document.getElementById('row-b').value).toBe('1');
    expect(document.querySelector('[data-owa-note-override="row-b"] code').textContent).toBe('On');

    choose(document.getElementById('owa-setting-x-every'), '0');

    expect(document.getElementById('row-a-inherited').textContent).toBe('Off');
    expect(document.getElementById('row-b').value).toBe('1');
});

test('a row switched off its override returns to the value it now inherits', () => {
    renderRows();

    choose(document.getElementById('owa-setting-x-every'), '1');

    const sw = document.querySelector('[data-owa-override="row-b"]');
    choose(document.getElementById('row-b'), '0');
    sw.checked = false;
    sw.dispatchEvent(new Event('change', { bubbles: true }));

    expect(document.getElementById('row-b').value).toBe('1');
});

test('a control enabled only while another has a value', () => {
    renderRows();

    const read = document.getElementById('owa-read-every');

    choose(document.getElementById('owa-setting-x-every'), '1');
    expect(read.disabled).toBe(false);

    choose(read, '1');
    choose(document.getElementById('owa-setting-x-every'), '0');

    expect(read.disabled).toBe(true);
    expect(read.value).toBe('0');
});

test('a part shown only while a control has a value', () => {
    document.body.innerHTML = `
        <select id="owa-type"><option value="serverless" selected>Serverless</option><option value="cluster">Cluster</option></select>
        <div id="serverless" data-owa-shown-when="owa-type=serverless"><input name="config[x.workgroup]"></div>
        <div id="cluster" data-owa-shown-when="owa-type=cluster" hidden><input name="config[x.cluster]"></div>`;

    choose(document.getElementById('owa-type'), 'cluster');

    expect(document.getElementById('serverless').hidden).toBe(true);
    expect(document.getElementById('cluster').hidden).toBe(false);

    choose(document.getElementById('owa-type'), 'serverless');

    expect(document.getElementById('serverless').hidden).toBe(false);
    expect(document.getElementById('cluster').hidden).toBe(true);
});
