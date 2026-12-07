import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

function setup(clipboard) {
    const handlers = {};
    const input = { type: 'password', value: 'https://example.com/personal-link', focus() { this.focused = true; }, select() { this.selected = true; } };
    const reveal = { disabled: true, setAttribute(name, value) { this[name] = value; }, addEventListener(event, handler) { handlers.reveal = handler; } };
    const copy = { disabled: true, addEventListener(event, handler) { handlers.copy = handler; } };
    const status = { textContent: '' };
    const section = { querySelector(selector) { return { input, '[data-reveal-link]': reveal, '[data-copy-link]': copy, '[role="status"]': status }[selector]; } };
    const document = {
        querySelector() { return null; },
        querySelectorAll(selector) {
            return selector === '[data-subscription-link]' ? [section] : [];
        },
    };
    vm.runInNewContext(source, { document, navigator: { clipboard } });
    return { handlers, input, reveal, copy, status };
}

function passwordSetup() {
    const handlers = {};
    const attrs = { 'aria-label': '显示密码', 'aria-pressed': 'false' };
    const input = { type: 'password' };
    const field = { querySelector(selector) { return selector === 'input' ? input : null; } };
    const button = {
        title: '',
        setAttribute(name, value) { attrs[name] = value; },
        addEventListener(event, handler) { handlers.toggle = handler; },
        closest(selector) { return selector === '[data-password-field]' ? field : null; },
    };
    const document = {
        querySelector() { return null; },
        querySelectorAll(selector) {
            return selector === '[data-password-toggle]' ? [button] : [];
        },
    };
    vm.runInNewContext(source, { document, navigator: {} });
    return { handlers, input, button, attrs };
}

test('password fields reveal and hide while updating the accessible label', () => {
    const ui = passwordSetup();
    assert.equal(ui.input.type, 'password');
    assert.equal(ui.attrs['aria-label'], '显示密码');
    assert.equal(ui.attrs['aria-pressed'], 'false');

    ui.handlers.toggle();
    assert.equal(ui.input.type, 'text');
    assert.equal(ui.attrs['aria-pressed'], 'true');
    assert.equal(ui.attrs['aria-label'], '隐藏密码');
    assert.equal(ui.button.title, '隐藏密码');

    ui.handlers.toggle();
    assert.equal(ui.input.type, 'password');
    assert.equal(ui.attrs['aria-pressed'], 'false');
    assert.equal(ui.attrs['aria-label'], '显示密码');
});

test('links stay concealed during a successful explicit copy and reveal toggles accessibly', async () => {
    let copied;
    const ui = setup({ async writeText(value) { copied = value; } });
    assert.equal(ui.copy.disabled, false);
    assert.equal(ui.reveal.disabled, false);
    assert.equal(copied, undefined);
    await ui.handlers.copy();
    assert.equal(copied, ui.input.value);
    assert.equal(ui.input.type, 'password');
    assert.match(ui.status.textContent, /已复制/);
    ui.handlers.reveal();
    assert.equal(ui.input.type, 'text');
    assert.equal(ui.reveal['aria-pressed'], 'true');
    ui.handlers.reveal();
    assert.equal(ui.input.type, 'password');
    assert.equal(ui.reveal['aria-pressed'], 'false');
});

for (const clipboard of [undefined, { async writeText() { throw new Error('Permission denied'); } }]) {
    test('unavailable or rejected clipboard offers a selected manual-copy fallback', async () => {
        const ui = setup(clipboard);
        await ui.handlers.copy();
        assert.equal(ui.input.type, 'text');
        assert.equal(ui.input.focused, true);
        assert.equal(ui.input.selected, true);
        assert.equal(ui.reveal['aria-pressed'], 'true');
        assert.match(ui.status.textContent, /请手动复制/);
    });
}
