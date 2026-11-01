@props(['type' => 'info'])
@php $color = ['error' => 'danger', 'warning' => 'warning', 'success' => 'success', 'info' => 'info'][$type] ?? 'info'; @endphp
<div
    {{
        $attributes->class([
            'alert alert-' . $color . ' d-flex gap-2',
        ])
    }}
    role="alert"
>
    <i class="bi bi-{{ $type === 'success' ? 'check-circle' : 'info-circle' }} mt-1"></i>
    <div>{{ $slot }}</div>
</div>
