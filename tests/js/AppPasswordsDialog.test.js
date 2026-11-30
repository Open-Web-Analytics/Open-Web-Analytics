// The dialog imports jQuery as the default; babel-jest's interop needs jQuery
// marked an ES module and its own default for that to be callable.
jest.mock('jquery', () => {
    const jq = jest.requireActual('jquery');
    jq.__esModule = true;
    jq.default = jq;
    return jq;
});

const $ = require('jquery');

global.jQuery = global.$ = $;
window.jQuery = window.$ = $;

import '../../modules/Base/src/reporting/owa.appPasswords.js';

/**
 * The Add dialog on the Application Passwords screen (owa.appPasswords.js),
 * on markup shaped as my_app_passwords.php draws it: what Create sends, and
 * the row it adds for the password made.
 */

beforeAll(() => {
    HTMLDialogElement.prototype.showModal = function () {
        this.setAttribute('open', '');
    };
    HTMLDialogElement.prototype.close = function () {
        this.removeAttribute('open');
    };
});

afterEach(() => {
    document.body.innerHTML = '';
    delete global.fetch;
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

const MADE = {
    token: 'abcdefghijklABCDEFGHIJKLMNOPQRSTUVWXYZ012345',
    lookup_id: 'abcdefghijkl',
    name: 'Export script',
    created_at: 1700000000,
    created_display: '2023-11-14 22:13',
};

function screen() {
    document.body.innerHTML = `
        <button type="button" class="owa-button owa_appPasswordAdd">Add Application Password</button>
        <table class="management owa_appPasswords" hidden><tbody></tbody></table>
        <p class="owa_appPasswordsNone">You have no application passwords.</p>
        <template id="owa_appPasswordRowTemplate">
            <tr data-lookup-id="">
                <td data-field="name"></td>
                <td data-field="created"></td>
                <td>Never</td>
                <td></td>
                <td><form method="post"><input type="hidden" name="lookup_id" data-field="lookup_id" value="">
                    <button type="submit" class="owa_appPasswordRevoke" data-owa-confirm-body="">Revoke</button></form></td>
            </tr>
        </template>
        <div id="owa_appPasswordDialog" title="Add an application password" hidden>
            <form method="post" class="owa_appPasswordForm" novalidate action="/index.php?owa_do=base.myAppPasswordCreateAjax">
                <input type="hidden" name="nonce" value="n0nce">
                <input type="text" id="owa_appPasswordName" name="name">
                <input type="password" id="owa_appPasswordConfirm" name="password">
            </form>
            <div class="owa_appPasswordResult" hidden>
                <strong class="owa_appPasswordResultName"></strong>
                <input type="text" readonly class="owa_appPasswordToken">
            </div>
            <p class="owa_appPasswordError" hidden></p>
        </div>`;
}

test('Create sends the name, the password and the nonce, and the new password is added to the roster', async () => {
    screen();

    global.fetch = jest.fn(() => Promise.resolve({
        ok: true,
        json: () => Promise.resolve({ data: MADE, error: null }),
    }));

    // The click handler is bound when the page is ready.
    await tick();
    await tick();

    $('.owa_appPasswordAdd').trigger('click');
    $('#owa_appPasswordName').val('Export script');
    $('#owa_appPasswordConfirm').val('my password');
    $('.owa_appPasswordCreate').trigger('click');

    await tick();
    await tick();

    expect(global.fetch).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.fetch.mock.calls[0][1].body))
        .toEqual({ nonce: 'n0nce', name: 'Export script', password: 'my password' });

    expect($('.owa_appPasswordToken').val()).toBe(MADE.token);

    const $row = $('table.owa_appPasswords tbody tr');

    expect($row).toHaveLength(1);
    expect($row.attr('data-lookup-id')).toBe(MADE.lookup_id);
    expect($row.find('td').map((i, td) => $(td).text().trim()).get().slice(0, 3))
        .toEqual(['Export script', '2023-11-14 22:13', 'Never']);
    expect($row.find('[data-field="lookup_id"]').val()).toBe(MADE.lookup_id);
    expect($row.find('.owa_appPasswordRevoke').attr('data-owa-confirm-body')).toContain('Export script');
    expect($('table.owa_appPasswords').prop('hidden')).toBe(false);
    expect($('.owa_appPasswordsNone').prop('hidden')).toBe(true);
});
