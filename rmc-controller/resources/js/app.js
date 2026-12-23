import * as bootstrap from 'bootstrap';

if (document.querySelector('form[action$="/logout"]')) {
    window.addEventListener('pagehide', (event) => {
        if (event.persisted) document.documentElement.style.visibility = 'hidden';
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });
}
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

// Excel-like sizing for the Master SO table. Preferences are scoped to this table.
document.querySelectorAll('[data-sales-orders-table][data-table-key]').forEach((container) => {
    const table = container.querySelector('table');
    if (!table?.tHead || !table.tBodies.length) return;
    const key = `rmc-table-size:${container.dataset.tableKey}`;
    let saved = {};
    try {
        saved = JSON.parse(localStorage.getItem(key) || '{}') || {};
    } catch (error) {
        console.warn('Ukuran tabel SO tidak dapat dibaca.', error);
    }
    const headers = Array.from(table.tHead.rows[0].cells);
    const bodyRows = Array.from(table.tBodies[0].rows);
    const controls = table.closest('[data-column-filters]')?.parentElement;
    const columnKey = (cell, index) => cell.dataset.columnFilterField || (index === 0 ? '_number' : index === headers.length - 1 ? '_actions' : `column-${index}`);
    const persist = () => {
        try { localStorage.setItem(key, JSON.stringify(saved)); }
        catch (error) { console.warn('Ukuran tabel SO tidak dapat disimpan.', error); }
    };
    const apply = () => {
        headers.forEach((header, index) => {
            const width = saved.columns?.[columnKey(header, index)];
            header.style.width = width ? `${width}px` : '';
            header.style.minWidth = width ? `${width}px` : '';
            header.style.maxWidth = width ? `${width}px` : '';
            Array.from(table.rows).slice(1).forEach((row) => {
                const cell = row.cells[index];
                if (!cell) return;
                cell.style.width = width ? `${width}px` : '';
                cell.style.minWidth = width ? `${width}px` : '';
                cell.style.maxWidth = width ? `${width}px` : '';
            });
        });
        bodyRows.forEach((row, index) => { row.style.height = saved.rows?.[index] ? `${saved.rows[index]}px` : ''; });
        table.classList.toggle('so-wrap-text', saved.wrap === true);
        const wrap = controls?.querySelector('[data-so-table-wrap]');
        wrap?.setAttribute('aria-pressed', String(saved.wrap === true));
        wrap?.classList.toggle('active', saved.wrap === true);
    };
    const addHandle = (cell, type, index) => {
        const handle = document.createElement('span');
        handle.className = `so-resize-handle so-resize-${type}`;
        handle.setAttribute('role', 'separator');
        handle.setAttribute('aria-orientation', type === 'column' ? 'vertical' : 'horizontal');
        handle.setAttribute('aria-label', type === 'column' ? `Ubah lebar kolom ${index + 1}` : `Ubah tinggi baris ${index + 1}`);
        handle.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            event.stopPropagation();
            const startX = event.clientX, startY = event.clientY;
            const startSize = type === 'column' ? cell.getBoundingClientRect().width : cell.parentElement.getBoundingClientRect().height;
            const minSize = type === 'column' ? 48 : 28;
            const move = (moveEvent) => {
                const size = Math.max(minSize, startSize + (type === 'column' ? moveEvent.clientX - startX : moveEvent.clientY - startY));
                if (type === 'column') {
                    saved.columns ||= {};
                    saved.columns[columnKey(cell, index)] = Math.round(size);
                } else {
                    saved.rows ||= {};
                    saved.rows[index] = Math.round(size);
                }
                apply();
            };
            const up = () => { document.removeEventListener('pointermove', move); document.removeEventListener('pointerup', up); persist(); };
            document.addEventListener('pointermove', move);
            document.addEventListener('pointerup', up, { once: true });
        });
        cell.append(handle);
    };
    headers.forEach((header, index) => addHandle(header, 'column', index));
    bodyRows.forEach((row, index) => {
        const cell = row.cells[0];
        if (cell) addHandle(cell, 'row', index);
    });
    controls?.querySelector('[data-so-table-wrap]')?.addEventListener('click', () => {
        saved.wrap = !saved.wrap;
        apply();
        persist();
    });
    controls?.querySelector('[data-so-table-autofit]')?.addEventListener('click', () => {
        saved.columns = {};
        saved.rows = {};
        apply();
        requestAnimationFrame(() => {
            headers.forEach((header, index) => {
                const cells = Array.from(table.rows).map((row) => row.cells[index]).filter(Boolean);
                const widest = Math.max(...cells.map((cell) => {
                    const clone = cell.cloneNode(true);
        clone.style.cssText = 'position:absolute;visibility:hidden;width:max-content;max-width:none;white-space:nowrap';
                    document.body.append(clone);
                    const width = clone.getBoundingClientRect().width;
                    clone.remove();
                    return width;
                }), 72);
                saved.columns[columnKey(header, index)] = Math.min(480, Math.ceil(widest + 8));
            });
            apply();
            persist();
        });
    });
    apply();
});

document.querySelectorAll('select[data-page-size]').forEach((select) => {
    select.addEventListener('change', () => select.form?.requestSubmit());
});

