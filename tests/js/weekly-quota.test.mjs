import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

test('switching from unlimited to weekly requires a week but keeps the five-hour cap optional', () => {
    const field = () => ({
        container: {},
        closest() { return this.container; },
        addEventListener(name, handler) { this[name] = handler; },
    });
    const mode = { ...field(), value: 'never' };
    const unlimited = { ...field(), checked: true };
    const week = field();
    const window = { ...field(), value: '20', required: false };
    const elements = { '#quota_unlimited': unlimited, '#quota_gib': week, '#reset_mode': mode, '#five_hour_quota_gib': window };
    const document = { querySelector: selector => elements[selector] ?? null, querySelectorAll: () => [] };
    vm.runInNewContext(source, { document, navigator: {} });
    assert.equal(week.disabled, true);
    assert.equal(window.container.hidden, true);
    mode.value = 'weekly_monday';
    mode.change();
    assert.equal(unlimited.disabled, true);
    assert.equal(unlimited.container.hidden, true);
    assert.equal(week.disabled, false);
    assert.equal(week.required, true);
    assert.equal(window.container.hidden, false);
    assert.equal(window.disabled, false);
    assert.equal(window.required, false);
    mode.value = 'monthly_first_day';
    mode.change();
    assert.equal(window.disabled, true);
    assert.equal(window.value, '20');
    assert.equal(unlimited.container.hidden, false);
    assert.equal(week.disabled, true);
});
