const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../../resources/views/portal/make-payment/simple.blade.php'), 'utf8');
const activateBody = source.slice(source.indexOf('    function activate(key)'), source.indexOf("    tabs.forEach(t =>\n        t.addEventListener('click'"));
test('switching methods submits only the active note and preserves note drafts', () => {
    const panels = ['zelle', 'card', 'cash_app'].map(key => ({
        dataset: { panel: key }, hidden: true,
        note: { disabled: true, value: key + ' payment instructions' },
        drawer: { hidden: true }, start: key === 'card' ? null : { hidden: false },
        querySelector(selector) {
            return selector === '[data-start-payment]' ? this.start : this.drawer;
        },
        querySelectorAll() { return [this.note]; },
    }));
    const activate = new Function('method', 'tabs', 'panels', 'sync', activateBody + '\nreturn activate;')({}, [], panels, () => {});
    for (const key of ['zelle', 'card', 'cash_app', 'zelle', 'card']) {
        activate(key);
        const active = panels.find(p => p.dataset.panel === key);
        // Offline notes become enabled when their notification drawer is opened.
        if (key !== 'card') active.note.disabled = false;
        const submitted = panels.filter(p => !p.note.disabled).map(p => p.note.value);
        assert.deepEqual(submitted, [key + ' payment instructions']);
    }
});
