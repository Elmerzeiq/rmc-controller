@props(['name', 'label', 'type' => 'text', 'value' => null, 'required' => false, 'help' => null])
@php
    $oldKey = preg_replace('/\\[([^\\]]*)\\]/', '.$1', $name);
    $oldKey = rtrim($oldKey, '.');
    $inputId = $attributes->get('id', str_replace(['[', ']', '.'], ['_', '', '_'], $name));
    $inputValue = $type === 'password' ? null : old($oldKey, $value);
@endphp
<div class="mb-3">
    <label class="form-label" for="{{ $inputId }}">
        {{ $label }}
        @if ($required)
            <span class="text-danger">*</span>
        @endif
    </label>
    <input
        {{
            $attributes
                ->class(['form-control', 'is-invalid' => $errors->has($oldKey)])
                ->merge([
                    'type' => $type,
                    'id' => $inputId,
                    'name' => $name,
                    'value' => $inputValue,
                    'required' => $required,
                ])
        }}
    />
    @if ($help)
        <div class="form-text">{{ $help }}</div>
    @endif
    @error($oldKey)
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
</div>