const a3OutTransaction = document.querySelector('[data-a3-out-transaction]');
const a3OutTransferFields = document.querySelector('[data-a3-out-transfer-fields]');
const a3OutDestination = a3OutTransferFields?.querySelector('select');
const a3OutTemplate = document.querySelector('[data-a3-out-template]');
const a3OutOrigin = document.querySelector('[data-a3-out-origin]');
const a3OutFileHelp = document.querySelector('[data-a3-out-file-help]');
const a3OutModeHelp = document.querySelectorAll('[data-a3-out-mode-help]');
if (a3OutTransaction && a3OutTransferFields && a3OutDestination) {
    const syncA3OutTransferFields = () => {
        const isTransfer = a3OutTransaction.value === 'transfer';
        const transactionType = isTransfer ? 'transfer' : 'actual_out';
        a3OutTransferFields.hidden = !isTransfer;
        a3OutDestination.required = isTransfer;
        if (a3OutFileHelp) {
            a3OutFileHelp.textContent = isTransfer
                ? a3OutFileHelp.dataset.transfer
                : a3OutFileHelp.dataset.actualOut;
        }
        a3OutModeHelp.forEach((help) => {
            help.hidden = help.dataset.a3OutModeHelp !== transactionType;
        });
        const originId = a3OutOrigin?.value;
        Array.from(a3OutDestination.options).forEach((option) => {
            option.disabled = Boolean(option.value && option.value === originId);
            if (option.disabled && option.selected) a3OutDestination.value = '';
        });
        if (a3OutTemplate) {
            a3OutTemplate.href = isTransfer
                ? a3OutTemplate.dataset.transferUrl
                : a3OutTemplate.dataset.actualOutUrl;
        }
    };
    a3OutTransaction.addEventListener('change', syncA3OutTransferFields);
    a3OutOrigin?.addEventListener('change', syncA3OutTransferFields);
    syncA3OutTransferFields();
}

function parseBomPrice(value) {
    const cleaned = value.replace(/[^\d.,]/g, '');
    const decimalIndex = cleaned.lastIndexOf('.');
    const integer = (decimalIndex === -1 ? cleaned : cleaned.slice(0, decimalIndex))
        .replace(/\D/g, '')
        .replace(/^0+(?=\d)/, '')
        .slice(0, 12);
    const fraction = decimalIndex === -1 ? '' : cleaned.slice(decimalIndex + 1).replace(/\D/g, '').slice(0, 6);

    return { integer: integer || '0', fraction, hasDecimal: decimalIndex !== -1 };
}

function formatBomPrice(value, trimFraction = false) {
    if (!/\d/.test(value)) return '';
    const { integer, fraction, hasDecimal } = parseBomPrice(value);
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const displayedFraction = trimFraction ? fraction.replace(/0+$/, '') : fraction;

    return grouped + (displayedFraction ? `.${displayedFraction}` : hasDecimal && !trimFraction ? '.' : '');
}

