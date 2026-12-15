import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

function setup(range = 'recent7') {
    const handlers = {};
    const select = {
        value: range,
        addEventListener(event, handler) { handlers[event] = handler; },
    };
    const makeField = (kind, value) => {
        const input = { disabled: false, value };
        return {
            dataset: { trafficRangeField: kind },
            hidden: false,
            input,
            querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; },
            querySelectorAll(selector) { return selector.split(/\s*,\s*/).includes('input') ? [input] : []; },
        };
    };
    const month = makeField('month', '2026-10');
    const custom = makeField('custom', '2026-10-01');
    const form = {
        submitted: 0,
        querySelector(selector) { return selector === '[data-traffic-range]' ? select : null; },
        querySelectorAll(selector) { return selector === '[data-traffic-range-field]' ? [month, custom] : []; },
        submit() { this.submitted += 1; },
    };
    const document = {
        querySelector(selector) { return selector === '[data-traffic-filter-form]' ? form : null; },
        querySelectorAll() { return []; },
    };
    vm.runInNewContext(source, { document, navigator: {} });

    return { custom, form, handlers, month, select };
}

test('traffic filters expose only relevant controls without losing values or auto-submitting', () => {
    const ui = setup();

    assert.equal(ui.month.hidden, true);
    assert.equal(ui.month.input.disabled, true);
    assert.equal(ui.custom.hidden, true);
    assert.equal(ui.custom.input.disabled, true);

    ui.select.value = 'month';
    ui.handlers.change();
    assert.equal(ui.month.hidden, false);
    assert.equal(ui.month.input.disabled, false);
    assert.equal(ui.custom.hidden, true);
    assert.equal(ui.custom.input.disabled, true);

    ui.select.value = 'custom';
    ui.handlers.change();
    assert.equal(ui.month.hidden, true);
    assert.equal(ui.month.input.disabled, true);
    assert.equal(ui.custom.hidden, false);
    assert.equal(ui.custom.input.disabled, false);
    assert.equal(ui.custom.input.value, '2026-10-01');

    ui.select.value = 'recent30';
    ui.handlers.change();
    assert.equal(ui.month.input.value, '2026-10');
    assert.equal(ui.custom.input.value, '2026-10-01');
    assert.equal(ui.form.submitted, 0);

    ui.select.value = 'month';
    ui.handlers.change();
    assert.equal(ui.month.input.value, '2026-10');
    assert.equal(ui.form.submitted, 0);
});

test('custom fields remain available on initial custom range', () => {
    const ui = setup('custom');

    assert.equal(ui.month.hidden, true);
    assert.equal(ui.custom.hidden, false);
    assert.equal(ui.custom.input.disabled, false);
});
