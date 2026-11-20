(() => {
    const bootstrap = window.bootstrap;

const desktopToggle = document.querySelector('[data-sidebar-desktop-toggle]');
const sidebarPreferenceKey = 'rmc-sidebar-hidden';
let desktopSidebarHidden = false;
try {
    desktopSidebarHidden = window.localStorage.getItem(sidebarPreferenceKey) === 'true';
} catch (error) {
    console.warn('Preferensi sidebar tidak dapat dibaca.', error);
}
document.body.classList.toggle('sidebar-desktop-hidden', desktopSidebarHidden);
function updateDesktopSidebarToggle() {
    if (!desktopToggle) return;
    const hidden = document.body.classList.contains('sidebar-desktop-hidden');
    const label = hidden ? 'Tampilkan navigasi' : 'Sembunyikan navigasi';
    desktopToggle.setAttribute('aria-pressed', String(hidden));
    desktopToggle.setAttribute('aria-label', label);
    desktopToggle.setAttribute('title', label);
}
updateDesktopSidebarToggle();
desktopToggle?.addEventListener('click', () => {
    const hidden = document.body.classList.toggle('sidebar-desktop-hidden');
    updateDesktopSidebarToggle();
    try {
        window.localStorage.setItem(sidebarPreferenceKey, String(hidden));
    } catch (error) {
        console.warn('Preferensi sidebar tidak dapat disimpan.', error);
    }
});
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

function parseBomPrice(value) {
    const cleaned = value.replace(/[^\d.,]/g, '');
    const decimalIndex = cleaned.lastIndexOf(',');
    const integer = (decimalIndex === -1 ? cleaned : cleaned.slice(0, decimalIndex))
        .replace(/\D/g, '')
        .replace(/^0+(?=\d)/, '')
        .slice(0, 12);
    const fraction = decimalIndex === -1 ? '' : cleaned.slice(decimalIndex + 1).replace(/\D/g, '').slice(0, 6);

    return { integer: integer || '0', fraction, hasDecimal: decimalIndex !== -1 };
}

function formatBomPrice(value, trimFraction = false) {
    const { integer, fraction, hasDecimal } = parseBomPrice(value);
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const displayedFraction = trimFraction ? fraction.replace(/0+$/, '') : fraction;

    return grouped + (displayedFraction ? `,${displayedFraction}` : hasDecimal && !trimFraction ? ',' : '');
}

document.querySelectorAll('input[data-bom-price]').forEach((input) => {
    const initial = input.value.trim();
    const decimal = initial.match(/^(\d+)\.(\d{1,6})$/);
    input.value = formatBomPrice(decimal ? `${decimal[1]},${decimal[2]}` : initial, true);
    input.addEventListener('keydown', (event) => {
        if (event.key === '.') {
            event.preventDefault();
            input.setRangeText(',', input.selectionStart, input.selectionEnd, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (event.key.length === 1 && !/[\d,]/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
        }
    });
    input.addEventListener('paste', (event) => {
        event.preventDefault();
        const pasted = event.clipboardData.getData('text').trim();
        let normalized = pasted;
        if (pasted.includes(',')) {
            normalized = pasted.replace(/\./g, '');
        } else if (/^\d+\.\d{1,6}$/.test(pasted)) {
            const decimalIndex = pasted.lastIndexOf('.');
            normalized = `${pasted.slice(0, decimalIndex)},${pasted.slice(decimalIndex + 1)}`;
        } else {
            normalized = pasted.replace(/\./g, '');
        }
        input.setRangeText(normalized, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    input.addEventListener('input', () => {
        const caret = input.selectionStart ?? input.value.length;
        const digitsBeforeCaret = input.value.slice(0, caret).replace(/\D/g, '').length;
        const decimalBeforeCaret = input.value.slice(0, caret).includes(',');
        input.value = formatBomPrice(input.value);

        let nextCaret = 0;
        let digitsSeen = 0;
        while (nextCaret < input.value.length && digitsSeen < digitsBeforeCaret) {
            if (/\d/.test(input.value[nextCaret])) digitsSeen++;
            nextCaret++;
        }
        if (decimalBeforeCaret && input.value[nextCaret] === ',') nextCaret++;
        input.setSelectionRange(nextCaret, nextCaret);
    });
});

function formatGroupedInteger(value, maxDigits) {
    const integer = value.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, maxDigits);

    return integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

document.querySelectorAll('input[data-integer-group]').forEach((input) => {
    const maxDigits = Number(input.dataset.integerGroup);
    const initial = input.value.trim();
    const storedInteger = initial.match(/^(\d+)\.0+$/)?.[1] ?? initial;
    const hasFraction = /^\d+\.\d*[1-9]\d*$/.test(initial);
    if (!hasFraction) input.value = formatGroupedInteger(storedInteger, maxDigits);
    input.addEventListener('keydown', (event) => {
        if (event.key.length === 1 && !/\d/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
        }
    });
    input.addEventListener('paste', (event) => {
        event.preventDefault();
        const pasted = event.clipboardData.getData('text');
        input.setRangeText(pasted.replace(/\D/g, '').slice(0, maxDigits), input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    input.addEventListener('input', () => {
        const caret = input.selectionStart ?? input.value.length;
        const digitsBeforeCaret = input.value.slice(0, caret).replace(/\D/g, '').length;
        input.value = formatGroupedInteger(input.value, maxDigits);

        let nextCaret = 0;
        let digitsSeen = 0;
        while (nextCaret < input.value.length && digitsSeen < digitsBeforeCaret) {
            if (/\d/.test(input.value[nextCaret])) digitsSeen++;
            nextCaret++;
        }
        input.setSelectionRange(nextCaret, nextCaret);
    });
});

function formatGroupedDecimal(value, maxDigits, maxFractionDigits) {
    const cleaned = value.replace(/[^\d,]/g, '');
    const decimalIndex = cleaned.lastIndexOf(',');
    const rawInteger = decimalIndex === -1 ? cleaned : cleaned.slice(0, decimalIndex);
    const integer = rawInteger.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, maxDigits) || '0';
    const fraction = decimalIndex === -1
        ? ''
        : cleaned.slice(decimalIndex + 1).replace(/\D/g, '').slice(0, maxFractionDigits);
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    return grouped + (fraction ? `,${fraction}` : decimalIndex === -1 ? '' : ',');
}

document.querySelectorAll('input[data-grouped-decimal]').forEach((input) => {
    const maxDigits = Number(input.dataset.groupedDecimal);
    const initial = input.value.trim();
    const storedDecimal = initial.match(/^(\d+)\.(\d{1,6})$/);
    input.value = formatGroupedDecimal(
        storedDecimal ? `${storedDecimal[1]},${storedDecimal[2]}` : initial,
        maxDigits,
        4,
    ).replace(/(,\d*?)0+$/, '$1').replace(/,$/, '');
    input.addEventListener('keydown', (event) => {
        if (event.key === '.') {
            event.preventDefault();
            input.setRangeText(',', input.selectionStart, input.selectionEnd, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (event.key.length === 1 && !/[\d,]/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
        }
    });
    input.addEventListener('paste', (event) => {
        event.preventDefault();
        const pasted = event.clipboardData.getData('text').trim();
        let normalized = pasted;
        if (pasted.includes(',')) {
            normalized = pasted.replace(/\./g, '');
        } else if (/^\d+\.\d{1,4}$/.test(pasted)) {
            const decimalIndex = pasted.lastIndexOf('.');
            normalized = `${pasted.slice(0, decimalIndex)},${pasted.slice(decimalIndex + 1)}`;
        } else {
            normalized = pasted.replace(/\./g, '');
        }
        input.setRangeText(normalized, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    input.addEventListener('input', () => {
        const caret = input.selectionStart ?? input.value.length;
        const digitsBeforeCaret = input.value.slice(0, caret).replace(/\D/g, '').length;
        const decimalBeforeCaret = input.value.slice(0, caret).includes(',');
        input.value = formatGroupedDecimal(input.value, maxDigits, 4);

        let nextCaret = 0;
        let digitsSeen = 0;
        while (nextCaret < input.value.length && digitsSeen < digitsBeforeCaret) {
            if (/\d/.test(input.value[nextCaret])) digitsSeen++;
            nextCaret++;
        }
        if (decimalBeforeCaret && input.value[nextCaret] === ',') nextCaret++;
        input.setSelectionRange(nextCaret, nextCaret);
    });
});

document.addEventListener('submit', (event) => {
    if (!(event.target instanceof HTMLFormElement)) return;
    event.target.querySelectorAll('input[data-integer-group]').forEach((input) => {
        input.value = input.value.replace(/\D/g, '');
    });
    event.target.querySelectorAll('input[data-grouped-decimal]').forEach((input) => {
        input.value = input.value.replace(/\./g, '').replace(',', '.');
    });
    const price = event.target.querySelector('input[data-bom-price]');
    if (!price) return;
    const { integer, fraction } = parseBomPrice(price.value);
    price.value = integer + (fraction ? `.${fraction}` : '');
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