document.querySelectorAll('input[data-bom-price]').forEach((input) => {
    const initial = input.value.trim();
    const decimal = initial.match(/^(\d+)\.(\d{1,6})$/);
    input.value = formatBomPrice(decimal ? `${decimal[1]}.${decimal[2]}` : initial, true);
    input.addEventListener('keydown', (event) => {
        if (event.key === '.') {
            event.preventDefault();
            input.setRangeText('.', input.selectionStart, input.selectionEnd, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (event.key.length === 1 && !/[\d.]/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
        }
    });
    input.addEventListener('paste', (event) => {
        event.preventDefault();
        const pasted = event.clipboardData.getData('text').trim();
        const normalized = pasted.replace(/,/g, '');
        input.setRangeText(normalized, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    input.addEventListener('input', () => {
        const caret = input.selectionStart ?? input.value.length;
        const digitsBeforeCaret = input.value.slice(0, caret).replace(/\D/g, '').length;
        const decimalBeforeCaret = input.value.slice(0, caret).includes('.');
        input.value = formatBomPrice(input.value);

        let nextCaret = 0;
        let digitsSeen = 0;
        while (nextCaret < input.value.length && digitsSeen < digitsBeforeCaret) {
            if (/\d/.test(input.value[nextCaret])) digitsSeen++;
            nextCaret++;
        }
        if (decimalBeforeCaret && input.value[nextCaret] === '.') nextCaret++;
        input.setSelectionRange(nextCaret, nextCaret);
    });
});

function formatGroupedInteger(value, maxDigits) {
    const integer = value.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, maxDigits);

    return integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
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
    if (!/\d/.test(value)) return '';
    const cleaned = value.replace(/[^\d.]/g, '');
    const decimalIndex = cleaned.lastIndexOf('.');
    const rawInteger = decimalIndex === -1 ? cleaned : cleaned.slice(0, decimalIndex);
    const integer = rawInteger.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, maxDigits) || '0';
    const fraction = decimalIndex === -1
        ? ''
        : cleaned.slice(decimalIndex + 1).replace(/\D/g, '').slice(0, maxFractionDigits);
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return grouped + (fraction ? `.${fraction}` : decimalIndex === -1 ? '' : '.');
}

document.querySelectorAll('input[data-grouped-decimal]').forEach((input) => {
    const maxDigits = Number(input.dataset.groupedDecimal);
    const initial = input.value.trim();
    const storedDecimal = initial.match(/^(\d+)\.(\d{1,6})$/);
    input.value = formatGroupedDecimal(
        storedDecimal ? `${storedDecimal[1]}.${storedDecimal[2]}` : initial,
        maxDigits,
        4,
    ).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    input.addEventListener('keydown', (event) => {
        if (event.key === '.') {
            event.preventDefault();
            input.setRangeText('.', input.selectionStart, input.selectionEnd, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (event.key.length === 1 && !/[\d.]/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
        }
    });
    input.addEventListener('paste', (event) => {
        event.preventDefault();
        const pasted = event.clipboardData.getData('text').trim();
        const normalized = pasted.replace(/,/g, '');
        input.setRangeText(normalized, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    input.addEventListener('input', () => {
        const caret = input.selectionStart ?? input.value.length;
        const digitsBeforeCaret = input.value.slice(0, caret).replace(/\D/g, '').length;
        const decimalBeforeCaret = input.value.slice(0, caret).includes('.');
        input.value = formatGroupedDecimal(input.value, maxDigits, 4);

        let nextCaret = 0;
        let digitsSeen = 0;
        while (nextCaret < input.value.length && digitsSeen < digitsBeforeCaret) {
            if (/\d/.test(input.value[nextCaret])) digitsSeen++;
            nextCaret++;
        }
        if (decimalBeforeCaret && input.value[nextCaret] === '.') nextCaret++;
        input.setSelectionRange(nextCaret, nextCaret);
    });
});

document.addEventListener('submit', (event) => {
    if (!(event.target instanceof HTMLFormElement)) return;
    event.target.querySelectorAll('input[data-integer-group]').forEach((input) => {
        input.value = input.value.replace(/\D/g, '');
    });
    event.target.querySelectorAll('input[data-grouped-decimal]').forEach((input) => {
        input.value = input.value.replace(/,/g, '');
    });
    const price = event.target.querySelector('input[data-bom-price]');
    if (!price || price.value.trim() === '') return;
    const { integer, fraction } = parseBomPrice(price.value);
    price.value = integer + (fraction ? `.${fraction}` : '');
});

const modalEl = document.getElementById('confirmModal');
if (modalEl && !modalEl.dataset.confirmationInitialized) {
    modalEl.dataset.confirmationInitialized = '1';
    let pendingForm = null;
    const submittedForms = new WeakSet();
    const acceptButton = modalEl.querySelector('[data-confirm-accept]');

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) return;
        event.preventDefault();
        if (submittedForms.has(form) || pendingForm) return;
        pendingForm = form;
        acceptButton.disabled = false;
        modalEl.querySelector('[data-confirm-message]').textContent = form.dataset.confirm;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    acceptButton.addEventListener('click', () => {
        const form = pendingForm;
        if (!form || submittedForms.has(form)) return;
        if (!form.reportValidity()) {
            pendingForm = null;
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            return;
        }
        submittedForms.add(form);
        pendingForm = null;
        acceptButton.disabled = true;
        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        // The initial submit already ran input normalization. Send once without
        // dispatching submit again and reopening confirmation handlers.
        HTMLFormElement.prototype.submit.call(form);
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
        pendingForm = null;
        acceptButton.disabled = false;
    });
}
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

document.addEventListener('click', (event) => {
    const option = event.target.closest('[data-master-option]');
    if (!option) return;
    const input = option.closest('[data-master-combobox]')?.querySelector('input');
    if (!input) return;
    input.value = option.dataset.masterOption;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    input.focus();
});

const notificationBell = document.querySelector('[data-notification-bell]');
if (notificationBell) {
    const trigger = notificationBell.querySelector('#notificationBell');
    const badge = notificationBell.querySelector('[data-notification-count]');
    const list = notificationBell.querySelector('[data-notification-list]');
    const status = notificationBell.querySelector('[data-notification-status]');
    const readAll = notificationBell.querySelector('[data-notification-read-all]');
    const announcement = notificationBell.querySelector('[data-notification-announcement]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    let refreshing = null;
    let mutating = false;
    let stopped = false;
    let previousCount = null;
    const node = (tag, className, text) => {
        const element = document.createElement(tag);
        element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    };
    function refreshNotifications() {
        if (refreshing) return refreshing;
        if (mutating || stopped || document.hidden) return Promise.resolve();
        refreshing = fetchNotifications().finally(() => { refreshing = null; });
        return refreshing;
    }
    async function fetchNotifications() {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(notificationBell.dataset.feedUrl, {
                headers: { Accept: 'application/json' }, credentials: 'same-origin',
                cache: 'no-store', signal: controller.signal,
            });
            if (!response.ok) {
                if ([401, 403, 419].includes(response.status)) stopped = true;
                throw new Error('Notifikasi belum dapat dimuat. Buka lonceng untuk mencoba lagi.');
            }
            const data = await response.json();
            badge.textContent = data.unread_count > 99 ? '99+' : String(data.unread_count);
            badge.classList.toggle('d-none', data.unread_count === 0);
            trigger.setAttribute('aria-label', `Notifikasi, ${data.unread_count} belum dibaca`);
            readAll.disabled = data.unread_count === 0;
            if (previousCount !== null && data.unread_count > previousCount) {
                announcement.textContent = `${data.unread_count} notifikasi belum dibaca.`;
            }
            previousCount = data.unread_count;
            const content = document.createDocumentFragment();
            for (const item of data.items) {
                const row = node('div', `notification-row${item.read ? '' : ' notification-unread'}`);
                const form = node('form', 'm-0');
                form.method = 'POST';
                form.action = item.open_url;
                const token = document.createElement('input');
                token.type = 'hidden'; token.name = '_token'; token.value = csrf;
                const button = node('button', `notification-item${item.read ? '' : ' notification-unread'}`);
                button.type = 'submit';
                const title = node('span', 'd-flex align-items-center gap-2');
                const icon = node('i', item.severity === 'success' ? 'bi bi-check-circle text-success' : (item.kind === 'a3.minimum' || item.severity === 'danger')
                    ? 'bi bi-exclamation-triangle text-danger'
                    : (item.kind.startsWith('a3.') ? 'bi bi-box-seam text-primary' : 'bi bi-file-earmark-text text-primary'));
                icon.setAttribute('aria-hidden', 'true');
                title.append(icon, node('strong', 'small', item.title));
                if (!item.read) title.append(node('span', 'badge bg-primary', 'Baru'));
                button.append(title, node('span', 'notification-message', item.message));
                for (const card of (item.cards ?? []).slice(0, 3)) {
                    const detail = node('span', 'd-block border rounded p-2 mt-2');
                    detail.append(node('strong', 'd-block small', card.part));
                    detail.append(node('span', card.low ? 'd-block mt-1 text-danger fw-semibold' : 'd-block mt-1', `${card.label}: ${card.value}`));
                    for (const metric of card.metrics ?? []) {
                        detail.append(node('span', 'd-block mt-1', `${metric.label}: ${metric.value}`));
                    }
                    if (card.context) detail.append(node('span', 'd-block small text-secondary mt-1', card.context));
                    button.append(detail);
                }
                if ((item.cards?.length ?? 0) > 3) {
                    button.append(node('span', 'd-block small text-primary mt-2', `+${item.cards.length - 3} material lainnya di Lihat semua notifikasi`));
                }
                for (const change of item.changes ?? []) {
                    const detail = node('span', 'notification-so-preview');
                    if (item.kind === 'a3.changed') {
                        const material = [change.part_no_erp, change.source, change.unit].filter(Boolean).join(' · ');
                        detail.append(node('strong', 'd-block', material || change.field));
                        detail.append(node('span', 'd-block text-secondary', `${change.field}${change.date ? ` · ${change.date}` : ''}`));
                        detail.append(node('span', 'd-block', `Nilai ${change.before} \u2192 ${change.after}`));
                        if (change.quantity_change) {
                            const tone = change.direction < 0 ? 'text-danger' : change.direction > 0 ? 'text-success' : 'text-secondary';
                            detail.append(node('strong', `d-block ${tone}`, `Selisih ${change.difference}`));
                        }
                    } else {
                        detail.append(node('strong', 'd-block', `ERP No ${change.erp_no} - ${change.status}`));
                        detail.append(node('span', 'd-block text-secondary', change.context));
                        detail.append(node('span', 'd-block', `Qty ${change.quantity_before} \u2192 ${change.quantity_after}`));
                        const tone = change.direction < 0 ? 'text-danger' : change.direction > 0 ? 'text-success' : 'text-secondary';
                        detail.append(node('strong', `d-block ${tone}`, `Selisih ${change.difference}`));
                        if (change.changed_fields) detail.append(node('span', 'd-block text-secondary', `Data berubah: ${change.changed_fields}`));
                    }
                    button.append(detail);
                }
                const remaining = (item.changes_count ?? 0) - (item.changes?.length ?? 0);
                if (remaining > 0) button.append(node('span', 'd-block small text-primary mt-2', `+${remaining} perubahan lainnya di Lihat semua notifikasi`));
                button.append(node('span', 'd-block text-secondary small mt-1', item.time));
                form.append(token, button);
                if (item.details_url) {
                    const detailsLink = node('a', 'd-block small text-primary px-3 pb-2', 'Rincian material per hari');
                    detailsLink.href = item.details_url;
                    form.append(detailsLink);
                }
                const remove = node('button', 'btn btn-sm btn-outline-danger notification-delete');
                remove.type = 'button';
                remove.dataset.notificationDelete = item.delete_url;
                remove.setAttribute('aria-label', `Hapus notifikasi: ${item.title}`);
                remove.setAttribute('title', 'Hapus notifikasi');
                const trashIcon = node('i', 'bi bi-trash');
                trashIcon.setAttribute('aria-hidden', 'true');
                remove.append(trashIcon);
                row.append(form, remove);
                content.append(row);
            }
            // Preserve keyboard focus while a user is reading the open dropdown.
            if (!list.contains(document.activeElement)) list.replaceChildren(content);
            status.textContent = data.items.length ? '' : 'Belum ada notifikasi.';
            status.classList.toggle('d-none', data.items.length > 0);
        } catch (error) {
            status.textContent = stopped ? 'Sesi atau akses berubah. Muat ulang halaman.' : 'Notifikasi belum dapat dimuat. Buka lonceng untuk mencoba lagi.';
            status.classList.remove('d-none');
        } finally {
            clearTimeout(timeout);
        }
    }
    // Finish an earlier poll before deleting so its response cannot restore a removed item.
    async function mutateNotification(url, method) {
        await refreshing;
        readAll.disabled = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url, {
                method, credentials: 'same-origin', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            });
            if ([401, 403, 419].includes(response.status)) stopped = true;
            if (!response.ok && !(method === 'DELETE' && response.status === 404)) throw new Error('Perubahan notifikasi gagal.');
        } finally {
            clearTimeout(timeout);
        }
    }
    list.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-notification-delete]');
        if (!button || mutating || stopped) return;
        event.preventDefault();
        mutating = true;
        button.disabled = true;
        readAll.disabled = true;
        let deleted = false;
        try {
            await mutateNotification(button.dataset.notificationDelete, 'DELETE');
            button.closest('.notification-row')?.remove();
            trigger.focus();
            announcement.textContent = 'Notifikasi dihapus.';
            deleted = true;
        } catch (error) {
            status.textContent = stopped ? 'Sesi atau akses berubah. Muat ulang halaman.' : 'Gagal menghapus notifikasi. Silakan coba lagi.';
            status.classList.remove('d-none');
        } finally {
            mutating = false;
            button.disabled = stopped;
            readAll.disabled = stopped || previousCount === 0;
        }
        if (deleted) await refreshNotifications();
    });
    readAll.addEventListener('click', async () => {
        if (mutating || stopped) return;
        mutating = true;
        readAll.disabled = true;
        let marked = false;
        try {
            await mutateNotification(notificationBell.dataset.readAllUrl, 'POST');
            marked = true;
        } catch (error) {
            status.textContent = stopped ? 'Sesi atau akses berubah. Muat ulang halaman.' : 'Gagal menandai dibaca. Silakan coba lagi.';
            status.classList.remove('d-none');
        } finally {
            mutating = false;
            readAll.disabled = stopped || previousCount === 0;
        }
        if (marked) await refreshNotifications();
    });
    notificationBell.addEventListener('show.bs.dropdown', refreshNotifications);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshNotifications(); });
    refreshNotifications();
    let notificationTimer = setInterval(refreshNotifications, 30000);
    window.addEventListener('pagehide', () => {
        clearInterval(notificationTimer);
        notificationTimer = null;
    });
    window.addEventListener('pageshow', () => {
        if (notificationTimer === null) {
            notificationTimer = setInterval(refreshNotifications, 30000);
            refreshNotifications();
        }
    });
}


