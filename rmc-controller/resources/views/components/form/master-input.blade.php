@props(['name', 'label', 'options' => [], 'value' => null, 'required' => false, 'maxlength' => 255])
<div class="mb-3">
    <label class="form-label" for="{{ $name }}">{{ $label }} @if ($required)<span class="text-danger">*</span>@endif</label>
    <div class="input-group" data-master-combobox>
        <input
            @class(['form-control', 'is-invalid' => $errors->has($name)])
            type="text"
            name="{{ $name }}"
            id="{{ $name }}"
            value="{{ old($name, $value) }}"
            maxlength="{{ $maxlength }}"
            placeholder="Pilih atau ketik {{ $label }}"
            autocomplete="off"
            aria-describedby="{{ $name }}-help"
            data-uppercase
            @required($required)
        />
        <button
            class="btn btn-outline-secondary dropdown-toggle"
            type="button"
            data-bs-toggle="dropdown"
            aria-expanded="false"
            aria-label="Pilih {{ $label }} dari master"
        >
            Pilih
        </button>
        <ul class="dropdown-menu dropdown-menu-end w-100" style="max-height: 240px; overflow-y: auto">
            @forelse ($options as $option)
                <li><button class="dropdown-item" type="button" data-master-option="{{ $option }}">{{ $option }}</button></li>
            @empty
                <li><span class="dropdown-item-text text-secondary">Belum ada data. Ketik nama baru.</span></li>
            @endforelse
        </ul>
    </div>
    <div class="form-text" id="{{ $name }}-help">Nama baru otomatis masuk master saat BOM disimpan.</div>
    @error($name)
        <div class="invalid-feedback d-block">{{ $message }}</div>
    @enderror
</div>
