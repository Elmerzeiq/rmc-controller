(() => {
    const bootstrap = window.bootstrap;

const toggle = document.querySelector('[data-sidebar-toggle]'),
    sidebar = document.querySelector('.sidebar'),
    overlay = document.querySelector('.sidebar-overlay');
function closeSidebar() {
    sidebar?.classList.remove('mobile-open');
    overlay?.classList.remove('visible');
}
toggle?.addEventListener('click', () => {
    sidebar?.classList.toggle('mobile-open');
    overlay?.classList.toggle('visible');
});
overlay?.addEventListener('click', closeSidebar);
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeSidebar();
});
let confirmedForm = null;
const modalEl = document.getElementById('confirmModal');
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (form.dataset.confirm && !form.dataset.confirmed && modalEl) {
        e.preventDefault();
        confirmedForm = form;
        modalEl.querySelector('[data-confirm-message]').textContent = form.dataset.confirm;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        return;
    }
    if (!e.defaultPrevented)
        form.querySelectorAll('button[type=submit]').forEach((button) => {
            button.disabled = true;
            button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Memproses…';
        });
});
document.querySelector('[data-confirm-accept]')?.addEventListener('click', () => {
    if (!confirmedForm) return;
    confirmedForm.dataset.confirmed = '1';
    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    confirmedForm.requestSubmit();
});
document.querySelectorAll('[data-import-form]').forEach((form) => {
    const mode = form.querySelector('[name=mode]');
    const base = form.querySelector('[name=base_month]');
    const end = form.querySelector('[name=end_month]');
    const fieldset = form.querySelector('[data-upload-fields]');
    const link = form.querySelector('[data-template-link]');
    let previousBase = base.value;
    function update() {
        if (!end.value || end.value === previousBase || end.value < base.value) end.value = base.value;
        previousBase = base.value;
        end.min = base.value;
        const ready = base.value && end.value && base.value <= end.value && ['upsert', 'continue', 'revise'].includes(mode.value);
        fieldset.disabled = !ready;
        form.querySelector('[data-upload-hint]').hidden = !!ready;
        if (link) {
            link.classList.toggle('disabled', !ready);
            const url = new URL(link.dataset.templateLink, window.location.origin);
            url.searchParams.set('base_month', base.value);
            url.searchParams.set('end_month', end.value);
            link.href = url.toString();
        }
    }
    [mode, base, end].forEach((input) => {
        input.addEventListener('input', update);
        input.addEventListener('change', update);
    });
    update();
});

document.querySelectorAll('[data-bs-toggle=tooltip]').forEach((el) => new bootstrap.Tooltip(el));

function uppercaseInput(input) {
    const uppercase = input.value.toUpperCase();
    if (uppercase === input.value) return;
    const start = input.selectionStart;
    const end = input.selectionEnd;
    input.value = uppercase;
    if (start !== null && end !== null) input.setSelectionRange(start, end);
}

document.querySelectorAll('input[data-uppercase]').forEach(uppercaseInput);
['input', 'change'].forEach((eventName) => {
    document.addEventListener(eventName, (event) => {
        if (!event.isComposing && event.target instanceof HTMLInputElement && event.target.matches('[data-uppercase]')) {
            uppercaseInput(event.target);
        }
    });
});

document.addEventListener('click', (event) => {
    const option = event.target.closest('[data-category-option]');
    if (!option) return;
    const input = option.closest('[data-category-combobox]')?.querySelector('[name="category"]');
    if (!input) return;
    input.value = option.dataset.categoryOption;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    input.focus();
});

document.querySelectorAll('[data-ci-details-toggle]').forEach((button) => {
    const report = button.closest('[data-import-calculation-report]');
    if (!report) return;
    button.addEventListener('click', () => {
        const expanded = report.classList.toggle('ci-show-details');
        button.setAttribute('aria-pressed', String(expanded));
    });
});

})();
