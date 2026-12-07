import assert from 'node:assert/strict';
import test from 'node:test';
import { createTemplateFormBridge } from '../../resources/js/template-form-bridge.js';

test('YAML enhancement replaces the fallback source and synchronizes the submitted body', () => {
    const handlers = {};
    const form = { addEventListener(event, handler) { handlers[event] = handler; } };
    const source = { value: 'proxies: {{nodes}}\n', hidden: false, disabled: false, required: true };
    const value = { value: '', disabled: true };
    let editorBody = source.value;

    const bridge = createTemplateFormBridge({
        form,
        source,
        value,
        readEditor: () => editorBody,
    });

    assert.equal(source.hidden, true);
    assert.equal(source.disabled, true);
    assert.equal(source.required, false);
    assert.equal(value.disabled, false);
    assert.equal(value.value, 'proxies: {{nodes}}\n');

    bridge.update('proxies: {{nodes}}\ndns:\n  enable: true\n');
    assert.equal(value.value, 'proxies: {{nodes}}\ndns:\n  enable: true\n');

    editorBody = 'proxies: {{nodes}}\ndns:\n  enable: false\n';
    handlers.submit();
    assert.equal(value.value, editorBody);
});
