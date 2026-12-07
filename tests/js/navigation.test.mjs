import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

function disclosure(current) {
    const handlers = {};
    const button = {
        attributes: { 'aria-expanded': 'true' },
        getAttribute(name) { return this.attributes[name]; },
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(event, handler) { handlers[event] = handler; },
    };
    const panel = { hidden: false };
    const group = {
        hasAttribute(name) { return current && name === 'data-current'; },
        querySelector(selector) {
            return { '[data-nav-group-toggle]': button, '.nav-group-links': panel }[selector] ?? null;
        },
    };

    return {
        button,
        handlers,
        panel,
        hasAttribute: group.hasAttribute,
        querySelector: group.querySelector,
    };
}

function setup({ mobile = true } = {}) {
    const handlers = {};
    const classes = new Set();
    const groups = [disclosure(true), disclosure(false)];
    const media = {
        matches: mobile,
        addEventListener(event, handler) { handlers.media = handler; },
    };
    const toggle = {
        hidden: true,
        attributes: { 'aria-expanded': 'false' },
        getAttribute(name) { return this.attributes[name]; },
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(event, handler) { handlers.navigation = handler; },
    };
    const sidebar = {
        dataset: {},
        classList: {
            toggle(name, force) {
                if (force) classes.add(name);
                else classes.delete(name);
            },
            contains(name) { return classes.has(name); },
        },
        querySelector(selector) { return selector === '[data-navigation-toggle]' ? toggle : null; },
    };
    const document = {
        querySelector(selector) { return selector === '[data-sidebar]' ? sidebar : null; },
        querySelectorAll(selector) { return selector === '[data-nav-group]' ? groups.map((group) => group) : []; },
    };
    const window = { matchMedia() { return media; } };
    vm.runInNewContext(source, { document, window, navigator: {} });

    return { groups, handlers, media, sidebar, toggle };
}

test('mobile navigation progressively collapses and synchronizes its expanded state', () => {
    const ui = setup();

    assert.equal(ui.toggle.hidden, false);
    assert.ok('collapsible' in ui.sidebar.dataset);
    assert.equal(ui.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(ui.sidebar.classList.contains('is-open'), false);

    ui.handlers.navigation();
    assert.equal(ui.toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(ui.sidebar.classList.contains('is-open'), true);

    ui.handlers.navigation();
    assert.equal(ui.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(ui.sidebar.classList.contains('is-open'), false);
});

test('navigation groups adapt to viewport and keep disclosure state accessible', () => {
    const ui = setup();
    const [current, other] = ui.groups;

    assert.equal(current.button.getAttribute('aria-expanded'), 'true');
    assert.equal(current.panel.hidden, false);
    assert.equal(other.button.getAttribute('aria-expanded'), 'false');
    assert.equal(other.panel.hidden, true);

    other.handlers.click();
    assert.equal(other.button.getAttribute('aria-expanded'), 'true');
    assert.equal(other.panel.hidden, false);
    current.handlers.click();
    assert.equal(current.button.getAttribute('aria-expanded'), 'false');
    assert.equal(current.panel.hidden, true);

    ui.media.matches = false;
    ui.handlers.media();
    assert.equal(current.button.getAttribute('aria-expanded'), 'true');
    assert.equal(current.panel.hidden, false);
    assert.equal(other.button.getAttribute('aria-expanded'), 'true');
    assert.equal(other.panel.hidden, false);

    ui.media.matches = true;
    ui.handlers.media();
    assert.equal(current.panel.hidden, false);
    assert.equal(other.panel.hidden, true);
});
