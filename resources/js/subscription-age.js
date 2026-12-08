export function setupAgeKeys(form) {
    const generate = form.querySelector('[data-generate-age]');
    const dialog = form.parentElement.querySelector('[data-age-dialog]');
    const secret = dialog.querySelector('textarea');
    const copyStatus = dialog.querySelector('[data-age-copy-status]');
    const status = form.querySelector('[data-age-status]');
    let recipient = '';
    let generation = 0;

    function clear() {
        generation++;
        secret.value = '';
        recipient = '';
        copyStatus.textContent = '';
    }

    generate.hidden = false;
    generate.addEventListener('click', async () => {
        generate.disabled = true;
        const current = ++generation;
        try {
            const { generateX25519Identity, identityToRecipient } = await import('age-encryption');
            const identity = await generateX25519Identity();
            const publicKey = await identityToRecipient(identity);
            if (current !== generation) return;
            recipient = publicKey;
            secret.value = identity;
            dialog.showModal();
        } catch {
            clear();
            status.textContent = '本设备无法生成密钥，请从客户端导入公钥。';
        } finally {
            generate.disabled = false;
        }
    });
    dialog.querySelector('[data-copy-age]').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(secret.value);
            copyStatus.textContent = '私钥已复制。';
        } catch {
            secret.select();
            copyStatus.textContent = '请手动复制选中的私钥。';
        }
    });
    dialog.querySelector('[data-use-age]').addEventListener('click', () => {
        form.elements.age_public_key.value = recipient;
        status.textContent = '公钥已填入，保存订阅设置后生效。';
        closeDialog();
    });
    function closeDialog() {
        clear();
        dialog.close();
    }
    dialog.querySelector('[data-cancel-age]').addEventListener('click', closeDialog);
    dialog.addEventListener('cancel', clear);
    window.addEventListener('pagehide', () => {
        clear();
        if (dialog.open) dialog.close();
    });
}
