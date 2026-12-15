@props(['label', 'value', 'icon' => 'box', 'caption' => null])
<div class="card stat-card">
    <div class="d-flex align-items-start justify-content-between">
        <div>
            <div class="stat-label mb-2">{{ $label }}</div>
            <div class="stat-value">{{ number_format($value, 0, '.', ',') }}</div>
        </div>
        <span class="stat-icon"><i class="bi bi-{{ $icon }}"></i></span>
    </div>
    @if ($caption)
        <div class="stat-caption">{{ $caption }}</div>
    @endif
</div>