function initializeCalculationFrozenColumns(table) {
    const headers = [...table.querySelectorAll('thead [data-ci-freeze]')];
    if (!headers.length) return;
    const columns = headers.map((header) => ({
        header,
        cells: [...table.querySelectorAll('[data-ci-freeze="' + header.dataset.ciFreeze + '"]')],
    }));
    let frame = null;
    const update = () => {
        frame = null;
        let left = 0;
        let edge = -1;
        const offsets = columns.map(({header}) => {
            const offset = left;
            const width = header.getBoundingClientRect().width;
            if (width > 0) {
                edge = columns.findIndex(({header: candidate}) => candidate === header);
                left += width;
            }
            return offset;
        });
        columns.forEach(({cells}, index) => {
            if (headers[index].getBoundingClientRect().width === 0) return;
            cells.forEach((cell) => {
                cell.style.setProperty('--ci-freeze-left', offsets[index] + 'px');
                cell.classList.toggle('ci-freeze-edge', index === edge);
            });
        });
        table.classList.add('ci-freeze-ready');
    };
    const schedule = () => {
        if (frame === null) frame = window.requestAnimationFrame(update);
    };
    table.addEventListener('ci-columns-changed', schedule);
    update();
    if (typeof ResizeObserver !== 'undefined') {
        const observer = new ResizeObserver(schedule);
        headers.forEach((header) => observer.observe(header));
        observer.observe(table.closest('.ci-table-scroll'));
    } else {
        window.addEventListener('resize', schedule);
    }
}

