@props(['active'])
<div class="card mb-4">
    <div class="card-body">
        <div class="small fw-semibold mb-2">Metode input SO</div>
        <nav class="d-flex flex-wrap gap-2" aria-label="Metode input SO">
            <a class="btn {{ $active === 'manual' ? 'btn-primary' : 'btn-light' }}" href="{{ route('sales-orders.create', request()->only('base_month', 'end_month')) }}" @if ($active === 'manual') aria-current="page" @endif>
                <i class="bi bi-pencil-square" aria-hidden="true"></i>Input manual
            </a>
            <a class="btn {{ $active === 'import' ? 'btn-primary' : 'btn-light' }}" href="{{ route('imports.so.index', request()->only('base_month', 'end_month')) }}" @if ($active === 'import') aria-current="page" @endif>
                <i class="bi bi-file-earmark-excel" aria-hidden="true"></i>Import Excel
            </a>
        </nav>
    </div>
</div>
