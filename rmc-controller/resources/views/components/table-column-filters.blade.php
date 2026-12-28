@props(['enabled' => true, 'server' => null])
@if ($enabled)
<div data-column-filters>
    @if ($server !== null)
        <script type="application/json" data-column-server>@json($server)</script>
    @endif
    <div class="column-filter-toolbar" data-column-toolbar hidden>
        <div class="d-flex align-items-center gap-2">
            <span class="column-filter-symbol"><i class="bi bi-funnel" aria-hidden="true"></i></span>
            <div>
                <div class="fw-semibold" data-column-status role="status" aria-live="polite"></div>
                <div class="text-secondary">{{ $server !== null ? 'Filter kolom berlaku pada seluruh data.' : 'Filter kolom berlaku pada halaman ini.' }}</div>
            </div>
        </div>
        <button class="btn btn-light btn-sm" type="button" data-column-reset-all disabled>
            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            Reset semua kolom
        </button>
    </div>
    {{ $slot }}
    <div class="column-filter-empty" data-column-empty role="status" hidden>
        <i class="bi bi-search" aria-hidden="true"></i>
        <strong>Tidak ada baris yang cocok</strong>
        <span>Ubah pilihan filter atau reset semua kolom untuk melihat kembali data.</span>
    </div>
    <div class="column-filter-popover" data-column-popover role="dialog" aria-label="Filter kolom" hidden>
        <div class="column-filter-heading">
            <div>
                <div class="column-filter-caption">Filter kolom</div>
                <strong data-column-title></strong>
            </div>
            <button class="column-filter-close" type="button" data-column-close aria-label="Tutup filter">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <label class="column-filter-search">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input
                class="form-control form-control-sm"
                type="search"
                data-column-search
                placeholder="Cari isi kolom..."
                autocomplete="off"
            />
        </label>
        <label class="column-filter-option column-filter-all">
            <input class="form-check-input" type="checkbox" data-column-all />
            <span>Pilih semua hasil pencarian</span>
        </label>
        <div class="column-filter-options" data-column-options></div>
        <div class="column-filter-no-options" data-column-no-options hidden>Nilai tidak ditemukan.</div>
        <div class="column-filter-footer">
            <span class="text-secondary" data-column-value-count></span>
            <button class="btn btn-light btn-sm" type="button" data-column-reset>Reset kolom</button>
            @if ($server !== null)
                <button class="btn btn-primary btn-sm" type="button" data-column-apply>Terapkan</button>
            @endif
        </div>
    </div>
</div>