function initializeCalculationColumnVisibility(table) {
    const report = table.closest('[data-import-calculation-report]');
    const picker = report?.querySelector('[data-ci-column-picker]');
    if (!picker) return;
    const toggles = [...picker.querySelectorAll('[data-ci-column-toggle]')];
    const allowed = new Set(toggles.filter((input) => !input.disabled).map((input) => input.dataset.ciColumnToggle));
    const storageKey = 'rmc-calculation-hidden-columns-v1';
    let saved = [];
    try {
        const value = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(value)) saved = value;
    } catch (error) {
        // Preferences are optional when browser storage is unavailable.
    }
    const hidden = new Set(saved.filter((key) => allowed.has(key)));
    const reset = picker.querySelector('[data-ci-columns-reset]');
    const hideAll = picker.querySelector('[data-ci-columns-hide-all]');
    const summary = picker.querySelector('[data-ci-column-summary]');
    const apply = () => {
        toggles.forEach((input) => {
            const key = input.dataset.ciColumnToggle;
            input.checked = input.disabled || !hidden.has(key);
        });
        table.querySelectorAll('[data-ci-column]').forEach((cell) => {
            cell.classList.toggle('ci-column-hidden', hidden.has(cell.dataset.ciColumn));
        });
        if (reset) reset.disabled = hidden.size === 0;
        if (hideAll) hideAll.disabled = hidden.size === allowed.size;
        if (summary) summary.textContent = hidden.size ? hidden.size + ' kolom disembunyikan' : '';
        table.dispatchEvent(new Event('ci-columns-changed'));
    };
    const persist = () => {
        try {
            window.localStorage.setItem(storageKey, JSON.stringify([...hidden]));
        } catch (error) {
            // Hide/unhide continues working without saved browser preferences.
        }
    };
    toggles.forEach((input) => {
        input.addEventListener('change', () => {
            const key = input.dataset.ciColumnToggle;
            if (!allowed.has(key)) return;
            if (input.checked) hidden.delete(key);
            else hidden.add(key);
            apply();
            persist();
        });
    });
    hideAll?.addEventListener('click', () => {
        allowed.forEach((key) => hidden.add(key));
        apply();
        persist();
    });
    reset?.addEventListener('click', () => {
        hidden.clear();
        apply();
        persist();
    });
    apply();
}

