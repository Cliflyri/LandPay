const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('resources/views/admin/invoices/manual-create.blade.php','utf8');
const script = source.slice(source.indexOf('    const issueDate ='), source.indexOf('    const list ='))
    .replace('{{ $dueDays }}','5');
test('default due date tracks invoice date until overridden and resets on request', () => {
    const elements = {};
    for (const id of ['issue_date','due_date','due-date-manual','reset-due-date']) {
        elements[id] = {value:'', handlers:{}, addEventListener(event, callback) {this.handlers[event]=callback;}};
    }
    elements.issue_date.value='2026-12-29';
    elements['due-date-manual'].value='0';
    vm.runInNewContext(script,{document:{getElementById:id=>elements[id]}});
    assert.equal(elements.due_date.value,'2027-01-03');
    elements.due_date.value='2027-01-20';
    elements.due_date.handlers.input();
    elements.issue_date.value='2027-01-02';
    elements.issue_date.handlers.change();
    assert.equal(elements.due_date.value,'2027-01-20');
    elements['reset-due-date'].handlers.click();
    assert.equal(elements.due_date.value,'2027-01-07');
    assert.equal(elements['due-date-manual'].value,'0');
});
