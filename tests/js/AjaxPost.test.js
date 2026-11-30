import { postAjax } from '../../modules/Base/src/reporting/owa.ajax.js';

/**
 * A POST to an Ajax action (owa.ajax.js): the body as JSON with the nonce,
 * and the answer's status and { data, error }.
 */

afterEach(() => {
    delete global.fetch;
});

test('the body is JSON with the nonce, sent with the session', async () => {
    global.fetch = jest.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: { a: 1 }, error: null }) }));

    const r = await postAjax('/index.php?owa_do=base.exampleAjax', 'n1', { id: '7' });

    expect(global.fetch).toHaveBeenCalledWith('/index.php?owa_do=base.exampleAjax', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: '{"id":"7","nonce":"n1"}',
    });
    expect(r).toEqual({ ok: true, status: 200, json: { data: { a: 1 }, error: null } });
});

test('a body that is not JSON answers {}, with the status', async () => {
    global.fetch = jest.fn(() => Promise.resolve({ ok: false, status: 502, json: () => Promise.reject(new SyntaxError('x')) }));

    expect(await postAjax('/x', 'n')).toEqual({ ok: false, status: 502, json: {} });
});
