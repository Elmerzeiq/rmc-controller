@props(['changes' => []])
@if (count($changes))
    <details class="notification-so-changes mt-2" @if (count($changes) <= 5) open @endif>
        <summary class="small fw-semibold">Rincian perubahan SO ({{ count($changes) }})</summary>
        <div class="table-responsive mt-2">
            <table class="table table-sm small notification-so-table mb-0">
                <caption class="visually-hidden">ERP No, qty sebelum dan sesudah, serta selisih perubahan SO.</caption>
                <thead>
                    <tr>
                        <th scope="col">ERP No / identitas SO</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="text-end text-nowrap">Qty sebelum</th>
                        <th scope="col" class="text-end text-nowrap">Qty sesudah</th>
                        <th scope="col" class="text-end">Selisih</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($changes as $change)
                        @php($detail = \App\Services\WorkspaceNotification::soChangeDetails($change))
                        <tr data-so-change data-erp="{{ $detail['erp_no'] }}">
                            <td>
                                <strong>{{ $detail['erp_no'] }}</strong>
                                <div class="text-secondary">{{ $detail['context'] }}</div>
                            </td>
                            <td>
                                {{ $detail['status'] }}
                                @if ($detail['changed_fields'])
                                    <div class="text-secondary">Data berubah: {{ $detail['changed_fields'] }}</div>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">{{ $detail['quantity_before'] }}</td>
                            <td class="text-end text-nowrap">{{ $detail['quantity_after'] }}</td>
                            <td class="text-end text-nowrap fw-semibold {{ $detail['direction'] < 0 ? 'text-danger' : ($detail['direction'] > 0 ? 'text-success' : 'text-secondary') }}">{{ $detail['difference'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
@endif
