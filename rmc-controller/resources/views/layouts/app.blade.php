<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>
        @yield('title', 'Dashboard')
        · {{ config('app.name') }}
    </title>
    @include('layouts.assets')
</head>
<body>
    <div class="sidebar-overlay"></div>
    <aside class="sidebar" aria-label="Navigasi utama">
        <nav class="sidebar-scroll">
            @php

                $navigation = [
                    [
                        'Workspace',
                        [
                            ['dashboard', 'dashboard.view', 'grid-1x2', 'Overview'],

                        ],
                    ],
                    [
                        'Sales order',
                        [
                            ['sales-orders.index', 'import.view', 'table', 'Master Data SO'],
                            ['bom-conversion.index', 'import.view', 'diagram-3', 'BOM Conversion'],
                            ['material-accumulation.index', 'import.view', 'collection', 'Akumulasi Material'],
                            ['imports.so.history', 'import.view', 'clock-history', 'Riwayat SO'],
                        ],
                    ],
                    [
                        'Perencanaan',
                        [
                            ['calculation-import.index', 'import.view', 'globe2', 'Calculation Material'],
                            ['dashboard-a3.index', 'a3.view', 'graph-up', 'Dashboard A3'],
                            ['a3-report.index', 'a3.view', 'table', 'A3 Report'],
                        ],
                    ],
                    [
                        'Master data',
                        [
                            ['bom.index', ['master.view', 'import.view', 'import.manage'], 'diagram-3', 'BOM Master'],
                            ['units.index', 'master.view', 'rulers', 'Unit'],
                            ['warehouses.index', 'master.view', 'building', 'Gudang'],
                            ['categories.index', 'master.view', 'tags', 'Kategori'],
                            ['divisions.index', 'master.view', 'diagram-2', 'DIV'],
                            ['customers.index', 'master.view', 'people', 'Customer'],
                            ['suppliers.index', 'master.view', 'truck', 'Supplier'],
                            ['bom-statuses.index', 'master.view', 'list-check', 'Status BOM'],
                        ],
                    ],
                    ['Monitoring', [['audit.index', 'audit.view', 'clock-history', 'Audit aktivitas']]],
                ];
            @endphp
            @foreach ($navigation as [$section, $links])
                @continue(! collect($links)->contains(fn ($link) => auth()->user()->canAny((array) $link[1])))
                <div class="nav-section">{{ $section }}</div>
                @foreach ($links as [$name, $permission, $icon, $label])
                    @canany((array) $permission)
                        @php
                            $pattern = $name === 'dashboard' ? 'dashboard' : substr($name, 0, strrpos($name, '.')) . '.*';
                            $target = $name;
                            if ($name === 'bom.index' && !auth()->user()->can('master.view')) {
                                $target = auth()->user()->can('import.manage') ? 'imports.bom.index' : 'imports.bom.history';
                            }
                            $active = match ($name) {
                                'bom.index' => request()->routeIs('bom.*', 'imports.bom.*'),
                                'sales-orders.index' => request()->routeIs(
                                    'sales-orders.*',
                                    'imports.so.index',
                                    'imports.so.template',
                                    'imports.so.example',
                                    'imports.so.preview',
                                ),
                                'imports.so.history' => request()->routeIs(
                                    'imports.so.history',
                                    'imports.so.show',
                                    'imports.so.export',
                                    'imports.so.source',
                                ),
                                default => request()->routeIs($pattern),
                            };

                        @endphp
                        <a
                            class="nav-link {{ $active ? 'active' : '' }}"
                            href="{{ route($target) }}"
                            @if ($active)
                                aria-current="page"
                            @endif
                        >
                            <i class="bi bi-{{ $icon }}"></i>
                            {{ $label }}
                        </a>
                    @endcanany
                @endforeach
            @endforeach
            @canany(['users.view', 'roles.view'])
                <div class="nav-section">Administrasi</div>
                @can('users.view')
                <a
                    class="nav-link {{ request()->routeIs('users.*') ? 'active' : '' }}"
                    href="{{ route('users.index') }}"
                >
                    <i class="bi bi-people"></i>
                    Pengguna
                </a>
                @endcan
                @can('roles.view')
                <a
                    class="nav-link {{ request()->routeIs('roles.*') ? 'active' : '' }}"
                    href="{{ route('roles.index') }}"
                >
                    <i class="bi bi-shield-lock"></i>
                    Role & permission
                </a>
                @endcan
            @endcanany
        </nav>
        <div class="sidebar-bottom">
            <span class="d-inline-block rounded-circle bg-success me-2" style="width: 6px; height: 6px"></span>
            Sistem Informasi Purchasing
        </div>
    </aside>
    <div class="main-shell">

        <header class="topbar">
            <div class="topbar-brand-group d-flex align-items-center gap-3">
                <button class="btn btn-light d-none d-lg-inline-flex" type="button" data-sidebar-desktop-toggle
                    aria-label="Sembunyikan navigasi" title="Sembunyikan navigasi" aria-pressed="false">
                    <i class="bi bi-layout-sidebar"></i>
                </button>
                <button class="btn btn-light d-lg-none" data-sidebar-toggle aria-label="Buka navigasi">
                    <i class="bi bi-list"></i>
                </button>

                <div class="topbar-brand">
                    <span class="topbar-brand-mark"><img src="{{ asset('assets/pt-sanoh.png') }}" alt="Logo PT Sanoh" width="1720" height="619" /></span>
                    <div class="topbar-brand-copy">
                        <span class="topbar-brand-name">{{ config('app.name') }}</span>
                        <span class="topbar-brand-caption">Web Purchasing Inventory System</span>
                    </div>
                </div>
            </div>
            <div class="topbar-actions d-flex align-items-center gap-3">
                <span class="text-secondary small d-none d-xl-block">
                    <i class="bi bi-calendar3 me-2"></i>
                    {{ now()->translatedFormat('d F Y') }}
                </span>
                <div class="vr d-none d-xl-block"></div>
                @can('notifications.view')
                    <x-notification-bell />
                @endcan
                <span class="user-avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                <div class="d-none d-sm-block">
                    <div class="small fw-semibold">{{ auth()->user()->name }}</div>
                    <div class="text-secondary" style="font-size: 0.63rem">
                        {{ auth()->user()->roles->pluck('name')->join(', ') }}
                    </div>
                </div>
                <a href="{{ route('account.password') }}" class="btn btn-outline-secondary btn-sm">Ganti password</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-light btn-sm" title="Keluar" aria-label="Keluar">
                        <i class="bi bi-box-arrow-right"></i>
                    </button>
                </form>
            </div>
        </header>
        <main class="content-area">
            @foreach (['success', 'error', 'warning', 'info'] as $type)
                @if (session($type))
                    <x-alert :type="$type">{{ session($type) }}</x-alert>
                @endif
            @endforeach
            @if ($errors->any())
                <x-alert type="error">
                    <strong>Periksa kembali data Anda.</strong>
                    <ul class="mb-0 mt-2">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif
            @yield('content')
        </main>
        <footer class="app-footer">
            <span>{{ config('app.name') }} · Sistem Informasi Purchasing</span>
            <span>Periode dinamis · Riwayat terjaga</span>
        </footer>
    </div>
    <x-confirm-modal />
    @stack('scripts')
</body>
</html>