document.querySelectorAll('[data-calculation-import-table]').forEach((table) => {
    initializeCalculationColumnVisibility(table);
    initializeCalculationFrozenColumns(table);
});

function initializeA3FrozenColumns(table) {
    const headers = [...table.querySelectorAll('thead [data-a3-freeze]')];
    if (!headers.length) return;
    const columns = headers.map((header) => ({
        header,
        cells: [...table.querySelectorAll('[data-a3-freeze="' + header.dataset.a3Freeze + '"]')],
    }));
    let frame = null;
    const update = () => {
        frame = null;
        let left = 0;
        let edge = -1;
        const offsets = columns.map(({ header }, index) => {
            const offset = left;
            const width = header.getBoundingClientRect().width;
            if (width > 0) edge = index;
            left += width;
            return offset;
        });
        columns.forEach(({ cells }, index) => {
            cells.forEach((cell) => {
                cell.style.setProperty('--a3-freeze-left', offsets[index] + 'px');
                cell.classList.toggle('a3-freeze-edge', index === edge);
            });
        });
        table.classList.add('a3-freeze-ready');
    };
    const schedule = () => {
        if (frame === null) frame = window.requestAnimationFrame(update);
    };
    table.addEventListener('a3-columns-changed', schedule);
    update();
    if (typeof ResizeObserver !== 'undefined') {
        const observer = new ResizeObserver(schedule);
        headers.forEach((header) => observer.observe(header));
        observer.observe(table.closest('.a3-table-scroll'));
    } else {
        window.addEventListener('resize', schedule);
    }
    document.fonts?.ready.then(schedule);
}

function initializeA3ColumnVisibility(table) {
    const picker = table.closest('.a3-report-card')?.querySelector('[data-a3-column-picker]');
    if (!picker) return;
    const toggles = [...picker.querySelectorAll('[data-a3-column-toggle]')];
    const allowed = new Set(toggles.filter((input) => !input.disabled).map((input) => input.dataset.a3ColumnToggle));
    const storageKey = 'rmc-a3-hidden-columns-v1';
    let saved = [];
    try {
        const value = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(value)) saved = value;
    } catch (error) {
        // Preferences are optional when browser storage is unavailable.
    }
    const hidden = new Set(saved.filter((key) => allowed.has(key)));
    const groups = toggles.map((input) => ({
        input,
        key: input.dataset.a3ColumnToggle,
        cells: [...table.querySelectorAll(input.dataset.a3ColumnToggle === '11'
            ? '[data-a3-total-month]'
            : '[data-a3-freeze="' + input.dataset.a3ColumnToggle + '"]')],
    }));
    const months = [...table.querySelectorAll('thead [scope="colgroup"][data-a3-month]')]
        .map((cell) => ({cell, span:cell.colSpan}));
    const emptyCell = table.querySelector('[data-a3-empty-columns]');
    const emptySpan = emptyCell?.colSpan;
    const reset = picker.querySelector('[data-a3-columns-reset]');
    const hideAll = picker.querySelector('[data-a3-columns-hide-all]');
    const summary = picker.querySelector('[data-a3-column-summary]');
    const apply = () => {
        groups.forEach(({input, key, cells}) => {
            const hide = allowed.has(key) && hidden.has(key);
            input.checked = !hide;
            cells.forEach((cell) => cell.classList.toggle('a3-column-hidden', hide));
        });
        months.forEach(({cell, span}) => { cell.colSpan = span - (hidden.has('11') ? 1 : 0); });
        if (emptyCell) {
            const staticCount = [...hidden].filter((key) => key !== '11').length;
            emptyCell.colSpan = emptySpan - staticCount - (hidden.has('11') ? months.length : 0);
        }
        if (reset) reset.disabled = hidden.size === 0;
        if (hideAll) hideAll.disabled = hidden.size === allowed.size;
        if (summary) summary.textContent = hidden.size ? hidden.size + ' kolom disembunyikan' : '';
        table.dispatchEvent(new Event('a3-columns-changed'));
    };
    const persist = () => {
        try {
            window.localStorage.setItem(storageKey, JSON.stringify([...hidden]));
        } catch (error) {
            // Hide/unhide continues working without saved browser preferences.
        }
    };
    toggles.forEach((input) => {
        input.addEventListener('change', () => {
            const key = input.dataset.a3ColumnToggle;
            if (!allowed.has(key)) return;
            if (input.checked) hidden.delete(key);
            else hidden.add(key);
            apply();
            persist();
        });
    });
    hideAll?.addEventListener('click', () => {
        allowed.forEach((key) => hidden.add(key));
        apply();
        persist();
    });
    reset?.addEventListener('click', () => {
        hidden.clear();
        apply();
        persist();
    });
    apply();
}
document.querySelectorAll('.a3-table').forEach((table) => {
    initializeA3ColumnVisibility(table);
    initializeA3FrozenColumns(table);
});

