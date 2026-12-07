import { EditorView, basicSetup } from 'codemirror';
import { indentWithTab } from '@codemirror/commands';
import { yaml } from '@codemirror/lang-yaml';
import { oneDark } from '@codemirror/theme-one-dark';
import { keymap } from '@codemirror/view';
import { createTemplateFormBridge } from './template-form-bridge.js';

export function mountTemplateEditor(source) {
    const form = source.closest('form');
    const value = form.querySelector('[data-template-value]');
    const shell = form.querySelector('[data-template-editor]');
    const mount = shell.querySelector('[data-template-editor-mount]');
    let bridge;
    const view = new EditorView({
        doc: source.value,
        parent: mount,
        extensions: [
            basicSetup,
            keymap.of([indentWithTab]),
            yaml(),
            oneDark,
            EditorView.lineWrapping,
            EditorView.contentAttributes.of({
                role: 'textbox',
                'aria-multiline': 'true',
                'aria-required': 'true',
                'aria-invalid': source.getAttribute('aria-invalid'),
                'aria-labelledby': 'template-body-label',
                'aria-describedby': 'template-hint template-editor-status',
                autocorrect: 'off',
                autocapitalize: 'off',
                autocomplete: 'off',
            }),
            EditorView.updateListener.of((update) => {
                if (update.docChanged) {
                    bridge?.update(update.state.doc.toString());
                }
            }),
        ],
    });

    bridge = createTemplateFormBridge({
        form,
        source,
        value,
        readEditor: () => view.state.doc.toString(),
    });
    shell.hidden = false;
    view.requestMeasure();

    return view;
}