@once
    @push('scripts')
        <style>
            .column-filter-toolbar {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 12px;
                padding: 13px 18px;
                border-bottom: 1px solid var(--rmc-line);
                font-size: 0.72rem;
            }
            .column-filter-symbol {
                display: grid;
                place-items: center;
                width: 32px;
                height: 32px;
                border-radius: 8px;
                background: var(--rmc-primary-soft);
                color: var(--rmc-teal);
                flex-shrink: 0;
            }
            [data-column-filters] .column-filter-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 10px;
            }
            .column-filter-trigger {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
                width: 25px;
                height: 25px;
                padding: 0;
                border: 1px solid #dce5ee;
                border-radius: 5px;
                background: #fff;
                color: #718198;
                font-size: 0.75rem;
            }
            .column-filter-trigger:hover,
            .column-filter-trigger[aria-expanded='true'],
            .column-filter-trigger.is-active {
                color: var(--rmc-teal);
                background: var(--rmc-primary-soft);
                border-color: var(--rmc-primary-border);
            }
            [data-column-filters] th.column-filter-active {
                background: var(--rmc-primary-hover);
                color: #fff;
            }
            .column-filter-trigger:focus-visible,
            .column-filter-close:focus-visible {
                outline: 2px solid var(--rmc-teal);
                outline-offset: 2px;
            }
            .column-filter-popover {
                position: fixed;
                z-index: 1050;
                width: 292px;
                max-width: calc(100vw - 24px);
                overflow-y: auto;
                border: 1px solid var(--rmc-line);
                border-radius: 12px;
                background: #fff;
                box-shadow: 0 12px 36px #10263f26;
                color: #25364b;
                font-size: 0.77rem;
                text-align: left;
            }
            .column-filter-heading,
            .column-filter-footer {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 12px;
                padding: 13px 15px;
            }
            .column-filter-heading strong {
                display: block;
                overflow-wrap: anywhere;
            }
            .column-filter-caption {
                margin-bottom: 3px;
                color: var(--rmc-muted);
                font-size: 0.65rem;
            }
            .column-filter-close {
                flex-shrink: 0;
                border: 0;
                border-radius: 5px;
                padding: 5px 7px;
                background: #f4f7fb;
                color: #6b7c90;
            }
            .column-filter-search {
                position: relative;
                display: block;
                margin: 0 15px 10px;
            }
            .column-filter-search > i {
                position: absolute;
                top: 50%;
                left: 10px;
                transform: translateY(-50%);
                color: var(--rmc-muted);
            }
            .column-filter-search input {
                padding: 8px 10px 8px 31px;
                font-size: 0.77rem;
            }
            .column-filter-options {
                max-height: 220px;
                overflow-y: auto;
                padding: 4px 7px;
                overscroll-behavior: contain;
            }
            .column-filter-option {
                display: flex;
                align-items: flex-start;
                gap: 9px;
                margin: 0;
                padding: 8px;
                border-radius: 5px;
                cursor: pointer;
            }
            .column-filter-option:hover {
                background: #f2f8f9;
            }
            .column-filter-option .form-check-input {
                flex-shrink: 0;
                margin: 2px 0 0;
            }
            .column-filter-option span {
                min-width: 0;
                overflow-wrap: anywhere;
            }
            .column-filter-all {
                margin: 0 7px;
                border-bottom: 1px solid var(--rmc-line);
                border-radius: 0;
                font-size: 0.71rem;
                font-weight: 600;
            }
            .column-filter-footer {
                border-top: 1px solid var(--rmc-line);
                font-size: 0.69rem;
            }
            .column-filter-empty,
            .column-filter-no-options {
                padding: 20px;
                text-align: center;
                color: var(--rmc-muted);
            }
            .column-filter-empty > * {
                display: block;
                margin: 5px 0;
            }
            .column-filter-empty > i {
                font-size: 1.4rem;
            }
            .column-filter-empty > strong {
                color: #25364b;
            }
            [data-column-filters] [hidden],
            .column-filter-popover[hidden],
            .column-filter-popover [hidden] {
                display: none !important;
            }
        </style>
        <script>
            (() => {
                const clean = (value) => value.replace(/\s+/g, ' ').trim();
                const normalize = (value) => clean(value).toLocaleLowerCase('id-ID');
                const collator = new Intl.Collator('id-ID', { numeric: true, sensitivity: 'base' });

                document.querySelectorAll('[data-column-filters]').forEach((root, tableIndex) => {
                    const table = root.querySelector('table');
                    if (!table || !table.tBodies.length || root.dataset.columnFiltersReady) return;
                    root.dataset.columnFiltersReady = 'true';

                    const rows = Array.from(table.tBodies[0].rows).map((element) => ({
                        element,
                        values: Array.from(element.cells, (cell) =>
                            clean(cell.querySelector('[data-column-value]')?.textContent ?? cell.textContent),
                        ),
                    }));
                    const serverConfig = root.querySelector('[data-column-server]');
                    const server = serverConfig ? JSON.parse(serverConfig.textContent) : null;
                    const headers = Array.from(table.tHead.querySelectorAll('th')).filter((header) =>
                        header.parentElement === table.tHead.rows[0] || header.hasAttribute('data-column-filter-field'),
                    );
                    const states = new Map();
                    const toolbar = root.querySelector('[data-column-toolbar]');
                    const status = root.querySelector('[data-column-status]');
                    const resetAll = root.querySelector('[data-column-reset-all]');
                    const empty = root.querySelector('[data-column-empty]');
                    const menu = root.querySelector('[data-column-popover]');
                    const title = menu.querySelector('[data-column-title]');
                    const search = menu.querySelector('[data-column-search]');
                    const all = menu.querySelector('[data-column-all]');
                    const options = menu.querySelector('[data-column-options]');
                    const noOptions = menu.querySelector('[data-column-no-options]');
                    const valueCount = menu.querySelector('[data-column-value-count]');
                    const resetColumn = menu.querySelector('[data-column-reset]');
                    let current = null;

                    menu.id = 'column-filter-menu-' + tableIndex;
                    document.body.append(menu);
                    toolbar.hidden = false;

                    function active(state) {
                        return state.query !== '' || state.selected !== null;
                    }

                    function applyFilters() {
                        let visible = 0;
                        if (!server) rows.forEach((row) => {
                            const matches = Array.from(states.values()).every((state) => {
                                const value = row.values[state.index];
                                return normalize(value).includes(normalize(state.query)) &&
                                    (state.selected === null || state.selected.has(value));
                            });
                            row.element.hidden = !matches;
                            if (matches) visible++;
                        });
                        let count = 0;
                        states.forEach((state) => {
                            const filtered = active(state);
                            if (filtered) count++;
                            state.header.classList.toggle('column-filter-active', filtered);
                            state.button.classList.toggle('is-active', filtered);
                            state.button.setAttribute('aria-label', 'Filter ' + state.label + (filtered ? ', aktif' : ''));
                            state.button.title = 'Filter ' + state.label + (filtered ? ' (aktif)' : '');
                        });
                        status.textContent = server
                            ? server.total + ' baris di seluruh halaman' + (count ? ' \u00b7 ' + count + ' kolom difilter' : '')
                            : visible + ' dari ' + rows.length + ' baris' +
                                (count ? ' \u00b7 ' + count + ' kolom difilter' : ' di halaman ini');
                        resetAll.disabled = count === 0;
                        empty.hidden = server ? rows.length > 0 : visible > 0;
                    }

                    let submitTimer;
                    function scheduleServerFilters() {
                        if (!server?.realtime) return;
                        clearTimeout(submitTimer);
                        submitTimer = setTimeout(submitServerFilters, 500);
                    }

                    function submitServerFilters() {
                        clearTimeout(submitTimer);
                        const filters = {};
                        states.forEach((state) => {
                            if (!active(state)) return;
                            if (!state.loaded) {
                                if (state.selected !== null) filters[state.field] = Array.from(state.selected);
                                return;
                            }
                            const values = state.values.filter((value) =>
                                normalize(state.labels.get(value)).includes(normalize(state.query)) &&
                                (state.selected === null || state.selected.has(value)),
                            );
                            if (values.length !== state.values.length || state.selected !== null) {
                                filters[state.field] = values;
                            }
                        });
                        const url = new URL(window.location.href);
                        url.searchParams.delete('page');
                        url.searchParams.delete('export');
                        (server?.clearQueryParameters ?? []).forEach((parameter) => {
                            Array.from(url.searchParams.keys()).forEach((key) => {
                                if (key === parameter || key.startsWith(parameter + '[')) url.searchParams.delete(key);
                            });
                        });
                        if (Object.keys(filters).length) url.searchParams.set('filters', JSON.stringify(filters));
                        else url.searchParams.delete('filters');
                        window.location.assign(url.toString());
                    }

                    function matchingValues() {
                        return current.values.filter((value) =>
                            normalize(current.labels.get(value)).includes(normalize(current.query)),
                        );
                    }

                    function syncSelection() {
                        const values = matchingValues();
                        const checked = values.filter((value) => current.selected === null || current.selected.has(value)).length;
                        all.checked = values.length > 0 && checked === values.length;
                        all.indeterminate = checked > 0 && checked < values.length;
                        all.disabled = values.length === 0;
                        resetColumn.disabled = !active(current);
                        valueCount.textContent = values.length + (server ? ' nilai di seluruh data' : ' nilai pada halaman ini') +
                            (values.length > 200 ? ' (200 ditampilkan; gunakan pencarian)' : '');
                    }

                    function renderOptions() {
                        const values = matchingValues();
                        options.replaceChildren();
                        values.slice(0, 200).forEach((value) => {
                            const label = document.createElement('label');
                            label.className = 'column-filter-option';
                            const checkbox = document.createElement('input');
                            checkbox.type = 'checkbox';
                            checkbox.className = 'form-check-input';
                            checkbox.checked = current.selected === null || current.selected.has(value);
                            const text = document.createElement('span');
                            text.textContent = current.labels.get(value) || '(Kosong)';
                            label.append(checkbox, text);
                            checkbox.addEventListener('change', () => {
                                if (current.selected === null) current.selected = new Set(current.values);
                                if (checkbox.checked) current.selected.add(value);
                                else current.selected.delete(value);
                                if (current.selected.size === current.values.length) current.selected = null;
                                applyFilters();
                                syncSelection();
                                scheduleServerFilters();
                            });
                            options.append(label);
                        });
                        noOptions.hidden = values.length > 0;
                        syncSelection();
                    }

                    function closeMenu(restoreFocus = false) {
                        if (!current) return;
                        const button = current.button;
                        button.setAttribute('aria-expanded', 'false');
                        menu.hidden = true;
                        current = null;
                        if (restoreFocus) button.focus({ preventScroll: true });
                    }

                    function positionMenu() {
                        if (!current) return;
                        const rect = current.button.getBoundingClientRect();
                        const viewportHeight = window.innerHeight;
                        const below = viewportHeight - rect.bottom - 20;
                        const above = rect.top - 20;
                        const opensAbove = below < 310 && above > below;
                        const space = Math.max(0, opensAbove ? above : below);
                        menu.style.maxHeight = Math.floor(space) + 'px';
                        const headerLeft = current.header.getBoundingClientRect().left;
                        const left = Math.max(12, Math.min(headerLeft, window.innerWidth - menu.offsetWidth - 12));
                        const top = opensAbove ? rect.top - menu.offsetHeight - 8 : rect.bottom + 8;
                        menu.style.left = left + 'px';
                        menu.style.top = Math.max(12, top) + 'px';
                    }

                    headers.forEach((header, index) => {
                        if (header.hasAttribute('data-column-filter-skip')) return;
                        const label = header.dataset.columnFilterLabel || clean(header.textContent);
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'column-filter-trigger';
                        button.setAttribute('aria-haspopup', 'dialog');
                        button.setAttribute('aria-expanded', 'false');
                        button.setAttribute('aria-controls', menu.id);
                        const icon = document.createElement('i');
                        icon.className = 'bi bi-funnel';
                        icon.setAttribute('aria-hidden', 'true');
                        button.append(icon);
                        const content = document.createElement('span');
                        content.className = 'column-filter-header';
                        content.append(...Array.from(header.childNodes), button);
                        header.append(content);
                        const field = header.dataset.columnFilterField;
                        const column = field
                            ? server?.columns.find((column) => column.field === field)
                            : server?.columns[index];
                        const labels = new Map(column
                            ? (column.options ?? []).map((option) => [option.value, option.label])
                            : rows.map((row) => [row.values[index], row.values[index]]));
                        const selected = column ? server.filters[column.field] : null;
                        const state = {
                            index, header, button, label,
                            field: column?.field,
                            loaded: !column || column.options !== null,
                            loading: null,
                            labels,
                            values: Array.from(labels.keys()).sort((a, b) => collator.compare(labels.get(a), labels.get(b))),
                            query: '',
                            selected: Array.isArray(selected) ? new Set(selected) : null,
                        };
                        states.set(index, state);
                        button.addEventListener('click', async () => {
                            if (current === state) return closeMenu(true);
                            closeMenu();
                            current = state;
                            title.textContent = state.label;
                            search.value = state.query;
                            search.setAttribute('aria-label', 'Cari isi kolom ' + state.label);
                            button.setAttribute('aria-expanded', 'true');
                            menu.setAttribute('aria-label', 'Filter kolom ' + state.label);
                            menu.hidden = false;
                            const apply = menu.querySelector('[data-column-apply]');
                            search.disabled = !state.loaded;
                            if (apply) apply.disabled = !state.loaded;
                            all.disabled = !state.loaded;
                            resetColumn.disabled = !active(state);
                            if (!state.loaded) {
                                options.replaceChildren();
                                noOptions.hidden = false;
                                noOptions.textContent = 'Memuat pilihan filter...';
                                valueCount.textContent = '';
                                positionMenu();
                                try {
                                    if (!state.loading) {
                                        const url = new URL(window.location.href);
                                        url.searchParams.delete('page');
                                        url.searchParams.delete('export');
                        (server?.clearQueryParameters ?? []).forEach((parameter) => {
                            Array.from(url.searchParams.keys()).forEach((key) => {
                                if (key === parameter || key.startsWith(parameter + '[')) url.searchParams.delete(key);
                            });
                        });
                                        url.searchParams.set('column_options', state.field);
                                        state.loading = fetch(url, {
                                            headers: { Accept: 'application/json' },
                                            credentials: 'same-origin',
                                        }).then(async (response) => {
                                            if (!response.ok) throw new Error('Filter request failed');
                                            const payload = await response.json();
                                            state.labels = new Map(payload.options.map((option) => [option.value, option.label]));
                                            state.values = Array.from(state.labels.keys()).sort((a, b) =>
                                                collator.compare(state.labels.get(a), state.labels.get(b)));
                                            state.loaded = true;
                                        }).finally(() => { state.loading = null; });
                                    }
                                    await state.loading;
                                } catch {
                                    if (current === state) noOptions.textContent = 'Pilihan gagal dimuat. Tutup dan klik header untuk mencoba lagi.';
                                    return;
                                }
                                if (current !== state) return;
                            }
                            search.disabled = false;
                            if (apply) apply.disabled = false;
                            noOptions.textContent = 'Nilai tidak ditemukan.';
                            renderOptions();
                            positionMenu();
                            search.focus({ preventScroll: true });
                        });
                    });

                    search.addEventListener('input', () => {
                        current.query = search.value;
                        applyFilters();
                        renderOptions();
                        positionMenu();
                        scheduleServerFilters();
                    });
                    search.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            if (server) submitServerFilters();
                            else closeMenu(true);
                        }
                    });
                    menu.querySelector('[data-column-apply]')?.addEventListener('click', submitServerFilters);
                    all.addEventListener('change', () => {
                        const checked = all.checked;
                        if (current.selected === null) current.selected = new Set(current.values);
                        matchingValues().forEach((value) => {
                            if (checked) current.selected.add(value);
                            else current.selected.delete(value);
                        });
                        if (current.selected.size === current.values.length) current.selected = null;
                        applyFilters();
                        renderOptions();
                        scheduleServerFilters();
                    });
                    resetColumn.addEventListener('click', () => {
                        current.query = '';
                        current.selected = null;
                        search.value = '';
                        if (server) return submitServerFilters();
                        applyFilters();
                        renderOptions();
                        positionMenu();
                        search.focus({ preventScroll: true });
                    });
                    resetAll.addEventListener('click', () => {
                        closeMenu();
                        states.forEach((state) => {
                            state.query = '';
                            state.selected = null;
                        });
                        if (server) return submitServerFilters();
                        applyFilters();
                    });
                    menu.querySelector('[data-column-close]').addEventListener('click', () => closeMenu(true));
                    document.addEventListener('pointerdown', (event) => {
                        if (current && !menu.contains(event.target) && !current.button.contains(event.target)) closeMenu();
                    });
                    document.addEventListener('focusin', (event) => {
                        if (current && !menu.contains(event.target) && !current.button.contains(event.target)) closeMenu();
                    });
                    document.addEventListener('keydown', (event) => {
                        if (event.key === 'Escape' && current) {
                            event.preventDefault();
                            closeMenu(true);
                        }
                    });
                    window.addEventListener('resize', () => closeMenu());
                    document.addEventListener('scroll', (event) => {
                        if (current && !menu.contains(event.target)) closeMenu();
                    }, true);
                    applyFilters();
                });
            })();
        </script>
    @endpush
@endonce
@else
    {{ $slot }}
@endif
