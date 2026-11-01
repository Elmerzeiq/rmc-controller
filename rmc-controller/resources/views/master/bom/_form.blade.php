@if ($bom->exists)
    <input type="hidden" name="bom_id" value="{{ $bom->id }}" />
@endif
<x-card title="Data master BOM">
    <div class="row g-3">
        @foreach (\App\Services\ExcelHeaderMapper::BOM as $label => $field)
            <div class="col-md-6 col-xl-3">
                @if ($field === 'source')
                    <x-form.select
                        :name="$field"
                        :label="$label"
                        :options="['LOCAL' => 'LOCAL', 'IMPORT' => 'IMPORT']"
                        :value="$bom->$field ?? 'LOCAL'"
                        required
                        :placeholder="null"
                    />
                @elseif (in_array($field, ['snp', 'use', 'rasio_ng'], true))
                    <x-form.input
                        :name="$field"
                        :label="$label"
                        inputmode="decimal"
                        pattern="[0-9]+([.,][0-9]{1,6})?"
                        :value="$bom->$field"
                        :required="$field === 'use'"
                    />
                @else
                    <x-form.input
                        :name="$field"
                        :label="$label"
                        :value="$bom->$field"
                        maxlength="255"
                        :required="in_array($field, ['part_no_fg_erp', 'part_no_erp'], true)"
                    />
                @endif
            </div>
        @endforeach
    </div>
</x-card>
<div class="panel-note mt-4">
    Satu baris menghubungkan satu FG dengan satu material. Tambahkan baris lain untuk material berikutnya pada FG yang
    sama. Seluruh 16 kolom disimpan langsung pada satu tabel BOM Master. Gunakan koma atau titik untuk desimal, tanpa
    pemisah ribuan; contoh USE 2,344 berarti 2.344. Master BOM ini dipakai ulang oleh SO pada seluruh bulan dan siklus.
</div>
<div class="d-flex gap-2 mt-4">
    <button class="btn btn-primary" type="submit">Preview BOM</button>
    <a class="btn btn-light" href="{{ route('bom.index') }}">Batal</a>
</div>
