@props(['name', 'label', 'value' => null, 'required' => false, 'help' => null])
<div class="mb-3">
    <label class="form-label" for="{{ $name }}">{{ $label }}</label>
    <textarea
        {{
            $attributes
                ->class(['form-control', 'is-invalid' => $errors->has($name)])
                ->merge(['id' => $name, 'name' => $name, 'rows' => 3, 'required' => $required])
        }}
        >{{ old($name, $value) }}</textarea
    >
    @if ($help)
        <div class="form-text">{{ $help }}</div>
    @endif
    @error($name)
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
</div>
