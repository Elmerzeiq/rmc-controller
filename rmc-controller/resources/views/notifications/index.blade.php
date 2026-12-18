@extends('layouts.app')
@section('title', 'Notifikasi')
@section('content')
    <x-page-header title="Notifikasi" section="Monitoring" subtitle="Semua pembaruan pekerjaan dalam satu inbox." />
    <section class="notification-inbox" aria-label="Inbox notifikasi">
        <nav class="inbox-tabs" aria-label="Kategori notifikasi">
            @foreach ($categories as $key => $label)
                <a class="inbox-tab {{ $category === $key ? 'is-active' : '' }}"
                    href="{{ route('notifications.index', array_filter(['category' => $key, 'status' => $status, 'q' => $search])) }}"
                    @if ($category === $key) aria-current="page" @endif>
                    <i class="bi {{ ['all' => 'bi-inbox', 'so' => 'bi-file-earmark-text', 'bom' => 'bi-diagram-3', 'a3' => 'bi-box-seam', 'calculation' => 'bi-calculator'][$key] }}" aria-hidden="true"></i>
                    {{ $label }}
                    @if ($counts[$key])<span class="inbox-count">{{ $counts[$key] }}</span>@endif
                </a>
            @endforeach
        </nav>
        <div class="inbox-toolbar">
            <form method="GET" action="{{ route('notifications.index') }}" class="inbox-search">
                <input type="hidden" name="category" value="{{ $category }}" />
                <label class="visually-hidden" for="notification-search">Cari notifikasi</label>
                <input class="form-control form-control-sm" id="notification-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Cari part ERP atau isi notifikasi…" />
                <label class="visually-hidden" for="notification-status">Status baca</label>
                <select class="form-select form-select-sm" id="notification-status" name="status">
                    <option value="all" @selected($status === 'all')>Semua status</option>
                    <option value="unread" @selected($status === 'unread')>Belum dibaca</option>
                    <option value="read" @selected($status === 'read')>Sudah dibaca</option>
                </select>
                <button class="btn btn-light btn-sm" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Cari</span></button>
            </form>
            <form method="POST" action="{{ route('notifications.read-all') }}">
                @csrf
                <input type="hidden" name="category" value="{{ $category }}" />
                <button class="btn btn-light btn-sm" @disabled($unreadCount === 0) title="Tandai semua notifikasi kategori ini sebagai dibaca">
                    <i class="bi bi-envelope-open me-1" aria-hidden="true"></i>Tandai dibaca
                </button>
            </form>
            <form method="POST" action="{{ route('notifications.destroy-all') }}"

                data-confirm="{{ $category === 'all' ? 'Hapus SEMUA notifikasi Anda dari seluruh kategori?' : 'Hapus semua notifikasi Anda di kategori '.$categories[$category].'?' }} Data yang dihapus tidak dapat dikembalikan. Pencarian dan status baca tidak membatasi penghapusan.">
                @csrf
                @method('DELETE')
                <input type="hidden" name="category" value="{{ $category }}" />
                <input type="hidden" name="confirmed" value="1" />
                <button class="btn btn-outline-danger btn-sm" @disabled($categoryTotal === 0)>
                    <i class="bi bi-trash me-1" aria-hidden="true"></i>{{ $category === 'all' ? 'Hapus semua' : 'Hapus semua '.$categories[$category] }}
                </button>
            </form>
        </div>
        <div class="inbox-caption"><span>{{ $categories[$category] }} · {{ $unreadCount }} belum dibaca</span><span>{{ $notifications->total() }} notifikasi</span></div>
        @forelse ($notifications as $notification)
            @php
                $data = \App\Services\WorkspaceNotification::presentation($notification->data);
                $module = explode('.', $data['kind'] ?? '')[0];
                $moduleLabel = $categories[$module] ?? 'Lainnya';
                $cards = $data['cards'] ?? [];
                $preview = collect($cards)->take(2)->map(fn ($card) => $card['part'].' · '.$card['label'].' '.$card['value']
                    .collect($card['metrics'] ?? [])->map(fn ($metric) => ' · '.$metric['label'].' '.$metric['value'])->implode(''))->implode(' | ');
                $isAlert = ($data['alert_status'] ?? null) !== 'recovered' && (($data['severity'] ?? '') === 'danger' || in_array($data['kind'], ['a3.minimum', 'a3.plan_use.overuse', 'a3.plan_use.missing_out'], true));
            @endphp
            <article class="inbox-row {{ $notification->read_at ? '' : 'is-unread' }}">
                <span class="inbox-dot" title="{{ $notification->read_at ? 'Sudah dibaca' : 'Belum dibaca' }}"></span>
                <details class="inbox-entry">
                    <summary class="inbox-summary">
                        <span class="inbox-module {{ $isAlert ? 'is-alert' : '' }}">{{ $moduleLabel }}</span>
                        <span class="inbox-subject"><strong @class(['text-danger' => ($data['severity'] ?? '') === 'danger'])>{{ $data['title'] }}</strong><span class="inbox-preview">{{ $preview ?: $data['message'] }}</span></span>
                        <time datetime="{{ $notification->created_at->toIso8601String() }}" title="{{ $notification->created_at->format('d/m/Y H:i') }}">{{ $notification->created_at->format('d M, H:i') }}</time>
                    </summary>
                    <div class="inbox-detail">
                        @if ($data['message'])<p class="small text-secondary">{{ $data['message'] }}</p>@endif
                        @if ((in_array($data['kind'], ['a3.changed', 'calculation.changed'], true) || ! empty($data['daily_summary'])) && count($cards))
                            <details class="notification-so-changes mt-2">
                                <summary class="small fw-semibold">{{ ! empty($data['daily_summary']) ? 'Rincian material tanpa barang keluar - '.$data['date'] : 'Rincian perubahan '.($data['kind'] === 'calculation.changed' ? 'Calculation Material' : 'A3') }} ({{ count($cards) }})</summary>
                        @endif
                        @foreach ($cards as $card)
                            <div class="inbox-material">
                                <strong>{{ $card['part'] }}</strong>
                                <div class="inbox-values"><span>{{ $card['label'] }} <b @class(['text-danger' => $card['low'] ?? false])>{{ $card['value'] }}</b></span>
                                    @foreach ($card['metrics'] ?? [] as $metric)<span>{{ $metric['label'] }} <b>{{ $metric['value'] }}</b></span>@endforeach
                                </div>
                                @if ($card['context'])<small class="text-secondary">{{ $card['context'] }}</small>@endif
                            </div>
                        @endforeach
                        @if ((in_array($data['kind'], ['a3.changed', 'calculation.changed'], true) || ! empty($data['daily_summary'])) && count($cards))
                            </details>
                        @endif
                        @if (! empty($data['import_summary']))
                            <details class="notification-so-changes mt-2">
                                <summary class="small fw-semibold">Rincian perubahan A3 ({{ count($data['changes'] ?? []) }})</summary>
                                <div class="table-responsive mt-2">
                                    <table class="table table-sm small notification-so-table mb-0">
                                        <thead><tr><th>Material / identitas</th><th>Status</th><th class="text-end">Qty sebelum</th><th class="text-end">Qty sesudah</th><th class="text-end">Selisih</th></tr></thead>
                                        <tbody>
                                            @foreach ($data['changes'] ?? [] as $change)
                                                @php($detail = \App\Services\WorkspaceNotification::a3ChangeDetails($change, true))
                                                <tr>
                                                    <td><strong>{{ $detail['part_no_erp'] }}</strong><div class="text-secondary">{{ implode(' | ', array_filter([$detail['field'], $detail['source'], $detail['unit'], $detail['date'], $change['warehouse'] ?? null, $change['reference'] ?? null])) }}</div>
                                                        @if (isset($change['stock_before']))<div class="text-secondary">On Hand sebelum: {{ \App\Services\WorkspaceNotification::formatUse((string) $change['stock_before']) }}</div>@endif
                                                        @if (isset($change['stock_after']))<div class="text-secondary">On Hand sesudah: {{ \App\Services\WorkspaceNotification::formatUse((string) $change['stock_after']) }}</div>@endif
                                                    </td>
                                                    <td>{{ ['added' => 'Ditambah', 'updated' => 'Diubah', 'removed' => 'Dihapus'][$change['status'] ?? 'updated'] }}</td>
                                                    <td class="text-end text-nowrap">{{ $detail['before'] }}</td>
                                                    <td class="text-end text-nowrap">{{ $detail['after'] }}</td>
                                                    <td @class(['text-end text-nowrap fw-semibold', 'text-danger' => $detail['direction'] < 0, 'text-success' => $detail['direction'] > 0])>{{ $detail['difference'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endif
                        @if (! str_starts_with($data['kind'], 'a3.'))<x-notification-so-changes :changes="$data['changes'] ?? []" />@endif
                        <form method="POST" action="{{ route('notifications.open', $notification->id) }}" class="mt-2">
                            @csrf
                            <button class="btn btn-outline-primary btn-sm">Buka laporan <i class="bi bi-arrow-up-right ms-1" aria-hidden="true"></i></button>
                        </form>
                    </div>
                </details>
                <form method="POST" action="{{ route('notifications.destroy', $notification->id) }}" class="inbox-delete">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-sm" title="Hapus notifikasi" aria-label="Hapus notifikasi {{ $data['title'] }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                </form>
            </article>
        @empty
            <div class="inbox-empty"><i class="bi bi-inbox" aria-hidden="true"></i><strong>Tidak ada notifikasi</strong><span>{{ $search || $status !== 'all' ? 'Tidak ada yang cocok dengan pencarian dan filter ini.' : 'Pembaruan '.$categories[$category].' akan muncul di sini.' }}</span></div>
        @endforelse
        @if ($notifications->hasPages())<div class="p-3 border-top">{{ $notifications->links() }}</div>@endif
    </section>
@endsection