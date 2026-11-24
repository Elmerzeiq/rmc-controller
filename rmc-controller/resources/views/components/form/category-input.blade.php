@props(['options' => [], 'value' => null, 'required' => false])
<div class="mb-3">
    <label class="form-label" for="category">CATEGORY @if ($required)<span class="text-danger">*</span>@endif</label>
    <div class="input-group" data-category-combobox>
        <input
            @class(['form-control', 'is-invalid' => $errors->has('category')])
            type="text"
            name="category"
            id="category"
            value="{{ old('category', $value) }}"
            maxlength="100"
            placeholder="Pilih atau ketik kategori"
            autocomplete="off"
            aria-describedby="category-help"
            data-uppercase
            @required($required)
        />
        <button
            class="btn btn-outline-secondary dropdown-toggle"
            type="button"
            data-bs-toggle="dropdown"
            aria-expanded="false"
            aria-label="Pilih kategori dari master"
        >
            Pilih
        </button>
        <ul class="dropdown-menu dropdown-menu-end w-100" style="max-height: 240px; overflow-y: auto">
            @forelse ($options as $name)
                <li><button class="dropdown-item" type="button" data-category-option="{{ $name }}">{{ $name }}</button></li>
            @empty
                <li><span class="dropdown-item-text text-secondary">Belum ada kategori. Ketik nama baru.</span></li>
            @endforelse
        </ul>
    </div>
    <div class="form-text" id="category-help">Kategori baru otomatis masuk master saat BOM disimpan.</div>
    @error('category')
        <div class="invalid-feedback d-block">{{ $message }}</div>
    @enderror
</div>