const a3DashboardAutoScroll = document.querySelector('[data-a3-dashboard-autoscroll]');
const a3DashboardScroll = document.querySelector('[data-a3-dashboard-scroll]');
if (a3DashboardAutoScroll && a3DashboardScroll) {
    const display = document.querySelector('[data-a3-display]');
    const startButton = display.querySelector('[data-a3-autoscroll-start]');
    const pauseButton = display.querySelector('[data-a3-autoscroll-stop]');
    const exitButton = display.querySelector('[data-a3-display-exit]');
    const fullscreenButton = display.querySelector('[data-a3-display-fullscreen]');
    const speedSelect = display.querySelector('[data-a3-display-speed]');
    const status = display.querySelector('[data-a3-autoscroll-status]');
    const storageKey = 'rmc-a3-dashboard-tv-v1';
    let active = false;
    let tvMode = false;
    let frame = null;
    let lastTime = null;
    let bottomSince = null;
    let topUntil = 0;
    let position = 0;
    let lastRefresh = Date.now();
    let storageAvailable = true;
    let navigating = false;

    const save = () => {
        try {
            if (tvMode) {
                sessionStorage.setItem(storageKey, JSON.stringify({
                    active, speed: speedSelect.value, lastRefresh,
                }));
            } else {
                sessionStorage.removeItem(storageKey);
            }
            storageAvailable = true;
        } catch {
            storageAvailable = false;
        }
    };
    const controls = () => {
        startButton.hidden = active;
        startButton.textContent = tvMode ? 'Lanjutkan' : 'Mulai display TV';
        pauseButton.hidden = !active;
        exitButton.hidden = !tvMode;
        fullscreenButton.hidden = !tvMode || !!document.fullscreenElement;
        document.body.classList.toggle('a3-tv-mode', tvMode);
    };
    const pause = (message = 'Display dijeda. Klik Lanjutkan untuk meneruskan.') => {
        active = false;
        if (frame !== null) cancelAnimationFrame(frame);
        frame = null;
        lastTime = null;
        bottomSince = null;
        save();
        controls();
        status.textContent = message;
    };
    const navigate = (url) => {
        save();
        if (!storageAvailable) {
            pause('Browser tidak dapat menyimpan mode TV. Izinkan penyimpanan sesi untuk pergantian halaman.');
            return;
        }
        navigating = true;
        status.textContent = 'Memperbarui data dan membuka halaman berikutnya…';
        window.location.assign(url);
    };
    const tick = (timestamp) => {
        if (!active) return;
        if (document.hidden) {
            lastTime = null;
            bottomSince = null;
            frame = requestAnimationFrame(tick);
            return;
        }
        if (lastTime === null) lastTime = timestamp;
        const elapsed = Math.min(timestamp - lastTime, 100);
        lastTime = timestamp;
        if (timestamp >= topUntil) {
            // Keep fractional pixels so slow scrolling also works on high-refresh displays.
            position += elapsed * Number(speedSelect.value) / 1000;
            a3DashboardScroll.scrollTop = position;
        }
        const maxScroll = Math.max(0, a3DashboardScroll.scrollHeight - a3DashboardScroll.clientHeight);
        position = Math.min(position, maxScroll);
        if (timestamp >= topUntil && a3DashboardScroll.scrollTop >= maxScroll - 1) {
            bottomSince ??= timestamp;
            if (timestamp - bottomSince >= 5000) {
                const next = a3DashboardAutoScroll.dataset.nextPageUrl;
                if (next) {
                    navigate(next);
                    return;
                }
                const first = a3DashboardAutoScroll.dataset.firstPageUrl;
                if (Number(a3DashboardAutoScroll.dataset.currentPage) > 1 || Date.now() - lastRefresh >= 60000) {
                    lastRefresh = Date.now();
                    navigate(first || window.location.href);
                    return;
                }
                position = 0;
                a3DashboardScroll.scrollTop = 0;
                bottomSince = null;
                topUntil = timestamp + 3000;
            }
        } else {
            bottomSince = null;
        }
        frame = requestAnimationFrame(tick);
    };
    const start = () => {
        if (active) return;
        tvMode = true;
        active = true;
        controls();
        position = a3DashboardScroll.scrollTop;
        lastTime = null;
        bottomSince = null;
        topUntil = performance.now() + 3000;
        save();
        status.textContent = 'Display aktif · jeda akhir 5 detik · data diperbarui setiap putaran (minimal 1 menit).';
        frame = requestAnimationFrame(tick);
    };
    const fullscreen = async () => {
        if (document.fullscreenElement) return;
        try {
            if (!document.documentElement.requestFullscreen) throw new Error('unsupported');
            await document.documentElement.requestFullscreen();
        } catch {
            status.textContent = 'Mode TV aktif. Layar penuh tidak tersedia; gunakan tombol layar penuh browser jika diperlukan.';
        }
        controls();
    };
    startButton.addEventListener('click', () => {
        start();
        fullscreen();
    });
    pauseButton.addEventListener('click', () => pause());
    fullscreenButton.addEventListener('click', fullscreen);
    exitButton.addEventListener('click', async () => {
        tvMode = false;
        pause('Mode TV nonaktif.');
        if (document.fullscreenElement) {
            try { await document.exitFullscreen(); } catch { /* Browser may already have exited. */ }
        }
    });
    speedSelect.addEventListener('change', save);
    document.addEventListener('keydown', (event) => {
        if (tvMode && event.key === 'Escape') pause();
    });
    document.addEventListener('fullscreenchange', () => {
        controls();
        if (tvMode && !document.fullscreenElement && !navigating) {
            pause('Layar penuh berakhir. Klik Lanjutkan atau keluar mode TV.');
        }
    });
    a3DashboardScroll.addEventListener('wheel', () => {
        if (active) pause('Display dijeda karena scroll manual.');
    }, { passive: true });
    a3DashboardScroll.addEventListener('touchstart', () => {
        if (active) pause();
    }, { passive: true });
    window.addEventListener('pagehide', () => {
        if (!navigating) {
            tvMode = false;
            save();
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && tvMode) pause();
    });
    try {
        const stored = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (stored) {
            if (['20', '40', '70'].includes(stored.speed)) speedSelect.value = stored.speed;
            if (Number.isFinite(stored.lastRefresh)) lastRefresh = stored.lastRefresh;
            tvMode = true;
            controls();
            if (stored.active) start();
            else pause();
        }
    } catch {
        status.textContent = 'Klik Mulai display TV untuk memulai.';
    }
}

