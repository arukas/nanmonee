const ageSettings = document.querySelector('[data-age-settings]');
if (ageSettings) {
    import('./subscription-age.js').then(({ setupAgeKeys }) => setupAgeKeys(ageSettings));
}

const sidebar = document.querySelector('[data-sidebar]');
const navigationToggle = sidebar?.querySelector('[data-navigation-toggle]');
if (sidebar && navigationToggle) {
    sidebar.dataset.collapsible = '';
    navigationToggle.hidden = false;
    navigationToggle.addEventListener('click', () => {
        const open = navigationToggle.getAttribute('aria-expanded') !== 'true';
        navigationToggle.setAttribute('aria-expanded', String(open));
        sidebar.classList.toggle('is-open', open);
    });
}

const navigationGroups = document.querySelectorAll('[data-nav-group]');
if (navigationGroups.length > 0) {
    const navigationMedia = window.matchMedia('(max-width: 720px)');
    const setNavigationGroup = (group, open) => {
        const toggle = group.querySelector('[data-nav-group-toggle]');
        const links = group.querySelector('.nav-group-links');
        toggle.setAttribute('aria-expanded', String(open));
        links.hidden = !open;
    };
    const syncNavigationGroups = () => {
        navigationGroups.forEach((group) => {
            setNavigationGroup(group, !navigationMedia.matches || group.hasAttribute('data-current'));
        });
    };

    navigationGroups.forEach((group) => {
        const toggle = group.querySelector('[data-nav-group-toggle]');
        toggle.addEventListener('click', () => {
            setNavigationGroup(group, toggle.getAttribute('aria-expanded') !== 'true');
        });
    });
    navigationMedia.addEventListener('change', syncNavigationGroups);
    syncNavigationGroups();
}

const quotaUnlimited = document.querySelector('#quota_unlimited');

const trafficFilterForm = document.querySelector('[data-traffic-filter-form]');
if (trafficFilterForm) {
    const trafficRange = trafficFilterForm.querySelector('[data-traffic-range]');
    const trafficFields = trafficFilterForm.querySelectorAll('[data-traffic-range-field]');
    const syncTrafficFields = () => {
        trafficFields.forEach((field) => {
            const active = field.dataset.trafficRangeField === trafficRange.value;
            field.hidden = !active;
            field.querySelector('input, select, textarea').disabled = !active;
        });
    };

    trafficRange.addEventListener('change', syncTrafficFields);
    syncTrafficFields();
}

const certificateSource = document.querySelector('#source');
if (certificateSource) {
    const syncCertificateSource = () => {
        document.querySelectorAll('[data-certificate-source]').forEach((fields) => {
            fields.hidden = fields.disabled = !fields.dataset.certificateSource.split(' ').includes(certificateSource.value);
        });
    };
    certificateSource.addEventListener('change', syncCertificateSource);
    syncCertificateSource();
}

const certificateSelector = document.querySelector('#certificate_id');
const legacyTlsFiles = document.querySelector('[data-legacy-tls-files]');
const selfSignedWarning = document.querySelector('[data-self-signed-warning]');
if (certificateSelector) {
    const syncCertificateSelection = () => {
        if (legacyTlsFiles) {
            legacyTlsFiles.hidden = legacyTlsFiles.disabled = certificateSelector.value !== '';
        }
        if (selfSignedWarning) {
            const selectedOption = certificateSelector.options?.[certificateSelector.selectedIndex]
                ?? certificateSelector.selectedOptions?.[0]
                ?? null;
            selfSignedWarning.hidden = selectedOption?.dataset?.selfSigned !== '1';
        }
    };
    certificateSelector.addEventListener('change', syncCertificateSelection);
    syncCertificateSelection();
}

const nodeProtocol = document.querySelector('#protocol');
if (nodeProtocol) {
    const syncProtocolFields = () => {
        document.querySelectorAll('[data-node-protocol]').forEach((fields) => {
            fields.hidden = fields.disabled = !fields.dataset.nodeProtocol.split(' ').includes(nodeProtocol.value);
        });
    };
    nodeProtocol.addEventListener('change', syncProtocolFields);
    syncProtocolFields();
}

