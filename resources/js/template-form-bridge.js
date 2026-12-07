export function createTemplateFormBridge({ form, source, value, readEditor }) {
    source.hidden = true;
    source.disabled = true;
    source.required = false;
    value.disabled = false;
    value.value = source.value;

    const update = (body) => {
        value.value = body;
    };
    form.addEventListener('submit', () => update(readEditor()));

    return { update };
}