document.querySelectorAll('[data-so-sheets-url]').forEach((form) => {
    const file = form.querySelector('[name="file"]');
    const select = form.querySelector('[data-so-sheet-select]');
    const panel = form.querySelector('[data-so-sheet-panel]');
    const status = form.querySelector('[data-so-sheet-status]');
    const details = form.querySelector('[data-so-sheet-details]');
    const submit = form.querySelector('button[type="submit"]');
    let request = null;
    let inspecting = false;
    const inspect = async () => {
        request?.abort();
        request = new AbortController();
        const current = request;
        const previous = select.value;
        select.replaceChildren(new Option('Deteksi otomatis', ''));
        select.required = false;
        details.replaceChildren();
        panel.hidden = !file.files.length;
        if (!file.files.length) { inspecting = false; submit.disabled = false; return; }
        const data = new FormData(form);
        if (!data.get('base_month') || !data.get('mode')) return;
        if (!data.get('end_month')) data.set('end_month', data.get('base_month'));
        data.delete('sheet_name');
        inspecting = true;
        submit.disabled = true;
        status.textContent = 'Memeriksa nama sheet dan kolom SO...';
        try {
            const response = await fetch(form.dataset.soSheetsUrl, {
                method: 'POST', body: data, signal: current.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'Workbook tidak dapat diperiksa.');
            const matching = result.sheets.filter((sheet) => sheet.matches);
            result.sheets.forEach((sheet) => {
                const option = new Option(sheet.name + (sheet.matches ? '' : ' (tidak sesuai)'), sheet.name);
                option.disabled = !sheet.matches;
                select.add(option);
                const item = document.createElement('li');
                item.textContent = sheet.name + ': ' + (sheet.matches ? 'Kolom SO sesuai; ' + sheet.month_count + ' kolom bulan terpilih.' : sheet.errors.join(' '));
                details.append(item);
            });
            select.value = matching.some((sheet) => sheet.name === previous) ? previous : (result.recommended ?? '');
            select.required = matching.length > 0;
            status.textContent = !matching.length ? 'Tidak ada sheet yang sesuai. Periksa rincian kolom di bawah.'
                : result.recommended ? 'Sheet yang paling sesuai disarankan otomatis. Periksa pilihan sebelum preview.'
                : 'Beberapa sheet sesuai. Pilih satu sheet untuk preview.';
            submit.disabled = !matching.length;
        } catch (error) {
            if (error.name === 'AbortError') return;
            status.textContent = error.message || 'Pemeriksaan sheet gagal. Pilih ulang file untuk mencoba lagi.';
            submit.disabled = false;
        } finally {
            if (request === current) inspecting = false;
        }
    };
    file.addEventListener('change', () => { select.value = ''; inspect(); });
    ['base_month', 'end_month', 'mode'].forEach((name) => form.querySelector('[name="' + name + '"]').addEventListener('change', inspect));
    form.addEventListener('submit', (event) => { if (inspecting) event.preventDefault(); });
});

// Reject fractional warehouse transfers without silently changing the quantity.
document.querySelectorAll('input[data-transfer-integer]').forEach((input) => {
    input.addEventListener('beforeinput', (event) => {
        if (event.isComposing || event.data === null || !event.inputType.startsWith('insert')) return;
        const next = input.value.slice(0, input.selectionStart) + event.data + input.value.slice(input.selectionEnd);
        if (!/^\d{0,14}$/.test(next)) event.preventDefault();
    });
    input.addEventListener('paste', (event) => {
        const pasted = event.clipboardData?.getData('text');
        if (pasted === undefined) return;
        const next = input.value.slice(0, input.selectionStart) + pasted + input.value.slice(input.selectionEnd);
        if (!/^\d{0,14}$/.test(next)) event.preventDefault();
    });
    input.addEventListener('input', () => {
        input.setCustomValidity(/^\d{1,14}$/.test(input.value) && /[1-9]/.test(input.value)
            ? '' : 'Jumlah transfer harus bilangan bulat lebih dari nol, maksimal 14 digit.');
    });
});
// Warehouse assignment only applies to the Warehouse role.
document.querySelectorAll('form[data-user-warehouse-role]').forEach((form) => {
    const field = form.querySelector('[data-user-warehouse-field]');
    const select = field?.querySelector('select[name="warehouse_id"]');
    if (!field || !select) return;
    const updateWarehouse = () => {
        const role = form.querySelector('input[name="roles[]"]:checked');
        const needsWarehouse = !!form.dataset.userWarehouseRole && role?.value === form.dataset.userWarehouseRole;
        field.hidden = !needsWarehouse;
        select.disabled = !needsWarehouse;
        select.required = needsWarehouse;
    };
    form.querySelectorAll('input[name="roles[]"]').forEach((role) => {
        role.addEventListener('change', updateWarehouse);
    });
    updateWarehouse();
    window.addEventListener('pageshow', updateWarehouse);
});