if (quotaUnlimited) {
    const quotaInput = document.querySelector('#quota_gib');
    const resetMode = document.querySelector('#reset_mode');
    const fiveHourInput = document.querySelector('#five_hour_quota_gib');
    const syncQuotaInput = () => {
        const weekly = resetMode.value === 'weekly_monday';
        quotaUnlimited.closest('.field').hidden = quotaUnlimited.disabled = weekly;
        fiveHourInput.closest('.field').hidden = fiveHourInput.disabled = !weekly;
        quotaInput.disabled = !weekly && quotaUnlimited.checked;
        quotaInput.required = !quotaInput.disabled;
    };

    resetMode.addEventListener('change', syncQuotaInput);
    quotaUnlimited.addEventListener('change', syncQuotaInput);
    syncQuotaInput();
}

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const input = button.closest('[data-password-field]')?.querySelector('input');
    if (!input) {
        return;
    }

    const setVisible = (visible) => {
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? '隐藏密码' : '显示密码');
        button.title = visible ? '隐藏密码' : '显示密码';
    };

    button.addEventListener('click', () => setVisible(input.type === 'password'));
});

const setCopyButtonState = (button, state) => {
    const labels = { pending: '复制中…', success: '已复制', error: '请手动复制' };
    const context = button.dataset.copyAriaLabel ?? button.getAttribute('aria-label') ?? '';
    const label = labels[state];
    const restoreFocus = state === 'pending'
        ? document.activeElement === button
        : button.dataset.copyRestoreFocus === 'true';

    button.dataset.copyAriaLabel = context;
    button.dataset.copyState = state;
    if (state === 'pending') {
        button.dataset.copyRestoreFocus = String(restoreFocus);
    }
    button.textContent = label;
    button.disabled = state === 'pending';
    button.setAttribute('aria-busy', String(state === 'pending'));
    button.setAttribute('aria-label', context ? `${label}（${context}）` : label);
    if (state !== 'pending') {
        if (restoreFocus && document.activeElement === document.body) {
            button.focus({ preventScroll: true });
        }
        delete button.dataset.copyRestoreFocus;
    }
};

document.querySelectorAll('[data-subscription-link]').forEach((section) => {
    const input = section.querySelector('input');
    const reveal = section.querySelector('[data-reveal-link]');
    const copy = section.querySelector('[data-copy-link]');
    const status = section.querySelector('[role="status"]');
    const showLink = (show) => {
        input.type = show ? 'text' : 'password';
        reveal.textContent = show ? '隐藏链接' : '显示链接';
        reveal.setAttribute('aria-pressed', String(show));
    };

    reveal.disabled = copy.disabled = false;
    reveal.addEventListener('click', () => showLink(input.type === 'password'));
    copy.addEventListener('click', async () => {
        setCopyButtonState(copy, 'pending');
        status.textContent = '正在请求复制…';
        try {
            await navigator.clipboard.writeText(input.value);
            setCopyButtonState(copy, 'success');
            status.textContent = '订阅链接已复制，请粘贴到对应客户端。';
        } catch {
            showLink(true);
            input.focus();
            input.select();
            setCopyButtonState(copy, 'error');
            status.textContent = '自动复制未成功，链接已选中，请手动复制。';
        }
    });
});

document.querySelectorAll('[data-copy-value]').forEach((button) => {
    const value = document.getElementById(button.dataset.copyValue);
    const status = document.querySelector('[data-copy-status]');

    button.addEventListener('click', async () => {
        setCopyButtonState(button, 'pending');
        status.textContent = '正在请求复制…';
        try {
            await navigator.clipboard.writeText(value.value);
            setCopyButtonState(button, 'success');
            status.textContent = '已复制。';
        } catch {
            value.focus();
            value.select();
            setCopyButtonState(button, 'error');
            status.textContent = '内容已选中，请手动复制。';
        }
    });
});

const templateSource = document.querySelector('[data-template-source][data-editor-language="yaml"]');
if (templateSource) {
    import('./template-editor.js')
        .then(({ mountTemplateEditor }) => mountTemplateEditor(templateSource))
        .catch((error) => console.error('YAML 编辑器加载失败，已保留文本编辑模式。', error));
}
