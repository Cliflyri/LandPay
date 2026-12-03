const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../resources/views/portal/make-payment/simple.blade.php'), 'utf8');
const send = source.slice(source.indexOf("    document.querySelectorAll('[data-send-payment]')"), source.indexOf("    document.querySelectorAll('[data-cancel-notice]')"))
    .replace(/@json\([^\n]+\)/g, () => "'Pay $'");
const cancel = source.slice(source.indexOf("    document.addEventListener('click', async event =>"), source.indexOf('    async function copyPaymentHandle'));

function setup(method, fetch, tokenize, pending = null) {
    let handler;
    const note = { value: 'Payment under another name' }, drawer = { hidden: false };
    const panel = {
        querySelector: s => s.includes('overpayment') ? null : s.includes('client_note') ? note : drawer,
        querySelectorAll: () => [],
    };
    const button = { disabled: false, closest: () => panel };
    const state = { alerts: [], submissions: 0, banners: 0, note, drawer, button };
    const context = {
        document: { querySelectorAll: () => [button] },
        cents: Number, amount: { value: '100.00', focus() {} },
        plan: { selectedOptions: [{ dataset: { openCents: '100' } }] },
        method: { value: method }, squareLandPay: true, pendingSquareToken: pending,
        squareCard: { tokenize }, fetch, FormData: class {}, csrf: 'test',
        form: { action: '/payment', submit: () => state.submissions++ },
        alert: message => state.alerts.push(message),
        appendNotification: () => state.banners++,
    };
    button.addEventListener = (event, callback) => handler = callback;
    vm.runInNewContext(send, context);
    return { ...state, context, run: () => handler(), state };
}

for (const failure of ['connection', 'json', 'html']) {
    test('notification ' + failure + ' failure restores button and keeps draft', async () => {
        let calls = 0;
        const fixture = setup('zelle', async () => {
            calls++;
            if (failure === 'connection') throw Error('offline');
            return { ok: true, headers: { get: () => failure === 'html' ? 'text/html' : 'application/json' }, json: async () => { throw Error('invalid JSON'); } };
        });
        await fixture.run();
        assert.equal(fixture.button.disabled, false);
        assert.equal(fixture.note.value, 'Payment under another name');
        assert.equal(fixture.drawer.hidden, false);
        assert.equal(fixture.context.amount.value, '100.00');
        assert.match(fixture.alerts[0], /Refresh the page to check/);
        assert.equal(calls, 1); // Never automatically retry a possibly accepted request.
    });
}
test('card preparation error restores button without submitting a charge', async () => {
    const f = setup('card', null, async () => { throw Error('offline'); });
    await f.run();
    assert.equal(f.button.disabled, false);
    assert.equal(f.state.submissions, 0);
    assert.match(f.alerts[0], /Nothing was submitted yet/);
});
test('confirmed card submission remains locked against a second click', async () => {
    const f = setup('card', null, null, 'prepared-token');
    await f.run();
    await f.run();
    assert.equal(f.button.disabled, true);
    assert.equal(f.state.submissions, 1);
});
test('successful notification still clears draft and displays confirmation', async () => {
    const f = setup('zelle', async () => ({ ok: true, headers: { get: () => 'application/json' }, json: async () => ({ intent_id: 'test' }) }));
    await f.run();
    assert.equal(f.button.disabled, false);
    assert.equal(f.note.value, '');
    assert.equal(f.drawer.hidden, true);
    assert.equal(f.state.banners, 1);
});
test('cancellation connection error restores button and warns of uncertain result', async () => {
    let handler, calls = 0;
    const button = { disabled: false, dataset: { cancelPaymentNotification: '/cancel' } }, alerts = [];
    vm.runInNewContext(cancel, {
        document: { addEventListener: (event, callback) => handler = callback },
        csrf: 'test', alert: message => alerts.push(message),
        fetch: async () => { calls++; throw Error('offline'); },
    });
    await handler({ target: { closest: () => button } });
    assert.equal(button.disabled, false);
    assert.equal(calls, 1);
    assert.match(alerts[0], /Refresh the page to check/);
});
