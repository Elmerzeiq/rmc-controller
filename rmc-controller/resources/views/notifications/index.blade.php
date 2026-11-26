@extends('layouts.app')
@section('title', 'Notifikasi')
@section('content')
    <x-page-header title="Notifikasi" section="Monitoring" subtitle="Perubahan SO dan A3 Report, serta peringatan stok minimum.">
        <form method="POST" action="{{ route('notifications.read-all') }}">
            @csrf
            <button class="btn btn-outline-primary" @disabled($unreadCount === 0)>Tandai semua dibaca</button>
        </form>
    </x-page-header>
    <div class="card">
        <div class="card-header">{{ $unreadCount }} belum dibaca</div>
        <div class="list-group list-group-flush">
            @forelse ($notifications as $notification)
                <div class="list-group-item {{ $notification->read_at ? '' : 'notification-unread' }}">
                    <div class="d-flex align-items-start gap-2">
                        <form class="flex-grow-1 notification-history-content" method="POST" action="{{ route('notifications.open', $notification->id) }}">
                            @csrf
                            <button class="notification-history-open text-start w-100">
                                <span class="d-flex align-items-center gap-2">
                                    <i class="bi {{ $notification->data['kind'] === 'a3.minimum' ? 'bi-exclamation-triangle text-danger' : (str_starts_with($notification->data['kind'], 'a3.') ? 'bi-box-seam text-primary' : 'bi-file-earmark-text text-primary') }}" aria-hidden="true"></i>
                                    <strong>{{ $notification->data['title'] }}</strong>
                                    @if (! $notification->read_at)<span class="badge bg-primary">Baru</span>@endif
                                </span>
                                <span class="d-block small mt-1">{{ $notification->data['message'] }}</span>
                                <span class="d-block small text-secondary mt-1">{{ $notification->created_at->format('d/m/Y H:i') }}</span>
                            </button>
                        </form>
                        <form class="flex-shrink-0" method="POST" action="{{ route('notifications.destroy', $notification->id) }}">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-outline-danger btn-sm" title="Hapus notifikasi" aria-label="Hapus notifikasi: {{ $notification->data['title'] }}">
                                <i class="bi bi-trash" aria-hidden="true"></i>
                                <span class="d-none d-sm-inline">Hapus</span>
                            </button>
                        </form>
                    </div>
                    @if ($notification->data['kind'] === 'a3.changed' && ! empty($notification->data['changes']))
                        <details class="notification-so-changes mt-2" @if (count($notification->data['changes']) <= 5) open @endif>
                            <summary class="small fw-semibold">Rincian perubahan A3 ({{ count($notification->data['changes']) }})</summary>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm small notification-so-table mb-0">
                                    <caption class="visually-hidden">Part number ERP, nilai sebelum dan sesudah, serta selisih perubahan A3.</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">PART NO ERP / SOURCE</th>
                                            <th scope="col">Perubahan</th>
                                            <th scope="col">Tanggal</th>
                                            <th scope="col" class="text-end text-nowrap">Sebelum</th>
                                            <th scope="col" class="text-end text-nowrap">Sesudah</th>
                                            <th scope="col" class="text-end">Selisih</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($notification->data['changes'] as $change)
                                            @php($detail = \App\Services\WorkspaceNotification::a3ChangeDetails($change))
                                            <tr data-a3-change data-erp="{{ $detail['part_no_erp'] }}">
                                                <td>
                                                    <strong>{{ $detail['part_no_erp'] ?: '—' }}</strong>
                                                    <div class="text-secondary">{{ implode(' · ', array_filter([$detail['source'], $detail['unit']])) }}</div>
                                                </td>
                                                <td>{{ $detail['field'] }}</td>
                                                <td>{{ $detail['date'] ?: '—' }}</td>
                                                <td class="text-end text-nowrap">{{ $detail['before'] }}</td>
                                                <td class="text-end text-nowrap">{{ $detail['after'] }}</td>
                                                <td class="text-end text-nowrap fw-semibold {{ $detail['direction'] < 0 ? 'text-danger' : ($detail['direction'] > 0 ? 'text-success' : 'text-secondary') }}">
                                                    {{ $detail['difference'] ?? '—' }}
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @else
                        <x-notification-so-changes :changes="$notification->data['changes'] ?? []" />
                    @endif
                </div>
            @empty
                <div class="text-center text-secondary p-5"><i class="bi bi-bell me-2" aria-hidden="true"></i>Belum ada notifikasi.</div>
            @endforelse
        </div>
    </div>
    <div class="mt-3">{{ $notifications->links() }}</div>
@endsection
