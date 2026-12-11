import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

function setupNodeCertificateSelector(initialIndex = 0) {
    const handlers = {};
    const options = [
        { value: '', dataset: {} },
        { value: '10', dataset: { selfSigned: '1' } },
        { value: '11', dataset: {} },
    ];
    const select = {
        options,
        selectedIndex: initialIndex,
        get value() { return this.options[this.selectedIndex].value; },
        addEventListener(event, handler) { handlers[event] = handler; },
    };
    const legacyTlsFiles = { hidden: false, disabled: false };
    const warning = { hidden: true };
    const document = {
        querySelector(selector) {
            if (selector === '#certificate_id') { return select; }
            if (selector === '[data-legacy-tls-files]') { return legacyTlsFiles; }
            if (selector === '[data-self-signed-warning]') { return warning; }
            return null;
        },
        querySelectorAll() { return []; },
    };
    vm.runInNewContext(source, { document, navigator: {} });

    return { handlers, legacyTlsFiles, select, warning };
}

test('selecting a self-signed certificate shows the MITM alert without blocking submission', () => {
    const ui = setupNodeCertificateSelector(0);

    assert.equal(ui.legacyTlsFiles.hidden, false);
    assert.equal(ui.legacyTlsFiles.disabled, false);
    assert.equal(ui.warning.hidden, true);

    ui.select.selectedIndex = 1;
    ui.handlers.change();
    assert.equal(ui.legacyTlsFiles.hidden, true);
    assert.equal(ui.legacyTlsFiles.disabled, true);
    assert.equal(ui.warning.hidden, false);

    ui.select.selectedIndex = 2;
    ui.handlers.change();
    assert.equal(ui.legacyTlsFiles.hidden, true);
    assert.equal(ui.legacyTlsFiles.disabled, true);
    assert.equal(ui.warning.hidden, true);

    ui.select.selectedIndex = 0;
    ui.handlers.change();
    assert.equal(ui.legacyTlsFiles.hidden, false);
    assert.equal(ui.legacyTlsFiles.disabled, false);
    assert.equal(ui.warning.hidden, true);
});

test('editing a node with a self-signed certificate keeps the MITM alert visible on load', () => {
    const ui = setupNodeCertificateSelector(1);

    assert.equal(ui.legacyTlsFiles.hidden, true);
    assert.equal(ui.warning.hidden, false);
});
